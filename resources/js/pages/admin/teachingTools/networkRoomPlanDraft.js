import { canConnectPatchDevices } from './useNetworkPatchCables'
import { normalizeRackModules, normalizeRackPatchConnections, rackHasPatchPanel } from './networkRackModules'
import { firstFreeRackPort, isNumberedDevice, nextDeviceNumber } from './networkRackConnectivity'

export const floorLayoutVersion = 2

function emptyDraft() {
    return { placements: [], connections: [] }
}

function isId(value) {
    return Number.isSafeInteger(value) && value > 0
}

function isRatio(value) {
    return Number.isFinite(value) && value >= 0 && value <= 1
}

function narrowFoyerPosition(x) {
    return x <= .5 ? x * 4 / 3 : (x * 2 + 1) / 3
}

export function readNetworkRoomPlanDraft(key, devices) {
    let draft
    try {
        draft = key ? JSON.parse(window.localStorage.getItem(key)) : null
    } catch {
        return emptyDraft()
    }
    return restoreNetworkRoomPlanDraft(draft, devices)
}

export function restoreNetworkRoomPlanDraft(draft, devices) {
    if (!Array.isArray(draft?.placements) || !Array.isArray(draft.connections)) return emptyDraft()

    const placementsById = new Map()
    const deviceNumbers = new Set()
    for (const item of draft.placements) {
        const device = devices.find(device => device.id === item?.deviceId)
        if (!device || device.wiringTool || !isId(item.id) || placementsById.has(item.id)) continue

        const placement = { id: item.id, device, rotation: [90, 180, 270].includes(item.rotation) ? item.rotation : 0 }
        if (device.channelMounted) {
            if (!isId(item.channelId) || !isRatio(item.channelPosition)) continue
            Object.assign(placement, { channelId: item.channelId, channelPosition: item.channelPosition })
        } else {
            if (!isRatio(item.x) || !isRatio(item.y) || (device.wallMounted && typeof item.wallId !== 'string')) continue
            const x = draft.floorLayoutVersion === floorLayoutVersion ? item.x : narrowFoyerPosition(item.x)
            Object.assign(placement, { x, y: item.y })
            if (device.wallMounted) placement.wallId = item.wallId
        }
        if (device.id === 'server-rack' && Array.isArray(item.rackModules)) {
            placement.rackModules = normalizeRackModules(item.rackModules)
            const rackPatchConnections = normalizeRackPatchConnections(item.rackPatchConnections, placement.rackModules)
            if (rackPatchConnections.length) placement.rackPatchConnections = rackPatchConnections
        }
        if (device.bundleEnd && isId(item.rackId)) placement.rackId = item.rackId
        if (isNumberedDevice(device) && isId(item.deviceNumber)) {
            const key = `${device.id}:${item.deviceNumber}`
            if (!deviceNumbers.has(key)) {
                placement.deviceNumber = item.deviceNumber
                deviceNumbers.add(key)
            }
        }
        placementsById.set(item.id, placement)
    }
    for (const [id, placement] of placementsById) {
        if (placement.device.channelMounted && !placementsById.get(placement.channelId)?.device.wallMounted) {
            placementsById.delete(id)
        }
        if (placement.rackId && !rackHasPatchPanel(placementsById.get(placement.rackId))) {
            delete placement.rackId
        }
    }

    const connections = []
    const connectionIds = new Set()
    const usedPorts = new Set()
    const rackPorts = new Set()
    function availablePort(port) {
        const limit = placementsById.get(port?.placementId)?.device.ports
        return Number.isInteger(port?.index) && port.index >= 0 && port.index < limit
            && !usedPorts.has(`${port.placementId}:${port.index}`)
    }
    for (const item of draft.connections) {
        if (!isId(item?.id) || connectionIds.has(item.id) || !availablePort(item.start) || !availablePort(item.end)) continue
        if (!canConnectPatchDevices(placementsById.get(item.start.placementId).device,
            placementsById.get(item.end.placementId).device)) continue

        const connection = { id: item.id, start: item.start, end: item.end }
        if (Number.isSafeInteger(item.rackPort) && item.rackPort >= 0 && !rackPorts.has(item.rackPort)) {
            connection.rackPort = item.rackPort
            rackPorts.add(item.rackPort)
        }
        connections.push(connection)
        connectionIds.add(item.id)
        for (const port of [item.start, item.end]) usedPorts.add(`${port.placementId}:${port.index}`)
    }
    for (const connection of connections) {
        if (connection.rackPort !== undefined) continue
        connection.rackPort = firstFreeRackPort(rackPorts)
        rackPorts.add(connection.rackPort)
    }
    const placements = [...placementsById.values()]
    for (const placement of placements) {
        if (isNumberedDevice(placement.device) && placement.deviceNumber === undefined) {
            placement.deviceNumber = nextDeviceNumber(placement.device, placements)
        }
    }
    return { placements, connections, zoom: draft.zoom }
}

export function saveNetworkRoomPlanDraft(key, placements, connections, zoom) {
    try {
        window.localStorage.setItem(key, JSON.stringify(serializeNetworkRoomPlanDraft(placements, connections, zoom)))
        return true
    } catch {
        return false
    }
}

export function serializeNetworkRoomPlanDraft(placements, connections, zoom) {
    const items = placements.map(({ device, ...position }) => ({ deviceId: device.id, ...position }))
    return { floorLayoutVersion, placements: items, connections, zoom }
}

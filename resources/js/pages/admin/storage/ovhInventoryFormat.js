const numberFormatter = new Intl.NumberFormat('de-AT', { maximumFractionDigits: 2 })
const inventoryDateFormatter = new Intl.DateTimeFormat('de-AT', { dateStyle: 'medium', timeStyle: 'medium' })

export function formatNumber(number) {
    return numberFormatter.format(number)
}

export function formatBytes(bytes) {
    const units = ['Byte', 'KiB', 'MiB', 'GiB', 'TiB', 'PiB']
    const power = bytes < 1024 ? 0 : Math.min(units.length - 1, Math.floor(Math.log(bytes) / Math.log(1024)))
    return formatNumber(bytes / 1024 ** power) + ' ' + units[power]
}

export function formatInventoryDate(timestamp) {
    return inventoryDateFormatter.format(timestamp * 1000)
}

export function isoDate(timestamp) {
    return new Date(timestamp * 1000).toISOString()
}

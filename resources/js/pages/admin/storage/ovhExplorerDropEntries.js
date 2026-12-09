const unsupportedDrop = 'Dieser Browser kann gezogene Dateien und Ordner nicht eindeutig erkennen. Dateien kannst du per Klick auswählen.'

export const internalExplorerDragType = 'application/x-schooltool-explorer-entry'

export async function readDropEntries(dataTransfer) {
    const items = Array.from(dataTransfer?.items ?? []).filter(item => item.kind === 'file')
    if (!items.length && (dataTransfer?.files?.length || Array.from(dataTransfer?.types ?? []).includes('Files'))) {
        throw new Error(unsupportedDrop)
    }

    // Capture every entry or handle before awaiting. The drag data store is only readable during drop.
    return Promise.all(items.map(async item => {
        const entry = item.getAsEntry?.() ?? item.webkitGetAsEntry?.()
        return entry ? readEntry(entry) : readHandle(await item.getAsFileSystemHandle?.())
    }))
}

async function readEntry(entry) {
    if (entry.isFile) {
        const file = await new Promise((resolve, reject) => entry.file(resolve, reject))
        return { name: file.name, file }
    }
    if (!entry.isDirectory) throw new Error(unsupportedDrop)

    const reader = entry.createReader()
    const children = []
    // Chromium can split a directory across several readEntries calls.
    for (;;) {
        const batch = await new Promise((resolve, reject) => reader.readEntries(resolve, reject))
        if (!batch.length) break
        children.push(...await Promise.all(batch.map(readEntry)))
    }
    return { name: entry.name, children }
}

async function readHandle(handle) {
    if (handle?.kind === 'file') {
        const file = await handle.getFile()
        return { name: file.name, file }
    }
    if (handle?.kind !== 'directory') throw new Error(unsupportedDrop)

    const children = []
    for await (const child of handle.values()) children.push(await readHandle(child))
    return { name: handle.name, children }
}

export async function calculateInventoryStatistics({ folders, files }, signal) {
    const folderSizes = new Map()
    const batchSize = 500
    let bytes = 0
    let offset = 0

    do {
        // Let the browser render and handle input between batches.
        await new Promise(resolve => window.setTimeout(resolve, 0))
        signal.throwIfAborted()

        const end = Math.min(offset + batchSize, files.length)
        for (; offset < end; offset++) {
            const file = files[offset]
            bytes += file.bytes
            for (let slash = file.path.lastIndexOf('/'); slash > 0; slash = file.path.lastIndexOf('/', slash - 1)) {
                const path = file.path.slice(0, slash)
                folderSizes.set(path, (folderSizes.get(path) ?? 0) + file.bytes)
            }
        }
    } while (offset < files.length)

    return { totals: { folders: folders.length, files: files.length, bytes }, folderSizes }
}

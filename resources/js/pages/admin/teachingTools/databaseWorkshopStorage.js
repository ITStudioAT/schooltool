export function openWorkshopStorage() {
    return new Promise((resolve, reject) => {
        if (!globalThis.indexedDB) {
            reject(new Error('IndexedDB ist nicht verfügbar.'))
            return
        }
        const request = indexedDB.open('schooltool-database-workshop', 1)
        request.onupgradeneeded = () => request.result.createObjectStore('workspaces')
        request.onsuccess = () => resolve(request.result)
        request.onerror = () => reject(request.error)
        request.onblocked = () => reject(new Error('Der lokale Speicher ist durch einen anderen Tab blockiert.'))
    })
}

export function readWorkshopSnapshot(storage, account) {
    return new Promise((resolve, reject) => {
        const request = storage.transaction('workspaces').objectStore('workspaces').get(account)
        request.onsuccess = () => resolve(request.result ?? { revision: 0, bytes: null })
        request.onerror = () => reject(request.error)
    })
}

export function saveWorkshopSnapshot(storage, account, revision, bytes, name = null, draftTables = [], savedQueries = []) {
    return new Promise((resolve, reject) => {
        const transaction = storage.transaction('workspaces', 'readwrite')
        const store = transaction.objectStore('workspaces')
        const request = store.get(account)
        let conflict = false
        request.onsuccess = () => {
            conflict = (request.result?.revision ?? 0) !== revision
            if (!conflict) {
                store.put({
                    revision: revision + 1, bytes, name, festivalExampleChecked: true,
                    ...(draftTables.length ? { draftTables } : {}),
                    ...(savedQueries.length ? { savedQueries } : {}),
                }, account)
            }
        }
        transaction.oncomplete = () => resolve(conflict ? null : revision + 1)
        transaction.onabort = () => reject(transaction.error)
        transaction.onerror = () => reject(transaction.error)
    })
}

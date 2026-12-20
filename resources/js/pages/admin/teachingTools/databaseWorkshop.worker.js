import initSqlJs from 'sql.js'
import wasmUrl from 'sql.js/dist/sql-wasm.wasm?url'
import { processWorkshopRequest } from './databaseWorkshopEngine'

const sqlite = initSqlJs({ locateFile: () => wasmUrl })

self.onmessage = async ({ data }) => {
    try {
        const response = processWorkshopRequest(await sqlite, data)
        self.postMessage(response, response.bytes ? [response.bytes.buffer] : [])
    } catch (error) {
        self.postMessage({ error: error instanceof Error ? error.message : String(error) })
    }
}

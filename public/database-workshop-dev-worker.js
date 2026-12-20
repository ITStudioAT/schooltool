// In local development Laravel and Vite use different origins. Start the worker
// on Laravel's origin, then load the Vite module from the loopback address.
self.onmessage = async ({ data }) => {
    const loopback = ['localhost', '127.0.0.1', '[::1]']
    if (!loopback.includes(self.location.hostname)) return

    try {
        const source = new URL(data.workshopModule)
        if (!loopback.includes(source.hostname) || !['http:', 'https:'].includes(source.protocol)
            || source.pathname !== '/resources/js/pages/admin/teachingTools/databaseWorkshop.worker.js') {
            throw new Error('Ungültiges lokales Worker-Modul.')
        }
        await import(source.href)
        await self.onmessage({ data: data.request })
    } catch (error) {
        self.postMessage({ error: error.message })
    }
}

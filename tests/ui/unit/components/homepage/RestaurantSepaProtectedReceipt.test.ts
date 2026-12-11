import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { afterEach, describe, expect, it, vi } from 'vitest'

describe('protected restaurant receipt page', () => {
    afterEach(() => {
        vi.useRealTimers()
        vi.restoreAllMocks()
        vi.unstubAllGlobals()
        document.body.replaceChildren()
    })

    it('offers only an encrypted Blob and erases the key and download handle at expiry', () => {
        vi.useFakeTimers()
        vi.spyOn(document, 'hidden', 'get').mockReturnValue(false)
        const create = vi.fn((_archive: Blob) => 'blob:receipt-archive')
        const revoke = vi.fn()
        vi.stubGlobal('URL', Object.assign(class extends URL {}, { createObjectURL: create, revokeObjectURL: revoke }))
        document.body.innerHTML = `
            <p data-sepa-status></p>
            <section data-sepa-protected data-expires-in="90" hidden>
                <input id="archive-key" value="synthetic-key" readonly>
                <a data-sepa-archive="data:application/zip;base64,UEs=" download="SEPA-Mandat.zip">ZIP speichern</a>
                <button data-sepa-close>Schließen</button>
            </section>
            <a href="/homepage/restaurant/sepa/receipt" data-sepa-reopen>Beleg erneut öffnen</a>
        `
        const source = readFileSync(resolve(process.cwd(), 'resources/views/homepage/restaurantSepaReceipt.blade.php'), 'utf8')
        const script = source.match(/<script nonce="[^"]+">([\s\S]+?)<\/script>/)?.[1]
        expect(script).toBeDefined()
        new Function(script!)()

        const protectedSection = document.querySelector<HTMLElement>('[data-sepa-protected]')!
        const link = protectedSection.querySelector('a')!
        expect(protectedSection.hidden).toBe(false)
        expect(link.getAttribute('href')).toBe('blob:receipt-archive')
        expect(link.hasAttribute('data-sepa-archive')).toBe(false)
        expect(create.mock.calls[0][0].type).toBe('application/zip')

        protectedSection.querySelector('input')!.focus()
        vi.advanceTimersByTime(90_000)
        expect(revoke).toHaveBeenCalledExactlyOnceWith('blob:receipt-archive')
        expect(protectedSection.hidden).toBe(true)
        expect(protectedSection.children).toHaveLength(0)
        expect(document.activeElement).toBe(document.querySelector('[data-sepa-reopen]'))
    })
})

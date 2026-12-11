import axios from 'axios'

export function supportsPasskeys() {
    return typeof globalThis.PublicKeyCredential?.parseRequestOptionsFromJSON === 'function'
        && typeof globalThis.PublicKeyCredential?.parseCreationOptionsFromJSON === 'function'
        && typeof globalThis.PublicKeyCredential?.prototype.toJSON === 'function'
}

export async function assertPasskey(options) {
    if (!supportsPasskeys()) throw new Error('Dieser Browser unterstützt keine Passkeys. Verwenden Sie einen aktuellen Browser oder Ihren Wiederherstellungscode.')
    const publicKey = PublicKeyCredential.parseRequestOptionsFromJSON(options)
    const credential = await navigator.credentials.get({ publicKey })
    if (!credential) throw new Error('Die Passkey-Bestätigung wurde abgebrochen.')
    return JSON.stringify(credential.toJSON())
}

export async function createPasskey(options) {
    if (!supportsPasskeys()) throw new Error('Dieser Browser unterstützt keine Passkeys.')
    const publicKey = PublicKeyCredential.parseCreationOptionsFromJSON(options)
    const credential = await navigator.credentials.create({ publicKey })
    if (!credential) throw new Error('Die Passkey-Einrichtung wurde abgebrochen.')
    return JSON.stringify(credential.toJSON())
}

export async function adminLoginPasskey() {
    const response = await axios.post('/api/admin/two-factor-passkey/options')
    return assertPasskey(response.data.options)
}

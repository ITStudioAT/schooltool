export function createWebUntisLoginEncryptor() {
    let publicKey
    let importedKey

    return async function encryptText(text, loginKey) {
        if (publicKey !== loginKey) {
            publicKey = loginKey
            const keyData = Uint8Array.from(atob(publicKey), character => character.charCodeAt(0))
            importedKey = crypto.subtle.importKey('spki', keyData, { name: 'RSA-OAEP', hash: 'SHA-256' }, false, ['encrypt'])
        }
        const key = await importedKey
        const bytes = new TextEncoder().encode(text)
        const ciphertexts = []
        try {
            for (let offset = 0; offset < bytes.length; offset += 160) {
                const encrypted = await crypto.subtle.encrypt('RSA-OAEP', key, bytes.subarray(offset, offset + 160))
                ciphertexts.push(btoa(String.fromCharCode(...new Uint8Array(encrypted))))
            }
        } finally {
            bytes.fill(0)
        }
        return ciphertexts
    }
}

import { shallowRef } from 'vue'

export const impersonationMfa = shallowRef(null)

export async function postImpersonation(send) {
    if (impersonationMfa.value) return null

    try {
        return await send({})
    } catch (failure) {
        if (!isImpersonationMfaRequired(failure)) throw failure
        return requestImpersonationMfa(send, failure.response.data.requires_password === true)
    }
}

export function isImpersonationMfaRequired(failure) {
    return failure?.response?.status === 428 && failure.response.data?.code === 'impersonation_mfa_required'
}

function requestImpersonationMfa(verify, requiresPassword) {
    if (impersonationMfa.value) return Promise.resolve(null)

    return new Promise(resolve => {
        impersonationMfa.value = {
            verify,
            requiresPassword,
            finish(response) {
                impersonationMfa.value = null
                resolve(response)
            },
        }
    })
}

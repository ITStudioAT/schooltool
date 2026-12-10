import { fireEvent, render, screen, waitFor } from '@testing-library/vue'
import { afterEach, expect, it, vi } from 'vitest'
import SpecialistSetup from '@/pages/admin/auth/SpecialistSetup.vue'

afterEach(() => vi.unstubAllGlobals())

it('requests a mailbox code only on action and submits the initial password with the invitation', async () => {
    const invitation = { user_id: 7, token: 'A'.repeat(48) }
    const post = vi.fn()
        .mockResolvedValueOnce({ data: { code_sent: true } })
        .mockResolvedValueOnce({ data: { email: 'teacher@example.test', school_id: 3 } })
    vi.stubGlobal('axios', { get: vi.fn().mockResolvedValue({}), post })
    const field = {
        props: ['label', 'modelValue'],
        emits: ['update:modelValue'],
        template: '<input :aria-label="label" :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)" />',
    }
    const { emitted } = render(SpecialistSetup, {
        props: { invitation },
        global: {
            stubs: {
                'v-btn': { template: '<button v-bind="$attrs"><slot /></button>' },
                'v-form': { template: '<form><slot /></form>' },
                'v-text-field': field,
            },
        },
    })
    expect(post).not.toHaveBeenCalled()
    await fireEvent.click(screen.getByRole('button', { name: 'Code anfordern' }))
    await fireEvent.update(await screen.findByLabelText('Code aus der E-Mail'), '123456')
    await fireEvent.update(screen.getByLabelText('Erstes Kennwort'), 'Example-password-2026')
    await fireEvent.update(screen.getByLabelText('Kennwort wiederholen'), 'Example-password-2026')
    await fireEvent.click(screen.getByRole('button', { name: 'Kennwort setzen' }))

    expect(post).toHaveBeenNthCalledWith(1, '/api/admin/specialist-setup/start', invitation)
    await waitFor(() => {
        expect(post).toHaveBeenNthCalledWith(2, '/api/admin/specialist-setup/finish', {
            ...invitation,
            code: '123456',
            password: 'Example-password-2026',
            password_confirmation: 'Example-password-2026',
        })
        expect(emitted().completed).toEqual([[{ email: 'teacher@example.test', school_id: 3 }]])
    })
})

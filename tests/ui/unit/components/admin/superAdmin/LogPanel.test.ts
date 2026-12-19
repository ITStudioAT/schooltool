import { createTestingPinia } from '@pinia/testing'
import { fireEvent, render, screen, waitFor, within } from '@testing-library/vue'
import { afterEach, describe, expect, it, vi } from 'vitest'
import Log from '@/pages/admin/superAdmin/components/Log.vue'

describe('Super admin log panel wrapper', () => {
    it('uses an embedded wrapper without dialog props when embedded mode is enabled', () => {
        const ctx = {
            embedded: true,
            modelValue: false,
            $emit: vi.fn(),
        }

        expect((Log as any).computed.wrapperComponent.call(ctx)).toBe('div')
        expect((Log as any).computed.wrapperProps.call(ctx)).toEqual({})
        expect((Log as any).computed.wrapperListeners.call(ctx)).toEqual({})
    })

    it('uses the dialog wrapper and forwards model updates in modal mode', () => {
        const emit = vi.fn()
        const ctx = {
            embedded: false,
            modelValue: true,
            $emit: emit,
        }

        expect((Log as any).computed.wrapperComponent.call(ctx)).toBe('v-dialog')
        expect((Log as any).computed.wrapperProps.call(ctx)).toEqual({
            modelValue: true,
            persistent: true,
            maxWidth: 1300,
        })

        const listeners = (Log as any).computed.wrapperListeners.call(ctx)
        listeners['update:modelValue'](false)

        expect(emit).toHaveBeenCalledWith('update:modelValue', false)
    })
})

describe('Super admin log deletion', () => {
    afterEach(() => vi.unstubAllGlobals())

    const showSelectedLog = async () => {
        const remainingLog = { name: 'other.log' }
        const axios = {
            get: vi.fn()
                .mockResolvedValueOnce({ data: [{ name: 'selected.log' }, remainingLog] })
                .mockResolvedValueOnce({ data: 'Selected log content' })
                .mockResolvedValueOnce({ data: [remainingLog] }),
            delete: vi.fn().mockResolvedValue({ status: 204 }),
        }
        vi.stubGlobal('axios', axios)
        render(Log, {
            props: { embedded: true },
            global: {
                plugins: [createTestingPinia({ stubActions: false, createSpy: vi.fn })],
                stubs: {
                    VDivider: true,
                    VListItemTitle: { template: '<div><slot /></div>' },
                    'v-list-item': { template: '<div><slot /><slot name="append" /></div>' },
                    'v-alert': { template: '<div role="alert"><slot /></div>' },
                    'v-btn': { props: ['disabled'], template: '<button :disabled="disabled"><slot /></button>' },
                    'v-dialog': { props: ['modelValue'], template: '<div v-if="modelValue" role="dialog"><slot /></div>' },
                },
            },
        })

        const [viewFirstLog] = await screen.findAllByTitle('Anzeigen')
        await fireEvent.click(viewFirstLog)
        await screen.findByText('Selected log content')
        await waitFor(() => expect(screen.getByRole('button', { name: 'Log-Datei löschen' })).toBeEnabled())
        return axios
    }

    it('confirms the selected filename, allows cancellation and refreshes the list on success', async () => {
        const axios = await showSelectedLog()

        await fireEvent.click(screen.getByRole('button', { name: 'Log-Datei löschen' }))
        const dialog = within(screen.getByRole('dialog'))
        expect(dialog.getByText('selected.log')).toBeTruthy()

        await fireEvent.click(dialog.getByRole('button', { name: 'Abbrechen' }))
        expect(axios.delete).not.toHaveBeenCalled()
        expect(screen.getByText('Selected log content')).toBeTruthy()

        await fireEvent.click(screen.getByRole('button', { name: 'Log-Datei löschen' }))
        await fireEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Log-Datei löschen' }))

        await screen.findByText('Wähle eine Log-Datei aus')
        expect(axios.delete).toHaveBeenCalledExactlyOnceWith('/api/admin/delete_log', { data: { filename: 'selected.log' } })
        expect(axios.get).toHaveBeenLastCalledWith('/api/admin/list_logs')
        expect(screen.queryByText('selected.log')).toBeNull()
        expect(screen.getByText('other.log')).toBeTruthy()
    })

    it('shows a deletion error and keeps the selected log available', async () => {
        const axios = await showSelectedLog()
        axios.delete.mockRejectedValueOnce({ response: { data: { message: 'Datei ist gesperrt.' } } })

        await fireEvent.click(screen.getByRole('button', { name: 'Log-Datei löschen' }))
        await fireEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Log-Datei löschen' }))

        expect((await screen.findByRole('alert')).textContent).toBe('Datei ist gesperrt.')
        expect(screen.getByText('Selected log content')).toBeTruthy()
        expect(axios.get).toHaveBeenCalledTimes(2)
    })
})

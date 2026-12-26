import { flushPromises, mount, RouterLinkStub } from '@vue/test-utils'
import { reactive } from 'vue'
import { afterEach, beforeEach, expect, it, vi } from 'vitest'
import axios from 'axios'
import Nachhilfe from '@/pages/homepage/nachhilfe/Nachhilfe.vue'

const route = reactive({ query: { school: 'A', layout: '2027' } as Record<string, string> })
const logout = vi.fn()
const replace = vi.fn()

vi.mock('vue-router', () => ({ useRoute: () => route, useRouter: () => ({ replace }) }))
vi.mock('@/stores/student/StudentStore', () => ({ useStudentStore: () => ({ logout }) }))
vi.mock('axios', () => ({ default: { get: vi.fn(), put: vi.fn(), post: vi.fn(), patch: vi.fn(), delete: vi.fn() } }))

const offer = {
    id: 8, subject: 'Mathematik', description: 'Brüche verstehen', grades: [5, 6], availability: 'Dienstag',
    price: 12.5, expires_at: '2028-07-01T10:00:00Z', own: false, status: 'active', rating: 4, rating_count: 2,
    provider_rating: 5, provider_rating_count: 1,
}
const contact = {
    id: 5, subject: offer.subject, offer_id: 8, status: 'pending', role: 'requester', peer: null,
    created_at: '2028-06-01T10:00:00Z', reviewed: false, can_review: false,
}
const accepted = {
    ...contact, status: 'accepted', can_review: true, peer: { name: 'Testperson', email: 'test@example.test' },
}
const base = '/api/nachhilfe/A'
const chat = base + '/requests/5/messages'
const get = vi.mocked(axios.get)
const post = vi.mocked(axios.post)

function board(changes = {}) {
    return { data: {
        school: { long_name: 'Testschule', short_name: 'A' },
        requires_login: false, authenticated: true, is_impersonating: false,
        offers: [offer], mine: [], contacts: [], ...changes,
    } }
}

function render() {
    return mount(Nachhilfe, {
        attachTo: document.body,
        global: { stubs: { RouterLink: RouterLinkStub } },
    })
}
let view: ReturnType<typeof render>

async function click(label: string) {
    const buttons = view.find('dialog').exists() ? view.findAll('dialog button') : view.findAll('button')
    const button = buttons.find(node => node.text().includes(label))
    expect(button, label).toBeDefined()
    await button!.trigger('click')
    await flushPromises()
}

beforeEach(() => {
    vi.resetAllMocks()
    vi.useFakeTimers({ toFake: ['setInterval', 'clearInterval'] })
    route.query.school = 'A'
    delete route.query.offer
    get.mockResolvedValue(board())
})
afterEach(() => {
    view.unmount()
    vi.useRealTimers()
})

it('requires a school and keeps the selected layout and school for sign-in', async () => {
    route.query.school = ''
    view = render()
    expect(get).not.toHaveBeenCalled()
    expect(view.text()).toContain('Schule auswählen')
    get.mockResolvedValueOnce(board({ authenticated: false, requires_login: true, offers: [] }))
    route.query.school = 'Test +'
    await flushPromises()
    expect(get).toHaveBeenLastCalledWith('/api/nachhilfe/Test%20%2B')
    expect(view.text()).toContain('Nur für deine Schule')
    expect(view.text()).not.toContain('Nachhilfe anbieten')
    expect(view.findAllComponents(RouterLinkStub)).toHaveLength(2)
    expect(view.findAllComponents(RouterLinkStub).at(-1)?.props('to')).toEqual({
        path: '/homepage/student', query: { layout: '2027', school: 'Test +', next: 'nachhilfe' },
    })
})

it.each([true, false])('requires switching a mismatched account before sign-in (restricted %s)', async restricted => {
    get.mockResolvedValue(board({
        authenticated: false, requires_account_switch: true, requires_login: restricted, offers: restricted ? [] : [offer],
    }))
    view = render()
    await flushPromises()
    expect(view.text()).toContain('anderen Konto')
    expect(view.findAllComponents(RouterLinkStub)).toHaveLength(1)
    if (!restricted) {
        await click('Mathematik')
        expect(view.get('dialog').text()).toContain('Abmelden')
        expect(view.findAllComponents(RouterLinkStub)).toHaveLength(1)
    }
    logout.mockResolvedValue(true)
    get.mockResolvedValue(board({ authenticated: false }))
    await click('Abmelden')
    expect(logout).toHaveBeenCalledOnce()
    expect(view.text()).toContain('Anmelden')
})

const impersonationNotice = 'Das übernommene Konto ist für Nachhilfe an dieser Schule nicht berechtigt. '
    + 'Beende die Übernahme oben mit „Zurück“.'

function expectNoWritesOrLogout() {
    expect(logout).not.toHaveBeenCalled()
    expect(post).not.toHaveBeenCalled()
    expect(axios.put).not.toHaveBeenCalled()
    expect(axios.patch).not.toHaveBeenCalled()
    expect(axios.delete).not.toHaveBeenCalled()
}

it('protects a locked private board during impersonation without misleading account or marketplace UI', async () => {
    route.query.offer = 'new'
    get.mockResolvedValue(board({
        authenticated: false, is_impersonating: true, requires_account_switch: true,
        requires_login: true, offers: [], mine: [], contacts: [],
    }))
    view = render()
    await flushPromises()

    expect(view.text()).toContain(impersonationNotice)
    expect(view.text()).not.toContain('anderen Konto')
    expect(view.text()).not.toContain('Abmelden')
    expect(view.text().toLowerCase()).not.toContain('anmelden')
    expect(view.text()).not.toContain('Nur für deine Schule')
    expect(view.text()).not.toContain('Angebote entdecken')
    expect(view.text()).not.toContain('Wer macht den Anfang?')
    expect(view.text()).not.toContain('Nachhilfe anbieten')
    expect(view.text()).not.toContain('Angebot erstellen')
    expect(view.text()).not.toContain('Erfolge')
    expect(view.text()).not.toContain('Anfragen & Chats')
    expect(view.find('dialog').exists()).toBe(false)
    expect(view.find('form').exists()).toBe(false)
    expect(view.find('input[aria-label="Fach oder Thema"]').exists()).toBe(false)
    expect(view.find('button[aria-label="Abmelden"]').exists()).toBe(false)
    expect(view.find('button[aria-label="Meine Erfolge"]').exists()).toBe(false)
    expect(view.findAllComponents(RouterLinkStub)).toHaveLength(1)
    expect(view.findAllComponents(RouterLinkStub)[0].props('to')).toEqual({
        path: '/', query: { layout: '2027', school: 'A' },
    })
    expect(replace).not.toHaveBeenCalled()
    expectNoWritesOrLogout()
})

it('keeps public offers readable during impersonation with read-only offer details', async () => {
    get.mockResolvedValue(board({
        authenticated: false, is_impersonating: true, requires_account_switch: true,
        requires_login: false, offers: [offer], mine: [], contacts: [],
    }))
    view = render()
    await flushPromises()

    expect(view.text()).toContain(impersonationNotice)
    expect(view.text()).toContain('Mathematik')
    expect(view.text()).toContain('Angebote entdecken')
    expect(view.text()).not.toContain('anderen Konto')
    expect(view.text()).not.toContain('Abmelden')
    expect(view.text().toLowerCase()).not.toContain('anmelden')
    expect(view.text()).not.toContain('Nachhilfe anbieten')
    expect(view.text()).not.toContain('Zum Anbieten anmelden')
    expect(view.text()).not.toContain('Angebot erstellen')
    expect(view.text()).not.toContain('Erfolge')
    expect(view.text()).not.toContain('Meine Angebote')
    expect(view.text()).not.toContain('Anfragen & Chats')
    expect(view.findAllComponents(RouterLinkStub)).toHaveLength(1)

    await click('Mathematik')
    const dialog = view.get('dialog')
    expect(dialog.text()).toContain('Brüche verstehen')
    expect(dialog.text()).toContain('12,50 € / h')
    expect(dialog.text()).toContain(impersonationNotice)
    expect(dialog.text()).not.toContain('Abmelden')
    expect(dialog.text().toLowerCase()).not.toContain('anmelden')
    expect(dialog.text()).not.toContain('Melde dich ab')
    expect(dialog.text()).not.toContain('Anonym anfragen')
    expect(dialog.text()).not.toContain('Angebot melden')
    expect(dialog.text()).not.toContain('Meine Anfrage')
    expect(dialog.text()).not.toContain('Chat öffnen')
    expect(dialog.text()).not.toContain('Bearbeiten')
    expect(dialog.findAll('button')).toHaveLength(1)
    expect(dialog.findAll('button')[0].attributes('aria-label')).toBe('Schließen')
    expect(dialog.findAllComponents(RouterLinkStub)).toHaveLength(0)

    await dialog.get('button[aria-label="Schließen"]').trigger('click')
    await flushPromises()
    expect(view.find('dialog').exists()).toBe(false)
    expectNoWritesOrLogout()
})

it('opens the full student board and editor for an authorized impersonated student without logout or writes', async () => {
    route.query.offer = 'new'
    get.mockResolvedValue(board({
        authenticated: true, is_impersonating: true, requires_account_switch: false,
        mine: [{ ...offer, id: 9, subject: 'Physik', own: true }],
    }))
    view = render()
    await flushPromises()

    expect(view.find('nav[aria-label="Nachhilfe"]').exists()).toBe(true)
    for (const label of ['Entdecken', 'Meine Angebote', 'Anfragen & Chats']) {
        expect(view.get('nav[aria-label="Nachhilfe"]').text()).toContain(label)
    }
    expect(view.find('button[aria-label="Meine Erfolge"]').exists()).toBe(true)
    expect(view.find('button[aria-label="Abmelden"]').exists()).toBe(false)
    expect(view.text()).not.toContain(impersonationNotice)
    expect(view.text()).not.toContain('Abmelden')
    expect(view.text().toLowerCase()).not.toContain('anmelden')
    expect(view.get('dialog').text()).toContain('Was kannst du gut erklären?')
    expect(view.find('dialog form').exists()).toBe(true)
    expect(replace).toHaveBeenCalledExactlyOnceWith({ query: { school: 'A', layout: '2027' } })
    expectNoWritesOrLogout()

    await view.get('dialog button[aria-label="Schließen"]').trigger('click')
    await flushPromises()
    expect(view.find('dialog').exists()).toBe(false)

    await click('Meine Angebote')
    expect(view.text()).toContain('Physik')
    expect(view.text()).not.toContain('Mathematik')

    await click('Entdecken')
    await click('Mathematik')
    expect(view.get('dialog').text()).toContain('Anonym anfragen')
    expect(view.get('dialog').text()).not.toContain(impersonationNotice)
    expect(view.text()).not.toContain('Abmelden')
    expect(view.find('button[aria-label="Abmelden"]').exists()).toBe(false)
    expectNoWritesOrLogout()
})

it.each(['new', '8'])('reopens the selected editor or offer after login (%s) without submitting', async target => {
    route.query.offer = target
    view = render()
    await flushPromises()
    expect(view.get('dialog').text()).toContain(target === 'new' ? 'Was kannst du gut erklären?' : 'Anonym anfragen')
    expect(replace).toHaveBeenCalledExactlyOnceWith({ query: { school: 'A', layout: '2027' } })
    expect(post).not.toHaveBeenCalled()
})

it('supports public search by topic, grade and cost but requires sign-in for contact', async () => {
    get.mockResolvedValue(board({
        authenticated: false, offers: [offer, { ...offer, id: 12, subject: 'Physik', grades: [7], price: 0 }],
    }))
    view = render()
    await flushPromises()
    await click('Nur gratis')
    expect(view.find('button[aria-label="Meine Erfolge"]').exists()).toBe(false)
    expect(view.text()).not.toContain('Mathematik')
    await view.get('select').setValue('5')
    expect(view.text()).toContain('Kein Treffer')
    await click('Filter zurücksetzen')
    await view.get('input').setValue('mathe brüche')
    expect(view.text()).not.toContain('Physik')
    await click('Mathematik')
    expect(view.get('dialog').text()).toContain('Zum Anfragen anmelden')
    expect(view.get('dialog').text()).toContain('12,50 € / h')
    expect(view.findAllComponents(RouterLinkStub).at(-1)?.props('to').query.offer).toBe('8')
    expect(view.get('dialog').text()).toContain('5,0')
    expect(post).not.toHaveBeenCalled()
})

it('validates grades and decimal prices and keeps failed submissions editable', async () => {
    view = render()
    await flushPromises()
    await click('Nachhilfe anbieten')
    const form = view.get('form')
    const inputs = form.findAll('input:not([type="checkbox"])')
    await inputs[0].setValue('Englisch')
    await form.get('textarea').setValue('Verben üben')
    await inputs[1].setValue('Freitag')
    await inputs[2].setValue('151')
    await form.trigger('submit')
    expect(form.text()).toContain('mindestens eine Klasse')
    await form.get('input[aria-label="7. Klasse"]').setValue(true)
    await form.trigger('submit')
    expect(form.text()).toContain('0 bis 150')
    expect(post).not.toHaveBeenCalled()
    await inputs[2].setValue('12,50')
    post.mockRejectedValueOnce({ response: { status: 422, data: { errors: { subject: ['Bitte ohne Namen'] } } } })
    await form.trigger('submit')
    await flushPromises()
    expect(view.get('dialog').text()).toContain('Bitte ohne Namen')
    expect(inputs[0].element.value).toBe('Englisch')
    await form.trigger('submit')
    await flushPromises()
    expect(post).toHaveBeenLastCalledWith(base + '/offers', {
        subject: 'Englisch', description: 'Verben üben', grades: [7], availability: 'Freitag', price: 12.5, duration_days: 14,
    })
    expect(view.text()).toContain('Dein Angebot ist online')
})

it('sends an anonymous request only once and keeps the pending state private', async () => {
    view = render()
    await flushPromises()
    await click('Mathematik')
    get.mockResolvedValue(board({ contacts: [contact] }))
    await click('Anonym anfragen')
    expect(post).toHaveBeenCalledExactlyOnceWith(base + '/offers/8/requests')
    await click('Mathematik')
    expect(view.text()).toContain('Deine Anfrage ist unterwegs')
    expect(view.find('a[href^="mailto:"]').exists()).toBe(false)
    expect(view.find('textarea').exists()).toBe(false)
    await view.get('dialog button[aria-label="Schließen"]').trigger('click')
    await click('Entdecken')
    await click('Mathematik')
    expect(view.get('dialog').text()).toContain('Meine Anfrage ansehen')
    expect(view.get('dialog').text()).not.toContain('Anonym anfragen')
})

it('only lets the provider accept a live request', async () => {
    const incoming = { ...contact, role: 'provider', can_accept: false }
    get.mockResolvedValue(board({ contacts: [incoming] }))
    view = render()
    await flushPromises()
    await click('Anfragen & Chats')
    await click('Mathematik')
    expect(view.get('dialog').text()).toContain('abgelaufen')
    expect(view.get('dialog').text()).not.toContain('Annehmen')
    get.mockResolvedValue(board({ contacts: [{ ...incoming, can_accept: true }] }))
    await vi.advanceTimersByTimeAsync(30000)
    get.mockResolvedValueOnce(board({ contacts: [{ ...accepted, role: 'provider', can_review: false }] }))
    get.mockResolvedValueOnce({ data: { messages: [], has_more: false } })
    await click('Annehmen')
    expect(axios.patch).toHaveBeenCalledExactlyOnceWith(base + '/requests/5', { status: 'accepted' })
    expect(view.get('dialog').text()).toContain('Testperson')
    await click('Nach dem Thema fragen')
    expect(view.get('textarea').element.value).toContain('Bei welchem Thema')
    expect(post).not.toHaveBeenCalled()
    await click('Kontakt beenden')
    get.mockRejectedValueOnce(new Error('Offline'))
    await click('Jetzt beenden')
    expect(axios.patch).toHaveBeenLastCalledWith(base + '/requests/5', { status: 'closed' })
    expect(view.text()).not.toContain('Testperson')
    expect(view.text()).toContain('Erneut versuchen')
})

it('loads chat history, reuses the retry ID and stops polling after closing or unmounting', async () => {
    const latest = { id: 12, created_at: contact.created_at, mine: false, body: 'Hallo' }
    get.mockResolvedValue(board({ contacts: [accepted] }))
    view = render()
    await flushPromises()
    await click('Anfragen & Chats')
    get.mockResolvedValueOnce({ data: { messages: [latest], has_more: true } })
    await click('Mathematik')
    expect(view.get('dialog a').attributes('href')).toBe('mailto:test@example.test')
    expect(view.get('[role="log"]').text()).toContain('Hallo')
    get.mockResolvedValueOnce({ data: { messages: [{ ...latest, id: 10, body: 'Vorher' }], has_more: false } })
    await click('Ältere Nachrichten')
    expect(get).toHaveBeenLastCalledWith(chat + '?before=12')
    expect(view.get('[role="log"]').text()).toContain('Vorher')
    post.mockRejectedValueOnce(new Error('Offline'))
    await view.get('textarea').setValue('Geht Montag?')
    await view.get('form').trigger('submit')
    await flushPromises()
    expect(view.get('textarea').element.value).toBe('Geht Montag?')
    get.mockResolvedValueOnce({ data: { messages: [latest], has_more: true } })
    await view.get('form').trigger('submit')
    await flushPromises()
    expect(post).toHaveBeenCalledWith(chat, { body: 'Geht Montag?', client_id: expect.any(String) })
    expect(post.mock.calls[0][1].client_id).toBe(post.mock.calls[1][1].client_id)
    expect(view.get('textarea').element.value).toBe('')
    expect(view.get('[role="log"]').text()).toContain('Vorher')

    const pending = Promise.withResolvers()
    get.mockReturnValueOnce(pending.promise)
    await vi.advanceTimersByTimeAsync(8000)
    expect(get).toHaveBeenLastCalledWith(chat)
    await view.get('dialog button[aria-label="Schließen"]').trigger('click')
    get.mockClear()
    pending.reject({ response: { status: 403 } })
    await vi.advanceTimersByTimeAsync(16000)
    expect(get).not.toHaveBeenCalled()
    expect(view.text()).toContain('Testperson')
    view.unmount()
    await vi.advanceTimersByTimeAsync(60000)
    expect(get).not.toHaveBeenCalled()
})

it('keeps confirmations and thanks optional, independently of the partner and the chat', async () => {
    const closed = { ...contact, status: 'closed', can_confirm: true, confirmed_by_peer: true }
    get.mockResolvedValue(board({ contacts: [closed] }))
    view = render()
    await flushPromises()
    await click('Anfragen & Chats')
    await click('Mathematik')
    expect(view.get('dialog').text()).not.toContain('Bewerten')
    get.mockResolvedValueOnce(board({ contacts: [{ ...closed, can_confirm: false, confirmed_by_me: true, can_review: true }] }))
    await click('Auch bestätigen')
    expect(axios.put).toHaveBeenCalledExactlyOnceWith(base + '/requests/5/confirmation')
    expect(post).not.toHaveBeenCalled()
    expect(view.get('dialog').text()).toContain('beide die Stunde bestätigt')
    expect(view.find('a[href^="mailto:"]').exists()).toBe(false)
    await click('Bewerten')
    await view.findAll('input[name="offer_rating"]')[3].setValue(true)
    await view.findAll('input[name="provider_rating"]')[4].setValue(true)
    const tags = view.findAll('input[name="feedback_tags"]')
    for (const tag of tags.slice(0, 3)) await tag.setValue(true)
    expect(tags[3].attributes('disabled')).toBeDefined()
    await tags[2].setValue(false)
    expect(tags[3].attributes('disabled')).toBeUndefined()
    await view.get('form').trigger('submit')
    await flushPromises()
    expect(post).toHaveBeenCalledExactlyOnceWith(base + '/requests/5/review', {
        offer_rating: 4, provider_rating: 5, feedback_tags: ['clear', 'patient'],
    })
})

it('loads private progress only on demand and applies only unlocked designs', async () => {
    const progress = { points: 10, duos: 1, helped: 1, learned: 0, thanks: { clear: 1, patient: 0 } }
    view = render()
    await flushPromises()
    expect(get).toHaveBeenCalledExactlyOnceWith(base)
    get.mockResolvedValueOnce(board({ progress }))
    await click('Erfolge')
    expect(get).toHaveBeenLastCalledWith(base + '?progress=1')
    expect(view.get('dialog').text()).toContain('10 Punkte')
    expect(view.get('dialog').text()).toContain('Klar erklärt')
    expect(view.get('dialog').text()).not.toContain('Geduldig')
    expect(view.findAll('dialog button[aria-pressed][disabled]')).toHaveLength(3)
    get.mockResolvedValueOnce(board({ theme: 'start' }))
    await click('Lagune')
    expect(axios.put).toHaveBeenCalledExactlyOnceWith(base + '/design', { theme: 'start' })
    expect(view.attributes('data-design')).toBe('start')
    expect(view.text()).not.toContain('10 Punkte')
    expect(get).toHaveBeenLastCalledWith(base)
    route.query.school = 'B'
    await flushPromises()
    expect(view.attributes('data-design')).toBeUndefined()
})

it('guides beginners back to their contacts without unlocking designs prematurely', async () => {
    const active = { ...accepted, can_confirm: true, can_review: false }
    const progress = { points: 0, duos: 0, helped: 0, learned: 0, thanks: {} }
    get.mockResolvedValue(board({ contacts: [active] }))
    view = render()
    await flushPromises()
    get.mockResolvedValueOnce(board({ progress, contacts: [active] }))
    await click('Erfolge')
    expect(view.findAll('dialog button[aria-pressed][disabled]')).toHaveLength(4)
    await click('Zu meinen Anfragen')
    expect(view.find('dialog').exists()).toBe(false)
    expect(view.text()).toContain('Testperson')
    expect(axios.put).not.toHaveBeenCalled()
})

it('discards late private progress when the student switches schools', async () => {
    view = render()
    await flushPromises()
    const first = Promise.withResolvers()
    get.mockReturnValueOnce(first.promise)
    await click('Erfolge')
    get.mockResolvedValueOnce(board({ authenticated: false }))
    route.query.school = 'B'
    await flushPromises()
    first.resolve(board({ theme: 'nova', progress: { points: 500, duos: 50, thanks: {} } }))
    await flushPromises()
    expect(view.find('dialog').exists()).toBe(false)
    expect(view.text()).not.toContain('Erfolge')
    expect(view.attributes('data-design')).toBeUndefined()
})

it('supports separate scores after ending a chat without redisclosing the contact', async () => {
    get.mockResolvedValue(board({ contacts: [{ ...contact, status: 'closed', can_review: true }] }))
    view = render()
    await flushPromises()
    await click('Anfragen & Chats')
    await click('Mathematik')
    expect(view.find('a[href^="mailto:"]').exists()).toBe(false)
    await click('Bewerten')
    await view.findAll('input[name="offer_rating"]')[3].setValue(true)
    await view.findAll('input[name="provider_rating"]')[4].setValue(true)
    await view.get('form').trigger('submit')
    await flushPromises()
    expect(post).toHaveBeenCalledExactlyOnceWith(base + '/requests/5/review', { offer_rating: 4, provider_rating: 5 })
})

it('discards late responses after A → B → A and clears sensitive state immediately at logout', async () => {
    const first = Promise.withResolvers()
    get.mockReturnValueOnce(first.promise).mockResolvedValue(board({ contacts: [accepted] }))
    view = render()
    route.query.school = 'B'
    await flushPromises()
    route.query.school = 'A'
    await flushPromises()
    first.resolve(board({ offers: [{ ...offer, subject: 'Veraltet' }] }))
    await flushPromises()
    expect(view.text()).not.toContain('Veraltet')
    await click('Anfragen & Chats')
    expect(view.text()).toContain('Testperson')
    const done = Promise.withResolvers()
    logout.mockReturnValueOnce(done.promise)
    await click('Abmelden')
    expect(view.text()).not.toContain('Testperson')
    get.mockResolvedValue(board({ authenticated: false, contacts: [] }))
    done.resolve(true)
    await flushPromises()
    expect(view.text()).not.toContain('Anfragen & Chats')
})

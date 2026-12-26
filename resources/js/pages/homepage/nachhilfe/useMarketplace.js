import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import axios from 'axios'
import api from '@/actions/App/Http/Controllers/Homepage/PeerTutoringController'
import { useStudentStore } from '@/stores/student/StudentStore'
import { actionError } from './presentation'

export function useMarketplace(school) {
    const student = useStudentStore()
    const market = ref(null)
    const loading = ref(false)
    const busy = ref(false)
    const notice = ref('')
    const problem = ref('')
    const tab = ref('discover')
    const panel = ref(null)
    const actionProblem = ref('')
    const offer = computed(() => {
        if (!panel.value?.offerId) return null
        const list = tab.value === 'mine' ? market.value?.mine : market.value?.offers
        return list?.find(item => item.id === panel.value.offerId)
    })
    const contact = computed(() => market.value?.contacts.find(item => item.id === panel.value?.contactId))
    const params = computed(() => ({ school: encodeURIComponent(school.value) }))
    const offerParams = computed(() => ({ ...params.value, offer: offer.value?.id ?? contact.value?.offer_id }))
    const contactParams = computed(() => ({ ...params.value, contact: contact.value?.id }))

    // Invalidate both reads and writes across school/session changes, even when returning to the same school.
    let revision = 0
    let timer

    function open(mode, offerId, contactId) {
        actionProblem.value = ''
        if (panel.value?.mode === 'progress' && market.value) delete market.value.progress
        panel.value = mode ? { mode, offerId, contactId } : null
    }

    function showProgress() {
        if (!market.value?.authenticated || busy.value) return
        open('progress')
        refresh(true)
    }

    function reset() {
        revision++
        market.value = null
        loading.value = false
        busy.value = false
        tab.value = 'discover'
        notice.value = ''
        problem.value = ''
        open(null)
    }

    async function refresh(force = false) {
        if (!school.value || (loading.value && force !== true) || busy.value) return
        const current = ++revision
        loading.value = true
        try {
            const options = panel.value?.mode === 'progress' ? { query: { progress: 1 } } : {}
            const { data } = await axios.get(api.index.url(params.value, options))
            if (current !== revision) return
            if (panel.value?.mode !== 'progress' || !data.authenticated) delete data.progress
            market.value = data
            problem.value = ''
            if (!data.authenticated) tab.value = 'discover'
            if ((!data.authenticated && panel.value?.mode !== 'offer')
                || (panel.value?.offerId && !offer.value)
                || (panel.value?.contactId && !contact.value)
                || (panel.value?.mode === 'edit' && offer.value?.status === 'hidden')) {
                open(null)
            }
            return true
        } catch (error) {
            if (current !== revision) return
            if ([401, 403, 404, 419].includes(error.response?.status)) reset()
            problem.value = actionError(error)
        } finally {
            if (current === revision) loading.value = false
        }
    }

    function stale(error) {
        reset()
        notice.value = actionError(error)
        refresh()
    }

    async function mutate(request, message, destination = null, keepOpen = false) {
        if (busy.value) return
        const current = ++revision
        loading.value = false
        busy.value = true
        actionProblem.value = ''
        try {
            await request()
        } catch (error) {
            if (current !== revision) return
            busy.value = false
            if ([401, 403, 404, 409, 410, 419].includes(error.response?.status)) {
                stale(error)
            } else {
                actionProblem.value = actionError(error)
            }
            return
        }
        if (current !== revision) return
        // A failed refresh must never leave the ended conversation or its identity on screen.
        if (panel.value?.mode === 'close') {
            market.value.contacts = market.value.contacts.filter(item => item.id !== panel.value.contactId)
        }
        if (!keepOpen) open(null)
        busy.value = false
        notice.value = message
        if (destination) tab.value = destination
        return refresh()
    }

    async function logout() {
        if (busy.value) return
        reset()
        const current = revision
        busy.value = true
        const done = await student.logout()
        if (current !== revision) return
        busy.value = false
        if (!done) problem.value = 'Abmelden fehlgeschlagen. Prüfe deine Verbindung und versuche es erneut.'
        else await refresh()
    }

    function saveOffer(draft) {
        const save = offer.value
            ? () => axios.patch(api.update.url(offerParams.value), draft)
            : () => axios.post(api.store.url(params.value), draft)
        return mutate(save, 'Dein Angebot ist online.', 'mine')
    }

    function endOffer() {
        return mutate(() => axios.delete(api.destroy.url(offerParams.value)), 'Angebot beendet.', 'mine')
    }

    function connect() {
        return mutate(() => axios.post(api.contact.url(offerParams.value)), 'Anfrage gesendet.', 'inbox')
    }

    async function decide(status) {
        const id = contact.value.id
        const message = {
            accepted: 'Ihr könnt jetzt miteinander chatten.',
            declined: 'Anfrage beendet.',
            closed: 'Kontakt beendet.',
        }[status]
        const updated = await mutate(() => axios.patch(api.decide.url(contactParams.value), { status }), message, 'inbox')
        if (updated && status === 'accepted' && !panel.value && tab.value === 'inbox'
            && market.value.contacts.some(item => item.id === id && item.status === 'accepted')) {
            open('contact', null, id)
        }
    }

    function review(scores) {
        return mutate(() => axios.post(api.review.url(contactParams.value), scores), 'Danke für deine Bewertung!')
    }

    function confirmLesson() {
        if (!contact.value?.can_confirm) return
        return mutate(() => axios.put(api.confirm.url(contactParams.value)), '', null, true)
    }

    function chooseDesign(theme) {
        return mutate(() => axios.put(api.design.url(params.value), { theme }), 'Dein Design ist aktiv.')
    }

    function report(reason) {
        return mutate(() => axios.post(api.report.url(offerParams.value), { reason }), 'Danke, die Schule prüft deine Meldung.')
    }

    function poll() {
        if (!document.hidden && market.value) refresh()
    }

    watch(school, () => {
        reset()
        refresh()
    }, { immediate: true, flush: 'sync' })

    onMounted(() => {
        timer = setInterval(poll, 30000)
        document.addEventListener('visibilitychange', poll)
    })
    onBeforeUnmount(() => {
        revision++
        clearInterval(timer)
        document.removeEventListener('visibilitychange', poll)
    })

    return {
        market, loading, busy, notice, problem, tab, panel, actionProblem, offer, contact,
        open, refresh, stale, logout, saveOffer, endOffer, connect, decide, review, report,
        showProgress, confirmLesson, chooseDesign,
    }
}

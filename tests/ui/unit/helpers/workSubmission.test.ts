import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import { workCollectionStudentStatus, workSubmissionStatus } from '@/helpers/workSubmission'
import WorkSubmissionStatus from '@/pages/admin/teaching/overview/components/WorkSubmissionStatus.vue'
import WorkCellStatus from '@/pages/admin/teaching/overview/components/WorkCellStatus.vue'
import { workCellStatuses, workEvaluationStatus } from '@/helpers/workCellStatus'

const now = Date.parse('2026-10-14T10:00:00Z')

it('counts only an active portal file for its own student, also after changing the return channel', () => {
    const file = { student_id: 12, id: 'upload', sha256: 'a'.repeat(64), submitted_at: '2026-10-14T08:00:00Z', withdrawn_at: null }
    const work = { id: 65, status: { submission_method: { channel: 'email' }, portal_submissions: [file] } }
    expect(workSubmissionStatus(work, 12, now)).toMatchObject({ state: 'received', label: expect.stringContaining('1 Datei') })
    expect(workSubmissionStatus(work, 13, now).state).toBe('unknown')
    expect(workSubmissionStatus({ ...work, status: { portal_submissions: [{ ...file, withdrawn_at: '2026-10-14T09:00:00Z' }] } }, 12, now).state).toBe('unknown')
})

it('counts a portal file for the members of its work group and not for another group', () => {
    const work = { id: 65, is_group_work: true, groups: [{ student_ids: [12, 13] }, { student_ids: [14, 15] }],
        status: { portal_submissions: [{ student_id: 12, id: 'upload', sha256: 'a'.repeat(64), submitted_at: '2026-10-14T08:00:00Z' }] } }
    expect(workSubmissionStatus(work, 12, now)).toMatchObject({ state: 'received' })
    expect(workSubmissionStatus(work, 13, now)).toMatchObject({ state: 'received' })
    expect(workSubmissionStatus(work, 14, now)).toMatchObject({ state: 'unknown' })
    expect(workSubmissionStatus({ ...work, groups: [{ student_ids: [12, 13] }, { student_ids: [12, 14] }] }, 13, now))
        .toMatchObject({ state: 'unknown' })
})

function fixture(state = 'received') {
    const record = { participant_id: 'person-12', record_checksum: 'a'.repeat(64), submission_state: state,
        evaluation_state: 'open', total_minor: null, email_collected_at: null, submission_note: '' }
    return { id: 65, teaching_course_id: 18, is_group_work: false,
        finish_until_date: '2026-10-07', finish_until_time: '12:00',
        groups: [{ student_ids: [12, 13], grade: '0' }],
        status: { assessment_json_imports: [{ student_id: 12, exercise_id: 'exercise-65', participant_id: 'person-12',
            record_checksum: record.record_checksum, imported_at: '2026-10-08T10:00:00Z', record }],
        assessment_json_packages: [], submission_checks: [] } } as any
}

function finalDownload() {
    const work = fixture('not_received')
    Object.assign(work.status.assessment_json_imports[0].record, { evaluation_state: 'complete', total_minor: 0 })
    work.status.assessment_json_packages.push({ exercise_id: 'exercise-65', imported_at: '2026-10-08T10:00:01Z',
        final_download: { exercise_id: 'exercise-65', download_checksum: 'b'.repeat(64),
            deadline_at: '2026-10-07T10:00:00Z', download_completed_at: '2026-10-08T09:00:00Z',
            scope: 'Gesicherter lokaler Postfachbestand', participants: [{ participant_id: 'person-12', submission_sha256: [] }] } })
    return work
}

function checkedWithoutSubmission() {
    const work = fixture('unresolved')
    work.finish_until_date = '2099-11-03'
    work.finish_until_time = '23:59'
    work.submission_check_status = { complete: false, student_ids: [12], checked_at: '2026-10-08T09:00:00Z',
        deadline_date: work.finish_until_date, deadline_time: work.finish_until_time }
    const coverage = ['guenther.kron@bildung.gv.at', 'guenther.kron@cdgym.at'].map(mailbox => ({ mailbox,
        scope: 'server_all_folders', verified: true, start_at: '2026-10-01T10:00:00Z', end_at: '2026-10-08T09:00:00Z', gaps: [] }))
    work.status.submission_checks = [{ check: { exercise_id: 'exercise-65', state: 'open', checked_at: '2026-10-08T09:00:00Z',
        coverage, unresolved_candidates: [], gaps: ['deadline_not_passed'], participants: [{ participant_id: 'person-12',
            available_at: '2026-10-01T10:00:00Z', email_result: 'not_found', other_result: 'not_received', gaps: [] }] } }]
    return work
}

describe('Collection dialog submission status', () => {
    it('shows an evidenced local result only for the unchanged released roster', () => {
        const work = fixture('unresolved')
        work.status.assessment_json_imports = []
        work.status.student_distribution = { published_at: '2026-10-01T10:00:00Z', student_ids: [12, 13] }
        work.collection_run = { work_id: 65, course_id: 18, completed_at: '2026-10-08T10:00:00Z',
            local_email_check: { checked_at: '2026-10-08T09:00:00Z', student_ids: [12, 13], server_complete: false } }
        const result = workCollectionStudentStatus(work, 12)
        expect(result.state).toBe('scoped_absence')
        expect(result.label).toContain('keine E-Mail im geprüften lokalen Bestand').toContain('Serversuche ist nicht bestätigt')
        work.status.student_distribution.student_ids = [12]
        expect(workCollectionStudentStatus(work, 12).state).toBe('unknown')
    })

    it('leaves an unchecked submission unknown and preserves positive evidence', () => {
        expect(workCollectionStudentStatus(fixture('unresolved'), 12).state).toBe('unknown')
        expect(workCollectionStudentStatus(fixture('received'), 12).state).toBe('received')
    })

    it('shows an evidenced absence at the check time before the deadline', () => {
        const result = workCollectionStudentStatus(checkedWithoutSubmission(), 12)
        expect(result.state).toBe('not_received')
        expect(result.label).toContain('Bis zur Prüfung am').toContain('08.10.2026')
    })

    it.each(['cache', 'missing mailbox', 'person gap', 'other way', 'contradictory receipt', 'global gap'])
        ('does not claim an absence for %s', change => {
            const work = checkedWithoutSubmission()
            const check = work.status.submission_checks[0].check
            if (change === 'cache') check.coverage[0].scope = 'local_cache'
            if (change === 'missing mailbox') check.coverage.pop()
            if (change === 'person gap') check.participants[0].gaps.push('unresolved')
            if (change === 'other way') check.participants[0].other_result = 'unresolved'
            if (change === 'global gap') check.gaps.push('unresolved_candidates')
            if (change === 'contradictory receipt') work.status.assessment_json_imports[0].record.submission_state = 'received'
            expect(workCollectionStudentStatus(work, 12).state).toBe('unknown')
        })

    it('identifies a local-only absence as limited to that local evidence', () => {
        const result = workCollectionStudentStatus(finalDownload(), 12)
        expect(result.state).toBe('scoped_absence')
        expect(result.label).toContain('Keine Aussage über eine vollständige Serversuche')
    })
})

function withProvision(work, method = 'download_release') {
    const sha256 = 'd'.repeat(64)
    work.status.dispatch_logs = [{ origin: 'provision_import', purpose: 'provision', sha256 }]
    work.status.provision_events = [{ origin: 'provision_import', student_id: 12, participant_id: 'person-12',
        exercise_id: 'exercise-65', method, available_at: '2026-10-01T10:00:00Z', log_sha256: sha256,
        evidence_sha256: ['e'.repeat(64)] }]
    return work
}

describe('Personal work submission evidence', () => {
    it.each(['open', 'partial', 'complete'])('shows a received submission green with %s evaluation, independently of points', state => {
        const work = fixture()
        Object.assign(work.status.assessment_json_imports[0].record, { evaluation_state: state, total_minor: state === 'complete' ? 0 : null })
        expect(workSubmissionStatus(work, '12', now)).toMatchObject({ state: 'received', color: 'success' })
    })

    it('labels collection time as collection and preserves an evidenced late-submission note', () => {
        const work = fixture()
        Object.assign(work.status.assessment_json_imports[0].record, {
            email_collected_at: '2026-10-08T09:00:00Z', submission_note: 'Abgabe verspätet eingegangen.' })
        const status = workSubmissionStatus(work, 12, now)
        expect(status.color).toBe('success')
        expect(status.label).toContain('Abgabe eingesammelt: 08.10.2026, 11:00 Uhr').toContain('Abgabe verspätet eingegangen.')
    })

    it('does not infer late submission from a collection after the deadline', () => {
        const work = fixture()
        work.status.assessment_json_imports[0].record.email_collected_at = '2026-10-08T09:00:00Z'
        expect(workSubmissionStatus(work, 12, now).label).not.toContain('verspätet')
    })

    it.each(['unresolved', 'not_received'])('keeps %s neutral without a confirmed negative proof, even for zero points', state => {
        const work = fixture(state)
        work.status.assessment_json_imports[0].record.total_minor = 0
        expect(workSubmissionStatus(work, 12, now)).toMatchObject({ state: 'unknown', color: 'orange-darken-2' })
    })

    it('does not turn task provision, dispatch or result notifications into submission evidence', () => {
        const work = fixture()
        work.status.assessment_json_imports = []
        Object.assign(work.status, { provision_imports: [{ student_id: 12, available_at: '2026-10-01T10:00:00Z' }],
            dispatch_notifications: [{ student_id: 12, purpose: 'tasks' }, { student_id: 12, purpose: 'results' }] })
        expect(workSubmissionStatus(work, 12, now).state).toBe('unknown')
    })

    it('does not share an individual receipt with group peers or an enrollment id', () => {
        const work = fixture()
        work.is_group_work = true
        expect(workSubmissionStatus(work, 12, now).state).toBe('received')
        expect(workSubmissionStatus(work, 13, now).state).toBe('unknown')
        expect(workSubmissionStatus(work, 999, now).state).toBe('unknown')
        work.groups = [{ student_ids: [13] }]
        expect(workSubmissionStatus(work, 12, now).state).toBe('unknown')
    })

    it.each(['missing student', 'wrong participant', 'wrong checksum'])('rejects an incomplete person binding: %s', change => {
        const work = fixture()
        const receipt = work.status.assessment_json_imports[0]
        if (change === 'missing student') receipt.student_id = null
        if (change === 'wrong participant') receipt.participant_id = 'person-13'
        if (change === 'wrong checksum') receipt.record_checksum = 'c'.repeat(64)
        expect(workSubmissionStatus(work, 12, now).state).toBe('unknown')
    })

    it('shows the validated local final-download absence red while an overall server check is still open', () => {
        const work = finalDownload()
        work.submission_check_status = { complete: false }
        const status = workSubmissionStatus(work, 12, now)
        expect(status).toMatchObject({ state: 'not_received', color: 'error' })
        expect(status.label).toContain('lokalen Abschlussdownload').toContain('Gesicherter lokaler Postfachbestand')
            .toContain('Keine Aussage über eine vollständige Serversuche')
    })

    it.each(['changed deadline', 'missing deadline', 'other person', 'other exercise', 'older package', 'has files'])
        ('keeps final-download absence neutral for %s', change => {
            const work = finalDownload()
            const packageReceipt = work.status.assessment_json_packages[0]
            if (change === 'changed deadline') work.finish_until_time = '13:00'
            if (change === 'missing deadline') work.finish_until_time = null
            if (change === 'other person') packageReceipt.final_download.participants[0].participant_id = 'person-13'
            if (change === 'other exercise') packageReceipt.final_download.exercise_id = 'exercise-66'
            if (change === 'older package') packageReceipt.imported_at = '2026-10-08T09:00:00Z'
            if (change === 'has files') packageReceipt.final_download.participants[0].submission_sha256 = ['c'.repeat(64)]
            expect(workSubmissionStatus(work, 12, now).state).toBe('unknown')
        })

    it('uses a server-validated completed check and the exact participant rather than global completeness alone', () => {
        const work = fixture('not_received')
        work.submission_check_status = { complete: true, student_ids: [12], checked_at: '2026-10-08T09:00:00Z',
            deadline_date: '2026-10-07', deadline_time: '12:00' }
        work.status.submission_checks = [{ check: { kind: 'schooltool.submission_checkv2', exercise_id: 'exercise-65',
            state: 'complete', checked_at: '2026-10-08T09:00:00Z', participants: [{ participant_id: 'person-12',
                available_at: '2026-10-01T10:00:00Z', email_result: 'not_found', other_result: 'not_received' }] } }]
        expect(workSubmissionStatus(work, 12, now)).toMatchObject({ state: 'not_received', color: 'error' })
        expect(workSubmissionStatus(work, 12, now).label).toContain('abgeschlossener Abgabeprüfung')
        work.status.submission_checks[0].check.participants[0].email_result = 'unresolved'
        expect(workSubmissionStatus(work, 12, now).state).toBe('unknown')
        work.status.submission_checks[0].check.participants[0].email_result = 'not_found'
        work.submission_check_status.complete = false
        expect(workSubmissionStatus(work, 12, now).state).toBe('unknown')
    })

    it('preserves an explicit teacher decision as its own bounded evidence', () => {
        const work = fixture('not_received')
        work.status.assessment_json_packages = [{ exercise_id: 'exercise-65', imported_at: '2026-10-08T10:00:01Z',
            teacher_absence_decision: { exercise_id: 'exercise-65', decision_checksum: 'b'.repeat(64),
                deadline_at: '2026-10-07T10:00:00Z', decided_at: '2026-10-08T09:00:00Z', participant_ids: ['person-12'] } }]
        expect(workSubmissionStatus(work, 12, now).label).toContain('ausdrücklicher Lehrkraftentscheidung')
    })

    it('refreshes the accessible icon when a newer received record replaces a confirmed absence', async () => {
        const wrapper = mount(WorkSubmissionStatus, { props: { work: finalDownload(), studentId: 12, now } })
        try {
            expect(wrapper.get('[aria-label]').attributes('color')).toBe('error')
            await wrapper.setProps({ work: fixture() })
            const icon = wrapper.get('[aria-label]')
            expect(icon.attributes('color')).toBe('success')
            expect(icon.attributes('title')).toBe(icon.attributes('aria-label'))
            await wrapper.setProps({ studentId: 13 })
            expect(wrapper.get('[aria-label]').attributes('color')).toBe('orange-darken-2')
        } finally { wrapper.unmount() }
    })
})

describe('Personal table status icon sequence', () => {
    const sequence = wrapper => wrapper.findAll('[data-work-status], [data-submission-state]')
        .map(icon => icon.attributes('data-work-status') || 'download')

    it('renders four unknown phases orange in output, submission, evaluation, notification order', () => {
        const work = fixture('unresolved')
        const wrapper = mount(WorkCellStatus, { props: { work, studentId: 12, now } })
        try {
            expect(sequence(wrapper)).toEqual(['tasks', 'download', 'evaluation', 'results'])
            expect(wrapper.findAll('[aria-label]').map(icon => icon.attributes('color')))
                .toEqual(['orange-darken-2', 'orange-darken-2', 'orange-darken-2', 'orange-darken-2'])
            expect(wrapper.get('[data-work-status="tasks"]').attributes('aria-label')).toContain('kein bestätigter E-Mail-Versand')
            expect(wrapper.get('[data-submission-state]').attributes('aria-label')).toContain('ungeklärt')
            expect(wrapper.get('[data-work-status="results"]').attributes('aria-label')).toContain('kein bestätigter E-Mail-Versand')
            expect(wrapper.findAll('[role="img"]')).toHaveLength(4)
            expect(wrapper.findAll('[aria-hidden="false"]')).toHaveLength(4)
        } finally { wrapper.unmount() }
    })

    it.each(['download_release', 'direct_issue'])('shows %s availability with a green folder separately from submission', method => {
        const work = withProvision(fixture('unresolved'), method)
        const wrapper = mount(WorkCellStatus, { props: { work, studentId: 12, now } })
        try {
            expect(sequence(wrapper)).toEqual(['tasks', 'download', 'evaluation', 'results'])
            const icon = wrapper.get('[data-work-status="tasks"]')
            expect(icon.attributes('color')).toBe('success')
            expect(icon.attributes('aria-label')).toContain(method === 'download_release' ? 'Aufgabe zum Download bereitgestellt' : 'Direkt ausgegeben')
            expect(icon.attributes('aria-label')).toContain('01.10.2026').toContain('12:00 Uhr')
            expect(icon.attributes('aria-label')).toContain(method === 'download_release' ? 'tatsächlicher Download nicht bekannt' : 'Download oder Empfang nicht bestätigt')
            expect(icon.attributes('aria-label')).not.toContain('heruntergeladen')
            expect(icon.attributes('aria-label')).not.toContain('Abgabe liegt vor')
            expect(icon.attributes('icon')).toBe('mdi-folder-open-outline')
            expect(wrapper.find('[icon="mdi-file-send-outline"]').exists()).toBe(false)
            expect(wrapper.get('[data-submission-state]').attributes('color')).toBe('orange-darken-2')
        } finally { wrapper.unmount() }
    })

    it.each(['received', 'not_received'])('gives actual %s evidence priority over task availability', state => {
        const work = withProvision(state === 'received' ? fixture() : finalDownload())
        const status = workSubmissionStatus(work, 12, now)
        expect(status.state).toBe(state)
        expect(status.color).toBe(state === 'received' ? 'success' : 'error')
        expect(status.label).toContain(state === 'received' ? 'Abgabe liegt vor' : 'lokalen Abschlussdownload')
        expect(status.label).not.toContain('Zum Download bereitgestellt')
    })

    it('keeps an unproven absence orange even when task availability is confirmed', () => {
        const work = fixture('not_received')
        expect(workSubmissionStatus(work, 12, now).state).toBe('unknown')
        expect(workSubmissionStatus(withProvision(work), 12, now).state).toBe('unknown')
    })

    it.each(['other student', 'missing source', 'missing participant', 'group peer', 'removed member'])
        ('never borrows availability for %s', change => {
            const work = withProvision(fixture('unresolved'))
            let studentId = 12
            if (change === 'other student') studentId = 999
            if (change === 'missing source') work.status.dispatch_logs = []
            if (change === 'missing participant') work.status.provision_events[0].participant_id = null
            if (change === 'group peer') { work.is_group_work = true; studentId = 13 }
            if (change === 'removed member') { work.is_group_work = true; work.groups[0].student_ids = [13] }
            const wrapper = mount(WorkCellStatus, { props: { work, studentId, now } })
            try {
                expect(sequence(wrapper)).toEqual(['tasks', 'download', 'evaluation', 'results'])
                expect(wrapper.get('[data-submission-state]').attributes('color')).toBe('orange-darken-2')
            } finally { wrapper.unmount() }
        })

    it('keeps real task and result mail evidence green and preserves a separately confirmed absence red', () => {
        const work = withProvision(finalDownload())
        work.status.dispatch_notifications = ['tasks', 'results'].map(purpose => {
            const log = { origin: 'dispatch_import', purpose, sha256: purpose === 'tasks' ? 'b'.repeat(64) : 'c'.repeat(64) }
            work.status.dispatch_logs.push(log)
            return { origin: 'dispatch_import', purpose, student_id: 12, log_sha256: log.sha256, sent_at: '2026-10-08T10:00:00Z' }
        })
        const wrapper = mount(WorkCellStatus, { props: { work, studentId: 12, now } })
        try {
            expect(sequence(wrapper)).toEqual(['tasks', 'download', 'evaluation', 'results'])
            expect(wrapper.findAll('[aria-label]').map(icon => icon.attributes('color'))).toEqual(['success', 'error', 'success', 'success'])
        } finally { wrapper.unmount() }
    })

    it.each(['test', 'prepared', 'scheduled', 'unconfirmed'])('keeps %s mail orange without claiming confirmed transmission', mode => {
        const work = fixture('unresolved')
        const log = { origin: 'dispatch_import', purpose: 'tasks', sha256: 'b'.repeat(64) }
        work.status.dispatch_logs = [log]
        work.status.dispatch_attempts = [{ origin: 'dispatch_import', purpose: 'tasks', student_id: 12, mode,
            log_sha256: log.sha256, planned_at: '2026-10-01T10:00:00Z' }]
        const wrapper = mount(WorkCellStatus, { props: { work, studentId: 12, now } })
        try {
            expect(wrapper.get('[data-work-status="tasks"]').attributes('color')).toBe('orange-darken-2')
            expect(wrapper.get('[data-work-status="tasks"]').attributes('aria-label')).not.toContain('Aufgaben per E-Mail versandt')
        } finally { wrapper.unmount() }
    })

    it.each(['tasks', 'results'])('replaces the %s clock only with saved send evidence for that recipient', async purpose => {
        const work = fixture()
        const log = { origin: 'dispatch_import', purpose, sha256: 'b'.repeat(64) }
        const scheduled = { origin: 'dispatch_import', purpose, student_id: 12, mode: 'scheduled',
            log_sha256: log.sha256, planned_at: '2026-10-01T10:00:00Z', sent_at: null }
        work.status.dispatch_logs = [log]
        work.status.dispatch_attempts = [scheduled]
        const wrapper = mount(WorkCellStatus, { props: { work, studentId: 12, now } })

        try {
            const status = () => wrapper.get(`[data-work-status="${purpose}"]`)
            expect(workCellStatuses(work, 12, now).find(item => item.purpose === purpose)?.state).toBe('scheduled')
            expect(status().attributes('icon')).toBe('mdi-clock-outline')
            expect(status().attributes('aria-label')).toContain('01.10.2026 um 12:00 Uhr. Versand noch nicht bestätigt.')

            const notification = { ...scheduled, student_id: 13, sent_at: '2026-10-01T10:00:04Z' }
            const partial = { ...work, status: { ...work.status, dispatch_notifications: [notification] } }
            await wrapper.setProps({ work: partial })
            expect(status().attributes('icon')).toBe('mdi-clock-outline')

            const sent = { ...partial, status: { ...partial.status, dispatch_notifications: [{ ...notification, student_id: 12 }] } }
            await wrapper.setProps({ work: sent })
            expect(workCellStatuses(sent, 12, now).find(item => item.purpose === purpose)?.state).toBe('sent')
            expect(status().attributes('color')).toBe('success')
            expect(status().attributes('icon')).not.toBe('mdi-clock-outline')
            expect(status().attributes('aria-label')).not.toContain('geplant')

            await wrapper.setProps({ work: { ...sent, status: { ...sent.status, dispatch_logs: [] } } })
            expect(status().attributes('color')).toBe('orange-darken-2')
        } finally { wrapper.unmount() }
    })
})

describe('Personal evaluation completion evidence', () => {
    it.each(['open', 'partial', null])('does not infer completion from points when the evaluation is %s', state => {
        const work = fixture()
        Object.assign(work.status.assessment_json_imports[0].record, { evaluation_state: state, total_minor: 450,
            evaluation_completed_at: '2026-10-08T10:00:00Z' })
        expect(workEvaluationStatus(work, 12, now).color).toBe('orange-darken-2')
    })

    it('shows a completed zero-point assessment green and uses its actual completion timestamp', () => {
        const work = fixture()
        Object.assign(work.status.assessment_json_imports[0].record, { evaluation_state: 'complete', total_minor: 0,
            evaluation_completed_at: '2026-10-08T10:00:00Z' })
        expect(workEvaluationStatus(work, 12, now)).toMatchObject({ state: 'complete', color: 'success' })
        expect(workEvaluationStatus(work, 12, now).label).toContain('Bewertung abgeschlossen').toContain('08.10.2026, 12:00 Uhr')
        expect(workEvaluationStatus(work, 13, now).color).toBe('orange-darken-2')
    })

    it('describes confirmed absence assessment without claiming that a submitted work was corrected', () => {
        const work = finalDownload()
        expect(workEvaluationStatus(work, 12, now).label).toContain('Bestätigte Nichtabgabe abschließend beurteilt')
            .toContain('keine eingegangene Arbeit korrigiert')
        work.finish_until_time = '13:00'
        expect(workEvaluationStatus(work, 12, now).color).toBe('orange-darken-2')
    })

    it('does not invent a correction from a confirmed absence when the evaluation remains open', () => {
        const work = finalDownload()
        work.status.assessment_json_imports[0].record.evaluation_state = 'open'
        expect(workEvaluationStatus(work, 12, now)).toMatchObject({ state: 'open', color: 'orange-darken-2' })
    })

    it('does not infer a collection from received alone, but describes file-backed final inventory when present', () => {
        const work = fixture()
        expect(workSubmissionStatus(work, 12, now).label).not.toContain('eingesammelt')
        expect(workSubmissionStatus(work, 12, now).label).not.toContain('Gesicherter')
        work.status.assessment_json_packages = finalDownload().status.assessment_json_packages
        work.status.assessment_json_packages[0].final_download.participants[0].submission_sha256 = ['e'.repeat(64)]
        expect(workSubmissionStatus(work, 12, now).label).toContain('Gesicherter lokaler Abschlussbestand: 08.10.2026, 11:00 Uhr')
    })

    it('refreshes each separate phase when an available task is submitted and later evaluated', async () => {
        const work = withProvision(fixture('unresolved'))
        const wrapper = mount(WorkCellStatus, { props: { work, studentId: 12, now } })
        try {
            expect(wrapper.get('[data-submission-state]').attributes('color')).toBe('orange-darken-2')
            await wrapper.setProps({ work: withProvision(fixture()) })
            expect(wrapper.get('[data-submission-state]').attributes('aria-label')).toContain('Abgabe liegt vor')
            expect(wrapper.get('[data-evaluation-state]').attributes('color')).toBe('orange-darken-2')
            const evaluated = withProvision(fixture())
            evaluated.status.assessment_json_imports[0].record.evaluation_state = 'complete'
            await wrapper.setProps({ work: evaluated })
            expect(wrapper.get('[data-evaluation-state]').attributes('color')).toBe('success')
            expect(wrapper.get('[data-work-status="results"]').attributes('color')).toBe('orange-darken-2')
        } finally { wrapper.unmount() }
    })
})

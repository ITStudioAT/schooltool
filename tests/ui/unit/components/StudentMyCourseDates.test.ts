import { describe, expect, it } from 'vitest'
import MyCourse from '@/pages/homepage/student/overview/myCourse/MyCourse.vue'

describe('Student MyCourse semester dates', () => {
    it('uses the official date and falls back to the teacher date when the schoolyear has none', () => {
        const semesterBoundary = (MyCourse as any).computed.semesterBoundary
        const course = { sem_2_start: '2027-02-15', teacher_count_for_semester_2_date: '2027-03-01' }

        expect(semesterBoundary.call({ course })).toBe('2027-02-15')
        expect(semesterBoundary.call({ course: { ...course, sem_2_start: null } })).toBe('2027-03-01')
    })
})

describe('Student MyCourse date materials', () => {
    const groups = (MyCourse as any).methods.dateMaterialAttachmentGroups

    it('keeps link order within material types and retains unclassified attachments without a label', () => {
        const explanation = { id: 1, explanation_key: 'binary-to-decimal', preview_url: '/learning-materials/course/1' }
        const pdf = { id: 2, mime_type: 'application/pdf', preview_url: '/attachments/2/preview' }
        const otherLink = { id: 3, preview_url: 'https://example.test/worksheet' }
        const download = { id: 4, preview_url: '/attachments/4/preview', download_url: '/attachments/4/download' }
        const anotherExplanation = { id: 5, explanation_key: 'decimal-to-binary', preview_url: '/learning-materials/course/5' }
        const missingFile = { id: 6, mime_type: 'application/pdf' }

        expect(groups([explanation, pdf, otherLink, download, anotherExplanation, missingFile])).toEqual([
            { id: 'materials', label: 'Lernmaterialien', attachments: [pdf, download] },
            { id: 'interactive', label: 'Interaktive Erklärungen', attachments: [explanation, anotherExplanation] },
            { id: 'other', attachments: [otherLink, missingFile] },
        ])
    })

    it('omits empty groups for dates with just one kind of attachment or none', () => {
        expect(groups([{ explanation_key: 'decimal-to-binary', preview_url: '/learning-materials/course/1' }])
            .map(group => group.label)).toEqual(['Interaktive Erklärungen'])
        expect(groups([])).toEqual([])
    })
})

describe('Student MyCourse date ranges', () => {
    const { computed, methods } = MyCourse as any

    it('keeps today and future dates visible, with past dates most recent first', () => {
        const filteredDates = [
            { id: 1, date: '2026-12-01' },
            { id: 2, date: '2026-12-07', status: ['free'] },
            { id: 3, date: '2026-12-08' },
            { id: 4, date: '2026-12-09', status: ['entfaellt'] },
            { id: 5, date: null },
        ]
        const groups = computed.courseDatesByRange.call({
            filteredDates,
            schoolToday: '2026-12-08',
            normalizeDateKey: methods.normalizeDateKey,
            isDatePast: methods.isDatePast,
            isDateToday: methods.isDateToday,
        })

        expect(groups.upcoming).toEqual(filteredDates.slice(2))
        expect(groups.past).toEqual([filteredDates[1], filteredDates[0]])
        expect(groups.pastAndToday).toEqual([filteredDates[2], filteredDates[1], filteredDates[0]])
    })

    it('defaults to past dates including today and respects explicit range selections', () => {
        expect(computed.activeDateRange.call({ dateRange: null })).toBe('pastAndToday')
        expect(computed.activeDateRange.call({ dateRange: 'upcoming' })).toBe('upcoming')
        expect(computed.activeDateRange.call({ dateRange: 'past' })).toBe('past')
    })

    it('shows school-local time and keeps school hours as the fallback', () => {
        expect(methods.courseDateTimeLabel({
            starts_at: '2026-12-08T07:45:00Z', ends_at: '2026-12-08T09:30:00Z', hours: [1, 2],
        })).toBe('08:45–10:30 Uhr (1, 2. Std.)')
        expect(methods.courseDateTimeLabel({ hours: [1, 2] })).toBe('1, 2. Std.')
    })
})

describe('Student MyCourse date status display', () => {
    it.each([
        ['present', 'Anwesend', 'success'],
        ['absent', 'Abwesend', 'error'],
    ])('labels own attendance %s without assuming presence', (attendanceStatus, label, color) => {
        const context = {
            hasFreeStatus: (MyCourse as any).methods.hasFreeStatus,
            isDatePast: () => true,
            isDateToday: () => false,
        }

        const indicator = (MyCourse as any).methods.dateAttendanceIndicator.call(context, {
            date: '2026-09-09', status: [], attendance_status: attendanceStatus,
        })

        expect(indicator).toMatchObject({ label, color })
    })

    it.each([null, undefined])('hides unrecorded attendance %s', (attendanceStatus) => {
        const indicator = (MyCourse as any).methods.dateAttendanceIndicator.call({
            hasFreeStatus: () => false,
        }, { attendance_status: attendanceStatus })

        expect(indicator).toBeNull()
    })

    it('shows recorded attendance for today', () => {
        const indicator = (MyCourse as any).methods.dateAttendanceIndicator.call({
            hasFreeStatus: () => false,
            isDatePast: () => false,
            isDateToday: () => true,
        }, { attendance_status: 'absent' })

        expect(indicator?.label).toBe('Abwesend')
    })

    it.each([
        ['present', 'Anwesend'],
        ['absent', 'Abwesend'],
        [null, undefined],
    ])('shows future lesson attendance %s instead of hiding the status', (attendanceStatus, label) => {
        const indicator = (MyCourse as any).methods.dateAttendanceIndicator.call({
            hasFreeStatus: () => false,
            isDatePast: () => false,
            isDateToday: () => false,
        }, { date: '2099-09-15', status: [], attendance_status: attendanceStatus })

        expect(indicator?.label).toBe(label)
    })

    it.each([
        [true, ['free']],
        [true, ['entfaellt']],
    ])('hides attendance for cancelled dates (%s, %s)', (isPast, status) => {
        const indicator = (MyCourse as any).methods.dateAttendanceIndicator.call({
            hasFreeStatus: (MyCourse as any).methods.hasFreeStatus,
            isDatePast: () => isPast,
            isDateToday: () => false,
        }, { date: '2026-09-15', status, attendance_status: 'present' })

        expect(indicator).toBeNull()
    })

    it('treats entfaellt status as free-like status', () => {
        const hasFreeStatus = (MyCourse as any).methods.hasFreeStatus.call({}, ['entfaellt'])

        expect(hasFreeStatus).toBe(true)
    })

    it('returns free row class for entfaellt status', () => {
        const ctx = {
            hasFreeStatus: (MyCourse as any).methods.hasFreeStatus,
        }
        const rowClass = (MyCourse as any).methods.getDateStatusClass.call(ctx, ['entfaellt'])

        expect(rowClass).toBe('date-row--free')
    })

    it('recognizes today date entries', () => {
        const methods = (MyCourse as any).methods
        const ctx = {
            normalizeDateKey: methods.normalizeDateKey,
            schoolToday: '2026-12-08',
        }
        const isToday = methods.isDateToday.call(ctx, '2026-12-08')

        expect(isToday).toBe(true)
    })

    it('does not mark other dates as today', () => {
        const methods = (MyCourse as any).methods
        const ctx = {
            normalizeDateKey: methods.normalizeDateKey,
            schoolToday: '2026-12-08',
        }
        const isToday = methods.isDateToday.call(ctx, '2026-12-07')

        expect(isToday).toBe(false)
    })

    it('recognizes past date entries', () => {
        const methods = (MyCourse as any).methods
        const ctx = {
            normalizeDateKey: methods.normalizeDateKey,
            schoolToday: '2026-12-08',
        }
        const isPast = methods.isDatePast.call(ctx, '2026-12-07')

        expect(isPast).toBe(true)
    })

    it('displays the cancelled status when an exam is cancelled', () => {
        const methods = (MyCourse as any).methods
        expect(methods.getDateStatusClass.call({ hasFreeStatus: methods.hasFreeStatus }, ['pruefung', 'entfaellt']))
            .toBe('date-row--free')
    })
})

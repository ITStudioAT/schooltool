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

describe('Student MyCourse date scroll target', () => {
    const methods = (MyCourse as any).methods
    const today = '2026-12-08'
    const now = new Date('2026-12-08T09:10:00+01:00')

    function targetIndex(filteredDates: { date: string; status?: string[]; starts_at?: string; ends_at?: string }[], at = now) {
        return methods.dateScrollTargetIndex.call({
            filteredDates,
            normalizeDateKey: methods.normalizeDateKey,
            hasFreeStatus: methods.hasFreeStatus,
        }, at)
    }

    it('prefers the running lesson to an earlier displayed lesson and skips cancelled ones', () => {
        const running = {
            date: today,
            starts_at: '2026-12-08T09:00:00+01:00',
            ends_at: '2026-12-08T09:45:00+01:00',
        }

        expect(targetIndex([{ date: today }, { ...running, status: ['entfaellt'] }, running])).toBe(2)
    })

    it('uses the first eligible lesson today when none is running', () => {
        expect(targetIndex([
            { date: today, status: ['free'] },
            { date: today },
            { date: today, starts_at: '2026-12-08T08:00:00+01:00', ends_at: now.toISOString() },
        ])).toBe(1)
    })

    it('chooses the most recent past lesson from the filtered list without reordering it', () => {
        expect(targetIndex([
            { date: '2026-12-04' },
            { date: '2026-12-02' },
            { date: '2026-12-04' },
            { date: '2026-12-07', status: ['free'] },
            { date: today, status: ['entfällt'] },
            { date: '2026-12-09' },
        ])).toBe(0)
    })

    it('uses the school day at midnight in Vienna', () => {
        expect(targetIndex([{ date: '2026-12-07' }, { date: today }], new Date('2026-12-07T23:10:00Z'))).toBe(1)
    })

    it('leaves future-only and empty lists at their normal starting position', () => {
        expect(targetIndex([{ date: '2026-12-09' }])).toBe(-1)
        expect(targetIndex([])).toBe(-1)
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

    it('returns green icon color for entfaellt status', () => {
        const ctx = {
            hasFreeStatus: (MyCourse as any).methods.hasFreeStatus,
            isDatePast: () => false,
        }
        const color = (MyCourse as any).methods.getDateIconColor.call(ctx, '2099-03-01', ['entfaellt'])

        expect(color).toBe('#4caf50')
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

    it('uses a checked icon for past date entries', () => {
        const methods = (MyCourse as any).methods
        const icon = methods.getDateLeadingIcon.call({
            isDatePast: () => true,
        }, '2026-03-01')

        expect(icon).toBe('mdi-check-circle')
    })

    it('uses green icon color for past date entries', () => {
        const methods = (MyCourse as any).methods
        const color = methods.getDateIconColor.call({
            isDatePast: () => true,
            hasFreeStatus: methods.hasFreeStatus,
        }, '2026-03-01', ['pruefung'])

        expect(color).toBe('#4caf50')
    })
})

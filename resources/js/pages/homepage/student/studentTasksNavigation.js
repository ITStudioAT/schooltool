import { numberSystemLoginReturn } from '@/pages/components/numberSystems/numberSystemLoginReturn'

function positiveId(value) {
    return typeof value === 'string' && /^[1-9]\d{0,18}$/.test(value) ? value : null
}

export const studentTasksCourse = positiveId

export function studentTasksUrl(course, path = '/student/overview') {
    const courseId = studentTasksCourse(course)
    return `${path}?panel=tasks${courseId ? `&course=${courseId}` : ''}`
}

export function studentLoginReturn(query) {
    if (query?.next === 'nachhilfe' && typeof query.school === 'string' && query.school.trim()) {
        return {
            path: '/homepage/nachhilfe',
            query: {
                school: query.school.trim(),
                ...(typeof query.layout === 'string' ? { layout: query.layout } : {}),
                ...(query.offer === 'new' || positiveId(query.offer) ? { offer: query.offer } : {}),
            },
        }
    }

    return query?.panel === 'tasks' ? studentTasksUrl(query.course) : numberSystemLoginReturn(query)
}

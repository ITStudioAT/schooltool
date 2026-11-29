export const networkQuestionSections = [
    { id: 'device', label: 'Fragen zu Geräten', pointsLabel: 'Gerätefragen' },
    { id: 'additional', label: 'Weitere Fragen', pointsLabel: 'weitere Fragen' },
]

export function answerMap(answers) {
    return Object.fromEntries(answers.map(({ question_id: id, answer }) => [id, answer ?? '']))
}

export function networkTestStatusAt(test, now) {
    if (!test.starts_at || !Number.isFinite(now)) return test.status
    if (now < Date.parse(test.starts_at)) return 'scheduled'
    return now >= Date.parse(test.ends_at) ? 'ended' : 'running'
}

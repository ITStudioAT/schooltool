export function workAssessmentPoints(work, date, assessment, assessmentRun) {
    const preparation = assessment?.status === 'found' && assessment.preparation?.status === 'ready' ? assessment.preparation : null
    const groupDates = [...new Set((work.groups || []).map(group => group.date).filter(Boolean))]
    const assessmentDate = date || work.date_for_all_groups || (groupDates.length === 1 ? groupDates[0] : '')
    const bindings = work.status?.multiple_choice_tests || {}
    const testIds = [...new Set([bindings[assessmentDate], bindings.all]
        .filter(binding => binding?.test_id && String(binding.work_id) === String(work.id)).map(binding => String(binding.test_id)))]
    const tests = testIds.map(id => work.multiple_choice_test_details?.[id] || {})
    const run = assessmentRun ?? work.assessment_run
    const runPoints = run?.state === 'completed' && run.date === assessmentDate && assessment?.status !== 'missing' && !assessment?.deletionPending
        ? run.assignment_points : null
    const assignment = preparation?.components?.aufgabenblatt
    const folderMc = preparation?.components?.multiple_choice
    const usable = value => Number.isFinite(value) && value >= 0
    const assignmentPoints = usable(assignment?.points) ? assignment.points : usable(runPoints) ? runPoints : null
    const release = work.status?.student_distribution
    const assignmentReady = assessment?.assignmentStatus === 'ready' || preparation?.document_sections?.includes('Angaben')
        || !!release?.instructions?.trim() || !!release?.file_ids?.length
    const hasAssignment = assignment?.included === true || assignmentPoints !== null || assignmentReady
    const noAssignment = assignment?.included === false && !hasAssignment
    const hasMc = tests.length > 0 || folderMc?.included === true
    const mcPoints = tests.length > 0 && tests.every(test => usable(test.points))
        ? tests.reduce((sum, test) => sum + test.points, 0)
        : tests.length <= 1 && folderMc?.included && usable(folderMc.points) ? folderMc.points : null
    const total = (noAssignment || assignmentPoints !== null) && (!hasMc || mcPoints !== null)
        ? (assignmentPoints ?? 0) + (mcPoints ?? 0) : null

    return { preparation, tests, folderMc, assignmentReady, hasAssignment, noAssignment, assignmentPoints, hasMc, mcPoints, total }
}

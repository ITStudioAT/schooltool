import { describe, expect, it } from 'vitest'
import { simulationSignBalance, simulationStructure } from '@/helpers/gradingSimulation'

describe('grading simulation with a custom sign scale', () => {
    const entry = {
        id: 1,
        properties_mode: 'plus_minus',
        sign_scale: [
            { property: '++', evaluation: 1.5 },
            { property: '2+', evaluation: 2 },
            { property: '2−', evaluation: -2 },
            { property: '0', evaluation: 0.25 },
        ],
    }

    it('uses the configured value before the historical meaning of a free label', () => {
        expect(simulationSignBalance({ entries: [entry] }, { 1: ['++', '2+', '2−', '0'] }))
            .toEqual({ numerator: 7n, denominator: 4n })
    })

    it('still resolves unconfigured historical signs without changing the fixed single signs', () => {
        expect(simulationSignBalance({ entries: [entry] }, { 1: ['--', '~', '+', '−'] }))
            .toEqual({ numerator: -3n, denominator: 2n })
    })
})

function pointsEntry(id: number, maximumPoints: number | string | null, overrides: Record<string, unknown> = {}) {
    return {
        id,
        category: 'Benotung',
        has_properties: true,
        properties_mode: 'points',
        maximum_points: maximumPoints,
        ...overrides,
    }
}

function pointsPart(id: number, entries: unknown[], overrides: Record<string, unknown> = {}) {
    return {
        id,
        gradingPartId: id,
        is_required: true,
        points_assessment_mode: 'sum_percent',
        entries,
        ...overrides,
    }
}

function gradePart(id: number, entryId: number) {
    return {
        id,
        gradingPartId: id,
        is_required: true,
        points_assessment_mode: 'grade_each',
        entries: [{
            id: entryId,
            category: 'Benotung',
            has_properties: true,
            properties_mode: 'grades',
            standard_grade_occurrences: { mode: 'single' },
        }],
    }
}

describe('grading simulation for explicit points group rules', () => {
    it('treats exact 50 percent as Note 4 for at_50 and Note 5 for over_50', () => {
        const parts = [
            pointsPart(1, [pointsEntry(11, 10)]),
            pointsPart(2, [pointsEntry(21, 30)]),
        ]
        const values = { 11: ['5'], 21: ['15'] }

        const at50 = simulationStructure(parts, [{ id: 'g', part_ids: [1, 2], preset_pass_threshold: 'at_50' }], null, values)
        expect(at50.groups.g).toBe('4')
        expect(at50.groupSteps.g).toBe('20 / 40 Punkte · 50 % → Note 4')

        const over50 = simulationStructure(parts, [{ id: 'g', part_ids: [1, 2], calculation_type: 'preset', preset_pass_threshold: 'over_50' }], null, values)
        expect(over50.groups.g).toBe('5')
        expect(over50.groupSteps.g).toBe('20 / 40 Punkte · 50 % → Note 5')

        const justOver50 = simulationStructure(parts, [{ id: 'g', part_ids: [1, 2], preset_pass_threshold: 'over_50' }], null,
            { 11: ['5'], 21: ['15.00004'] })
        expect(justOver50.groups.g).toBe('4')
    })

    it.each([
        ['87.5', '1'],
        ['87.499999', '2'],
        ['75', '2'],
        ['74.999999', '3'],
        ['62.5', '3'],
        ['62.499999', '4'],
        ['50', '4'],
        ['49.999999', '5'],
        ['0', '5'],
    ])('applies the exact preset boundaries without rounding for %s percent', (raw, expected) => {
        const parts = [pointsPart(1, [pointsEntry(11, 100)])]
        const result = simulationStructure(parts, [{ id: 'g', part_ids: [1], preset_pass_threshold: 'at_50' }], null, { 11: [raw] })
        expect(result.groups.g).toBe(expected)
        expect(result.total).toBe(expected)
    })

    it('weights raw point sums across unequal maxima instead of child grades or inner weights', () => {
        const parts = [
            pointsPart(1, [pointsEntry(11, 10)]),
            pointsPart(2, [pointsEntry(21, 100)]),
        ]
        const values = { 11: ['10'], 21: ['50'] }
        const weights = [{ part_id: 1, weight: 3 }, { part_id: 2, weight: 1 }]

        const legacy = simulationStructure(parts, [{ id: 'g', part_ids: [1, 2], weights }], null, values)
        expect(legacy.groups.g).toBe('1,75')

        const explicit = simulationStructure(parts, [{ id: 'g', part_ids: [1, 2], weights, preset_pass_threshold: 'at_50' }], null, values)
        expect(explicit.groups.g).toBe('4')
        expect(explicit.groupSteps.g).toBe('60 / 110 Punkte · ≈ 54,5455 % → Note 4')
    })

    it('adds the maximum once per actually recorded repetition and skips unrecorded assessments', () => {
        const parts = [pointsPart(1, [pointsEntry(11, 20), pointsEntry(12, 50)])]
        const result = simulationStructure(parts, [{ id: 'g', part_ids: [1], preset_pass_threshold: 'at_50' }], null,
            { 11: ['18', '10'] })
        expect(result.groups.g).toBe('3')
        expect(result.groupSteps.g).toBe('28 / 40 Punkte · 70 % → Note 3')
    })

    it.each([
        ['90', '1'],
        ['89.999999', '2'],
        ['75', '2'],
        ['74.999999', '3'],
        ['55', '3'],
        ['54.999999', '4'],
        ['40', '4'],
        ['39.999999', '5'],
    ])('uses inclusive custom lower bounds for %s percent even with a stored preset threshold', (raw, expected) => {
        const parts = [pointsPart(1, [pointsEntry(11, 100)])]
        const group = {
            id: 'g',
            part_ids: [1],
            calculation_type: 'custom',
            preset_pass_threshold: 'over_50',
            custom_grade_thresholds: { 1: 90, 2: 75, 3: 55, 4: 40 },
        }
        expect(simulationStructure(parts, [group], null, { 11: [raw] }).groups.g).toBe(expected)
    })

    it('accepts the full valid custom boundary span from 100 down to values above 0', () => {
        const parts = [pointsPart(1, [pointsEntry(11, 100)])]
        const group = {
            id: 'g',
            part_ids: [1],
            calculation_type: 'custom',
            custom_grade_thresholds: { 1: 100, 2: 80, 3: 60, 4: 0.5 },
        }
        expect(simulationStructure(parts, [group], null, { 11: ['100'] }).groups.g).toBe('1')
        expect(simulationStructure(parts, [group], null, { 11: ['99.999999'] }).groups.g).toBe('2')
        expect(simulationStructure(parts, [group], null, { 11: ['0.5'] }).groups.g).toBe('4')
        expect(simulationStructure(parts, [group], null, { 11: ['0'] }).groups.g).toBe('5')
    })

    it.each([
        ['legacy group without explicit rule', {}],
        ['preset without pass threshold', { calculation_type: 'preset' }],
        ['preset with null pass threshold', { calculation_type: 'preset', preset_pass_threshold: null }],
        ['preset with unknown pass threshold', { calculation_type: 'preset', preset_pass_threshold: 'at_60' }],
        ['missing calculation_type with null pass threshold', { preset_pass_threshold: null }],
        ['unknown calculation_type', { calculation_type: 'other', preset_pass_threshold: 'at_50' }],
        ['custom without thresholds despite stored preset', { calculation_type: 'custom', preset_pass_threshold: 'over_50' }],
        ['custom equal thresholds', { calculation_type: 'custom', preset_pass_threshold: 'at_50', custom_grade_thresholds: { 1: 90, 2: 80, 3: 60, 4: 60 } }],
        ['custom inverted thresholds', { calculation_type: 'custom', custom_grade_thresholds: { 1: 90, 2: 70, 3: 80, 4: 60 } }],
        ['custom note 1 above 100', { calculation_type: 'custom', custom_grade_thresholds: { 1: 100.1, 2: 80, 3: 60, 4: 50 } }],
        ['custom note 4 at zero', { calculation_type: 'custom', custom_grade_thresholds: { 1: 90, 2: 80, 3: 60, 4: 0 } }],
        ['custom negative note 4', { calculation_type: 'custom', custom_grade_thresholds: { 1: 90, 2: 80, 3: 60, 4: -5 } }],
        ['custom missing key', { calculation_type: 'custom', custom_grade_thresholds: { 1: 90, 2: 80, 3: 60 } }],
        ['custom extra key', { calculation_type: 'custom', custom_grade_thresholds: { 1: 90, 2: 80, 3: 60, 4: 50, 5: 40 } }],
        ['custom list instead of keys', { calculation_type: 'custom', custom_grade_thresholds: [90, 80, 60, 50] }],
        ['custom non numeric value', { calculation_type: 'custom', custom_grade_thresholds: { 1: 90, 2: 'hoch', 3: 60, 4: 50 } }],
        ['custom boolean value', { calculation_type: 'custom', custom_grade_thresholds: { 1: 90, 2: true, 3: 60, 4: 50 } }],
        ['custom null value', { calculation_type: 'custom', custom_grade_thresholds: { 1: 90, 2: null, 3: 60, 4: 50 } }],
    ])('leaves an inert rule on the legacy path: %s', (_label, rule) => {
        const parts = [
            pointsPart(1, [pointsEntry(11, 10)]),
            pointsPart(2, [pointsEntry(21, 100)]),
        ]
        const group = {
            id: 'g',
            part_ids: [1, 2],
            weights: [{ part_id: 1, weight: 1 }, { part_id: 2, weight: 1 }],
            ...rule,
        }
        const result = simulationStructure(parts, [group], null, { 11: ['10'], 21: ['50'] })
        expect(result.groups.g).toBe('2,5')
    })

    it('keeps non-pure points subtrees on the legacy weighted path', () => {
        const parts = [
            pointsPart(1, [pointsEntry(11, 10)]),
            gradePart(2, 21),
        ]
        const weights = [{ part_id: 1, weight: 1 }, { part_id: 2, weight: 1 }]
        const mixed = simulationStructure(parts, [{ id: 'g', part_ids: [1, 2], weights, preset_pass_threshold: 'at_50' }],
            null, { 11: ['6'], 21: ['1'] })
        expect(mixed.groups.g).toBe('2,5')
        expect(mixed.groupSteps.g).toContain('×')
    })

    it('keeps sign_points and nested sign_adjust parts on the legacy adjustment path', () => {
        const base = pointsPart(1, [pointsEntry(11, 20)])
        const pointsAdjustment = {
            id: 2,
            gradingPartId: 2,
            is_required: true,
            points_assessment_mode: 'sign_points',
            entries: [{ id: 21, category: 'Benotung', has_properties: true, properties_mode: 'plus_minus' }],
            sign_adjustment: { improvement_factor: '5', deterioration_factor: '5' },
        }
        const adjusted = simulationStructure([base, pointsAdjustment],
            [{ id: 'g', part_ids: [1, 2], preset_pass_threshold: 'at_50' }], null, { 11: ['12'], 21: ['+'] })
        expect(adjusted.groups.g).toBe('2')
        expect(adjusted.pointSummaries[1]).toBe('17 / 20 Punkte · 85 % · Note 2')

        const innerBase = pointsPart(1, [pointsEntry(11, 20)])
        const noteAdjustment = {
            id: 2,
            gradingPartId: 2,
            is_required: false,
            points_assessment_mode: 'sign_adjust',
            entries: [{ id: 21, category: 'Benotung', has_properties: true, properties_mode: 'plus_minus' }],
            sign_adjustment: { improvement_factor: '0.25', max_improvement: '1', deterioration_factor: '0.25', max_deterioration: '1' },
        }
        const outsidePart = pointsPart(4, [pointsEntry(41, 100)])
        const nestedGroups = [
            { id: 'outer', part_ids: [4], preset_pass_threshold: 'at_50', weights: [{ group_id: 'inner', weight: 1 }, { part_id: 4, weight: 1 }] },
            { id: 'inner', parent_group_id: 'outer', part_ids: [1, 2] },
        ]
        const nested = simulationStructure([innerBase, noteAdjustment, outsidePart], nestedGroups, null,
            { 11: ['13'], 21: ['+'], 41: ['40'] })
        expect(nested.groups.inner).toBe('2,75')
        expect(nested.groups.outer).toBe('3,875')
        expect(nested.groupSteps.outer).toContain('×')
    })

    it('omits absent optional parts, includes present optional parts, and blocks invalid values or maxima', () => {
        const optionalPart = pointsPart(2, [pointsEntry(21, 100)], { is_required: false })
        const requiredPresent = pointsPart(1, [pointsEntry(11, 10)])
        const groups = [{ id: 'g', part_ids: [1, 2], preset_pass_threshold: 'at_50' }]
        const rootWeights = [{ group_id: 'g', weight: 5 }, { part_id: 3, weight: 1 }]
        const outside = gradePart(3, 31)

        const withOptionalMissing = simulationStructure([requiredPresent, optionalPart, outside], groups, rootWeights, { 11: ['8.75'], 31: ['2'] })
        expect(withOptionalMissing.groupSteps.g).toBe('8,75 / 10 Punkte · 87,5 % → Note 1')
        expect(withOptionalMissing.groups.g).toBe('1')
        expect(withOptionalMissing.total).toBe('1')

        const optionalPresent = simulationStructure([requiredPresent, optionalPart], groups, null, { 11: ['8.75'], 21: ['50'] })
        expect(optionalPresent.groupSteps.g).toContain('58,75 / 110 Punkte')
        expect(optionalPresent.groups.g).toBe('4')

        expect(simulationStructure([requiredPresent, optionalPart], groups, null, { 11: ['8.75'], 21: ['101'] }).groups.g ?? null).toBeNull()
        expect(simulationStructure([requiredPresent, optionalPart], groups, null, { 11: ['8.75'], 21: ['-1'] }).groups.g ?? null).toBeNull()
        expect(simulationStructure([requiredPresent, optionalPart], groups, null, { 11: ['8.75'], 21: [''] }).groups.g ?? null).toBeNull()

        const zeroMaxPart = pointsPart(4, [pointsEntry(41, 0)], { is_required: false })
        expect(simulationStructure([requiredPresent, zeroMaxPart], [{ id: 'g', part_ids: [1, 4], preset_pass_threshold: 'at_50' }], null, { 11: ['8.75'], 41: ['0'] }).groups.g ?? null).toBeNull()
        const nullMaxPart = pointsPart(4, [pointsEntry(41, null)], { is_required: false })
        expect(simulationStructure([requiredPresent, nullMaxPart], [{ id: 'g', part_ids: [1, 4], preset_pass_threshold: 'at_50' }], null, { 11: ['8.75'], 41: ['0'] }).groups.g ?? null).toBeNull()
    })

    it('blocks a missing required part inside the group including root total', () => {
        const requiredEmpty = pointsPart(2, [pointsEntry(21, 100)], { is_required: true })
        const requiredPresent = pointsPart(1, [pointsEntry(11, 10)])
        const groups = [{ id: 'g', part_ids: [1, 2], preset_pass_threshold: 'at_50' }]
        const rootWeights = [{ group_id: 'g', weight: 5 }, { part_id: 3, weight: 1 }]
        const outside = gradePart(3, 31)

        const result = simulationStructure([requiredPresent, requiredEmpty, outside], groups, rootWeights, { 11: ['8.75'], 31: ['2'] })
        expect(result.groups.g ?? null).toBeNull()
        expect(result.total).toBeNull()
    })

    it('omits a fully absent optional group from root weighting but blocks an all-required group without values', () => {
        const optionalPart = pointsPart(1, [pointsEntry(11, 10)], { is_required: false })
        const groups = [{ id: 'g', part_ids: [1], preset_pass_threshold: 'at_50' }]
        const rootWeights = [{ group_id: 'g', weight: 5 }, { part_id: 3, weight: 1 }]
        const outside = gradePart(3, 31)

        const omitted = simulationStructure([optionalPart, outside], groups, rootWeights, { 31: ['3'] })
        expect(omitted.groups.g ?? null).toBeNull()
        expect(omitted.total).toBe('3')

        optionalPart.is_required = true
        expect(simulationStructure([optionalPart, outside], groups, rootWeights, { 31: ['3'] }).total).toBeNull()
    })

    it('sums subgroup raw points once without child-grade averaging and applies each groups own explicit rule', () => {
        const partA = pointsPart(1, [pointsEntry(11, 50)])
        const partB = pointsPart(2, [pointsEntry(21, 50)])
        const groups = [
            { id: 'outer', part_ids: [1], preset_pass_threshold: 'at_50' },
            { id: 'inner', parent_group_id: 'outer', part_ids: [2], preset_pass_threshold: 'over_50' },
        ]
        const result = simulationStructure([partA, partB], groups, null, { 11: ['25'], 21: ['25'] })
        expect(result.groups.outer).toBe('4')
        expect(result.groupSteps.outer).toBe('50 / 100 Punkte · 50 % → Note 4')
        expect(result.groups.inner).toBe('5')
        expect(result.groupSteps.inner).toBe('25 / 50 Punkte · 50 % → Note 5')

        const unequal = [
            pointsPart(1, [pointsEntry(11, 20)]),
            pointsPart(2, [pointsEntry(21, 80)]),
        ]
        const nestedGroups = [
            { id: 'outer', part_ids: [1], preset_pass_threshold: 'at_50', weights: [{ part_id: 1, weight: 9 }, { group_id: 'inner', weight: 1 }] },
            { id: 'inner', parent_group_id: 'outer', part_ids: [2] },
        ]
        const nested = simulationStructure(unequal, nestedGroups, null, { 11: ['20'], 21: ['40'] })
        expect(nested.groups.inner).toBeNull()
        expect(nested.groups.outer).toBe('4')
        expect(nested.groupSteps.outer).toBe('60 / 100 Punkte · 60 % → Note 4')

        const overlapping = [
            { id: 'outer', part_ids: [1, 2], preset_pass_threshold: 'at_50' },
            { id: 'inner', parent_group_id: 'outer', part_ids: [2] },
        ]
        const deduplicated = simulationStructure(unequal, overlapping, null, { 11: ['20'], 21: ['40'] })
        expect(deduplicated.groupSteps.outer).toBe('60 / 100 Punkte · 60 % → Note 4')
    })

    it('supports finite JS numbers in scientific notation for tiny custom thresholds without float drift', () => {
        const parts = [pointsPart(1, [pointsEntry(11, 100)])]
        const thresholds = { 1: 90, 2: 0.0000002, 3: 0.00000015, 4: 0.0000001 }
        // String(number) turns these into '2e-7', '1.5e-7', '1e-7'.
        expect(String(thresholds[2])).toBe('2e-7')
        expect(String(thresholds[3])).toBe('1.5e-7')
        expect(String(thresholds[4])).toBe('1e-7')

        const group = { id: 'g', part_ids: [1], calculation_type: 'custom', custom_grade_thresholds: thresholds }
        expect(simulationStructure(parts, [group], null, { 11: ['90'] }).groups.g).toBe('1')
        expect(simulationStructure(parts, [group], null, { 11: ['0.0000002'] }).groups.g).toBe('2')
        expect(simulationStructure(parts, [group], null, { 11: ['0.00000019'] }).groups.g).toBe('3')
        expect(simulationStructure(parts, [group], null, { 11: ['0.00000015'] }).groups.g).toBe('3')
        expect(simulationStructure(parts, [group], null, { 11: ['0.00000014'] }).groups.g).toBe('4')
        expect(simulationStructure(parts, [group], null, { 11: ['0.0000001'] }).groups.g).toBe('4')
        expect(simulationStructure(parts, [group], null, { 11: ['0.00000009'] }).groups.g).toBe('5')

        // Exact rational boundary where binary float multiplication would not stay exact: (3e-9 / 3) * 100 = 1e-7.
        const thirds = [pointsPart(1, [pointsEntry(11, 3)])]
        expect(simulationStructure(thirds, [group], null, { 11: ['0.000000003'] }).groups.g).toBe('4')
    })

    it('supports scientific notation for maxima and raw points only in the explicit group rule and rejects non-finite input safely', () => {
        const parts = [
            pointsPart(1, [pointsEntry(11, 2e-7)]),
            pointsPart(2, [pointsEntry(21, '1e-5')]),
        ]
        const group = { id: 'g', part_ids: [1, 2], preset_pass_threshold: 'at_50' }
        const overGroup = { ...group, preset_pass_threshold: 'over_50' }

        // (1e-7 + 5e-6) / (2e-7 + 1e-5) = 5.1e-6 / 10.2e-6 = 50 % exact.
        const exactHalf = { 11: ['1e-7'], 21: ['5e-6'] }
        expect(simulationStructure(parts, [group], null, exactHalf).groups.g).toBe('4')
        expect(simulationStructure(parts, [overGroup], null, exactHalf).groups.g).toBe('5')
        expect(simulationStructure(parts, [group], null, { 11: ['0,0000001'], 21: ['5e-6'] }).groups.g).toBe('4')

        // Invalid scientific maxima / raw values block the group.
        const badMax = [pointsPart(1, [pointsEntry(11, '1e999999999999')])]
        expect(simulationStructure(badMax, [group], null, { 11: ['1e-7'] }).groups.g ?? null).toBeNull()
        expect(simulationStructure(parts, [group], null, { ...exactHalf, 11: ['3e-7'] }).groups.g ?? null).toBeNull()
        expect(simulationStructure(parts, [group], null, { ...exactHalf, 11: ['-1e-7'] }).groups.g ?? null).toBeNull()

        // Non-finite numbers or negative/zero thresholds make custom rules inert (legacy path) and never throw.
        const legacyBase = [
            pointsPart(1, [pointsEntry(11, 10)]),
            pointsPart(2, [pointsEntry(21, 100)]),
        ]
        const legacyGroup = {
            id: 'g',
            part_ids: [1, 2],
            weights: [{ part_id: 1, weight: 1 }, { part_id: 2, weight: 1 }],
            calculation_type: 'custom',
        }
        for (const fourth of [0, 1e-9999, -1e-7, Infinity, NaN]) {
            const result = simulationStructure(legacyBase, [{ ...legacyGroup, custom_grade_thresholds: { 1: 90, 2: 80, 3: 70, 4: fourth } }],
                null, { 11: ['10'], 21: ['50'] })
            expect(result.groups.g).toBe('2,5')
        }

        // Legacy part points calculation keeps its original decimal parser untouched.
        expect(simulationStructure(legacyBase, [], null, { 11: ['10'] }).parts[1]).toBe('1')
        expect(simulationStructure([pointsPart(9, [pointsEntry(91, 1e-7)])], [], null, { 91: ['1e-7'] }).parts[9] ?? null).toBeNull()
    })

    it('supports view parts whose id differs from gradingPartId as used by Entries', () => {
        const part = {
            ...pointsPart(20, [pointsEntry(11, 100)]),
            id: 'grading-part-20',
        }
        const result = simulationStructure([part], [{ id: 'g', part_ids: [20], preset_pass_threshold: 'over_50' }],
            [{ group_id: 'g', weight: 1 }], { 11: ['50'] })
        expect(result.groups.g).toBe('5')
        expect(result.groupSteps.g).toBe('50 / 100 Punkte · 50 % → Note 5')
        expect(result.total).toBe('5')
    })

    it('keeps outer group weights and root weighting unchanged around explicit groups', () => {
        const points = pointsPart(1, [pointsEntry(11, 100)])
        const grade = gradePart(9, 91)
        const groups = [{ id: 'g', part_ids: [1], preset_pass_threshold: 'at_50', weights: [{ part_id: 1, weight: 99 }] }]

        const directRoot = simulationStructure([points, grade], groups, [{ group_id: 'g', weight: 2 }, { part_id: 9, weight: 1 }], { 11: ['50'], 91: ['2'] })
        expect(directRoot.groups.g).toBe('4')
        expect(directRoot.total).toBe('3')
        expect(directRoot.totalStep).toContain('kaufmännisch → Note 3')

        const outerLegacyGroups = [
            { id: 'outer', part_ids: [9], weights: [{ group_id: 'g', weight: 1 }, { part_id: 9, weight: 3 }] },
            { id: 'g', parent_group_id: 'outer', part_ids: [1], preset_pass_threshold: 'at_50' },
        ]
        const outerWeighted = simulationStructure([points, grade], outerLegacyGroups, null, { 11: ['50'], 91: ['2'] })
        expect(outerWeighted.groups.g).toBe('4')
        expect(outerWeighted.groups.outer).toBe('2,5')
        expect(outerWeighted.total).toBe('3')
    })
})

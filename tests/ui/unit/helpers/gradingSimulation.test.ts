import { describe, expect, it } from 'vitest'
import { simulationSignBalance } from '@/helpers/gradingSimulation'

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

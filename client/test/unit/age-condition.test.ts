import { afterEach, describe, expect, it, vi } from 'vitest'
import { readFileSync } from 'node:fs'
import { conditionsMet } from '~/lib/forms/FormLogicConditionChecker'
import { setServerTime } from '~/lib/forms/current-time'

const cases = JSON.parse(readFileSync(new URL('../../../api/tests/fixtures/age-conditions.json', import.meta.url), 'utf8'))

describe('conditions on the age a date of birth gives', () => {
  afterEach(() => {
    vi.useRealTimers()
  })

  it.each(cases)('$name', ({ now, answer, operator, value, expected }) => {
    vi.useFakeTimers({ now: new Date(now), toFake: ['Date'] })
    setServerTime(new Date().toISOString())
    const condition = { value: { property_meta: { id: 'born', type: 'date' }, operator, value } }
    expect(conditionsMet(condition, { born: answer })).toBe(expected)
  })
})

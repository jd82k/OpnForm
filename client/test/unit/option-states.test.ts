import { afterEach, describe, expect, it, vi } from 'vitest'
import { readFileSync } from 'node:fs'
import { fieldOptionStates, hasOptionStates, optionRules, settleOptionAnswers, unavailableAnswers } from '~/lib/forms/option-states'
import { evaluateComputedVariables } from '~/composables/components/useParseMention.js'

const cases = JSON.parse(readFileSync(new URL('../../../api/tests/fixtures/form-option-states.json', import.meta.url), 'utf8'))

afterEach(() => {
  vi.useRealTimers()
})

describe('option states, as the API decides them', () => {
  it.each(cases)('$name', ({ properties, computed_variables, now, values, states, unavailable }) => {
    if (now) vi.useFakeTimers({ now: new Date(now), toFake: ['Date'] })
    const form = { properties, computed_variables }
    const data = { ...values, ...evaluateComputedVariables(form, values) }

    const gotStates = {}
    const gotUnavailable = {}
    for (const field of properties.filter(hasOptionStates)) {
      gotStates[field.id] = fieldOptionStates(field, data, properties)
      gotUnavailable[field.id] = unavailableAnswers(field, values[field.id], gotStates[field.id])
    }

    expect(gotStates).toEqual(states)
    expect(gotUnavailable).toEqual(unavailable)
  })
})

const condition = (field, type, operator, value) => ({
  operatorIdentifier: 'and',
  children: [{ identifier: field, value: { operator, property_meta: { id: field, type }, value } }],
})
const select = (id, options, extra = {}) => ({ id, name: id, type: 'select', hidden: false, select: { options }, ...extra })
const multi = (id, options, extra = {}) => ({ id, name: id, type: 'multi_select', hidden: false, multi_select: { options }, ...extra })

describe('settleOptionAnswers', () => {
  it('takes away a choice another answer makes unavailable, and leaves the rest', () => {
    const properties = [
      select('program', [{ name: 'Full season' }, { name: 'Summer' }]),
      multi('days', [{ name: 'Monday' }, { name: 'Weekend', logic: { conditions: condition('program', 'select', 'equals', 'Summer'), actions: ['hide-option'] } }]),
    ]
    const result = settleOptionAnswers(properties, { program: 'Summer', days: ['Monday', 'Weekend'] })
    expect(result.values).toEqual({ program: 'Summer', days: ['Monday'] })
    expect(result.removed).toEqual({ days: ['Weekend'] })
  })

  it('repeats until nothing changes, as taking a choice away can close another', () => {
    const properties = [
      select('fee', [{ name: 'Early bird', default_state: 'closed' }, { name: 'Regular' }]),
      select('plan', [{ name: 'Two payments', logic: { conditions: condition('fee', 'select', 'is_empty', null), actions: ['close-option'] } }, { name: 'In full' }]),
    ]
    const result = settleOptionAnswers(properties, { fee: 'Early bird', plan: 'Two payments' })
    expect(result.values).toEqual({ fee: null, plan: null })
    expect(result.removed).toEqual({ fee: ['Early bird'], plan: ['Two payments'] })
  })

  it('does not bring a choice back when what took it away goes', () => {
    const properties = [
      select('size', [{ name: 'S' }, { name: 'XL', logic: { conditions: condition('size', 'select', 'equals', 'XL'), actions: ['close-option'] } }]),
    ]
    const result = settleOptionAnswers(properties, { size: 'XL' })
    expect(result.values).toEqual({ size: null })
    expect(result.removed).toEqual({ size: ['XL'] })
  })

  it('takes away the respondent\'s own answer while Other is hidden', () => {
    const properties = [multi('role', [{ name: 'Paddler' }], { allow_creation: true, other_option: { default_state: 'hidden' } })]
    const result = settleOptionAnswers(properties, { role: ['Paddler', 'Team manager'] })
    expect(result.values).toEqual({ role: ['Paddler'] })
  })

  it('leaves alone the answers to fields logic hides, until they are shown', () => {
    const properties = [
      select('program', [{ name: 'Full season' }, { name: 'Summer' }]),
      select('size', [{ name: 'XXS', default_state: 'hidden' }], {
        logic: { conditions: condition('program', 'select', 'equals', 'Summer'), actions: ['hide-block'] },
      }),
    ]
    expect(settleOptionAnswers(properties, { program: 'Summer', size: 'XXS' }).removed).toEqual({})
    expect(settleOptionAnswers(properties, { program: 'Full season', size: 'XXS' }).removed).toEqual({ size: ['XXS'] })
  })

  it('leaves the answers alone when no field has option states', () => {
    const values = { program: 'Summer' }
    expect(settleOptionAnswers([select('program', [{ name: 'Summer' }])], values)).toEqual({ values, removed: {} })
  })
})

describe('several rules', () => {
  it('reads one rule (an object) or a list of them, leaving out what is no rule', () => {
    const rule = { conditions: condition('program', 'select', 'equals', 'Summer'), actions: ['hide-option'] }
    expect(optionRules({ logic: rule })).toEqual([rule])
    expect(optionRules({ logic: [rule, null, 'x', [rule], rule] })).toEqual([rule, rule])
    expect(optionRules({})).toEqual([])
    expect(optionRules({ logic: null })).toEqual([])
  })

  it('settles answers with the first rule met, again as answers are taken away', () => {
    const properties = [
      select('fee', [{ name: 'Early bird', default_state: 'closed' }, { name: 'Regular' }]),
      select('plan', [
        {
          name: 'Two payments',
          logic: [
            { conditions: condition('fee', 'select', 'equals', 'Regular'), actions: ['open-option'] },
            { conditions: condition('fee', 'select', 'is_empty', null), actions: ['hide-option'] },
          ],
        },
        { name: 'In full' },
      ]),
    ]
    const result = settleOptionAnswers(properties, { fee: 'Early bird', plan: 'Two payments' })
    expect(result.values).toEqual({ fee: null, plan: null })
    expect(result.removed).toEqual({ fee: ['Early bird'], plan: ['Two payments'] })
    expect(settleOptionAnswers(properties, { fee: 'Regular', plan: 'Two payments' }).removed).toEqual({})
  })

  it('keeps a full option closed whatever its first rule met says', () => {
    const field = select('program', [{
      name: 'Full season',
      full: true,
      logic: [
        { conditions: condition('program', 'select', 'is_empty', null), actions: ['open-option'] },
        { conditions: condition('program', 'select', 'is_empty', null), actions: ['hide-option'] },
      ],
    }])
    expect(fieldOptionStates(field, {}, [field]).options).toEqual({ 'Full season': 'closed' })
    expect(fieldOptionStates(field, {}, [field], true).options).toEqual({ 'Full season': 'available' })
  })

  it('has option states only with a rule that can take effect', () => {
    expect(hasOptionStates(select('size', [{ name: 'XL', logic: [{ conditions: null, actions: ['hide-option'] }] }]))).toBe(false)
    expect(hasOptionStates(select('size', [{ name: 'XL', logic: [{ conditions: null, actions: [] }, { conditions: condition('size', 'select', 'is_empty', null), actions: ['hide-option'] }] }]))).toBe(true)
  })
})

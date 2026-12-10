import { describe, expect, it } from 'vitest'
import { fieldOptionStates, hasOptionStates, settleOptionAnswers } from '~/lib/forms/option-states'

const condition = (field, type, operator, value) => ({
  operatorIdentifier: 'and',
  children: [{ identifier: field, value: { operator, property_meta: { id: field, type }, value } }],
})
const select = (id, options, extra = {}) => ({ id, name: id, type: 'select', hidden: false, select: { options }, ...extra })
const multi = (id, options, extra = {}) => ({ id, name: id, type: 'multi_select', hidden: false, multi_select: { options }, ...extra })

describe('options with a capacity', () => {
  it('closes a full option, or hides it when the field says so, and leaves the others', () => {
    const options = [{ name: 'Saturday', full: true }, { name: 'Sunday', full: false }, { name: 'Monday' }]
    expect(hasOptionStates(select('class', options))).toBe(true)
    expect(fieldOptionStates(select('class', options), {}).options).toEqual({ Saturday: 'closed', Sunday: 'available', Monday: 'available' })
    expect(fieldOptionStates(select('class', options, { capacity_full_state: 'hidden' }), {}).options.Saturday).toBe('hidden')
  })

  it('never lets a rule open a full option again, and lets a rule make it stricter', () => {
    const opensOnSummer = { logic: { conditions: condition('program', 'select', 'equals', 'Summer'), actions: ['open-option'] } }
    const showsOnSummer = { logic: { conditions: condition('program', 'select', 'equals', 'Summer'), actions: ['show-option'] } }
    const hidesOnSummer = { logic: { conditions: condition('program', 'select', 'equals', 'Summer'), actions: ['hide-option'] } }
    const field = extra => select('class', [
      { name: 'Closed', default_state: 'closed', full: true, ...opensOnSummer },
      { name: 'Hidden', default_state: 'hidden', full: true, ...showsOnSummer },
      { name: 'Open', full: true, ...hidesOnSummer },
    ], extra)
    const summer = { program: 'Summer' }

    expect(fieldOptionStates(field(), summer).options).toEqual({ Closed: 'closed', Hidden: 'closed', Open: 'hidden' })
    expect(fieldOptionStates(field({ capacity_full_state: 'hidden' }), summer).options).toEqual({ Closed: 'hidden', Hidden: 'hidden', Open: 'hidden' })
    expect(fieldOptionStates(field(), {}).options).toEqual({ Closed: 'closed', Hidden: 'hidden', Open: 'closed' })
  })

  it('takes a full option away from a draft, but not from the completed submission being edited', () => {
    const properties = [multi('days', [{ name: 'Monday', full: true }, { name: 'Tuesday', full: false }])]
    const values = { days: ['Monday', 'Tuesday'] }

    expect(settleOptionAnswers(properties, values).values.days).toEqual(['Tuesday'])
    expect(settleOptionAnswers(properties, values, data => data, { days: ['Monday'] }).removed).toEqual({})
    expect(fieldOptionStates(properties[0], {}, properties, ['Monday']).options.Monday).toBe('available')
  })
})

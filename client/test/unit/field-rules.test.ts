import { describe, expect, it } from 'vitest'
import { readFileSync } from 'node:fs'
import FormLogicPropertyResolver, { fieldLogicHasAction, fieldLogicRules } from '~/lib/forms/FormLogicPropertyResolver.js'

const cases = JSON.parse(readFileSync(new URL('../../../api/tests/fixtures/form-field-rules.json', import.meta.url), 'utf8'))

describe('a field\'s rules, as the API decides them', () => {
  it.each(cases)('$name', ({ properties, answers, expected }) => {
    const field = properties.find(property => property.id === 'kit')
    const resolver = new FormLogicPropertyResolver(field, answers, properties)
    expect({
      hidden: resolver.isHidden(),
      required: resolver.isRequired(),
      disabled: resolver.isDisabled(),
    }).toEqual(expected)
  })
})

describe('a field\'s logic rules', () => {
  const rule = { conditions: null, actions: ['show-block'] }

  it('reads one rule or a list of them', () => {
    expect(fieldLogicRules({ logic: rule })).toEqual([rule])
    expect(fieldLogicRules({ logic: [rule, null, [], rule] })).toEqual([rule, rule])
    expect(fieldLogicRules({ logic: null })).toEqual([])
    expect(fieldLogicRules({})).toEqual([])
  })

  it('finds an action in any rule', () => {
    expect(fieldLogicHasAction({ logic: [{ actions: ['hide-block'] }, rule] }, 'show-block')).toBe(true)
    expect(fieldLogicHasAction({ logic: { actions: ['hide-block'] } }, 'show-block')).toBe(false)
  })
})

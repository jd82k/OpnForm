import { describe, expect, it } from 'vitest'
import { editorSnapshot } from '~/lib/forms/editor-snapshot.js'

const same = (a: unknown, b: unknown) => expect(editorSnapshot(a)).toBe(editorSnapshot(b))
const differ = (a: unknown, b: unknown) => expect(editorSnapshot(a)).not.toBe(editorSnapshot(b))

describe('the form as the editor compares it', () => {
  it('leaves out the order of keys', () => {
    same({ title: 'A', properties: [{ id: 'a', name: 'A', type: 'text' }] }, { properties: [{ type: 'text', name: 'A', id: 'a' }], title: 'A' })
  })

  it('takes a missing, empty or off setting as the same', () => {
    const field = { id: 'a', type: 'text' }
    for (const value of [null, '', [], {}, false, { conditions: null, actions: [] }]) {
      same({ properties: [field] }, { properties: [{ ...field, setting: value }] })
    }
    same({ settings: {} }, { settings: { capacity_pools: [] } })
  })

  it('still sees a change of a value, of the order of a list, and a switch turned on', () => {
    differ({ properties: [{ id: 'a', capacity: 5 }] }, { properties: [{ id: 'a' }] })
    differ({ properties: [{ id: 'a', capacity: 0 }] }, { properties: [{ id: 'a' }] })
    differ({ properties: [{ id: 'a' }, { id: 'b' }] }, { properties: [{ id: 'b' }, { id: 'a' }] })
    differ({ properties: [{ id: 'a', hidden: true }] }, { properties: [{ id: 'a' }] })
  })

  it('sees a switch turned off that is on while missing', () => {
    differ({ properties: [{ id: 'a', use_focused_toggle: false }] }, { properties: [{ id: 'a' }] })
    differ({ settings: { navigation_arrows: false } }, { settings: {} })
    differ({ settings: { auto_next: false } }, { settings: {} })
    same({ settings: { auto_next: true } }, { settings: {} })
    same({ properties: [{ id: 'a', use_focused_toggle: true }] }, { properties: [{ id: 'a' }] })
    const condition = (meta: object) => ({ properties: [{ id: 'a', logic: { conditions: { property_meta: { id: 'd', ...meta } } } }] })
    differ(condition({ with_time: false }), condition({}))
    same({ properties: [{ id: 'd', type: 'date', with_time: false }] }, { properties: [{ id: 'd', type: 'date' }] })
  })

  it('sees a checkbox prefilled with false, which answers its focused toggle with No', () => {
    differ({ properties: [{ id: 'c', type: 'checkbox', prefill: false }] }, { properties: [{ id: 'c', type: 'checkbox' }] })
    same({ properties: [{ id: 'c', type: 'checkbox', prefill: null }] }, { properties: [{ id: 'c', type: 'checkbox' }] })
  })

  it('leaves out the counts of places the API adds for the team', () => {
    const served = {
      properties: [
        { id: 'c', type: 'checkbox', capacity: 2, taken: 1, full: false, remaining: 1, full_on: { d: ['2026-07-01'] } },
        { id: 's', type: 'select', select: { options: [{ name: 'A', capacity: 3, taken: 3, full: true, remaining_on: {} }] } },
        { id: 'd', type: 'date', capacity: 4, full_dates: ['2026-07-01'], remaining_dates: { days: {}, other: 4 }, taken_dates: {} },
      ],
      settings: { capacity_pools: [{ id: 'p', name: 'Pool', capacity: 10, taken: 4, taken_dates: { '2026-07-01': 4 } }] },
    }
    same(served, {
      properties: [
        { id: 'c', type: 'checkbox', capacity: 2 },
        { id: 's', type: 'select', select: { options: [{ name: 'A', capacity: 3 }] } },
        { id: 'd', type: 'date', capacity: 4 },
      ],
      settings: { capacity_pools: [{ id: 'p', name: 'Pool', capacity: 10 }] },
    })
    differ({ full: 'yes' }, {})
    // A matrix row named like a count is the user's
    const matrix = (prefill: object) => ({ properties: [{ id: 'm', type: 'matrix', prefill }] })
    differ(matrix({ full: 'C1' }), matrix({ full: 'C2' }))
  })
})

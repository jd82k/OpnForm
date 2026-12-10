import { describe, expect, it } from 'vitest'
import { recountForm, recountTaker } from '~/lib/forms/capacity-editor.js'

describe('the editor\'s places', () => {
  const pools = [
    { id: 'boat', name: 'Boat', capacity: 3, taken: 3 },
    { id: 'day', name: 'Each day', capacity: 1, taken: 1, per_date: 'when' },
  ]

  it('is full when its own places or any of its shared places run out, shared places per day aside', () => {
    expect(recountTaker({ capacity: 5, taken: 2 }, pools, true)).toEqual({ capacity: 5, taken: 2, full: false, remaining: 3 })
    expect(recountTaker({ capacity: 5, taken: 2, capacity_pools: ['boat'] }, pools, false)).toMatchObject({ full: true })
    expect(recountTaker({ capacity_pools: ['day'], full: true }, pools, false)).toEqual({ capacity_pools: ['day'] })
  })

  it('takes removed shared places off the options and the checkbox and number questions that took from them', () => {
    const form = {
      settings: { capacity_pools: [pools[1]] },
      properties: [
        { id: 'class', type: 'select', select: { options: [{ name: 'Paddle', capacity_pools: ['boat'], full: true }] } },
        { id: 'dinner', type: 'checkbox', capacity_pools: ['boat', 'day'], full: true },
        { id: 'guests', type: 'number', capacity: 4, taken: 4 },
      ],
    }
    recountForm(form, 'boat')
    expect(form.properties[0].select.options).toEqual([{ name: 'Paddle' }])
    expect(form.properties[1]).toEqual({ id: 'dinner', type: 'checkbox', capacity_pools: ['day'] })
    expect(form.properties[2]).toEqual({ id: 'guests', type: 'number', capacity: 4, taken: 4 })
  })
})

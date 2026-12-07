// @vitest-environment node
import { afterEach, describe, expect, it } from 'vitest'
import { ref } from 'vue'
import { FormMode, createFormModeStrategy } from '~/lib/forms/FormModeStrategy'
import { useFieldState } from '~/lib/forms/composables/useFieldState'
import { currentTime, setLogicMoment, submissionMoment } from '~/lib/forms/current-time'
import { OPTION_AVAILABLE, OPTION_CLOSED, fieldOptionStates, settleOptionAnswers } from '~/lib/forms/option-states'

const program = {
  id: 'program',
  name: 'Program',
  type: 'select',
  select: { options: [{ id: 'full', name: 'Full season' }, { id: 'summer', name: 'Summer' }] },
}
const onlyFor = (value: string) => ({
  conditions: {
    operatorIdentifier: 'and',
    children: [{
      identifier: 'program',
      value: { operator: 'equals', property_meta: { id: 'program', type: 'select' }, value },
    }],
  },
})
const plan = { id: 'plan', name: 'Payment plan', type: 'text', logic: { ...onlyFor('Full season'), actions: ['hide-block'] } }
const referral = { id: 'ref', name: 'Referral code', type: 'text', hidden: true }
const size = {
  id: 'size',
  name: 'Size',
  type: 'select',
  select: {
    options: [
      { id: 's', name: 'S', full: true },
      { id: 'xl', name: 'XL', logic: { ...onlyFor('Summer'), actions: ['close-option'] } },
    ],
  },
}

function states(mode: string, data: Record<string, unknown>) {
  const fieldState = useFieldState(ref(data), ref({ properties: [program, plan, referral, size] }), ref(createFormModeStrategy(mode)))
  return {
    field: (field: object) => fieldState.getState(field),
    options: fieldState.optionStatesById.value.get('size'),
  }
}

describe('staff editing a submission follow the form\'s logic', () => {
  afterEach(() => setLogicMoment(null))

  it('hides from staff the fields logic hides, but shows those hidden to carry a value', () => {
    const edit = states(FormMode.EDIT, { program: 'Full season' })
    expect(edit.field(plan)).toMatchObject({ hidden: true, hiddenFromStaff: true, hiddenIndicator: false })
    expect(edit.field(referral)).toMatchObject({ hidden: true, hiddenFromStaff: false, hiddenIndicator: true })

    const view = states(FormMode.READ_ONLY, { program: 'Full season' })
    expect(view.field(plan)).toMatchObject({ hiddenFromStaff: false, hiddenIndicator: true })
  })

  it('closes options by their rules for staff, but lets them go over a capacity', () => {
    const edit = states(FormMode.EDIT, { program: 'Summer' })
    expect(edit.options.options).toEqual({ S: OPTION_AVAILABLE, XL: OPTION_CLOSED })

    const live = states(FormMode.LIVE, { program: 'Summer' })
    expect(live.options.options).toEqual({ S: OPTION_CLOSED, XL: OPTION_CLOSED })
  })

  it('takes away for staff a stored answer that cannot be chosen, but not a full option', () => {
    const properties = [program, size]
    expect(settleOptionAnswers(properties, { program: 'Summer', size: 'XL' }, d => d, true).removed).toEqual({ size: ['XL'] })
    expect(settleOptionAnswers(properties, { program: 'Summer', size: 'S' }, d => d, true).removed).toEqual({})
    expect(fieldOptionStates(size, {}, properties, true).options.S).toBe(OPTION_AVAILABLE)
  })

  it('decides time conditions as at the submission\'s moment while it is set', () => {
    const moment = submissionMoment({ status: 'completed', completed_at: '2026-02-20 12:00:00', created_at: '2026-02-19 10:00:00' })
    expect(moment?.toISOString()).toBe('2026-02-20T12:00:00.000Z')
    expect(submissionMoment({ status: 'completed', completed_at: null, created_at: '2026-02-19 10:00:00' })?.toISOString())
      .toBe('2026-02-19T10:00:00.000Z')
    expect(submissionMoment({ status: 'partial', created_at: '2026-02-19 10:00:00' })).toBeNull()

    setLogicMoment(moment)
    expect(currentTime().toISOString()).toBe('2026-02-20T12:00:00.000Z')
    setLogicMoment(null)
    expect(Math.abs(currentTime().getTime() - Date.now())).toBeLessThan(60000)
  })
})

describe('the EDIT mode', () => {
  it('follows logic, shows the fields hidden to carry a value, and lets options go over capacity', () => {
    expect(createFormModeStrategy(FormMode.EDIT).display).toMatchObject({
      showHiddenFields: true,
      hideFieldsHiddenByLogic: true,
      showAllOptions: false,
      overCapacity: true,
    })
    expect(createFormModeStrategy(FormMode.LIVE).display).toMatchObject({ hideFieldsHiddenByLogic: false, overCapacity: false })
  })
})

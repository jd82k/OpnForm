import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { mount, type VueWrapper } from '@vue/test-utils'
import { defineComponent, h, nextTick, reactive } from 'vue'
import { CalendarDate } from '@internationalized/date'
import DateInput from '../../components/forms/heavy/DateInput.vue'
import Errors from '../../composables/lib/vForm/Errors'
import { fieldProblems, startFieldsAgain } from '../../lib/forms/field-problems.js'
import english from '../../i18n/lang/en.json'

const messages = english.forms.dateInput as Record<string, string>
const translate = (key: string) => messages[key.split('.').at(-1) as string] ?? key

const Popover = defineComponent({
  setup(_, { slots }) {
    return () => h('div', [slots.default?.(), slots.content?.()])
  },
})
// The calendar: the test picks a day with its update:model-value event.
const Calendar = defineComponent({
  name: 'UCalendar',
  props: ['modelValue', 'range'],
  emits: ['update:modelValue'],
  setup() {
    return () => h('div', { 'data-calendar': '' })
  },
})

const wrappers: VueWrapper[] = []
beforeEach(() => {
  vi.stubGlobal('useI18n', () => ({ t: translate }))
})
afterEach(() => {
  wrappers.splice(0).forEach(wrapper => wrapper.unmount())
  vi.unstubAllGlobals()
})

function createWrapper(props = {}) {
  const wrapper = mount(DateInput, {
    attachTo: document.body,
    props: { name: 'appointment', label: 'Appointment', modelValue: null, dateFormat: 'yyyy-MM-dd', ...props },
    global: {
      mocks: { $t: translate },
      stubs: {
        InputWrapper: { template: '<div><slot /></div>' },
        UPopover: Popover,
        UCalendar: Calendar,
        Icon: true,
      },
    },
  })
  wrappers.push(wrapper)
  return wrapper
}

const boxes = (wrapper: VueWrapper) => wrapper.findAll('input[data-segment]').map(box => box.element as HTMLInputElement)
const box = (wrapper: VueWrapper, part: string, index = 0) =>
  wrapper.findAll(`input[data-part="${part}"]`)[index].element as HTMLInputElement

// Digits typed in a row from a box, as a phone keyboard sends them all at once: they run on
// into the next boxes.
async function type(input: HTMLInputElement, digits: string) {
  input.focus()
  input.value = digits
  input.dispatchEvent(new InputEvent('input', { bubbles: true, inputType: 'insertFromPaste', data: digits }))
  await nextTick()
}

async function leave(wrapper: VueWrapper) {
  await wrapper.get('[data-date-field]').trigger('focusout', { relatedTarget: null })
  await nextTick()
}

const lastValue = (wrapper: VueWrapper) => wrapper.emitted('update:modelValue')?.at(-1)?.[0]

describe('DateInput, typed in boxes', () => {
  it('shows a saved date in the boxes, in the field\'s order', async () => {
    const wrapper = createWrapper({ modelValue: '2026-10-25T00:00:00-07:00' })
    await nextTick()
    expect(boxes(wrapper).map(b => [b.dataset.part, b.value])).toEqual([['year', '2026'], ['month', '10'], ['day', '25']])
    expect(box(wrapper, 'year').getAttribute('aria-label')).toMatch(/^Appointment — /)
    expect(wrapper.get('button[data-action="calendar"]').attributes('aria-label')).toBe('Appointment — Select date')
  })

  it('saves a whole date the day it was typed', async () => {
    const wrapper = createWrapper()
    await type(box(wrapper, 'year'), '20261025')
    expect(lastValue(wrapper)).toMatch(/^2026-10-25T00:00:00(Z|[+-]\d{2}:\d{2})$/)
  })

  it('saves a date and time as the moment typed', async () => {
    const wrapper = createWrapper({ withTime: true })
    await type(box(wrapper, 'year'), '202610251230')
    const value = lastValue(wrapper) as string
    expect(value).toMatch(/^2026-10-25T12:30:00(Z|[+-]\d{2}:\d{2})$/)
    expect(new Date(value).getTime()).toBe(new Date(2026, 9, 25, 12, 30).getTime())
  })

  it('saves a range only once both ends are typed', async () => {
    const wrapper = createWrapper({ dateRange: true })
    await type(box(wrapper, 'year', 0), '20261024')
    expect(lastValue(wrapper) ?? null).toBeNull()
    await type(box(wrapper, 'year', 1), '20261026')
    expect((lastValue(wrapper) as string[]).map(v => v.slice(0, 10))).toEqual(['2026-10-24', '2026-10-26'])
  })

  it('says at once when the end is before the start, and keeps the range it had', async () => {
    const wrapper = createWrapper({ dateRange: true, modelValue: ['2026-10-24', '2026-10-26'] })
    await nextTick()
    await type(box(wrapper, 'day', 1), '20')
    expect(wrapper.emitted('update:modelValue')).toBeUndefined()
    expect(wrapper.get('[role="alert"]').text()).toBe(messages.endBeforeStart)
  })

  it('in a form, keeps a half-typed date from being sent and shows why once the person leaves', async () => {
    const form = reactive({ appointment: null, errors: new Errors() })
    const wrapper = createWrapper({ form })
    await type(box(wrapper, 'year'), '202610')
    expect(fieldProblems(form)).toEqual({ appointment: messages.incomplete })
    expect(form.errors.get('appointment')).toBeFalsy()
    await leave(wrapper)
    expect(form.errors.get('appointment')).toBe(messages.incomplete)
    expect(wrapper.find('[role="alert"]').exists()).toBe(false)

    // The form puts the caret back in the field when it is sent: the message stays.
    box(wrapper, 'month').focus()
    await wrapper.get('[data-date-field]').trigger('focusin')
    await nextTick()
    expect(form.errors.get('appointment')).toBe(messages.incomplete)

    await type(box(wrapper, 'day'), '25')
    expect(fieldProblems(form)).toEqual({})
    expect(form.errors.any()).toBe(false)
    expect(form.appointment).toMatch(/^2026-10-25/)
  })

  it('says a date that doesn\'t exist at once', async () => {
    const form = reactive({ appointment: null, errors: new Errors() })
    const wrapper = createWrapper({ form })
    await type(box(wrapper, 'year'), '20270231')
    expect(form.errors.get('appointment')).toBe(messages.noSuchDate)
    expect(form.appointment).toBeNull()
  })

  it('takes its problem away when it leaves the page', async () => {
    const form = reactive({ appointment: null, errors: new Errors() })
    const wrapper = createWrapper({ form })
    await type(box(wrapper, 'year'), '2026')
    expect(Object.keys(fieldProblems(form))).toEqual(['appointment'])
    wrapper.unmount()
    wrappers.splice(wrappers.indexOf(wrapper), 1)
    expect(fieldProblems(form)).toEqual({})
  })

  it('keeps the answer it had while the boxes are typed halfway, and empties it when they are emptied', async () => {
    const form = reactive({ appointment: '2026-10-25T14:00:00Z', errors: new Errors() })
    const wrapper = createWrapper({ form, withTime: true, timeFormat: 'HH:mm' })
    const hour = box(wrapper, 'hour')
    hour.focus()
    hour.value = ''
    hour.dispatchEvent(new InputEvent('input', { bubbles: true, inputType: 'deleteContentBackward' }))
    await nextTick()
    expect(Object.keys(fieldProblems(form))).toEqual(['appointment'])
    expect(form.appointment).toBe('2026-10-25T14:00:00Z')

    // 15:00 typed and the field left: that answer is kept while the hour is retyped.
    await type(box(wrapper, 'hour'), '15')
    await leave(wrapper)
    const settled = form.appointment
    expect(settled).toMatch(/^2026-10-25T15:00/)
    await type(box(wrapper, 'hour'), '1')
    expect(form.appointment).toMatch(/^2026-10-25T01:00/)
    hour.focus()
    hour.value = ''
    hour.dispatchEvent(new InputEvent('input', { bubbles: true, inputType: 'deleteContentBackward' }))
    await nextTick()
    expect(form.appointment).toBe(settled)

    // Emptied, then typed halfway: the answer stays empty.
    await wrapper.get('button[aria-label$="' + messages.clear + '"]').trigger('click')
    await nextTick()
    expect(form.appointment).toBeNull()
    await type(box(wrapper, 'year'), '2027')
    expect(Object.keys(fieldProblems(form))).toEqual(['appointment'])
    expect(form.appointment).toBeNull()
  })

  it('starts again from the answer when the form starts again, even an unchanged one', async () => {
    const form = reactive({ appointment: null, errors: new Errors() })
    const wrapper = createWrapper({ form })
    await type(box(wrapper, 'year'), '2026')
    startFieldsAgain(form)
    await nextTick()
    await nextTick()
    expect(boxes(wrapper).map(b => b.value)).toEqual(['', '', ''])
    expect(fieldProblems(form)).toEqual({})
  })

  it('doesn\'t stop the form while disabled, as the person can\'t put it right', async () => {
    const form = reactive({ appointment: null, errors: new Errors() })
    const wrapper = createWrapper({ form })
    await type(box(wrapper, 'year'), '2026')
    expect(Object.keys(fieldProblems(form))).toEqual(['appointment'])
    await wrapper.setProps({ disabled: true })
    await nextTick()
    expect(fieldProblems(form)).toEqual({})
  })

  it('starts empty when switched between one date and a range', async () => {
    const wrapper = createWrapper({ modelValue: ['2027-03-31', '2027-04-02'], dateRange: true })
    await wrapper.setProps({ dateRange: false })
    await nextTick()
    expect(lastValue(wrapper)).toBeNull()
  })

  it('puts a day picked in the calendar into the boxes', async () => {
    const wrapper = createWrapper()
    wrapper.findComponent(Calendar).vm.$emit('update:modelValue', new CalendarDate(2026, 10, 25))
    await nextTick()
    expect(boxes(wrapper).map(b => b.value)).toEqual(['2026', '10', '25'])
    expect(lastValue(wrapper)).toMatch(/^2026-10-25/)
  })

  it('starts again from an answer changed from outside', async () => {
    const wrapper = createWrapper({ modelValue: '2026-10-25' })
    await nextTick()
    await wrapper.setProps({ modelValue: '2027-01-02' })
    await nextTick()
    expect(boxes(wrapper).map(b => b.value)).toEqual(['2027', '01', '02'])
  })

  it('clears with its clear button and puts the caret in the first box', async () => {
    const wrapper = createWrapper({ modelValue: '2026-10-25' })
    await nextTick()
    await wrapper.get('button[aria-label="Appointment — Clear date"]').trigger('click')
    await nextTick()
    await nextTick()
    expect(lastValue(wrapper)).toBeNull()
    expect(boxes(wrapper).map(b => b.value)).toEqual(['', '', ''])
    expect(document.activeElement).toBe(boxes(wrapper)[0])
    expect(wrapper.find('button[data-action="clear"]').exists()).toBe(false)
  })
})

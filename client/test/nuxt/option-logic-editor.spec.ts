import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import { defineComponent, h, nextTick, reactive } from 'vue'
import OptionLogicEditor from '../../components/open/forms/components/form-logic-components/OptionLogicEditor.vue'

const condition = value => ({
  operatorIdentifier: 'and',
  children: [{ identifier: 'program', value: { operator: 'equals', property_meta: { id: 'program', type: 'select' }, value } }],
})

// A select that shows its items and value, and emits the value chosen
const USelectStub = defineComponent({
  props: { modelValue: { type: String, default: null }, items: { type: Array, default: () => [] }, ariaLabel: { type: String, default: '' } },
  emits: ['update:modelValue'],
  setup(props, { emit, attrs }) {
    return () => h('select', {
      'aria-label': props.ariaLabel || attrs['aria-label'],
      value: props.modelValue ?? '',
      onChange: event => emit('update:modelValue', event.target.value),
    }, [h('option', { value: '' }, ''), ...props.items.map(item => h('option', { value: item.value }, item.label))])
  },
})

// The list of rules, with a button to put the last rule first, as dragging it would
const VueDraggableStub = defineComponent({
  props: { modelValue: { type: Array, default: () => [] } },
  emits: ['update:modelValue'],
  setup(props, { emit, slots }) {
    return () => h('div', [
      slots.default?.(),
      h('button', { 'data-testid': 'drag-last-first', onClick: () => emit('update:modelValue', [props.modelValue.at(-1), ...props.modelValue.slice(0, -1)]) }),
    ])
  },
})

function mountEditor(option) {
  const field = reactive({ id: 'size', name: 'Size', type: 'select', select: { options: [option] } })
  const wrapper = mount(OptionLogicEditor, {
    props: { field, form: { properties: [field] } },
    global: {
      stubs: {
        USelect: USelectStub,
        VueDraggable: VueDraggableStub,
        UPopover: { template: '<div><slot /></div>' },
        UButton: { template: '<button type="button" v-bind="$attrs"><slot /></button>' },
        UBadge: { template: '<span data-testid="badge"><slot /></span>' },
        UIcon: true,
        UInput: true,
        ScrollableContainer: true,
        ConditionEditor: true,
      },
    },
  })
  return { wrapper, field, option: () => field.select.options[0] }
}

async function open(wrapper) {
  await wrapper.get('button[aria-expanded]').trigger('click')
}
const button = (wrapper, text) => wrapper.findAll('button').find(b => b.text() === text)

describe('OptionLogicEditor rules', () => {
  it('stores one rule as an object and several as a list, and goes back to an object', async () => {
    const { wrapper, option } = mountEditor({ id: 'xl', name: 'XL' })
    await open(wrapper)

    await button(wrapper, 'Add rule').trigger('click')
    expect(option().logic).toEqual({ conditions: null, actions: [] })

    await button(wrapper, 'Add rule').trigger('click')
    expect(option().logic).toEqual([{ conditions: null, actions: [] }, { conditions: null, actions: [] }])
    expect(wrapper.findAll('[data-testid="option-rule"]')).toHaveLength(2)

    await wrapper.findAll('select[aria-label="Then"]')[1].setValue('close-option')
    expect(option().logic[1].actions).toEqual(['close-option'])

    await wrapper.get('button[aria-label="Remove rule 1"]').trigger('click')
    expect(option().logic).toEqual({ conditions: null, actions: ['close-option'] })

    await wrapper.get('button[aria-label="Remove rule 1"]').trigger('click')
    expect(option()).not.toHaveProperty('logic')
  })

  it('keeps the rules in the order they are dragged to', async () => {
    const first = { conditions: condition('Summer'), actions: ['close-option'] }
    const second = { conditions: condition('Kids'), actions: ['hide-option'] }
    const { wrapper, option } = mountEditor({ id: 'xl', name: 'XL', logic: [first, second] })
    await open(wrapper)

    await wrapper.get('[data-testid="drag-last-first"]').trigger('click')
    expect(option().logic).toEqual([second, first])
  })

  it('offers every action whatever the option starts as, and names opening by its start', async () => {
    const { wrapper } = mountEditor({ id: 'xl', name: 'XL', default_state: 'hidden', logic: { conditions: condition('Summer'), actions: ['open-option'] } })
    await open(wrapper)

    const then = wrapper.get('select[aria-label="Then"]')
    expect(then.findAll('option').map(o => o.text()).filter(Boolean)).toEqual(['Hide option', 'Close option', 'Show option'])
    // A rule opening the option shows as Show for an option hidden by default
    expect((then.element as HTMLSelectElement).value).toBe('show-option')
    expect(wrapper.get('[data-testid="badge"]').text()).toBe('Hidden · 1 rule')

    await wrapper.get('select[aria-label="Starts"]').setValue('closed')
    await nextTick()
    expect(wrapper.get('select[aria-label="Then"]').findAll('option').map(o => o.text()).filter(Boolean)).toEqual(['Hide option', 'Close option', 'Open option'])
  })
})

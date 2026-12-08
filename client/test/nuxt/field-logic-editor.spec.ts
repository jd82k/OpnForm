import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import { mockNuxtImport } from '@nuxt/test-utils/runtime'
import { defineComponent, h, nextTick, reactive } from 'vue'
import FormBlockLogicEditor from '../../components/open/forms/components/form-logic-components/FormBlockLogicEditor.vue'

mockNuxtImport('useCrisp', () => () => ({ openHelpdeskArticle: () => {} }))

const condition = value => ({
  operatorIdentifier: 'and',
  children: [{ identifier: 'program', value: { operator: 'equals', property_meta: { id: 'program', type: 'text' }, value } }],
})

// A multiple select that lists its options and emits the actions chosen, the one chosen last last
const FlatSelectStub = defineComponent({
  props: { modelValue: { type: Array, default: () => [] }, options: { type: Array, default: () => [] }, name: { type: String, default: '' } },
  emits: ['update:modelValue'],
  setup(props, { emit }) {
    return () => h('div', { 'data-testid': props.name }, props.options.map(option => h('button', {
      type: 'button',
      'data-action': option.value,
      onClick: () => emit('update:modelValue', [...props.modelValue, option.value]),
    }, option.name)))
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

function mountEditor(kit) {
  const field = reactive({ id: 'kit', name: 'Kit size', type: 'text', hidden: false, required: false, disabled: false, ...kit })
  const wrapper = mount(FormBlockLogicEditor, {
    props: { field, form: { properties: [{ id: 'program', name: 'Program', type: 'text' }, field] } },
    global: {
      stubs: {
        FlatSelectInput: FlatSelectStub,
        VueDraggable: VueDraggableStub,
        UPopover: { template: '<div><slot /></div>' },
        UButton: { template: '<button type="button" v-bind="$attrs"><slot /></button>' },
        UModal: true,
        USelectMenu: true,
        UIcon: true,
        ScrollableContainer: true,
        ConditionEditor: true,
      },
    },
  })
  return { wrapper, field }
}

const button = (wrapper, text) => wrapper.findAll('button').find(b => b.text() === text)
const actionsOffered = (wrapper, index) => wrapper.get(`[data-testid="actions-${index}"]`).findAll('button').map(b => b.attributes('data-action'))

describe('FormBlockLogicEditor rules', () => {
  it('adds no logic to a field that has none until a rule is given something', async () => {
    const { wrapper, field } = mountEditor({})
    await button(wrapper, 'Add rule').trigger('click')
    expect(field).not.toHaveProperty('logic')
    expect(wrapper.findAll('[data-testid="field-rule"]')).toHaveLength(2)
  })

  it('stores one rule as an object and several as a list, and goes back to an object', async () => {
    const { wrapper, field } = mountEditor({ logic: { conditions: condition('Summer'), actions: ['hide-block'] } })

    await button(wrapper, 'Add rule').trigger('click')
    await wrapper.get('[data-testid="actions-1"] [data-action="require-answer"]').trigger('click')
    expect(field.logic).toEqual([
      { conditions: condition('Summer'), actions: ['hide-block'] },
      { conditions: null, actions: ['require-answer'] },
    ])

    await wrapper.get('button[aria-label="Remove rule 1"]').trigger('click')
    expect(field.logic).toEqual({ conditions: null, actions: ['require-answer'] })
  })

  it('keeps the rules in the order they are dragged to', async () => {
    const first = { conditions: condition('Summer'), actions: ['hide-block'] }
    const second = { conditions: condition('Kids'), actions: ['show-block'] }
    const { wrapper, field } = mountEditor({ logic: [first, second] })

    await wrapper.get('[data-testid="drag-last-first"]').trigger('click')
    expect(field.logic).toEqual([second, first])
  })

  it('offers actions that keep a setting only with several rules, and drops them from a rule left alone', async () => {
    const { wrapper, field } = mountEditor({ logic: { conditions: condition('Summer'), actions: ['hide-block'] } })
    expect(actionsOffered(wrapper, 0)).toEqual(['hide-block', 'disable-block', 'require-answer'])

    await button(wrapper, 'Add rule').trigger('click')
    expect(actionsOffered(wrapper, 1)).toEqual(['hide-block', 'disable-block', 'require-answer', 'show-block', 'make-it-optional', 'enable-block'])

    await wrapper.get('[data-testid="actions-1"] [data-action="show-block"]').trigger('click')
    await wrapper.get('[data-testid="actions-1"] [data-action="make-it-optional"]').trigger('click')
    await wrapper.get('button[aria-label="Remove rule 1"]').trigger('click')
    await nextTick()
    expect(field.logic).toEqual({ conditions: null, actions: [] })
  })

  it('offers one rule every action that changes a setting', () => {
    const { wrapper } = mountEditor({ disabled: true, logic: { conditions: condition('Summer'), actions: ['hide-block'] } })
    expect(actionsOffered(wrapper, 0)).toEqual(['hide-block', 'enable-block', 'require-answer'])
  })

  it('changes nothing when another field is opened whose logic is stored as an empty list', async () => {
    const { wrapper, field } = mountEditor({})
    field.logic = []
    field.id = 'other'
    await nextTick()
    await nextTick()
    expect(field.logic).toEqual([])
    expect(wrapper.findAll('[data-testid="field-rule"]')).toHaveLength(1)
  })

  it('keeps the action chosen last of two that do not go together', async () => {
    const { wrapper, field } = mountEditor({ logic: [{ conditions: condition('Summer'), actions: [] }, { conditions: condition('Kids'), actions: [] }] })

    await wrapper.get('[data-testid="actions-0"] [data-action="hide-block"]').trigger('click')
    await wrapper.get('[data-testid="actions-0"] [data-action="show-block"]').trigger('click')
    expect(field.logic[0].actions).toEqual(['show-block'])
  })
})

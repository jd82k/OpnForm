<template>
  <div
    v-if="isSelect"
    class="mt-6 border-t pt-4"
    data-testid="option-logic-editor"
  >
    <p class="text-xs font-medium text-gray-600">
      Options
    </p>
    <p class="text-xs text-neutral-400 mt-1 mb-3">
      Each option starts available, closed (greyed out) or hidden, and rules can change that.
      Respondents can only choose available options: one they had chosen is taken away when it
      stops being available.
    </p>

    <div
      v-for="row in rows"
      :key="row.key"
      class="mb-2 rounded-lg border border-gray-200"
    >
      <button
        type="button"
        class="flex w-full items-center gap-2 px-3 py-2 text-left text-sm"
        :aria-expanded="expanded === row.key"
        @click="expanded = expanded === row.key ? null : row.key"
      >
        <span class="flex-grow truncate">{{ row.label }}</span>
        <UBadge
          size="sm"
          variant="subtle"
          :color="rulesOf(row.option).length || startState(row.option) !== 'available' ? 'primary' : 'neutral'"
        >
          {{ summary(row.option) }}
        </UBadge>
        <UIcon
          :name="expanded === row.key ? 'i-heroicons-chevron-up' : 'i-heroicons-chevron-down'"
          class="h-4 w-4 shrink-0 text-gray-400"
        />
      </button>

      <div
        v-if="expanded === row.key"
        class="space-y-3 px-3 pb-3"
      >
        <div>
          <p class="mb-1 text-xs text-gray-600">
            Starts
          </p>
          <USelect
            :model-value="startState(row.option)"
            :items="stateItems"
            value-key="value"
            size="sm"
            class="w-full"
            aria-label="Starts"
            @update:model-value="setStartState(row, $event)"
          />
          <p
            v-if="startState(row.option) === 'hidden'"
            class="mt-1 text-xs text-neutral-400"
          >
            Not offered, and a link cannot choose it; submissions that have it keep it. A rule
            can show it.
          </p>
        </div>

        <div>
          <p class="mb-1 text-xs text-gray-600">
            Rules
          </p>
          <p
            v-if="rulesOf(row.option).length"
            class="mb-2 text-xs text-neutral-400"
          >
            From the top, the first rule whose conditions are true decides; if none is, the option is
            as it starts. Drag a rule to change its place.
          </p>
          <VueDraggable
            :model-value="rulesOf(row.option)"
            handle=".rule-drag-handle"
            :animation="150"
            class="space-y-2"
            @update:model-value="setRules(row, $event)"
          >
            <div
              v-for="(rule, ruleIndex) in rulesOf(row.option)"
              :key="`${row.key}-rule-${ruleIndex}`"
              class="rounded-md border border-gray-200 p-2"
              data-testid="option-rule"
            >
              <div class="mb-2 flex items-center gap-2">
                <UIcon
                  name="i-heroicons-bars-3"
                  class="rule-drag-handle h-4 w-4 shrink-0 cursor-move text-gray-400"
                  aria-hidden="true"
                />
                <span class="flex-grow text-xs font-medium text-gray-600">Rule {{ ruleIndex + 1 }}</span>
                <UButton
                  color="neutral"
                  variant="ghost"
                  size="xs"
                  icon="i-heroicons-trash"
                  :aria-label="`Remove rule ${ruleIndex + 1}`"
                  @click="removeRule(row, ruleIndex)"
                />
              </div>
              <p class="mb-1 text-xs text-gray-600">
                When following condition(s) are true
              </p>
              <UPopover
                :content="{ align: 'start', side: 'left', sideOffset: 8 }"
                :ui="{ content: 'w-[650px] overflow-hidden' }"
                arrow
              >
                <UButton
                  :color="conditionCount(rule) ? 'primary' : 'neutral'"
                  :variant="conditionCount(rule) ? 'subtle' : 'outline'"
                  :icon="conditionCount(rule) ? 'i-heroicons-cog-8-tooth-16-solid' : 'i-heroicons-plus'"
                  size="sm"
                  class="w-full justify-start font-medium"
                >
                  {{ conditionCount(rule) ? `${conditionCount(rule)} condition${conditionCount(rule) > 1 ? 's' : ''}` : 'Add condition' }}
                </UButton>
                <template #content>
                  <ScrollableContainer
                    direction="both"
                    max-width-class="max-w-[650px]"
                    max-height-class="max-h-96"
                    :fade-class="'from-white via-white/80 to-transparent'"
                    left-fade-width="w-4"
                    right-fade-width="w-4"
                    top-fade-height="h-4"
                    bottom-fade-height="h-4"
                    :scroll-tolerance="5"
                  >
                    <condition-editor
                      class="w-full p-4"
                      :model-value="rule?.conditions ?? null"
                      :form="form"
                      @update:model-value="setConditions(row, ruleIndex, $event)"
                    />
                  </ScrollableContainer>
                </template>
              </UPopover>
              <p class="mb-1 mt-2 text-xs text-gray-600">
                Then
              </p>
              <USelect
                :model-value="shownAction(row.option, rule)"
                :items="actionItems(row.option)"
                value-key="value"
                size="sm"
                class="w-full"
                placeholder="Choose an action..."
                aria-label="Then"
                @update:model-value="setAction(row, ruleIndex, $event)"
              />
            </div>
          </VueDraggable>
          <UButton
            color="neutral"
            variant="outline"
            size="sm"
            icon="i-heroicons-plus"
            class="mt-2"
            :disabled="rulesOf(row.option).length >= maxRules"
            @click="addRule(row)"
          >
            Add rule
          </UButton>
        </div>

        <div v-if="canBeClosed(row.option)">
          <p class="mb-1 text-xs text-gray-600">
            Note while closed
          </p>
          <UInput
            :model-value="row.option?.closed_note || ''"
            size="sm"
            class="w-full"
            placeholder="e.g. Full"
            maxlength="255"
            aria-label="Note while closed"
            @update:model-value="setNote(row, $event)"
          />
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { VueDraggable } from 'vue-draggable-plus'
import ConditionEditor from './ConditionEditor.client.vue'
import ScrollableContainer from '~/components/dashboard/ScrollableContainer.vue'
import { OPTION_ACTION_STATES, defaultOptionState, optionRules } from '~/lib/forms/option-states.js'

const props = defineProps({
  field: { type: Object, required: true },
  form: { type: Object, required: true },
})

// As many as the API takes (LogicPropertyValidator::MAX_OPTION_RULES)
const maxRules = 20

const isSelect = computed(() => ['select', 'multi_select'].includes(props.field?.type))
const expanded = ref(null)

const stateItems = [
  { label: 'Available', value: 'available' },
  { label: 'Closed', value: 'closed' },
  { label: 'Hidden', value: 'hidden' },
]

// One row per option, then Other (the respondent's own answer) when the field has it
const rows = computed(() => {
  const options = props.field?.[props.field.type]?.options || []
  const list = options.map((option, index) => ({
    key: `option-${option.id ?? index}`,
    index,
    label: option.name,
    option,
  }))
  if (props.field?.allow_creation === true) {
    list.push({ key: 'other', index: null, label: 'Other (own answer)', option: props.field.other_option || {} })
  }
  return list
})

const startState = option => defaultOptionState(option)
const rulesOf = option => optionRules(option)
const ruleAction = rule => rule?.actions?.[0] ?? null

// Making the option available is "Show" for one hidden by default, "Open" otherwise; both do the same
const openAction = option => (startState(option) === 'hidden' ? 'show-option' : 'open-option')
const actionItems = option => [
  { label: 'Hide option', value: 'hide-option' },
  { label: 'Close option', value: 'close-option' },
  { label: openAction(option) === 'show-option' ? 'Show option' : 'Open option', value: openAction(option) },
]
function shownAction(option, rule) {
  const action = ruleAction(rule)
  return OPTION_ACTION_STATES[action] === 'available' ? openAction(option) : action
}

const canBeClosed = option => startState(option) === 'closed' || rulesOf(option).some(rule => ruleAction(rule) === 'close-option')

function conditionCount(rule) {
  const count = (condition) => {
    if (!condition) return 0
    if (Array.isArray(condition.children)) return condition.children.reduce((total, child) => total + count(child), 0)
    return condition.identifier ? 1 : 0
  }
  return count(rule?.conditions)
}

function summary(option) {
  const state = stateItems.find(item => item.value === startState(option)).label
  const count = rulesOf(option).length
  return count ? `${state} · ${count} rule${count > 1 ? 's' : ''}` : state
}

// Write the option's settings back, leaving out the empty ones
function update(row, changes) {
  const merged = { ...row.option, ...changes }
  for (const key of Object.keys(changes)) {
    if (merged[key] === undefined || merged[key] === null || merged[key] === '') delete merged[key]
  }
  if (row.index === null) {
    props.field.other_option = merged
    return
  }
  const type = props.field.type
  const options = [...(props.field[type]?.options || [])]
  options[row.index] = merged
  props.field[type] = { ...props.field[type], options }
}

// One rule is stored as an object, as before options could have several; several as a list
function setRules(row, rules) {
  update(row, { logic: rules.length === 0 ? undefined : (rules.length === 1 ? rules[0] : [...rules]) })
}

function changeRule(row, ruleIndex, changes) {
  const rules = rulesOf(row.option).map((rule, index) => (index === ruleIndex ? { conditions: null, actions: [], ...rule, ...changes } : rule))
  setRules(row, rules)
}

function setStartState(row, state) {
  update(row, { default_state: state === 'available' ? undefined : state })
}

function addRule(row) {
  setRules(row, [...rulesOf(row.option), { conditions: null, actions: [] }])
}

function removeRule(row, ruleIndex) {
  setRules(row, rulesOf(row.option).filter((rule, index) => index !== ruleIndex))
}

function setConditions(row, ruleIndex, conditions) {
  changeRule(row, ruleIndex, { conditions: conditions ?? null })
}

function setAction(row, ruleIndex, action) {
  changeRule(row, ruleIndex, { actions: action ? [action] : [] })
}

function setNote(row, note) {
  update(row, { closed_note: note })
}
</script>

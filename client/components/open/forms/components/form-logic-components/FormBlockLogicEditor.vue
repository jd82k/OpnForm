<template>
  <div>
    <div class="flex gap-1 border-b pb-2">
      <UButton
        color="neutral"
        variant="ghost"
        size="xs"
        icon="i-heroicons-arrow-down-on-square"
        class="text-neutral-500"
        @click="showCopyFormModal = true"
      >
        Copy from
      </UButton>
      <UButton
        color="neutral"
        variant="ghost"
        size="xs"
        icon="i-heroicons-arrow-up-on-square"
        class="text-neutral-500"
        @click="showCopyToModal = true"
      >
        Copy to
      </UButton>
      <UButton
        color="neutral"
        variant="ghost"
        size="xs"
        icon="i-mdi-clear-outline"
        class="text-neutral-500"
        @click="clearAll"
      >
        Clear
      </UButton>
      <UButton
        color="neutral"
        variant="ghost"
        class="text-neutral-500"
        size="xs"
        icon="i-heroicons-question-mark-circle"
        @click="openHelpArticle"
      />
    </div>

    <p class="mt-4 text-xs text-neutral-400">
      From the top, the first rule whose conditions are true decides whether the field is shown,
      required and enabled, each on its own; if no rule decides one, the field's own setting counts.
      Drag a rule to change its place.
    </p>
    <VueDraggable
      v-model="rules"
      handle=".rule-drag-handle"
      :animation="150"
      class="mt-2 space-y-3"
    >
      <div
        v-for="(rule, ruleIndex) in rules"
        :key="ruleKey(rule)"
        class="p-3 border border-gray-200 rounded-lg bg-gray-50/50 hover:bg-gray-50 transition-colors"
        data-testid="field-rule"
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
            @click="removeRule(ruleIndex)"
          />
        </div>
        <p class="text-xs font-medium text-gray-600 mb-2">When following condition(s) are true</p>
        <UPopover
          :content="{
            align: 'start',
            side: 'left',
            sideOffset: 8
          }"
          :ui="{
            content: 'w-[650px] overflow-hidden'
          }"
          arrow
        >
          <UButton
            :color="countConditions(rule.conditions) ? 'primary' : 'neutral'"
            :variant="countConditions(rule.conditions) ? 'subtle' : 'outline'"
            :icon="countConditions(rule.conditions) ? 'i-heroicons-cog-8-tooth-16-solid' : 'i-heroicons-plus'"
            size="sm"
            class="w-full justify-start font-medium hover:bg-white transition-colors"
          >
            {{ conditionsLabel(rule) }}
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
                v-model="rule.conditions"
                class="w-full p-4"
                :form="form"
              />
            </ScrollableContainer>
          </template>
        </UPopover>

        <p class="text-xs font-medium text-gray-600 mt-3 mb-2">Then apply the following action(s)</p>
        <flat-select-input
          :key="`${resetKey}-${ruleKey(rule)}`"
          v-model="rule.actions"
          :name="`actions-${ruleIndex}`"
          :multiple="true"
          placeholder="Select actions..."
          :options="actionOptions"
          clearable
          @update:model-value="onActionInput(rule)"
        />
      </div>
    </VueDraggable>
    <UButton
      color="neutral"
      variant="outline"
      size="sm"
      icon="i-heroicons-plus"
      class="mt-3"
      :disabled="rules.length >= maxRules"
      @click="addRule"
    >
      Add rule
    </UButton>

    <p class="text-neutral-400 text-xs mt-2">
      Note that hidden fields can never be required.
    </p>

    <UModal
      v-model:open="showCopyFormModal"
      title="Copy logic from another field"
      :description="`Select another field/block to copy its logic and apply it to '${field.name}'.`"
    >
      <template #body>
        <USelectMenu
          v-model="copyFrom"
          :items="copyFromOptions"
          value-key="value"
          placeholder="Choose a field/block..."
          searchable
        />
      </template>

      <template #footer>
        <UButton
          color="neutral"
          variant="outline"
          label="Close"
          @click="showCopyFormModal = false"
        />
        <UButton
          color="primary"
          @click="copyLogic"
          label="Confirm & Copy"
        />
      </template>
    </UModal>

    <UModal
      v-model:open="showCopyToModal"
      title="Copy logic to other fields"
      :description="`Select other fields to copy the logic from '${field.name}' to.`"
    >
      <template #body>
        <USelectMenu
          v-model="copyTo"
          :items="copyToOptions"
          value-key="value"
          placeholder="Choose fields..."
          :multiple="true"
          searchable
        />
      </template>

      <template #footer>
        <UButton
          color="neutral"
          variant="outline"
          label="Close"
          @click="showCopyToModal = false"
        />
        <UButton
          color="primary"
          @click="copyLogicToFields"
          label="Confirm & Copy"
        />
      </template>
    </UModal>
  </div>
</template>

<script>
import ConditionEditor from "./ConditionEditor.client.vue"
import ScrollableContainer from "~/components/dashboard/ScrollableContainer.vue"
import clonedeep from "clone-deep"
import { VueDraggable } from "vue-draggable-plus"
import { fieldLogicRules } from "~/lib/forms/FormLogicPropertyResolver.js"

const LAYOUT_BLOCKS = ["nf-text", "nf-code", "nf-page-break", "nf-divider", "nf-image", "nf-video", "nf-audio"]
const ACTION_NAMES = {
  "show-block": "Show Block",
  "hide-block": "Hide Block",
  "require-answer": "Require answer",
  "make-it-optional": "Make it optional",
  "enable-block": "Enable Block",
  "disable-block": "Disable Block",
}
// Actions one rule cannot take together; the one chosen last is kept
const CONFLICTS = [
  ["show-block", "hide-block"],
  ["require-answer", "make-it-optional"],
  ["enable-block", "disable-block"],
  ["hide-block", "require-answer"],
]
// Keep in sync with LogicPropertyValidator::MAX_FIELD_RULES in the API
const MAX_RULES = 20

const emptyRule = () => ({ conditions: null, actions: [] })
const isEmptyRule = rule => !rule.conditions && !rule.actions?.length

let nextRuleKey = 0
const ruleKeys = new WeakMap()

export default {
  name: "FormBlockLogicEditor",
  components: { ConditionEditor, ScrollableContainer, VueDraggable },
  props: {
    field: {
      type: Object,
      required: false,
    },
    form: {
      type: Object,
      required: false,
    },
  },

  setup() {
    const crisp = useCrisp()
    return {
      crisp
    }
  },

  data() {
    return {
      resetKey: 0,
      // The field's logic is one rule or a list of them (see FormLogicPropertyResolver)
      rules: this.rulesOfField(),
      maxRules: MAX_RULES,
      showCopyFormModal: false,
      copyFrom: null,
      showCopyToModal: false,
      copyTo: [],
    }
  },

  computed: {
    // A field's logic as stored: one rule as an object, as before rules could be several, or a list
    logic() {
      return this.rules.length > 1 ? this.rules : (this.rules[0] ?? emptyRule())
    },
    copyFromOptions() {
      return this.form.properties
        .filter((field) => field.id !== this.field.id && fieldLogicRules(field).some(rule => !isEmptyRule(rule)))
        .map((field) => {
          return { label: field.name, value: field.id }
        })
    },
    copyToOptions() {
      return this.form.properties
        .filter((field) => {
          return field.id !== this.field.id
        })
        .map((field) => {
          return { label: field.name, value: field.id }
        })
    },
    // The actions that change the field's own settings; with several rules, also those that keep
    // them, so that a rule above can stop the rules below. Keep in sync with
    // LogicPropertyValidator::allowedActionsFor in the API.
    actionOptions() {
      const visibility = this.field.hidden ? "show-block" : "hide-block"
      let actions
      if (LAYOUT_BLOCKS.includes(this.field.type)) {
        actions = [visibility]
        if (this.rules.length > 1) actions.push(this.field.hidden ? "hide-block" : "show-block")
      } else {
        actions = [
          visibility,
          this.field.disabled ? "enable-block" : "disable-block",
          this.field.required ? "make-it-optional" : "require-answer",
        ]
        if (this.rules.length > 1) {
          actions.push(...Object.keys(ACTION_NAMES).filter(action => !actions.includes(action)))
        }
      }
      return actions.map(value => ({ name: ACTION_NAMES[value], value }))
    },
  },

  watch: {
    rules: {
      handler() {
        // Opening the tab, or another field, must not change the field's logic: the form would show
        // unsaved changes although nothing was changed. The rules are the field's own objects, so a
        // change within a rule is already in it; one rule is stored as an object, several as a list.
        const stored = fieldLogicRules(this.field)
        if (stored.length === this.rules.length && stored.every((rule, index) => rule === this.rules[index])
          && Array.isArray(this.field.logic) === this.rules.length > 1) return
        // Nothing given and nothing stored, unless the stored list is the editor's own, to keep in shape
        if (this.rules.every(isEmptyRule) && stored.every(isEmptyRule) && this.field.logic !== this.rules) return
        this.field.logic = this.logic
      },
      deep: true,
    },
    "field.id": {
      handler() {
        this.rules = this.rulesOfField()
      },
    },
    // Logic set from elsewhere, e.g. cleared when the field is made internal
    "field.logic"(logic) {
      if (logic !== this.logic) this.rules = this.rulesOfField()
    },
    "field.required": "cleanConditions",
    "field.disabled": "cleanConditions",
    "field.hidden": "cleanConditions",
  },

  methods: {
    rulesOfField() {
      const rules = fieldLogicRules(this.field)
      return rules.length ? rules : [emptyRule()]
    },
    ruleKey(rule) {
      if (!ruleKeys.has(rule)) ruleKeys.set(rule, nextRuleKey++)
      return ruleKeys.get(rule)
    },
    conditionsLabel(rule) {
      const count = this.countConditions(rule.conditions)
      return count ? `${count} condition${count > 1 ? "s" : ""}` : "Add condition"
    },
    countConditions(conditions) {
      if (!conditions) return 0

      // If it's a group with children
      if (conditions.children && Array.isArray(conditions.children)) {
        return conditions.children.reduce((count, child) => {
          // If child has an identifier, it's a rule
          if (child.identifier) {
            return count + 1
          }
          // If child has children, it's a nested group - count recursively
          if (child.children) {
            return count + this.countConditions(child)
          }
          return count
        }, 0)
      }

      // If it's a single rule with identifier
      if (conditions.identifier) {
        return 1
      }

      return 0
    },
    addRule() {
      if (this.rules.length < MAX_RULES) this.rules.push(emptyRule())
    },
    removeRule(index) {
      if (this.rules.length > 1) {
        this.rules.splice(index, 1)
      } else {
        this.rules = [emptyRule()]
      }
      // A rule left alone takes only the actions that change the field's settings
      this.cleanConditions()
    },
    clearAll() {
      this.rules = [emptyRule()]
      this.refreshActions()
    },
    onActionInput(rule) {
      // Of two actions that do not go together, keep the one chosen last
      const kept = []
      for (const action of [...(rule.actions || [])].reverse()) {
        if (!CONFLICTS.some(pair => pair.includes(action) && kept.some(other => other !== action && pair.includes(other)))) {
          kept.unshift(action)
        }
      }
      if (kept.length !== (rule.actions || []).length) {
        rule.actions = kept
        this.refreshActions()
      }
    },
    cleanConditions() {
      const availableActions = this.actionOptions.map(op => op.value)
      for (const rule of this.rules) {
        rule.actions = (rule.actions || []).filter(value => availableActions.includes(value))
      }
      this.refreshActions()
    },
    refreshActions() {
      this.resetKey++
    },
    openHelpArticle() {
      this.crisp.openHelpdeskArticle('how-do-i-add-logic-to-my-form-1lmguq5')
    },
    copyLogic() {
      if (this.copyFrom) {
        const property = this.form.properties.find((property) => {
          return property.id === this.copyFrom
        })
        const rules = fieldLogicRules(property).map(rule => clonedeep(rule))
        if (rules.length) {
          this.rules = rules.slice(0, MAX_RULES)
          this.cleanConditions()
        }
      }
      this.showCopyFormModal = false
    },
    copyLogicToFields() {
      if (this.copyTo.length) {
        this.copyTo.forEach((fieldId) => {
          const targetField = this.form.properties.find(
            (property) => property.id === fieldId
          )
          if (targetField) {
            targetField.logic = clonedeep(this.logic)
          }
        })
      }
      this.showCopyToModal = false
      this.copyTo = []
    },
  },
}
</script>

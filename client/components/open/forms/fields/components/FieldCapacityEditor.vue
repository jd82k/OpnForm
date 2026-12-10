<template>
  <!-- Places for a checkbox or number question, and places per day for a date question -->
  <div
    class="px-4"
    data-testid="field-capacity"
  >
    <EditorSectionHeader
      icon="i-heroicons-user-group"
      title="Places"
    />
    <toggle-switch-input
      :model-value="limitPlaces"
      name="limit_places"
      :label="field.type === 'date' ? 'Limit places per day' : 'Limit places'"
      :help="takerHelp"
      @update:model-value="onLimitPlacesChange"
    />
    <div
      v-if="limitPlaces"
      class="mt-2 space-y-3"
    >
      <p
        v-if="field.type === 'date' && !dayField"
        class="text-xs text-amber-700 dark:text-amber-400"
      >
        Places per day need a date without a time or an end date: turn those off above.
      </p>
      <div class="flex items-center gap-2">
        <label
          class="flex-1 text-sm text-gray-700 dark:text-gray-300"
          for="field_capacity"
        >{{ field.type === 'date' ? 'Places each day' : 'Places' }}</label>
        <span
          v-if="Number.isInteger(field.taken)"
          class="text-xs text-neutral-400 whitespace-nowrap"
          :title="`${field.taken} place(s) taken by completed submissions`"
          data-testid="field_capacity_taken"
        >{{ field.taken }} /</span>
        <TextInput
          id="field_capacity"
          :model-value="field.capacity ?? ''"
          name="field_capacity"
          native-type="number"
          :min="0"
          wrapper-class="mb-0 w-24"
          size="xs"
          placeholder="No limit"
          accessible-label="Places"
          @update:model-value="updateCapacity"
        />
      </div>

      <!-- The form's shared places it takes from -->
      <div
        v-if="field.type !== 'date' && pools.length > 0"
        class="space-y-1"
        data-testid="field-pools"
      >
        <p class="text-xs text-neutral-500">
          {{ field.type === 'number' ? 'The answer also takes as many places from' : 'Ticked, it also takes a place from' }}
        </p>
        <UCheckbox
          v-for="pool in pools"
          :key="pool.id"
          :model-value="field.capacity_pools?.includes(pool.id) === true"
          :label="pool.name || 'Shared places'"
          @update:model-value="togglePool(pool.id, $event === true)"
        />
      </div>
      <CapacityPoolsEditor
        v-if="field.type !== 'date'"
        :form="form"
      />

      <text-input
        v-if="field.type !== 'number'"
        name="capacity_full_note"
        :form="field"
        :label="field.type === 'date' ? 'Note when no day is left' : 'Note when full'"
        placeholder="Full"
        :max-char-limit="255"
      />
      <toggle-switch-input
        :form="field"
        :fill-missing="false"
        name="capacity_show_remaining"
        :label="field.type === 'date' ? 'Show places left on the day chosen' : 'Show places left'"
      />
      <text-input
        v-if="field.capacity_show_remaining"
        name="capacity_remaining_text"
        :form="field"
        label="Places left text"
        placeholder="Places left: {count}"
        help="{count} stands for the number of places left"
        :max-char-limit="255"
      />
      <p
        v-if="closesForm"
        class="rounded-md bg-amber-50 px-3 py-2 text-xs text-amber-800 dark:bg-amber-900/30 dark:text-amber-300"
        data-testid="full-closes-form"
      >
        {{ closesForm }}
      </p>
      <InputHelp help="Only completed submissions count, and deleting one frees its places. Your team can still go over the limit when adding or editing a submission. Save the form to test changes." />
    </div>
  </div>
</template>

<script setup>
import EditorSectionHeader from '~/components/open/forms/components/form-components/EditorSectionHeader.vue'
import CapacityPoolsEditor from './CapacityPoolsEditor.vue'
import { assignField, formPools, isDayField, recountTaker, withoutPools } from '~/lib/forms/capacity-editor.js'

const props = defineProps({
  field: { type: Object, required: true },
  form: { type: Object, required: false, default: null }
})

const pools = computed(() => formPools(props.form))
const dayField = computed(() => isDayField(props.field))

const takerHelp = computed(() => ({
  checkbox: 'Each completed submission that ticks it takes a place. Once none is left, it cannot be ticked',
  number: 'Each completed submission takes as many places as its answer, which must then be a whole number. Once none is left, only 0 can be given',
  date: 'Each day can be chosen by this many completed submissions. A full day can no longer be chosen'
}[props.field.type]))

// What a full required question does: nobody can complete the form, as if it were closed
const closesForm = computed(() => {
  if (!props.field.required) return null
  if (props.field.type === 'checkbox') {
    return 'This question is required: once its places are taken, nobody can tick it, so nobody can complete the form. It works as closing the form. Your team can still add and edit submissions.'
  }
  if (props.field.type === 'date') {
    return 'This question is required: once every day that can be chosen is full, nobody can complete the form. It works as closing the form. Your team can still add and edit submissions.'
  }
  return 'This question is required: once its places are taken, only 0 can be given.'
})

// Shown while the field has places or once turned on
const limitPlacesOn = ref(false)
const limitPlaces = computed(() => limitPlacesOn.value
  || Number.isInteger(props.field.capacity) || props.field.capacity_pools?.length > 0)
watch(() => props.field.id, () => {
  limitPlacesOn.value = false
})

function recount(updated) {
  if (props.field.type === 'date') {
    delete updated.full
    if (Number.isInteger(updated.capacity) && updated.capacity === 0) updated.full = true
    return updated
  }
  return recountTaker(updated, pools.value, updated.capacity_show_remaining)
}

function onLimitPlacesChange(value) {
  limitPlacesOn.value = value
  if (value) return
  const updated = withoutPools(props.field)
  for (const key of ['capacity', 'capacity_full_note', 'capacity_show_remaining', 'capacity_remaining_text']) {
    delete updated[key]
  }
  assignField(props.field, recount(updated))
}

function updateCapacity(value) {
  // Stays on while the box is emptied to type another number
  limitPlacesOn.value = true
  const number = value === '' || value === null || value === undefined ? null : Number(value)
  const updated = { ...props.field }
  delete updated.capacity
  if (Number.isInteger(number) && number >= 0) updated.capacity = number
  assignField(props.field, recount(updated))
}

function togglePool(id, on) {
  const updated = withoutPools(props.field, id)
  if (on) updated.capacity_pools = [...(updated.capacity_pools || []), id]
  assignField(props.field, recount(updated))
}

watch(() => props.field.capacity_show_remaining, () => {
  if (limitPlaces.value) assignField(props.field, recount({ ...props.field }))
})
</script>

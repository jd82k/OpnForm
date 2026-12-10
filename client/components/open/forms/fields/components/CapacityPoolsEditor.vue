<template>
  <!-- The form's shared places, for options of any question and for checkbox and number questions -->
  <div
    class="space-y-2"
    data-testid="capacity-pools"
  >
    <label class="block text-sm font-medium text-gray-700 dark:text-gray-300">
      Shared places
    </label>
    <div
      v-for="(pool, poolIndex) in pools"
      :key="pool.id"
      class="space-y-1"
    >
      <div class="flex items-center gap-2">
        <TextInput
          :model-value="pool.name"
          :name="`pool_${poolIndex}_name`"
          wrapper-class="mb-0 flex-1 min-w-0"
          size="xs"
          placeholder="Name, such as Boat seats"
          :accessible-label="`Name of shared places ${poolIndex + 1}`"
          @update:model-value="updatePool(poolIndex, { name: $event })"
        />
        <span
          v-if="Number.isInteger(pool.taken)"
          class="text-xs text-neutral-400 whitespace-nowrap"
          :title="pool.per_date ? `${pool.taken} place(s) taken on the busiest day` : `${pool.taken} place(s) taken by completed submissions`"
          :data-testid="`pool_${poolIndex}_taken`"
        >{{ pool.taken }} /</span>
        <TextInput
          :model-value="pool.capacity ?? ''"
          :name="`pool_${poolIndex}_capacity`"
          native-type="number"
          :min="0"
          wrapper-class="mb-0 w-20"
          size="xs"
          placeholder="No limit"
          :accessible-label="`Places in ${pool.name || 'shared places'}`"
          @update:model-value="updatePoolCapacity(poolIndex, $event)"
        />
        <UButton
          icon="i-heroicons-trash"
          color="error"
          variant="ghost"
          size="2xs"
          class="shrink-0 opacity-50 hover:opacity-100 transition-opacity"
          :title="`Remove ${pool.name || 'these shared places'}`"
          @click="removePool(poolIndex)"
        />
      </div>
      <USelect
        v-if="dayFields.length > 0 || pool.per_date"
        :model-value="pool.per_date || TOTAL"
        :items="countItems(pool)"
        value-key="value"
        size="xs"
        class="w-full"
        :aria-label="`How ${pool.name || 'shared places'} are counted`"
        :data-testid="`pool_${poolIndex}_per_date`"
        @update:model-value="updatePool(poolIndex, { per_date: $event === TOTAL ? null : $event })"
      />
    </div>
    <UButton
      icon="i-heroicons-plus"
      label="Add shared places"
      color="neutral"
      variant="outline"
      size="xs"
      block
      data-testid="add-capacity-pool"
      @click="addPool"
    />
    <InputHelp help="Shared places belong to the whole form, such as the seats of a boat: options of any question, and checkbox and number questions, can take from them. Each option chosen or box ticked takes one place, and a number answer takes as many places as the number. Whatever takes from them is full when its own places or any of its shared places run out." />
    <InputHelp
      v-if="dayFields.length > 0"
      help="Counted each day of a date question, every day has this many places: a submission takes its places on the day it chose there, and one with no day takes none, so make that date question required. A taken day can still be chosen for other things."
    />
  </div>
</template>

<script setup>
import { formPools, isDayField, recountForm } from '~/lib/forms/capacity-editor.js'

const props = defineProps({
  form: { type: Object, required: false, default: null }
})

const TOTAL = 'total'
const pools = computed(() => formPools(props.form))
const dayFields = computed(() => (props.form?.properties || []).filter(isDayField))

function countItems(pool) {
  const items = [{ label: 'Counted in total', value: TOTAL }]
  for (const field of dayFields.value) items.push({ label: `Counted each day of “${field.name}”`, value: field.id })
  if (pool.per_date && !dayFields.value.some(field => field.id === pool.per_date)) {
    items.push({ label: 'Counted each day of a removed date question', value: pool.per_date })
  }
  return items
}

function setPools(list) {
  if (!props.form) return
  // Settings saved empty come back as a list, which would lose the key
  if (!props.form.settings || Array.isArray(props.form.settings)) props.form.settings = {}
  if (list.length > 0) props.form.settings.capacity_pools = list
  else delete props.form.settings.capacity_pools
}

function addPool() {
  const ids = new Set(pools.value.map(pool => pool.id))
  let id = `pool_${Date.now().toString(36)}`
  while (ids.has(id)) id += '_'
  setPools([...pools.value, { id, name: `Shared places ${pools.value.length + 1}`, capacity: null }])
}

function updatePool(poolIndex, changes) {
  const list = [...pools.value]
  const pool = { ...list[poolIndex], ...changes }
  if (pool.per_date === null) delete pool.per_date
  list[poolIndex] = pool
  setPools(list)
}

function updatePoolCapacity(poolIndex, value) {
  const number = value === '' || value === null || value === undefined ? null : Number(value)
  updatePool(poolIndex, { capacity: Number.isInteger(number) && number >= 0 ? number : null })
}

// Removing shared places takes them off everything of the form that took from them
function removePool(poolIndex) {
  const id = pools.value[poolIndex].id
  setPools(pools.value.filter((_, i) => i !== poolIndex))
  recountForm(props.form, id)
}

// Shared places changed: whatever takes from them
watch(() => JSON.stringify(pools.value), () => recountForm(props.form))
</script>

<template>
  <div
    v-if="['select', 'multi_select'].includes(field.type)"
    class="px-4"
  >
    <EditorSectionHeader
      icon="i-heroicons-chevron-up-down-20-solid"
      title="Select Options"
    />

    <div class="space-y-4">
      <!-- Display Settings -->
      <div class="space-y-3">
        <!-- Option Display Mode -->
        <OptionSelectorInput
          v-model="field.option_display_mode"
          name="option_display_mode"
          seamless
          :options="[
            { name: 'text_only', label: 'Text only' },
            { name: 'text_and_image', label: 'Text & Image' },
            { name: 'image_only', label: 'Image only' }
          ]"
          label="Option display style"
        />

        <!-- Image Size (when images enabled) -->
        <OptionSelectorInput
          v-if="hasImages"
          seamless
          label="Image Size"
          v-model="field.option_image_size"
          name="option_image_size"
          :options="[
            { name: 'sm', label:'Small'},
            { name: 'md', label:'Medium' },
            { name: 'lg', label:'Large' },
          ]"
          :multiple="false"
          :columns="3"
          class="mt-4"
        />
      </div>

      <!-- Options list editor -->
      <div class="space-y-2">
        <label class="block text-sm font-medium text-gray-700 dark:text-gray-300">
          Options
        </label>
        
        <div class="rounded-md border border-neutral-200 dark:border-neutral-700 overflow-hidden">
          <VueDraggable
            v-model="options"
            item-key="id"
            handle=".drag-handle"
            :ghost-class="['opacity-50', 'bg-primary-50', 'dark:bg-primary-900/20']"
            :chosen-class="['bg-primary-100', 'dark:bg-primary-900/30']"
            :animation="200"
            class="divide-y divide-neutral-200 dark:divide-neutral-700"
          >
            <template #default>
              <div
                v-for="(option, index) in options"
                :key="option.id || index"
                class="flex items-center gap-2 px-2 py-1 bg-white dark:bg-neutral-800"
              >
                <!-- Drag handle -->
                <div class="drag-handle flex items-center cursor-grab active:cursor-grabbing text-neutral-400 hover:text-neutral-600 dark:hover:text-neutral-300 p-1">
                  <Icon name="heroicons:bars-3" class="h-4 w-4" />
                </div>

                <!-- Content wrapper -->
                <div class="flex-1 flex gap-2 min-w-0 items-center">
                  <!-- Image input (only when images enabled) -->
                  <div v-if="hasImages" class="shrink-0">
                    <ImageInput
                      :model-value="option.image"
                      :name="`option_${index}_image`"
                      wrapper-class="mb-0"
                      size="xs"
                      compact
                      class="h-8 w-8"
                      @update:model-value="updateOptionImage(index, $event)"
                    />
                  </div>

                  <!-- Text input -->
                  <TextInput
                    :model-value="option.name"
                    :name="`option_${index}_name`"
                    wrapper-class="mb-0 flex-1 min-w-0"
                    size="xs"
                    :ui="{
                      input: '!border-0 !ring-0 !shadow-none !px-0 !bg-transparent',
                      wrapper: '!shadow-none'
                    }"
                    placeholder="Option Text"
                    @update:model-value="updateOptionName(index, $event)"
                  />
                </div>

                <!-- Places: how many completed submissions may choose the option -->
                <div
                  v-if="limitPlaces"
                  class="shrink-0 flex items-center gap-1"
                >
                  <span
                    v-if="Number.isInteger(option.taken)"
                    class="text-xs text-neutral-400 whitespace-nowrap"
                    :title="`${option.taken} completed submission(s) chose it`"
                  >{{ option.taken }} /</span>
                  <TextInput
                    :model-value="option.capacity ?? ''"
                    :name="`option_${index}_capacity`"
                    native-type="number"
                    :min="0"
                    wrapper-class="mb-0 w-20"
                    size="xs"
                    placeholder="No limit"
                    :accessible-label="`Places for ${option.name}`"
                    @update:model-value="updateOptionCapacity(index, $event)"
                  />
                </div>

                <!-- The form's shared places it takes from -->
                <UPopover v-if="limitPlaces && pools.length > 0">
                  <UButton
                    icon="i-heroicons-link"
                    :color="optionPoolIds(option).length ? 'primary' : 'neutral'"
                    :variant="optionPoolIds(option).length ? 'soft' : 'ghost'"
                    size="2xs"
                    :class="['shrink-0 transition-opacity', optionPoolIds(option).length ? '' : 'opacity-50 hover:opacity-100']"
                    :title="poolsTitle(option)"
                    :data-testid="`option_${index}_pools`"
                  />
                  <template #content>
                    <div
                      class="p-3 space-y-2 w-60"
                      :data-testid="`option_${index}_pools_menu`"
                    >
                      <p class="text-xs text-neutral-500">
                        Each time “{{ option.name }}” is chosen, it takes a place from
                      </p>
                      <UCheckbox
                        v-for="pool in pools"
                        :key="pool.id"
                        :model-value="optionPoolIds(option).includes(pool.id)"
                        :label="pool.name || 'Shared places'"
                        @update:model-value="toggleOptionPool(index, pool.id, $event === true)"
                      />
                    </div>
                  </template>
                </UPopover>

                <!-- Exclusive, such as "None of the above" (multi-select only) -->
                <UButton
                  v-if="field.type === 'multi_select'"
                  icon="i-heroicons-no-symbol"
                  :color="option.exclusive ? 'primary' : 'neutral'"
                  :variant="option.exclusive ? 'soft' : 'ghost'"
                  size="2xs"
                  :class="['shrink-0 transition-opacity', option.exclusive ? '' : 'opacity-50 hover:opacity-100']"
                  :title="option.exclusive ? 'Exclusive: choosing it unticks the other answers. Click to turn off' : 'Make exclusive, like “None of the above”: choosing it unticks the other answers'"
                  :aria-pressed="option.exclusive === true"
                  @click="toggleOptionExclusive(index)"
                />

                <!-- Delete button -->
                <UButton
                  icon="i-heroicons-trash"
                  color="error"
                  variant="ghost"
                  size="2xs"
                  class="shrink-0 opacity-50 hover:opacity-100 transition-opacity"
                  :disabled="options.length <= 1"
                  title="Remove option"
                  @click="removeOption(index)"
                />
              </div>
            </template>
          </VueDraggable>
        </div>

        <p
          v-for="warning in renameWarnings"
          :key="warning"
          class="text-xs text-amber-700 dark:text-amber-400"
          data-testid="capacity-rename-warning"
        >
          {{ warning }}
        </p>

        <!-- Add option button -->
        <UButton
          icon="i-heroicons-plus"
          label="Add Option"
          color="neutral"
          variant="outline"
          size="xs"
          block
          class="mt-2"
          @click="addOption"
        />
      </div>

      <!-- Places per option -->
      <div class="space-y-3">
        <toggle-switch-input
          :model-value="limitPlaces"
          name="limit_places"
          label="Limit places per option"
          help="Each option takes as many completed submissions as you set, then it is full"
          @update:model-value="onLimitPlacesChange"
        />
        <template v-if="limitPlaces">
          <OptionSelectorInput
            :model-value="field.capacity_full_state || 'closed'"
            name="capacity_full_state"
            seamless
            :options="[
              { name: 'closed', label: 'Greyed out' },
              { name: 'hidden', label: 'Hidden' }
            ]"
            label="A full option is"
            @update:model-value="field.capacity_full_state = $event === 'hidden' ? 'hidden' : null"
          />
          <text-input
            v-if="field.capacity_full_state !== 'hidden'"
            name="capacity_full_note"
            :form="field"
            label="Note next to a full option"
            placeholder="Full"
            :max-char-limit="255"
          />
          <toggle-switch-input
            :form="field"
            name="capacity_show_remaining"
            label="Show places left"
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
          <!-- The form's shared places, for options of any field -->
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
              class="flex items-center gap-2"
            >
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
                :title="`${pool.taken} place(s) taken by completed submissions`"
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
            <InputHelp help="Shared places belong to the whole form, such as the seats of a boat: options of any question can take from them. Pick them for an option with its link button. Each option chosen takes one place from each of its shared places, and is full when its own places or any of its shared places run out. A submission changed to another option of the same shared places keeps its place." />
          </div>
          <InputHelp help="Only completed submissions count, and deleting one frees its place. A full option stays greyed out or hidden whatever its logic rule says. Your team can still choose it when editing a submission. Save the form to test changes." />
        </template>
      </div>

      <!-- Additional Options -->
      <div class="space-y-3">
        <!-- Use dropdown instead (focused mode only) -->
        <toggle-switch-input
          :fill-missing="false"
          v-if="isFocused"
          :model-value="field.use_focused_selector === false"
          label="Use dropdown instead"
          help="Use classic dropdown instead of focused selector with keyboard shortcuts"
          @update:model-value="onUseDropdownChange"
        />

        <!-- Allow creation (not in focused selector mode, not with images) -->
        <toggle-switch-input
          :fill-missing="false"
          v-if="!isFocusedSelectorActive && !hasImages"
          :form="field"
          name="allow_creation"
          label="Allow respondent to create new options"
          :help="field.without_dropdown ? allowCreationRadioHelp : null"
          @update:model-value="onAllowCreationChange"
        />

        <!-- Use radio buttons -->
        <toggle-switch-input
          :fill-missing="false"
          v-if="!isFocusedSelectorActive"
          :form="field"
          name="without_dropdown"
          label="Use radio buttons"
          @update:model-value="onWithoutDropdownChange"
        />

        <!-- Randomize options -->
        <toggle-switch-input
          :fill-missing="false"
          :form="field"
          name="shuffle_options"
          label="Randomize options order"
        />

        <!-- Min/Max Selection Constraints for multi_select only -->
        <template v-if="field.type === 'multi_select'">
          <div class="flex gap-1">
            <text-input
              name="min_selection"
              native-type="number"
              :min="0"
              class="flex-1"
              :form="field"
              label="Min. required"
              placeholder="1"
              @update:model-value="onMinSelectionChange"
            />
            <text-input
              name="max_selection"
              native-type="number"
              :min="1"
              class="flex-1"
              :form="field"
              label="Max. allowed"
              placeholder="2"
              @update:model-value="onMaxSelectionChange"
            />
            <UButton
              icon="i-heroicons-backspace"
              color="neutral"
              variant="outline"
              class="self-end mb-1"
              title="Clear both values"
              @click="clearMinMaxSelection"
            />
          </div>
          <InputHelp help="Set min/max options allowed, or leave empty for unlimited. Save form to test changes." />
          <InputHelp
            v-if="options.some(option => option.exclusive)"
            help="Exclusive options (marked with the no-entry button) are chosen alone and count as a whole answer, whatever the minimum."
          />
        </template>
      </div>
    </div>
  </div>
</template>

<script setup>
import { VueDraggable } from 'vue-draggable-plus'
import EditorSectionHeader from '~/components/open/forms/components/form-components/EditorSectionHeader.vue'
import ImageInput from '~/components/forms/heavy/ImageInput.vue'

const props = defineProps({
  field: {
    type: Object,
    required: true
  },
  form: {
    type: Object,
    required: false
  }
})

// Get options directly from field
const options = computed({
  get: () => props.field[props.field.type]?.options || [],
  set: (val) => {
    props.field[props.field.type] = { options: val }
  }
})

// The form's shared places (see FormOptionCapacity): in its settings, for options of any field
const pools = computed(() => {
  const list = props.form?.settings?.capacity_pools
  return Array.isArray(list) ? list : []
})

// Computed properties
const isFocused = computed(() => props.form?.presentation_style === 'focused')

const isFocusedSelectorActive = computed(() => {
  return isFocused.value && props.field.use_focused_selector !== false
})

const hasImages = computed(() => ['text_and_image', 'image_only'].includes(props.field.option_display_mode))

// Option management functions
function addOption() {
  // Generate a unique default name
  const existingNames = new Set(options.value.map(o => o.name))
  let counter = options.value.length + 1
  let defaultName = `Option ${counter}`
  while (existingNames.has(defaultName)) {
    counter++
    defaultName = `Option ${counter}`
  }

  const newOption = {
    id: `option_${Date.now()}`,
    name: defaultName,
    image: null
  }
  options.value = [...options.value, newOption]
}

function removeOption(index) {
  if (options.value.length <= 1) return
  const newOptions = [...options.value]
  newOptions.splice(index, 1)
  options.value = newOptions
}

function updateOptionName(index, value) {
  const newOptions = [...options.value]
  let option = { ...newOptions[index], name: value }
  if (Number.isInteger(option.taken)) {
    // The submissions counted chose the name the form was loaded with
    const saved = savedOptions.get(option.id)
    option.taken = saved && saved.name === value ? saved.taken : 0
    if (Number.isInteger(option.capacity)) option = withCapacity(option, option.capacity)
  }
  newOptions[index] = option
  options.value = newOptions
}

// Places per option (see option-states.js): shown while any option has places or once turned on
const limitPlacesOn = ref(false)
const limitPlaces = computed(() => limitPlacesOn.value
  || options.value.some(option => Number.isInteger(option.capacity) || option.capacity_pools?.length > 0))

function onLimitPlacesChange(value) {
  limitPlacesOn.value = value
  if (value) return
  options.value = options.value.map(option => withCapacity(withoutPools(option), null))
  for (const key of ['capacity_full_state', 'capacity_full_note', 'capacity_show_remaining', 'capacity_remaining_text']) {
    delete props.field[key]
  }
}

// The option with the capacity given (null for none), and the preview's full and places left
function withCapacity(option, capacity) {
  const updated = { ...option }
  delete updated.capacity
  if (capacity !== null) updated.capacity = capacity
  return recounted(updated)
}

// The preview's full and places left worked out again from the submissions the form was loaded
// with: the fewest of the option's own places left and those of its shared places
function recounted(option, field = props.field) {
  const updated = { ...option }
  delete updated.full
  delete updated.remaining
  const left = []
  if (Number.isInteger(updated.capacity) && Number.isInteger(updated.taken)) {
    left.push(Math.max(0, updated.capacity - updated.taken))
  }
  for (const pool of pools.value) {
    if (updated.capacity_pools?.includes(pool.id) && Number.isInteger(pool.capacity)) {
      left.push(Math.max(0, pool.capacity - (Number.isInteger(pool.taken) ? pool.taken : 0)))
    }
  }
  if (left.length === 0) return updated
  updated.full = Math.min(...left) === 0
  if (field.capacity_show_remaining) updated.remaining = Math.min(...left)
  return updated
}

watch(() => props.field.capacity_show_remaining, () => {
  if (!limitPlaces.value) return
  const updated = options.value.map(option => recounted(option))
  // Opening another field's settings changes nothing
  if (JSON.stringify(updated) !== JSON.stringify(options.value)) options.value = updated
})

// Shared places changed: the options of every field that take from them
watch(() => JSON.stringify(pools.value), () => {
  for (const property of props.form?.properties || []) {
    const list = property?.[property?.type]?.options
    if (!Array.isArray(list) || !list.some(option => option?.capacity_pools?.length > 0)) continue
    const updated = list.map(option => recounted(option, property))
    if (JSON.stringify(updated) !== JSON.stringify(list)) {
      property[property.type] = { ...property[property.type], options: updated }
    }
  }
})

function setPools(list) {
  if (!props.form) return
  // Settings saved empty come back as a list, which would lose the key
  if (!props.form.settings || Array.isArray(props.form.settings)) props.form.settings = {}
  if (list.length > 0) props.form.settings.capacity_pools = list
  else delete props.form.settings.capacity_pools
}

function addPool() {
  limitPlacesOn.value = true
  const ids = new Set(pools.value.map(pool => pool.id))
  let id = `pool_${Date.now().toString(36)}`
  while (ids.has(id)) id += '_'
  setPools([...pools.value, { id, name: `Shared places ${pools.value.length + 1}`, capacity: null }])
}

function updatePool(poolIndex, changes) {
  const list = [...pools.value]
  list[poolIndex] = { ...list[poolIndex], ...changes }
  setPools(list)
}

function updatePoolCapacity(poolIndex, value) {
  const number = value === '' || value === null || value === undefined ? null : Number(value)
  updatePool(poolIndex, { capacity: Number.isInteger(number) && number >= 0 ? number : null })
}

// Removing shared places takes them off every option of the form that took from them
function removePool(poolIndex) {
  const id = pools.value[poolIndex].id
  setPools(pools.value.filter((_, i) => i !== poolIndex))
  for (const property of props.form?.properties || []) {
    const list = property?.[property?.type]?.options
    if (!Array.isArray(list) || !list.some(option => option?.capacity_pools?.includes(id))) continue
    property[property.type] = {
      ...property[property.type],
      options: list.map(option => recounted(withoutPools(option, id), property))
    }
  }
}

// The option without the shared places given, or without any
function withoutPools(option, id = null) {
  const updated = { ...option }
  const kept = id === null ? [] : (updated.capacity_pools || []).filter(poolId => poolId !== id)
  delete updated.capacity_pools
  if (kept.length > 0) updated.capacity_pools = kept
  return updated
}

function optionPoolIds(option) {
  return pools.value.filter(pool => option.capacity_pools?.includes(pool.id)).map(pool => pool.id)
}

function poolsTitle(option) {
  const names = pools.value.filter(pool => option.capacity_pools?.includes(pool.id)).map(pool => pool.name)
  return names.length > 0 ? `Takes a place from ${names.join(', ')}. Click to change` : 'Take places from shared places'
}

function toggleOptionPool(index, id, on) {
  const newOptions = [...options.value]
  const option = withoutPools(newOptions[index], id)
  if (on) option.capacity_pools = [...(option.capacity_pools || []), id]
  newOptions[index] = recounted(option)
  options.value = newOptions
}

function updateOptionCapacity(index, value) {
  // Stays on while the box is emptied to type another number
  limitPlacesOn.value = true
  const newOptions = [...options.value]
  const number = value === '' || value === null || value === undefined ? null : Number(value)
  newOptions[index] = withCapacity(newOptions[index], Number.isInteger(number) && number >= 0 ? number : null)
  options.value = newOptions
}

// Submissions store an option's name: renaming an option with a capacity leaves the submissions
// that chose the old name out of its count
let savedOptions = new Map()
watch(() => props.field.id, () => {
  savedOptions = new Map((props.field[props.field.type]?.options || []).map(option => [option.id, { name: option.name, taken: option.taken }]))
  limitPlacesOn.value = (props.field[props.field.type]?.options || []).some(option => Number.isInteger(option.capacity))
}, { immediate: true })
const renameWarnings = computed(() => options.value
  .filter(option => Number.isInteger(option.capacity))
  .map(option => ({ option, saved: savedOptions.get(option.id) }))
  .filter(({ option, saved }) => saved && saved.name !== option.name && saved.taken > 0)
  .map(({ option, saved }) => `${saved.taken} submission(s) chose “${saved.name}”: once renamed to “${option.name}”, they no longer count toward its places.`)
  .concat(options.value
    .filter(option => savedOptions.get(option.id)?.name !== undefined && savedOptions.get(option.id).name !== option.name
      && pools.value.some(pool => option.capacity_pools?.includes(pool.id) && pool.taken > 0))
    .map(option => `Submissions that chose “${savedOptions.get(option.id).name}” no longer take shared places once it is renamed to “${option.name}”.`)))

function toggleOptionExclusive(index) {
  const newOptions = [...options.value]
  const { exclusive, ...option } = newOptions[index]
  newOptions[index] = exclusive ? option : { ...option, exclusive: true }
  options.value = newOptions
}

function updateOptionImage(index, url) {
  const newOptions = [...options.value]
  newOptions[index] = {
    ...newOptions[index],
    image: url
  }
  options.value = newOptions
}

// Field settings handlers
function onUseDropdownChange(val) {
  props.field.use_focused_selector = !val
  if (props.field.use_focused_selector) {
    props.field.without_dropdown = false
    props.field.allow_creation = false
  }
}

const allowCreationRadioHelp = 'Adds an "Other" choice with a text box, whose text is the answer'

function onAllowCreationChange(val) {
  props.field.allow_creation = val
}

function onWithoutDropdownChange(val) {
  props.field.without_dropdown = val
  if (props.field.without_dropdown) {
    props.field.use_focused_selector = false
  }
}

function onMinSelectionChange(val) {
  props.field.min_selection = val ? parseInt(val) : null
}

function onMaxSelectionChange(val) {
  props.field.max_selection = val ? parseInt(val) : null
}

function clearMinMaxSelection() {
  props.field.min_selection = null
  props.field.max_selection = null
}
</script>

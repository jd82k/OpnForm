<template>
  <InputWrapper v-bind="inputWrapperProps">
    <template #label>
      <slot name="label" />
    </template>

    <div
      ref="field"
      data-date-field
      class="relative flex items-stretch"
      :class="[
        ui.input({ class: props.ui?.slots?.input, isOpen: active }),
        ownMessageShown ? '!ring-red-500 !ring-2 !border-transparent' : '',
      ]"
      @focusin="focused = true"
      @focusout="onFocusOut"
      @pointerdown="focused = true"
      @input="focused = true"
    >
      <div
        class="flex min-w-0 grow items-center gap-x-2"
        :class="ui.inner({ class: props.ui?.slots?.inner })"
      >
        <UPopover
          v-model:open="pickerOpen"
          :disabled="props.disabled"
          :content="{ side: 'bottom', align: 'start', 'aria-label': calendarLabel }"
          :ui="{ content: props.isDark ? 'dark' : '' }"
        >
          <button
            type="button"
            data-action="calendar"
            class="flex shrink-0 items-center rounded text-neutral-500 hover:text-neutral-900 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-form/100 disabled:cursor-not-allowed dark:text-neutral-400 dark:hover:text-neutral-100"
            :disabled="props.disabled"
            :aria-label="calendarLabel"
          >
            <Icon
              name="heroicons:calendar-20-solid"
              class="h-4 w-4"
              dynamic
            />
          </button>
          <template #content>
            <UCalendar
              :model-value="calendarValue"
              :range="props.dateRange"
              :min-value="calendarBounds.min"
              :max-value="calendarBounds.max"
              :is-date-unavailable="isFullDay"
              :locale="props.locale"
              :week-starts-on="weekStart"
              :default-placeholder="calendarStart"
              prevent-deselect
              color="form"
              class="p-2"
              :style="calendarStyle"
              @update:model-value="pickFromCalendar"
            />
          </template>
        </UPopover>

        <div
          :key="fieldKey"
          role="group"
          :aria-label="groupName"
          class="flex min-w-0 grow cursor-text flex-wrap items-center gap-x-1"
          @click="focusFromBlank"
        >
          <DateParts
            ref="startParts"
            v-bind="partProps"
            :first-id="props.id || props.name"
            :group-label="props.dateRange ? `${groupName}, ${$t('forms.dateInput.start')}` : groupName"
            :model-value="typed.start"
            @update:model-value="v => { typed.start = v; save() }"
            @state="s => (states.start = s)"
          />
          <!-- The dash stays with the end date when the range wraps onto two lines. -->
          <span
            v-if="props.dateRange"
            class="inline-flex items-center"
          >
            <span
              class="px-1 text-neutral-400"
              aria-hidden="true"
            >–</span>
            <DateParts
              ref="endParts"
              v-bind="partProps"
              :group-label="`${groupName}, ${$t('forms.dateInput.end')}`"
              :model-value="typed.end"
              @update:model-value="v => { typed.end = v; save() }"
              @state="s => (states.end = s)"
            />
          </span>
        </div>
      </div>

      <button
        v-if="hasValue && !props.disabled"
        type="button"
        data-action="clear"
        class="shrink-0 rounded-e-[inherit]"
        :class="ui.clearButton({ class: props.ui?.slots?.clearButton })"
        :aria-label="[props.label || props.accessibleLabel, $t('forms.dateInput.clear')].filter(Boolean).join(' — ')"
        @click="clear"
      >
        <Icon
          name="heroicons:x-mark-20-solid"
          class="h-5 w-5 text-neutral-500"
          width="2em"
          dynamic
        />
      </button>
    </div>
    <!-- Outside a form with validation, the field says what is wrong itself. -->
    <p
      v-if="ownMessageShown"
      :id="ownMessageId"
      class="mt-1 text-sm text-red-500"
      role="alert"
    >
      {{ errorText }}
    </p>

    <template
      v-if="$slots.help"
      #help
    >
      <slot name="help" />
    </template>
    <template
      v-if="$slots.error"
      #error
    >
      <slot name="error" />
    </template>
  </InputWrapper>
</template>

<script setup>
// A date question: the date typed in boxes (DateParts), or picked in the calendar. With time,
// the hour and minutes too; with a range, a start and an end. Only a whole, allowed answer is
// saved; anything else stays in the boxes with a message, and the form doesn't go on while one
// shows (field-problems.js).
import { computed, getCurrentInstance, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { today, getLocalTimeZone } from '@internationalized/date'
import { inputProps, useFormInput } from '../useFormInput.js'
import DateParts from './components/DateParts.vue'
import { STORED_FORMAT, existsHere, limits, toFieldValue, toStored } from '~/lib/forms/date-value.js'
import { timeLayout } from '~/lib/forms/date-format.js'
import { fieldsStartedAgain, setFieldProblem } from '~/lib/forms/field-problems.js'
import { tailwindcssPaletteGenerator } from '~/lib/colors.js'
import { dateInputTheme } from '~/lib/forms/themes/date-input.theme.js'

const props = defineProps({
  ...inputProps,
  withTime: { type: Boolean, default: false },
  dateRange: { type: Boolean, default: false },
  disablePastDates: { type: Boolean, default: false },
  disableFutureDates: { type: Boolean, default: false },
  dateFormat: { type: String, default: 'dd/MM/yyyy' },
  // '24', '12', or a time pattern such as HH:mm or h:mm a (date-format.js).
  timeFormat: { type: String, default: '24' },
  outputDateFormat: { type: String, default: STORED_FORMAT },
  // Days that cannot be chosen, as yyyy-MM-dd: those with no places left
  disabledDays: { type: Array, default: () => [] },
})

const {
  ui,
  compVal,
  hasError,
  hasValidation,
  resolvedForm,
  inputWrapperProps,
  descriptionIds,
} = useFormInput(props, getCurrentInstance(), {
  variants: dateInputTheme,
})
const { t } = useI18n()

const field = ref(null)
const startParts = ref(null)
const endParts = ref(null)
const pickerOpen = ref(false)
const focused = ref(false)
const fieldKey = ref(0)
const states = reactive({ start: 'empty', end: 'empty' })
// What each set of boxes holds as a whole date (and time), or null.
const typed = reactive({ start: null, end: null })
// Why a whole date isn't saved: 'noSuchTime' (the clocks skip it), 'noPast', 'noFuture' or
// 'endBeforeStart'.
const refusal = ref(null)
// The answer this field last saved, to tell it apart from a change made from outside.
let lastSaved

const groupName = computed(() => props.label || props.accessibleLabel || t('forms.dateInput.select'))
const calendarLabel = computed(() => [props.label || props.accessibleLabel, t('forms.dateInput.select')].filter(Boolean).join(' — '))
const active = computed(() => focused.value || pickerOpen.value)
const ownMessageId = computed(() => `${props.id || props.name}-date-error`)
const partProps = computed(() => ({
  withTime: props.withTime,
  time: timeLayout(props.timeFormat),
  dateFormat: props.dateFormat,
  locale: props.locale,
  disabled: props.disabled,
  color: props.color,
  dayPeriodLabel: t('forms.dateInput.dayPeriod'),
  invalid: showError.value || hasError.value,
  describedBy: ownMessageShown.value ? ownMessageId.value : descriptionIds.value,
}))
// The calendar opens in the form's color: it is not inside the form on the page.
const calendarStyle = computed(() => {
  const shades = tailwindcssPaletteGenerator(props.color)?.primary ?? {}
  return {
    '--color-form': props.color,
    '--form-color': props.color,
    ...Object.fromEntries(Object.entries(shades).map(([shade, value]) => [`--color-form-${shade}`, value])),
  }
})
// Today is looked up again each time the calendar opens (a page can stay open past midnight).
const calendarBounds = computed(() => (pickerOpen.value, limits({ ...props, withTime: false })))
// A day with no places left shows struck out in the calendar and cannot be picked there; one typed
// in is taken away by the form (option-states.js), with a message
const isFullDay = date => props.disabledDays.includes(date.toString())
const weekStart = computed(() => {
  try {
    const locale = new Intl.Locale(props.locale)
    const info = locale.getWeekInfo?.() ?? locale.weekInfo
    return (info?.firstDay ?? 7) % 7
  } catch {
    return 0
  }
})

// The boxes start from the answer, and start again when it changes from outside (a reset, a
// prefill, a submission opened for editing) or the question changes.
let original = 'null'
function fromAnswer() {
  const value = compVal.value
  original = JSON.stringify(value ?? null)
  const [start, end] = Array.isArray(value) ? value : [value, null]
  typed.start = toFieldValue(start, props.withTime)
  typed.end = props.dateRange ? toFieldValue(end, props.withTime) : null
  refusal.value = null
  lastSaved = undefined
}
fromAnswer()
watch(compVal, (value) => {
  if (JSON.stringify(value ?? null) === lastSaved) return
  fromAnswer()
  fieldKey.value++
})
watch(() => fieldsStartedAgain(resolvedForm.value), () => {
  fromAnswer()
  fieldKey.value++
})
watch(() => [props.dateRange, props.withTime], ([range], [wasRange]) => {
  // One date and a range don't fit each other's answer: switching between them starts it empty,
  // such as the pre-filled value in the editor when "Include end date" is switched.
  if (range !== wasRange && compVal.value != null) compVal.value = null
  fromAnswer()
  fieldKey.value++
})

// A half-typed date, a date that doesn't exist, or one the field doesn't allow: not saved, and
// shown in red with a reason. A date that can't be right is said at once; one still being typed
// only once the person has left the field.
const problem = computed(() => {
  const list = props.dateRange ? [states.start, states.end] : [states.start]
  const incomplete = props.withTime ? 'incompleteTime' : 'incomplete'
  if (list.includes('bad')) return 'noSuchDate'
  if (list.includes('badTime')) return 'noSuchTime'
  if (list.includes('partial')) return incomplete
  if (list.includes('noPeriod')) return 'noDayPeriod'
  if (props.dateRange && list.includes('ok') && list.includes('empty')) return incomplete
  return refusal.value
})
const UNFINISHED = ['incomplete', 'incompleteTime', 'noDayPeriod']
// Once said, a message stays until the person types again: the caret coming back into the field
// (the form puts it there when it is sent with a problem) doesn't hide it.
const said = ref(false)
const showError = computed(() => !!problem.value && !pickerOpen.value
  && (!focused.value || !UNFINISHED.includes(problem.value) || said.value))
watch(showError, (shown) => { if (shown) said.value = true })
const errorText = computed(() => (problem.value ? t(`forms.dateInput.${problem.value}`) : ''))
const ownMessageShown = computed(() => showError.value && !hasValidation.value)
const hasValue = computed(() => (props.dateRange ? [states.start, states.end] : [states.start]).some(s => s !== 'empty'))

// In a form, the message goes with the form's other errors (under the field, and in the list
// shown when the form is sent), and the form doesn't go on while there is a problem.
let messageShown = null
function showMessageInForm() {
  if (!hasValidation.value) return
  const form = resolvedForm.value
  // A disabled field can't be put right, so it doesn't stop the form.
  setFieldProblem(form, props.name, problem.value && !props.disabled ? errorText.value : null)
  const wanted = showError.value ? errorText.value : null
  if (wanted && form.errors.get(props.name) !== wanted) form.errors.set(props.name, wanted)
  else if (!wanted && messageShown && form.errors.get(props.name) === messageShown) form.errors.clear(props.name)
  messageShown = wanted
}
watch([problem, showError, errorText, () => props.disabled], showMessageInForm, { immediate: true })
onBeforeUnmount(() => {
  if (!hasValidation.value) return
  const form = resolvedForm.value
  setFieldProblem(form, props.name, null)
  if (messageShown && form.errors.get(props.name) === messageShown) form.errors.clear(props.name)
})

function refusalFor(v) {
  if (!v) return null
  if (!existsHere(v)) return 'noSuchTime'
  const { min, max } = limits(props)
  if (min && v.compare(min) < 0) return 'noPast'
  if (max && v.compare(max) > 0) return 'noFuture'
  return null
}

// Saved only when whole and allowed: one date, or both ends of a range. While the boxes hold
// something else (a date typed halfway, or one not allowed), the answer stays the last one settled,
// so that a form saved some other way (the editor's Save, going back a page) doesn't lose it.
// An answer is settled when it comes from outside, when the person leaves the field or closes the
// calendar with a whole date, and when the boxes are emptied; not on the way, such as 1:00 while
// 14:00 is retyped.
watch([focused, pickerOpen], ([nowFocused, open], [wasFocused, wasOpen]) => {
  const left = (wasFocused && !nowFocused) || (wasOpen && !open)
  if (left && !problem.value) original = JSON.stringify(compVal.value ?? null)
})
function save() {
  said.value = false
  const { start, end } = typed
  refusal.value = refusalFor(start) ?? refusalFor(end)
    ?? (props.dateRange && start && end && end.compare(start) < 0 ? 'endBeforeStart' : null)
  const stored = v => toStored(v, props.outputDateFormat)
  let value
  if (problem.value) value = JSON.parse(original)
  else if (props.dateRange) value = start && end ? [stored(start), stored(end)] : null
  else value = start ? stored(start) : null
  if (value === null) original = 'null'
  lastSaved = JSON.stringify(value)
  if (JSON.stringify(compVal.value ?? null) !== lastSaved) {
    // Saving takes the field's errors out of the form; the message goes back if it still applies.
    compVal.value = value
    messageShown = null
  }
  showMessageInForm()
}

function onFocusOut(event) {
  if (!field.value?.contains(event.relatedTarget)) focused.value = false
}

// A tap anywhere else on the page also counts as leaving: iPhone Safari does not always take
// the focus away from the box when the keyboard is put away or the page is tapped. A touch
// that scrolls the page is cancelled, and doesn't count.
let tapOutside = false
const listeners = {
  pointerdown: (event) => { tapOutside = !!field.value && !field.value.contains(event.target) },
  pointercancel: () => { tapOutside = false },
  pointerup: () => {
    if (tapOutside) focused.value = false
    tapOutside = false
  },
}
onMounted(() => Object.entries(listeners).forEach(([name, fn]) => document.addEventListener(name, fn, true)))
onBeforeUnmount(() => Object.entries(listeners).forEach(([name, fn]) => document.removeEventListener(name, fn, true)))

// A tap on the blank part of the field goes to the first empty box, or the last one.
function focusFromBlank(event) {
  if (event.target.closest('input, button')) return
  const inputs = [...field.value.querySelectorAll('input[data-segment]')]
  const target = inputs.find(i => !i.value) ?? inputs.at(-1)
  if (!target) return
  target.focus()
  target.setSelectionRange(target.value.length, target.value.length)
}

// The calendar shows the days in the boxes, even ones not saved yet.
const calendarDays = computed(() => ({
  start: startParts.value?.typedDay() ?? null,
  end: endParts.value?.typedDay() ?? null,
}))
const calendarValue = computed(() => {
  const { start, end } = calendarDays.value
  if (!props.dateRange) return start
  return { start: start ?? undefined, end: end ?? undefined }
})
const calendarStart = computed(() => calendarDays.value.start ?? today(getLocalTimeZone()))

function goToEmptyTimeBox() {
  nextTick(() => {
    const box = field.value?.querySelector('input[data-part="hour"]:placeholder-shown, input[data-part="minute"]:placeholder-shown')
    box?.focus()
  })
}

// A day picked in the calendar goes into the boxes; a time typed so far stays. With no time
// yet, the caret goes to the hour (rather than a silent midnight).
function pickFromCalendar(value) {
  if (!props.dateRange) {
    if (value) startParts.value.setDate(value)
    pickerOpen.value = false
  } else {
    startParts.value.setDate(value?.start ?? null)
    endParts.value.setDate(value?.end ?? null)
    if (!(value?.start && value?.end)) return
    pickerOpen.value = false
  }
  if (props.withTime) goToEmptyTimeBox()
}

function clear() {
  typed.start = null
  typed.end = null
  states.start = 'empty'
  states.end = 'empty'
  save()
  fieldKey.value++
  nextTick(() => field.value?.querySelector('input[data-segment]')?.focus())
}
</script>

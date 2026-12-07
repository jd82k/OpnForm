<template>
  <span data-date-parts class="inline-flex flex-wrap items-center">
    <!-- A date, and a time, read left to right as numbers do in right-to-left text (01/02/2027),
         while the date and the time, like the two dates of a range, follow the form's direction. -->
    <span dir="ltr" class="inline-flex items-center">
      <template v-for="(part, i) in order" :key="part">
        <span v-if="i > 0" class="px-px text-neutral-400" aria-hidden="true">{{ separator }}</span>
        <span class="inline-grid">
          <!-- Invisible copies set the box's width (see sizers). -->
          <span v-for="sizer in sizers(part)" :key="sizer" :class="sizerClass" aria-hidden="true">{{ sizer }}</span>
          <input
            :id="i === 0 ? firstId : undefined"
            data-segment
            :data-part="part"
            :value="text[part]"
            v-bind="inputAttrs(part)"
          >
        </span>
      </template>
    </span>
    <template v-if="withTime">
      <span class="w-2" aria-hidden="true" />
      <DayPeriod v-if="twelveHour && periods.before" />
      <span dir="ltr" class="inline-flex items-center">
        <template v-for="(part, i) in ['hour', 'minute']" :key="part">
          <span v-if="i > 0" class="px-px text-neutral-400" aria-hidden="true">{{ time.separator }}</span>
          <span class="inline-grid">
            <span v-for="sizer in sizers(part)" :key="sizer" :class="sizerClass" aria-hidden="true">{{ sizer }}</span>
            <input
              data-segment
              :data-part="part"
              :value="text[part]"
              v-bind="inputAttrs(part)"
            >
          </span>
        </template>
      </span>
      <DayPeriod v-if="twelveHour && !periods.before" />
    </template>
  </span>
</template>

<script setup>
// One date (and time) typed in boxes: month, day and year in the format's order, then hour and
// minute. A box hands over to the next once it is full; Backspace in an empty box goes on in the
// one before. The words come in the form's language.
import { computed, h, nextTick, reactive, watch } from 'vue'
import { CalendarDate, CalendarDateTime } from '@internationalized/date'
import { dateOrder } from '~/lib/forms/date-value.js'
import { dayPeriods, fieldNames, placeholders } from '~/lib/forms/date-locale.js'
import { contrastingTextClass } from '~/lib/forms/contrasting-text.js'

const props = defineProps({
  modelValue: { type: Object, default: null },
  withTime: { type: Boolean, default: false },
  // From timeLayout(): { hourCycle: 12 | 24, padHour, separator }.
  time: { type: Object, default: () => ({ hourCycle: 24, padHour: true, separator: ':' }) },
  dateFormat: { type: String, default: 'MM-dd-yyyy' },
  locale: { type: String, default: 'en' },
  firstId: { type: String, default: undefined },
  groupLabel: { type: String, default: 'Date' },
  disabled: { type: Boolean, default: false },
  // The form's color, for the chosen AM or PM; and the name of the AM/PM pair for screen readers.
  color: { type: String, default: null },
  dayPeriodLabel: { type: String, default: 'AM or PM' },
  // The field's message, while one shows: read out with each box.
  invalid: { type: Boolean, default: false },
  describedBy: { type: String, default: undefined },
})
// state: 'empty', 'partial' (some boxes still empty), 'noPeriod' (only AM/PM missing),
// 'bad' (no such date), 'badTime' (no such time) or 'ok'.
const emit = defineEmits(['update:modelValue', 'state'])

const LENGTH = { month: 2, day: 2, year: 4, hour: 2, minute: 2 }
const DIGITS = { month: '00', day: '00', year: '0000', hour: '00', minute: '00' }
const SEPARATOR_KEYS = ['/', '-', '.', ' ', ':', ',']
const sizerClass = 'invisible col-start-1 row-start-1 whitespace-pre px-0.5 tabular-nums'
// w-0 plus min-w-full: the input takes the sizers' width instead of its own default width.
const inputClass = 'col-start-1 row-start-1 w-0 min-w-full rounded bg-transparent px-0.5 text-start tabular-nums outline-none placeholder:text-neutral-400 dark:placeholder:text-neutral-500 focus:bg-form/10 disabled:cursor-not-allowed'

const format = computed(() => dateOrder(props.dateFormat) ?? { order: ['month', 'day', 'year'], separator: '/', twoDigits: { day: true, month: true } })
const order = computed(() => format.value.order)
const separator = computed(() => format.value.separator ?? '/')
const words = computed(() => placeholders(props.locale))
const names = computed(() => fieldNames(props.locale))
const periods = computed(() => dayPeriods(props.locale))
const twelveHour = computed(() => props.time.hourCycle === 12)
const chosenText = computed(() => contrastingTextClass(props.color))
const text = reactive({ month: '', day: '', year: '', hour: '', minute: '', dayPeriod: '' })
let lastSent = null

// A filled box is as wide as what is in it; an empty one as its placeholder (or two digits).
function sizers(part) {
  return text[part] ? [text[part]] : [DIGITS[part], words.value[part]]
}

function inputAttrs(part) {
  return {
    type: 'text',
    size: 1,
    inputmode: 'numeric',
    autocomplete: 'off',
    enterkeyhint: 'next',
    placeholder: words.value[part],
    'aria-label': `${props.groupLabel} — ${names.value[part]}`,
    'aria-invalid': props.invalid || undefined,
    'aria-describedby': props.describedBy,
    disabled: props.disabled,
    class: inputClass,
    onBeforeinput: e => onBeforeInput(part, e),
    onInput: e => onInput(part, e),
    onKeydown: e => onKeydown(part, e),
    onBlur: () => onBlur(part),
    onPaste: e => onPaste(e),
    onCompositionend: e => onInput(part, { target: e.target, inputType: 'insertText' }),
  }
}

// Digits typed on an Arabic, Persian or full-width (Japanese, Chinese) keyboard, as 0-9.
const DIGIT_ZEROS = [0x660, 0x6F0, 0x966, 0xFF10]
function asciiDigits(value) {
  return value.replace(/[\u0660-\u0669\u06F0-\u06F9\u0966-\u096F\uFF10-\uFF19]/g, (c) => {
    const code = c.charCodeAt(0)
    return String(code - DIGIT_ZEROS.findLast(zero => code >= zero))
  })
}

// AM and PM: two buttons, since a phone's number pad has no letters.
const DayPeriod = () => h('span', {
  class: 'mx-1 inline-flex overflow-hidden rounded-md border border-neutral-300 text-sm dark:border-neutral-600',
  role: 'radiogroup',
  'aria-label': `${props.groupLabel} — ${props.dayPeriodLabel}`,
}, ['AM', 'PM'].map(period => h('button', {
  type: 'button',
  role: 'radio',
  'aria-checked': text.dayPeriod === period,
  'data-period': period,
  disabled: props.disabled,
  // One stop for Tab: the chosen one, or AM while neither is.
  tabindex: (text.dayPeriod || 'AM') === period ? 0 : -1,
  // A click leaves the caret where it was (desktop Safari would otherwise drop it).
  onMousedown: e => e.preventDefault(),
  class: ['whitespace-nowrap px-1.5 py-0.5 outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-form disabled:cursor-not-allowed',
    text.dayPeriod === period ? ['bg-form', chosenText.value] : 'text-neutral-500 hover:bg-neutral-100 dark:text-neutral-400 dark:hover:bg-neutral-800'],
  onClick: (e) => {
    setDayPeriod(period)
    goToEmptyTimeBox(e.currentTarget)
  },
  onKeydown: onDayPeriodKeydown,
}, periods.value[period])))

function two(n) {
  return String(n).padStart(2, '0')
}

function fill(value) {
  text.month = value ? (format.value.twoDigits.month ? two(value.month) : String(value.month)) : ''
  text.day = value ? (format.value.twoDigits.day ? two(value.day) : String(value.day)) : ''
  text.year = value ? String(value.year) : ''
  const hasTime = !!value && 'hour' in value
  const hour = hasTime ? value.hour : null
  const shownHour = twelveHour.value ? (hour % 12 || 12) : hour
  text.hour = hour === null ? '' : (props.time.padHour ? two(shownHour) : String(shownHour))
  text.dayPeriod = hour === null || !twelveHour.value ? '' : (hour < 12 ? 'AM' : 'PM')
  text.minute = hasTime ? two(value.minute) : ''
}

// A format that writes 03 for March pads what is already typed; a new clock starts the time again.
watch(format, () => ['month', 'day'].forEach(pad))
watch(() => props.time.hourCycle, () => {
  if (lastSent) {
    fill(lastSent)
    return
  }
  // A half-typed hour can't be read on the other clock.
  text.hour = ''
  text.dayPeriod = ''
  send()
})
watch(() => props.time.padHour, () => pad('hour'))

watch(() => props.modelValue, (value) => {
  if ((value?.toString() ?? null) === (lastSent?.toString() ?? null)) return
  fill(value)
  lastSent = value
  // A day picked in the calendar before any time was typed leaves the time boxes empty.
  emit('state', read().state)
}, { immediate: true })

function parts() {
  const list = [...order.value]
  if (props.withTime) list.push('hour', 'minute')
  if (props.withTime && twelveHour.value) list.push('dayPeriod')
  return list
}

function read() {
  const list = parts()
  const filled = list.filter(p => text[p] !== '')
  if (filled.length === 0) return { state: 'empty', value: null }
  const early = wrongBox()
  if (early) return { state: early, value: null }
  // A lone 0 is the start of 01 to 09 (or 10, 11, 12 on a 12-hour clock).
  const loneZero = ['month', 'day', ...(twelveHour.value ? ['hour'] : [])].some(p => text[p] === '0')
  if (filled.length < list.length || text.year.length < 4 || loneZero) {
    const onlyPeriod = list.includes('dayPeriod') && filled.length === list.length - 1 && text.dayPeriod === ''
      && text.year.length === 4 && !loneZero
    return { state: onlyPeriod ? 'noPeriod' : 'partial', value: null }
  }
  const n = p => Number(text[p])
  const year = n('year'), month = n('month'), day = n('day')
  if (year < 1000 || month < 1 || month > 12 || day < 1) return { state: 'bad', value: null }
  const first = new CalendarDate(year, month, 1)
  if (day > first.calendar.getDaysInMonth(first)) return { state: 'bad', value: null }
  if (!props.withTime) return { state: 'ok', value: new CalendarDate(year, month, day) }
  let hour = n('hour')
  const minute = n('minute')
  if (minute > 59) return { state: 'badTime', value: null }
  if (twelveHour.value) {
    if (hour < 1 || hour > 12) return { state: 'badTime', value: null }
    hour = (hour % 12) + (text.dayPeriod === 'PM' ? 12 : 0)
  } else if (hour > 23) {
    return { state: 'badTime', value: null }
  }
  return { state: 'ok', value: new CalendarDateTime(year, month, day, hour, minute) }
}

// A box already filled with something no date or time has, such as month 13 or minute 75:
// said at once, before the other boxes are filled.
function wrongBox() {
  const full = p => text[p].length === LENGTH[p]
  const n = p => Number(text[p])
  if (full('month') && (n('month') < 1 || n('month') > 12)) return 'bad'
  if (full('day') && (n('day') < 1 || n('day') > 31)) return 'bad'
  if (full('year') && n('year') < 1000) return 'bad'
  if (!props.withTime) return null
  if (full('hour') && (twelveHour.value ? n('hour') < 1 || n('hour') > 12 : n('hour') > 23)) return 'badTime'
  if (full('minute') && n('minute') > 59) return 'badTime'
  return null
}

function send() {
  const { state, value } = read()
  lastSent = value
  emit('state', state)
  emit('update:modelValue', value)
}

// The typing boxes of the whole field (both dates of a range), in order.
function boxes(el) {
  return [...el.closest('[data-date-field]').querySelectorAll('input[data-segment]')]
}

function neighbour(el, step) {
  const all = boxes(el)
  return all[all.indexOf(el) + step] ?? null
}

function caretAtEnd(el) {
  el.focus()
  const end = el.value.length
  el.setSelectionRange(end, end)
}

function setBox(el, part, value) {
  text[part] = value
  el.value = value
}

// A single digit means 1 to 9: write it the way the format does (03 for MM).
function pad(part) {
  const wantsTwo = part === 'minute' || (part === 'hour' ? props.time.padHour : format.value.twoDigits[part])
  if (wantsTwo && /^[1-9]$/.test(text[part])) text[part] = two(text[part])
}

function onBeforeInput(part, event) {
  if (event.isComposing || event.inputType !== 'insertText' || !event.data) return
  const el = event.target
  if (/^[ap]$/i.test(event.data) && twelveHour.value && (part === 'hour' || part === 'minute')) {
    // On a keyboard with letters, a or p chooses AM or PM.
    event.preventDefault()
    setDayPeriod(event.data.toLowerCase() === 'a' ? 'AM' : 'PM')
    return
  }
  if (SEPARATOR_KEYS.includes(event.data)) {
    // "3/" means March: finish this box and go on.
    event.preventDefault()
    if (!text[part]) return
    pad(part)
    el.value = text[part]
    send()
    const next = neighbour(el, 1)
    if (next) caretAtEnd(next)
  }
}

function onInput(part, event) {
  if (event.isComposing) return
  const el = event.target
  const max = LENGTH[part]
  let digits = asciiDigits(el.value).replace(/\D/g, '')
  const typedDigit = asciiDigits(event.data ?? '')
  if (event.inputType === 'insertText' && /^\d$/.test(typedDigit) && digits.length > max) {
    // A digit typed into a full box starts it again.
    digits = typedDigit
  }
  setBox(el, part, digits.slice(0, max))
  send()
  // A box emptied with Backspace keeps the caret; the next Backspace goes on in the box before.
  if (event.inputType?.startsWith('delete')) return
  if (text[part].length < max) return
  const next = neighbour(el, 1)
  if (!next) return
  const rest = digits.slice(max)
  if (rest) {
    // More digits than the box holds: they run on into the next boxes.
    next.focus()
    next.value = rest
    next.dispatchEvent(new InputEvent('input', { bubbles: true, inputType: 'insertFromPaste' }))
  } else {
    caretAtEnd(next)
  }
}

function onKeydown(part, event) {
  const el = event.target
  const atStart = el.selectionStart === 0 && el.selectionEnd === 0
  if (event.key === 'Backspace' && atStart) {
    // An empty box, or the caret at its start: delete in the box before.
    event.preventDefault()
    const previous = neighbour(el, -1)
    if (!previous) return
    // The box may belong to the other date of a range: its own input handler takes it from here.
    previous.value = previous.value.slice(0, -1)
    caretAtEnd(previous)
    previous.dispatchEvent(new InputEvent('input', { bubbles: true, inputType: 'deleteContentBackward' }))
    return
  }
  // The boxes read left to right, also in a right-to-left form.
  if (event.key === 'ArrowLeft' && atStart) {
    event.preventDefault()
    const previous = neighbour(el, -1)
    if (previous) caretAtEnd(previous)
  } else if (event.key === 'ArrowRight' && el.selectionStart === el.value.length) {
    event.preventDefault()
    const next = neighbour(el, 1)
    if (next) {
      next.focus()
      next.setSelectionRange(0, 0)
    }
  }
}

function onBlur(part) {
  const before = text[part]
  pad(part)
  if (text[part] !== before) send()
}

// A whole date pasted into any box, such as 12/31/1990, 1990-12-31 or 31.12.1990 21:30.
function onPaste(event) {
  const pasted = event.clipboardData?.getData('text') ?? ''
  const groups = asciiDigits(pasted).match(/\d+/g) ?? []
  if (groups.length < 3) return
  event.preventDefault()
  const dateParts = groups[0].length === 4 ? ['year', 'month', 'day'] : order.value
  dateParts.forEach((p, i) => (text[p] = groups[i].slice(0, LENGTH[p])))
  // A time after the date, such as 21:30 (not the next date of a pasted range).
  if (props.withTime && groups.length >= 5 && groups[3].length <= 2 && groups[4].length <= 2) {
    text.hour = groups[3].slice(0, 2)
    text.minute = groups[4].slice(0, 2)
    if (twelveHour.value) {
      let hour = Number(text.hour)
      const pm = /p/i.test(pasted) || hour > 12
      if (hour > 12) hour -= 12
      text.hour = String(hour || 12)
      text.dayPeriod = pm ? 'PM' : (/a/i.test(pasted) ? 'AM' : text.dayPeriod)
    }
  }
  for (const p of ['month', 'day', 'hour', 'minute']) pad(p)
  const mine = event.target.closest('[data-date-parts]')
  for (const box of mine.querySelectorAll('input[data-segment]')) box.value = text[box.dataset.part]
  send()
}

function setDayPeriod(period) {
  text.dayPeriod = period
  send()
}

function onDayPeriodKeydown(event) {
  const key = event.key.toLowerCase()
  if (key === 'a' || key === 'p') {
    event.preventDefault()
    setDayPeriod(key === 'a' ? 'AM' : 'PM')
  } else if (['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown'].includes(event.key)) {
    // Arrows switch between AM and PM, as in any group of radio buttons.
    event.preventDefault()
    const other = text.dayPeriod === 'AM' ? 'PM' : 'AM'
    setDayPeriod(other)
    nextTick(() => event.target.parentElement.querySelector(`[data-period=${other}]`)?.focus())
  } else if (event.key === 'Backspace' || event.key === 'Delete') {
    event.preventDefault()
    setDayPeriod('')
  }
}

// After AM or PM, the caret goes to the hour or minute still empty.
function goToEmptyTimeBox(from) {
  const mine = from.closest('[data-date-parts]')
  const box = ['hour', 'minute'].map(p => mine.querySelector(`input[data-part=${p}]`)).find(b => b && !b.value)
  if (box) caretAtEnd(box)
}

// A day picked in the calendar: only month, day and year change; a time typed so far stays.
function setDate(day) {
  text.month = day ? (format.value.twoDigits.month ? two(day.month) : String(day.month)) : ''
  text.day = day ? (format.value.twoDigits.day ? two(day.day) : String(day.day)) : ''
  text.year = day ? String(day.year) : ''
  send()
}

// The day in the boxes, if they hold a whole one: for the calendar to show.
function typedDay() {
  const n = p => Number(text[p])
  if (text.year.length < 4 || !text.month || !text.day || n('year') < 1000 || n('month') < 1 || n('month') > 12 || n('day') < 1) return null
  const first = new CalendarDate(n('year'), n('month'), 1)
  if (n('day') > first.calendar.getDaysInMonth(first)) return null
  return new CalendarDate(n('year'), n('month'), n('day'))
}

defineExpose({ setDate, typedDay })
</script>

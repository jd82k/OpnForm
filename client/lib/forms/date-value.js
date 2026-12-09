// A date field's answer is stored as text, such as 1990-12-31T00:00:00-08:00 (outputDateFormat),
// or as [start, end] for a range. The field edits CalendarDate / CalendarDateTime values
// (@internationalized/date), which do their month and day arithmetic on plain numbers.
import {
  CalendarDate,
  CalendarDateTime,
  fromDate,
  getLocalTimeZone,
  now,
  toCalendarDate,
  toCalendarDateTime,
  toZoned,
  today,
} from '@internationalized/date'
import { format } from 'date-fns'

/** How a date question stores its answer unless it is set otherwise. */
export const STORED_FORMAT = "yyyy-MM-dd'T'HH:mm:ssXXX"

const DATE_PREFIX = /^(\d{4})-(\d{2})-(\d{2})/

/**
 * Whether a date question asks for a date of birth (its "Date of birth" switch): a day that is the
 * same everywhere, so its answer is read as the day it starts with, never moved to the reader's time
 * zone. The answer still carries the zone it was given in, which age conditions take "today" from.
 * Only a single day without a time can be one.
 */
export function isDateOfBirth(field) {
  return field?.date_of_birth === true && !field.with_time && !field.date_range
}

/** The day a stored answer starts with, as a Date at local midnight of that day, or null. */
export function storedDay(stored) {
  const match = typeof stored === 'string' ? DATE_PREFIX.exec(stored) : null
  if (!match) return null
  const [year, month, day] = [match[1], match[2], match[3]].map(Number)
  const date = new Date(2000, 0, 1)
  date.setFullYear(year, month - 1, day)
  return date.getMonth() === month - 1 && date.getDate() === day ? date : null
}

/** A stored answer as a field value, or null. A date without time keeps the day it was entered on. */
export function toFieldValue(stored, withTime) {
  if (!stored) return null
  const match = DATE_PREFIX.exec(stored)
  if (match && (!withTime || stored.length === 10)) {
    // A date with no time of day (also an old answer on a field that later got a time): that day.
    const day = new CalendarDate(Number(match[1]), Number(match[2]), Number(match[3]))
    return withTime ? toCalendarDateTime(day) : day
  }
  const date = new Date(stored)
  if (Number.isNaN(date.getTime())) return null
  const zoned = fromDate(date, getLocalTimeZone())
  return withTime ? toCalendarDateTime(zoned) : toCalendarDate(zoned)
}

/** A field value as the stored answer, or null. */
export function toStored(value, outputDateFormat) {
  if (!value) return null
  return format(value.toDate(getLocalTimeZone()), outputDateFormat)
}

/**
 * False for a time the clocks skip here, such as 2:30 on the night they go forward. A time they
 * go through twice, on the night they go back, exists: it is taken the first time round.
 */
export function existsHere(value) {
  if (!value || !('hour' in value)) return true
  return toCalendarDateTime(toZoned(value, getLocalTimeZone(), 'earlier')).compare(value) === 0
}

/** "Prefill with today": today, or now for a question with a time, as the question stores it. */
export function todayAnswer(withTime) {
  const zone = getLocalTimeZone()
  const value = withTime ? toCalendarDateTime(now(zone)).set({ second: 0, millisecond: 0 }) : today(zone)
  return toStored(value, STORED_FORMAT)
}

/** The earliest and latest values a field allows, for "Disable past dates" and "Disable future dates". */
export function limits({ disablePastDates, disableFutureDates, withTime }) {
  const day = today(getLocalTimeZone())
  const min = disablePastDates ? (withTime ? toCalendarDateTime(day) : day) : undefined
  const max = disableFutureDates
    ? (withTime ? new CalendarDateTime(day.year, day.month, day.day, 23, 59, 59) : day)
    : undefined
  return { min, max }
}

/**
 * The order of day, month and year in a date-fns pattern, and the mark between them, such as
 * { order: ['month', 'day', 'year'], separator: '-' } for MM-dd-yyyy. Null when the pattern
 * does not name all three.
 */
export function dateOrder(pattern) {
  const found = []
  const separators = []
  let inQuote = false
  let previous = null
  for (const char of pattern ?? '') {
    if (char === "'") { inQuote = !inQuote; continue }
    if (inQuote) continue
    const part = { d: 'day', M: 'month', y: 'year' }[char]
    if (part) {
      if (!found.includes(part)) {
        if (found.length && previous) separators.push(previous)
        found.push(part)
      }
      previous = null
    } else if (/[A-Za-z]/.test(char)) {
      previous = null
    } else if (found.length && previous === null) {
      previous = char
    }
  }
  if (found.length !== 3) return null
  const separator = separators.find(s => ['/', '-', '.'].includes(s)) ?? null
  const unquoted = (pattern ?? '').replace(/'[^']*'/g, '')
  const twoDigits = { day: /dd/.test(unquoted), month: /MM/.test(unquoted) }
  return { order: found, separator, twoDigits }
}

// A date field's display format (field.date_format): a date-fns pattern, as it always was. Form
// builders pick a common one or type their own in the spreadsheet way, with any case: yyyy,
// mm, mmm, mmmm, dd, ddd, dddd (see typedFromPattern and patternFromTyped). The API reads the
// same pattern (FormSubmissionFormatter.php).
import { format } from 'date-fns'
import { enUS } from 'date-fns/locale'

export const DEFAULT_DATE_FORMAT = 'dd/MM/yyyy'

export const DATE_FORMAT_PRESETS = [
  'dd/MM/yyyy',
  'MM/dd/yyyy',
  'MM-dd-yyyy',
  'yyyy-MM-dd',
  'dd.MM.yyyy',
  'MMMM d, yyyy',
  'MMM d, yyyy',
  'd MMMM yyyy',
  'EEEE, MMMM d, yyyy',
]

// Typed letter and how many of it, to the date-fns token.
const TOKENS = {
  y: { 1: 'yy', 2: 'yy', 3: 'yyyy', 4: 'yyyy' },
  m: { 1: 'M', 2: 'MM', 3: 'MMM', 4: 'MMMM' },
  d: { 1: 'd', 2: 'dd', 3: 'EEE', 4: 'EEEE' },
}
const TYPED = {
  yy: 'yy', yyyy: 'yyyy',
  M: 'm', MM: 'mm', MMM: 'mmm', MMMM: 'mmmm',
  d: 'd', dd: 'dd', EEE: 'ddd', EEEE: 'dddd',
}

/**
 * A typed format as a date-fns pattern: { pattern } or { error }. Words go in quotes, single
 * or double, so their letters are not read as a day, month or year.
 */
export function patternFromTyped(typed) {
  const text = (typed ?? '').trim()
  if (!text) return { error: 'Enter a format, such as dd/mm/yyyy.' }
  let pattern = ''
  let hasToken = false
  let i = 0
  while (i < text.length) {
    const char = text[i]
    if (char === '"' || char === "'") {
      const end = text.indexOf(char, i + 1)
      if (end === -1) return { error: 'Close the quotes.' }
      const words = text.slice(i + 1, end)
      if (words) pattern += `'${words.replace(/'/g, "''")}'`
      i = end + 1
      continue
    }
    const letter = char.toLowerCase()
    if (TOKENS[letter]) {
      let count = 1
      while (text[i + count]?.toLowerCase() === letter) count++
      const token = TOKENS[letter][count]
      if (!token) return { error: `"${text.slice(i, i + count)}" is too long: use up to 4.` }
      pattern += token
      hasToken = true
      i += count
      continue
    }
    if (/\p{L}/u.test(char)) {
      return { error: 'Put words in quotes, such as dd "de" mmmm.' }
    }
    pattern += char
    i++
  }
  if (!hasToken) return { error: 'Use at least one of yyyy, mm or dd.' }
  return { pattern }
}

/** A date-fns pattern as it is typed, the other way round from patternFromTyped. */
export function typedFromPattern(pattern) {
  let typed = ''
  let i = 0
  const text = pattern || DEFAULT_DATE_FORMAT
  while (i < text.length) {
    const char = text[i]
    if (char === "'") {
      let words = ''
      i++
      while (i < text.length) {
        if (text[i] === "'" && text[i + 1] === "'") { words += "'"; i += 2; continue }
        if (text[i] === "'") { i++; break }
        words += text[i++]
      }
      typed += words.includes('"') ? `'${words}'` : `"${words}"`
      continue
    }
    if (/[A-Za-z]/.test(char)) {
      let count = 1
      while (text[i + count] === char) count++
      const token = text.slice(i, i + count)
      typed += TYPED[token] ?? token
      i += count
      continue
    }
    typed += char
    i++
  }
  return typed
}

// date-fns' English locale with the month and day names of the form's language, from the browser
// (Intl), so no locale has to be bundled for each language.
const locales = new Map()
export function dateLocale(language) {
  if (!language || language === 'en' || language.startsWith('en-')) return enUS
  if (locales.has(language)) return locales.get(language)
  let locale = enUS
  try {
    const names = (options, part) => {
      const formatter = new Intl.DateTimeFormat(language, { ...options, timeZone: 'UTC' })
      return (date) => {
        const parts = formatter.formatToParts(date)
        const at = parts.findIndex(item => item.type === part)
        const value = parts[at]?.value
        // Chinese and Japanese write 12月: the month part alone is just "12", so 月 comes too.
        const next = parts[at + 1]
        return /^\d+$/.test(value ?? '') && next?.type === 'literal' && next.value.trim() ? value + next.value.trim() : value
      }
    }
    const months = {
      // In a date, as some languages decline the month ("31 марта"), and on its own.
      formatting: { wide: names({ day: 'numeric', month: 'long' }, 'month'), abbreviated: names({ day: 'numeric', month: 'short' }, 'month') },
      standalone: { wide: names({ month: 'long' }, 'month'), abbreviated: names({ month: 'short' }, 'month') },
    }
    const days = { wide: names({ weekday: 'long' }, 'weekday'), abbreviated: names({ weekday: 'short' }, 'weekday') }
    // AM and PM at 10 am and 3 pm, the hours that only ever get those words (9 pm is 晚上 on iPhone).
    const period = names({ hour: 'numeric', hour12: true }, 'dayPeriod')
    const periods = { am: period(Date.UTC(2021, 0, 1, 10)), pm: period(Date.UTC(2021, 0, 1, 15)) }
    locale = {
      ...enUS,
      code: language,
      localize: {
        ...enUS.localize,
        month: (index, { width = 'wide', context = 'formatting' } = {}) =>
          (months[context]?.[width] ?? months.formatting.wide)(Date.UTC(2021, index, 15)),
        // August 1, 2021 was a Sunday, date-fns' day 0.
        day: (index, { width = 'wide' } = {}) => (days[width] ?? days.wide)(Date.UTC(2021, 7, 1 + index)),
        dayPeriod: (value, options) => periods[value] ?? enUS.localize.dayPeriod(value, options),
      },
    }
  } catch {
    locale = enUS
  }
  locales.set(language, locale)
  return locale
}

/** The date in the field's format, with names in the language given; the default format if that one fails. */
export function formatDate(date, pattern, language) {
  const locale = dateLocale(language)
  try {
    return format(date, pattern || DEFAULT_DATE_FORMAT, { locale })
  } catch {
    return format(date, DEFAULT_DATE_FORMAT, { locale })
  }
}

// A date field's time format (field.time_format): '24' and '12' as before, or a date-fns time
// pattern. Form builders pick a common one or type their own: H or HH for a 24-hour clock, h or
// hh for a 12-hour one (two letters write 09, one writes 9), mm for minutes and a for AM/PM.
export const TIME_FORMAT_PRESETS = ['HH:mm', 'H:mm', 'h:mm a', 'hh:mm a', 'HH.mm', "HH'h'mm"]

/** The time pattern of a field: the old '24' and '12' are HH:mm and h:mm a. */
export function timePattern(timeFormat) {
  const value = String(timeFormat ?? '24')
  if (value === '24') return 'HH:mm'
  if (value === '12') return 'h:mm a'
  return value
}

/** A typed time format as a date-fns pattern: { pattern } or { error }, like patternFromTyped. */
export function timePatternFromTyped(typed) {
  const text = (typed ?? '').trim()
  if (!text) return { error: 'Enter a format, such as HH:mm.' }
  let pattern = ''
  let i = 0
  while (i < text.length) {
    const char = text[i]
    if (char === '"' || char === "'") {
      const end = text.indexOf(char, i + 1)
      if (end === -1) return { error: 'Close the quotes.' }
      const words = text.slice(i + 1, end)
      if (words) pattern += `'${words.replace(/'/g, "''")}'`
      i = end + 1
      continue
    }
    // AM/PM, written as a, am, pm or am/pm in any case.
    const period = /^(am\/pm|am|pm|a)(?![a-z])/i.exec(text.slice(i))
    if (period) {
      pattern += 'a'
      i += period[0].length
      continue
    }
    let count = 1
    while (text[i + count] === char) count++
    if (char === 'H' || char === 'h') {
      if (count > 2) return { error: `"${text.slice(i, i + count)}" is too long: use ${char} or ${char}${char}.` }
      pattern += char.repeat(count)
    } else if (char === 'm' || char === 'M') {
      if (count > 2) return { error: 'Use mm for minutes.' }
      pattern += 'mm'
    } else if (/\p{L}/u.test(char)) {
      return { error: 'Put words in quotes, such as HH "h" mm.' }
    } else {
      pattern += char.repeat(count)
    }
    i += count
  }
  const tokens = timeTokens(pattern).filter(t => !t.literal).map(t => t.text[0])
  if (!tokens.some(t => t === 'H' || t === 'h') || !tokens.includes('m')) {
    return { error: 'Use an hour (HH or h) and minutes (mm).' }
  }
  if (tokens.includes('h') !== tokens.includes('a')) {
    return { error: 'A 12-hour clock (h) needs AM/PM (a), and a 24-hour one (H) has none.' }
  }
  return { pattern }
}

// A time pattern as tokens (HH, h, mm, a) and the literal text between them, quotes taken off.
function timeTokens(pattern) {
  const tokens = []
  let i = 0
  while (i < pattern.length) {
    const char = pattern[i]
    if (char === "'") {
      let words = ''
      i++
      while (i < pattern.length) {
        if (pattern[i] === "'" && pattern[i + 1] === "'") { words += "'"; i += 2; continue }
        if (pattern[i] === "'") { i++; break }
        words += pattern[i++]
      }
      tokens.push({ literal: true, text: words })
      continue
    }
    let count = 1
    while (pattern[i + count] === char) count++
    tokens.push({ literal: !/[A-Za-z]/.test(char), text: char.repeat(count) })
    i += count
  }
  return tokens
}

/**
 * How a time format shows in the typing boxes: { hourCycle: 12 | 24, padHour, separator }.
 * Where AM/PM goes is the language's (上午 9:30 in Chinese, 9:30 AM in English).
 */
export function timeLayout(timeFormat) {
  const tokens = timeTokens(timePattern(timeFormat))
  const hourAt = tokens.findIndex(t => !t.literal && /^[Hh]/.test(t.text))
  const minuteAt = tokens.findIndex(t => !t.literal && t.text[0] === 'm')
  if (hourAt === -1 || minuteAt === -1) return { hourCycle: 24, padHour: true, separator: ':' }
  const between = tokens.slice(Math.min(hourAt, minuteAt) + 1, Math.max(hourAt, minuteAt))
  return {
    hourCycle: tokens[hourAt].text[0] === 'h' ? 12 : 24,
    padHour: tokens[hourAt].text.length === 2,
    separator: between.map(t => t.text).join('').trim() || ':',
  }
}

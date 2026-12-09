import { afterEach, describe, expect, it, vi } from 'vitest'

// The time zone the person is in, set by each test.
const zone = vi.hoisted(() => ({ current: 'UTC' }))
vi.mock('@internationalized/date', async original => ({
  ...(await original<typeof import('@internationalized/date')>()),
  getLocalTimeZone: () => zone.current,
}))
import { CalendarDate, CalendarDateTime } from '@internationalized/date'
import { dateOrder, existsHere, isDateOfBirth, limits, toFieldValue, toStored, todayAnswer } from '../../lib/forms/date-value.js'
import { fieldProblems, setFieldProblem } from '../../lib/forms/field-problems.js'

const STORED = "yyyy-MM-dd'T'HH:mm:ssXXX"

afterEach(() => {
  vi.useRealTimers()
  zone.current = 'UTC'
})

describe('date answers', () => {
  it('takes only a single day without a time as a date of birth', () => {
    expect(isDateOfBirth({ type: 'date', date_of_birth: true })).toBe(true)
    expect(isDateOfBirth({ type: 'date' })).toBe(false)
    expect(isDateOfBirth({ type: 'date', date_of_birth: true, with_time: true })).toBe(false)
    expect(isDateOfBirth({ type: 'date', date_of_birth: true, date_range: true })).toBe(false)
  })

  it('reads a stored answer as the day, and the time, it was entered with', () => {
    expect(toFieldValue('2027-03-31T00:00:00-07:00', false)?.toString()).toBe('2027-03-31')
    expect(toFieldValue('2027-03-31', true)?.toString()).toBe('2027-03-31T00:00:00')
    expect(toFieldValue(null, false)).toBeNull()
    expect(toFieldValue('not a date', true)).toBeNull()
  })

  it('stores a typed date with the offset of the day, and reads it back the same', () => {
    const value = new CalendarDateTime(2027, 3, 31, 21, 5)
    const stored = toStored(value, STORED)
    expect(stored).toMatch(/^2027-03-31T21:05:00(Z|[+-]\d{2}:\d{2})$/)
    expect(toFieldValue(stored, true)?.toString()).toBe('2027-03-31T21:05:00')
    expect(toStored(new CalendarDate(2027, 3, 31), 'yyyy-MM-dd')).toBe('2027-03-31')
    expect(toStored(null, STORED)).toBeNull()
  })

  it('knows a date without time exists', () => {
    expect(existsHere(new CalendarDate(2027, 3, 14))).toBe(true)
  })

  it('knows the time the clocks skip doesn\'t exist, and the one they go through twice does', () => {
    zone.current = 'Europe/Berlin'
    expect(existsHere(new CalendarDateTime(2026, 3, 29, 2, 30))).toBe(false)
    expect(existsHere(new CalendarDateTime(2026, 10, 25, 2, 30))).toBe(true)
    expect(existsHere(new CalendarDateTime(2026, 10, 25, 3, 30))).toBe(true)
  })

  it('prefills today as the day it is where the person is, not in UTC', () => {
    vi.useFakeTimers()
    vi.setSystemTime(new Date('2026-12-07T01:30:00Z'))
    zone.current = 'America/Vancouver'
    // In UTC it is already the 7th. (The text is written in the test machine's own time zone.)
    expect(new Date(todayAnswer(false)!).getTime()).toBe(new CalendarDate(2026, 12, 6).toDate('America/Vancouver').getTime())
    expect(new Date(todayAnswer(true)!).getTime()).toBe(Date.parse('2026-12-07T01:30:00Z'))
  })

  it('allows from today, or up to the end of today', () => {
    vi.useFakeTimers()
    vi.setSystemTime(new Date(2027, 2, 31, 15))
    expect(limits({ disablePastDates: true }).min?.toString()).toBe('2027-03-31')
    expect(limits({ disableFutureDates: true, withTime: true }).max?.toString()).toBe('2027-03-31T23:59:59')
    expect(limits({})).toEqual({ min: undefined, max: undefined })
  })

  it('finds the order of the boxes in a format', () => {
    expect(dateOrder('MM-dd-yyyy')).toEqual({ order: ['month', 'day', 'year'], separator: '-', twoDigits: { day: true, month: true } })
    expect(dateOrder('EEEE, d MMMM yyyy')?.order).toEqual(['day', 'month', 'year'])
    expect(dateOrder("d 'de' M")).toBeNull()
  })
})

describe('field problems', () => {
  it('holds a message for each field of a form, until it is taken away', () => {
    const form = {}
    setFieldProblem(form, 'start', 'Enter the whole date.')
    setFieldProblem(form, 'end', 'This date does not exist.')
    expect(fieldProblems(form)).toEqual({ start: 'Enter the whole date.', end: 'This date does not exist.' })
    expect(fieldProblems(form, ['end', 'other'])).toEqual({ end: 'This date does not exist.' })
    setFieldProblem(form, 'start', null)
    expect(fieldProblems(form)).toEqual({ end: 'This date does not exist.' })
    expect(fieldProblems({})).toEqual({})
  })
})

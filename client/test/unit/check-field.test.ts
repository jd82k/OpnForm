import { beforeEach, describe, expect, it, vi } from 'vitest'
import { reactive } from 'vue'
import Form from '~/composables/lib/vForm/Form'
import { useFormValidation } from '~/lib/forms/composables/useFormValidation'
import { setFieldProblem } from '~/lib/forms/field-problems'

// What the server answers each request with, in order; and the requests made
let answers: Array<() => Promise<unknown>> = []
const requests: unknown[][] = []
vi.mock('~/api', () => ({ apiService: { mutate: (...args: unknown[]) => { requests.push(args); return answers.shift()!() } } }))
const accept = () => Promise.resolve(null)
const refuse = (error: unknown) => () => Promise.reject(error)

function invalid(errors: Record<string, string[]>) {
  return Object.assign(new Error('Unprocessable'), { status: 422, data: { message: 'Invalid', errors } })
}

function setUp() {
  const form = reactive(new Form({ born: '2008-03-16T00:00:00-07:00', name: 'Sam' })) as any
  const validation = useFormValidation({ slug: 'adult' }, form, {})
  return { form, validation }
}

describe('checking one field before Next', () => {
  beforeEach(() => { answers = []; requests.length = 0 })

  it('asks the server about that field only, with all the answers', async () => {
    const { form, validation } = setUp()
    answers = [accept]
    expect(await validation.checkField('born')).toBe(true)
    expect(requests[0]).toEqual(['/forms/adult/answer', expect.objectContaining({
      method: 'POST',
      body: expect.objectContaining({ born: '2008-03-16T00:00:00-07:00', name: 'Sam' }),
      headers: { 'Precognition': true, 'Precognition-Validate-Only': 'born' },
    })])
    expect(form.busy).toBe(false)
  })

  it("shows the field's errors and keeps the other fields' errors", async () => {
    const { form, validation } = setUp()
    form.errors.set({ name: ['The name is too short.'] })
    answers = [refuse(invalid({ born: ['You must be 19 or older.'], name: ['Not asked about.'] }))]
    expect(await validation.checkField('born')).toBe(false)
    expect(form.errors.all()).toEqual({ name: ['The name is too short.'], born: ['You must be 19 or older.'] })
  })

  it('takes the error away once the answer is right, but not those on parts of it', async () => {
    const { form, validation } = setUp()
    form.errors.set({ born: ['You must be 19 or older.'], 'born.0': ['Checked only on submit.'], name: ['The name is too short.'] })
    answers = [accept]
    expect(await validation.checkField('born')).toBe(true)
    expect(form.errors.all()).toEqual({ 'born.0': ['Checked only on submit.'], name: ['The name is too short.'] })
  })

  it('drops a check when a field its rules name changes while it is made', async () => {
    const { form, validation } = setUp()
    let answer: (value: unknown) => void = () => {}
    answers = [() => new Promise((_, reject) => { answer = reject })]
    const check = validation.checkField('born', ['name'])
    form.name = 'Samantha'
    answer(invalid({ born: ['Must match the name.'] }))
    expect(await check).toBeNull()
    expect(form.errors.any()).toBe(false)
  })

  it('drops checks on their way when the whole page is checked', async () => {
    const { form, validation } = setUp()
    let answer: (value: unknown) => void = () => {}
    answers = [() => new Promise((_, reject) => { answer = reject })]
    const check = validation.checkField('born')
    validation.dropFieldChecks()
    answer(invalid({ born: ['You must be 19 or older.'] }))
    expect(await check).toBeNull()
    expect(form.errors.any()).toBe(false)
  })

  it('leaves the field its own problem when one came while the check was made', async () => {
    const { form, validation } = setUp()
    form.errors.set({ born: ['Finish the date.'] })
    let answer: (value: unknown) => void = () => {}
    answers = [() => new Promise((resolve) => { answer = resolve })]
    const check = validation.checkField('born')
    setFieldProblem(form, 'born', 'Finish the date.')
    answer(null)
    expect(await check).toBeNull()
    expect(form.errors.all()).toEqual({ born: ['Finish the date.'] })
    setFieldProblem(form, 'born', null)
  })

  it('shows nothing when the check cannot be made', async () => {
    const { form, validation } = setUp()
    answers = [refuse(Object.assign(new Error('Too many'), { status: 429, data: { message: 'Too many attempts.' } }))]
    expect(await validation.checkField('born')).toBeNull()
    expect(form.errors.any()).toBe(false)
  })

  it('drops a check when the answer changed while it was made', async () => {
    const { form, validation } = setUp()
    let answer: (value: unknown) => void = () => {}
    answers = [() => new Promise((_, reject) => { answer = reject })]
    const check = validation.checkField('born')
    form.born = '2008-03-15T00:00:00-07:00'
    answer(invalid({ born: ['You must be 19 or older.'] }))
    expect(await check).toBeNull()
    expect(form.errors.any()).toBe(false)
  })

  it('keeps only the latest check of a field', async () => {
    const { form, validation } = setUp()
    let first: (value: unknown) => void = () => {}
    answers = [() => new Promise((_, reject) => { first = reject }), accept]
    const older = validation.checkField('born')
    expect(await validation.checkField('born')).toBe(true)
    first(invalid({ born: ['You must be 19 or older.'] }))
    expect(await older).toBeNull()
    expect(form.errors.any()).toBe(false)
  })

  it('leaves a date typed halfway to the field, without asking the server', async () => {
    const { form, validation } = setUp()
    setFieldProblem(form, 'born', 'Finish the date.')
    expect(await validation.checkField('born')).toBeNull()
    expect(requests).toEqual([])
  })
})

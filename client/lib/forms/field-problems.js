import { ref, toRaw } from 'vue'

// Answers a field knows are wrong before the server sees them, such as a date typed only halfway:
// the field can't save it, so the server would only get an empty answer. Fields note them here,
// per form, and the form doesn't move on while one is noted.
const problemsByForm = new WeakMap()

function problemsOf(form) {
  const key = toRaw(form)
  if (!problemsByForm.has(key)) problemsByForm.set(key, new Map())
  return problemsByForm.get(key)
}

/** Note a field's problem (a message), or take it away with null. */
export function setFieldProblem(form, fieldId, message) {
  if (!form || !fieldId) return
  if (message) problemsOf(form).set(fieldId, message)
  else problemsOf(form).delete(fieldId)
}

/** The problems noted for these fields (all of the form's when none are given), as { fieldId: message }. */
export function fieldProblems(form, fieldIds = null) {
  if (!form) return {}
  const found = {}
  for (const [fieldId, message] of problemsOf(form)) {
    if (!fieldIds || fieldIds.includes(fieldId)) found[fieldId] = message
  }
  return found
}

// Each form's count of times it started again, for fields that hold more than their answer.
const restartsByForm = new WeakMap()

function restartsOf(form) {
  const key = toRaw(form)
  if (!restartsByForm.has(key)) restartsByForm.set(key, ref(0))
  return restartsByForm.get(key)
}

/** The form starts again (Restart): its fields forget what was typed halfway, and its problems go. */
export function startFieldsAgain(form) {
  if (!form) return
  problemsOf(form).clear()
  restartsOf(form).value++
}

/** A number that changes each time the form starts again: a field watches it. */
export function fieldsStartedAgain(form) {
  return form ? restartsOf(form).value : 0
}

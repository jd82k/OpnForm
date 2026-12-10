// What the form editor compares to tell whether a form has unsaved changes: the form as the API
// reads it, not as text. So none of these count as a change:
// - the order of an object's keys;
// - a setting that is missing, empty (null, '' , [] or {}) or off (false), such as a switch turned
//   on and off again, or shared places added and removed again;
// - the counts of places the API adds for the form's team (places taken, full, left), which the
//   editor works out again whenever places change, and which are never stored.
// A switch that is on while missing is the same missing or on, and changed when turned off.

// Settings that are on when missing, by name, or by the name of the object they are in and theirs
// (a field's settings are in "properties")
const ON_WHEN_MISSING = new Set(['use_focused_toggle', 'use_focused_selector', 'navigation_arrows', 'auto_next', 'fade', 'property_meta.with_time'])

// Settings whose false is not the same as missing: a checkbox's prefilled false answers its focused
// Yes/No toggle with No, which missing leaves unanswered
const FALSE_IS_SET = new Set(['properties.prefill'])

// What the API adds to fields, the options of select fields and shared places (FormOptionCapacity)
const COUNT_KEYS = ['full', 'remaining', 'taken', 'full_on', 'remaining_on', 'full_dates', 'remaining_dates', 'taken_dates']

function withoutCounts(item) {
  if (!item || typeof item !== 'object' || Array.isArray(item)) return item
  const result = { ...item }
  for (const key of COUNT_KEYS) delete result[key]
  return result
}

/** The form without the counts of places, only where the API adds them. */
function formWithoutCounts(data) {
  if (!data || typeof data !== 'object') return data
  const form = { ...data }
  if (Array.isArray(form.properties)) {
    form.properties = form.properties.map((property) => {
      const field = withoutCounts(property)
      const options = field?.[field?.type]?.options
      if (['select', 'multi_select'].includes(field?.type) && Array.isArray(options)) {
        field[field.type] = { ...field[field.type], options: options.map(withoutCounts) }
      }
      return field
    })
  }
  if (Array.isArray(form.settings?.capacity_pools)) {
    form.settings = { ...form.settings, capacity_pools: form.settings.capacity_pools.map(withoutCounts) }
  }
  return form
}

function isEmpty(value) {
  return value === undefined || value === null || value === '' ||
    (Array.isArray(value) && value.length === 0) ||
    (typeof value === 'object' && !Array.isArray(value) && Object.keys(value).length === 0)
}

function normalize(value, parentKey = null) {
  if (Array.isArray(value)) {
    return value.map(item => normalize(item, parentKey))
  }
  if (!value || typeof value !== 'object') {
    return value
  }
  const result = {}
  for (const key of Object.keys(value).sort()) {
    const item = normalize(value[key], key)
    if (isEmpty(item)) continue
    const onWhenMissing = ON_WHEN_MISSING.has(key) || ON_WHEN_MISSING.has(`${parentKey}.${key}`)
    if (item === true && onWhenMissing) continue
    if (item === false && !onWhenMissing && !FALSE_IS_SET.has(`${parentKey}.${key}`)) continue
    result[key] = item
  }
  return result
}

/** The form's data as the editor compares it (see above), as text. */
export function editorSnapshot(data) {
  return JSON.stringify(normalize(formWithoutCounts(data ?? null)) ?? null)
}

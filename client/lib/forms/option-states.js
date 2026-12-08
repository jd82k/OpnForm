import { conditionsMet } from './FormLogicConditionChecker.js'
import { fieldsHiddenByLogic } from './hidden-by-logic.js'

/**
 * Each option of a select or multi-select, and its "Other" choice, is at any moment available,
 * closed (shown greyed out, with an optional note such as "Full") or hidden. Only available ones can
 * be chosen. An option starts in its default state and may have logic rules, each conditions and one
 * action: hide, close, or open (show) the option. From the top, the first rule whose conditions are
 * met decides; when none is, the option is in its default state. One rule is stored as an object
 * ({conditions, actions}), as before rules could be several; several as a list of them.
 * Keep in sync with FormOptionStates in the API.
 *
 * An option may also have a capacity (FormOptionCapacity in the API): the API serves the form with
 * "full" on each limited option that has no place left. A full option is closed or hidden, as the
 * field's capacity_full_state says, whatever its rule says: of the two states the stricter counts,
 * so a rule can never open a full option again. A respondent editing their completed submission
 * keeps the places it has: its answers ("held") are not held to the capacity. Staff may go over
 * any option's capacity: for them every option is held (held is true).
 */
export const OPTION_AVAILABLE = 'available'
export const OPTION_CLOSED = 'closed'
export const OPTION_HIDDEN = 'hidden'

// The actions a rule may take, and the state each leads to: show and open both make the option
// available, show being the word for an option hidden by default
export const OPTION_ACTION_STATES = {
  'hide-option': OPTION_HIDDEN,
  'close-option': OPTION_CLOSED,
  'show-option': OPTION_AVAILABLE,
  'open-option': OPTION_AVAILABLE,
}

const SELECT_TYPES = ['select', 'multi_select']
const STRICTNESS = { [OPTION_AVAILABLE]: 0, [OPTION_CLOSED]: 1, [OPTION_HIDDEN]: 2 }

function stricter(a, b) {
  return STRICTNESS[b] > STRICTNESS[a] ? b : a
}

/** The state a full option of this field takes: closed by default, or hidden. */
export function fullOptionState(field) {
  return field?.capacity_full_state === OPTION_HIDDEN ? OPTION_HIDDEN : OPTION_CLOSED
}

/**
 * Whether the option is full and so closed or hidden, its places held by the answers aside.
 * @param {Array|true} held - The answers that keep their places, or true when every option does
 */
export function isFullFor(option, held = []) {
  return option?.full === true && held !== true && !held.includes(option.name)
}

export function defaultOptionState(option) {
  if (option?.default_state === OPTION_HIDDEN) return OPTION_HIDDEN
  if (option?.default_state === OPTION_CLOSED) return OPTION_CLOSED
  return OPTION_AVAILABLE
}

/** The option's rules, in order: its logic is one rule (an object) or a list of them. */
export function optionRules(option) {
  const logic = option?.logic
  if (Array.isArray(logic)) return logic.filter(rule => rule !== null && typeof rule === 'object' && !Array.isArray(rule))
  return logic !== null && typeof logic === 'object' ? [logic] : []
}

/** Whether the rule can take effect: it has conditions and an action. */
function isComplete(rule) {
  const conditions = rule?.conditions
  const action = Array.isArray(rule?.actions) ? rule.actions[0] : undefined
  return conditions !== null && typeof conditions === 'object'
    && typeof action === 'string' && Object.prototype.hasOwnProperty.call(OPTION_ACTION_STATES, action)
}

/**
 * The option's state for these answers: that of the first rule whose conditions are met, or its
 * default state.
 * @param {Object} option - An option, or a field's other_option
 * @param {Object} data - The answers that count, with the computed variables' values
 * @param {Array} properties - The form's fields
 */
export function optionState(option, data, properties = []) {
  for (const rule of optionRules(option)) {
    if (isComplete(rule) && conditionsMet(rule.conditions, data, properties)) return OPTION_ACTION_STATES[rule.actions[0]]
  }
  return defaultOptionState(option)
}

function fieldOptions(field) {
  return field?.[field.type]?.options ?? field?.options ?? []
}

/** Whether the field has "Other": the respondent's own answer. */
export function allowsOther(field) {
  return field?.allow_creation === true
}

/** Whether any option of the field, or its Other, may be anything but available. */
export function hasOptionStates(field) {
  if (!SELECT_TYPES.includes(field?.type)) return false
  const varies = option => defaultOptionState(option) !== OPTION_AVAILABLE || optionRules(option).some(isComplete) || option?.full === true
  return fieldOptions(field).some(varies) || (allowsOther(field) && varies(field.other_option))
}

/**
 * The states of the field's options, by option name, and of its Other (null without Other).
 * @param {Array|true} held - The field's answers in the completed submission being edited, which keep their places; true for staff
 */
export function fieldOptionStates(field, data, properties = [], held = []) {
  const options = {}
  for (const option of fieldOptions(field)) {
    if (option?.name === undefined || option?.name === null) continue
    const state = optionState(option, data, properties)
    options[option.name] = isFullFor(option, held) ? stricter(state, fullOptionState(field)) : state
  }
  return {
    options,
    other: allowsOther(field) ? optionState(field.other_option, data, properties) : null,
  }
}

function answerList(field, value) {
  if (value === null || value === undefined || value === '') return []
  if (field.type === 'multi_select') return Array.isArray(value) ? value : [value]
  return [value]
}

/**
 * The chosen answers that cannot be chosen now: unavailable options, and the respondent's own answer
 * while Other is unavailable. An own answer is one that is no option at all, hidden ones included.
 */
export function unavailableAnswers(field, value, states) {
  return answerList(field, value).filter((answer) => {
    if (Object.prototype.hasOwnProperty.call(states.options, answer)) return states.options[answer] !== OPTION_AVAILABLE
    return states.other !== null && states.other !== OPTION_AVAILABLE
  })
}

/**
 * The answers without the choices that cannot be chosen now, as the form takes them away. Taking a
 * choice away can change other options' states, so this repeats until nothing changes; each round
 * takes away all it finds at once, and what is taken away never comes back by itself. Fields logic
 * hides are left alone, as their answers count for nothing; they are settled when shown again.
 *
 * @param {Array} properties - The form's fields
 * @param {Object} values - The answers, by field id
 * @param {Function} withComputedValues - Adds the computed variables' values to answers
 * @param {Object|true} held - The answers of the completed submission being edited, by field id, which keep their places; true for staff
 * @returns {{values: Object, removed: Object}} The answers left, and what was taken away, by field id
 */
export function settleOptionAnswers(properties, values, withComputedValues = data => data, held = {}) {
  const fields = (properties || []).filter(hasOptionStates)
  const removed = {}
  if (fields.length === 0) return { values, removed }

  let current = values
  // Each round takes at least one answer away, so this ends; the bound is only a safeguard
  for (let round = 0; round < 1000; round++) {
    const hidden = fieldsHiddenByLogic(properties, current, withComputedValues)
    const counted = { ...current }
    for (const id of hidden) delete counted[id]
    const data = withComputedValues(counted)
    let next = null
    for (const field of fields) {
      if (hidden.includes(field.id)) continue
      const value = current[field.id]
      const gone = unavailableAnswers(field, value, fieldOptionStates(field, data, properties, heldAnswers(field, held)))
      if (gone.length === 0) continue
      next = next ?? { ...current }
      next[field.id] = field.type === 'multi_select'
        ? answerList(field, value).filter(answer => !gone.includes(answer))
        : null
      removed[field.id] = [...(removed[field.id] ?? []), ...gone]
    }
    if (!next) break
    current = next
  }

  return { values: current, removed }
}

/** The field's held answers (see fieldOptionStates), as a list; true when every option is held. */
export function heldAnswers(field, held) {
  if (held === true) return true
  return answerList(field, held?.[field.id])
}

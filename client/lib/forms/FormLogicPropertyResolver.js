import { conditionsMet } from "./FormLogicConditionChecker"

/**
 * A field's logic is one rule ({conditions, actions}) or a list of them, in order. Each rule's
 * actions can hide or show the field, make it required or optional, and disable or enable it. For
 * each of the three, the first rule that has an action on it and whose conditions are met decides;
 * when none does, the field's own setting counts. A rule's action that changes the setting wins over
 * one that keeps it, so one rule decides as logic always did before rules could be several.
 * Keep in sync with FormLogicPropertyResolver in the API.
 */
const SETTINGS = {
  hidden: { on: "hide-block", off: "show-block" },
  required: { on: "require-answer", off: "make-it-optional" },
  disabled: { on: "disable-block", off: "enable-block" },
}

/** The field's logic rules, in order: its logic is one rule (an object) or a list of them. */
export function fieldLogicRules(property) {
  const logic = property?.logic
  if (Array.isArray(logic)) return logic.filter(rule => rule !== null && typeof rule === "object" && !Array.isArray(rule))
  return logic !== null && typeof logic === "object" ? [logic] : []
}

/** Whether any of the field's rules has this action. */
export function fieldLogicHasAction(property, action) {
  return fieldLogicRules(property).some(rule => Array.isArray(rule.actions) && rule.actions.includes(action))
}

class FormLogicPropertyResolver {
  conditionsMet = conditionsMet
  property = null
  formData = null
  logic = false

  constructor(property, formData, properties = []) {
    this.properties = properties
    this.property = property
    this.formData = formData
    this.logic = property.logic !== undefined ? property.logic : false
  }

  /** The setting ("hidden", "required" or "disabled") as the field's rules decide it. */
  decide(setting) {
    const own = !!this.property[setting]
    const { on, off } = SETTINGS[setting]
    const change = own ? off : on
    const keep = own ? on : off
    for (const rule of fieldLogicRules(this.property)) {
      const actions = Array.isArray(rule.actions) ? rule.actions : []
      const changes = actions.includes(change)
      if (!changes && !actions.includes(keep)) continue
      if (!this.conditionsMet(rule.conditions, this.formData, this.properties)) continue
      return changes ? !own : own
    }
    return this.property[setting]
  }

  isHidden() {
    return this.decide("hidden")
  }

  isRequired() {
    return this.decide("required")
  }

  isDisabled() {
    return this.decide("disabled")
  }
}

export default FormLogicPropertyResolver

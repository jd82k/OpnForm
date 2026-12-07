import { computed, ref, toValue, watch } from 'vue'
import { settleOptionAnswers } from '~/lib/forms/option-states.js'
import { evaluateComputedVariables } from '~/composables/components/useParseMention.js'

/**
 * Takes away the choices that cannot be chosen now: options that are closed or hidden, and the
 * respondent's own answer while Other is (see option-states.js). It happens as soon as a choice
 * becomes unavailable, whatever made it so: another answer, the current time, a URL parameter, a
 * default value or a draft. Staff editing a submission are held to it too, but may go over an
 * option's capacity; where every option is shown (prefilling, viewing), nothing is taken away.
 *
 * Choices taken away from answers the respondent gave, a draft's included, leave a notice under the
 * field until the respondent changes that answer; those from URL parameters and default values do not.
 *
 * @param {Ref} configRef - The form
 * @param {Object} form - The form's answers (vForm)
 * @param {Ref} formDataRef - The answers, by field id
 * @param {Ref} strategyRef - The form mode's strategy
 * @param {Function} isBusy - Whether the answers are being loaded, so not to be settled yet
 * @param {Ref} heldRef - The answers of the completed submission being edited, which keep their places
 */
export function useOptionAnswers(configRef, form, formDataRef, strategyRef, isBusy, heldRef = null) {
  // The names of the options taken away from the respondent's answers, by field id
  const notices = ref({})
  // The value each field was left with, to tell when the respondent changes it
  const leftValues = {}

  const pending = computed(() => {
    if (toValue(strategyRef)?.display?.showAllOptions) return null
    const config = toValue(configRef) || {}
    const withComputedValues = data => ({ ...data, ...evaluateComputedVariables(config, data) })
    try {
      const held = toValue(strategyRef)?.display?.overCapacity === true ? true : (toValue(heldRef) || {})
      return settleOptionAnswers(config.properties || [], toValue(formDataRef) || {}, withComputedValues, held)
    } catch {
      return null
    }
  })

  /**
   * Take the unavailable choices away now.
   * @param {Boolean} notify - Whether they were the respondent's, to leave a notice
   */
  function settle(notify = true) {
    const result = pending.value
    const ids = result ? Object.keys(result.removed) : []
    if (ids.length === 0) return
    const next = { ...notices.value }
    for (const id of ids) {
      form[id] = result.values[id]
      leftValues[id] = JSON.stringify(result.values[id] ?? null)
      if (notify) next[id] = [...new Set([...(next[id] ?? []), ...result.removed[id]])]
    }
    notices.value = next
  }

  function reset() {
    notices.value = {}
  }

  watch(pending, () => {
    if (!isBusy()) settle(true)
  })

  // A notice goes once the respondent changes that answer
  watch(formDataRef, (data) => {
    const changed = Object.keys(notices.value).filter(id => JSON.stringify(data?.[id] ?? null) !== leftValues[id])
    if (changed.length === 0) return
    const next = { ...notices.value }
    for (const id of changed) delete next[id]
    notices.value = next
  })

  return { notices, settle, reset }
}

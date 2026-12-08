import { computed, toValue } from 'vue'
import { fieldProblems } from '../field-problems.js'
import { apiService } from '~/api'

/**
 * @fileoverview Composable for handling form validation logic.
 */
export function useFormValidation(formConfig, form, managerState) {

  const formRef = computed(() => toValue(form)) // Ensure reactivity with the form instance
  const configRef = computed(() => toValue(formConfig)) // Ensure reactivity with config
  // Treat Notion-style layout/display blocks (nf-*) as non-validated elements
  const isLayoutBlock = (field) => {
    const t = field?.type
    return typeof t === 'string' && t.startsWith('nf-')
  }


  /**
   * Validates specific fields using the vForm instance's validate method.
   * @param {Array<String>} fieldIds - Array of field IDs to validate.
   * @param {String} [httpMethod='POST'] - HTTP method for the validation request.
   * @returns {Promise<boolean>} Resolves true if validation passes, rejects with errors if fails.
   */
  const validateFields = async (fieldIds, httpMethod = 'POST') => {
    if (!fieldIds || fieldIds.length === 0) {
      return true // Nothing to validate
    }

    const config = configRef.value
    const validationUrl = `/forms/${config.slug}/answer` // Use reactive config

    // Use the reactive formRef
    try {
      await formRef.value.validate(httpMethod, validationUrl, {}, fieldIds)
    } catch (error) {
      console.error('[useFormValidation] validateFields: Validation error (precognition)', error)
      useAlert().formValidationError(error.data)
      throw error
    }
    return true // Validation passed
  }

  /**
   * Validates fields on the current page based on the form mode strategy.
   * Excludes payment fields.
   * @param {Array<Object>} currentPageFields - Array of field objects for the current page.
   * @param {Object} formModeStrategy - The strategy object for the current mode.
   * @returns {Promise<boolean>} Resolves true if validation passes or isn't required, rejects otherwise.
   */
  // Shared filter to remove layout/payment blocks from validation
  const filterValidatableFields = (fields) => {
    return (fields || []).filter(field => field && field.id && field.type !== 'payment' && !isLayoutBlock(field))
  }

  const validateCurrentPage = async (currentPageFields, formModeStrategy) => {
    if (!formModeStrategy?.validation?.validateOnNextPage) {
      return true
    }

    const fieldIdsToValidate = filterValidatableFields(currentPageFields).map(field => field.id)

    if (fieldIdsToValidate.length === 0) {
      return true
    }

    await validateFields(fieldIdsToValidate)
    return true
  }

  /**
   * Validates all form fields before final submission, *unless* currently on the last page.
   * @param {Array<Object>} allFields - Array of all field objects in the form.
   * @param {Object} formModeStrategy - The strategy object for the current mode.
   * @param {boolean} isCurrentlyLastPage - Boolean indicating if the *current* state is the last page.
   * @returns {Promise<boolean>} Resolves true if validation passes or isn't required/skipped, rejects otherwise.
   */
  const validateSubmissionIfNotLastPage = async (allFields, formModeStrategy, isCurrentlyLastPage) => {
    // Skip validation if we are already determined to be on the last page
    if (isCurrentlyLastPage) {
      return true
    }

    // Skip validation if strategy doesn't require it
    if (!formModeStrategy?.validation?.validateOnSubmit) {
      return true
    }

    const fieldIdsToValidate = filterValidatableFields(allFields).map(field => field.id)

    if (fieldIdsToValidate.length === 0) {
      return true
    }

    await validateFields(fieldIdsToValidate)
    return true
  }

  /**
   * Finds the index of the first page containing validation errors.
   * @param {Array<Array<Object>>} fieldGroups - Nested array of fields per page (from useFormStructure).
   * @returns {number} Index of the first page with errors, or -1 if no errors found.
   */
  const findFirstPageWithError = (fieldGroups) => {
    const errors = formRef.value.errors
    if (!errors || !errors.any()) {
      return -1 // No errors exist
    }
    if (!fieldGroups) return -1 // No groups to check

    for (let i = 0; i < fieldGroups.length; i++) {
      const pageHasError = fieldGroups[i]?.some(field => field?.id
        && (errors.has(field.id) || (errors.nestedKeys?.(field.id) ?? []).length > 0))
      if (pageHasError) {
        return i
      }
    }
    return -1
  }

  /**
   * Actions to perform on validation failure (e.g., during submit or page change).
   * @param {Object} context - Object containing { fieldGroups, timerService, setPageIndexCallback }.
   */
  const onValidationFailure = (context) => {
    const { fieldGroups, timerService, setPageIndexCallback } = context

    // Restart timer using the timer composable instance
    if (timerService && typeof timerService.start === 'function') {
      timerService.start()
    }

    // Find and navigate to the first page with an error
    if (fieldGroups && fieldGroups.length > 1 && typeof setPageIndexCallback === 'function') {
      const errorPageIndex = findFirstPageWithError(fieldGroups)
      if (errorPageIndex !== -1 && errorPageIndex !== managerState?.currentPage) {
        setPageIndexCallback(errorPageIndex)
      }
    }
  }

  /**
   * Answers the fields themselves know are wrong, such as a date typed halfway (see
   * field-problems.js): shown on their fields, like the server's errors.
   * @param {Array<String>|null} fieldIds - The fields to look at; null for all of them.
   * @returns {Error|null} An error shaped like the server's 422 when there are any.
   */
  const fieldProblemsError = (fieldIds = null) => {
    const problems = fieldProblems(formRef.value, fieldIds)
    if (Object.keys(problems).length === 0) return null
    const errors = Object.fromEntries(Object.entries(problems).map(([id, message]) => [id, [message]]))
    formRef.value.errors.set({ ...formRef.value.errors.all(), ...errors })
    const error = new Error(Object.values(problems)[0])
    error.response = { status: 422 }
    error.data = { message: error.message, errors }
    return error
  }

  // Each field's latest check by checkField, so that only the latest one shows; and a count
  // bumped when Next, Submit or Restart make the checks still on their way out of date
  const fieldChecks = new Map()
  let checksRound = 0
  const answersOf = (fieldIds) => JSON.stringify(fieldIds.map(id => formRef.value[id] ?? null))
  const hasOwnProblem = (fieldId) => Object.keys(fieldProblems(formRef.value, [fieldId])).length > 0

  /** Ignore the results of the field checks on their way, as the whole page is checked or reset. */
  const dropFieldChecks = () => { checksRound++ }

  /**
   * Check one field's answer with the server, as Next does, without waiting for Next: when the
   * respondent leaves the field, or changes an answer that has an error. Its error shows on it,
   * and the other errors stay as they are, also those on parts of its answer (such as one of its
   * files): the server checks those only when the whole form is sent. Nothing shows when the
   * check can't be made, as Next checks again; nor when it is out of date by the time it comes
   * back (its answer or one its rules name changed, or a newer check, Next, Submit or Restart came since).
   * @param {String} fieldId
   * @param {String[]} related The other fields its rules name: a change to them also makes it out of date.
   * @returns {Promise<boolean|null>} Whether the answer is right; null when not checked.
   */
  const checkField = async (fieldId, related = []) => {
    const form = formRef.value
    const check = (fieldChecks.get(fieldId) ?? 0) + 1
    fieldChecks.set(fieldId, check)
    const round = checksRound
    // The field shows its own problem, such as a date typed halfway: not checked
    if (hasOwnProblem(fieldId)) return null
    const answers = answersOf([fieldId, ...related])
    let errors = {}
    try {
      await apiService.mutate(`/forms/${configRef.value.slug}/answer`, {
        method: 'POST',
        body: form.data(),
        headers: { 'Precognition': true, 'Precognition-Validate-Only': fieldId },
      })
    } catch (error) {
      if ((error?.status ?? error?.response?.status) !== 422 || !error?.data?.errors) return null
      errors = error.data.errors
    }
    if (fieldChecks.get(fieldId) !== check || checksRound !== round || answersOf([fieldId, ...related]) !== answers) return null
    if (hasOwnProblem(fieldId)) return null
    const kept = Object.fromEntries(Object.entries(form.errors.all()).filter(([key]) => key !== fieldId))
    form.errors.set(errors[fieldId] ? { ...kept, [fieldId]: errors[fieldId] } : kept)
    return !errors[fieldId]
  }

  // --- Exposed API ---
  return {
    // Methods
    validateFields,
    checkField,
    dropFieldChecks,
    fieldProblemsError,
    validateCurrentPage,
    validateSubmissionIfNotLastPage,
    filterValidatableFields,
    findFirstPageWithError,
    onValidationFailure,
  }
}

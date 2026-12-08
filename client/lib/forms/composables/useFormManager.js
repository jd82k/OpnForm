import { parentSubmissionPayload } from '../embedSubmissionEvent'
import { reactive, computed, ref, toValue, onBeforeUnmount, shallowRef, watch } from 'vue'
import { useForm } from '~/composables/useForm.js' // Assuming useForm handles vForm setup
import { FormMode, createFormModeStrategy } from '../FormModeStrategy'
import { useFormStructure } from './useFormStructure'
import { useFocusedStructure } from './useFocusedStructure'
import { useFormInitialization } from './useFormInitialization'
import { useFormValidation } from './useFormValidation'
import { useFormSubmission } from './useFormSubmission'
import { useFormPayment } from './useFormPayment'
import { useFormTimer } from './useFormTimer'
import { usePendingSubmission } from '~/lib/forms/composables/usePendingSubmission.js'
import { startFieldsAgain } from '~/lib/forms/field-problems.js'
import { usePartialSubmission } from '~/composables/forms/usePartialSubmission.js'
import { useIsIframe } from '~/composables/useIsIframe'
import { useAmplitude } from '~/composables/useAmplitude'
import { useConfetti } from '~/composables/useConfetti'
import { useFieldState } from './useFieldState'
import { useOptionAnswers } from './useOptionAnswers'
import { useSubmissionAttribution } from './useSubmissionAttribution'
import { setServerTime, refreshCurrentTime } from '~/lib/forms/current-time.js'

/**
 * @fileoverview Main orchestrator composable for form operations.
 * Initializes and coordinates various form composables (Structure, Init, Validation, etc.)
 * based on the provided form configuration and mode.
 */
export function useFormManager(initialFormConfig, initialMode = FormMode.LIVE, options = {}) {
  // --- Reactive State ---
  const config = ref(initialFormConfig) // Use ref for potentially replaceable config
  const form = useForm() // Core vForm instance
  
  // Make mode reactive - accept either a ref or a static value
  const mode = options.mode && typeof options.mode === 'object' && 'value' in options.mode 
    ? options.mode 
    : ref(initialMode)
  
  const strategy = computed(() => createFormModeStrategy(mode.value)) // Strategy based on reactive mode
  
  // Use the passed darkMode ref if it's a ref, otherwise create a new ref
  const darkMode = options.darkMode && typeof options.darkMode === 'object' && 'value' in options.darkMode 
    ? options.darkMode 
    : ref(options.darkMode || false)

  const state = reactive({
    currentPage: 0,
    isSubmitted: false,
    isProcessing: false, // Unified flag for async ops
  })
  const pendingFileUploads = ref(0)
  const hasPendingFileUploads = computed(() => pendingFileUploads.value > 0)
  const beginFileUpload = () => {
    pendingFileUploads.value++
    return () => { pendingFileUploads.value-- }
  }

  // --- Initialize services that depend on config and form data ---
  // Create a reactive reference to the form data for dependent composables to watch
  const formDataRef = computed(() => form.data())
  const submissionAttribution = useSubmissionAttribution()

  // The answers of the completed submission being edited: they keep the places of options with a
  // capacity (see option-states.js)
  const heldAnswers = ref({})

  // Centralized field state (single instance per manager)
  const fieldState = useFieldState(
    formDataRef,
    computed(() => config.value),
    computed(() => strategy.value),
    heldAnswers
  )

  // Takes away choices of options that cannot be chosen now (see option-states.js)
  const optionAnswers = useOptionAnswers(config, form, formDataRef, strategy, () => state.isProcessing, heldAnswers)

  // Instantiate pending submission service (handles localStorage saving)
  const pendingSubmissionService = usePendingSubmission(config, formDataRef)
  
  // Instantiate partial submission service (handles server auto-sync)
  const partialSubmissionService = usePartialSubmission(
    config,
    formDataRef,
    pendingSubmissionService,
    submissionAttribution.attribution,
  )

  // --- Instantiate Other Composables (Services) ---
  const timer = useFormTimer(pendingSubmissionService)
  const initialization = useFormInitialization(config, form, pendingSubmissionService, heldAnswers)
  // Structure adapter (hot-swappable)
  const structure = shallowRef(null)

  function buildStructureAdapter() {
    const forceClassic = !!strategy.value?.display?.forceClassicPresentation
    const style = forceClassic ? 'classic' : ((toValue(config)?.presentation_style) || 'classic')
    return style === 'focused'
      ? useFocusedStructure(config, state, form, fieldState)
      : useFormStructure(config, state, form, fieldState)
  }

  function replaceStructure() {
    structure.value = buildStructureAdapter()
    // Clamp current page to valid range for the new structure
    try {
      const totalPages = structure.value?.pageCount?.value ?? 1
      if (typeof totalPages === 'number' && totalPages >= 1) {
        if (state.currentPage >= totalPages) {
          state.currentPage = Math.max(0, totalPages - 1)
        } else if (state.currentPage < 0) {
          state.currentPage = 0
        }
      }
    } catch { /* no-op */ }
  }

  function restorePendingSubmission() {
    if (!initialization.restorePendingSubmission()) return false
    optionAnswers.settle(true)
    replaceStructure()
    return true
  }

  function startBackgroundSync() {
    pendingSubmissionService.resumeAutosave()
    if (import.meta.client && config.value.enable_partial_submissions && strategy.value.submission.enablePartialSubmissions) {
      partialSubmissionService.startSync()
    }
  }

  const validation = useFormValidation(config, form, state)

  // --- Checking an answer before Next (respondents only) ---
  // A field is checked when the respondent leaves it with an answer, and a date they type as soon
  // as it is complete. Once a field has an error, it is checked again each time they change its
  // answer, so the error goes as soon as the answer is right. Next and Submit check everything
  // again anyway. Answers filled in for them (prefilled, restored, cleared by Restart) aren't checked.
  const CHECK_DELAY = 600
  // The fields the respondent went into
  const fieldsEntered = new Set()
  const fieldsInError = new Set()
  const checkTimers = new Map()
  // The answer each field was last checked with: leaving it again unchanged needs no new check
  const checkedAnswers = new Map()
  const answerOf = (fieldId) => JSON.stringify(form[fieldId] ?? null)
  const checksAnswers = () => mode.value === FormMode.LIVE && !!strategy.value?.validation?.validateOnNextPage
  const checkableFields = () => validation.filterValidatableFields(toValue(config)?.properties)
  // An unticked checkbox (false) is no answer yet: "must be accepted" waits for Next
  const isAnswered = (value) => value !== null && value !== undefined && value !== '' && value !== false && !(Array.isArray(value) && value.length === 0)

  // The other fields each field's rules name (its validation, logic and option rules), directly or
  // through the fields and computed variables those name: whether its answer is right can depend
  // on theirs (a field hidden by another's answer no longer counts in a third's rule)
  const fieldsNamed = computed(() => {
    const properties = (toValue(config)?.properties ?? []).filter(field => typeof field?.id === 'string' && field.id !== '')
    const variables = (toValue(config)?.computed_variables ?? []).filter(variable => typeof variable?.id === 'string' && variable.id !== '')
    const fieldIds = new Set(properties.map(field => field.id))
    const ids = [...fieldIds, ...variables.map(variable => variable.id)]
    // In a field's settings an id is a value of its own (in a rule or a mention), not a key or part of a word
    const escaped = (id) => id.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')
    const asValue = (id) => new RegExp(`\\\\?"${escaped(id)}\\\\?"(?!\\s*:)`)
    const direct = new Map()
    properties.forEach((field) => {
      const json = JSON.stringify(field)
      direct.set(field.id, ids.filter(id => id !== field.id && asValue(id).test(json)))
    })
    // A formula names fields and variables as {id}
    variables.forEach((variable) => {
      const names = [...String(variable.formula ?? '').matchAll(/\{\s*([^}]+?)\s*\}/g)].map(match => match[1])
      direct.set(variable.id, ids.filter(id => id !== variable.id && names.includes(id)))
    })
    return new Map(properties.map((field) => {
      const seen = new Set([field.id])
      const next = [...direct.get(field.id)]
      while (next.length > 0) {
        const id = next.pop()
        if (seen.has(id)) continue
        seen.add(id)
        next.push(...(direct.get(id) ?? []))
      }
      return [field.id, [...seen].filter(id => id !== field.id && fieldIds.has(id))]
    }))
  })

  const checkCalls = new Map()
  const checkFieldNow = async (fieldId) => {
    clearTimeout(checkTimers.get(fieldId))
    checkTimers.delete(fieldId)
    if (!checksAnswers() || state.isSubmitted) return
    const call = (checkCalls.get(fieldId) ?? 0) + 1
    checkCalls.set(fieldId, call)
    const answer = answerOf(fieldId)
    const right = await validation.checkField(fieldId, fieldsNamed.value.get(fieldId) ?? [])
    // Not checked (the field shows its own problem, or the check failed or came too late):
    // leaving the field again checks it, even with the same answer. A newer check of the
    // field, already back or still on its way, says what counts.
    if (right === null) {
      if (checkCalls.get(fieldId) === call) checkedAnswers.delete(fieldId)
      return
    }
    checkedAnswers.set(fieldId, answer)
    if (right) fieldsInError.delete(fieldId)
    else fieldsInError.add(fieldId)
  }
  const checkFieldSoon = (fieldId) => {
    clearTimeout(checkTimers.get(fieldId))
    checkTimers.set(fieldId, setTimeout(() => checkFieldNow(fieldId), CHECK_DELAY))
  }

  /** The respondent went into a field. */
  const fieldEntered = (fieldId) => { fieldsEntered.add(fieldId) }

  /** Drop the field checks waiting or on their way, as Next, Submit or Restart take over. */
  const dropChecks = () => {
    validation.dropFieldChecks()
    checkTimers.forEach(timer => clearTimeout(timer))
    checkTimers.clear()
  }

  /** Forget the checks made, as the form starts again. */
  const forgetChecks = () => {
    dropChecks()
    fieldsEntered.clear()
    fieldsInError.clear()
    checkedAnswers.clear()
  }

  /** The respondent left a field: check its answer, if it has one. */
  const fieldLeft = (fieldId) => {
    if (!checksAnswers() || !checkableFields().some(field => field.id === fieldId)) return
    if (checkedAnswers.get(fieldId) === answerOf(fieldId) && !checkTimers.has(fieldId)) return
    if (isAnswered(form[fieldId]) || fieldsInError.has(fieldId)) checkFieldNow(fieldId)
  }

  if (import.meta.client) {
    // Errors shown by Next or Submit count too: they go once the answer is right
    watch(() => Object.keys(form.errors.all()), (keys) => {
      keys.forEach(key => fieldsInError.add(key.split('.')[0]))
    })
    watch(() => checkableFields().map(field => [field.id, field.type, JSON.stringify(form[field.id] ?? null)]), (answers, before) => {
      if (!checksAnswers()) return
      const was = new Map((before ?? []).map(([id, , answer]) => [id, answer]))
      const changed = new Set(answers.filter(([id, , answer]) => was.has(id) && was.get(id) !== answer).map(([id]) => id))
      if (changed.size === 0) return
      const onPage = new Set((structure.value?.getPageFields?.(state.currentPage) ?? []).map(field => field?.id))
      for (const [id, type] of answers) {
        if (!fieldsEntered.has(id)) continue
        if (changed.has(id)) {
          if (fieldsInError.has(id) || (type === 'date' && isAnswered(form[id]))) checkFieldSoon(id)
        }
        // A field on this page already checked, in error or waiting for a check, whose rules name a
        // field that changed: check it again. (One question a page, as in the focused layout: none.)
        else if (onPage.has(id) && (fieldsInError.has(id) || checkedAnswers.has(id) || checkTimers.has(id)) && (fieldsNamed.value.get(id) ?? []).some(other => changed.has(other))) {
          checkFieldSoon(id)
        }
      }
    })
    onBeforeUnmount(() => checkTimers.forEach(timer => clearTimeout(timer)))
  }
  const payment = useFormPayment(config, form)
  const submission = useFormSubmission(config, form, submissionAttribution.attribution)

  /**
   * Updates the form configuration when the entire form reference changes.
   * @param {Object} newConfig - The new form configuration
   * @param {Object} options - Optional initialization options
   * @returns {Promise<void>}
   */
  const updateConfig = async (newConfig, options = {}) => {
    if (!newConfig) return

    // Update the config reference
    config.value = newConfig
    
    // Reset form state
    state.isSubmitted = false
    state.currentPage = 0
    
    // Reinitialize with new config
    return initialize(options)
  }

  /**
   * Initializes the form: loads data, resets state, starts timer.
   * @param {Object} options - Initialization options (passed to useFormInitialization).
   */
  const initialize = async (options = {}) => {
    state.isProcessing = true
    state.isSubmitted = false
    state.currentPage = 0

    try {
      submissionAttribution.captureIframeAttribution(options.urlParams)
      optionAnswers.reset()
      const initializationPromise = initialization.initialize({ ...options })

      if (options.eagerStructure) {
        replaceStructure()
        timer.reset()
        timer.start()
      }

      const source = await initializationPromise
      // Choices from URL parameters and default values go without a notice; from the stored answers
      // of a submission staff edit (defaultData), with one
      optionAnswers.settle(source !== 'new' || !!options.defaultData)
      if (!options.eagerStructure) {
        timer.reset()
        timer.start()
      }
      replaceStructure()

      // Resume draft saving and partial sync only once the answers are ready.
      if (!options.deferBackgroundSync) startBackgroundSync()
    } finally {
      state.isProcessing = false
    }
  }

  // React to presentation_style changes
  watch(() => toValue(config)?.presentation_style, () => {
    replaceStructure()
  })

  /**
   * Navigates to the next page, handling validation and payment intent creation.
   */
  const nextPage = async () => {
    if (state.isProcessing || hasPendingFileUploads.value) {
      return false
    }

    // Check if we're already on the last page - if so, don't do anything (no validation, no advance)
    const isCurrentlyLastPage = structure.value.isLastPage.value
    if (isCurrentlyLastPage) {
      return false
    }

    // Derive fields and conditions up-front so we can decide if we need a loading state
    const currentPageFields = structure.value.getPageFields(state.currentPage)
    const paymentBlock = structure.value.currentPagePaymentBlock.value

    // An answer a field already knows is wrong (a date typed halfway) stops the form here.
    const fieldProblem = validation.fieldProblemsError((currentPageFields || []).map(field => field?.id).filter(Boolean))
    if (fieldProblem) {
      useAlert().formValidationError(fieldProblem.data)
      validation.onValidationFailure({ fieldGroups: structure.value.fieldGroups.value })
      return false
    }

    // Determine if this step requires validation via validation helper filtering
    const validatableFields = validation.filterValidatableFields(currentPageFields)
    const needsValidation = !!(strategy.value?.validation?.validateOnNextPage) && validatableFields.length > 0

    // If no validation and no payment work is needed, skip loading and just advance
    if (!needsValidation && !paymentBlock) {
      if (!isCurrentlyLastPage) {
        state.currentPage++
      }
      return true
    }

    state.isProcessing = true

    try {
      // 1. Validate current page if needed
      if (needsValidation) {
        dropChecks() // Next's result stands over field checks waiting or on their way
        await validation.validateCurrentPage(currentPageFields, strategy.value)
      }

      // 2. Process payment (Create Payment Intent if applicable)
      if (paymentBlock) {
        // In editor/test mode (not LIVE), skip payment validation
        const isPaymentRequired = mode.value === FormMode.LIVE ? !!paymentBlock.required : false
        
        // Pass required refs if Stripe needs them now (unlikely for just intent creation)
        const paymentResult = await payment.processPayment(paymentBlock, isPaymentRequired)
        if (!paymentResult.success) {
          throw paymentResult.error || new Error('Payment intent creation failed')
        }
      }

      // 3. Move to the next page if not the last
      if (!isCurrentlyLastPage) {
        state.currentPage++
      }
      state.isProcessing = false
      return true

    } catch (error) {
      console.error('[useFormManager] nextPage: Error occurred', error)
      // Use validation composable's failure handler
      validation.onValidationFailure({
        fieldGroups: structure.value.fieldGroups.value, // Pass reactive groups
        setPageIndexCallback: (index) => { state.currentPage = index },
        timerService: timer // Pass the timer composable instance
      })
      state.isProcessing = false
      return false
    }
  }

  /** Navigates to the previous page */
  const previousPage = () => {
    if (state.currentPage > 0 && !state.isProcessing && !hasPendingFileUploads.value) {
      state.currentPage--
    }
  }

  /**
   * Attempts the final form submission.
   * Handles timer stop, final validation, captcha, and submission call.
   * @param {Object} submitOptions - Optional extra data for submission.
   * @returns {Promise<Object>} Result from submission composable.
   */
  const submit = async (submitOptions = {}) => {
    if (state.isProcessing || hasPendingFileUploads.value) {
        return Promise.reject('Processing')
    }
    // An answer a field already knows is wrong (a date typed halfway) is not sent.
    const fieldProblem = validation.fieldProblemsError()
    if (fieldProblem) {
      validation.onValidationFailure({
        fieldGroups: structure.value.fieldGroups.value,
        setPageIndexCallback: (index) => { state.currentPage = index },
      })
      return Promise.reject(fieldProblem)
    }
    state.isProcessing = true
    dropChecks() // The submission's result stands over field checks waiting or on their way

    try {
      // Capture submission hash BEFORE stopSync: stopSync clears the in-memory hash map.
      // When auto_save is off, the hash is only in memory (not localStorage), so reading
      // after stopSync would lose it and the server would create a new completed row
      // instead of upgrading the partial submission.
      let submissionHash = null
      if (!import.meta.server && toValue(config).enable_partial_submissions && strategy.value.submission.enablePartialSubmissions) {
        submissionHash = partialSubmissionService.getSubmissionHash()
      }

      // Stop partial submission sync during submission if enabled
      // Use skipFinalSync: true to prevent a race condition where the partial submission
      // (with is_partial: true) arrives at the server after the final submission,
      // overwriting the 'completed' status back to 'partial'
      if (!import.meta.server && toValue(config).enable_partial_submissions && strategy.value.submission.enablePartialSubmissions) {
        partialSubmissionService.stopSync({ skipFinalSync: true })
      }
      
      // 1. Stop Timer & Get Time
      timer.stop()
      const completionTime = timer.getCompletionTime()

      // 2. Process payment if applicable
      const paymentBlock = structure.value.currentPagePaymentBlock.value
      if (paymentBlock) {
        
        // In editor/test mode (not LIVE), skip payment validation
        const isPaymentRequired = mode.value === FormMode.LIVE ? !!paymentBlock.required : false
        
        const paymentResult = await payment.processPayment(paymentBlock, isPaymentRequired)
        
        if (!paymentResult.success) {
          // If payment was skipped because it's not required, we continue
          if (!paymentResult.skipped) {
            // Payment error - don't proceed with submission
            state.isProcessing = false
            throw new Error(paymentResult.error || 'Payment failed')
          }
        }
      }

      const { default: cloneDeep } = await import('clone-deep')
      const eventSubmissionData = cloneDeep(form.data())

      // 3. Perform Submission (using submission composable)
      const submissionResult = await submission.submit({
        formModeStrategy: strategy.value,
        completionTime: completionTime,
        submissionHash: submissionHash,
        ...submitOptions
      })

      // 5. Update State on Success
      state.isSubmitted = true
      state.isProcessing = false
      
      // 6. Play confetti if enabled in config
      if (import.meta.client && toValue(config).confetti_on_submission) {
        useConfetti().play()
      }
      
      // 7. Clear pending submission data on successful submit
      pendingSubmissionService?.pauseAutosave()
      pendingSubmissionService?.clear()
      
      // 8. Clear partial submission hash to prevent stale data
      partialSubmissionService?.clearSubmissionHash()
      
      // 9. Handle amplitude logging for real submissions only
      if (import.meta.client && strategy.value?.validation?.performActualSubmission !== false) {
        const amplitude = useAmplitude()
        amplitude.logEvent('form_submission', {
          workspace_id: toValue(config).workspace_id,
          form_id: toValue(config).id
        })
      }
      
      const redirectUrl = submissionResult?.redirect
        && typeof submissionResult.redirect_url === 'string'
        && /^https?:\/\//i.test(submissionResult.redirect_url)
        ? submissionResult.redirect_url
        : null

      // 10. Handle postMessage communication for iframe integration
      if (import.meta.client) {
        const isIframe = useIsIframe()
        const formConfig = toValue(config)
        const payload = cloneDeep({
          type: 'form-submitted',
          form: {
            slug: formConfig.slug,
            id: formConfig.id,
            redirect_target_url: redirectUrl
          },
          submission_data: eventSubmissionData,
          completion_time: completionTime,
          ...(Object.keys(submissionAttribution.attribution.value).length > 0
            ? { meta: { attribution: submissionAttribution.attribution.value } }
            : {}),
        })
        
        // Send message to parent if in iframe
        if (isIframe) {
          window.parent.postMessage(parentSubmissionPayload(payload, formConfig.share_submission_data_with_parent), '*')
        }
        // Also send to current window for potential internal listeners
        window.postMessage(payload, window.location.origin)
      }
      
      // 11. Handle redirect if server response includes redirect info
      if (import.meta.client && redirectUrl) {
        window.location.href = redirectUrl
      }
      
      return submissionResult // Return result from submission composable

    } catch (error) {
      // Restart partial submission sync if there was an error and it's enabled
      if (!import.meta.server && toValue(config).enable_partial_submissions && strategy.value.submission.enablePartialSubmissions) {
        partialSubmissionService.startSync()
      }
      
      // Handle validation or submission errors using validation composable's handler
      validation.onValidationFailure({
        fieldGroups: structure.value.fieldGroups.value,
        setPageIndexCallback: (index) => { state.currentPage = index },
        timerService: timer
      })
      state.isProcessing = false 
      throw error
    }
  }
  
  /** Resets the form to its initial state for refilling with optional URL parameters. */
  const restart = async (options = {}) => {
    state.isSubmitted = false
    state.currentPage = 0
    state.isProcessing = false
    timer.reset() // Reset timer via composable
    timer.start() // Restart timer

    // Use resetAndFill with empty object to properly clear originalData and all fields
    form.resetAndFill({})    
    startFieldsAgain(form)
    forgetChecks()
    pendingSubmissionService?.clear()
    
    // Reinitialize the form to reapply URL parameters and default values
    await initialize({
      urlParams: options.urlParams,
      submissionId: options.submissionId, // Explicitly pass submissionId (usually null)
      skipPendingSubmission: true, // Don't reload from localStorage on restart
      skipUrlParams: options.skipUrlParams // Pass through the skipUrlParams option
    })
  }
  
  if (import.meta.client) {
    // Logic can depend on the current time: decide it again every 30 seconds, by the server's clock
    if (toValue(config)?.server_time) setServerTime(toValue(config).server_time)
    const currentTimeRefresh = setInterval(refreshCurrentTime, 30000)

    // Clean up when component using the manager is unmounted
    onBeforeUnmount(() => {
      clearInterval(currentTimeRefresh)
      if (toValue(config).enable_partial_submissions && strategy.value.submission.enablePartialSubmissions) {
        partialSubmissionService.stopSync()
      }
    })
  }

  // --- Exposed API --- 
  return {
    // Reactive State & Config
    state,          // Core state (currentPage, isProcessing, isSubmitted)
    hasPendingFileUploads,
    beginFileUpload,
    config,         // Form configuration (ref)
    form,           // The vForm instance (from useForm)
    strategy,       // Current mode strategy (computed)
    pendingSubmission: pendingSubmissionService, // Expose pendingSubmission service
    partialSubmission: partialSubmissionService, // Expose partialSubmission service with debounced sync
    attribution: submissionAttribution.attribution,
    mergeParentAttribution: submissionAttribution.mergeParentAttribution,

    // UI-related properties
    darkMode,       // Dark mode setting
    setDarkMode: (isDark) => { darkMode.value = isDark }, // Method to update dark mode
    mode,           // Form mode setting (ref)
    setMode: (newMode) => { mode.value = newMode }, // Method to update form mode

    // Composables (Expose if direct access needed, often not necessary)
    structure,
    fieldState,     // Expose centralized field state service
    countedAnswers: fieldState.countedAnswers, // Answers to fields logic does not hide, for mentions
    optionStates: fieldState.optionStatesById, // Select options' states, by field id (see option-states.js)
    optionNotices: optionAnswers.notices, // Options taken away from the respondent's answers, by field id
    heldAnswers, // The answers of the completed submission being edited, which keep their places
    computedValues: fieldState.computedValues, // Computed variables' values from the answers that count
    payment,        // Expose payment service

    // Core Methods
    initialize,
    restorePendingSubmission,
    startBackgroundSync,
    updateConfig,   // New method to update form config
    nextPage,
    previousPage,
    submit,
    restart,
    // For saving the answers some other way, such as the team editing a submission: the fields'
    // own problems (a date typed halfway), shown on them, as an error shaped like the server's.
    fieldProblemsError: () => validation.fieldProblemsError(),
    fieldEntered, // The respondent went into a field
    fieldLeft, // The respondent left a field: its answer is checked

    // Convenience Computed Getters for vForm state
    data: computed(() => form.data()),
    errors: computed(() => form.errors),
    isDirty: computed(() => form.isDirty),
    busy: computed(() => form.busy), // Or potentially combine with state.isProcessing
  }
} 

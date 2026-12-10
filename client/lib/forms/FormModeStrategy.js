/**
 * Form modes for OpenForm components
 */
export const FormMode = {
  LIVE: 'live',           // Real form with full validation and submission
  PREVIEW: 'preview',     // Admin preview with no validation
  PREFILL: 'prefill',     // URL prefill preview with no validation
  EDIT: 'edit',           // Editing an existing submission
  TEST: 'test',           // Test mode with validation but no actual submission
  DEMO: 'demo',           // Marketing demo with live-like UX and no actual submission
  TEMPLATE: 'template',   // Template mode with no validation
  READ_ONLY: 'read_only'  // Read only mode
}

/**
 * Creates a comprehensive strategy based on the form mode
 * This handles all mode-specific behaviors, not just validation
 * 
 * @param {string} mode - One of the FormMode values
 * @returns {Object} - Strategy object with all mode-specific behaviors
 */
export function createFormModeStrategy(mode) {
  // Default configuration (LIVE mode)
  const defaultStrategy = {
    // Validation behaviors
    validation: {
      validateOnNextPage: true,
      validateOnSubmit: true,
      performActualSubmission: true
    },

    // Display behaviors
    display: {
      showHiddenFields: false,
      showInternalFields: false, // Internal fields are filled by the form's team, never by respondents
      enableDisabledFields: false,
      showFormCleanings: true,
      showFontLink: false,
      showBranding: true,
      disableFields: false,
      // The captcha guards respondents' submissions; the form's team editing or viewing one is signed in
      showCaptcha: true,
      // When true, every option is shown and can be chosen, marked (Hidden) or (Closed) when it is,
      // and no answer is taken away for it: for prefilling and viewing a submission
      showAllOptions: false,
      // When true, fields the form's logic hides are not shown, although showHiddenFields shows the
      // fields hidden to carry a value: for staff editing a submission, who follow the form's logic
      hideFieldsHiddenByLogic: false,
      // When true, an option with no place left can still be chosen, marked full: for staff, who may
      // go over an option's capacity
      overCapacity: false,
      // When true, UI should force classic presentation regardless of form config
      forceClassicPresentation: false
    },
    
    // Admin behaviors
    admin: {
      allowDragging: false,
      showAdminControls: false,
    },
    
    // Submission behaviors
    submission: {
      enablePartialSubmissions: true
    }
  }

  // Return default strategy for LIVE mode or unknown modes
  if (mode === FormMode.LIVE || !Object.values(FormMode).includes(mode)) {
    return defaultStrategy
  }

  // Create a copy of the default strategy to modify
  const strategy = JSON.parse(JSON.stringify(defaultStrategy))

  // Apply mode-specific overrides
  switch (mode) {
    case FormMode.PREVIEW:
      // Admin preview - no validation, show admin controls but NOT hidden fields
      strategy.validation.validateOnNextPage = false
      strategy.validation.validateOnSubmit = false
      strategy.validation.performActualSubmission = false
      
      strategy.display.showHiddenFields = false
      strategy.display.showFormCleanings = false
      strategy.display.showFontLink = true
      strategy.display.showBranding = false
      
      strategy.admin.allowDragging = true
      strategy.admin.showAdminControls = true
      
      strategy.submission.enablePartialSubmissions = false
      break

    case FormMode.PREFILL:
      // URL prefill - no validation, show hidden fields
      strategy.validation.validateOnNextPage = false
      strategy.validation.validateOnSubmit = false
      strategy.validation.performActualSubmission = false
      
      strategy.display.showHiddenFields = true
      strategy.display.enableDisabledFields = true
      strategy.display.showAllOptions = true
      strategy.display.showBranding = false
      strategy.display.forceClassicPresentation = true
      
      strategy.submission.enablePartialSubmissions = false
      break

    case FormMode.EDIT:
      // Editing submission - same validation and logic as LIVE mode, but show the fields hidden to
      // carry a value and the internal fields, and let options go over their capacity. Time
      // conditions are decided as at the submission's moment (EditSubmissionModal)
      strategy.display.showHiddenFields = true
      strategy.display.hideFieldsHiddenByLogic = true
      strategy.display.showInternalFields = true
      strategy.display.overCapacity = true
      strategy.display.forceClassicPresentation = true
      strategy.display.showBranding = false
      strategy.display.showCaptcha = false
      strategy.submission.enablePartialSubmissions = false
      break

    case FormMode.TEST:
      // Test mode - validate on submit but don't submit, and don't validate on next page
      strategy.validation.performActualSubmission = false
      strategy.validation.validateOnNextPage = false
      strategy.submission.enablePartialSubmissions = false
      break

    case FormMode.DEMO:
      // Marketing demo - live-like interaction, no validation blocking, no network submission
      strategy.validation.performActualSubmission = false
      strategy.validation.validateOnNextPage = false
      strategy.validation.validateOnSubmit = false
      strategy.display.showBranding = false
      strategy.submission.enablePartialSubmissions = false
      break

    case FormMode.TEMPLATE:
      // Template mode
      strategy.validation.performActualSubmission = false
      strategy.validation.validateOnNextPage = false
      strategy.submission.enablePartialSubmissions = false
      strategy.display.showBranding = false
      break

    case FormMode.READ_ONLY:
      // Read only mode - no validation, no submission, fields are disabled
      strategy.validation.validateOnNextPage = false
      strategy.display.showHiddenFields = true
      strategy.display.showInternalFields = true
      strategy.validation.validateOnSubmit = false
      strategy.validation.performActualSubmission = false
      strategy.display.disableFields = true
      strategy.display.showAllOptions = true
      strategy.display.forceClassicPresentation = true
      strategy.display.showBranding = false
      strategy.display.showCaptcha = false
      strategy.submission.enablePartialSubmissions = false
      break
    
  }

  return strategy
}

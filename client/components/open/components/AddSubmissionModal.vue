<template>
  <UModal
    v-model:open="isModalOpen"
    :ui="{ content: 'sm:max-w-2xl', body: 'p-0!' }"
  >
    <template #header>
      <h2 class="font-semibold">
        Add Submission
      </h2>
    </template>
    <template #body>
      <div class="px-6 pt-4">
        <UFormField
          label="Submitted at"
          help="When they registered, in your time zone, within the form's opening and closing dates: the form's dates and deadlines are as they were then."
        >
          <UInput
            v-model="submittedAt"
            type="datetime-local"
            :min="earliest"
            :max="latest"
            data-testid="submitted-at"
            class="w-full sm:w-64"
          />
        </UFormField>
      </div>
      <OpenForm
        v-if="form && formManager"
        :form-manager="formManager"
        @submit="addSubmission"
      >
        <template #submit-btn="{ isProcessing }">
          <UButton
            class="mt-2"
            :loading="createSubmissionMutation.isPending.value || isProcessing"
            label="Add Submission"
            @click.prevent="addSubmission"
          />
        </template>
      </OpenForm>
    </template>
  </UModal>
</template>

<script setup>
import OpenForm from "../forms/OpenForm.vue"
import { FormMode } from "~/lib/forms/FormModeStrategy.js"
import { useFormManager } from '~/lib/forms/composables/useFormManager'
import { useFormSubmissions } from "~/composables/query/forms/useFormSubmissions"
import { setLogicMoment } from "~/lib/forms/current-time.js"

/**
 * The form's team adds a submission for someone, such as one sent on paper: the whole form,
 * internal fields included, as in Edit Submission. It follows the form's logic as at the moment it
 * was submitted, which they give (now by default), so a late entry gets the options open then.
 */
provide('formSize', ref('sm'))

const props = defineProps({
  show: { type: Boolean, required: true },
  form: { type: Object, required: true },
})
const emit = defineEmits(["close"])

const isModalOpen = computed({
  get: () => props.show,
  set(value) {
    if (!value) emit("close")
  }
})

// The value of a datetime-local input for a moment, in this browser's time zone
const localInputValue = (date) => {
  const local = new Date(date.getTime() - date.getTimezoneOffset() * 60000)
  return local.toISOString().slice(0, 16)
}
const submittedAt = ref('')
const earliest = ref('')
const latest = ref('')
// A date of the form's, or null
const formDate = (value) => {
  const date = value ? new Date(value) : null
  return date && Number.isFinite(date.getTime()) ? date : null
}
const moment = computed(() => {
  const date = submittedAt.value ? new Date(submittedAt.value) : null
  return date && Number.isFinite(date.getTime()) ? date : null
})

const formManager = props.form ? useFormManager(props.form, FormMode.EDIT) : null

watch(() => props.show, (shown, wasShown) => {
  if (shown) {
    // Not later than now, nor than the form's closing date; not before its opening date
    const opens = formDate(props.form?.opens_at)
    const closes = formDate(props.form?.closes_at)
    const now = new Date()
    earliest.value = opens ? localInputValue(opens) : ''
    latest.value = localInputValue(closes && closes < now ? closes : now)
    submittedAt.value = latest.value
    setLogicMoment(moment.value)
    nextTick(() => {
      formManager?.initialize({ skipPendingSubmission: true, skipUrlParams: true })
    })
  } else if (wasShown) {
    setLogicMoment(null)
  }
}, { immediate: true })

watch(moment, (value) => {
  if (props.show) setLogicMoment(value)
})

onBeforeUnmount(() => {
  if (props.show) setLogicMoment(null)
})

const { createSubmission } = useFormSubmissions()
const createSubmissionMutation = createSubmission()
const alert = useAlert()

const addSubmission = () => {
  if (!formManager) return
  // A date typed halfway would be saved empty: said like the server's errors instead.
  const fieldProblem = formManager.fieldProblemsError()
  if (fieldProblem) {
    alert.formValidationError(fieldProblem.data)
    return
  }
  createSubmissionMutation.mutateAsync({
    formId: props.form.id,
    data: {
      ...formManager.form.data(),
      submitted_at: moment.value ? moment.value.toISOString() : null,
    },
  }).then((res) => {
    alert.success(res.message)
    emit("close")
  }).catch((error) => {
    console.error(error)
    if (error?.data) {
      alert.formValidationError(error.data)
    }
  })
}
</script>

import { ref } from 'vue'

// How far the server's clock is ahead of this browser's, in milliseconds
let serverOffset = 0
// When this browser received each server time, as forms can be shown long after they were loaded
const receivedAt = new Map()
// Bumped to have logic that depends on the current time decided again
const tick = ref(0)
// The moment logic is decided at instead of the current time, while staff edit a submission
const logicMoment = ref(null)

/**
 * Note when a form's server_time arrived in this browser. Call it as the response arrives.
 * @param {string} serverTime - The server's current time, as an ISO 8601 string
 */
export function noteServerTime(serverTime) {
  if (!serverTime) return
  receivedAt.set(serverTime, Date.now())
  if (receivedAt.size > 20) receivedAt.delete(receivedAt.keys().next().value)
}

/**
 * Follow the server's clock, which decides time conditions when the form is submitted, rather than
 * this device's, which may be wrong.
 * @param {string} serverTime - The server's current time, as an ISO 8601 string. If noteServerTime was
 *   not called for it, e.g. for a form rendered on the server, it is taken as having just arrived.
 */
export function setServerTime(serverTime) {
  const time = Date.parse(serverTime)
  if (Number.isFinite(time)) serverOffset = time - (receivedAt.get(serverTime) ?? Date.now())
}

/**
 * The current time by the server's clock, or the moment set by setLogicMoment. Computed values that
 * call it are computed again each time refreshCurrentTime or setLogicMoment is called.
 */
export function currentTime() {
  void tick.value
  if (logicMoment.value) return new Date(logicMoment.value.getTime())
  return new Date(Date.now() + serverOffset)
}

/**
 * Decide the form's logic as at this moment instead of the current time, as the server does for
 * staff editing a submission: when it was made (UpdateFormSubmissionRequest::momentOf in the API).
 * @param {Date|null} moment - null to follow the current time again
 */
export function setLogicMoment(moment) {
  logicMoment.value = moment instanceof Date && Number.isFinite(moment.getTime()) ? moment : null
}

/**
 * The moment a submission was made, as the server decides its logic at when staff edit it: when it
 * was completed (the API sends UTC times as "YYYY-MM-DD HH:MM:SS"); null for a draft.
 */
export function submissionMoment(submission) {
  if (!submission || submission.status !== 'completed') return null
  const time = submission.completed_at || submission.created_at
  if (!time) return null
  const moment = new Date(String(time).replace(' ', 'T') + 'Z')
  return Number.isFinite(moment.getTime()) ? moment : null
}

export function refreshCurrentTime() {
  tick.value++
}

/**
 * The editor's side of places (FormOptionCapacity in the API): what takes places, and the preview's
 * "full" and places left worked out again as the team changes places, from the completed
 * submissions the form was loaded with ("taken").
 *
 * Takers of places: options of select and multi-select fields, and checkbox and number fields. A
 * date field without a time or an end date may have places per day, and shared places may be
 * counted per day of one.
 */

/** The form's shared places, in its settings. */
export function formPools(form) {
  const list = form?.settings?.capacity_pools
  return Array.isArray(list) ? list : []
}

/** Whether the date field can count places per day: one without a time or an end date. */
export function isDayField(field) {
  return field?.type === 'date' && field.date_range !== true && field.with_time !== true
}

/** The taker (option or field) without the shared places given, or without any. */
export function withoutPools(taker, id = null) {
  const updated = { ...taker }
  const kept = id === null ? [] : (updated.capacity_pools || []).filter(poolId => poolId !== id)
  delete updated.capacity_pools
  if (kept.length > 0) updated.capacity_pools = kept
  return updated
}

/**
 * The taker with "full" and its places left worked out again: the fewest of its own places left and
 * those of its shared places. Shared places counted per day are left to what the API served, as
 * they depend on the day chosen.
 */
export function recountTaker(taker, pools, showRemaining) {
  const updated = { ...taker }
  delete updated.full
  delete updated.remaining
  const left = []
  if (Number.isInteger(updated.capacity) && Number.isInteger(updated.taken)) {
    left.push(Math.max(0, updated.capacity - updated.taken))
  }
  for (const pool of pools) {
    if (updated.capacity_pools?.includes(pool.id) && Number.isInteger(pool.capacity) && !pool.per_date) {
      left.push(Math.max(0, pool.capacity - (Number.isInteger(pool.taken) ? pool.taken : 0)))
    }
  }
  if (left.length === 0) return updated
  updated.full = Math.min(...left) === 0
  if (showRemaining) updated.remaining = Math.min(...left)
  return updated
}

/** Put the keys of the updated copy on the field itself, which the editor holds. */
export function assignField(field, updated) {
  if (JSON.stringify(field) === JSON.stringify(updated)) return
  for (const key of Object.keys(field)) {
    if (!(key in updated)) delete field[key]
  }
  Object.assign(field, updated)
}

/**
 * Work out again every taker of the form, optionally taking the shared places given off them first
 * (when they are removed). Changes only what differs, so opening a field changes nothing.
 */
export function recountForm(form, removedPoolId = null) {
  const pools = formPools(form)
  for (const property of form?.properties || []) {
    if (!property) continue
    const list = property[property.type]?.options
    if (['select', 'multi_select'].includes(property.type) && Array.isArray(list)) {
      if (!list.some(option => option?.capacity_pools?.length > 0)) continue
      const updated = list.map((option) => {
        const kept = removedPoolId === null ? option : withoutPools(option, removedPoolId)
        return recountTaker(kept, pools, property.capacity_show_remaining)
      })
      if (JSON.stringify(updated) !== JSON.stringify(list)) {
        property[property.type] = { ...property[property.type], options: updated }
      }
    } else if (['checkbox', 'number'].includes(property.type) && property.capacity_pools?.length > 0) {
      const kept = removedPoolId === null ? property : withoutPools(property, removedPoolId)
      assignField(property, recountTaker(kept, pools, property.capacity_show_remaining))
    }
  }
}

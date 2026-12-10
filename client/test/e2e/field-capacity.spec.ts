import { expect, test, type Page } from "@playwright/test"
import { waitForAnonymousApiBudget } from "./api-budget"
import { createForm } from "./capacity-form"

test.setTimeout(120_000)

test.beforeEach(async ({ request }, testInfo) => {
  await waitForAnonymousApiBudget(request, testInfo)
})

const field = (page: Page, id: string) => page.getByTestId(`open-form-field-${id}`)
const submit = async (page: Page) => page.getByRole("button", { name: "Submit" }).click()

// The 20th and 21st of this month, as a date question answers them
const today = new Date()
const month = `${today.getFullYear()}-${String(today.getMonth() + 1).padStart(2, "0")}`
const day20 = `${month}-20`
const day21 = `${month}-21`

test("a checkbox with one place shows it, then is greyed out as Full", async ({ page, request }) => {
  const form = await createForm(request, [
    { id: "dinner", name: "Dinner", type: "checkbox", hidden: false, capacity: 1, capacity_show_remaining: true },
  ])
  await page.goto(`/forms/${form.slug}`)
  await expect(field(page, "dinner")).toContainText("Places left: 1")
  await page.getByLabel("Dinner").check()
  await submit(page)
  await expect(page.getByText("Thank you.")).toBeVisible()

  await page.goto(`/forms/${form.slug}`)
  await expect(field(page, "dinner")).toContainText("Full")
  await expect(page.getByLabel("Dinner")).toBeDisabled()
})

test("a number takes as many places as its answer, and one over the places left is told how many are", async ({ page, request }) => {
  const form = await createForm(request, [
    { id: "guests", name: "Guests", type: "number", hidden: false, capacity: 3, capacity_show_remaining: true },
  ])
  await page.goto(`/forms/${form.slug}`)
  await page.getByLabel("Guests").fill("2")
  await submit(page)
  await expect(page.getByText("Thank you.")).toBeVisible()

  await page.goto(`/forms/${form.slug}`)
  await expect(field(page, "guests")).toContainText("Places left: 1")
  await page.getByLabel("Guests").fill("2")
  await submit(page)
  await expect(field(page, "guests").getByText("Only 1 place(s) are left.")).toBeVisible()
  await page.getByLabel("Guests").fill("1")
  await submit(page)
  await expect(page.getByText("Thank you.")).toBeVisible()
})

test("a date with one place a day takes a full day away, which cannot be chosen in the calendar", async ({ page, request }) => {
  const form = await createForm(request, [{ id: "day", name: "Day", type: "date", hidden: false, capacity: 1 }])
  await page.goto(`/forms/${form.slug}?day=${day20}`)
  // Submitted before the page runs, the answer from the link would not be sent
  await page.waitForLoadState("networkidle")
  await submit(page)
  await expect(page.getByText("Thank you.")).toBeVisible()

  await page.goto(`/forms/${form.slug}?day=${day20}`)
  await field(page, "day").locator('[data-action="calendar"]').click()
  await expect(page.locator(`[data-value="${day20}"]`)).toHaveAttribute("data-unavailable", "")
  await expect(page.locator(`[data-value="${day21}"]`)).not.toHaveAttribute("data-unavailable")
})

test("shared places counted per day of a date are full only on the day they ran out", async ({ page, request }) => {
  const form = await createForm(request, [
    { id: "day", name: "Day", type: "date", hidden: false },
    {
      id: "boat", name: "Boat", type: "select", hidden: false, without_dropdown: true,
      select: { options: [{ id: "Paddle", name: "Paddle", capacity_pools: ["seats"] }, { id: "Watch", name: "Watch" }] },
    },
  ], { capacity_pools: [{ id: "seats", name: "Seats", capacity: 1, per_date: "day" }] })
  await page.goto(`/forms/${form.slug}?day=${day20}`)
  await page.waitForLoadState("networkidle")
  await page.getByRole("radio", { name: /^Paddle/ }).click()
  await submit(page)
  await expect(page.getByText("Thank you.")).toBeVisible()

  await page.goto(`/forms/${form.slug}?day=${day20}`)
  await expect(page.getByRole("radio", { name: /^Paddle/ })).toHaveAttribute("aria-disabled", "true")
  await page.goto(`/forms/${form.slug}?day=${day21}`)
  await expect(page.getByRole("radio", { name: /^Paddle/ })).not.toHaveAttribute("aria-disabled", "true")
})

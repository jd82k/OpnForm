import { expect, test, type APIRequestContext, type Page } from "@playwright/test"
import { waitForAnonymousApiBudget } from "./api-budget"

const API_BASE_URL = process.env.PLAYWRIGHT_API_BASE_URL || "http://127.0.0.1:8089"

function condition(field: string, value: string) {
  return {
    operatorIdentifier: "and",
    children: [{ identifier: field, value: { operator: "equals", property_meta: { id: field, type: "select" }, value } }],
  }
}

// A class field: Saturday has one place and shows it; Sunday has one place, and starts closed with
// a rule that opens it, which never opens it once it is full
const properties = [
  {
    id: "name", name: "Name", type: "text", hidden: false,
  },
  {
    id: "class", name: "Class", type: "select", hidden: false, required: true, without_dropdown: true,
    capacity_show_remaining: true,
    select: {
      options: [
        { id: "Saturday", name: "Saturday", capacity: 1 },
        { id: "Sunday", name: "Sunday", capacity: 1, default_state: "closed", logic: { conditions: { operatorIdentifier: "and", children: [{ identifier: "name", value: { operator: "is_not_empty", property_meta: { id: "name", type: "text" }, value: true } }] }, actions: ["open-option"] } },
        { id: "Monday", name: "Monday" },
      ],
    },
  },
]

// One boat seat shared by Early bird and Regular of a season field and by the taster evening of
// another field; Summer has no limit
const boatSettings = { capacity_pools: [{ id: "boat", name: "Boat seats", capacity: 1 }] }
const seasonProperties = [
  {
    id: "season", name: "Season", type: "select", hidden: false, required: false, without_dropdown: true,
    capacity_show_remaining: true,
    select: {
      options: [
        { id: "Early bird", name: "Early bird", capacity_pools: ["boat"] },
        { id: "Regular", name: "Regular", capacity_pools: ["boat"] },
        { id: "Summer", name: "Summer" },
      ],
    },
  },
  {
    id: "taster", name: "Taster", type: "select", hidden: false, required: false, without_dropdown: true,
    select: { options: [{ id: "One evening", name: "One evening", capacity_pools: ["boat"] }] },
  },
]

async function createForm(request: APIRequestContext, fields: object[] = properties, settings: object = {}) {
  const login = await request.post(`${API_BASE_URL}/login`, {
    data: { email: "e2e@example.test", password: "Abcd@1234", remember: false },
    headers: { Accept: "application/json" },
  })
  expect(login.ok()).toBeTruthy()
  const headers = { Accept: "application/json", Authorization: `Bearer ${(await login.json()).token}` }
  const workspaces = await request.get(`${API_BASE_URL}/open/workspaces`, { headers })
  const workspaceId = (await workspaces.json())[0].id

  const response = await request.post(`${API_BASE_URL}/open/forms`, {
    headers,
    data: {
      title: `Option capacity ${Date.now()}`,
      visibility: "public",
      workspace_id: workspaceId,
      properties: fields,
      language: "en",
      theme: "default",
      presentation_style: "classic",
      width: "centered",
      size: "md",
      border_radius: "small",
      dark_mode: "light",
      color: "#3B82F6",
      uppercase_labels: false,
      no_branding: false,
      transparent_background: false,
      submitted_text: "Thank you.",
      re_fill_button_text: "Fill Again",
      max_submissions_reached_text: "This form has reached the maximum number of submissions.",
      editable_submissions_button_text: "Edit submission",
      auto_save: false,
      captcha_provider: "recaptcha",
      seo_meta: {},
      settings,
      computed_variables: [],
    },
  })
  expect(response.ok(), await response.text()).toBeTruthy()
  return (await response.json()).form as { slug: string }
}

const classChoice = (page: Page, name: string) => page.getByRole("radio", { name: new RegExp(`^${name}`) })

test.setTimeout(120_000)

test.beforeEach(async ({ request }, testInfo) => {
  await waitForAnonymousApiBudget(request, testInfo)
})

test("an option shows its places left, then is greyed out as Full, and its rule cannot open it again", async ({ page, request }) => {
  const form = await createForm(request)
  await page.goto(`/forms/${form.slug}`)

  await expect(classChoice(page, "Saturday")).toContainText("Places left: 1")
  await page.getByLabel("Name").fill("Sam")
  await expect(classChoice(page, "Sunday")).not.toHaveAttribute("aria-disabled", "true")
  await classChoice(page, "Sunday").click()
  await page.getByRole("button", { name: "Submit" }).click()
  await expect(page.getByText("Thank you.")).toBeVisible()

  await page.goto(`/forms/${form.slug}`)
  await page.getByLabel("Name").fill("Alex")
  await expect(classChoice(page, "Sunday")).toHaveAttribute("aria-disabled", "true")
  await expect(classChoice(page, "Sunday")).toContainText("Full")
  await expect(classChoice(page, "Saturday")).toContainText("Places left: 1")
})

test("two respondents choosing the last place: the second is told it is gone, keeps the other answers and chooses again", async ({ browser, request }) => {
  const form = await createForm(request)
  const first = await (await browser.newContext()).newPage()
  const second = await (await browser.newContext()).newPage()
  for (const [page, name] of [[first, "First"], [second, "Second"]] as const) {
    await page.goto(`/forms/${form.slug}`)
    await page.getByLabel("Name").fill(name)
    await classChoice(page, "Saturday").click()
  }

  await first.getByRole("button", { name: "Submit" }).click()
  await expect(first.getByText("Thank you.")).toBeVisible()

  await second.getByRole("button", { name: "Submit" }).click()
  // Under the question; the error notification lists it too
  await expect(second.getByTestId("open-form-field-class").getByText("“Saturday” is no longer available.")).toBeVisible()
  await expect(second.getByLabel("Name")).toHaveValue("Second")

  await classChoice(second, "Monday").click()
  await second.getByRole("button", { name: "Submit" }).click()
  await expect(second.getByText("Thank you.")).toBeVisible()
})

test("options sharing places, in any question, are all greyed out as Full once one of them takes the last place", async ({ page, request }) => {
  const form = await createForm(request, seasonProperties, boatSettings)
  await page.goto(`/forms/${form.slug}`)

  await expect(classChoice(page, "Early bird")).toContainText("Places left: 1")
  await expect(classChoice(page, "Regular")).toContainText("Places left: 1")
  await classChoice(page, "Early bird").click()
  await page.getByRole("button", { name: "Submit" }).click()
  await expect(page.getByText("Thank you.")).toBeVisible()

  await page.goto(`/forms/${form.slug}`)
  for (const name of ["Early bird", "Regular", "One evening"]) {
    await expect(classChoice(page, name)).toHaveAttribute("aria-disabled", "true")
    await expect(classChoice(page, name)).toContainText("Full")
  }
  await expect(classChoice(page, "Summer")).not.toHaveAttribute("aria-disabled", "true")
})

import { expect, test, type APIRequestContext, type Page } from "@playwright/test"
import { waitForAnonymousApiBudget } from "./api-budget"

const API_BASE_URL = process.env.PLAYWRIGHT_API_BASE_URL || "http://127.0.0.1:8089"

function condition(field: string, value: string) {
  return {
    operatorIdentifier: "and",
    children: [{ identifier: field, value: { operator: "equals", property_meta: { id: field, type: "select" }, value } }],
  }
}

// A kit size asked for the full season, not for summer, except of members, whom a rule above keeps
// it shown and optional for
const properties = [
  {
    id: "program", name: "Program", type: "select", hidden: false, required: true, without_dropdown: true,
    select: { options: [{ id: "Full season", name: "Full season" }, { id: "Summer", name: "Summer" }] },
  },
  {
    id: "member", name: "Member", type: "select", hidden: false, without_dropdown: true,
    select: { options: [{ id: "Yes", name: "Yes" }, { id: "No", name: "No" }] },
  },
  {
    id: "kit", name: "Kit size", type: "text", hidden: false, required: false,
    logic: [
      { conditions: condition("member", "Yes"), actions: ["show-block", "make-it-optional"] },
      { conditions: condition("program", "Summer"), actions: ["hide-block"] },
      { conditions: condition("program", "Full season"), actions: ["require-answer"] },
    ],
  },
]

async function login(request: APIRequestContext) {
  const response = await request.post(`${API_BASE_URL}/login`, {
    data: { email: "e2e@example.test", password: "Abcd@1234", remember: false },
    headers: { Accept: "application/json" },
  })
  expect(response.ok()).toBeTruthy()
  return (await response.json()).token as string
}

async function createForm(request: APIRequestContext, token: string) {
  const headers = { Accept: "application/json", Authorization: `Bearer ${token}` }
  const workspaces = await request.get(`${API_BASE_URL}/open/workspaces`, { headers })
  const workspaceId = (await workspaces.json())[0].id

  const response = await request.post(`${API_BASE_URL}/open/forms`, {
    headers,
    data: {
      title: `Field rules ${Date.now()}`,
      visibility: "public",
      workspace_id: workspaceId,
      properties,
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
      settings: {},
      computed_variables: [],
    },
  })
  expect(response.ok(), await response.text()).toBeTruthy()
  return (await response.json()).form as { slug: string }
}

const radio = (page: Page, name: string, index: number) => page.getByRole("radiogroup").nth(index).getByRole("radio", { name, exact: true })
const kit = (page: Page) => page.getByRole("textbox", { name: /Kit size/ })

test.setTimeout(120_000)

test.beforeEach(async ({ request }, testInfo) => {
  await waitForAnonymousApiBudget(request, testInfo)
})

test("a field follows the first of its rules met, each setting on its own", async ({ page, request }) => {
  const form = await createForm(request, await login(request))
  await page.goto(`/forms/${form.slug}`)
  await expect(kit(page)).toBeVisible()

  // Summer hides it; a member is kept shown by the rule above
  await radio(page, "Summer", 0).click()
  await expect(kit(page)).toHaveCount(0)
  await radio(page, "Yes", 1).click()
  await expect(kit(page)).toBeVisible()

  // Full season requires it, except of a member
  await radio(page, "Full season", 0).click()
  await radio(page, "No", 1).click()
  await page.getByRole("button", { name: "Submit" }).click()
  await expect(page.getByText("The Kit size field is required.")).toBeVisible()

  await radio(page, "Yes", 1).click()
  await page.getByRole("button", { name: "Submit" }).click()
  await expect(page.getByText("Thank you.")).toBeVisible()
})

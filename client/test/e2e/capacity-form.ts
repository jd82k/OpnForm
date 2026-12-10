import { expect, type APIRequestContext } from "@playwright/test"

const API_BASE_URL = process.env.PLAYWRIGHT_API_BASE_URL || "http://127.0.0.1:8089"

/** A public form of the e2e user's workspace with the fields and settings given. */
export async function createForm(request: APIRequestContext, fields: object[], settings: object = {}) {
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

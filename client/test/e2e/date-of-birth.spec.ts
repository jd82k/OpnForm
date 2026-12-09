import { expect, test } from '@playwright/test'
import { waitForAnonymousApiBudget, waitForAuthenticatedApiBudget } from './api-budget'

const api = process.env.PLAYWRIGHT_API_BASE_URL || 'http://127.0.0.1:8089'

// Read in Vancouver, an answer given at midnight in UTC is the evening before.
test.use({ timezoneId: 'America/Vancouver' })

test('a date of birth shows the day it was entered on, another date the day where it is read', async ({ page, request }, testInfo) => {
  test.setTimeout(120_000)
  await waitForAnonymousApiBudget(request, testInfo)
  const login = await request.post(`${api}/login`, { data: {
    email: 'e2e@example.test', password: 'Abcd@1234', remember: false,
  } })
  expect(login.ok(), await login.text()).toBeTruthy()
  const token = (await login.json()).token
  const headers = { Authorization: `Bearer ${token}`, Accept: 'application/json' }
  await waitForAuthenticatedApiBudget(request, testInfo, headers)
  const workspaces = await request.get(`${api}/open/workspaces`, { headers })
  const created = await request.post(`${api}/open/forms`, { headers, data: {
    title: `Date of birth ${Date.now()}`,
    visibility: 'public',
    workspace_id: (await workspaces.json())[0].id,
    properties: [
      { id: 'born', name: 'Born', type: 'date', date_format: 'yyyy-MM-dd', date_of_birth: true },
      { id: 'starts', name: 'Starts', type: 'date', date_format: 'yyyy-MM-dd' },
    ],
    language: 'en',
    theme: 'default',
    presentation_style: 'classic',
    width: 'centered',
    size: 'md',
    border_radius: 'small',
    dark_mode: 'light',
    color: '#3B82F6',
    uppercase_labels: false,
    no_branding: false,
    transparent_background: false,
    submitted_text: 'Thank you.',
    re_fill_button_text: 'Fill Again',
    max_submissions_reached_text: 'This form has reached the maximum number of submissions.',
    editable_submissions_button_text: 'Edit submission',
    auto_save: false,
    seo_meta: {},
    settings: {},
    computed_variables: [],
  } })
  expect(created.ok(), await created.text()).toBeTruthy()
  const form = (await created.json()).form as { slug: string }
  const answered = await request.post(`${api}/forms/${form.slug}/answer`, { data: {
    born: '1999-04-28T00:00:00+00:00', starts: '1999-04-28T00:00:00+00:00',
  } })
  expect(answered.ok(), await answered.text()).toBeTruthy()

  await page.context().addCookies([{ name: 'opnform_token', value: token, url: testInfo.project.use.baseURL as string }])
  await page.goto(`/forms/${form.slug}/show/submissions`)
  await expect(page.getByTestId('form-submissions-page')).toBeVisible()
  await expect(page.getByText('1999-04-28', { exact: true })).toHaveCount(1)
  await expect(page.getByText('1999-04-27', { exact: true })).toHaveCount(1)

  // The switch is in the question's Date Options, and goes once the question asks for a time.
  await page.goto(`/forms/${form.slug}/edit`)
  // A click before hydration opens nothing, so retry until the settings show.
  await expect(async () => {
    await page.locator('.field-settings-button').first().click()
    await expect(page.getByText('Date Options', { exact: true })).toBeVisible({ timeout: 1_000 })
  }).toPass()
  await expect(page.getByText('Date of birth', { exact: true })).toBeVisible()
  await expect(page.getByText('Shows the same day everywhere, whatever the time zone')).toBeVisible()
  await page.getByText('Include time', { exact: true }).click()
  await expect(page.getByText('Date of birth', { exact: true })).toBeHidden()
})

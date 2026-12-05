# OpnForm/OpnForm v2.8.7, patched

This branch is the official release [v2.8.7](https://github.com/OpnForm/OpnForm/releases/tag/v2.8.7) with the fixes below, which the release does not have yet.
It is rebuilt every day from the latest release, so it is force-pushed; each fix also has a branch of its own.

## Fixes

- [The phone input's country list gives 21 countries of the +1 region a dial code with an area code, and Cayman Islands +345, so their numbers are corrupted](https://github.com/OpnForm/OpnForm/pull/1451) (branch `fix/phone-input-nanp-dial-code` at 820fe00f0c80)
- [A phone field without a placeholder gives no hint of how a number is written in the selected country](https://github.com/OpnForm/OpnForm/pull/1460) (branch `feat/phone-example-placeholder` at c5c87bf95a83)
- [An embedded form's frame never gets shorter](https://github.com/OpnForm/OpnForm/pull/1452) (branch `fix/embedded-form-shrink` at 469c6b8ccf5d)
- [Opening the captcha sets an embedded form's frame to 500 pixels, closing it to 0](https://github.com/OpnForm/OpnForm/pull/1453) (branch `fix/captcha-frame-height` at 8a2ac19bf10e)
- [In an embedded form the hCaptcha challenge opens in the middle of the form, far from its checkbox](https://github.com/OpnForm/OpnForm/pull/1454) (branch `fix/hcaptcha-challenge-in-frame` at 8517c846564d)
- [A failed submission shows the request ("[POST] ...: 429") instead of a message](https://github.com/OpnForm/OpnForm/pull/1455) (branch `fix/submit-error-message` at a072042f4d66)
- [The submissions table shows Created at in UTC, so an evening submission in the Americas shows the next day](https://github.com/OpnForm/OpnForm/pull/1456) (branch `fix/submission-created-at-utc` at 5abdfd61745c)
- [The rich text toolbar hides formats the editor keeps (pasted colors, headings 3 to 6), so they cannot be seen or removed](https://github.com/OpnForm/OpnForm/pull/1457) (branch `fork/rich-text-toolbar-v2.8.7` at c0abd5e6059a)
- [No way to edit a rich text's HTML, to paste markup from elsewhere](https://github.com/OpnForm/OpnForm/pull/1458) (branch `fork/rich-text-html-source-v2.8.7` at 1af4568821e4)
- [A date field offers only two display formats, and emails show a month-first date with slashes](https://github.com/OpnForm/OpnForm/pull/1459) (branch `feat/custom-date-format` at aeb04869fcaa)
- [The server takes answers beyond a field's character limit, rating, scale or slider range, single file or left-out phone countries](https://github.com/OpnForm/OpnForm/pull/1465) (branch `fix/enforce-field-limits` at cd0126cd1f5e)
- [A partial submission is saved without any check, whatever its values](https://github.com/OpnForm/OpnForm/pull/1466) (branch `fix/validate-partial-submissions` at 8ee0bf2aab17)
- [Any data or uploaded file is saved as a signature](https://github.com/OpnForm/OpnForm/pull/1467) (branch `fix/signature-files` at 61578e96caf9)
- [A respondent can choose the UUID or auto-increment ID of their own submission](https://github.com/OpnForm/OpnForm/pull/1468) (branch `fix/generated-ids` at e707edb74af1)
- [A partial submission finished later keeps only the moment it was started, not when it was submitted](https://github.com/OpnForm/OpnForm/pull/1469) (branch `feat/submission-completed-at` at 276358140f11)
- [Updating a submission through the API changes only the answers sent, as the API reference says, instead of failing on required fields or clearing the rest](https://github.com/OpnForm/OpnForm/pull/1470) (branch `fix/partial-submission-update` at 0702c9ac300a)
- [Editing a submission as the form's team no longer resends notifications or adds another Google Sheets row](https://github.com/OpnForm/OpnForm/pull/1471) (branch `fix/team-edits-skip-integrations` at 239c6845f7dd)
- [Internal fields: only the form's team fills them in, from the submissions table or the API; respondents never see or set them](https://github.com/OpnForm/OpnForm/pull/1472) (branch `fork/internal-fields-v2.8.7` at 8b49f3aae5de)
- [A submission keeps the answers to fields hidden by logic, which are neither validated nor shown in notifications](https://github.com/OpnForm/OpnForm/pull/1473) (branch `fix/hidden-field-answers` at 450cd9a7eb57)
- [The editor preview's Re-start does not bring the form back after a test submission](https://github.com/OpnForm/OpnForm/pull/1478) (branch `fix/preview-restart` at e967ebab4239)
- [Radio buttons and checkboxes cannot have an Other choice where the respondent types their own answer](https://github.com/OpnForm/OpnForm/pull/1479) (branch `fork/select-other-option-v2.8.7` at 5a2a84c71c3a)
- [No captcha that runs on one's own server, only Google's reCAPTCHA and hCaptcha's service](https://github.com/jd82k/OpnForm/tree/feat/cap-captcha) (branch `feat/cap-captcha` at d9003932eda3)
- [Saving an existing form leaves the editor for the share page, so one cannot save and go on editing](https://github.com/jd82k/OpnForm/tree/feat/stay-in-editor-after-save) (branch `feat/stay-in-editor-after-save` at 8b96b403aeee)

## Docker images

For linux/amd64 and linux/arm64, tagged `latest` and `2.8.7-patched`:

- `ghcr.io/jd82k/opnform-api`
- `ghcr.io/jd82k/opnform-client`

Use them as the official images; see the official documentation for everything else.

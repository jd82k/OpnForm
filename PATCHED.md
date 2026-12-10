# OpnForm/OpnForm main (2.8.8-main.3d0c979c), patched

This branch is the official development version, [main at 3d0c979c](https://github.com/OpnForm/OpnForm/commit/3d0c979c) (after the release [v2.8.8](https://github.com/OpnForm/OpnForm/releases/tag/v2.8.8)), with the fixes below, which upstream does not have yet.
It is rebuilt every day from upstream's main, so it is force-pushed; each fix also has a branch of its own.

## Fixes

- [The phone input's country list gives 21 countries of the +1 region a dial code with an area code, and Cayman Islands +345, so their numbers are corrupted](https://github.com/OpnForm/OpnForm/pull/1451) (branch `fix/phone-input-nanp-dial-code` at 820fe00f0c80)
- [A phone field without a placeholder gives no hint of how a number is written in the selected country](https://github.com/OpnForm/OpnForm/pull/1460) (branch `feat/phone-example-placeholder` at c5c87bf95a83)
- [An embedded form's frame never gets shorter](https://github.com/OpnForm/OpnForm/pull/1452) (branch `fix/embedded-form-shrink` at 469c6b8ccf5d)
- [Opening the captcha sets an embedded form's frame to 500 pixels, closing it to 0](https://github.com/OpnForm/OpnForm/pull/1453) (branch `fix/captcha-frame-height` at 8a2ac19bf10e)
- [In an embedded form the hCaptcha challenge opens in the middle of the form, far from its checkbox](https://github.com/OpnForm/OpnForm/pull/1454) (branch `fix/hcaptcha-challenge-in-frame` at 8517c846564d)
- [A failed submission shows the request ("[POST] ...: 429") instead of a message](https://github.com/OpnForm/OpnForm/pull/1455) (branch `fix/submit-error-message` at a072042f4d66)
- [The submissions table shows Created at in UTC, so an evening submission in the Americas shows the next day](https://github.com/OpnForm/OpnForm/pull/1456) (branch `fix/submission-created-at-utc` at 5abdfd61745c)
- [The rich text toolbar hides formats the editor keeps (pasted colors, headings 3 to 6), so they cannot be seen or removed](https://github.com/OpnForm/OpnForm/pull/1457) (branch `feat/rich-text-toolbar` at b72678ba0547)
- [No way to edit a rich text's HTML, to paste markup from elsewhere](https://github.com/OpnForm/OpnForm/pull/1458) (branch `feat/rich-text-html-source` at a4d1b821961e)
- [A date field offers only two display formats, and emails show a month-first date with slashes](https://github.com/OpnForm/OpnForm/pull/1459) (branch `feat/custom-date-format` at aeb04869fcaa)
- [The server takes answers beyond a field's character limit, rating, scale or slider range, single file or left-out phone countries](https://github.com/OpnForm/OpnForm/pull/1465) (branch `fork/enforce-field-limits` at 2d8a2f3a8a8e)
- [A partial submission is saved without any check, whatever its values](https://github.com/OpnForm/OpnForm/pull/1466) (branch `fix/validate-partial-submissions` at 03a79cdca0fc)
- [Any data or uploaded file is saved as a signature](https://github.com/OpnForm/OpnForm/pull/1467) (branch `fix/signature-files` at 8d2036c91143)
- [A respondent can choose the UUID or auto-increment ID of their own submission](https://github.com/OpnForm/OpnForm/pull/1468) (branch `fork/generated-ids` at e707edb74af1)
- [A partial submission finished later keeps only the moment it was started, not when it was submitted](https://github.com/OpnForm/OpnForm/pull/1469) (branch `feat/submission-completed-at` at 767672f9c301)
- [Updating a submission through the API changes only the answers sent, as the API reference says, instead of failing on required fields or clearing the rest](https://github.com/OpnForm/OpnForm/pull/1470) (branch `fix/partial-submission-update` at 794e9f8f8efc)
- [Editing a submission as the form's team no longer resends notifications or adds another Google Sheets row](https://github.com/OpnForm/OpnForm/pull/1471) (branch `fix/team-edits-skip-integrations` at 3b9a4e5922a4)
- [Internal fields: only the form's team fills them in, from the submissions table or the API; respondents never see or set them](https://github.com/OpnForm/OpnForm/pull/1472) (branch `feat/internal-fields` at 282e52c27268)
- [A submission keeps the answers to fields hidden by logic, which are not shown in notifications, and other fields' logic, validation and mentions still count them](https://github.com/OpnForm/OpnForm/pull/1473) (branch `fix/hidden-field-answers` at 0f3c586d7fde)
- [The editor preview's Re-start does not bring the form back after a test submission](https://github.com/OpnForm/OpnForm/pull/1478) (branch `fix/preview-restart` at 4c28abdb74bc)
- [Radio buttons and checkboxes cannot have an Other choice where the respondent types their own answer](https://github.com/OpnForm/OpnForm/pull/1479) (branch `feat/select-other-option` at c8a3bdba8ed4)
- [Two 2FA windows stack on password login](https://github.com/OpnForm/OpnForm/pull/1449) (branch `fix/2fa-double-modal` at 5caa408b4379)
- [No captcha that runs on one's own server, only Google's reCAPTCHA and hCaptcha's service](https://github.com/OpnForm/OpnForm/pull/1480) (branch `feat/cap-captcha` at 98d3fa0605d7)
- [Saving an existing form leaves the editor for the share page, so one cannot save and go on editing](https://github.com/OpnForm/OpnForm/pull/1481) (branch `feat/stay-in-editor-after-save` at 5ffe47444f4b)
- [A form that cannot be shown, such as a draft, redirects with a 302, not a 301 browsers keep after it is published](https://github.com/OpnForm/OpnForm/pull/1482) (branch `fix/missing-form-temporary-redirect` at 8319d1dbea7a)
- [Opening a field's settings, without changing anything, marks the form as having unsaved changes](https://github.com/OpnForm/OpnForm/pull/1483) (branch `fork/editor-tabs-unsaved` at 43901078bbf7)
- [Logic conditions cannot depend on the current date and time, e.g. to stop offering an early-bird option at a set time](https://github.com/OpnForm/OpnForm/pull/1484) (branch `fork/time-conditions` at 0266dd8ab7b6)
- [Checkboxes cannot have an exclusive option such as "None of the above", which unticks the other answers](https://github.com/OpnForm/OpnForm/pull/1485) (branch `feat/exclusive-option` at 3f85fd74858b)
- [Options of a select field cannot close or hide by logic, so an option that is full or past its date stays open](https://github.com/jd82k/OpnForm/tree/feat/option-logic) (branch `fork/option-logic` at 812a5e1d230e)
- [Unlock the licensed self-hosted features, all but single sign-on, when no license key is stored](https://github.com/jd82k/OpnForm/tree/feat/self-hosted-unlock) (branch `feat/self-hosted-unlock` at 9a384bcf0520)
- [The client ranks the self-hosted tier as free, so a licensed instance shows Slack and Discord as locked](https://github.com/OpnForm/OpnForm/pull/1488) (branch `fix/client-self-hosted-tier` at bba3db76908a)
- [No way to learn, for every form, that a submission was completed, edited or deleted, without adding a webhook to each form, and deletions are never announced](https://github.com/jd82k/OpnForm/tree/feat/submission-webhook) (branch `feat/submission-webhook` at 749e2541d38b)
- [A deleted submission leaves no trace, so a service keeping a copy cannot tell it was deleted](https://github.com/jd82k/OpnForm/tree/feat/submission-deletion-log) (branch `feat/submission-deletion-log` at d07e31629082)
- [No way to read only the submissions that changed since last time, deletions included, to keep a copy in sync](https://github.com/jd82k/OpnForm/tree/feat/submission-changes) (branch `feat/submission-changes` at d1c44c686686)
- [Respondents submitting the last places of a form with a submission limit at the same time are all accepted, going over the limit](https://github.com/OpnForm/OpnForm/pull/1497) (branch `fix/max-submissions-race` at 961c55b76277)
- [Options of a select field can have a number of places, after which they are closed or hidden whatever their logic says](https://github.com/jd82k/OpnForm/tree/feat/option-capacity) (branch `fork/option-capacity` at 586591cb5707)
- [Staff editing a submission follow the form's logic as at the moment it was made, and may go over an option's capacity](https://github.com/jd82k/OpnForm/tree/feat/staff-follow-logic) (branch `feat/staff-follow-logic` at ff23a29699fc)
- [An option has one logic rule, so it cannot open at one moment and close at another, or stay open for some respondents](https://github.com/jd82k/OpnForm/tree/feat/option-rules) (branch `feat/option-rules` at 8c6ad3d6f0ad)
- [The form's team adds a submission for someone from the submissions table, as at the moment they give](https://github.com/jd82k/OpnForm/tree/feat/staff-add-submission) (branch `feat/staff-add-submission` at e61d1aff746e)
- [Add Block puts the block after the selected one, or at the end of the page shown (not at the top of the next page); a block moved in the list of blocks is the one selected, and its page is shown](https://github.com/OpnForm/OpnForm/pull/1498) (branch `fix/editor-block-position` at 0dbce42be598)
- [The date question can only be filled in a calendar, which freezes on some iPhones, and a time can only show as 13:00 or 1:00 PM](https://github.com/jd82k/OpnForm/tree/feat/typed-date-input) (branch `feat/typed-date-input` at d6bd15063e97)
- [Fields that show and hide animate by their own height, and an embedded frame follows the form every frame](https://github.com/OpnForm/OpnForm/pull/1499) (branch `fix/height-transition` at f94942679e39)
- [Updating a submission rejects, or through the API silently drops, a stored file whose name had no Latin letters or holds letters that become two (such as ß), as its stored name is made again from itself](https://github.com/jd82k/OpnForm/tree/fix/keep-stored-file-answers) (branch `fix/keep-stored-file-answers` at d582cb7434fd)
- [A file taken out of a submission's answers (a cleared upload question, a replaced file) stays stored, and downloadable from earlier versions, until the whole submission is deleted](https://github.com/jd82k/OpnForm/tree/feat/delete-removed-submission-files) (branch `feat/delete-removed-submission-files` at 1dd9e6f8ee37)
- [Opening a submission again for editing showed, and saved back, the answers of its previous opening or of an outdated table row instead of the stored ones](https://github.com/OpnForm/OpnForm/pull/1501) (branch `fork/edit-submission-latest-answers` at 296eb3d98dcf)
- [Date questions get age conditions (Age Equals, Age Greater Than Or Equal To, ...) in logic and validation, counted to the day in the answer's time zone](https://github.com/jd82k/OpnForm/tree/feat/age-conditions) (branch `feat/age-conditions` at 8f22221249c6)
- [A public form checks an answer with the server when the respondent leaves its field or completes a typed date, and again as they change an answer with an error](https://github.com/jd82k/OpnForm/tree/feat/validate-on-blur) (branch `feat/validate-on-blur` at 3b3b5ebbc561)
- [Opening the settings of a field with help text moved the focus into the help text editor, so the editor's shortcuts (delete field, undo) did nothing until the user clicked elsewhere; a rich text answer with a default value took the focus on page load](https://github.com/OpnForm/OpnForm/pull/1507) (branch `fix/rich-text-steals-focus` at 41df299898ff)
- [A field has one logic rule, so it cannot be shown for some respondents and hidden for others by conditions that differ](https://github.com/jd82k/OpnForm/tree/feat/field-rules) (branch `feat/field-rules` at 38efeb2abcf5)
- [Edit submission shows an empty window once the form is closed or has reached its submission limit](https://github.com/jd82k/OpnForm/tree/fix/edit-closed-form) (branch `fix/edit-closed-form` at 7cec00c957bd)
- [A form has a closing date but no opening date; a submission the team adds is checked against neither](https://github.com/jd82k/OpnForm/tree/feat/form-opening-date) (branch `feat/form-opening-date` at c55af9087fb9)
- [A long workspace name pushes the user menu (and Logout) out of the sidebar; a long form title pushes the phone menu button off screen](https://github.com/OpnForm/OpnForm/pull/1508) (branch `fix/sidebar-long-names` at 36e13f1814d8)
- [A date question can be a date of birth, whose answers show the day they were entered on wherever they are read](https://github.com/jd82k/OpnForm/tree/feat/date-of-birth) (branch `feat/date-of-birth` at 709785aff3d6)
- [Only options of select questions take places: a checkbox or number question cannot, a date question cannot have places per day, and shared places cannot be counted per day](https://github.com/jd82k/OpnForm/tree/fork/field-capacity) (branch `fork/field-capacity` at c6a49de05fc2)
- [The editor shows unsaved changes when nothing changed: a switch turned on and off again, shared places added and removed again, a select with places opened; and radio buttons turned on and off again leave the focused selector off](https://github.com/jd82k/OpnForm/tree/fork/editor-unsaved-compare) (branch `fork/editor-unsaved-compare` at 86f66fab04ce)
- [Clicking a checkbox or switch's help text does nothing, though clicking its name toggles it](https://github.com/OpnForm/OpnForm/pull/1516) (branch `fix/checkbox-help-toggles` at b9702a18ad58)
- [The public form bundle budget is 450 KiB gzip instead of 425, as this fork's features add to the public form](https://github.com/jd82k/OpnForm/tree/feat/public-form-bundle-budget) (branch `feat/public-form-bundle-budget` at dfeff162c3a9)

## Docker images

For linux/amd64 and linux/arm64, tagged `latest` and `2.8.8-main.3d0c979c-patched`:

- `ghcr.io/jd82k/opnform-api`
- `ghcr.io/jd82k/opnform-client`

Use them as the official images; see the official documentation for everything else.

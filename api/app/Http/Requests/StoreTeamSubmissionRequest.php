<?php

namespace App\Http\Requests;

use App\Models\Forms\FormSubmission;
use Carbon\Carbon;
use DateTimeInterface;

/**
 * A submission the form's team adds for someone, such as one sent on paper or by email. It is
 * checked like a respondent's, with the form's logic decided as at the moment it was made
 * (submitted_at, now if not given, never later than now), so that a late entry gets the options
 * open on that day. The team fills in internal fields too, may go over the submission limit and
 * an option's capacity (StoreFormSubmissionJob), and adds one to a closed form. No captcha is
 * asked for: it comes from a signed-in member of the form's team.
 */
class StoreTeamSubmissionRequest extends AnswerFormRequest
{
    /** The captcha responses a respondent sends, which the team does not. */
    private const CAPTCHAS = ['g-recaptcha-response', 'h-captcha-response', 'cap-token'];

    public function authorize(): bool
    {
        return $this->user()?->can('create', [FormSubmission::class, $this->form]) ?? false;
    }

    protected function prepareForValidation()
    {
        // Always a whole new submission
        $this->getInputSource()->remove('is_partial');
        $this->getInputSource()->remove('submission_id');
        parent::prepareForValidation();
    }

    public function rules()
    {
        $rules = array_diff_key(parent::rules(), array_flip(self::CAPTCHAS));
        $rules['submitted_at'] = ['nullable', 'date', 'before_or_equal:now'];

        return $rules;
    }

    public function messages()
    {
        return array_merge(parent::messages(), [
            'submitted_at.before_or_equal' => 'The date it was submitted cannot be later than now.',
        ]);
    }

    /** When it was made, as staff gave it; null for now, or when it is not a date. */
    public function submittedAt(): ?Carbon
    {
        $value = $this->input('submitted_at');
        if (!is_string($value) || $value === '') {
            return null;
        }
        try {
            return Carbon::parse($value)->utc();
        } catch (\Throwable) {
            return null;
        }
    }

    protected function logicMoment(): ?DateTimeInterface
    {
        return $this->submittedAt();
    }
}

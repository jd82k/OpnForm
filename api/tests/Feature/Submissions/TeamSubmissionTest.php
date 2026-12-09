<?php

use App\Events\Forms\FormSubmitted;
use App\Models\Forms\FormSubmission;
use Illuminate\Support\Facades\Event;
use Carbon\Carbon;

afterEach(function () {
    Carbon::setTestNow();
});

function teamForm($test, array $fields, array $settings = [])
{
    $user = $test->actingAsUser();
    $workspace = $test->createUserWorkspace($user);
    $form = $test->createForm($user, $workspace, $settings);
    $form->properties = $fields;
    $form->save();

    return $form;
}

function earlyBirdFee(): array
{
    return [
        'id' => 'fee', 'name' => 'Fee', 'type' => 'select', 'required' => true,
        'select' => ['options' => [
            ['id' => 'early', 'name' => 'Early bird', 'logic' => [
                'conditions' => ['operatorIdentifier' => 'and', 'children' => [[
                    'identifier' => 'current_date_time',
                    'value' => [
                        'operator' => 'on_or_after',
                        'property_meta' => ['id' => 'current_date_time', 'type' => 'current_date_time'],
                        'value' => '2026-03-01T00:00:00-08:00',
                    ],
                ]]],
                'actions' => ['close-option'],
            ]],
            ['id' => 'regular', 'name' => 'Regular'],
        ]],
    ];
}

function totalField(): array
{
    return ['id' => 'total', 'name' => 'Total', 'type' => 'number', 'internal' => true];
}

it('lets the team add a submission made on an earlier day, with its internal fields, as the form was then', function () {
    $form = teamForm($this, [earlyBirdFee(), totalField()]);
    Carbon::setTestNow(Carbon::parse('2026-04-01T12:00:00Z'));

    $this->postJson(route('open.forms.submissions.store', $form), [
        'fee' => 'Early bird',
        'total' => 380,
        'submitted_at' => '2026-02-20T09:30:00-08:00',
    ])->assertOk()->assertJsonPath('data.data.fee', 'Early bird');

    $submission = $form->submissions()->sole();
    expect($submission->status)->toBe(FormSubmission::STATUS_COMPLETED)
        ->and($submission->data)->toMatchArray(['fee' => 'Early bird', 'total' => 380])
        ->and($submission->completed_at->toIso8601ZuluString())->toBe('2026-02-20T17:30:00Z')
        ->and($submission->created_at->toIso8601ZuluString())->toBe('2026-04-01T12:00:00Z');
});

it('holds a submission the team adds to the form\'s logic as at the day given, now if none', function () {
    $form = teamForm($this, [earlyBirdFee()]);
    Carbon::setTestNow(Carbon::parse('2026-04-01T12:00:00Z'));

    $this->postJson(route('open.forms.submissions.store', $form), ['fee' => 'Early bird', 'submitted_at' => '2026-03-02'])
        ->assertStatus(422)->assertJsonValidationErrors(['fee' => 'This option is no longer available.']);
    $this->postJson(route('open.forms.submissions.store', $form), ['fee' => 'Early bird'])
        ->assertStatus(422)->assertJsonValidationErrors('fee');
    $this->postJson(route('open.forms.submissions.store', $form), [])
        ->assertStatus(422)->assertJsonValidationErrors('fee');

    $this->postJson(route('open.forms.submissions.store', $form), ['fee' => 'Regular'])->assertOk();
    expect($form->submissions()->sole()->completed_at->toIso8601ZuluString())->toBe('2026-04-01T12:00:00Z');
});

it('refuses a day later than now', function () {
    $form = teamForm($this, [earlyBirdFee()]);
    Carbon::setTestNow(Carbon::parse('2026-04-01T12:00:00Z'));

    $this->postJson(route('open.forms.submissions.store', $form), ['fee' => 'Regular', 'submitted_at' => '2026-04-01T12:05:00Z'])
        ->assertStatus(422)->assertJsonValidationErrors(['submitted_at' => 'The date it was submitted cannot be later than now.']);
    expect($form->submissions()->count())->toBe(0);
});

it('lets the team add to a closed or full form one made while it was open, without a captcha', function () {
    $form = teamForm($this, [earlyBirdFee()], [
        'closes_at' => now()->subDay()->toDateTimeString(),
        'max_submissions_count' => 1,
        'use_captcha' => true,
        'captcha_provider' => 'hcaptcha',
    ]);
    $first = new FormSubmission(['data' => ['fee' => 'Regular'], 'status' => FormSubmission::STATUS_COMPLETED]);
    $first->form_id = $form->id;
    $first->save();

    $this->postJson(route('open.forms.submissions.store', $form), [
        'fee' => 'Regular',
        'submitted_at' => now()->subDays(2)->toIso8601String(),
    ])->assertOk();
    expect($form->submissions()->count())->toBe(2);
});

it('lets the team add to a form closed by hand', function () {
    $form = teamForm($this, [earlyBirdFee()], ['visibility' => 'closed']);

    $this->postJson(route('open.forms.submissions.store', $form), ['fee' => 'Regular'])->assertOk();
    expect($form->submissions()->count())->toBe(1);
});

it('does not let the team add one made after the form\'s closing date', function () {
    $form = teamForm($this, [earlyBirdFee()], ['closes_at' => now()->subDay()->toDateTimeString()]);

    $this->postJson(route('open.forms.submissions.store', $form), ['fee' => 'Regular'])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['submitted_at' => 'after the form\'s closing date']);
    $this->postJson(route('open.forms.submissions.store', $form), [
        'fee' => 'Regular',
        'submitted_at' => now()->subHours(2)->toIso8601String(),
    ])->assertStatus(422);
    expect($form->submissions()->count())->toBe(0);
});

it('does not let the team add one made before the form\'s opening date', function () {
    $form = teamForm($this, [earlyBirdFee()], ['opens_at' => '2026-03-01T08:00:00Z']);
    Carbon::setTestNow(Carbon::parse('2026-04-01T12:00:00Z'));

    $this->postJson(route('open.forms.submissions.store', $form), [
        'fee' => 'Regular',
        'submitted_at' => '2026-03-01T07:59:00Z',
    ])->assertStatus(422)
        ->assertJsonValidationErrors(['submitted_at' => 'before the form\'s opening date']);
    expect($form->submissions()->count())->toBe(0);

    $this->postJson(route('open.forms.submissions.store', $form), [
        'fee' => 'Regular',
        'submitted_at' => '2026-03-01T08:00:00Z',
    ])->assertOk();
    expect($form->submissions()->count())->toBe(1);
});

it('lets the team edit a submission whatever the form\'s dates are now', function () {
    $form = teamForm($this, [earlyBirdFee()]);
    $submission = new FormSubmission(['data' => ['fee' => 'Regular'], 'status' => FormSubmission::STATUS_COMPLETED]);
    $submission->form_id = $form->id;
    $submission->save();
    $form->update(['opens_at' => now()->addMonth()->toDateTimeString()]);

    $this->putJson(route('open.forms.submissions.update', ['form' => $form, 'submission_id' => $submission->id]), ['fee' => 'Regular'])
        ->assertSuccessful();

    $form->update(['opens_at' => null, 'closes_at' => now()->subDay()->toDateTimeString()]);
    $this->putJson(route('open.forms.submissions.update', ['form' => $form, 'submission_id' => $submission->id]), ['fee' => 'Regular'])
        ->assertSuccessful();
});

it('does not let someone outside the form\'s team add a submission', function () {
    $form = teamForm($this, [earlyBirdFee()]);
    $this->actingAs($this->createUser());

    $this->postJson(route('open.forms.submissions.store', $form), ['fee' => 'Regular'])->assertForbidden();
    expect($form->submissions()->count())->toBe(0);
});

it('runs the integrations as at the moment the team gives', function () {
    Event::fake([FormSubmitted::class]);
    $form = teamForm($this, [earlyBirdFee()]);
    Carbon::setTestNow(Carbon::parse('2026-04-01T12:00:00Z'));

    $this->postJson(route('open.forms.submissions.store', $form), [
        'fee' => 'Early bird',
        'submitted_at' => '2026-02-20T09:30:00-08:00',
    ])->assertOk();

    Event::assertDispatched(FormSubmitted::class, fn (FormSubmitted $event) => $event->submissionTime()->toIso8601ZuluString() === '2026-02-20T17:30:00Z');
});

it('adds a new submission even when it matches one on the form\'s matching fields', function () {
    $user = $this->actingAsBusinessUser();
    $workspace = $this->createUserWorkspace($user);
    $form = $this->createForm($user, $workspace, [
        'properties' => [['id' => 'email', 'name' => 'Email', 'type' => 'email'], totalField()],
        'database_fields_update' => ['email'],
    ]);
    $first = new FormSubmission(['data' => ['email' => 'parent@example.test', 'total' => 380], 'status' => 'completed']);
    $first->form_id = $form->id;
    $first->save();

    $this->postJson(route('open.forms.submissions.store', $form), ['email' => 'parent@example.test'])->assertOk();

    expect($form->submissions()->count())->toBe(2)
        ->and($first->fresh()->data)->toMatchArray(['total' => 380]);
});

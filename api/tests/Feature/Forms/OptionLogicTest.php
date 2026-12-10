<?php

use App\Models\Forms\FormSubmission;
use Carbon\Carbon;

afterEach(function () {
    Carbon::setTestNow();
});

function optionCondition(string $field, string $type, string $operator, mixed $value): array
{
    return ['operatorIdentifier' => 'and', 'children' => [[
        'identifier' => $field,
        'value' => ['operator' => $operator, 'property_meta' => ['id' => $field, 'type' => $type], 'value' => $value],
    ]]];
}

function formWithOptionLogic($test, array $fields)
{
    $user = $test->actingAsUser();
    $workspace = $test->createUserWorkspace($user);
    $form = $test->createForm($user, $workspace);
    $form->properties = array_merge($form->properties, $fields);
    $form->save();

    return $form;
}

function programField(): array
{
    return [
        'id' => 'program', 'name' => 'Program', 'type' => 'select',
        'select' => ['options' => [['id' => 'full', 'name' => 'Full season'], ['id' => 'summer', 'name' => 'Summer']]],
    ];
}

function sizeField(array $extra = []): array
{
    return array_merge([
        'id' => 'size', 'name' => 'Size', 'type' => 'multi_select', 'allow_creation' => true,
        'multi_select' => ['options' => [
            ['id' => 's', 'name' => 'S'],
            ['id' => 'xl', 'name' => 'XL', 'logic' => [
                'conditions' => optionCondition('program', 'select', 'equals', 'Summer'),
                'actions' => ['close-option'],
            ]],
            ['id' => 'xxs', 'name' => 'XXS', 'default_state' => 'hidden'],
        ]],
        'other_option' => [
            'logic' => ['conditions' => optionCondition('program', 'select', 'equals', 'Summer'), 'actions' => ['hide-option']],
        ],
    ], $extra);
}

it('rejects an option that is closed or hidden now, and Other while it is', function (array $answers, array $size) {
    $form = formWithOptionLogic($this, [programField(), sizeField()]);

    $this->postJson(route('forms.answer', $form->slug), $this->generateFormSubmissionData($form, $answers + ['size' => $size]))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['size' => 'This option is no longer available.']);
})->with([
    'closed by another answer' => [['program' => 'Summer'], ['S', 'XL']],
    'closed, by its id' => [['program' => 'summer'], ['xl']],
    'hidden by default' => [['program' => 'Full season'], ['XXS']],
    'an own answer while Other is hidden' => [['program' => 'Summer'], ['S', 'Medium']],
]);

it('accepts available options and Other while it is', function () {
    $form = formWithOptionLogic($this, [programField(), sizeField()]);

    $this->postJson(route('forms.answer', $form->slug), $this->generateFormSubmissionData($form, [
        'program' => 'Full season',
        'size' => ['XL', 'Medium'],
    ]))->assertSuccessful();
});

it('closes an option after a moment', function () {
    $form = formWithOptionLogic($this, [[
        'id' => 'fee', 'name' => 'Fee', 'type' => 'select',
        'select' => ['options' => [
            ['id' => 'early', 'name' => 'Early bird', 'closed_note' => 'Ended', 'logic' => [
                'conditions' => optionCondition('current_date_time', 'current_date_time', 'on_or_after', '2026-03-01T00:00:00-08:00'),
                'actions' => ['close-option'],
            ]],
            ['id' => 'regular', 'name' => 'Regular'],
        ]],
    ]]);

    Carbon::setTestNow(Carbon::parse('2026-03-01T07:59:00Z'));
    $this->postJson(route('forms.answer', $form->slug), $this->generateFormSubmissionData($form, ['fee' => 'Early bird']))
        ->assertSuccessful();

    Carbon::setTestNow(Carbon::parse('2026-03-01T08:00:00Z'));
    $this->postJson(route('forms.answer', $form->slug), $this->generateFormSubmissionData($form, ['fee' => 'Early bird']))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['fee' => 'This option is no longer available.']);
});

it('does not check the options of a field logic hides', function () {
    $form = formWithOptionLogic($this, [programField(), sizeField([
        'logic' => ['conditions' => optionCondition('program', 'select', 'equals', 'Summer'), 'actions' => ['hide-block']],
    ])]);

    $this->postJson(route('forms.answer', $form->slug), $this->generateFormSubmissionData($form, [
        'program' => 'Summer',
        'size' => ['XL', 'XXS'],
    ]))->assertSuccessful();
});

it('holds a respondent editing their submission to the rules, and staff', function () {
    $form = formWithOptionLogic($this, [programField(), sizeField()]);
    $form->update(['editable_submissions' => true]);
    $submission = new FormSubmission(['data' => ['program' => 'Summer', 'size' => ['XXS']], 'status' => FormSubmission::STATUS_COMPLETED]);
    $submission->form_id = $form->id;
    $submission->save();

    $this->postJson(route('forms.answer', $form->slug), $this->generateFormSubmissionData($form, [
        'submission_id' => $submission->public_id ?? $submission->id,
        'program' => 'Summer',
        'size' => ['XXS'],
    ]))->assertStatus(422)->assertJsonValidationErrors('size');

    $this->putJson(route('open.forms.submissions.update', ['form' => $form->id, 'submission_id' => $submission->id]), [
        'program' => 'Summer',
        'size' => ['XL', 'XXS', 'Medium'],
    ])->assertStatus(422)->assertJsonValidationErrors(['size' => 'This option is no longer available.']);

    $this->putJson(route('open.forms.submissions.update', ['form' => $form->id, 'submission_id' => $submission->id]), [
        'program' => 'Full season',
        'size' => ['XL', 'Medium'],
    ])->assertOk();
});

function earlyBirdField(): array
{
    return [
        'id' => 'fee', 'name' => 'Fee', 'type' => 'select',
        'select' => ['options' => [
            ['id' => 'early', 'name' => 'Early bird', 'logic' => [
                'conditions' => optionCondition('current_date_time', 'current_date_time', 'on_or_after', '2026-03-01T00:00:00-08:00'),
                'actions' => ['close-option'],
            ]],
            ['id' => 'regular', 'name' => 'Regular'],
        ]],
    ];
}

function submissionMadeAt($form, string $completedAt, array $data): FormSubmission
{
    $submission = new FormSubmission(['data' => $data, 'status' => FormSubmission::STATUS_COMPLETED]);
    $submission->form_id = $form->id;
    $submission->completed_at = Carbon::parse($completedAt);
    $submission->save();

    return $submission;
}

it('decides time conditions for staff as at the moment the submission was made', function () {
    $form = formWithOptionLogic($this, [earlyBirdField()]);
    $before = submissionMadeAt($form, '2026-02-20T12:00:00Z', ['fee' => 'Regular']);
    $after = submissionMadeAt($form, '2026-03-02T12:00:00Z', ['fee' => 'Regular']);
    Carbon::setTestNow(Carbon::parse('2026-04-01T12:00:00Z'));

    $this->putJson(route('open.forms.submissions.update', ['form' => $form->id, 'submission_id' => $before->id]), [
        'fee' => 'Early bird',
    ])->assertOk();
    expect($before->fresh()->data['fee'])->toBe('Early bird');

    $this->putJson(route('open.forms.submissions.update', ['form' => $form->id, 'submission_id' => $after->id]), [
        'fee' => 'Early bird',
    ])->assertStatus(422)->assertJsonValidationErrors(['fee' => 'This option is no longer available.']);
});

it('keeps for staff the answer to a field shown until a moment, when the submission was made before it', function () {
    $form = formWithOptionLogic($this, [[
        'id' => 'shirt', 'name' => 'Free shirt size', 'type' => 'text',
        'logic' => [
            'conditions' => optionCondition('current_date_time', 'current_date_time', 'on_or_after', '2026-03-01T00:00:00-08:00'),
            'actions' => ['hide-block'],
        ],
    ]]);
    $before = submissionMadeAt($form, '2026-02-20T12:00:00Z', ['shirt' => 'M']);
    $after = submissionMadeAt($form, '2026-03-02T12:00:00Z', []);
    Carbon::setTestNow(Carbon::parse('2026-04-01T12:00:00Z'));

    $this->putJson(route('open.forms.submissions.update', ['form' => $form->id, 'submission_id' => $before->id]), [
        'shirt' => 'L',
    ])->assertOk();
    expect($before->fresh()->data['shirt'])->toBe('L');

    $this->putJson(route('open.forms.submissions.update', ['form' => $form->id, 'submission_id' => $after->id]), [
        'shirt' => 'L',
    ])->assertOk();
    expect($after->fresh()->data)->not->toHaveKey('shirt');
});

it('keeps the option rules when the form is saved', function () {
    $form = formWithOptionLogic($this, [programField(), sizeField()]);
    $formData = (new \App\Http\Resources\FormResource($form))->toArray(request());

    $this->putJson(route('open.forms.update', $form), $formData)->assertSuccessful();

    $size = collect($form->fresh()->properties)->firstWhere('id', 'size');
    expect($size['multi_select']['options'][1]['logic']['actions'])->toBe(['close-option'])
        ->and($size['multi_select']['options'][2]['default_state'])->toBe('hidden')
        ->and($size['other_option']['logic']['actions'])->toBe(['hide-option']);
});

it('keeps option rules on its own field and on the current time when the form is saved', function () {
    $form = formWithOptionLogic($this, [[
        'id' => 'days', 'name' => 'Days', 'type' => 'multi_select',
        'multi_select' => ['options' => [
            ['id' => 'mon', 'name' => 'Monday'],
            ['id' => 'both', 'name' => 'Both', 'logic' => [
                'conditions' => optionCondition('days', 'multi_select', 'contains', 'Monday'),
                'actions' => ['close-option'],
            ]],
            ['id' => 'early', 'name' => 'Early bird', 'logic' => [
                'conditions' => optionCondition('current_date_time', 'current_date_time', 'on_or_after', '2026-03-01T00:00:00-08:00'),
                'actions' => ['hide-option'],
            ]],
        ]],
    ]]);
    $formData = (new \App\Http\Resources\FormResource($form))->toArray(request());

    $this->putJson(route('open.forms.update', $form), $formData)->assertSuccessful();

    $options = collect($form->fresh()->properties)->firstWhere('id', 'days')['multi_select']['options'];
    expect($options[1]['logic']['actions'])->toBe(['close-option'])
        ->and($options[2]['logic']['actions'])->toBe(['hide-option']);
});

it('refuses option settings that make no sense', function (array $option, string $error) {
    $form = formWithOptionLogic($this, [programField()]);
    $formData = (new \App\Http\Resources\FormResource($form))->toArray(request());
    $formData['properties'][] = [
        'id' => 'size', 'name' => 'Size', 'type' => 'select',
        'select' => ['options' => [['id' => 's', 'name' => 'S'], array_merge(['id' => 'xl', 'name' => 'XL'], $option)]],
    ];

    $response = $this->putJson(route('open.forms.update', $form), $formData)->assertStatus(422);
    expect(json_encode($response->json('errors')))->toContain($error);
})->with([
    'an unknown default state' => [['default_state' => 'gone'], 'default_state'],
    'a note that is too long' => [['closed_note' => str_repeat('x', 256)], 'closed_note'],
]);

it('drops an option rule whose action makes no sense when the form is saved', function (array $option) {
    $form = formWithOptionLogic($this, [programField()]);
    $formData = (new \App\Http\Resources\FormResource($form))->toArray(request());
    $formData['properties'][] = [
        'id' => 'size', 'name' => 'Size', 'type' => 'select',
        'select' => ['options' => [['id' => 's', 'name' => 'S'], array_merge(['id' => 'xl', 'name' => 'XL'], $option)]],
    ];

    $this->putJson(route('open.forms.update', $form), $formData)->assertSuccessful();

    expect(collect($form->fresh()->properties)->firstWhere('id', 'size')['select']['options'][1])->not->toHaveKey('logic');
})->with([
    'an unknown action' => [[
        'logic' => ['conditions' => optionCondition('program', 'select', 'equals', 'Summer'), 'actions' => ['hide-block']],
    ]],
    'two actions' => [[
        'logic' => ['conditions' => optionCondition('program', 'select', 'equals', 'Summer'), 'actions' => ['close-option', 'hide-option']],
    ]],
]);

it('names the option when its rule is checked on its own', function () {
    $property = ['id' => 'size', 'type' => 'select', 'select' => ['options' => []]];
    $errors = (new \App\Rules\PropertyValidators\LogicPropertyValidator())->optionRuleErrors(
        ['name' => 'XL', 'default_state' => 'hidden', 'logic' => ['conditions' => optionCondition('size', 'select', 'equals', 'S'), 'actions' => ['require-answer']]],
        'select.options.0',
        $property,
        ['properties' => [$property], 'computed_variables' => []],
    );

    expect($errors)->toBe(['select.options.0.logic.actions' => 'Option "XL": Choose one action for this option rule: hide, close or open the option.']);
});

it('names the option and the rule when a list of rules is checked on its own', function () {
    $property = ['id' => 'size', 'type' => 'select', 'select' => ['options' => []]];
    $context = ['properties' => [$property], 'computed_variables' => []];
    $validator = new \App\Rules\PropertyValidators\LogicPropertyValidator();
    $good = ['conditions' => optionCondition('size', 'select', 'equals', 'S'), 'actions' => ['close-option']];

    expect($validator->optionRuleErrors(['name' => 'XL', 'logic' => [$good, ['conditions' => null, 'actions' => ['hide-option']]]], 'select.options.0', $property, $context))
        ->toBe(['select.options.0.logic.1.conditions' => 'Option "XL", rule 2: Add at least one condition or remove this option rule.'])
        ->and($validator->optionRuleErrors(['name' => 'XL', 'logic' => [$good, 'x']], 'select.options.0', $property, $context))
        ->toBe(['select.options.0.logic.1' => 'Option "XL", rule 2: the option rule must be an object.'])
        ->and($validator->optionRuleErrors(['name' => 'XL', 'logic' => [$good, $good]], 'select.options.0', $property, $context))
        ->toBe([]);
});

function fullSeasonRules(): array
{
    // Hidden until December 10, then available, then closed after March 31: the later rule first
    return [
        'id' => 'program', 'name' => 'Program', 'type' => 'select',
        'select' => ['options' => [
            ['id' => 'discount', 'name' => 'Full season (discount)'],
            ['id' => 'full', 'name' => 'Full season', 'default_state' => 'hidden', 'logic' => [
                ['conditions' => optionCondition('current_date_time', 'current_date_time', 'after', '2027-03-31T23:59:00-07:00'), 'actions' => ['close-option']],
                ['conditions' => optionCondition('current_date_time', 'current_date_time', 'after', '2026-12-10T23:59:00-08:00'), 'actions' => ['show-option']],
            ]],
        ]],
    ];
}

it('decides an option by the first of its rules met', function (string $now, bool $accepted) {
    $form = formWithOptionLogic($this, [fullSeasonRules()]);

    Carbon::setTestNow(Carbon::parse($now));
    $response = $this->postJson(route('forms.answer', $form->slug), $this->generateFormSubmissionData($form, ['program' => 'Full season']));
    if ($accepted) {
        $response->assertSuccessful();
    } else {
        $response->assertStatus(422)->assertJsonValidationErrors(['program' => 'This option is no longer available.']);
    }
})->with([
    'before December 11, hidden' => ['2026-12-10T12:00:00Z', false],
    'in the season, shown' => ['2026-12-15T20:00:00Z', true],
    'after March 31, closed though the rule below would show it' => ['2027-04-02T20:00:00Z', false],
]);

it('keeps a list of option rules, in order, when the form is saved', function () {
    $form = formWithOptionLogic($this, [fullSeasonRules()]);
    $formData = (new \App\Http\Resources\FormResource($form))->toArray(request());

    $this->putJson(route('open.forms.update', $form), $formData)->assertSuccessful();

    $logic = collect($form->fresh()->properties)->firstWhere('id', 'program')['select']['options'][1]['logic'];
    expect(array_map(fn ($rule) => $rule['actions'], $logic))->toBe([['close-option'], ['show-option']]);
});

it('drops only the broken rules of a list when the form is saved, one rule left stored as an object', function (array $rules, mixed $expected) {
    $form = formWithOptionLogic($this, [programField()]);
    $formData = (new \App\Http\Resources\FormResource($form))->toArray(request());
    $formData['properties'][] = [
        'id' => 'size', 'name' => 'Size', 'type' => 'select',
        'select' => ['options' => [['id' => 's', 'name' => 'S'], ['id' => 'xl', 'name' => 'XL', 'logic' => $rules]]],
    ];

    $this->putJson(route('open.forms.update', $form), $formData)->assertSuccessful();

    $option = collect($form->fresh()->properties)->firstWhere('id', 'size')['select']['options'][1];
    if ($expected === null) {
        expect($option)->not->toHaveKey('logic');
    } elseif (array_is_list($expected)) {
        expect(array_map(fn ($rule) => $rule['actions'], $option['logic']))->toBe($expected);
    } else {
        expect($option['logic']['actions'])->toBe($expected['actions']);
    }
})->with([
    'one rule left' => [[
        ['conditions' => optionCondition('gone', 'select', 'equals', 'Summer'), 'actions' => ['close-option']],
        ['conditions' => null, 'actions' => []],
        ['conditions' => optionCondition('program', 'select', 'equals', 'Summer'), 'actions' => ['hide-option']],
    ], ['actions' => ['hide-option']]],
    'two rules left' => [[
        ['conditions' => optionCondition('program', 'select', 'equals', 'Summer'), 'actions' => ['open-option']],
        ['conditions' => optionCondition('program', 'select', 'equals', 'Summer'), 'actions' => ['make-it-optional']],
        ['conditions' => optionCondition('program', 'select', 'equals', 'Full season'), 'actions' => ['close-option']],
    ], [['open-option'], ['close-option']]],
    'none left' => [[
        ['conditions' => optionCondition('gone', 'select', 'equals', 'Summer'), 'actions' => ['close-option']],
    ], null],
]);

it('refuses more option rules than an option may have', function () {
    $form = formWithOptionLogic($this, [programField()]);
    $formData = (new \App\Http\Resources\FormResource($form))->toArray(request());
    $rule = ['conditions' => optionCondition('program', 'select', 'equals', 'Summer'), 'actions' => ['close-option']];
    $formData['properties'][] = [
        'id' => 'size', 'name' => 'Size', 'type' => 'select',
        'select' => ['options' => [['id' => 'xl', 'name' => 'XL', 'logic' => array_fill(0, 21, $rule)]]],
    ];

    $response = $this->putJson(route('open.forms.update', $form), $formData)->assertStatus(422);
    expect(json_encode($response->json('errors')))->toContain('at most 20 rules');
});

it('drops an option rule on a field since deleted when the form is saved, and keeps the field\'s own logic', function () {
    $form = formWithOptionLogic($this, [programField()]);
    $formData = (new \App\Http\Resources\FormResource($form))->toArray(request());
    $fieldLogic = ['conditions' => optionCondition('program', 'select', 'equals', 'Summer'), 'actions' => ['hide-block']];
    $formData['properties'][] = [
        'id' => 'size', 'name' => 'Size', 'type' => 'select', 'logic' => $fieldLogic,
        'select' => ['options' => [
            ['id' => 's', 'name' => 'S'],
            ['id' => 'xl', 'name' => 'XL', 'logic' => [
                'conditions' => optionCondition('gone', 'select', 'equals', 'Summer'), 'actions' => ['close-option'],
            ]],
        ]],
    ];

    $this->putJson(route('open.forms.update', $form), $formData)->assertSuccessful();

    $size = collect($form->fresh()->properties)->firstWhere('id', 'size');
    expect($size['select']['options'][1])->not->toHaveKey('logic')
        ->and($size['logic']['actions'])->toBe(['hide-block']);
});

it('ignores Other\'s settings while the field has no Other', function () {
    $form = formWithOptionLogic($this, [programField()]);
    $formData = (new \App\Http\Resources\FormResource($form))->toArray(request());
    $formData['properties'][] = [
        'id' => 'size', 'name' => 'Size', 'type' => 'select', 'allow_creation' => false,
        'select' => ['options' => [['id' => 's', 'name' => 'S']]],
        'other_option' => ['default_state' => 'gone', 'closed_note' => str_repeat('x', 256), 'logic' => [
            'conditions' => optionCondition('program', 'select', 'equals', 'Summer'), 'actions' => ['hide-option'],
        ]],
    ];

    $this->putJson(route('open.forms.update', $form), $formData)->assertSuccessful();

    expect(collect($form->fresh()->properties)->firstWhere('id', 'size')['other_option']['logic']['actions'])->toBe(['hide-option']);
});

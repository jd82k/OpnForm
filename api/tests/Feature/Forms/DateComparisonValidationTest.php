<?php

it('enforces date references on submission even without browser validation', function ($start, $end, bool $valid) {
    $user = $this->actingAsProUser();
    $workspace = $this->createUserWorkspace($user);
    $form = $this->createForm($user, $workspace, ['properties' => [
        ['id' => 'start', 'name' => 'Start', 'type' => 'date', 'required' => true],
        ['id' => 'end', 'name' => 'End', 'type' => 'date', 'required' => false, 'validation' => [
            'error_message' => 'End must be on or after start.',
            'error_conditions' => ['conditions' => ['operatorIdentifier' => 'and', 'children' => [
                ['identifier' => 'end', 'value' => ['property_meta' => ['id' => 'end', 'type' => 'date'],
                    'operator' => 'on_or_after', 'value' => '<span mention-field-id="start">Start</span>']],
            ]]],
        ]],
    ]]);
    $response = $this->postJson(route('forms.answer', $form->slug), ['start' => $start, 'end' => $end]);
    if ($valid) {
        $response->assertSuccessful();
    } else {
        $response->assertUnprocessable()->assertJsonValidationErrors('end');
    }
})->with([
    ['2026-10-30', '2026-10-31', true],
    ['2026-10-30', '2026-10-29', false],
    ['2026-10-30', null, false],
    [null, '2026-10-30', false],
    ['2026-10-30', [], false],
    ['2026-10-30', '2026-02-30', false],
    ['2026-10-30T12:00:00+02:00', '2026-10-30T10:00:00Z', true],
]);

it('rejects invalid date references when saving through the API', function () {
    $user = $this->actingAsProUser();
    $workspace = $this->createUserWorkspace($user);
    $form = $this->createForm($user, $workspace, ['properties' => [
        ['id' => 'start', 'name' => 'Start', 'type' => 'date'],
        ['id' => 'end', 'name' => 'End', 'type' => 'date'],
    ]]);
    $payload = $form->toArray();
    $payload['properties'][1]['validation'] = [
        'error_message' => 'Invalid end date.',
        'error_conditions' => ['conditions' => ['operatorIdentifier' => 'and', 'children' => [
            ['identifier' => 'end', 'value' => ['property_meta' => ['id' => 'end', 'type' => 'date'],
                'operator' => 'on_or_after', 'value' => '<span mention-field-id="deleted">Deleted</span>']],
        ]]],
    ];
    $this->putJson(route('open.forms.update', $form->id), $payload)
        ->assertUnprocessable()->assertJsonValidationErrors('properties.1.validation.error_conditions.conditions.children.0.value.value');
    $payload['properties'][1]['validation']['error_conditions']['conditions']['children'][0]['value']['value'] = '<span mention-field-id="start">Start</span>';
    $this->putJson(route('open.forms.update', $form->id), $payload)->assertSuccessful();
});

it('enforces a single leaf date validation condition', function () {
    $condition = ['value' => ['property_meta' => ['id' => 'end', 'type' => 'date'], 'operator' => 'on_or_after',
        'value' => '<span mention-field-id="start">Start</span>']];
    $rule = new \App\Rules\CustomFieldValidationRule(['error_conditions' => ['conditions' => $condition]], ['start' => '2026-10-30', 'end' => '2026-10-29']);
    expect($rule->passes('end', '2026-10-29'))->toBeFalse();
});

it('does not trust submitted values for computed date references', function ($start, $end, $spoof, bool $valid) {
    $user = $this->actingAsProUser();
    $workspace = $this->createUserWorkspace($user);
    $form = $this->createForm($user, $workspace, [
        'computed_variables' => [['id' => 'cv_start', 'name' => 'Computed start', 'formula' => '{start}', 'result_type' => 'auto']],
        'properties' => [
            ['id' => 'start', 'name' => 'Start', 'type' => 'date', 'required' => false],
            ['id' => 'end', 'name' => 'End', 'type' => 'date', 'validation' => [
                'error_conditions' => ['conditions' => ['operatorIdentifier' => 'and', 'children' => [
                    ['identifier' => 'end', 'value' => ['property_meta' => ['id' => 'end', 'type' => 'date'], 'operator' => 'on_or_after',
                        'value' => '<span mention-field-id="cv_start">Computed start</span>']],
                ]]],
            ]],
        ],
    ]);
    $response = $this->postJson(route('forms.answer', $form->slug), ['start' => $start, 'end' => $end, 'cv_start' => $spoof]);
    if ($valid) {
        $response->assertSuccessful();
    } else {
        $response->assertUnprocessable()->assertJsonValidationErrors('end');
    }
})->with([
    ['2026-10-30', '2026-10-29', '2026-10-28', false],
    [null, '2026-10-29', '2026-10-28', false],
    ['2026-10-30', '2026-10-31', null, true],
]);

it('enforces an age on a date of birth on submission', function (string $born, bool $valid) {
    \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2027-03-15T19:00:00Z'));
    $user = $this->actingAsProUser();
    $workspace = $this->createUserWorkspace($user);
    $form = $this->createForm($user, $workspace, ['properties' => [
        ['id' => 'born', 'name' => 'Date of birth', 'type' => 'date', 'required' => true, 'validation' => [
            'error_message' => 'You must be 19 or older.',
            'error_conditions' => ['conditions' => ['operatorIdentifier' => 'and', 'children' => [
                ['identifier' => 'born', 'value' => ['property_meta' => ['id' => 'born', 'type' => 'date'],
                    'operator' => 'age_greater_than_or_equal_to', 'value' => 19]],
            ]]],
        ]],
    ]]);
    $response = $this->postJson(route('forms.answer', $form->slug), ['born' => $born]);
    \Carbon\Carbon::setTestNow();
    if ($valid) {
        $response->assertSuccessful();
    } else {
        $response->assertUnprocessable()->assertJsonValidationErrors(['born' => 'You must be 19 or older.']);
    }
})->with([
    ['2008-03-15T00:00:00-07:00', true],
    ['2008-03-16T00:00:00-07:00', false],
]);

it('saves an age rule on a date of birth through the API', function () {
    $user = $this->actingAsProUser();
    $workspace = $this->createUserWorkspace($user);
    $form = $this->createForm($user, $workspace, ['properties' => [
        ['id' => 'born', 'name' => 'Date of birth', 'type' => 'date'],
    ]]);
    $payload = $form->toArray();
    $payload['properties'][0]['validation'] = [
        'error_message' => 'You must be 19 or older.',
        'error_conditions' => ['conditions' => ['operatorIdentifier' => 'and', 'children' => [
            ['identifier' => 'born', 'value' => ['property_meta' => ['id' => 'born', 'type' => 'date'],
                'operator' => 'age_greater_than_or_equal_to', 'value' => '']],
        ]]],
    ];
    $years = 'properties.0.validation.error_conditions.conditions.children.0.value.value';
    $this->putJson(route('open.forms.update', $form->id), $payload)
        ->assertUnprocessable()->assertJsonValidationErrors($years);
    data_set($payload, $years, 'nineteen');
    $this->putJson(route('open.forms.update', $form->id), $payload)
        ->assertUnprocessable()->assertJsonValidationErrors($years);
    data_set($payload, $years, 19);
    $on = 'properties.0.validation.error_conditions.conditions.children.0.value.age_on';
    foreach (['2027-02-30', ['year' => 2027, 'month' => null, 'day' => 31], ['month' => 12, 'day' => null], ['month' => 13, 'day' => 1]] as $bad) {
        data_set($payload, $on, $bad);
        $this->putJson(route('open.forms.update', $form->id), $payload)
            ->assertUnprocessable()->assertJsonValidationErrors($on);
    }
    data_set($payload, $on, ['year' => null, 'month' => 12, 'day' => 31]);
    $this->putJson(route('open.forms.update', $form->id), $payload)->assertSuccessful();
    $saved = $form->fresh()->properties[0]['validation']['error_conditions']['conditions']['children'][0]['value'];
    expect($saved['operator'])->toBe('age_greater_than_or_equal_to')
        ->and($saved['age_on'])->toBe(['year' => null, 'month' => 12, 'day' => 31]);
});

it('enforces an age on 31 December of the year of submission', function (string $born, bool $valid) {
    \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-12-08T19:00:00Z'));
    $user = $this->actingAsProUser();
    $workspace = $this->createUserWorkspace($user);
    $form = $this->createForm($user, $workspace, ['properties' => [
        ['id' => 'born', 'name' => 'Date of birth', 'type' => 'date', 'required' => true, 'validation' => [
            'error_message' => 'You must turn 19 this year.',
            'error_conditions' => ['conditions' => ['operatorIdentifier' => 'and', 'children' => [
                ['identifier' => 'born', 'value' => ['property_meta' => ['id' => 'born', 'type' => 'date'],
                    'operator' => 'age_greater_than_or_equal_to', 'value' => 19, 'age_on' => ['month' => 12, 'day' => 31]]],
            ]]],
        ]],
    ]]);
    $response = $this->postJson(route('forms.answer', $form->slug), ['born' => $born]);
    \Carbon\Carbon::setTestNow();
    if ($valid) {
        $response->assertSuccessful();
    } else {
        $response->assertUnprocessable()->assertJsonValidationErrors(['born' => 'You must turn 19 this year.']);
    }
})->with([
    ['2007-12-31T00:00:00-08:00', true],
    ['2007-01-01T00:00:00-08:00', true],
    ['2008-01-01T00:00:00-08:00', false],
]);

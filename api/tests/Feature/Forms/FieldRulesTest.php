<?php

use App\Rules\PropertyValidators\LogicPropertyValidator;

function fieldRuleCondition(string $field, string $value): array
{
    return ['operatorIdentifier' => 'and', 'children' => [[
        'identifier' => $field,
        'value' => ['operator' => 'equals', 'property_meta' => ['id' => $field, 'type' => 'text'], 'value' => $value],
    ]]];
}

function fieldRule(string $field, string $value, string ...$actions): array
{
    return ['conditions' => fieldRuleCondition($field, $value), 'actions' => $actions];
}

function formWithFieldRules($test, array $kit)
{
    $user = $test->actingAsUser();
    $workspace = $test->createUserWorkspace($user);
    $form = $test->createForm($user, $workspace);
    $form->properties = array_merge($form->properties, [
        ['id' => 'program', 'name' => 'Program', 'type' => 'text'],
        ['id' => 'member', 'name' => 'Member', 'type' => 'text'],
        array_merge(['id' => 'kit', 'name' => 'Kit size', 'type' => 'text'], $kit),
    ]);
    $form->save();

    return $form;
}

function savedKitLogic($test, $form, mixed $logic): mixed
{
    $formData = (new \App\Http\Resources\FormResource($form))->toArray(request());
    foreach ($formData['properties'] as &$property) {
        if ($property['id'] === 'kit') {
            $property['logic'] = $logic;
        }
    }
    unset($property);
    $test->putJson(route('open.forms.update', $form), $formData)->assertSuccessful();

    return collect($form->fresh()->properties)->firstWhere('id', 'kit')['logic'] ?? null;
}

it('requires an answer as the first of a field\'s rules met decides', function (array $answers, bool $accepted) {
    $form = formWithFieldRules($this, ['required' => false, 'logic' => [
        fieldRule('member', 'yes', 'make-it-optional'),
        fieldRule('program', 'Full season', 'require-answer'),
    ]]);

    $response = $this->postJson(route('forms.answer', $form->slug), $this->generateFormSubmissionData($form, $answers + ['kit' => null]));
    $accepted ? $response->assertSuccessful() : $response->assertStatus(422)->assertJsonValidationErrors(['kit']);
})->with([
    'the rule below requires it' => [['program' => 'Full season', 'member' => 'no'], false],
    'the rule above keeps it optional' => [['program' => 'Full season', 'member' => 'yes'], true],
    'no rule met' => [['program' => 'Summer', 'member' => 'no'], true],
]);

it('does not require a field its rules hide, a rule above keeping it shown', function (array $answers, bool $accepted) {
    $form = formWithFieldRules($this, ['required' => true, 'logic' => [
        fieldRule('member', 'yes', 'show-block'),
        fieldRule('program', 'Summer', 'hide-block'),
    ]]);

    $response = $this->postJson(route('forms.answer', $form->slug), $this->generateFormSubmissionData($form, $answers + ['kit' => null]));
    $accepted ? $response->assertSuccessful() : $response->assertStatus(422)->assertJsonValidationErrors(['kit']);
})->with([
    'hidden by the rule below' => [['program' => 'Summer', 'member' => 'no'], true],
    'kept shown by the rule above' => [['program' => 'Summer', 'member' => 'yes'], false],
]);

it('keeps a list of field rules, in order, when the form is saved, actions that keep a setting included', function () {
    $form = formWithFieldRules($this, []);

    $logic = savedKitLogic($this, $form, [
        fieldRule('member', 'yes', 'show-block', 'make-it-optional'),
        fieldRule('program', 'Summer', 'hide-block'),
    ]);

    expect(array_map(fn ($rule) => $rule['actions'], $logic))->toBe([['show-block', 'make-it-optional'], ['hide-block']]);
});

it('keeps one rule as an object when the form is saved', function () {
    $form = formWithFieldRules($this, []);

    expect(savedKitLogic($this, $form, fieldRule('program', 'Summer', 'hide-block'))['actions'])->toBe(['hide-block']);
});

it('drops only the broken rules of a list when the form is saved, one rule left stored as an object', function (array $rules, mixed $expected) {
    $form = formWithFieldRules($this, ['required' => false, 'hidden' => false]);

    $logic = savedKitLogic($this, $form, $rules);

    if ($expected === null) {
        expect($logic)->toBeNull();
    } elseif (array_is_list($expected)) {
        expect(array_map(fn ($rule) => $rule['actions'], $logic))->toBe($expected);
    } else {
        expect($logic['actions'])->toBe($expected['actions']);
    }
})->with([
    'one rule left' => [[
        fieldRule('gone', 'yes', 'show-block'),
        ['conditions' => null, 'actions' => []],
        fieldRule('program', 'Summer', 'hide-block'),
    ], ['actions' => ['hide-block']]],
    'one rule left, without the action that keeps a setting, which one rule cannot take' => [[
        fieldRule('gone', 'yes', 'hide-block'),
        fieldRule('program', 'Summer', 'show-block', 'require-answer'),
    ], ['actions' => ['require-answer']]],
    'two rules left, of two actions that undo each other the one that changes the setting kept' => [[
        fieldRule('member', 'yes', 'show-block'),
        fieldRule('program', 'Summer', 'show-block', 'hide-block'),
    ], [['show-block'], ['hide-block']]],
    'none left' => [[
        fieldRule('gone', 'yes', 'hide-block'),
        fieldRule('program', 'Summer', 'show-block'),
    ], null],
]);

it('refuses more field rules than a field may have', function () {
    $form = formWithFieldRules($this, []);
    $formData = (new \App\Http\Resources\FormResource($form))->toArray(request());
    foreach ($formData['properties'] as &$property) {
        if ($property['id'] === 'kit') {
            $property['logic'] = array_fill(0, 21, fieldRule('program', 'Summer', 'hide-block'));
        }
    }
    unset($property);

    $response = $this->putJson(route('open.forms.update', $form), $formData)->assertStatus(422);
    expect(json_encode($response->json('errors')))->toContain('at most 20 logic rules');
});

it('checks each rule of a list, one rule on its own as before', function () {
    $validator = new LogicPropertyValidator();
    $kit = ['id' => 'kit', 'name' => 'Kit size', 'type' => 'text', 'hidden' => false];
    $context = ['properties' => [['id' => 'program', 'name' => 'Program', 'type' => 'text'], $kit]];

    expect($validator->validateFieldLogic($kit + ['logic' => [
        fieldRule('program', 'Summer', 'show-block'),
        fieldRule('program', 'Summer', 'require-answer', 'make-it-optional'),
        fieldRule('program', 'Summer'),
    ]], $context))->toBe([
        'logic.1.actions' => 'Rule 2: A logic rule cannot both require-answer and make-it-optional.',
        'logic.2.actions' => 'Rule 3: Choose at least one action for this logic rule.',
    ])->and($validator->validateFieldLogic($kit + ['logic' => fieldRule('program', 'Summer', 'show-block')], $context))
        ->toBe(['logic.actions.0' => 'The action [show-block] is not valid for this field.']);
});

it('keeps a rule left alone that changes another setting than the one the field is set apart by', function (array $kit, array $actions, array $expected) {
    $form = formWithFieldRules($this, $kit);

    $logic = savedKitLogic($this, $form, [
        fieldRule('program', 'Summer', ...$actions),
        ['conditions' => null, 'actions' => []],
    ]);

    expect($logic['actions'])->toBe($expected);
})->with([
    'a disabled field hidden' => [['disabled' => true], ['hide-block'], ['hide-block']],
    'a hidden field shown and disabled' => [['hidden' => true], ['show-block', 'disable-block'], ['show-block', 'disable-block']],
    'a disabled field enabled, without the action that keeps it shown' => [['disabled' => true], ['show-block', 'enable-block'], ['enable-block']],
]);

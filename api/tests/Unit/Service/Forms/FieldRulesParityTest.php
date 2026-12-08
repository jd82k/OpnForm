<?php

use App\Models\Forms\Form;
use App\Service\Forms\FormLogicPropertyResolver;

dataset('field rules', function () {
    $cases = json_decode(file_get_contents(__DIR__ . '/../../../fixtures/form-field-rules.json'), true, flags: JSON_THROW_ON_ERROR);
    foreach ($cases as $case) {
        yield $case['name'] => [$case];
    }
});

it('agrees with the browser on what a field\'s rules decide', function (array $case) {
    $form = new Form();
    $form->properties = $case['properties'];
    $field = collect($case['properties'])->firstWhere('id', 'kit');
    $resolver = new FormLogicPropertyResolver($field, $case['answers'], $form);

    expect([
        'hidden' => $resolver->shouldBeHidden(),
        'required' => $resolver->shouldBeRequired(),
        'disabled' => $resolver->shouldBeDisabled(),
    ])->toBe($case['expected']);
})->with('field rules');

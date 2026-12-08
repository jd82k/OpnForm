<?php

use App\Rules\PropertyValidators\LogicPropertyValidator;
use App\Service\Forms\FormLogicConditionChecker;
use Carbon\Carbon;

uses(Tests\TestCase::class);

function ageCondition(string $operator, mixed $value, array $more = []): array
{
    return [
        'identifier' => 'born',
        'value' => [
            'operator' => $operator,
            'property_meta' => ['id' => 'born', 'type' => 'date'],
            'value' => $value,
            ...$more,
        ],
    ];
}

afterEach(function () {
    Carbon::setTestNow();
});

dataset('age conditions', function () {
    $cases = json_decode(file_get_contents(__DIR__ . '/../../../fixtures/age-conditions.json'), true, flags: JSON_THROW_ON_ERROR);
    foreach ($cases as $case) {
        yield $case['name'] => [$case];
    }
});

it('compares the age a date of birth gives, as the browser does', function (array $case) {
    Carbon::setTestNow(Carbon::parse($case['now']));

    expect(FormLogicConditionChecker::conditionsMet(ageCondition($case['operator'], $case['value'], array_intersect_key($case, ['age_on' => true])), ['born' => $case['answer']]))
        ->toBe($case['expected']);
})->with('age conditions');

it('decides the age on the day it is given, such as when the submission was made', function () {
    Carbon::setTestNow(Carbon::parse('2027-03-20T19:00:00Z'));
    $conditions = ['operatorIdentifier' => 'and', 'children' => [ageCondition('age_greater_than_or_equal_to', 19)]];
    $answers = ['born' => '2008-03-15T00:00:00-07:00'];

    expect(FormLogicConditionChecker::conditionsMetWithForm($conditions, $answers, null))->toBeTrue()
        ->and(FormLogicConditionChecker::conditionsMetWithForm($conditions, $answers, null, Carbon::parse('2027-03-14T19:00:00Z')))->toBeFalse();
});

/** A question shown only to someone under an age: logic on the date of birth */
function guardianQuestion(mixed $years): array
{
    return [
        'id' => 'guardian',
        'name' => 'Parent or guardian',
        'type' => 'text',
        'hidden' => true,
        'logic' => [
            'conditions' => ['operatorIdentifier' => 'and', 'children' => [ageCondition('age_less_than', $years)]],
            'actions' => ['show-block'],
        ],
    ];
}

it('accepts a number of years in field logic', function (mixed $years) {
    $born = ['id' => 'born', 'name' => 'Date of birth', 'type' => 'date'];
    $guardian = guardianQuestion($years);

    expect((new LogicPropertyValidator())->validate($guardian, 1, ['properties' => [$born, $guardian], 'computed_variables' => []]))
        ->toBeEmpty();
})->with([19, '19']);

it('rejects years that are not a number', function (mixed $years) {
    $born = ['id' => 'born', 'name' => 'Date of birth', 'type' => 'date'];
    $guardian = guardianQuestion($years);

    expect((new LogicPropertyValidator())->validate($guardian, 1, ['properties' => [$born, $guardian], 'computed_variables' => []]))
        ->toHaveKey('logic.conditions.children.0.value.value');
})->with(['', 'nineteen', '2008-03-15T00:00:00-07:00']);

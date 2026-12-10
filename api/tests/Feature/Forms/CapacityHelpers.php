<?php

use App\Models\Forms\FormSubmission;

// Forms with places, for OptionCapacityTest and FieldCapacityTest (see FormOptionCapacity)

function classField(array $extra = [], array $saturday = []): array
{
    return array_merge([
        'id' => 'class', 'name' => 'Class', 'type' => 'select',
        'select' => ['options' => [
            array_merge(['id' => 'sat', 'name' => 'Saturday', 'capacity' => 2], $saturday),
            ['id' => 'sun', 'name' => 'Sunday'],
        ]],
    ], $extra);
}

function daysField(): array
{
    return [
        'id' => 'days', 'name' => 'Days', 'type' => 'multi_select',
        'multi_select' => ['options' => [
            ['id' => 'mon', 'name' => 'Monday', 'capacity' => 1],
            ['id' => 'tue', 'name' => 'Tuesday', 'capacity' => 5],
        ]],
    ];
}

function capacityForm($test, array $fields, array $pools = [])
{
    $user = $test->actingAsUser();
    $workspace = $test->createUserWorkspace($user);
    $form = $test->createForm($user, $workspace);
    $form->properties = array_merge($form->properties, $fields);
    if ($pools !== []) {
        $form->settings = array_merge($form->settings ?? [], ['capacity_pools' => $pools]);
    }
    $form->save();

    return $form;
}

function takePlaces($form, array $data, int $times = 1, string $status = FormSubmission::STATUS_COMPLETED): void
{
    foreach (range(1, $times) as $i) {
        $form->submissions()->create(['data' => $data, 'status' => $status]);
    }
}

function servedOption(array $form, string $field, string $name): array
{
    $property = collect($form['properties'])->firstWhere('id', $field);

    return collect($property[$property['type']]['options'])->firstWhere('name', $name);
}

function seasonField(array $extra = []): array
{
    return array_merge([
        'id' => 'season', 'name' => 'Season', 'type' => 'select',
        'select' => ['options' => [
            ['id' => 'early', 'name' => 'Early bird', 'capacity_pools' => ['season'], 'capacity' => 1],
            ['id' => 'regular', 'name' => 'Regular', 'capacity_pools' => ['season']],
            ['id' => 'summer', 'name' => 'Summer'],
        ]],
    ], $extra);
}

function seasonPool(int $capacity = 2): array
{
    return ['id' => 'season', 'name' => 'Full season', 'capacity' => $capacity];
}

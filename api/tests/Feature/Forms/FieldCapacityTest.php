<?php

use App\Jobs\Form\StoreFormSubmissionJob;

// Places of checkbox, number and date fields, and shared places counted per day (FormOptionCapacity).

require_once __DIR__.'/CapacityHelpers.php';

function dinnerField(array $extra = []): array
{
    return array_merge(['id' => 'dinner', 'name' => 'Dinner', 'type' => 'checkbox', 'capacity' => 2], $extra);
}

function guestsField(array $extra = []): array
{
    return array_merge(['id' => 'guests', 'name' => 'Guests', 'type' => 'number', 'capacity' => 5], $extra);
}

function dayField(array $extra = []): array
{
    return array_merge(['id' => 'day', 'name' => 'Day', 'type' => 'date'], $extra);
}

function servedField(array $form, string $id): array
{
    return collect($form['properties'])->firstWhere('id', $id);
}

it('takes a place for each ticked checkbox, then refuses a tick and greys it out', function () {
    $form = capacityForm($this, [dinnerField(['capacity_show_remaining' => true])]);
    $answer = fn ($dinner) => $this->postJson(route('forms.answer', $form->slug), $this->generateFormSubmissionData($form, ['dinner' => $dinner]));

    $answer(true)->assertSuccessful();
    $answer(false)->assertSuccessful();
    $answer('1')->assertSuccessful();
    $answer(true)->assertStatus(422)->assertJsonValidationErrors(['dinner' => 'No places are left.']);
    $answer(false)->assertSuccessful();

    auth()->logout();
    $served = servedField($this->getJson(route('forms.show', $form->slug))->assertSuccessful()->json(), 'dinner');
    expect($served)->toMatchArray(['full' => true, 'remaining' => 0])->not->toHaveKeys(['capacity', 'taken']);
});

it('takes as many places as a number field says, and tells how many are left', function () {
    $form = capacityForm($this, [guestsField()]);
    $answer = fn ($guests) => $this->postJson(route('forms.answer', $form->slug), $this->generateFormSubmissionData($form, ['guests' => $guests]));

    $answer(3)->assertSuccessful();
    $answer(3)->assertStatus(422)->assertJsonValidationErrors(['guests' => 'Only 2 place(s) are left.']);
    $answer('2')->assertSuccessful();
    $answer(0)->assertSuccessful();
    $answer(1)->assertStatus(422)->assertJsonValidationErrors(['guests' => 'No places are left.']);
    $answer(1.5)->assertStatus(422)->assertJsonValidationErrors(['guests']);
    $answer(-1)->assertStatus(422)->assertJsonValidationErrors(['guests']);

    $team = servedField($this->getJson(route('open.forms.show', $form->slug))->assertSuccessful()->json(), 'guests');
    expect($team)->toMatchArray(['full' => true, 'taken' => 5, 'capacity' => 5]);
});

it('lets an edit keep the places a number took, and refuses one taking more than are left', function () {
    $form = capacityForm($this, [guestsField()]);
    takePlaces($form, ['guests' => 3]);
    takePlaces($form, ['guests' => 2]);
    [$three] = $form->submissions()->get();
    $edit = fn ($guests) => (new StoreFormSubmissionJob($form, ['submission_id' => $three->id, 'guests' => $guests]))->handle();

    $edit(3);
    $edit(1);
    expect(fn () => $edit(4))->toThrow(Illuminate\Validation\ValidationException::class);
    $edit(3);
    expect($three->fresh()->data['guests'])->toBe(3);
});

it('lets a checkbox, a number and options take from the same shared places', function () {
    $seats = ['id' => 'seats', 'name' => 'Seats', 'capacity' => 4];
    $form = capacityForm($this, [
        dinnerField(['capacity' => null, 'capacity_pools' => ['seats']]),
        guestsField(['capacity' => null, 'capacity_pools' => ['seats']]),
        seasonField(['select' => ['options' => [['id' => 'early', 'name' => 'Early bird', 'capacity_pools' => ['seats']]]]]),
    ], [$seats]);
    $answer = fn (array $data) => $this->postJson(route('forms.answer', $form->slug), $this->generateFormSubmissionData($form, array_merge(['dinner' => false, 'guests' => 0, 'season' => null], $data)));

    $answer(['dinner' => true, 'guests' => 2])->assertSuccessful();
    $answer(['season' => 'Early bird', 'guests' => 1])->assertStatus(422)
        ->assertJsonValidationErrors(['season' => '“Early bird” is no longer available.', 'guests' => 'No places are left.']);
    $answer(['season' => 'Early bird'])->assertSuccessful();

    $team = $this->getJson(route('open.forms.show', $form->slug))->assertSuccessful()->json();
    expect($team['settings']['capacity_pools'][0]['taken'])->toBe(4)
        ->and(servedField($team, 'dinner'))->toMatchArray(['full' => true, 'capacity_pools' => ['seats']])
        ->and(servedOption($team, 'season', 'Early bird'))->toMatchArray(['full' => true]);
});

it('limits the submissions choosing each day of a date field, its full days served', function () {
    $form = capacityForm($this, [dayField(['capacity' => 2, 'capacity_show_remaining' => true])]);
    $answer = fn ($day) => $this->postJson(route('forms.answer', $form->slug), $this->generateFormSubmissionData($form, ['day' => $day]));

    $answer('2026-12-20')->assertSuccessful();
    $answer('2026-12-20T00:00:00-07:00')->assertSuccessful();
    $answer('2026-12-20')->assertStatus(422)->assertJsonValidationErrors(['day' => 'No places are left on this day.']);
    $answer('2026-12-21')->assertSuccessful();

    $team = servedField($this->getJson(route('open.forms.show', $form->slug))->assertSuccessful()->json(), 'day');
    expect($team)->toMatchArray(['capacity' => 2, 'full' => false, 'full_dates' => ['2026-12-20'], 'taken_dates' => ['2026-12-20' => 2, '2026-12-21' => 1]]);

    auth()->logout();
    $served = servedField($this->getJson(route('forms.show', $form->slug))->assertSuccessful()->json(), 'day');
    expect($served)->toMatchArray(['full_dates' => ['2026-12-20'], 'remaining_dates' => ['days' => ['2026-12-20' => 0, '2026-12-21' => 1], 'other' => 2]])
        ->not->toHaveKeys(['capacity', 'taken_dates']);
});

it('counts shared places per day of a date field, a submission without a day taking none', function () {
    $boat = ['id' => 'boat', 'name' => 'Boat', 'capacity' => 2, 'per_date' => 'day'];
    $form = capacityForm($this, [
        dayField(),
        classField(['capacity_show_remaining' => true], ['capacity' => null, 'capacity_pools' => ['boat']]),
    ], [$boat]);
    $answer = fn ($day) => $this->postJson(route('forms.answer', $form->slug), $this->generateFormSubmissionData($form, ['day' => $day, 'class' => 'Saturday']));

    $answer('2026-12-20')->assertSuccessful();
    $answer('2026-12-20')->assertSuccessful();
    $answer('2026-12-20')->assertStatus(422)->assertJsonValidationErrors(['class' => '“Saturday” is no longer available on this day.']);
    $answer('2026-12-21')->assertSuccessful();
    $answer(null)->assertSuccessful();

    $team = $this->getJson(route('open.forms.show', $form->slug))->assertSuccessful()->json();
    expect($team['settings']['capacity_pools'][0])->toMatchArray(['taken' => 2, 'taken_dates' => ['2026-12-20' => 2, '2026-12-21' => 1]]);

    auth()->logout();
    $served = servedOption($this->getJson(route('forms.show', $form->slug))->assertSuccessful()->json(), 'class', 'Saturday');
    expect($served)->toMatchArray([
        'full' => false,
        'remaining' => 2,
        'full_on' => ['day' => ['2026-12-20']],
        'remaining_on' => ['day' => ['days' => ['2026-12-20' => 0, '2026-12-21' => 1], 'other' => 2]],
    ])->not->toHaveKey('capacity_pools');
});

it('lets an edit keep its place on its day, and refuses moving it to a full day', function () {
    $boat = ['id' => 'boat', 'name' => 'Boat', 'capacity' => 1, 'per_date' => 'day'];
    $form = capacityForm($this, [dayField(), classField([], ['capacity' => null, 'capacity_pools' => ['boat']])], [$boat]);
    takePlaces($form, ['day' => '2026-12-20', 'class' => 'Saturday']);
    takePlaces($form, ['day' => '2026-12-21', 'class' => 'Saturday']);
    [$first] = $form->submissions()->get();
    $edit = fn ($day) => (new StoreFormSubmissionJob($form, ['submission_id' => $first->id, 'day' => $day, 'class' => 'Saturday']))->handle();

    $edit('2026-12-20');
    expect(fn () => $edit('2026-12-21'))->toThrow(Illuminate\Validation\ValidationException::class);
    $edit('2026-12-22');
    expect($first->fresh()->data['day'])->toBe('2026-12-22');
});

it('does not store the counts served with checkbox, number and date fields', function () {
    $form = capacityForm($this, [dinnerField(), dayField(['capacity' => 3])]);
    takePlaces($form, ['dinner' => true, 'day' => '2026-12-20']);

    $team = $this->getJson(route('open.forms.show', $form->slug))->assertSuccessful()->json();
    $this->putJson(route('open.forms.update', $form->id), $team)->assertSuccessful();

    $stored = collect($form->fresh()->properties)->keyBy('id');
    expect($stored['dinner'])->toHaveKey('capacity', 2)->not->toHaveKeys(['full', 'taken'])
        ->and($stored['day'])->toHaveKey('capacity', 3)->not->toHaveKeys(['full', 'full_dates', 'taken_dates']);
});

it('rejects places of checkbox, number and date fields that are not valid', function (array $field, array $pools, string $error) {
    $form = capacityForm($this, []);
    $data = $form->toArray();
    $data['properties'][] = $field;
    $data['properties'][] = dayField(['id' => 'when']);
    $data['settings'] = array_merge($data['settings'] ?? [], ['capacity_pools' => $pools]);
    $index = count($data['properties']) - 2;

    $this->putJson(route('open.forms.update', $form->id), $data)
        ->assertStatus(422)
        ->assertJsonValidationErrors([str_replace('{field}', "properties.$index", $error)]);
})->with([
    'a negative checkbox capacity' => [dinnerField(['capacity' => -1]), [], '{field}.capacity'],
    'a number capacity given as text' => [guestsField(['capacity' => '5']), [], '{field}.capacity'],
    'a checkbox naming a pool the form does not have' => [dinnerField(['capacity_pools' => ['gone']]), [], '{field}.capacity_pools'],
    'places per day of a date with a time' => [dayField(['capacity' => 2, 'with_time' => true]), [], '{field}.capacity'],
    'places per day of a date range' => [dayField(['capacity' => 2, 'date_range' => true]), [], '{field}.capacity'],
    'a pool per day of a field that is no date' => [dinnerField(), [['id' => 'boat', 'name' => 'Boat', 'capacity' => 1, 'per_date' => 'dinner']], 'settings.capacity_pools.0.per_date'],
    'a pool per day of a date with a time' => [dayField(['with_time' => true]), [['id' => 'boat', 'name' => 'Boat', 'capacity' => 1, 'per_date' => 'day']], 'settings.capacity_pools.0.per_date'],
]);

it('counts a number the way it is validated, so "+5" takes five places', function () {
    $form = capacityForm($this, [guestsField()]);
    $answer = fn ($guests) => $this->postJson(route('forms.answer', $form->slug), $this->generateFormSubmissionData($form, ['guests' => $guests]));

    $answer('+5')->assertSuccessful();
    $answer(1)->assertStatus(422)->assertJsonValidationErrors(['guests' => 'No places are left.']);
    $answer(1e9)->assertStatus(422)->assertJsonValidationErrors(['guests' => 'No places are left.']);
});

it('refuses a date whose day takes places unless it starts with the day', function (array $field, array $pools) {
    $form = capacityForm($this, [$field, guestsField(['capacity' => null, 'capacity_pools' => $pools === [] ? null : ['boat']])], $pools);
    $answer = fn ($day) => $this->postJson(route('forms.answer', $form->slug), $this->generateFormSubmissionData($form, ['day' => $day, 'guests' => 1]));

    $answer('12/20/2026')->assertStatus(422)->assertJsonValidationErrors(['day']);
    $answer('December 20 2026')->assertStatus(422)->assertJsonValidationErrors(['day']);
    $answer('2026-12-20')->assertSuccessful();
})->with([
    'places per day' => [dayField(['capacity' => 3]), []],
    'shared places counted per day of it' => [dayField(), [['id' => 'boat', 'name' => 'Boat', 'capacity' => 3, 'per_date' => 'day']]],
]);

it('counts two options of the same name once, by the first that has places', function (?int $first) {
    $form = capacityForm($this, [classField([], ['capacity' => $first])]);
    $form->properties = collect($form->properties)->map(function ($property) {
        if (($property['id'] ?? null) === 'class') {
            $property['select']['options'][] = ['id' => 'sat2', 'name' => 'Saturday', 'capacity' => 2];
        }

        return $property;
    })->all();
    $form->save();
    $answer = fn () => $this->postJson(route('forms.answer', $form->slug), $this->generateFormSubmissionData($form, ['class' => 'Saturday']));

    $answer()->assertSuccessful();
    $answer()->assertSuccessful();
    $answer()->assertStatus(422)->assertJsonValidationErrors(['class']);
})->with(['both with places' => [2], 'the first without' => [null]]);

it('drops the places a field keeps after its type is changed, and never serves them', function () {
    $form = capacityForm($this, [guestsField()], [['id' => 'boat', 'name' => 'Boat', 'capacity' => 3]]);
    takePlaces($form, ['guests' => 2]);
    $team = $this->getJson(route('open.forms.show', $form->slug))->assertSuccessful()->json();
    $guests = collect($team['properties'])->search(fn ($property) => $property['id'] === 'guests');
    $team['properties'][$guests] = array_merge($team['properties'][$guests], ['type' => 'text', 'capacity_pools' => ['boat']]);

    // As stored before this was dropped: a text field still naming places
    $form->properties = $team['properties'];
    $form->save();
    auth()->logout();
    $served = servedField($this->getJson(route('forms.show', $form->slug))->assertSuccessful()->json(), 'guests');
    expect($served)->not->toHaveKeys(['capacity', 'capacity_pools', 'taken', 'full']);

    $this->actingAs($form->creator);
    $this->putJson(route('open.forms.update', $form->id), $team)->assertSuccessful();
    $stored = collect($form->fresh()->properties)->firstWhere('id', 'guests');
    expect($stored)->not->toHaveKeys(['capacity', 'capacity_pools', 'taken', 'full']);
});

<?php

use App\Jobs\Form\StoreFormSubmissionJob;
use App\Models\Forms\FormSubmission;
use App\Service\Forms\FormSubmissionProcessor;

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

it('takes submissions until an option is full, then refuses it and keeps the other answers to choose again', function () {
    $form = capacityForm($this, [classField()]);
    $answer = fn ($class) => $this->postJson(route('forms.answer', $form->slug), $this->generateFormSubmissionData($form, ['class' => $class]));

    $answer('Saturday')->assertSuccessful();
    $answer('Saturday')->assertSuccessful();
    $answer('Saturday')->assertStatus(422)->assertJsonValidationErrors(['class' => '“Saturday” is no longer available.']);
    $answer('Sunday')->assertSuccessful();

    expect($form->submissions()->count())->toBe(3);
});

it('counts each ticked option of a multi-select, only completed submissions, and frees a place on deletion', function () {
    $form = capacityForm($this, [daysField()]);
    takePlaces($form, ['days' => ['Monday']], 1, FormSubmission::STATUS_PARTIAL);
    $answer = fn ($days) => $this->postJson(route('forms.answer', $form->slug), $this->generateFormSubmissionData($form, ['days' => $days]));

    $answer(['Monday', 'Tuesday'])->assertSuccessful();
    $answer(['Tuesday', 'Monday'])->assertStatus(422)->assertJsonValidationErrors(['days' => '“Monday” is no longer available.']);
    $answer(['Tuesday'])->assertSuccessful();

    $form->submissions()->where('status', FormSubmission::STATUS_COMPLETED)->whereJsonContains('data->days', 'Monday')->first()->delete();
    $answer(['Monday'])->assertSuccessful();
});

it('refuses a full option even when the request was checked before the last place went', function () {
    $form = capacityForm($this, [classField()]);
    takePlaces($form, ['class' => 'Saturday'], 2);

    $job = new StoreFormSubmissionJob($form, ['class' => 'Saturday']);
    expect(fn () => $job->handle())->toThrow(Illuminate\Validation\ValidationException::class);
    expect($form->submissions()->count())->toBe(2);
});

it('lets a respondent edit their submission keeping their place, and the team go over a capacity', function () {
    $form = capacityForm($this, [classField()]);
    takePlaces($form, ['class' => 'Saturday'], 2);
    [$first] = $form->submissions()->get();
    $partial = $form->submissions()->create(['data' => ['class' => 'Saturday'], 'status' => FormSubmission::STATUS_PARTIAL]);

    (new StoreFormSubmissionJob($form, ['submission_id' => $first->id, 'class' => 'Saturday']))->handle();

    $completing = new StoreFormSubmissionJob($form, ['submission_id' => $partial->id, 'class' => 'Saturday']);
    expect(fn () => $completing->handle())->toThrow(Illuminate\Validation\ValidationException::class);

    $team = new StoreFormSubmissionJob($form, ['submission_id' => $partial->id, 'class' => 'Saturday']);
    $team->allowCompletedUpdate = true;
    $team->handle();

    expect($form->submissions()->where('status', FormSubmission::STATUS_COMPLETED)->count())->toBe(3);
});

it('serves respondents whether an option is full and the places left when shown, never the capacity', function () {
    $form = capacityForm($this, [classField(['capacity_show_remaining' => true]), daysField()]);
    takePlaces($form, ['class' => 'Saturday', 'days' => ['Monday', 'Tuesday']]);
    auth()->logout();

    $served = $this->getJson(route('forms.show', $form->slug))->assertSuccessful()->json();

    expect(servedOption($served, 'class', 'Saturday'))->toMatchArray(['full' => false, 'remaining' => 1])->not->toHaveKeys(['capacity', 'taken'])
        ->and(servedOption($served, 'class', 'Sunday'))->not->toHaveKeys(['full', 'remaining'])
        ->and(servedOption($served, 'days', 'Monday'))->toMatchArray(['full' => true])->not->toHaveKeys(['capacity', 'remaining', 'taken'])
        ->and(servedOption($served, 'days', 'Tuesday'))->toMatchArray(['full' => false]);
});

it('serves the form\'s team the capacity and places taken, and does not save the counts back', function () {
    $form = capacityForm($this, [classField()]);
    takePlaces($form, ['class' => 'Saturday'], 3);

    $served = $this->getJson(route('open.forms.show', $form->slug))->assertSuccessful()->json();
    expect(servedOption($served, 'class', 'Saturday'))->toMatchArray(['capacity' => 2, 'taken' => 3, 'full' => true]);

    $this->putJson(route('open.forms.update', $form->id), $served)->assertSuccessful();
    expect(servedOption($form->fresh()->toArray(), 'class', 'Saturday'))->toMatchArray(['capacity' => 2])->not->toHaveKeys(['full', 'taken', 'remaining']);
});

it('keeps the counts served with the form until a submission of the form is saved or deleted', function () {
    $form = capacityForm($this, [classField(['capacity_show_remaining' => true])]);
    auth()->logout();
    $remaining = fn () => servedOption($this->getJson(route('forms.show', $form->slug))->assertSuccessful()->json(), 'class', 'Saturday')['remaining'];

    expect($remaining())->toBe(2);
    // Stored without the model's events: the counts kept stay as they were
    \Illuminate\Support\Facades\DB::table('form_submissions')->insert([
        'form_id' => $form->id, 'data' => json_encode(['class' => 'Saturday']), 'status' => FormSubmission::STATUS_COMPLETED,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    expect($remaining())->toBe(2);

    takePlaces($form, ['class' => 'Saturday']);
    expect($remaining())->toBe(0);

    $form->submissions()->latest('id')->first()->delete();
    expect($remaining())->toBe(1);

    $form->submissions()->first()->update(['data' => ['class' => 'Sunday']]);
    expect($remaining())->toBe(2);
});

it('rejects capacity settings that are not valid', function (array $field, string $error) {
    $form = capacityForm($this, []);
    $data = $form->toArray();
    $data['properties'][] = $field;

    $this->putJson(route('open.forms.update', $form->id), $data)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['properties.' . (count($data['properties']) - 1) . ".$error"]);
})->with([
    'a negative capacity' => [classField([], ['capacity' => -1]), 'select.options.0.capacity'],
    'a capacity that is not a whole number' => [classField([], ['capacity' => 1.5]), 'select.options.0.capacity'],
    'an unknown full state' => [classField(['capacity_full_state' => 'gone']), 'capacity_full_state'],
    'places on a field whose id is only digits' => [classField(['id' => '123']), 'id'],
]);

it('stores a form with option capacities right away instead of queueing it', function () {
    $form = capacityForm($this, [classField()]);

    expect(app(FormSubmissionProcessor::class)->shouldProcessSynchronously($form))->toBeTrue();
});

it('refuses a full option typed as Other in other letters', function () {
    $form = capacityForm($this, [classField(['allow_creation' => true], ['capacity' => 1])]);
    takePlaces($form, ['class' => 'Saturday']);
    $answer = fn ($class) => $this->postJson(route('forms.answer', $form->slug), $this->generateFormSubmissionData($form, ['class' => $class]));

    $answer('saturday')->assertStatus(422)->assertJsonValidationErrors(['class' => '“Saturday” is no longer available.']);
    $answer('Saturday afternoon')->assertSuccessful();
});

it('saves an Other answer naming a limited option as that option, so it takes a place', function () {
    $form = capacityForm($this, [classField(['allow_creation' => true], ['capacity' => 1])]);
    $answer = fn ($class) => $this->postJson(route('forms.answer', $form->slug), $this->generateFormSubmissionData($form, ['class' => $class]));

    $answer(' saturday ')->assertSuccessful();

    expect($form->submissions()->first()->data['class'])->toBe('Saturday');
    $answer('Saturday')->assertStatus(422);
});

it('does not serve the capacity of options kept at the field\'s root', function () {
    $field = classField();
    $field['options'] = $field['select']['options'];
    unset($field['select']);
    $form = capacityForm($this, [$field]);
    takePlaces($form, ['class' => 'Saturday'], 2);
    auth()->logout();

    $served = $this->getJson(route('forms.show', $form->slug))->assertSuccessful()->json();
    $saturday = collect(collect($served['properties'])->firstWhere('id', 'class')['options'])->firstWhere('name', 'Saturday');
    expect($saturday)->toMatchArray(['full' => true])->not->toHaveKeys(['capacity', 'taken']);
});

it('leaves the counts out of what is stored or copied into a template', function () {
    $properties = [
        ['id' => 'a', 'type' => 'select', 'select' => ['options' => [['name' => 'X', 'capacity' => 1, 'full' => true, 'taken' => 4, 'remaining' => 0]]]],
        ['id' => 'b', 'type' => 'multi_select', 'options' => [['name' => 'Y', 'taken' => 2]]],
    ];

    expect(\App\Service\Forms\FormOptionCapacity::withoutCounts([['id' => 'c', 'type' => ['select'], 'options' => 'x'], ['id' => 'd', 'type' => '*', 'x' => ['y' => 1]]]))
        ->toBe([['id' => 'c', 'type' => ['select'], 'options' => 'x'], ['id' => 'd', 'type' => '*', 'x' => ['y' => 1]]]);
    expect(\App\Service\Forms\FormOptionCapacity::withoutCounts($properties))->toBe([
        ['id' => 'a', 'type' => 'select', 'select' => ['options' => [['name' => 'X', 'capacity' => 1]]]],
        ['id' => 'b', 'type' => 'multi_select', 'options' => [['name' => 'Y']]],
    ]);
});

it('tells the respondent whether the submission they open was completed', function () {
    $user = $this->actingAsProUser();
    $form = $this->createForm($user, $this->createUserWorkspace($user), ['editable_submissions' => true]);
    $form->update(['properties' => [classField()]]);
    takePlaces($form, ['class' => 'Saturday']);
    $submission = $form->submissions()->first();
    auth()->logout();

    $identifier = \App\Service\Forms\SubmissionUrlService::getSubmissionIdentifier($submission);

    $this->getJson(route('forms.fetchSubmission', [$form->slug, $identifier]))
        ->assertSuccessful()
        ->assertJsonPath('status', 'completed')
        ->assertJsonPath('data.class', 'Saturday');
});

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

it('lets options share the places of a pool, one each, and keeps a place when the answer changes', function () {
    $form = capacityForm($this, [seasonField()], [seasonPool()]);
    $answer = fn ($season) => $this->postJson(route('forms.answer', $form->slug), $this->generateFormSubmissionData($form, ['season' => $season]));

    $answer('Early bird')->assertSuccessful();
    $answer('Early bird')->assertStatus(422)->assertJsonValidationErrors(['season' => '“Early bird” is no longer available.']);
    $answer('Regular')->assertSuccessful();
    $answer('Regular')->assertStatus(422)->assertJsonValidationErrors(['season' => '“Regular” is no longer available.']);
    $answer('Summer')->assertSuccessful();

    $early = $form->submissions()->whereJsonContains('data->season', 'Early bird')->first();
    (new StoreFormSubmissionJob($form, ['submission_id' => $early->id, 'season' => 'Regular']))->handle();
    expect($early->fresh()->data['season'])->toBe('Regular');

    $early->delete();
    $answer('Early bird')->assertSuccessful();
});

it('takes a place in a pool for each of its options a multi-select ticks', function () {
    $form = capacityForm($this, [[
        'id' => 'months', 'name' => 'Months', 'type' => 'multi_select',
        'multi_select' => ['options' => [
            ['id' => 'jul', 'name' => 'July', 'capacity_pools' => ['summer']],
            ['id' => 'aug', 'name' => 'August', 'capacity_pools' => ['summer']],
        ]],
    ]], [['id' => 'summer', 'name' => 'Summer', 'capacity' => 3]]);
    $answer = fn ($months) => $this->postJson(route('forms.answer', $form->slug), $this->generateFormSubmissionData($form, ['months' => $months]));

    $answer(['July', 'August'])->assertSuccessful();
    $answer(['July', 'August'])->assertStatus(422)->assertJsonValidationErrors(['months' => '“July” is no longer available.']);
    $answer(['August'])->assertSuccessful();
    $answer(['July'])->assertStatus(422)->assertJsonValidationErrors(['months' => '“July” is no longer available.']);

    // With all three places taken, an edit keeps the places it has but takes no more
    $both = $form->submissions()->whereJsonContains('data->months', 'July')->first();
    $one = $form->submissions()->whereKeyNot($both->id)->first();
    $edit = fn ($submission, $months) => (new StoreFormSubmissionJob($form, ['submission_id' => $submission->id, 'months' => $months]))->handle();
    expect(fn () => $edit($one, ['July', 'August']))->toThrow(Illuminate\Validation\ValidationException::class);
    $edit($one, ['July']);
    expect($one->fresh()->data['months'])->toBe(['July']);

    // Unticking one frees its place
    $edit($both, ['August']);
    $edit($one, ['July', 'August']);
    expect($one->fresh()->data['months'])->toBe(['July', 'August']);
});

it('lets options of different fields take from the same pools, an option full when any of its pools is', function () {
    $form = capacityForm($this, [
        ['id' => 'program', 'name' => 'Program', 'type' => 'select', 'select' => ['options' => [
            ['id' => 'full', 'name' => 'Full season', 'capacity_pools' => ['july', 'august']],
            ['id' => 'summer', 'name' => 'Summer pass'],
        ]]],
        ['id' => 'months', 'name' => 'Months', 'type' => 'multi_select', 'multi_select' => ['options' => [
            ['id' => 'jul', 'name' => 'July', 'capacity_pools' => ['july']],
            ['id' => 'aug', 'name' => 'August', 'capacity_pools' => ['august']],
        ]]],
    ], [['id' => 'july', 'name' => 'July boat', 'capacity' => 3], ['id' => 'august', 'name' => 'August boat', 'capacity' => 4]]);
    $answer = fn (array $data) => $this->postJson(route('forms.answer', $form->slug), $this->generateFormSubmissionData($form, $data));
    takePlaces($form, ['program' => 'Full season'], 2);

    $answer(['program' => 'Summer pass', 'months' => ['July', 'August']])->assertSuccessful();
    $answer(['program' => 'Summer pass', 'months' => ['July']])->assertStatus(422)
        ->assertJsonValidationErrors(['months' => '“July” is no longer available.']);
    $answer(['program' => 'Full season'])->assertStatus(422)
        ->assertJsonValidationErrors(['program' => '“Full season” is no longer available.']);
    $answer(['program' => 'Summer pass', 'months' => ['August']])->assertSuccessful();

    $served = $this->getJson(route('open.forms.show', $form->slug))->assertSuccessful()->json();
    expect(servedOption($served, 'program', 'Full season')['full'])->toBeTrue()
        ->and(servedOption($served, 'months', 'August')['full'])->toBeTrue()
        ->and(collect($served['settings']['capacity_pools'])->pluck('taken', 'id')->all())->toBe(['july' => 3, 'august' => 4]);
});

it('serves the team each pool with its places taken, respondents no pools, and does not save the counts back', function () {
    $form = capacityForm($this, [seasonField(['capacity_show_remaining' => true])], [seasonPool()]);
    takePlaces($form, ['season' => 'Early bird']);

    $team = $this->getJson(route('open.forms.show', $form->slug))->assertSuccessful()->json();
    expect($team['settings']['capacity_pools'])->toBe([array_merge(seasonPool(), ['taken' => 1])])
        ->and(servedOption($team, 'season', 'Early bird'))->toMatchArray(['full' => true, 'remaining' => 0, 'taken' => 1, 'capacity' => 1, 'capacity_pools' => ['season']])
        ->and(servedOption($team, 'season', 'Regular'))->toMatchArray(['full' => false, 'remaining' => 1])->not->toHaveKey('taken');

    $this->putJson(route('open.forms.update', $form->id), $team)->assertSuccessful();
    expect($form->fresh()->settings['capacity_pools'])->toBe([seasonPool()]);

    auth()->logout();
    takePlaces($form, ['season' => 'Regular']);
    $served = $this->getJson(route('forms.show', $form->slug))->assertSuccessful()->json();
    expect($served['settings'])->not->toHaveKey('capacity_pools')
        ->and(servedOption($served, 'season', 'Regular'))->toMatchArray(['full' => true, 'remaining' => 0])->not->toHaveKeys(['taken', 'capacity_pools'])
        ->and(servedOption($served, 'season', 'Summer'))->not->toHaveKeys(['full', 'remaining']);
});

it('ignores a pool an option names that the form does not have, or that has no limit', function (array $pools) {
    $form = capacityForm($this, [seasonField()], $pools);
    auth()->logout();

    $served = $this->getJson(route('forms.show', $form->slug))->assertSuccessful()->json();
    expect(servedOption($served, 'season', 'Regular'))->not->toHaveKeys(['full', 'capacity_pools']);
    $this->postJson(route('forms.answer', $form->slug), $this->generateFormSubmissionData($form, ['season' => 'Regular']))->assertSuccessful();
})->with(['a pool the form does not have' => [[]], 'a pool without a limit' => [[['id' => 'season', 'name' => 'Season', 'capacity' => null]]]]);

it('counts the places a pool without a limit has taken, for the team, and serves respondents none of its ids', function () {
    $pool = ['id' => 'boat', 'name' => 'Boat', 'capacity' => null];
    $form = capacityForm($this, [[
        'id' => 'taster', 'name' => 'Taster', 'type' => 'select',
        'select' => ['options' => [['id' => 'one', 'name' => 'One evening', 'capacity_pools' => ['boat']]]],
    ]], [$pool]);
    takePlaces($form, ['taster' => 'One evening'], 2);

    $team = $this->getJson(route('open.forms.show', $form->slug))->assertSuccessful()->json();
    expect($team['settings']['capacity_pools'])->toBe([array_merge($pool, ['taken' => 2])]);

    auth()->logout();
    $served = $this->getJson(route('forms.show', $form->slug))->assertSuccessful()->json();
    expect(servedOption($served, 'taster', 'One evening'))->not->toHaveKeys(['capacity_pools', 'full']);
});

it('duplicates a form with shared places, and saves its fields without its settings', function () {
    $form = capacityForm($this, [seasonField()], [seasonPool()]);

    $copy = $this->postJson(route('open.forms.duplicate', $form->id))->assertSuccessful()->json('new_form');
    expect($copy['settings']['capacity_pools'])->toBe([array_merge(seasonPool(), ['taken' => 0])])
        ->and(servedOption($copy, 'season', 'Regular')['capacity_pools'])->toBe(['season']);

    $data = $form->fresh()->toArray();
    unset($data['settings']);
    $this->putJson(route('open.forms.update', $form->id), $data)->assertSuccessful();
    expect($form->fresh()->settings['capacity_pools'])->toBe([seasonPool()]);
});

it('serves respondents no pools an option names that the form does not have', function () {
    $form = capacityForm($this, [[
        'id' => 'taster', 'name' => 'Taster', 'type' => 'select',
        'select' => ['options' => [['id' => 'one', 'name' => 'One evening', 'capacity_pools' => ['gone']]]],
    ]]);
    auth()->logout();

    $served = $this->getJson(route('forms.show', $form->slug))->assertSuccessful()->json();
    expect(servedOption($served, 'taster', 'One evening'))->not->toHaveKey('capacity_pools');
});

it('rejects shared places that are not valid in a form an agent writes', function () {
    $definitions = app(\App\Service\Forms\AgentFormDefinition::class);
    $definition = $definitions->defaults();
    $definition['settings'] = ['capacity_pools' => [['id' => 'boat', 'name' => 'Boat', 'capacity' => '5']]];

    try {
        $definitions->validate($definition);
        $errors = [];
    } catch (\Illuminate\Validation\ValidationException $e) {
        $errors = $e->errors();
    }
    expect($errors)->toHaveKey('settings.capacity_pools.0.capacity');
});

it('rejects shared places that are not valid', function (array $field, array $pools, string $error) {
    $form = capacityForm($this, []);
    $data = $form->toArray();
    $data['properties'][] = $field;
    $data['settings'] = array_merge($data['settings'] ?? [], ['capacity_pools' => $pools]);
    $index = count($data['properties']) - 1;

    $this->putJson(route('open.forms.update', $form->id), $data)
        ->assertStatus(422)
        ->assertJsonValidationErrors([str_replace('{field}', "properties.$index", $error)]);
})->with([
    'a negative pool capacity' => [classField(), [['id' => 'a', 'name' => 'A', 'capacity' => -1]], 'settings.capacity_pools.0.capacity'],
    'a pool capacity given as text' => [classField(), [['id' => 'a', 'name' => 'A', 'capacity' => '5']], 'settings.capacity_pools.0.capacity'],
    'a pool id with other characters' => [classField(), [['id' => 'a b', 'name' => 'A', 'capacity' => 1]], 'settings.capacity_pools.0.id'],
    'two pools with one id' => [classField(), [seasonPool(), seasonPool()], 'settings.capacity_pools.1.id'],
    'an option naming a pool the form does not have' => [seasonField(), [], '{field}.select.options.0.capacity_pools'],
    'an option naming a pool twice' => [classField([], ['capacity_pools' => ['season', 'season']]), [seasonPool()], '{field}.select.options.0.capacity_pools'],
    'pools on a field whose id is only digits' => [seasonField(['id' => '42']), [seasonPool()], '{field}.id'],
]);

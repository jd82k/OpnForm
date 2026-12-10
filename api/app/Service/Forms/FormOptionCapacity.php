<?php

namespace App\Service\Forms;

use App\Models\Forms\Form;
use App\Models\Forms\FormSubmission;

/**
 * Places: how many completed submissions may take something on the form. Partial submissions take
 * no place; deleting a submission frees its places; the counts are made from the stored answers.
 * The form's team may go over any of them.
 *
 * What takes places ("takers"):
 * - an option of a select or multi-select, once for each submission that chooses it. A full option
 *   is closed or hidden, as the field sets (capacity_full_state), whatever its logic rule says: a
 *   rule can make a full option stricter but never open it again (see FormOptionStates);
 * - a checkbox (or toggle) field, once for each submission that ticks it. A full one is greyed out;
 * - a number field, as many as the number answered, which must then be a whole number of at least 0.
 * A taker has its own "capacity" (empty for no limit: on the option, or on the checkbox or number
 * field) and may take from places shared by the form ("capacity_pools", as quotas are in ticketing
 * software such as pretix): the form's settings list them, each with an "id", a "name", a "capacity"
 * (empty for no limit) and, to count each day apart, "per_date": a date field without a time or a
 * range, whose answer says which day a submission takes its places on (none without an answer). A
 * taker lists the ids of the pools it takes from in its own "capacity_pools". It is full when its own
 * places or those of any of its pools are taken.
 * A date field without a time or a range may also have a "capacity" of its own: how many submissions
 * may choose each day. Its full days cannot be chosen.
 *
 * Fields with places may set "capacity_full_note" (shown next to a full option or checkbox, "Full" by
 * default), "capacity_show_remaining" and "capacity_remaining_text" ("{count}" stands for the places
 * left); a select or multi-select also "capacity_full_state" (closed, the default, or hidden).
 *
 * A submission being edited keeps the places it has: it is refused only where it takes more than it
 * had (another option, a bigger number, another day) and the places are not there.
 *
 * The form is served with each taker's "full", its "remaining" places when the field shows them (the
 * fewest left of its own and its pools'), and for pools counted per day the days it is full on
 * ("full_on") and the places left on each ("remaining_on"), by date field; a date field with places
 * its full days ("full_dates") and the places left on each ("remaining_dates"). The form's team also
 * gets "taken" (a taker's own places), "taken_dates" (a date field's) and each pool's "taken" (on its
 * busiest day for one counted per day, with "taken_dates"); respondents get neither capacities nor
 * pools. Those counts are kept for a minute, as the form's submissions count is, and forgotten when a
 * submission of the form is saved or deleted (ForgetOptionCapacityCounts). A submission is checked
 * against counts made anew, with the form locked (fullAnswers).
 */
class FormOptionCapacity
{
    /** How long the counts served with the form are kept, at most. */
    private const SERVED_COUNTS_SECONDS = 60;

    /** Where the form's settings list its pools, and a taker the pools it takes from. */
    public const POOLS = 'capacity_pools';

    /** The rules for the pools in a form's settings, wherever a form is saved. */
    public const POOL_RULES = [
        'settings.capacity_pools' => ['sometimes', 'array', 'max:50'],
        'settings.capacity_pools.*' => ['array'],
        'settings.capacity_pools.*.id' => ['required', 'string', 'distinct', 'regex:/^[A-Za-z0-9_-]{1,64}$/'],
        'settings.capacity_pools.*.name' => ['nullable', 'string', 'max:255'],
        'settings.capacity_pools.*.capacity' => ['present', 'nullable', 'integer:strict', 'min:0'],
        'settings.capacity_pools.*.per_date' => ['sometimes', 'nullable', 'string', 'max:255'],
    ];

    /** The field types whose own answer takes places (not by option). */
    public const FIELD_TAKERS = ['checkbox', 'number'];

    /** The types of field that are served counts of their own: the takers, and date fields. */
    private const PLACE_TYPES = ['checkbox', 'number', 'date'];

    /** What serve() adds to an option or a field. */
    private const COUNT_KEYS = ['full', 'remaining', 'taken', 'full_on', 'remaining_on', 'full_dates', 'remaining_dates', 'taken_dates'];

    /** The option's, the field's or the pool's capacity, or null without one. */
    public static function capacity(mixed $item): ?int
    {
        $capacity = is_array($item) ? ($item['capacity'] ?? null) : null;

        return is_int($capacity) && $capacity >= 0 ? $capacity : null;
    }

    /**
     * The pools of the form's settings, those without a capacity (no limit) too: capacity by pool id.
     *
     * @return array<string, int|null>
     */
    public static function allPools(mixed $settings): array
    {
        return array_map(fn (array $pool) => $pool['capacity'], self::poolSettings($settings));
    }

    /**
     * The pools of the form's settings: capacity and date field (null unless counted per day) by id.
     *
     * @return array<string, array{capacity: int|null, date: string|null}>
     */
    public static function poolSettings(mixed $settings): array
    {
        $list = is_array($settings) && is_array($settings[self::POOLS] ?? null) ? $settings[self::POOLS] : [];
        $pools = [];
        foreach ($list as $pool) {
            if (is_array($pool) && self::isPoolId($pool['id'] ?? null)) {
                $date = $pool['per_date'] ?? null;
                $pools[$pool['id']] = ['capacity' => self::capacity($pool), 'date' => is_string($date) && $date !== '' ? $date : null];
            }
        }

        return $pools;
    }

    public static function isPoolId(mixed $id): bool
    {
        return is_string($id) && (bool) preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id);
    }

    /**
     * The ids of the pools given that the option or field takes places from.
     *
     * @param  array<string, mixed>  $pools  By pool id
     * @return string[]
     */
    public static function optionPools(mixed $item, array $pools): array
    {
        $ids = is_array($item) && is_array($item[self::POOLS] ?? null) ? $item[self::POOLS] : [];

        return array_values(array_unique(array_filter($ids, fn ($id) => is_string($id) && array_key_exists($id, $pools))));
    }

    /** Whether the field is a date field that can count days: without a time or a range. */
    public static function isDayField(mixed $property): bool
    {
        return is_array($property) && ($property['type'] ?? null) === 'date'
            && ($property['date_range'] ?? false) !== true && ($property['with_time'] ?? false) !== true;
    }

    /**
     * Whether the date field's answers take places by their day: it has places per day, or shared
     * places are counted per day of it. Its answer must then start with the day (yyyy-mm-dd).
     */
    public static function countsDays(mixed $property, mixed $settings): bool
    {
        if (!self::isDayField($property)) {
            return false;
        }
        if (self::capacity($property) !== null) {
            return true;
        }
        foreach (self::poolSettings($settings) as $pool) {
            if ($pool['date'] === ($property['id'] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /** Whether the checkbox or number field's answers take places: a number's must then be whole. */
    public static function takesPlaces(mixed $property, mixed $settings): bool
    {
        return is_array($property) && in_array($property['type'] ?? null, self::FIELD_TAKERS, true)
            && (self::capacity($property) !== null || self::optionPools($property, self::allPools($settings)) !== []);
    }

    public static function formHasCapacity(Form $form): bool
    {
        $plan = self::plan($form);

        return $plan['takers'] !== [] || $plan['days'] !== [] || self::hasPoolIds($form);
    }

    /** Whether any option or field names a pool, even one the form no longer has. */
    private static function hasPoolIds(Form $form): bool
    {
        foreach ($form->properties ?? [] as $property) {
            if (!is_array($property)) {
                continue;
            }
            if (in_array($property['type'] ?? null, self::FIELD_TAKERS, true)
                && is_array($property[self::POOLS] ?? null) && $property[self::POOLS] !== []) {
                return true;
            }
            foreach (FormOptionStates::options($property) as $option) {
                if (is_array($option) && is_array($option[self::POOLS] ?? null) && $option[self::POOLS] !== []) {
                    return true;
                }
            }
        }

        return false;
    }

    /** The state of a full option of this field. */
    public static function fullState(array $property): string
    {
        return ($property['capacity_full_state'] ?? null) === FormOptionStates::HIDDEN
            ? FormOptionStates::HIDDEN
            : FormOptionStates::CLOSED;
    }

    /**
     * What takes places on the form, and how many each may take:
     * - pools: capacity and date field by id; those counted per day by a field that is not a date
     *   field of the form that can count days are left out (they limit nothing);
     * - takers: each option or field that takes places, with its field id, its option name (null for
     *   a field), the field's type, its own capacity and the ids of its pools;
     * - days: the capacity of each date field with places per day, by field id;
     * - names: the names of the options that take places, by field id, for answers of their own (Other);
     * - other: the ids of the fields with Other.
     */
    private static function plan(Form $form): array
    {
        $properties = array_values(array_filter($form->properties ?? [], fn ($property) => is_array($property)
            && is_string($property['id'] ?? null) && $property['id'] !== ''));
        $dayFields = [];
        foreach ($properties as $property) {
            if (self::isDayField($property)) {
                $dayFields[$property['id']] = true;
            }
        }
        $pools = array_filter(self::poolSettings($form->settings), fn (array $pool) => $pool['date'] === null || isset($dayFields[$pool['date']]));

        $plan = ['pools' => $pools, 'takers' => [], 'days' => [], 'names' => [], 'other' => []];
        foreach ($properties as $property) {
            $fieldId = $property['id'];
            $type = $property['type'] ?? null;
            if (in_array($type, ['select', 'multi_select'], true)) {
                // An answer names an option: of two with the same name, the places of the first that has any count
                $seen = [];
                foreach (FormOptionStates::options($property) as $option) {
                    if (!is_array($option) || !self::isName($option['name'] ?? null) || isset($seen[(string) $option['name']])) {
                        continue;
                    }
                    $taker = ['field' => $fieldId, 'option' => (string) $option['name'], 'type' => $type,
                        'capacity' => self::capacity($option), 'pools' => self::optionPools($option, $pools)];
                    if ($taker['capacity'] !== null || $taker['pools'] !== []) {
                        $seen[$taker['option']] = true;
                        $plan['takers'][] = $taker;
                        $plan['names'][$fieldId][] = $taker['option'];
                    }
                }
                if (FormOptionStates::allowsOther($property)) {
                    $plan['other'][$fieldId] = true;
                }
            } elseif (in_array($type, self::FIELD_TAKERS, true)) {
                $taker = ['field' => $fieldId, 'option' => null, 'type' => $type,
                    'capacity' => self::capacity($property), 'pools' => self::optionPools($property, $pools)];
                if ($taker['capacity'] !== null || $taker['pools'] !== []) {
                    $plan['takers'][] = $taker;
                }
            } elseif (isset($dayFields[$fieldId]) && self::capacity($property) !== null) {
                $plan['days'][$fieldId] = self::capacity($property);
            }
        }
        foreach ($plan['names'] as $fieldId => $names) {
            $plan['names'][$fieldId] = array_values(array_unique($names));
        }

        return $plan;
    }

    /**
     * The places the answers take, by what they count against (see key()), and by taker (its index
     * in the plan, or "day:" and the field id) the places each of them takes there.
     *
     * @return array{total: array<string, int>, by: array<string, array<string, int>>}
     */
    private static function demand(array $plan, array $data): array
    {
        $total = [];
        $by = [];
        $add = function (string $taker, string $key, int $amount) use (&$total, &$by): void {
            $total[$key] = ($total[$key] ?? 0) + $amount;
            $by[$taker][$key] = ($by[$taker][$key] ?? 0) + $amount;
        };
        $answers = [];
        foreach ($plan['takers'] as $index => $taker) {
            $fieldId = $taker['field'];
            if ($taker['option'] !== null) {
                $answers[$fieldId] ??= self::optionAnswers($plan, $fieldId, $data[$fieldId] ?? null);
                $amount = in_array($taker['option'], $answers[$fieldId], true) ? 1 : 0;
            } else {
                $amount = $taker['type'] === 'checkbox' ? (self::isTicked($data[$fieldId] ?? null) ? 1 : 0) : self::wholeNumber($data[$fieldId] ?? null);
            }
            if ($amount === 0) {
                continue;
            }
            if ($taker['capacity'] !== null) {
                $add((string) $index, self::key('own', $fieldId, $taker['option'] ?? ''), $amount);
            }
            foreach ($taker['pools'] as $poolId) {
                $dateField = $plan['pools'][$poolId]['date'];
                if ($dateField === null) {
                    $add((string) $index, self::key('pool', $poolId), $amount);
                } elseif (($day = self::day($data[$dateField] ?? null)) !== null) {
                    $add((string) $index, self::key('pool', $poolId, $day), $amount);
                }
            }
        }
        foreach ($plan['days'] as $fieldId => $capacity) {
            if (($day = self::day($data[$fieldId] ?? null)) !== null) {
                $add('day:'.$fieldId, self::key('day', $fieldId, $day), 1);
            }
        }

        return ['total' => $total, 'by' => $by];
    }

    /**
     * What places are counted against: a taker's own ("own", field id, option name or ""), a date
     * field's day ("day", field id, date) or a pool ("pool", pool id, and the date if per day).
     */
    private static function key(string ...$parts): string
    {
        return json_encode($parts);
    }

    /** How many places may be taken against the key, null for no limit. */
    private static function keyCapacity(array $plan, string $key): ?int
    {
        [$kind, $id, $detail] = array_pad(json_decode($key, true), 3, null);
        if ($kind === 'day') {
            return $plan['days'][$id] ?? null;
        }
        if ($kind === 'pool') {
            return $plan['pools'][$id]['capacity'] ?? null;
        }
        foreach ($plan['takers'] as $taker) {
            if ($taker['field'] === $id && ($taker['option'] ?? '') === $detail) {
                return $taker['capacity'];
            }
        }

        return null;
    }

    /**
     * How many places completed submissions take, but the one given, by what they count against.
     *
     * @return array<string, int>
     */
    private static function tally(array $plan, Form $form, ?int $exceptSubmissionId): array
    {
        $tally = [];
        FormSubmission::query()
            ->where('form_id', $form->id)
            ->where('status', FormSubmission::STATUS_COMPLETED)
            ->when($exceptSubmissionId, fn ($query) => $query->whereKeyNot($exceptSubmissionId))
            ->select(['id', 'data'])
            ->lazyById(500)
            ->each(function (FormSubmission $submission) use ($plan, &$tally) {
                foreach (self::demand($plan, is_array($submission->data) ? $submission->data : [])['total'] as $key => $amount) {
                    $tally[$key] = ($tally[$key] ?? 0) + $amount;
                }
            });

        return $tally;
    }

    /** The counts served with the form, kept for a minute or until a submission of the form changes. */
    private static function servedTally(array $plan, Form $form): array
    {
        if ($plan['takers'] === [] && $plan['days'] === []) {
            return [];
        }

        return $form->remember(self::countsKey($plan), self::SERVED_COUNTS_SECONDS, fn () => self::tally($plan, $form, null));
    }

    /** Forget the counts served with the form, as one of its submissions changed. */
    public static function forgetCounts(Form $form): void
    {
        $plan = self::plan($form);
        if ($plan['takers'] !== [] || $plan['days'] !== []) {
            $form->forget(self::countsKey($plan));
        }
    }

    /**
     * What the counts are of: what takes places, not the form's whole fields, so that the counts
     * serve() adds to them do not change it.
     */
    private static function countsKey(array $plan): string
    {
        return 'option_capacity_counts.'.md5(json_encode($plan));
    }

    /**
     * The form's fields as served: each taker with whether it is full, the places left when the field
     * shows them, and the same by day for pools counted per day; each date field with places its full
     * days; for the form's team how many places each has taken. Capacities and pools only for the team.
     */
    public static function serve(Form $form, array $properties, bool $forTeam): array
    {
        $plan = self::plan($form);
        $tally = self::servedTally($plan, $form);
        $byField = [];
        foreach ($plan['takers'] as $taker) {
            $byField[$taker['field']][$taker['option'] ?? ''] = $taker;
        }

        foreach ($properties as &$property) {
            if (!is_array($property) || !is_string($property['id'] ?? null)) {
                continue;
            }
            $fieldId = $property['id'];
            $showRemaining = ($property['capacity_show_remaining'] ?? false) === true;
            if (isset($plan['days'][$fieldId])) {
                $property = array_merge($property, self::servedDays($plan, $tally, $fieldId, $showRemaining, $forTeam));

                continue;
            }
            if (!isset($byField[$fieldId])) {
                continue;
            }
            if (in_array($property['type'] ?? null, self::FIELD_TAKERS, true)) {
                $property = array_merge($property, self::servedTaker($plan, $tally, $byField[$fieldId][''], $showRemaining, $forTeam));

                continue;
            }
            // Where FormOptionStates::options() reads them: under the type, or at the field's root
            $path = isset($property[$property['type']]['options']) ? [$property['type'], 'options'] : ['options'];
            $options = data_get($property, implode('.', $path));
            if (!is_array($options)) {
                continue;
            }
            foreach ($options as $i => $option) {
                $name = is_array($option) && self::isName($option['name'] ?? null) ? (string) $option['name'] : null;
                if ($name !== null && isset($byField[$fieldId][$name])) {
                    $options[$i] = array_merge($option, self::servedTaker($plan, $tally, $byField[$fieldId][$name], $showRemaining, $forTeam));
                }
            }
            data_set($property, implode('.', $path), $options);
        }
        unset($property);

        return $forTeam ? $properties : self::withoutLimits($properties);
    }

    /** What serve() adds to a taker. */
    private static function servedTaker(array $plan, array $tally, array $taker, bool $showRemaining, bool $forTeam): array
    {
        $ownKey = self::key('own', $taker['field'], $taker['option'] ?? '');
        $left = [];
        $byDay = [];
        if ($taker['capacity'] !== null) {
            $left[] = max(0, $taker['capacity'] - ($tally[$ownKey] ?? 0));
        }
        foreach ($taker['pools'] as $poolId) {
            ['capacity' => $capacity, 'date' => $dateField] = $plan['pools'][$poolId];
            if ($capacity === null) {
                continue;
            }
            if ($dateField === null) {
                $left[] = max(0, $capacity - ($tally[self::key('pool', $poolId)] ?? 0));

                continue;
            }
            // A day no submission took a place on has them all: the fewest of the pools' capacities
            $byDay[$dateField]['other'] = min($byDay[$dateField]['other'] ?? $capacity, $capacity);
            foreach (self::daysOf($tally, 'pool', $poolId) as $day => $taken) {
                $byDay[$dateField]['days'][$day] = min($byDay[$dateField]['days'][$day] ?? PHP_INT_MAX, max(0, $capacity - $taken));
            }
        }
        foreach ($byDay as $dateField => $counts) {
            // So that, without a day chosen, no more is shown left than any day has
            $left[] = $counts['other'];
            foreach ($counts['days'] ?? [] as $day => $dayLeft) {
                $byDay[$dateField]['days'][$day] = min($dayLeft, $counts['other']);
            }
        }
        $served = [];
        if ($left !== []) {
            $served['full'] = min($left) === 0;
            if ($showRemaining) {
                $served['remaining'] = min($left);
            }
        }
        foreach ($byDay as $dateField => $counts) {
            $full = array_keys(array_filter($counts['days'] ?? [], fn (int $dayLeft) => $dayLeft === 0));
            if ($full !== []) {
                $served['full_on'][$dateField] = array_map('strval', $full);
            }
            if ($showRemaining) {
                $served['remaining_on'][$dateField] = ['days' => (object) ($counts['days'] ?? []), 'other' => $counts['other']];
            }
        }
        if ($forTeam && $taker['capacity'] !== null) {
            $served['taken'] = $tally[$ownKey] ?? 0;
        }

        return $served;
    }

    /** What serve() adds to a date field with places per day. */
    private static function servedDays(array $plan, array $tally, string $fieldId, bool $showRemaining, bool $forTeam): array
    {
        $capacity = $plan['days'][$fieldId];
        $taken = self::daysOf($tally, 'day', $fieldId);
        $left = array_map(fn (int $count) => max(0, $capacity - $count), $taken);
        $served = [
            'full' => $capacity === 0,
            'full_dates' => array_map('strval', array_keys(array_filter($left, fn (int $dayLeft) => $dayLeft === 0))),
        ];
        if ($showRemaining) {
            $served['remaining_dates'] = ['days' => (object) $left, 'other' => $capacity];
        }
        if ($forTeam) {
            $served['taken_dates'] = (object) $taken;
        }

        return $served;
    }

    /** The places taken on each day against a pool or a date field: by date. */
    private static function daysOf(array $tally, string $kind, string $id): array
    {
        $days = [];
        foreach ($tally as $key => $count) {
            [$keyKind, $keyId, $day] = array_pad(json_decode($key, true), 3, null);
            if ($keyKind === $kind && $keyId === $id && $day !== null) {
                $days[$day] = $count;
            }
        }
        ksort($days);

        return $days;
    }

    /**
     * The fields without their capacities and pools, as respondents get them; a field of a type
     * without places (changed from one that had them) without anything about places either.
     */
    public static function withoutLimits(array $properties): array
    {
        return array_map(function ($property) {
            if (is_array($property)) {
                unset($property['capacity'], $property[self::POOLS]);
                if (!in_array($property['type'] ?? null, self::PLACE_TYPES, true)) {
                    foreach (self::COUNT_KEYS as $key) {
                        unset($property[$key]);
                    }
                }
            }

            return self::mapOptions($property, function (array $option) {
                unset($option['capacity'], $option[self::POOLS]);

                return $option;
            });
        }, $properties);
    }

    /**
     * The form's settings as served: for the form's team each pool with how many places it has
     * taken (on its busiest day, and on each day, for one counted per day), for respondents no pools.
     */
    public static function serveSettings(Form $form, mixed $settings, bool $forTeam): mixed
    {
        if (!is_array($settings) || !array_key_exists(self::POOLS, $settings)) {
            return $settings;
        }
        if (!$forTeam) {
            unset($settings[self::POOLS]);

            return $settings === [] ? new \stdClass() : $settings;
        }
        $plan = self::plan($form);
        $tally = self::servedTally($plan, $form);
        if (is_array($settings[self::POOLS])) {
            $settings[self::POOLS] = array_map(function ($pool) use ($plan, $tally) {
                if (!is_array($pool) || !self::isPoolId($pool['id'] ?? null)) {
                    return $pool;
                }
                if (($plan['pools'][$pool['id']]['date'] ?? null) === null) {
                    return array_merge($pool, ['taken' => $tally[self::key('pool', $pool['id'])] ?? 0]);
                }
                $days = self::daysOf($tally, 'pool', $pool['id']);

                return array_merge($pool, ['taken' => $days === [] ? 0 : max($days), 'taken_dates' => (object) $days]);
            }, $settings[self::POOLS]);
        }

        return $settings;
    }

    /**
     * The messages for the answers that take places that are not there, by field id: only where the
     * submission takes more than it had (another option, a bigger number, another day). With Other,
     * an answer of the respondent's own that is an option's name in other letter case counts as that
     * option.
     *
     * @param  array  $data  The answers being saved
     * @param  array  $had  The answers of the completed submission being edited, if any
     * @param  int|null  $submissionId  The submission being saved, not counted
     * @return array<string, string[]>
     */
    public static function fullAnswers(Form $form, array $data, array $had, ?int $submissionId): array
    {
        $plan = self::plan($form);
        if ($plan['takers'] === [] && $plan['days'] === []) {
            return [];
        }
        $now = self::demand($plan, $data);
        $before = self::demand($plan, $had);
        $others = null;
        $messages = [];
        foreach ($now['total'] as $key => $amount) {
            $capacity = self::keyCapacity($plan, $key);
            if ($capacity === null || $amount <= ($before['total'][$key] ?? 0)) {
                continue;
            }
            $others ??= self::tally($plan, $form, $submissionId);
            if (($others[$key] ?? 0) + $amount <= $capacity) {
                continue;
            }
            [$kind, , $day] = array_pad(json_decode($key, true), 3, null);
            $onDay = $kind === 'pool' && $day !== null ? ' on this day' : '';
            foreach ($now['by'] as $takerId => $keys) {
                $mine = $keys[$key] ?? 0;
                if ($mine <= ($before['by'][$takerId][$key] ?? 0)) {
                    continue;
                }
                if (str_starts_with((string) $takerId, 'day:')) {
                    $messages[substr((string) $takerId, 4)][] = 'No places are left on this day.';

                    continue;
                }
                $taker = $plan['takers'][(int) $takerId];
                if ($taker['option'] !== null) {
                    $messages[$taker['field']][] = "“{$taker['option']}” is no longer available{$onDay}.";
                } elseif ($taker['type'] === 'number') {
                    $left = max(0, $capacity - ($others[$key] ?? 0) - ($amount - $mine));
                    $messages[$taker['field']][] = $left > 0 ? "Only {$left} place(s) are left{$onDay}." : "No places are left{$onDay}.";
                } else {
                    $messages[$taker['field']][] = "No places are left{$onDay}.";
                }
            }
        }

        return array_map(fn (array $list) => array_values(array_unique($list)), $messages);
    }

    /**
     * The answers with each of the respondent's own (Other) that is the name of an option taking
     * places, in other letter case or with spaces around it, replaced by that name, so that it counts
     * for the option.
     */
    public static function withOptionNames(Form $form, array $data): array
    {
        $plan = self::plan($form);
        foreach ($plan['names'] as $fieldId => $names) {
            if (!array_key_exists($fieldId, $data) || !isset($plan['other'][$fieldId])) {
                continue;
            }
            $value = $data[$fieldId];
            if (is_string($value)) {
                $data[$fieldId] = self::asOption($names, $value);
            } elseif (is_array($value)) {
                $data[$fieldId] = array_map(fn ($answer) => is_string($answer) ? self::asOption($names, $answer) : $answer, $value);
            }
        }

        return $data;
    }

    /** The option names the answer of a select or multi-select chooses, Other answers as their option. */
    private static function optionAnswers(array $plan, string $fieldId, mixed $value): array
    {
        $answers = self::answers($value);
        if (isset($plan['other'][$fieldId])) {
            $answers = array_map(fn (string $answer) => self::asOption($plan['names'][$fieldId] ?? [], $answer), $answers);
        }

        return array_values(array_unique($answers));
    }

    /** The option an answer of the respondent's own names, ignoring letter case and spaces around it. */
    private static function asOption(array $names, string $answer): string
    {
        if (in_array($answer, $names, true)) {
            return $answer;
        }
        $folded = mb_strtolower(trim($answer));
        foreach ($names as $name) {
            if (mb_strtolower(trim($name)) === $folded) {
                return $name;
            }
        }

        return $answer;
    }

    /** Whether a checkbox's answer ticks it. */
    private static function isTicked(mixed $value): bool
    {
        return in_array($value, [true, 1, '1', 'true', 'on', 'yes'], true);
    }

    /**
     * A number field's answer as the places it takes: a whole number of at least 0, else none. A
     * string or float is read as the integer rule reads it (AnswerFormRequest), "+5" and 1e9 included.
     */
    private static function wholeNumber(mixed $value): int
    {
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            return 0;
        }
        $number = filter_var($value, FILTER_VALIDATE_INT);

        return $number === false ? 0 : max(0, $number);
    }

    /** The day a date field's answer is on, as it was chosen: its date, without the time. */
    private static function day(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^(\d{4}-\d{2}-\d{2})/', $value, $match) ? $match[1] : null;
    }

    /**
     * The fields without the counts serve() adds, as when they are stored or copied into a template,
     * and without the places their type cannot have (left by changing a field's type).
     */
    public static function withoutCounts(array $properties): array
    {
        return array_map(function ($property) {
            if (is_array($property)) {
                foreach (self::COUNT_KEYS as $key) {
                    unset($property[$key]);
                }
                if (!in_array($property['type'] ?? null, [...self::FIELD_TAKERS, 'date'], true)) {
                    unset($property['capacity']);
                }
                if (!in_array($property['type'] ?? null, self::FIELD_TAKERS, true)) {
                    unset($property[self::POOLS]);
                }
            }

            return self::mapOptions($property, function (array $option) {
                foreach (self::COUNT_KEYS as $key) {
                    unset($option[$key]);
                }

                return $option;
            });
        }, $properties);
    }

    /** The form's settings without the counts serveSettings() adds, as when they are stored. */
    public static function settingsWithoutCounts(mixed $settings): mixed
    {
        if (is_array($settings) && is_array($settings[self::POOLS] ?? null)) {
            $settings[self::POOLS] = array_map(function ($pool) {
                if (is_array($pool)) {
                    unset($pool['taken'], $pool['taken_dates']);
                }

                return $pool;
            }, $settings[self::POOLS]);
        }

        return $settings;
    }

    /** The errors of a field's settings for places shown to respondents, by setting. */
    public static function fieldSettingErrors(array $property): array
    {
        $errors = [];
        $state = $property['capacity_full_state'] ?? null;
        if ($state !== null && !in_array($state, ['closed', 'hidden'], true)) {
            $errors['capacity_full_state'] = 'A full option must be closed or hidden.';
        }
        foreach (['capacity_full_note', 'capacity_remaining_text'] as $key) {
            $text = $property[$key] ?? null;
            if ($text !== null && (!is_string($text) || mb_strlen($text) > 255)) {
                $errors[$key] = 'This text must be at most 255 characters.';
            }
        }
        $show = $property['capacity_show_remaining'] ?? null;
        if ($show !== null && !is_bool($show)) {
            $errors['capacity_show_remaining'] = 'Showing the places left must be true or false.';
        }

        return $errors;
    }

    /**
     * The error of the pools an option or field names, if any: a list of the form's pools, each once.
     * Without the form's settings (null), any ids that could be pools'.
     *
     * @param  array<string, mixed>|null  $pools  By pool id
     */
    public static function poolListError(mixed $item, ?array $pools): ?string
    {
        $list = is_array($item) ? ($item[self::POOLS] ?? null) : null;
        if ($list === null) {
            return null;
        }
        if (is_array($list) && array_is_list($list)) {
            $named = $pools !== null
                ? self::optionPools($item, $pools)
                : array_values(array_unique(array_filter($list, fn ($id) => self::isPoolId($id))));
            if (count($named) === count($list)) {
                return null;
            }
        }

        return 'The shared places must be a list of the form\'s shared places, each once.';
    }

    /** The field with the function applied to each of its options that is an array. */
    private static function mapOptions(mixed $property, callable $map): mixed
    {
        if (!is_array($property)) {
            return $property;
        }
        $each = fn ($options) => array_map(fn ($option) => is_array($option) ? $map($option) : $option, $options);
        $type = $property['type'] ?? null;
        // Read by key, not as a dotted path: the structure of a template is not checked
        if (in_array($type, ['select', 'multi_select'], true) && is_array($property[$type]['options'] ?? null)) {
            $property[$type]['options'] = $each($property[$type]['options']);
        }
        if (is_array($property['options'] ?? null)) {
            $property['options'] = $each($property['options']);
        }

        return $property;
    }

    /** @return string[] */
    private static function answers(mixed $value): array
    {
        $values = is_array($value) ? array_values($value) : [$value];

        return array_values(array_unique(array_map('strval', array_filter($values, [self::class, 'isName']))));
    }

    private static function isName(mixed $value): bool
    {
        return (is_string($value) && $value !== '') || is_int($value) || is_float($value);
    }
}

<?php

namespace App\Service\Forms;

use App\Models\Forms\Form;
use App\Models\Forms\FormSubmission;

/**
 * Options of a select or multi-select may have a capacity: how many completed submissions may choose
 * them. A full option is closed or hidden, as the field sets (capacity_full_state), whatever its logic
 * rule says: a rule can make a full option stricter but never open it again (see FormOptionStates).
 * Partial submissions take no place; deleting a submission frees its place; the count is made from
 * the stored answers, by option name, in the database. The form's team may go over a capacity.
 *
 * Settings: an option's "capacity" (empty for no limit); a field's "capacity_full_state" (closed, the
 * default, or hidden), "capacity_full_note" (shown next to a full closed option, "Full" by default),
 * "capacity_show_remaining" and "capacity_remaining_text" ("{count}" stands for the places left).
 *
 * Places may also be shared, as quotas are in ticketing software such as pretix: the form's settings
 * list its "capacity_pools", each with an "id", a "name" and a "capacity" (empty for no limit), and
 * an option lists the ids of the pools it takes from in its own "capacity_pools", options of any
 * field. Each option ticked takes one place in each of its pools, and is full when its own places
 * or those of any of its pools are taken. A submission keeps the places it has in a pool when it
 * changes to other options of the pool, as long as it does not tick more of them.
 *
 * The form is served with each limited option's "full", its "remaining" places when the field shows
 * them (the fewest left of its own and its pools'), and for the form's team "taken" (its own places)
 * and each pool's "taken"; respondents get neither capacities nor pools. Those counts are
 * kept for a minute, as the form's submissions count is, and forgotten when a submission of the form
 * is saved or deleted (ForgetOptionCapacityCounts). A submission is checked against counts made anew,
 * with the form locked (fullAnswers).
 */
class FormOptionCapacity
{
    /** How long the counts served with the form are kept, at most. */
    private const SERVED_COUNTS_SECONDS = 60;

    /** Where the form's settings list its pools, and an option the pools it takes from. */
    public const POOLS = 'capacity_pools';

    /** The rules for the pools in a form's settings, wherever a form is saved. */
    public const POOL_RULES = [
        'settings.capacity_pools' => ['sometimes', 'array', 'max:50'],
        'settings.capacity_pools.*' => ['array'],
        'settings.capacity_pools.*.id' => ['required', 'string', 'distinct', 'regex:/^[A-Za-z0-9_-]{1,64}$/'],
        'settings.capacity_pools.*.name' => ['nullable', 'string', 'max:255'],
        'settings.capacity_pools.*.capacity' => ['present', 'nullable', 'integer:strict', 'min:0'],
    ];

    /** The option's or the pool's capacity, or null without one. */
    public static function capacity(mixed $option): ?int
    {
        $capacity = is_array($option) ? ($option['capacity'] ?? null) : null;

        return is_int($capacity) && $capacity >= 0 ? $capacity : null;
    }

    /**
     * The pools of the form's settings that have a capacity: capacity by pool id.
     *
     * @return array<string, int>
     */
    public static function pools(mixed $settings): array
    {
        return array_filter(self::allPools($settings), fn (?int $capacity) => $capacity !== null);
    }

    /**
     * The pools of the form's settings, those without a capacity (no limit) too: capacity by pool id.
     *
     * @return array<string, int|null>
     */
    public static function allPools(mixed $settings): array
    {
        $list = is_array($settings) && is_array($settings[self::POOLS] ?? null) ? $settings[self::POOLS] : [];
        $pools = [];
        foreach ($list as $pool) {
            if (is_array($pool) && self::isPoolId($pool['id'] ?? null)) {
                $pools[$pool['id']] = self::capacity($pool);
            }
        }

        return $pools;
    }

    public static function isPoolId(mixed $id): bool
    {
        return is_string($id) && (bool) preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id);
    }

    /**
     * The ids of the pools given that the option takes places from.
     *
     * @param  array<string, int|null>  $pools
     * @return string[]
     */
    public static function optionPools(mixed $option, array $pools): array
    {
        $ids = is_array($option) && is_array($option[self::POOLS] ?? null) ? $option[self::POOLS] : [];

        return array_values(array_unique(array_filter($ids, fn ($id) => is_string($id) && array_key_exists($id, $pools))));
    }

    /**
     * Whether any option of the field has a capacity or takes places from one of the pools given.
     *
     * @param  array<string, int>  $pools
     */
    public static function hasCapacity(mixed $property, array $pools = []): bool
    {
        // The id goes into a JSON path when counting, so only the usual characters of field ids
        if (!is_array($property) || !in_array($property['type'] ?? null, ['select', 'multi_select'], true)
            || !is_string($property['id'] ?? null) || !self::isFieldId($property['id'])) {
            return false;
        }
        foreach (FormOptionStates::options($property) as $option) {
            if (self::capacity($option) !== null || self::optionPools($option, $pools) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the field id can go into a JSON path when counting: only the usual characters of field
     * ids, and not only digits, which PostgreSQL's path would take for an array index.
     */
    public static function isFieldId(string $id): bool
    {
        return (bool) preg_match('/^(?!-?\d+$)[A-Za-z0-9_-]+$/', $id);
    }

    public static function formHasCapacity(Form $form): bool
    {
        $pools = self::allPools($form->settings);
        foreach ($form->properties ?? [] as $property) {
            if (self::hasCapacity($property, $pools)) {
                return true;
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
     * How many completed submissions chose each limited option, by field id and option name, and
     * how many places each pool has taken, by pool id. Counted in the database, one query per
     * limited option and per option of a pool, and kept for a minute or until a submission of the
     * form is saved or deleted.
     *
     * @return array{options: array<string, array<string, int>>, pools: array<string, int>}
     */
    private static function taken(Form $form): array
    {
        $names = self::limitedNames($form);
        $members = self::members($form);
        if ($names === [] && $members === []) {
            return ['options' => [], 'pools' => []];
        }

        return $form->remember(self::countsKey($names, $members), self::SERVED_COUNTS_SECONDS, function () use ($form, $names, $members): array {
            $taken = ['options' => [], 'pools' => []];
            foreach ($names as $fieldId => $fieldNames) {
                foreach ($fieldNames as $name) {
                    $taken['options'][$fieldId][$name] = self::count($form, $fieldId, $name, null);
                }
            }
            foreach ($members as $poolId => $fields) {
                $taken['pools'][$poolId] = self::poolCount($form, $fields, null);
            }

            return $taken;
        });
    }

    /** Forget the counts served with the form, as one of its submissions changed. */
    public static function forgetCounts(Form $form): void
    {
        $names = self::limitedNames($form);
        $members = self::members($form);
        if ($names !== [] || $members !== []) {
            $form->forget(self::countsKey($names, $members));
        }
    }

    /**
     * What the counts are of: the names of the limited options by field id, and the options of each
     * pool. Their key goes by these, not by the form's whole fields: the counts serve() adds to them do
     * not change it.
     */
    private static function countsKey(array $names, array $members): string
    {
        return 'option_capacity_counts.'.md5(json_encode([$names, $members]));
    }

    /** @return array<string, string[]> */
    private static function limitedNames(Form $form): array
    {
        $names = [];
        foreach ($form->properties ?? [] as $property) {
            if (self::hasCapacity($property) && ($limited = self::limited($property)) !== []) {
                $names[$property['id']] = array_map('strval', array_keys($limited));
            }
        }

        return $names;
    }

    /**
     * The options taking places from each pool of the form: their names by field id, by pool id.
     *
     * @return array<string, array<string, string[]>>
     */
    private static function members(Form $form): array
    {
        $pools = self::allPools($form->settings);
        $members = [];
        foreach ($form->properties ?? [] as $property) {
            if (!self::hasCapacity($property, $pools)) {
                continue;
            }
            foreach (FormOptionStates::options($property) as $option) {
                if (!is_array($option) || !self::isName($option['name'] ?? null)) {
                    continue;
                }
                foreach (self::optionPools($option, $pools) as $poolId) {
                    $names = $members[$poolId][$property['id']] ?? [];
                    if (!in_array((string) $option['name'], $names, true)) {
                        $members[$poolId][$property['id']][] = (string) $option['name'];
                    }
                }
            }
        }
        ksort($members);

        return $members;
    }

    /**
     * The form's fields as served: each limited option with whether it is full, the places left when
     * the field shows them, and for the form's team how many of its own are taken; the capacities and
     * the options' pools only for the team.
     */
    public static function serve(Form $form, array $properties, bool $forTeam): array
    {
        $pools = self::pools($form->settings);
        $taken = self::taken($form);
        $poolsLeft = [];
        foreach ($pools as $poolId => $capacity) {
            $poolsLeft[$poolId] = max(0, $capacity - ($taken['pools'][$poolId] ?? 0));
        }
        foreach ($properties as &$property) {
            if (!self::hasCapacity($property, $pools)) {
                continue;
            }
            // Where FormOptionStates::options() reads them: under the type, or at the field's root
            $path = isset($property[$property['type']]['options']) ? [$property['type'], 'options'] : ['options'];
            $options = data_get($property, implode('.', $path));
            if (!is_array($options)) {
                continue;
            }
            $showRemaining = ($property['capacity_show_remaining'] ?? false) === true;
            foreach ($options as $i => $option) {
                if (!is_array($option) || !self::isName($option['name'] ?? null)) {
                    continue;
                }
                $left = [];
                $capacity = self::capacity($option);
                if ($capacity !== null) {
                    $count = $taken['options'][$property['id']][(string) $option['name']] ?? 0;
                    $left[] = max(0, $capacity - $count);
                    if ($forTeam) {
                        $option['taken'] = $count;
                    }
                }
                foreach (self::optionPools($option, $pools) as $poolId) {
                    $left[] = $poolsLeft[$poolId];
                }
                if ($left === []) {
                    continue;
                }
                $option['full'] = min($left) === 0;
                if ($showRemaining) {
                    $option['remaining'] = min($left);
                }
                $options[$i] = $option;
            }
            data_set($property, implode('.', $path), $options);
        }
        unset($property);

        return $forTeam ? $properties : self::withoutLimits($properties);
    }

    /** The fields without their options' capacities and pools, as respondents get them. */
    public static function withoutLimits(array $properties): array
    {
        return array_map(fn ($property) => self::mapOptions($property, function (array $option) {
            unset($option['capacity'], $option[self::POOLS]);

            return $option;
        }), $properties);
    }

    /**
     * The form's settings as served: for the form's team each pool with how many places it has
     * taken, for respondents no pools.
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
        $taken = self::taken($form)['pools'];
        if (is_array($settings[self::POOLS])) {
            $settings[self::POOLS] = array_map(fn ($pool) => is_array($pool) && self::isPoolId($pool['id'] ?? null)
                ? array_merge($pool, ['taken' => $taken[$pool['id']] ?? 0])
                : $pool, $settings[self::POOLS]);
        }

        return $settings;
    }

    /**
     * The answers that choose a full option, by field id: those the submission did not have already.
     * With Other, an answer of the respondent's own that is a limited option's name in other letter
     * case counts as that option.
     *
     * @param  array  $data  The answers being saved
     * @param  array  $had  The answers of the completed submission being edited, if any
     * @param  int|null  $submissionId  The submission being saved, not counted
     * @return array<string, string[]>
     */
    public static function fullAnswers(Form $form, array $data, array $had, ?int $submissionId): array
    {
        $pools = self::pools($form->settings);
        $full = [];
        $answers = [];
        $hadAnswers = [];
        foreach ($form->properties ?? [] as $property) {
            if (!self::hasCapacity($property, $pools)) {
                continue;
            }
            $limited = self::limited($property);
            $asOption = fn (string $answer): string => self::asOption($property, self::countedNames($property, $pools), $answer);
            $fieldId = $property['id'];
            $answers[$fieldId] = array_values(array_unique(array_map($asOption, self::answers($data[$fieldId] ?? null))));
            $hadAnswers[$fieldId] = array_values(array_unique(array_map($asOption, self::answers($had[$fieldId] ?? null))));
            foreach (array_diff($answers[$fieldId], $hadAnswers[$fieldId]) as $name) {
                if (array_key_exists($name, $limited) && self::count($form, $fieldId, $name, $submissionId) >= $limited[$name]) {
                    $full[$fieldId][] = $name;
                }
            }
        }
        // Each option of a pool ticked takes one of its places; an edit keeps as many as it had
        foreach (self::members($form) as $poolId => $fields) {
            $ticked = 0;
            $hadTicked = 0;
            $added = [];
            foreach ($fields as $fieldId => $names) {
                $ticked += count(array_intersect($answers[$fieldId] ?? [], $names));
                $hadTicked += count(array_intersect($hadAnswers[$fieldId] ?? [], $names));
                $new = array_values(array_diff(array_intersect($answers[$fieldId] ?? [], $names), $hadAnswers[$fieldId] ?? []));
                if ($new !== []) {
                    $added[$fieldId] = $new;
                }
            }
            if (isset($pools[$poolId]) && $added !== [] && $ticked > $hadTicked
                && self::poolCount($form, $fields, $submissionId) + $ticked > $pools[$poolId]) {
                foreach ($added as $fieldId => $names) {
                    $full[$fieldId] = array_values(array_unique(array_merge($full[$fieldId] ?? [], $names)));
                }
            }
        }

        return $full;
    }

    /**
     * The answers with each of the respondent's own (Other) that is a limited option's name, in other
     * letter case or with spaces around it, replaced by that name, so that it counts for the option.
     */
    public static function withOptionNames(Form $form, array $data): array
    {
        $pools = self::allPools($form->settings);
        foreach ($form->properties ?? [] as $property) {
            $fieldId = $property['id'] ?? null;
            if (!self::hasCapacity($property, $pools) || !FormOptionStates::allowsOther($property) || !array_key_exists($fieldId, $data)) {
                continue;
            }
            $limited = self::countedNames($property, $pools);
            $value = $data[$fieldId];
            if (is_string($value)) {
                $data[$fieldId] = self::asOption($property, $limited, $value);
            } elseif (is_array($value)) {
                $data[$fieldId] = array_map(fn ($answer) => is_string($answer) ? self::asOption($property, $limited, $answer) : $answer, $value);
            }
        }

        return $data;
    }

    /** The field's options with a capacity: capacity by name. */
    private static function limited(array $property): array
    {
        $limited = [];
        foreach (FormOptionStates::options($property) as $option) {
            if (self::capacity($option) !== null && self::isName($option['name'] ?? null)) {
                $limited[(string) $option['name']] = self::capacity($option);
            }
        }

        return $limited;
    }

    /**
     * The names of the options that take places: with a capacity or taking from a pool.
     *
     * @param  array<string, int>  $pools
     */
    private static function countedNames(array $property, array $pools): array
    {
        $names = array_map('strval', array_keys(self::limited($property)));
        foreach (FormOptionStates::options($property) as $option) {
            if (self::optionPools($option, $pools) !== [] && self::isName($option['name'] ?? null)) {
                $names[] = (string) $option['name'];
            }
        }

        return array_values(array_unique($names));
    }

    /** The counted option an answer of the respondent's own names, ignoring letter case and spaces around it. */
    private static function asOption(array $property, array $names, string $answer): string
    {
        if (in_array($answer, $names, true) || !FormOptionStates::allowsOther($property)) {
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

    /** The fields without the counts serve() adds, as when they are stored or copied into a template. */
    public static function withoutCounts(array $properties): array
    {
        return array_map(fn ($property) => self::mapOptions($property, function (array $option) {
            unset($option['full'], $option['remaining'], $option['taken']);

            return $option;
        }), $properties);
    }

    /** The form's settings without the counts serveSettings() adds, as when they are stored. */
    public static function settingsWithoutCounts(mixed $settings): mixed
    {
        if (is_array($settings) && is_array($settings[self::POOLS] ?? null)) {
            $settings[self::POOLS] = array_map(function ($pool) {
                if (is_array($pool)) {
                    unset($pool['taken']);
                }

                return $pool;
            }, $settings[self::POOLS]);
        }

        return $settings;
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

    /** How many completed submissions, but the one given, chose the option of the field. */
    private static function count(Form $form, string $fieldId, string $name, ?int $exceptSubmissionId): int
    {
        // A select's answer is the name, a multi-select's a list of names: "contains" matches both.
        return FormSubmission::query()
            ->where('form_id', $form->id)
            ->where('status', FormSubmission::STATUS_COMPLETED)
            ->when($exceptSubmissionId, fn ($query) => $query->whereKeyNot($exceptSubmissionId))
            ->whereJsonContains("data->{$fieldId}", $name)
            ->count();
    }

    /**
     * The places of a pool taken by completed submissions but the one given: one for each of its
     * options each chose.
     *
     * @param  array<string, string[]>  $fields  The pool's options: their names by field id
     */
    private static function poolCount(Form $form, array $fields, ?int $exceptSubmissionId): int
    {
        $count = 0;
        foreach ($fields as $fieldId => $names) {
            foreach ($names as $name) {
                $count += self::count($form, $fieldId, $name, $exceptSubmissionId);
            }
        }

        return $count;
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

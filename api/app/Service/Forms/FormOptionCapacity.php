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
 * Several options of a field may also share places: the field's "shared_capacity" is how many times
 * completed submissions may choose the options with "shares_capacity" true, each option ticked taking
 * one place. When they are taken, all of those options are full. An option may have places of its own
 * as well; it is full when either is taken. A submission keeps the shared places it has when it
 * changes to other sharing options, as long as it does not tick more of them.
 *
 * The form is served with each limited option's "full", its "remaining" places when the field shows
 * them (the fewer of its own and the shared ones), and for the form's team "taken" (its own places)
 * and the field's "shared_taken"; respondents get neither capacity. Those counts are
 * kept for a minute, as the form's submissions count is, and forgotten when a submission of the form
 * is saved or deleted (ForgetOptionCapacityCounts). A submission is checked against counts made anew,
 * with the form locked (fullAnswers).
 */
class FormOptionCapacity
{
    /** How long the counts served with the form are kept, at most. */
    private const SERVED_COUNTS_SECONDS = 60;

    /** The option's capacity, or null without one. */
    public static function capacity(mixed $option): ?int
    {
        $capacity = is_array($option) ? ($option['capacity'] ?? null) : null;

        return is_int($capacity) && $capacity >= 0 ? $capacity : null;
    }

    /** The places the field's sharing options have together, or null without them. */
    public static function sharedCapacity(mixed $property): ?int
    {
        $capacity = is_array($property) ? ($property['shared_capacity'] ?? null) : null;

        return is_int($capacity) && $capacity >= 0 ? $capacity : null;
    }

    /** Whether any option of the field has a capacity, or some share the field's places. */
    public static function hasCapacity(mixed $property): bool
    {
        // The id goes into a JSON path when counting, so only the usual characters of field ids
        if (!is_array($property) || !in_array($property['type'] ?? null, ['select', 'multi_select'], true)
            || !is_string($property['id'] ?? null) || !self::isFieldId($property['id'])) {
            return false;
        }
        foreach (FormOptionStates::options($property) as $option) {
            if (self::capacity($option) !== null) {
                return true;
            }
        }

        return self::shared($property) !== [];
    }

    /**
     * The names of the options that share the field's places, none without shared places.
     *
     * @return string[]
     */
    public static function shared(array $property): array
    {
        if (self::sharedCapacity($property) === null) {
            return [];
        }
        $names = [];
        foreach (FormOptionStates::options($property) as $option) {
            if (is_array($option) && ($option['shares_capacity'] ?? false) === true && self::isName($option['name'] ?? null)) {
                $names[] = (string) $option['name'];
            }
        }

        return array_values(array_unique($names));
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
        foreach ($form->properties ?? [] as $property) {
            if (self::hasCapacity($property)) {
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
     * any of the options sharing a field's places, by field id. Counted in the database, one query
     * per limited option and per field with shared places, and kept for a minute or until a
     * submission of the form is saved or deleted.
     *
     * @return array{options: array<string, array<string, int>>, shared: array<string, int>}
     */
    private static function taken(Form $form): array
    {
        $names = self::limitedNames($form);
        if ($names === []) {
            return ['options' => [], 'shared' => []];
        }

        return $form->remember(self::countsKey($names), self::SERVED_COUNTS_SECONDS, function () use ($form, $names): array {
            $taken = ['options' => [], 'shared' => []];
            foreach ($names as $fieldId => $fieldNames) {
                foreach ($fieldNames['own'] as $name) {
                    $taken['options'][$fieldId][$name] = self::count($form, $fieldId, $name, null);
                }
                if ($fieldNames['shared'] !== []) {
                    $taken['shared'][$fieldId] = self::sharedCount($form, $fieldId, $fieldNames['shared'], null);
                }
            }

            return $taken;
        });
    }

    /** Forget the counts served with the form, as one of its submissions changed. */
    public static function forgetCounts(Form $form): void
    {
        $names = self::limitedNames($form);
        if ($names !== []) {
            $form->forget(self::countsKey($names));
        }
    }

    /**
     * The names of the limited options and of those sharing places, by field id: what the counts are
     * of. Their key goes by these, not by the form's whole fields: the counts serve() adds to them do
     * not change it.
     *
     * @param  array<string, array{own: string[], shared: string[]}>  $names
     */
    private static function countsKey(array $names): string
    {
        return 'option_capacity_counts.'.md5(json_encode($names));
    }

    /** @return array<string, array{own: string[], shared: string[]}> */
    private static function limitedNames(Form $form): array
    {
        $names = [];
        foreach ($form->properties ?? [] as $property) {
            if (self::hasCapacity($property)) {
                $names[$property['id']] = [
                    'own' => array_map('strval', array_keys(self::limited($property))),
                    'shared' => self::shared($property),
                ];
            }
        }

        return $names;
    }

    /**
     * The form's fields as served: each limited or sharing option with whether it is full, the places
     * left when the field shows them, and for the form's team how many are taken (the field's shared
     * places too); the capacities themselves only for the team.
     */
    public static function serve(Form $form, array $properties, bool $forTeam): array
    {
        $taken = self::taken($form);
        foreach ($properties as &$property) {
            if (!self::hasCapacity($property)) {
                continue;
            }
            // Where FormOptionStates::options() reads them: under the type, or at the field's root
            $path = isset($property[$property['type']]['options']) ? [$property['type'], 'options'] : ['options'];
            $options = data_get($property, implode('.', $path));
            if (!is_array($options)) {
                continue;
            }
            $showRemaining = ($property['capacity_show_remaining'] ?? false) === true;
            $shared = self::shared($property);
            $sharedLeft = null;
            if ($shared !== []) {
                $sharedTaken = $taken['shared'][$property['id']] ?? 0;
                $sharedLeft = max(0, self::sharedCapacity($property) - $sharedTaken);
                if ($forTeam) {
                    $property['shared_taken'] = $sharedTaken;
                }
            }
            foreach ($options as $i => $option) {
                if (!self::isName($option['name'] ?? null)) {
                    continue;
                }
                $capacity = self::capacity($option);
                $sharing = in_array((string) $option['name'], $shared, true);
                if ($capacity === null && !$sharing) {
                    continue;
                }
                $left = [];
                if ($capacity !== null) {
                    $count = $taken['options'][$property['id']][(string) $option['name']] ?? 0;
                    $left[] = max(0, $capacity - $count);
                    if ($forTeam) {
                        $option['taken'] = $count;
                    }
                }
                if ($sharing) {
                    $left[] = $sharedLeft;
                }
                $option['full'] = min($left) === 0;
                if ($showRemaining) {
                    $option['remaining'] = min($left);
                }
                if (!$forTeam) {
                    unset($option['capacity']);
                }
                $options[$i] = $option;
            }
            data_set($property, implode('.', $path), $options);
        }
        unset($property);
        if (!$forTeam) {
            // Also where no option shares them yet
            foreach ($properties as &$property) {
                if (is_array($property)) {
                    unset($property['shared_capacity']);
                }
            }
            unset($property);
        }

        return $properties;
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
        $full = [];
        foreach ($form->properties ?? [] as $property) {
            if (!self::hasCapacity($property)) {
                continue;
            }
            $limited = self::limited($property);
            $shared = self::shared($property);
            $asOption = fn (string $answer): string => self::asOption($property, self::countedNames($property), $answer);
            $fieldId = $property['id'];
            $answers = array_unique(array_map($asOption, self::answers($data[$fieldId] ?? null)));
            $hadAnswers = array_unique(array_map($asOption, self::answers($had[$fieldId] ?? null)));
            $new = array_diff($answers, $hadAnswers);
            foreach ($new as $name) {
                if (array_key_exists($name, $limited) && self::count($form, $fieldId, $name, $submissionId) >= $limited[$name]) {
                    $full[$fieldId][] = $name;
                }
            }
            // Each sharing option ticked takes a shared place; an edit keeps as many as it had
            $sharing = array_values(array_intersect($new, $shared));
            $ticked = count(array_intersect($answers, $shared));
            if ($sharing !== [] && $ticked > count(array_intersect($hadAnswers, $shared))
                && self::sharedCount($form, $fieldId, $shared, $submissionId) + $ticked > self::sharedCapacity($property)) {
                $full[$fieldId] = array_values(array_unique(array_merge($full[$fieldId] ?? [], $sharing)));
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
        foreach ($form->properties ?? [] as $property) {
            $fieldId = $property['id'] ?? null;
            if (!self::hasCapacity($property) || !FormOptionStates::allowsOther($property) || !array_key_exists($fieldId, $data)) {
                continue;
            }
            $limited = self::countedNames($property);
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

    /** The names of the options that take places: limited or sharing the field's places. */
    private static function countedNames(array $property): array
    {
        return array_values(array_unique(array_merge(array_map('strval', array_keys(self::limited($property))), self::shared($property))));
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
        foreach ($properties as &$property) {
            if (!is_array($property)) {
                continue;
            }
            unset($property['shared_taken']);
            $strip = fn ($options) => array_map(function ($option) {
                if (is_array($option)) {
                    unset($option['full'], $option['remaining'], $option['taken']);
                }

                return $option;
            }, $options);
            $type = $property['type'] ?? null;
            // Read by key, not as a dotted path: the structure of a template is not checked
            if (in_array($type, ['select', 'multi_select'], true) && is_array($property[$type]['options'] ?? null)) {
                $property[$type]['options'] = $strip($property[$type]['options']);
            }
            if (is_array($property['options'] ?? null)) {
                $property['options'] = $strip($property['options']);
            }
        }

        return $properties;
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
     * The shared places taken by completed submissions but the one given: one for each sharing
     * option each chose.
     *
     * @param  string[]  $names
     */
    private static function sharedCount(Form $form, string $fieldId, array $names, ?int $exceptSubmissionId): int
    {
        return array_sum(array_map(fn (string $name) => self::count($form, $fieldId, $name, $exceptSubmissionId), $names));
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

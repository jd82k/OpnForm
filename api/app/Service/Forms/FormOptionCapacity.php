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
 * The form is served with each limited option's "full", its "remaining" places when the field shows
 * them, and for the form's team "taken"; respondents do not get the capacity itself. Those counts are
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

    /** Whether any option of the field has a capacity. */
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
     * How many completed submissions chose each limited option, by field id and option name. Counted
     * in the database, one query per limited option, and kept for a minute or until a submission of
     * the form is saved or deleted.
     *
     * @return array<string, array<string, int>>
     */
    private static function taken(Form $form): array
    {
        $names = self::limitedNames($form);
        if ($names === []) {
            return [];
        }

        return $form->remember(self::countsKey($names), self::SERVED_COUNTS_SECONDS, function () use ($form, $names): array {
            $taken = [];
            foreach ($names as $fieldId => $fieldNames) {
                foreach ($fieldNames as $name) {
                    $taken[$fieldId][$name] = self::count($form, $fieldId, $name, null);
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
     * The names of the limited options, by field id: what the counts are of. Their key goes by these,
     * not by the form's whole fields: the counts serve() adds to them do not change it.
     *
     * @param  array<string, string[]>  $names
     */
    private static function countsKey(array $names): string
    {
        return 'option_capacity_taken.'.md5(json_encode($names));
    }

    /** @return array<string, string[]> */
    private static function limitedNames(Form $form): array
    {
        $names = [];
        foreach ($form->properties ?? [] as $property) {
            if (self::hasCapacity($property)) {
                $names[$property['id']] = array_map('strval', array_keys(self::limited($property)));
            }
        }

        return $names;
    }

    /**
     * The form's fields as served: each limited option with whether it is full, the places left when
     * the field shows them, and for the form's team how many are taken; the capacity itself only for
     * the team.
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
            foreach ($options as $i => $option) {
                $capacity = self::capacity($option);
                if ($capacity === null || !self::isName($option['name'] ?? null)) {
                    continue;
                }
                $count = $taken[$property['id']][(string) $option['name']] ?? 0;
                $option['full'] = $count >= $capacity;
                if ($showRemaining) {
                    $option['remaining'] = max(0, $capacity - $count);
                }
                if ($forTeam) {
                    $option['taken'] = $count;
                } else {
                    unset($option['capacity']);
                }
                $options[$i] = $option;
            }
            data_set($property, implode('.', $path), $options);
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
            $asOption = fn (string $answer): string => self::asOption($property, $limited, $answer);
            $fieldId = $property['id'];
            $new = array_diff(
                array_map($asOption, self::answers($data[$fieldId] ?? null)),
                array_map($asOption, self::answers($had[$fieldId] ?? null))
            );
            foreach (array_unique($new) as $name) {
                if (array_key_exists($name, $limited) && self::count($form, $fieldId, $name, $submissionId) >= $limited[$name]) {
                    $full[$fieldId][] = $name;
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
        foreach ($form->properties ?? [] as $property) {
            $fieldId = $property['id'] ?? null;
            if (!self::hasCapacity($property) || !FormOptionStates::allowsOther($property) || !array_key_exists($fieldId, $data)) {
                continue;
            }
            $limited = self::limited($property);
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

    /** The limited option an answer of the respondent's own names, ignoring letter case and spaces around it. */
    private static function asOption(array $property, array $limited, string $answer): string
    {
        if (array_key_exists($answer, $limited) || !FormOptionStates::allowsOther($property)) {
            return $answer;
        }
        $folded = mb_strtolower(trim($answer));
        foreach (array_keys($limited) as $name) {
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

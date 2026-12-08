<?php

namespace App\Service\Forms;

use App\Models\Forms\Form;
use App\Models\Forms\FormSubmission;
use App\Service\Formulas\ComputedVariableEvaluator;
use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

class FormLogicConditionChecker
{
    /** The id and type conditions on the current time refer to, in place of a field */
    public const CURRENT_DATE_TIME = 'current_date_time';

    private ?array $computedValues = null;

    private array $dateFields = [];

    /** The moment conditions on the current time are decided at; the current time if not set */
    private ?DateTimeInterface $now = null;

    public function __construct(private ?array $conditions, private ?array $formData)
    {
    }

    public static function conditionsMet(?array $conditions, array $formData): bool
    {
        return (new self($conditions, $formData))->conditionsAreMet($conditions, $formData);
    }

    /**
     * Check conditions with computed variable support
     *
     * @param  DateTimeInterface|null  $now  The moment to decide conditions on the current time at, e.g.
     *                                       when the submission was made; the current time if null
     */
    public static function conditionsMetWithForm(?array $conditions, array $formData, ?Form $form, ?DateTimeInterface $now = null): bool
    {
        // Submission input must never override a declared computed variable.
        foreach ($form?->computed_variables ?? [] as $variable) {
            unset($formData[$variable['id']]);
        }
        $checker = new self($conditions, $formData);
        $checker->now = $now;
        foreach ($form?->properties ?? [] as $property) {
            if (($property['type'] ?? null) === 'date') {
                $checker->dateFields[$property['id']] = $property;
            }
        }

        // If form has computed variables, evaluate them
        if ($form && !empty($form->computed_variables)) {
            $checker->computedValues = ComputedVariableEvaluator::evaluateForSubmission($form, $formData);
        }

        return $checker->conditionsAreMet($conditions, $formData);
    }

    /**
     * Set computed variable values
     */
    public function setComputedValues(array $values): self
    {
        $this->computedValues = $values;
        return $this;
    }

    /**
     * Get value for a field or computed variable
     */
    private function getValue(string $fieldId)
    {
        if ($this->computedValues !== null && array_key_exists($fieldId, $this->computedValues)) {
            return $this->computedValues[$fieldId];
        }

        if (isset($this->formData[$fieldId])) {
            return $this->formData[$fieldId];
        }

        return null;
    }

    /**
     * Resolve mention references in a condition value.
     * Single mention with no surrounding text returns the raw field value (preserving type).
     * Mixed content or multiple mentions resolves to a plain-text string.
     */
    private function resolveConditionValue($value)
    {
        if (!is_string($value) || !str_contains($value, 'mention-field-id')) {
            return $value;
        }

        preg_match_all('/mention-field-id="([^"]+)"/', $value, $matches);
        $mentionCount = count($matches[1] ?? []);

        if ($mentionCount === 1) {
            $withoutSpan = preg_replace('/<span[^>]*mention[^>]*>.*?<\/span>/s', '', $value);

            if (trim($withoutSpan) === '') {
                $fieldId = $matches[1][0];
                $resolvedValue = $this->getValue($fieldId);

                if ($resolvedValue !== null) {
                    return $resolvedValue;
                }

                if (preg_match('/mention-fallback="([^"]*)"/', $value, $fb) && $fb[1] !== '') {
                    return $fb[1];
                }

                return null;
            }
        }

        $data = collect($this->formData)
            ->map(fn ($val, $id) => ['id' => $id, 'value' => $val])
            ->values()
            ->toArray();

        $parser = new \App\Open\MentionParser($value, $data, $this->computedValues ?? []);

        return $parser->parseAsText();
    }

    private function conditionsAreMet(?array $conditions, array $formData): bool
    {
        if (!$conditions) {
            return false;
        }

        // If it's not a group, just a single condition
        if (!isset($conditions['operatorIdentifier'])) {
            $fieldId = $conditions['value']['property_meta']['id'] ?? null;
            $value = $fieldId ? $this->getValue($fieldId) : null;

            $condition = $conditions['value'];
            if (isset($condition['value'])) {
                $condition['value'] = $this->resolveConditionValue($condition['value']);
            }

            return $this->propertyConditionMet($condition, $value);
        }

        if (in_array($conditions['operatorIdentifier'], ['and', 'or'], true)
            && (!is_array($conditions['children'] ?? null) || $conditions['children'] === [])) {
            return false;
        }

        if ($conditions['operatorIdentifier'] === 'and') {
            $isvalid = true;
            foreach ($conditions['children'] as $childrenCondition) {
                if (!$this->conditionsAreMet($childrenCondition, $formData)) {
                    $isvalid = false;
                    break;
                }
            }

            return $isvalid;
        } elseif ($conditions['operatorIdentifier'] === 'or') {
            $isvalid = false;
            foreach ($conditions['children'] as $childrenCondition) {
                if ($this->conditionsAreMet($childrenCondition, $formData)) {
                    $isvalid = true;
                    break;
                }
            }

            return $isvalid;
        }

        throw new \Exception('Unexcepted operatorIdentifier:' . $conditions['operatorIdentifier']);
    }

    private function propertyConditionMet(array $propertyCondition, $value): bool
    {
        $type = $propertyCondition['property_meta']['type'] ?? null;
        $fieldId = $propertyCondition['property_meta']['id'] ?? '';

        // Handle computed variables (cv_ prefix)
        if (str_starts_with($fieldId, 'cv_') || $type === 'computed') {
            return $this->computedVariableConditionMet($propertyCondition, $value);
        }

        switch ($type) {
            case 'text':
            case 'url':
            case 'email':
            case 'phone_number':
                return $this->textConditionMet($propertyCondition, $value);
            case 'number':
            case 'rating':
            case 'scale':
            case 'slider':
                return $this->numberConditionMet($propertyCondition, $value);
            case 'checkbox':
                return $this->checkboxConditionMet($propertyCondition, $value);
            case 'select':
                return $this->selectConditionMet($propertyCondition, $value);
            case 'date':
                return $this->dateConditionMet($propertyCondition, $value);
            case 'multi_select':
                return $this->multiSelectConditionMet($propertyCondition, $value);
            case 'files':
                return $this->filesConditionMet($propertyCondition, $value);
            case 'matrix':
                return $this->matrixConditionMet($propertyCondition, $value);
            case 'payment':
                return $this->paymentConditionMet($propertyCondition, $value);
            case self::CURRENT_DATE_TIME:
                return $this->currentTimeConditionMet($propertyCondition);
        }

        return false;
    }

    /**
     * Compare the current time, by this server's clock, to a moment. Keep in sync with the browser's
     * FormLogicConditionChecker, which follows this server's clock.
     */
    /** The moment conditions are decided at: the one given, or the current time. */
    private function moment(): Carbon
    {
        return Carbon::instance($this->now ?? now());
    }

    private function currentTimeConditionMet(array $propertyCondition): bool
    {
        $now = (float) $this->moment()->getTimestampMs();
        $moment = FormDateValue::comparisonValue($propertyCondition['value'] ?? null, true);
        if ($moment === null) {
            return false;
        }

        return match ($propertyCondition['operator'] ?? null) {
            'before' => $now < $moment,
            'after' => $now > $moment,
            'on_or_before' => $now <= $moment,
            'on_or_after' => $now >= $moment,
            default => false,
        };
    }

    /**
     * Handle conditions for computed variables
     * Computed variables can be numbers, text, or booleans
     */
    private function computedVariableConditionMet(array $propertyCondition, $value): bool
    {
        $operator = $propertyCondition['operator'] ?? null;

        // Check if value is numeric and use number conditions
        if (is_numeric($value)) {
            return $this->numberConditionMet($propertyCondition, $value);
        }

        // Check if value is boolean
        if (is_bool($value)) {
            return match ($operator) {
                'equals' => $value === ($propertyCondition['value'] ?? null),
                'does_not_equal' => $value !== ($propertyCondition['value'] ?? null),
                'is_checked' => $value === true,
                'is_not_checked' => $value === false,
                default => false
            };
        }

        // Default to text conditions
        return $this->textConditionMet($propertyCondition, $value);
    }

    private function checkEquals($condition, $fieldValue): bool
    {
        if (!isset($condition['value'])) {
            return false;
        }
        // For numeric values, convert to numbers before comparison
        if (
            $this->areValidNumbers($condition, $fieldValue) &&
            is_numeric($condition['value']) &&
            is_numeric($fieldValue)
        ) {
            return (float) $condition['value'] === (float) $fieldValue;
        }

        return $condition['value'] === $fieldValue;
    }

    private function checkContains($condition, $fieldValue): bool
    {
        if (!isset($condition['value'])) {
            return false;
        }
        if (is_array($fieldValue)) {
            return in_array($condition['value'], $fieldValue);
        }
        if (!is_string($fieldValue)) {
            return false;
        }
        if (!is_string($condition['value'])) {
            return false;
        }
        return \Illuminate\Support\Str::contains($fieldValue, $condition['value']);
    }

    private function checkMatrixContains($condition, $fieldValue): bool
    {
        if (!isset($condition['value']) || !is_array($condition['value'])) {
            return false;
        }
        if (!is_array($fieldValue)) {
            return false;
        }

        foreach ($condition['value'] as $key => $value) {
            // Skip rows that don't exist in the field value
            if (!array_key_exists($key, $fieldValue)) {
                continue;
            }
            // If any row matches, return true (contains semantics)
            if ($condition['value'][$key] == $fieldValue[$key]) {
                return true;
            }
        }
        return false;
    }

    private function checkMatrixEquals($condition, $fieldValue): bool
    {
        if (!isset($condition['value'])) {
            return false;
        }
        if (!is_array($fieldValue)) {
            return false;
        }
        foreach ($condition['value'] as $key => $value) {
            // Check if the key exists in the field value before comparing
            if (!array_key_exists($key, $fieldValue)) {
                return false;
            }
            if ($condition['value'][$key] !== $fieldValue[$key]) {
                return false;
            }
        }
        return true;
    }

    private function checkListContains($condition, $fieldValue): bool
    {
        if (is_null($fieldValue)) {
            return false;
        }

        if (!is_array($fieldValue)) {
            return $this->checkEquals($condition, $fieldValue);
        }

        if (!isset($condition['value'])) {
            return false;
        }
        if (is_array($condition['value'])) {
            return count(array_intersect($condition['value'], $fieldValue)) === count($condition['value']);
        } else {
            return in_array($condition['value'], $fieldValue);
        }
    }

    private function checkStartsWith($condition, $fieldValue): bool
    {
        if (!isset($condition['value'])) {
            return false;
        }
        if (!is_string($fieldValue) || !is_string($condition['value'])) {
            return false;
        }
        return str_starts_with($fieldValue, $condition['value']);
    }

    private function checkEndsWith($condition, $fieldValue): bool
    {
        if (!isset($condition['value'])) {
            return false;
        }
        if (!is_string($fieldValue) || !is_string($condition['value'])) {
            return false;
        }
        return str_ends_with($fieldValue, $condition['value']);
    }

    private function checkIsEmpty($condition, $fieldValue): bool
    {
        if (is_array($fieldValue)) {
            return count($fieldValue) === 0;
        }

        return $fieldValue === '' || $fieldValue === null;
    }

    /**
     * Helper function to check if values are valid for numeric comparison
     */
    private function areValidNumbers($condition, $fieldValue): bool
    {
        return isset($condition['value']) &&
            $fieldValue !== null &&
            $fieldValue !== '' &&
            is_numeric($condition['value']) &&
            is_numeric($fieldValue);
    }

    private function checkGreaterThan($condition, $fieldValue): bool
    {
        if (!$this->areValidNumbers($condition, $fieldValue)) {
            return false;
        }
        return (float) $fieldValue > (float) $condition['value'];
    }

    private function checkGreaterThanEqual($condition, $fieldValue): bool
    {
        if (!$this->areValidNumbers($condition, $fieldValue)) {
            return false;
        }
        return (float) $fieldValue >= (float) $condition['value'];
    }

    private function checkLessThan($condition, $fieldValue): bool
    {
        if (!$this->areValidNumbers($condition, $fieldValue)) {
            return false;
        }
        return (float) $fieldValue < (float) $condition['value'];
    }

    private function checkLessThanEqual($condition, $fieldValue): bool
    {
        if (!$this->areValidNumbers($condition, $fieldValue)) {
            return false;
        }
        return (float) $fieldValue <= (float) $condition['value'];
    }

    private function checkPastWeek($condition, $fieldValue): bool
    {
        if (!$fieldValue) {
            return false;
        }
        $fieldDate = date('Y-m-d', strtotime($fieldValue));

        return $fieldDate <= $this->moment()->toDateString() && $fieldDate >= $this->moment()->subDays(7)->toDateString();
    }

    private function checkPastMonth($condition, $fieldValue): bool
    {
        if (!$fieldValue) {
            return false;
        }
        $fieldDate = date('Y-m-d', strtotime($fieldValue));

        return $fieldDate <= $this->moment()->toDateString() && $fieldDate >= $this->moment()->subMonths(1)->toDateString();
    }

    private function checkPastYear($condition, $fieldValue): bool
    {
        if (!$fieldValue) {
            return false;
        }
        $fieldDate = date('Y-m-d', strtotime($fieldValue));

        return $fieldDate <= $this->moment()->toDateString() && $fieldDate >= $this->moment()->subYears(1)->toDateString();
    }

    private function checkNextWeek($condition, $fieldValue): bool
    {
        if (!$fieldValue) {
            return false;
        }
        $fieldDate = date('Y-m-d', strtotime($fieldValue));

        return $fieldDate >= $this->moment()->toDateString() && $fieldDate <= $this->moment()->addDays(7)->toDateString();
    }

    private function checkNextMonth($condition, $fieldValue): bool
    {
        if (!$fieldValue) {
            return false;
        }
        $fieldDate = date('Y-m-d', strtotime($fieldValue));

        return $fieldDate >= $this->moment()->toDateString() && $fieldDate <= $this->moment()->addMonths(1)->toDateString();
    }

    private function checkNextYear($condition, $fieldValue): bool
    {
        if (!$fieldValue) {
            return false;
        }
        $fieldDate = date('Y-m-d', strtotime($fieldValue));

        return $fieldDate >= $this->moment()->toDateString() && $fieldDate <= $this->moment()->addYears(1)->toDateString();
    }

    /** Operators on the age in whole years a date answer gives, such as a date of birth, and how each compares */
    private const AGE_OPERATORS = [
        'age_equals' => '==',
        'age_does_not_equal' => '!=',
        'age_greater_than' => '>',
        'age_less_than' => '<',
        'age_greater_than_or_equal_to' => '>=',
        'age_less_than_or_equal_to' => '<=',
    ];

    private function checkAge(array $condition, $fieldValue): bool
    {
        // On the day the rule names (age_on), its missing parts taken from the day it is
        $day = self::ageDay($condition['age_on'] ?? null, self::todayOf($fieldValue, $this->moment()));
        $age = $day === null ? null : self::ageOnDay($fieldValue, $day);
        $years = $condition['value'] ?? null;
        if ($age === null || !is_numeric($years)) {
            return false;
        }
        $years = (float) $years;

        return match (self::AGE_OPERATORS[$condition['operator']]) {
            '==' => $age == $years,
            '!=' => $age != $years,
            '>' => $age > $years,
            '<' => $age < $years,
            '>=' => $age >= $years,
            '<=' => $age <= $years,
        };
    }

    /**
     * The age in whole years of someone born on a date answer's day, on the day it is at $moment where
     * the answer was given: in the time zone it carries, or UTC without one. Keep in sync with ageOn in
     * the browser's FormLogicConditionChecker.js. Someone born on 29 February is a year older from
     * 1 March in other years. Null for anything but one valid date.
     */
    public static function ageOn(mixed $fieldValue, DateTimeInterface $moment): ?int
    {
        $today = self::todayOf($fieldValue, $moment);

        return $today === null ? null : self::ageOnDay($fieldValue, $today);
    }

    /**
     * The day (Y-m-d) it is at $moment where a date answer was given: in the time zone it carries, or
     * UTC without one. Null for anything but one valid date.
     */
    private static function todayOf(mixed $fieldValue, DateTimeInterface $moment): ?string
    {
        if (!is_string($fieldValue) || FormDateValue::timestamp($fieldValue) === null) {
            return null;
        }
        $zone = preg_match('/(Z|[+-]\d{2}:\d{2})\z/', substr($fieldValue, 10), $match) && $match[1] !== 'Z' ? $match[1] : 'UTC';

        return Carbon::instance($moment)->setTimezone($zone)->format('Y-m-d');
    }

    /**
     * The day (Y-m-d) an age rule counts the age on. $on is the rule's age_on: nothing for $today;
     * {year, month, day}, each a whole number or null, filled from the bottom up (a month needs a day,
     * a year a month), its missing parts taken from $today and a day past the month's end counted as
     * its last day; or a full date answer, as rules first stored it. Null for anything else, or
     * without $today. Keep in sync with ageDay in the browser's FormLogicConditionChecker.js.
     */
    public static function ageDay(mixed $on, ?string $today): ?string
    {
        if ($today === null) {
            return null;
        }
        if ($on === null || $on === '') {
            return $today;
        }
        if (is_string($on)) {
            return FormDateValue::timestamp($on) !== null ? substr($on, 0, 10) : null;
        }
        if (!is_array($on)) {
            return null;
        }
        $parts = [];
        foreach (['year' => 9999, 'month' => 12, 'day' => 31] as $part => $max) {
            $value = $on[$part] ?? null;
            if ($value !== null && (!(is_int($value) || (is_float($value) && floor($value) == $value)) || $value < 1 || $value > $max)) {
                return null;
            }
            $parts[$part] = $value === null ? null : (int) $value;
        }
        if (($parts['year'] !== null && $parts['month'] === null) || ($parts['month'] !== null && $parts['day'] === null)) {
            return null;
        }
        $year = $parts['year'] ?? (int) substr($today, 0, 4);
        $month = $parts['month'] ?? (int) substr($today, 5, 2);
        $leap = $year % 4 === 0 && ($year % 100 !== 0 || $year % 400 === 0);
        $last = [31, $leap ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31][$month - 1];

        return sprintf('%04d-%02d-%02d', $year, $month, min($parts['day'] ?? (int) substr($today, 8, 2), $last));
    }

    /**
     * The age in whole years of someone born on a date answer's day, on $day (Y-m-d). Keep in sync
     * with ageOnDay in the browser's FormLogicConditionChecker.js. Null for anything but one valid date.
     */
    public static function ageOnDay(mixed $fieldValue, string $day): ?int
    {
        if (!is_string($fieldValue) || FormDateValue::timestamp($fieldValue) === null) {
            return null;
        }
        $born = substr($fieldValue, 0, 10);
        $age = (int) substr($day, 0, 4) - (int) substr($born, 0, 4);

        return substr($day, 5) < substr($born, 5) ? $age - 1 : $age;
    }

    private function checkAtLeastXDaysAgo($condition, $fieldValue): bool
    {
        if (!$fieldValue || !$condition['value']) {
            return false;
        }

        // Validate date is valid
        $timestamp = strtotime($fieldValue);
        if ($timestamp === false) {
            return false;
        }
        $fieldDate = date('Y-m-d', $timestamp);

        // Validate days is a valid positive number
        if (!is_numeric($condition['value'])) {
            return false;
        }
        $daysBefore = (int) $condition['value'];
        if ($daysBefore < 0) {
            return false;
        }

        // Create target date by subtracting days from today
        $targetDate = $this->moment()->subDays($daysBefore)->toDateString();

        // Return true if fieldDate is on or before the target date (X days before today)
        return $fieldDate <= $targetDate;
    }

    private function checkAtLeastXDaysFromNow($condition, $fieldValue): bool
    {
        if (!$fieldValue || !$condition['value']) {
            return false;
        }

        // Validate date is valid
        $timestamp = strtotime($fieldValue);
        if ($timestamp === false) {
            return false;
        }
        $fieldDate = date('Y-m-d', $timestamp);

        // Validate days is a valid positive number
        if (!is_numeric($condition['value'])) {
            return false;
        }
        $daysAfter = (int) $condition['value'];
        if ($daysAfter < 0) {
            return false;
        }

        // Create target date by adding days to today
        $targetDate = $this->moment()->addDays($daysAfter)->toDateString();

        // Return true if fieldDate is on or after the target date (X days after today)
        return $fieldDate >= $targetDate;
    }

    private function checkWithinPastXDays($condition, $fieldValue): bool
    {
        if (!$fieldValue || !$condition['value']) {
            return false;
        }

        // Validate date is valid
        $timestamp = strtotime($fieldValue);
        if ($timestamp === false) {
            return false;
        }
        $fieldDate = date('Y-m-d', $timestamp);

        // Validate days is a valid positive number
        if (!is_numeric($condition['value'])) {
            return false;
        }
        $daysBefore = (int) $condition['value'];
        if ($daysBefore < 0) {
            return false;
        }

        // Create target date by subtracting days from today
        $targetDate = $this->moment()->subDays($daysBefore)->toDateString();
        $today = $this->moment()->toDateString();

        // Return true if fieldDate is between target date (X days ago) and today (inclusive)
        return $fieldDate >= $targetDate && $fieldDate <= $today;
    }

    private function checkWithinNextXDays($condition, $fieldValue): bool
    {
        if (!$fieldValue || !$condition['value']) {
            return false;
        }

        // Validate date is valid
        $timestamp = strtotime($fieldValue);
        if ($timestamp === false) {
            return false;
        }
        $fieldDate = date('Y-m-d', $timestamp);

        // Validate days is a valid positive number
        if (!is_numeric($condition['value'])) {
            return false;
        }
        $daysAfter = (int) $condition['value'];
        if ($daysAfter < 0) {
            return false;
        }

        // Create target date by adding days to today
        $targetDate = $this->moment()->addDays($daysAfter)->toDateString();
        $today = $this->moment()->toDateString();

        // Return true if fieldDate is between today and target date (X days from now) (inclusive)
        return $fieldDate >= $today && $fieldDate <= $targetDate;
    }

    private function checkLength($condition, $fieldValue, $operator = '==='): bool
    {
        if (!$fieldValue || !is_string($fieldValue) || strlen($fieldValue) === 0) {
            return false;
        }
        if (!isset($condition['value']) || !is_numeric($condition['value'])) {
            return false;
        }
        switch ($operator) {
            case '===':
                return strlen($fieldValue) === (int) $condition['value'];
            case '!==':
                return strlen($fieldValue) !== (int) $condition['value'];
            case '>':
                return strlen($fieldValue) > (int) $condition['value'];
            case '>=':
                return strlen($fieldValue) >= (int) $condition['value'];
            case '<':
                return strlen($fieldValue) < (int) $condition['value'];
            case '<=':
                return strlen($fieldValue) <= (int) $condition['value'];
        }

        return false;
    }

    private function checkExistsInSubmissions($condition, $fieldValue): bool
    {
        if (!$fieldValue || !isset($condition['property_meta']['id'])) {
            return false;
        }

        $formId = $this->formData['form']['id'] ?? null;
        if (!$formId) {
            return false;
        }

        $fieldId = $condition['property_meta']['id'];

        // Validate field ID format to prevent SQL injection
        // Field IDs should only contain alphanumeric characters, underscores, and hyphens
        if (!preg_match('/^[a-zA-Z0-9_-]+$/', $fieldId)) {
            return false;
        }

        $dbConnection = DB::connection()->getDriverName();

        $query = FormSubmission::where('form_id', $formId)
            ->where('status', '!=', FormSubmission::STATUS_PARTIAL);

        // SQLite does not support row-level locking for this query path.
        if ($dbConnection !== 'sqlite') {
            $query->lockForUpdate();
        }

        if ($dbConnection === 'mysql') {
            // MySQL: Use fully parameterized JSON path query
            // JSON_EXTRACT with CONCAT for safe field ID handling
            if (is_array($fieldValue)) {
                // For array values (multi_select, matrix)
                $query->whereRaw(
                    "JSON_CONTAINS(JSON_EXTRACT(data, CONCAT('\$.\"', ?, '\"')), ?)",
                    [$fieldId, json_encode($fieldValue)]
                );
            } else {
                // For scalar values
                $query->whereRaw(
                    "JSON_UNQUOTE(JSON_EXTRACT(data, CONCAT('\$.\"', ?, '\"'))) = ?",
                    [$fieldId, $fieldValue]
                );
            }
        } elseif ($dbConnection === 'pgsql') {
            // PostgreSQL: Use parameterized queries with -> operator
            if (is_array($fieldValue)) {
                // For array values (multi_select, matrix)
                $query->whereRaw("data->? @> ?::jsonb", [
                    $fieldId,
                    json_encode($fieldValue)
                ]);
            } else {
                // For scalar values
                $query->whereRaw("data->? = ?::jsonb", [$fieldId, json_encode($fieldValue)]);
            }
        } elseif ($dbConnection === 'sqlite') {
            // SQLite JSON1: compare extracted JSON values from submissions.
            $jsonPath = '$."' . $fieldId . '"';

            if (is_array($fieldValue)) {
                $query->whereRaw("json_extract(data, ?) = json(?)", [
                    $jsonPath,
                    json_encode($fieldValue),
                ]);
            } else {
                $query->whereRaw("json_extract(data, ?) = ?", [$jsonPath, $fieldValue]);
            }
        } else {
            return false;
        }

        return $query->exists();
    }

    private function textConditionMet(array $propertyCondition, $value): bool
    {
        switch ($propertyCondition['operator']) {
            case 'equals':
                return $this->checkEquals($propertyCondition, $value);
            case 'does_not_equal':
                return !$this->checkEquals($propertyCondition, $value);
            case 'contains':
                return $this->checkContains($propertyCondition, $value);
            case 'does_not_contain':
                return !$this->checkContains($propertyCondition, $value);
            case 'starts_with':
                return $this->checkStartsWith($propertyCondition, $value);
            case 'ends_with':
                return $this->checkEndsWith($propertyCondition, $value);
            case 'is_empty':
                return $this->checkIsEmpty($propertyCondition, $value);
            case 'is_not_empty':
                return !$this->checkIsEmpty($propertyCondition, $value);
            case 'content_length_equals':
                return $this->checkLength($propertyCondition, $value, '===');
            case 'content_length_does_not_equal':
                return $this->checkLength($propertyCondition, $value, '!==');
            case 'content_length_greater_than':
                return $this->checkLength($propertyCondition, $value, '>');
            case 'content_length_greater_than_or_equal_to':
                return $this->checkLength($propertyCondition, $value, '>=');
            case 'content_length_less_than':
                return $this->checkLength($propertyCondition, $value, '<');
            case 'content_length_less_than_or_equal_to':
                return $this->checkLength($propertyCondition, $value, '<=');
            case 'matches_regex':
                if (! is_string($propertyCondition['value']) || ! is_string($value)) {
                    return false;
                }
                return FormRegex::matches($propertyCondition['value'], $value) ?? false;
            case 'does_not_match_regex':
                if (! is_string($propertyCondition['value']) || ! is_string($value)) {
                    return true;
                }
                $matches = FormRegex::matches($propertyCondition['value'], $value);

                return $matches === null ? false : ! $matches;
            case 'exists_in_submissions':
                return $this->checkExistsInSubmissions($propertyCondition, $value);
            case 'does_not_exist_in_submissions':
                return !$this->checkExistsInSubmissions($propertyCondition, $value);
        }

        return false;
    }

    private function numberConditionMet(array $propertyCondition, $value): bool
    {
        switch ($propertyCondition['operator']) {
            case 'equals':
                return $this->checkEquals($propertyCondition, $value);
            case 'does_not_equal':
                return !$this->checkEquals($propertyCondition, $value);
            case 'greater_than':
                return $this->checkGreaterThan($propertyCondition, $value);
            case 'less_than':
                return $this->checkLessThan($propertyCondition, $value);
            case 'greater_than_or_equal_to':
                return $this->checkGreaterThanEqual($propertyCondition, $value);
            case 'less_than_or_equal_to':
                return $this->checkLessThanEqual($propertyCondition, $value);
            case 'is_empty':
                return $this->checkIsEmpty($propertyCondition, $value);
            case 'is_not_empty':
                return !$this->checkIsEmpty($propertyCondition, $value);
            case 'content_length_equals':
                return $this->checkLength($propertyCondition, $value, '===');
            case 'content_length_does_not_equal':
                return $this->checkLength($propertyCondition, $value, '!==');
            case 'content_length_greater_than':
                return $this->checkLength($propertyCondition, $value, '>');
            case 'content_length_greater_than_or_equal_to':
                return $this->checkLength($propertyCondition, $value, '>=');
            case 'content_length_less_than':
                return $this->checkLength($propertyCondition, $value, '<');
            case 'content_length_less_than_or_equal_to':
                return $this->checkLength($propertyCondition, $value, '<=');
            case 'exists_in_submissions':
                return $this->checkExistsInSubmissions($propertyCondition, $value);
            case 'does_not_exist_in_submissions':
                return !$this->checkExistsInSubmissions($propertyCondition, $value);
        }

        return false;
    }

    private function checkboxConditionMet(array $propertyCondition, $value): bool
    {
        // Treat null or missing values as false
        if ($value === null || !isset($value)) {
            $value = false;
        }

        switch ($propertyCondition['operator']) {
            case 'is_checked':
                return $value === true;
            case 'is_not_checked':
                return $value === false;
                // Legacy operators
            case 'equals':
                return $value === true;
            case 'does_not_equal':
                return $value === false;
        }

        return false;
    }

    private function selectConditionMet(array $propertyCondition, $value): bool
    {
        switch ($propertyCondition['operator']) {
            case 'equals':
                return $this->checkEquals($propertyCondition, $value);
            case 'does_not_equal':
                return !$this->checkEquals($propertyCondition, $value);
            case 'is_empty':
                return $this->checkIsEmpty($propertyCondition, $value);
            case 'is_not_empty':
                return !$this->checkIsEmpty($propertyCondition, $value);
            case 'exists_in_submissions':
                return $this->checkExistsInSubmissions($propertyCondition, $value);
            case 'does_not_exist_in_submissions':
                return !$this->checkExistsInSubmissions($propertyCondition, $value);
        }

        return false;
    }

    private function dateConditionMet(array $propertyCondition, $value): bool
    {
        if (in_array($propertyCondition['operator'], ['equals', 'before', 'after', 'on_or_before', 'on_or_after'], true)) {
            $field = $this->dateFields[$propertyCondition['property_meta']['id'] ?? ''] ?? null;
            $withTime = $field !== null ? (bool) ($field['with_time'] ?? false) : (bool) ($propertyCondition['property_meta']['with_time'] ?? true);
            $left = FormDateValue::comparisonValue($value, $withTime);
            $right = FormDateValue::comparisonValue($propertyCondition['value'] ?? null, $withTime);
            if ($left === null || $right === null) {
                return false;
            }

            return match ($propertyCondition['operator']) {
                'equals' => $left === $right,
                'before' => $left < $right,
                'after' => $left > $right,
                'on_or_before' => $left <= $right,
                'on_or_after' => $left >= $right,
            };
        }
        if (isset(self::AGE_OPERATORS[$propertyCondition['operator']])) {
            return $this->checkAge($propertyCondition, $value);
        }
        switch ($propertyCondition['operator']) {
            case 'at_least_x_days_ago':
                return $this->checkAtLeastXDaysAgo($propertyCondition, $value);
            case 'at_least_x_days_from_now':
                return $this->checkAtLeastXDaysFromNow($propertyCondition, $value);
            case 'within_past_x_days':
                return $this->checkWithinPastXDays($propertyCondition, $value);
            case 'within_next_x_days':
                return $this->checkWithinNextXDays($propertyCondition, $value);
            case 'is_empty':
                return $this->checkIsEmpty($propertyCondition, $value);
            case 'past_week':
                return $this->checkPastWeek($propertyCondition, $value);
            case 'past_month':
                return $this->checkPastMonth($propertyCondition, $value);
            case 'past_year':
                return $this->checkPastYear($propertyCondition, $value);
            case 'next_week':
                return $this->checkNextWeek($propertyCondition, $value);
            case 'next_month':
                return $this->checkNextMonth($propertyCondition, $value);
            case 'next_year':
                return $this->checkNextYear($propertyCondition, $value);
            case 'exists_in_submissions':
                return $this->checkExistsInSubmissions($propertyCondition, $value);
            case 'does_not_exist_in_submissions':
                return !$this->checkExistsInSubmissions($propertyCondition, $value);
        }

        return false;
    }

    private function multiSelectConditionMet(array $propertyCondition, $value): bool
    {
        switch ($propertyCondition['operator']) {
            case 'contains':
                return $this->checkListContains($propertyCondition, $value);
            case 'does_not_contain':
                return !$this->checkListContains($propertyCondition, $value);
            case 'is_empty':
                return $this->checkIsEmpty($propertyCondition, $value);
            case 'is_not_empty':
                return !$this->checkIsEmpty($propertyCondition, $value);
            case 'exists_in_submissions':
                return $this->checkExistsInSubmissions($propertyCondition, $value);
            case 'does_not_exist_in_submissions':
                return !$this->checkExistsInSubmissions($propertyCondition, $value);
        }

        return false;
    }

    private function filesConditionMet(array $propertyCondition, $value): bool
    {
        switch ($propertyCondition['operator']) {
            case 'is_empty':
                return $this->checkIsEmpty($propertyCondition, $value);
            case 'is_not_empty':
                return !$this->checkIsEmpty($propertyCondition, $value);
        }

        return false;
    }

    private function matrixConditionMet(array $propertyCondition, $value): bool
    {
        switch ($propertyCondition['operator']) {
            case 'equals':
                return $this->checkMatrixEquals($propertyCondition, $value);
            case 'does_not_equal':
                return !$this->checkMatrixEquals($propertyCondition, $value);
            case 'contains':
                return $this->checkMatrixContains($propertyCondition, $value);
            case 'does_not_contain':
                return !$this->checkMatrixContains($propertyCondition, $value);
            case 'exists_in_submissions':
                return $this->checkExistsInSubmissions($propertyCondition, $value);
            case 'does_not_exist_in_submissions':
                return !$this->checkExistsInSubmissions($propertyCondition, $value);
        }

        return false;
    }

    private function paymentConditionMet(array $propertyCondition, $value): bool
    {
        switch ($propertyCondition['operator']) {
            case 'paid':
                return $this->checkPaid($propertyCondition, $value);
            case 'not_paid':
                return !$this->checkPaid($propertyCondition, $value);
        }

        return false;
    }

    private function checkPaid($propertyCondition, $value): bool
    {
        return ($value) ? str_starts_with($value, 'pi_') : false;
    }
}

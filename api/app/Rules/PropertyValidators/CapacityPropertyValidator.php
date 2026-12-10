<?php

namespace App\Rules\PropertyValidators;

use App\Service\Forms\FormOptionCapacity;

/**
 * Validates the places of checkbox, number and date fields (see FormOptionCapacity): a checkbox or
 * number field's own capacity and shared places, a date field's places per day.
 */
class CapacityPropertyValidator implements PropertyValidatorInterface
{
    public function validate(array $property, int $index, array $context): array
    {
        $type = $property['type'] ?? null;
        if (!in_array($type, [...FormOptionCapacity::FIELD_TAKERS, 'date'], true)) {
            return [];
        }
        $errors = FormOptionCapacity::fieldSettingErrors($property);
        $capacity = $property['capacity'] ?? null;
        if ($capacity !== null && (!is_int($capacity) || $capacity < 0)) {
            $errors['capacity'] = 'The places must be a whole number of at least 0, or empty for no limit.';
        }
        if ($type === 'date') {
            if ($capacity !== null && !FormOptionCapacity::isDayField($property)) {
                $errors['capacity'] = 'Places per day need a date question without a time or a date range.';
            }

            return $errors;
        }
        $pools = is_array($context['capacity_pools'] ?? null) ? $context['capacity_pools'] : null;
        if (($error = FormOptionCapacity::poolListError($property, $pools)) !== null) {
            $errors[FormOptionCapacity::POOLS] = $error;
        }

        return $errors;
    }
}

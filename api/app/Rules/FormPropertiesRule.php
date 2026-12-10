<?php

namespace App\Rules;

use App\Models\Workspace;
use App\Rules\PropertyValidators\CapacityPropertyValidator;
use App\Rules\PropertyValidators\CorePropertyValidator;
use App\Rules\PropertyValidators\DateComparisonPropertyValidator;
use App\Rules\PropertyValidators\LogicPropertyValidator;
use App\Rules\PropertyValidators\PaymentPropertyValidator;
use App\Rules\PropertyValidators\PropertyValidatorInterface;
use App\Rules\PropertyValidators\SelectOptionsPropertyValidator;
use App\Rules\PropertyValidators\TypePropertyValidator;
use App\Service\Forms\FormOptionCapacity;
use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\ValidatorAwareRule;
use Illuminate\Validation\Validator;

/**
 * Single-pass validation rule for form properties.
 * Replaces Laravel's wildcard validation (properties.*) with a more efficient
 * single loop that validates all properties at once.
 *
 * This dramatically improves performance for forms with many properties
 * by avoiding Laravel's validation framework overhead per property.
 */
class FormPropertiesRule implements ValidationRule, ValidatorAwareRule, DataAwareRule
{
    /**
     * @var PropertyValidatorInterface[]
     */
    private array $validators = [];

    private ?Workspace $workspace;

    private ?Validator $validator = null;

    private array $data = [];

    public function __construct(?Workspace $workspace = null)
    {
        $this->workspace = $workspace;

        // Register validators in order of execution
        $this->validators = [
            new CorePropertyValidator(),
            new TypePropertyValidator(),
            new PaymentPropertyValidator($workspace),
            new LogicPropertyValidator(),
            new DateComparisonPropertyValidator(),
            new SelectOptionsPropertyValidator(),
            new CapacityPropertyValidator(),
        ];
    }

    /**
     * Set the current validator.
     */
    public function setValidator(Validator $validator): static
    {
        $this->validator = $validator;
        return $this;
    }

    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    /**
     * Run the validation rule.
     *
     * @param  \Closure(string): \Illuminate\Translation\PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (!is_array($value)) {
            $fail('Properties must be an array.');
            return;
        }

        $allErrors = [];
        $context = [
            'properties' => $value,
            'computed_variables' => is_array($this->data['computed_variables'] ?? null)
                ? $this->data['computed_variables']
                : [],
            'workspace' => $this->workspace,
            // The form's shared places, which options name (see FormOptionCapacity); null when the
            // settings are not given, as when duplicating a form or changing only its fields
            'capacity_pools' => is_array($this->data['settings'] ?? null) ? FormOptionCapacity::allPools($this->data['settings']) : null,
        ];

        $seenIds = [];

        // Single pass through all properties
        foreach ($value as $index => $property) {
            if (!is_array($property)) {
                $allErrors["properties.{$index}"] = ["Property at index {$index} must be an array."];
                continue;
            }

            $propertyId = $property['id'] ?? null;
            if (is_string($propertyId) && $propertyId !== '') {
                if (isset($seenIds[$propertyId])) {
                    $firstIndex = $seenIds[$propertyId];
                    $allErrors["properties.{$index}.id"][] = "The field ID [{$propertyId}] is already used by field ".($firstIndex + 1).'.';
                } else {
                    $seenIds[$propertyId] = $index;
                }
            }

            // Run each validator on this property
            foreach ($this->validators as $validator) {
                $propertyErrors = $validator->validate($property, $index, $context);

                // Collect errors with proper attribute keys
                foreach ($propertyErrors as $field => $message) {
                    $errorKey = "properties.{$index}.{$field}";
                    if (!isset($allErrors[$errorKey])) {
                        $allErrors[$errorKey] = [];
                    }
                    $allErrors[$errorKey][] = $message;
                }
            }
        }

        // Shared places counted per day: by a date field of the form without a time or a range
        if (is_array($this->data['settings'] ?? null) && is_array($this->data['settings'][FormOptionCapacity::POOLS] ?? null)) {
            $dayFields = collect($value)->filter(fn ($property) => FormOptionCapacity::isDayField($property))->pluck('id')->all();
            foreach ($this->data['settings'][FormOptionCapacity::POOLS] as $poolIndex => $pool) {
                $date = is_array($pool) ? ($pool['per_date'] ?? null) : null;
                if ($date !== null && !in_array($date, $dayFields, true)) {
                    $name = is_string($pool['name'] ?? null) ? $pool['name'] : 'Shared places';
                    $allErrors["settings.capacity_pools.{$poolIndex}.per_date"][] = "“{$name}” are counted each day of a date question the form no longer has, or one with a time or an end date: count them in total or each day of another date question.";
                }
            }
        }

        // Add errors directly to the validator's message bag
        // This ensures proper error format matching Laravel's wildcard validation
        if ($this->validator && !empty($allErrors)) {
            foreach ($allErrors as $errorKey => $messages) {
                foreach ($messages as $message) {
                    $this->validator->errors()->add($errorKey, $message);
                }
            }
            // Trigger a generic fail to mark validation as failed
            // The actual errors are already in the message bag
            $fail('One or more properties have validation errors.');
        }
    }
}

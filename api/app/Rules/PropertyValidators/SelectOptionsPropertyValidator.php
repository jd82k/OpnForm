<?php

namespace App\Rules\PropertyValidators;

use App\Service\Forms\FormOptionCapacity;
use App\Service\Forms\FormOptionStates;

/**
 * Validates select and multi-select options including image support.
 * Ensures options have required fields and validates images based on display mode.
 */
class SelectOptionsPropertyValidator implements PropertyValidatorInterface
{
    /**
     * Valid option display modes.
     */
    private const OPTION_DISPLAY_MODES = ['text_only', 'text_and_image', 'image_only'];

    /**
     * Valid option image sizes.
     */
    private const OPTION_IMAGE_SIZES = ['sm', 'md', 'lg'];

    /**
     * Display modes that require images.
     */
    private const IMAGE_REQUIRED_MODES = ['text_and_image', 'image_only'];

    public function validate(array $property, int $index, array $context): array
    {
        $errors = [];
        $type = $property['type'] ?? null;

        // Only validate select and multi_select types
        if (!in_array($type, ['select', 'multi_select'])) {
            return $errors;
        }

        // Validate option_display_mode
        $optionDisplayMode = $property['option_display_mode'] ?? 'text_only';
        if (!in_array($optionDisplayMode, self::OPTION_DISPLAY_MODES)) {
            $errors['option_display_mode'] = 'The option display mode must be one of: ' . implode(', ', self::OPTION_DISPLAY_MODES) . '.';
        }

        // Validate option_image_size (only when images are enabled)
        if (isset($property['option_image_size'])) {
            if (!in_array($property['option_image_size'], self::OPTION_IMAGE_SIZES)) {
                $errors['option_image_size'] = 'The option image size must be one of: ' . implode(', ', self::OPTION_IMAGE_SIZES) . '.';
            }
        }

        $pools = is_array($context['capacity_pools'] ?? null) ? $context['capacity_pools'] : null;
        $errors += $this->validateCapacitySettings($property, $pools);

        // Validate options array
        $options = $property[$type]['options'] ?? null;
        $allowsCreation = ($property['allow_creation'] ?? false) === true;

        if (!is_array($options)) {
            if ($allowsCreation && $options === null) {
                return $errors;
            }

            $errors["{$type}.options"] = $options === null
                ? 'At least one option is required.'
                : 'The options must be an array.';
            return $errors;
        }

        if (count($options) < 1 && ! $allowsCreation) {
            $errors["{$type}.options"] = 'At least one option is required.';
            return $errors;
        }

        $requiresImage = in_array($optionDisplayMode, self::IMAGE_REQUIRED_MODES);

        // Validate each option
        foreach ($options as $optionIndex => $option) {
            $optionErrors = $this->validateOption($option, $optionIndex, $type, $requiresImage, $pools);
            foreach ($optionErrors as $field => $message) {
                $errors["{$type}.options.{$optionIndex}.{$field}"] = $message;
            }
        }

        return $errors;
    }

    /**
     * The field's settings for its options' capacities (see FormOptionCapacity).
     *
     * @param  array<string, int|null>|null  $pools  The form's shared places, null if not given
     */
    private function validateCapacitySettings(array $property, ?array $pools): array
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
        $limited = collect(FormOptionStates::options($property))
            ->contains(fn ($option) => FormOptionCapacity::capacity($option) !== null
                || self::namedPools($option, $pools) !== []);
        if ($limited && (!is_string($property['id'] ?? null) || !FormOptionCapacity::isFieldId($property['id']))) {
            $errors['id'] = 'Options can have places only on a field whose id has letters, digits, - or _, and is not only digits.';
        }
        $show = $property['capacity_show_remaining'] ?? null;
        if ($show !== null && !is_bool($show)) {
            $errors['capacity_show_remaining'] = 'Showing the places left must be true or false.';
        }

        return $errors;
    }

    /**
     * The ids of the form's shared places the option names, each once; without the form's settings,
     * every id that could be one.
     *
     * @param  array<string, int|null>|null  $pools
     * @return string[]
     */
    private static function namedPools(mixed $option, ?array $pools): array
    {
        if ($pools !== null) {
            return FormOptionCapacity::optionPools($option, $pools);
        }
        $ids = is_array($option) && is_array($option[FormOptionCapacity::POOLS] ?? null) ? $option[FormOptionCapacity::POOLS] : [];

        return array_values(array_unique(array_filter($ids, fn ($id) => FormOptionCapacity::isPoolId($id))));
    }

    /**
     * Validate a single option.
     */
    private function validateOption(mixed $option, int $optionIndex, string $type, bool $requiresImage, ?array $pools): array
    {
        $errors = [];

        if (!is_array($option)) {
            $errors[''] = 'Option must be an array.';
            return $errors;
        }

        // Option names are the persisted response values and must be usable strings.
        // In particular, "0" is a valid option name and must not be treated as empty.
        if (! array_key_exists('name', $option)
            || $option['name'] === null
            || (is_string($option['name']) && trim($option['name']) === '')) {
            $errors['name'] = 'The option name is required.';
        } elseif (!is_string($option['name'])) {
            $errors['name'] = 'The option name must be a string.';
        }

        // How many completed submissions may choose the option (see FormOptionCapacity)
        $capacity = $option['capacity'] ?? null;
        if ($capacity !== null && (!is_int($capacity) || $capacity < 0)) {
            $errors['capacity'] = 'The capacity must be a whole number of at least 0, or empty for no limit.';
        }
        // The form's shared places it takes from
        $optionPools = $option[FormOptionCapacity::POOLS] ?? null;
        if ($optionPools !== null && (!is_array($optionPools) || !array_is_list($optionPools)
            || count(self::namedPools($option, $pools)) !== count($optionPools))) {
            $errors[FormOptionCapacity::POOLS] = 'The shared places must be a list of the form\'s shared places, each once.';
        }

        // Validate option image based on display mode
        $image = $option['image'] ?? null;

        // Image is required for text_and_image and image_only modes
        if ($requiresImage && empty($image)) {
            $errors['image'] = 'The image field is required for select options.';
        }

        // If image is provided, validate it's a valid URL
        if (!empty($image) && !filter_var($image, FILTER_VALIDATE_URL)) {
            $errors['image'] = 'The image must be a valid URL.';
        }

        return $errors;
    }
}

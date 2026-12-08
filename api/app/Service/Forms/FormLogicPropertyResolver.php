<?php

namespace App\Service\Forms;

use App\Models\Forms\Form;
use DateTimeInterface;

/**
 * A field's logic is one rule (conditions, actions) or a list of them, in order. Each rule's actions
 * can hide or show the field, make it required or optional, and disable or enable it. For each of
 * the three, the first rule that has an action on it and whose conditions are met decides; when none
 * does, the field's own setting counts. A rule's action that changes the setting wins over one that
 * keeps it, so one rule decides as logic always did before rules could be several.
 * Keep in sync with client/lib/forms/FormLogicPropertyResolver.js.
 */
class FormLogicPropertyResolver
{
    private const SETTINGS = [
        'hidden' => ['on' => 'hide-block', 'off' => 'show-block'],
        'required' => ['on' => 'require-answer', 'off' => 'make-it-optional'],
        'disabled' => ['on' => 'disable-block', 'off' => 'enable-block'],
    ];

    private $property = [];

    private $formData = [];

    private $logic = false;

    /**
     * @param  DateTimeInterface|null  $now  The moment to decide conditions on the current time at, e.g.
     *                                       when the submission was made; the current time if null
     */
    public function __construct(private array $prop, private array $values, private ?Form $form = null, private ?DateTimeInterface $now = null)
    {
        $this->property = $prop;
        $this->formData = $values;
        $this->logic = isset($this->property['logic']) ? $this->property['logic'] : false;
    }

    public static function isRequired(array $property, array $values, ?Form $form = null, ?DateTimeInterface $now = null): bool
    {
        return (new self($property, $values, $form, $now))->shouldBeRequired();
    }

    public static function isHidden(array $property, array $values, ?Form $form = null, ?DateTimeInterface $now = null): bool
    {
        return (new self($property, $values, $form, $now))->shouldBeHidden();
    }

    /**
     * Whether the field is hidden in the form to carry a value: a URL parameter, a default value or a
     * generated ID. Logic never shows it, so its answer is kept although respondents never see it.
     * Keep in sync with carriesHiddenValue in client/lib/forms/hidden-by-logic.js.
     */
    public static function carriesHiddenValue(array $property): bool
    {
        if (!($property['hidden'] ?? false)) {
            return false;
        }
        if (($property['generates_uuid'] ?? false) || ($property['generates_auto_increment_id'] ?? false)) {
            return true;
        }
        return !self::hasAction($property, 'show-block');
    }

    /**
     * The field's logic rules, in order: its logic is one rule (an object) or a list of them.
     *
     * @return array<int, array>
     */
    public static function rules(array $property): array
    {
        $logic = $property['logic'] ?? null;
        if (!is_array($logic) || $logic === []) {
            return [];
        }
        if (!array_is_list($logic)) {
            return [$logic];
        }

        return array_values(array_filter($logic, fn ($rule) => is_array($rule) && ($rule === [] || !array_is_list($rule))));
    }

    /** Whether any of the field's rules has this action. */
    public static function hasAction(array $property, string $action): bool
    {
        foreach (self::rules($property) as $rule) {
            if (is_array($rule['actions'] ?? null) && in_array($action, $rule['actions'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The ids of the fields the form's logic hides from a respondent with these answers: fields shown
     * in the form that logic hides, and fields hidden in the form that logic shows while its
     * conditions are not met. Their answers count for nothing: they are neither validated nor kept,
     * and the logic of other fields does not see them, so a field that depends on a hidden field is
     * decided as if that field had no answer, as the respondent sees it. Fields that carry a hidden
     * value keep theirs (see carriesHiddenValue).
     *
     * Each round decides every field from the answers to the fields not hidden in the round before,
     * and from its own answer, so a field that hides itself once answered stays hidden. Fields that
     * depend on one another without a loop settle within as many rounds as there are such fields; a
     * loop that never settles ends with the last round.
     * Keep in sync with fieldsHiddenByLogic in client/lib/forms/hidden-by-logic.js.
     */
    public static function fieldsHiddenByLogic(array $values, Form $form, ?DateTimeInterface $now = null): array
    {
        $fields = array_values(array_filter($form->properties ?? [], function ($property) {
            return is_array($property)
                && isset($property['id'], $property['type'])
                && !empty($property['logic'])
                && !str_starts_with($property['type'], 'nf-')
                && !self::carriesHiddenValue($property);
        }));

        $hidden = [];
        for ($round = 0; $round <= count($fields); $round++) {
            $visibleValues = array_diff_key($values, array_flip($hidden));
            $next = [];
            foreach ($fields as $field) {
                $fieldValues = array_key_exists($field['id'], $values)
                    ? $visibleValues + [$field['id'] => $values[$field['id']]]
                    : $visibleValues;
                if (self::isHidden($field, $fieldValues, $form, $now)) {
                    $next[] = $field['id'];
                }
            }
            if ($next === $hidden) {
                break;
            }
            $hidden = $next;
        }

        return $hidden;
    }

    private function evaluateConditions(array $conditions): bool
    {
        if ($this->form) {
            return FormLogicConditionChecker::conditionsMetWithForm(
                $conditions,
                $this->formData,
                $this->form,
                $this->now
            );
        }

        return FormLogicConditionChecker::conditionsMet($conditions, $this->formData);
    }

    /** The setting ("hidden", "required" or "disabled") as the field's rules decide it. */
    private function decide(string $setting): bool
    {
        $own = (bool) ($this->property[$setting] ?? false);
        $change = $own ? self::SETTINGS[$setting]['off'] : self::SETTINGS[$setting]['on'];
        $keep = $own ? self::SETTINGS[$setting]['on'] : self::SETTINGS[$setting]['off'];
        foreach (self::rules($this->property) as $rule) {
            $actions = is_array($rule['actions'] ?? null) ? $rule['actions'] : [];
            $changes = in_array($change, $actions, true);
            if (!$changes && !in_array($keep, $actions, true)) {
                continue;
            }
            if (!is_array($rule['conditions'] ?? null) || !$this->evaluateConditions($rule['conditions'])) {
                continue;
            }

            return $changes ? !$own : $own;
        }

        return $own;
    }

    public function shouldBeRequired(): bool
    {
        return $this->decide('required');
    }

    public function shouldBeHidden(): bool
    {
        return $this->decide('hidden');
    }

    public function shouldBeDisabled(): bool
    {
        return $this->decide('disabled');
    }
}

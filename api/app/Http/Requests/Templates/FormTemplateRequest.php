<?php

namespace App\Http\Requests\Templates;

use App\Service\Forms\FormOptionCapacity;
use App\Models\Template;
use Illuminate\Foundation\Http\FormRequest;

class FormTemplateRequest extends FormRequest
{
    private const LIST_FIELDS = [
        'types',
        'industries',
        'related_templates',
        'questions',
    ];

    public const IGNORED_KEYS = [
        'id',
        'creator',
        'cleanings',
        'closes_at',
        'opens_at',
        'deleted_at',
        'updated_at',
        'form_pending_submission_key',
        'is_closed',
        'is_not_yet_open',
        'is_password_protected',
        'last_edited_human',
        'max_number_of_submissions_reached',
        'removed_properties',
        'creator_id',
        'extra',
        'workspace',
        'workspace_id',
        'submissions',
        'submissions_count',
        'views',
        'views_count',
        'visibility',
        'webhook_url',
    ];

    /**
     * @return array<string, mixed>
     */
    public function rules()
    {
        $slugRule = '';
        $templateId = $this->route('id');
        if ($templateId !== null) {
            $slugRule = ',' . $templateId;
        }

        return [
            'form' => 'required|array',
            'publicly_listed' => 'sometimes|boolean',
            'name' => 'required|string|max:60',
            'slug' => 'required|string|alpha_dash|unique:templates,slug' . $slugRule,
            'short_description' => 'required|string|max:1000',
            'description' => 'required|string',
            'image_url' => 'required|string',
            'types' => 'array',
            'industries' => 'array',
            'related_templates' => 'array',
            'questions' => 'array',
        ];
    }

    public function getTemplate(): Template
    {
        $template = new Template($this->getMutableAttributes(includeOptionalListFields: true));
        $template->creator_id = $this->user()?->id;

        return $template;
    }

    /**
     * @return array<string, mixed>
     */
    public function getUpdateAttributes(): array
    {
        return $this->getMutableAttributes(includeOptionalListFields: false);
    }

    /**
     * @return array<string, mixed>
     */
    private function getMutableAttributes(bool $includeOptionalListFields): array
    {
        $attributes = [
            'name' => $this->input('name'),
            'slug' => $this->input('slug'),
            'short_description' => $this->input('short_description'),
            'description' => $this->input('description'),
            'image_url' => $this->input('image_url'),
            'structure' => $this->cleanFormStructure($this->input('form', [])),
        ];

        foreach (self::LIST_FIELDS as $key) {
            if ($includeOptionalListFields || $this->has($key)) {
                $attributes[$key] = $this->arrayInput($key);
            }
        }

        if ($this->canSetPubliclyListed() && $this->has('publicly_listed')) {
            $attributes['publicly_listed'] = $this->boolean('publicly_listed');
        }

        return $attributes;
    }

    /**
     * @param  array<string, mixed>  $structure
     * @return array<string, mixed>
     */
    private function cleanFormStructure(array $structure): array
    {
        foreach (self::IGNORED_KEYS as $key) {
            unset($structure[$key]);
        }
        // The team's view of a form shows how many chose each limited option: not for a template
        if (is_array($structure['properties'] ?? null)) {
            $structure['properties'] = FormOptionCapacity::withoutCounts($structure['properties']);
        }
        if (array_key_exists('settings', $structure)) {
            $structure['settings'] = FormOptionCapacity::settingsWithoutCounts($structure['settings']);
        }

        return $structure;
    }

    private function arrayInput(string $key): array
    {
        $value = $this->input($key);

        return is_array($value) ? $value : [];
    }

    private function canSetPubliclyListed(): bool
    {
        $user = $this->user();

        return $user !== null && ($user->admin || $user->template_editor);
    }
}

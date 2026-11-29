<?php

declare(strict_types=1);

namespace Kalaka\Forms\Api;

use Kalaka\Forms\Engine\Condition\Condition;

/** A field block of a form's definition, with the attributes as authored. */
final readonly class FormField
{
    public const CONTACT_EMAIL_BLOCK = 'kalaka/email-field';
    public const DISPLAY_NAME_BLOCK = 'kalaka/name-field';
    /** The one block that has a hidden mode (`hidden`, events-and-forms.md, "Fields"). */
    public const HIDDEN_CAPABLE_BLOCK = 'kalaka/text-field';

    /**
     * @param array<string, mixed> $attributes
     * @param list<FormBranch> $branches the branches the field sits in, outermost first; none outside any
     * @param array<string, Condition> $optionConditions a choice or request field's option value → its availability
     *     condition (S76), for the options that have one; passed along outside the engine, never inspected (N1)
     * @param int|null $page the number of the page the field sits on; null in a form without pages
     */
    public function __construct(
        public string $key,
        public string $blockName,
        public array $attributes,
        public array $branches = [],
        public array $optionConditions = [],
        public ?int $page = null,
    ) {
    }

    public function label(): string
    {
        $label = $this->attributes['label'] ?? '';

        return is_string($label) ? $label : '';
    }

    public function isContactEmail(): bool
    {
        return $this->blockName === self::CONTACT_EMAIL_BLOCK && ($this->attributes['contactEmail'] ?? false) === true;
    }

    public function isDisplayName(): bool
    {
        return $this->blockName === self::DISPLAY_NAME_BLOCK && ($this->attributes['displayName'] ?? false) === true;
    }

    /** The two marked fields count as required whatever their `required` attribute. */
    public function isRequired(): bool
    {
        return ($this->attributes['required'] ?? false) === true || $this->isContactEmail() || $this->isDisplayName();
    }

    /**
     * Whether the registrant never sees the field (events-and-forms.md, "Fields"): its value comes only from
     * the host's stored values or the person's draft, never from the request.
     */
    public function isHidden(): bool
    {
        return $this->blockName === self::HIDDEN_CAPABLE_BLOCK && ($this->attributes['hidden'] ?? false) === true;
    }
}

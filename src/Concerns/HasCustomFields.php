<?php

namespace Eloysium\Inventory\Concerns;

use Eloysium\Inventory\Support\CustomFields;

/**
 * Values live in the model's `custom_fields` JSON column and are validated
 * against custom_field_definitions for the model's entity key.
 *
 * @property array<string, mixed>|null $custom_fields
 */
trait HasCustomFields
{
    public function initializeHasCustomFields(): void
    {
        $this->mergeCasts(['custom_fields' => 'array']);
    }

    /** Entity key used in custom_field_definitions.entity, e.g. "product". */
    abstract public static function customFieldEntity(): string;

    public function customField(string $key, mixed $default = null): mixed
    {
        return ($this->custom_fields ?? [])[$key] ?? $default;
    }

    /**
     * Validate and merge values into custom_fields (does not save).
     * Stored values whose definition was deleted are dropped, so removing a
     * definition never blocks later updates. Unknown incoming keys are rejected.
     *
     * @param  array<string, mixed>  $values
     */
    public function setCustomFields(array $values): static
    {
        $fields = app(CustomFields::class);
        $entity = static::customFieldEntity();

        $stored = array_intersect_key($this->custom_fields ?? [], array_flip($fields->keysFor($entity)));

        $this->custom_fields = $fields->validate($entity, array_merge($stored, $values));

        return $this;
    }
}

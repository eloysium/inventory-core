<?php

namespace Eloysium\Inventory\Support;

use Eloysium\Inventory\Enums\CustomFieldType;
use Eloysium\Inventory\Exceptions\CustomFieldValidationFailed;
use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Models\CustomFieldDefinition;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/**
 * Reads custom field definitions and turns them into validation rules, so
 * any UI (Filament, Vue) can render and validate the same fields.
 */
final class CustomFields
{
    public function __construct(private readonly ValidatorFactory $validator) {}

    /** @return Collection<int, CustomFieldDefinition> */
    public function definitionsFor(string $entity): Collection
    {
        $model = Inventory::model('custom_field_definition', CustomFieldDefinition::class);

        return $model::query()->where('entity', $entity)->orderBy('sort_order')->orderBy('id')->get();
    }

    /** @return list<string> */
    public function keysFor(string $entity): array
    {
        return array_values($this->definitionsFor($entity)->map(fn (CustomFieldDefinition $d): string => $d->key)->all());
    }

    /**
     * Validation rules keyed by field key (multiselect items use "key.*").
     *
     * @return array<string, list<mixed>>
     */
    public function rulesFor(string $entity): array
    {
        $rules = [];

        foreach ($this->definitionsFor($entity) as $definition) {
            $type = $definition->type;
            $base = [$definition->is_required ? 'required' : 'nullable', ...$type->baseRules()];
            $options = array_map('strval', $definition->options ?? []);

            if ($type === CustomFieldType::Select) {
                $base[] = Rule::in($options);
            }

            $rules[$definition->key] = [...$base, ...($definition->rules ?? [])];

            if ($type === CustomFieldType::Multiselect) {
                $rules[$definition->key.'.*'] = ['string', Rule::in($options)];
            }
        }

        return $rules;
    }

    /**
     * Validate values for an entity. Unknown keys are rejected.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public function validate(string $entity, array $values): array
    {
        $rules = $this->rulesFor($entity);
        $known = array_filter(array_keys($rules), fn (string $key) => ! str_ends_with($key, '.*'));
        $errors = [];

        foreach (array_diff(array_keys($values), $known) as $unknown) {
            $errors[(string) $unknown] = ["Unknown custom field [{$unknown}]."];
        }

        $validator = $this->validator->make($values, $rules);

        if ($validator->fails()) {
            /** @var array<string, list<string>> $messages */
            $messages = $validator->errors()->toArray();
            $errors = array_merge($errors, $messages);
        }

        if ($errors !== []) {
            throw CustomFieldValidationFailed::withErrors($entity, $errors);
        }

        return $this->cast($entity, array_intersect_key($values, array_flip($known)));
    }

    /**
     * Store values as their declared type so JSON filtering behaves the
     * same on every database. Decimals stay strings to keep them exact.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function cast(string $entity, array $values): array
    {
        foreach ($this->definitionsFor($entity) as $definition) {
            $value = $values[$definition->key] ?? null;

            if ($value === null || $value === '') {
                continue;
            }

            $values[$definition->key] = match ($definition->type) {
                CustomFieldType::Number => is_numeric($value) ? (int) $value : $value,
                CustomFieldType::Decimal => is_numeric($value) ? (string) $value : $value,
                CustomFieldType::Boolean => filter_var($value, FILTER_VALIDATE_BOOLEAN),
                CustomFieldType::Multiselect => is_array($value) ? array_values(array_map('strval', $value)) : $value,
                default => is_scalar($value) ? (string) $value : $value,
            };
        }

        return $values;
    }
}

<?php

namespace Eloysium\Inventory\Models;

use Eloysium\Inventory\Enums\CustomFieldType;

/**
 * @property int $id
 * @property string $entity
 * @property string $key
 * @property string $label
 * @property CustomFieldType $type
 * @property list<string>|null $options
 * @property list<mixed>|null $rules
 * @property bool $is_required
 * @property bool $is_filterable
 * @property bool $is_visible_in_list
 * @property int $sort_order
 */
class CustomFieldDefinition extends InventoryModel
{
    protected string $baseTable = 'custom_field_definitions';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'type' => CustomFieldType::class,
            'options' => 'array',
            'rules' => 'array',
            'is_required' => 'boolean',
            'is_filterable' => 'boolean',
            'is_visible_in_list' => 'boolean',
            'sort_order' => 'integer',
        ];
    }
}

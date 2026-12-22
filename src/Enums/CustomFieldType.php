<?php

namespace Eloysium\Inventory\Enums;

enum CustomFieldType: string
{
    case Text = 'text';
    case Textarea = 'textarea';
    case Number = 'number';
    case Decimal = 'decimal';
    case Boolean = 'boolean';
    case Date = 'date';
    case Select = 'select';
    case Multiselect = 'multiselect';
    case Url = 'url';
    case Email = 'email';

    /** @return list<string> */
    public function baseRules(): array
    {
        return match ($this) {
            self::Text => ['string', 'max:255'],
            self::Textarea => ['string', 'max:65535'],
            self::Number => ['integer'],
            self::Decimal => ['numeric'],
            self::Boolean => ['boolean'],
            self::Date => ['date'],
            self::Select => ['string'],
            self::Multiselect => ['array'],
            self::Url => ['url', 'max:2048'],
            self::Email => ['email', 'max:255'],
        };
    }
}

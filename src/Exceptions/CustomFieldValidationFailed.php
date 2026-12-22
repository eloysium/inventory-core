<?php

namespace Eloysium\Inventory\Exceptions;

class CustomFieldValidationFailed extends InventoryException
{
    public function errorCode(): string
    {
        return 'custom_field_validation_failed';
    }

    /** @param array<string, list<string>> $errors */
    public static function withErrors(string $entity, array $errors): self
    {
        return self::make("Custom fields for [{$entity}] are invalid.", ['entity' => $entity, 'errors' => $errors]);
    }

    /** @return array<string, list<string>> */
    public function errors(): array
    {
        /** @var array<string, list<string>> */
        return $this->context['errors'] ?? [];
    }
}

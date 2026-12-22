<?php

namespace Eloysium\Inventory\Exceptions;

class OpeningStockImportFailed extends InventoryException
{
    public function errorCode(): string
    {
        return 'opening_stock_import_failed';
    }

    /** @param array<int|string, list<string>> $errors Messages per row key. */
    public static function withErrors(array $errors): self
    {
        $rows = count($errors);

        return self::make("Opening stock was not imported: {$rows} row(s) are invalid.", ['errors' => $errors]);
    }

    /** @return array<int|string, list<string>> */
    public function errors(): array
    {
        /** @var array<int|string, list<string>> */
        return $this->context['errors'] ?? [];
    }
}

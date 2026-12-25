<?php

namespace Eloysium\Inventory\Actions\Catalog;

use Eloysium\Inventory\Data\LotData;
use Eloysium\Inventory\Enums\TrackingType;
use Eloysium\Inventory\Exceptions\InvalidLot;
use Eloysium\Inventory\Exceptions\InvalidProduct;
use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Models\Lot;
use Eloysium\Inventory\Models\Variant;
use Eloysium\Inventory\Support\Lots;
use Eloysium\Inventory\Support\VariantLocks;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Creates a lot of a batch-tracked variant, or of a serial-tracked one to
 * note which lot its units came from (their movements carry no lot). It locks
 * the variant: a caller that also posts stock in the same transaction should
 * first call StockCountFreezeGuard::lockFreezes() for the locations (spec
 * §5.1), or let ReceiveStock create the lot.
 */
final class CreateLot
{
    public function __invoke(Variant $variant, LotData $data): Lot
    {
        if (! Inventory::feature('lots')) {
            throw InvalidProduct::featureDisabled('batch', 'lots');
        }

        if (! self::takesLots($variant->product->tracking_type)) {
            throw InvalidLot::notBatchTracked($variant->sku);
        }

        $code = Lots::normalize($data->code);
        $manufactured = Lots::date($data->manufacturedAt);
        $expires = Lots::date($data->expiresAt);

        if ($manufactured !== null && $expires !== null && $expires < $manufactured) {
            throw InvalidLot::expiresBeforeManufactured($code);
        }

        $model = Inventory::model('lot', Lot::class);
        $lot = new $model([
            'variant_id' => $variant->id,
            'code' => $code,
            'manufactured_at' => $manufactured,
            'expires_at' => $expires,
        ]);
        $lot->setCustomFields($data->customFields);

        try {
            DB::transaction(function () use ($variant, $lot): void {
                // The insert takes a shared lock on the variant; a posting in the same transaction needs it exclusive.
                VariantLocks::acquire([$variant->id]);

                if (! self::takesLots(Lots::currentTracking($variant))) {
                    throw InvalidLot::notBatchTracked($variant->sku);
                }

                $lot->save();
            });
        } catch (UniqueConstraintViolationException) {
            throw InvalidLot::duplicateCode($code, $variant->sku);
        }

        return $lot;
    }

    /**
     * The lot of a receipt: the existing one, or a new one from its code.
     *
     * @internal
     */
    public function firstOrCreate(Variant $variant, Lot|LotData|int|string $lot): Lot
    {
        $found = Lots::find($variant, $lot);

        if ($found !== null) {
            return $found;
        }

        if ($lot instanceof Lot || is_int($lot)) {
            throw InvalidLot::unknown($lot instanceof Lot ? $lot->code : '#'.$lot, $variant->sku);
        }

        $data = $lot instanceof LotData ? $lot : new LotData($lot);

        try {
            return $this($variant, $data);
        } catch (InvalidLot $e) {
            // Another receipt created it first. Locking read: our snapshot may predate it.
            return Lots::find($variant, $data, locking: true) ?? throw $e;
        }
    }

    private static function takesLots(TrackingType $type): bool
    {
        return $type !== TrackingType::Quantity;
    }
}

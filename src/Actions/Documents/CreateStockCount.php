<?php

namespace Eloysium\Inventory\Actions\Documents;

use Eloysium\Inventory\Actions\Stock\StockMover;
use Eloysium\Inventory\Contracts\NumberGenerator;
use Eloysium\Inventory\Data\StockCountData;
use Eloysium\Inventory\Enums\StockCountStatus;
use Eloysium\Inventory\Enums\TrackingType;
use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Models\StockCount;
use Eloysium\Inventory\Models\StockLevel;
use Eloysium\Inventory\Support\Resolve;
use Eloysium\Inventory\Support\VariantLocks;
use Illuminate\Support\Facades\DB;

/**
 * Creates a draft count of a location subtree, with a line for every
 * variant in stock there (or only the given variants, for a cycle count).
 * Items found during counting get lines through RecordCount.
 */
final class CreateStockCount
{
    public function __construct(private readonly NumberGenerator $numbers) {}

    public function __invoke(StockCountData $data): StockCount
    {
        StockCounts::assertEnabled();
        $root = StockMover::internal($data->location);
        $variantIds = $data->variants === null ? null : array_map(fn ($v) => Resolve::variant($v)->id, $data->variants);

        return DB::transaction(function () use ($data, $root, $variantIds): StockCount {
            $model = Inventory::model('stock_count', StockCount::class);
            $count = new $model([
                'number' => $this->numbers->next('stock_count'),
                'location_id' => $root->id,
                'status' => StockCountStatus::Draft,
                'freeze_location' => $data->freezeLocation,
                'reason' => $data->reason,
                'notes' => $data->notes,
            ]);
            $count->setCustomFields($data->customFields);
            $count->save();

            $locationIds = $root->descendants()->pluck('id')->push($root->id);

            $levels = Inventory::model('stock_level', StockLevel::class)::query()
                ->where('lot_key', 0)
                // Serial products are counted per unit, which arrives with M4 step 4.
                ->whereHas('variant.product', fn ($q) => $q->withTrashed()->where('tracking_type', '!=', TrackingType::Serial))
                ->whereIn('location_id', $locationIds)
                ->where('on_hand', '!=', 0)
                ->when($variantIds !== null, fn ($q) => $q->whereIn('variant_id', $variantIds))
                ->orderBy('location_id')->orderBy('variant_id')
                ->get(['variant_id', 'location_id', 'on_hand']);

            VariantLocks::acquire($levels->pluck('variant_id')->all());

            foreach ($levels as $level) {
                $count->lines()->create([
                    'variant_id' => $level->variant_id,
                    'location_id' => $level->location_id,
                    'expected_quantity' => $level->on_hand,
                ]);
            }

            return $count;
        });
    }
}

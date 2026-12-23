<?php

namespace Eloysium\Inventory\Models;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Eloysium\Inventory\Concerns\HasCustomFields;
use Eloysium\Inventory\Concerns\HasPublicUlid;
use Eloysium\Inventory\Inventory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A batch of a batch-tracked variant.
 *
 * @property int $id
 * @property string $ulid
 * @property int $variant_id
 * @property string $code
 * @property Carbon|null $manufactured_at
 * @property Carbon|null $expires_at
 * @property Carbon|null $expiry_notified_at
 * @property-read Variant $variant
 */
class Lot extends InventoryModel
{
    use HasCustomFields;
    use HasPublicUlid;

    protected string $baseTable = 'lots';

    protected $guarded = ['id', 'ulid'];

    protected function casts(): array
    {
        return [
            'variant_id' => 'integer',
            // Plain dates: serialized without a time, so a time zone can't shift them.
            'manufactured_at' => 'date:Y-m-d',
            'expires_at' => 'date:Y-m-d',
            'expiry_notified_at' => 'datetime',
        ];
    }

    public static function customFieldEntity(): string
    {
        return 'lot';
    }

    /** Usable through its expiry date; expired from the day after, in the app's time zone. */
    public function isExpiredOn(DateTimeInterface $moment): bool
    {
        return $this->expires_at !== null
            && CarbonImmutable::instance($moment)->setTimezone((string) config('app.timezone', 'UTC'))->toDateString() > $this->expires_at->toDateString();
    }

    /** @return BelongsTo<Variant, $this> */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(Inventory::model('variant', Variant::class), 'variant_id')->withTrashed();
    }
}

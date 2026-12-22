<?php

namespace Eloysium\Inventory\Ledger;

use Eloysium\Inventory\Data\PostingOptions;
use Eloysium\Inventory\Enums\MovementType;

/**
 * A posting request: the lines one Action wants to write atomically.
 */
final readonly class MovementBatch
{
    /** @param list<PlannedMovement> $lines */
    public function __construct(
        public MovementType $type,
        public array $lines,
        public PostingOptions $options = new PostingOptions,
        public ?int $reversesBatchId = null,
    ) {}

    /** Hash of everything that defines the request, to detect idempotency key reuse. */
    public function payloadHash(): string
    {
        $o = $this->options;

        return hash('sha256', (string) json_encode([
            'type' => $this->type->value,
            'lines' => array_map(fn (PlannedMovement $l) => $l->fingerprint(), $this->lines),
            'reverses' => $this->reversesBatchId,
            'occurred_at' => $o->occurredAt?->format(DATE_ATOM),
            'reason' => $o->reason,
            'notes' => $o->notes,
            'meta' => $o->meta,
            'source' => $o->source ? [$o->source->getMorphClass(), $o->source->getKey()] : null,
        ]));
    }
}

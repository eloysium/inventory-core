<?php

namespace Eloysium\Inventory\Data;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Options every stock Action accepts.
 */
final readonly class PostingOptions
{
    /**
     * @param  string|null  $idempotencyKey  Repeating a request with the same key returns the first result.
     * @param  DateTimeInterface|null  $occurredAt  Business time; defaults to now. Earlier dates need allow_backdating.
     * @param  array<string, mixed>|null  $meta
     * @param  Model|null  $source  Document (line) that caused the movement, stored as a morph.
     */
    public function __construct(
        public ?string $idempotencyKey = null,
        public ?DateTimeInterface $occurredAt = null,
        public ?string $reason = null,
        public ?string $notes = null,
        public ?array $meta = null,
        public ?Model $source = null,
    ) {}
}

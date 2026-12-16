<?php

namespace App\DTO\AI;

final readonly class LegislativeLifecycle
{
    public function __construct(
        public ?string $citationNumber,
        public string $statusLabel,
        public ?string $warning,
        public float $rankMultiplier,
        public bool $isEnactedOrAdopted,
    ) {}
}

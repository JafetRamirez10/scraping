<?php

declare(strict_types=1);

namespace App\DataTransferObjects;

use Carbon\CarbonInterface;

/**
 * A no_engagement sequence that the backlog rescue may send its next step to.
 */
final readonly class BacklogCandidate
{
    public function __construct(
        public int $sequenceId,
        public int $prospectId,
        public string $email,
        public string $quality,
        public int $step,
        public CarbonInterface $lastSentAt,
        public int $ageDays,
        public ?int $pendingEmailId,
    ) {}

    public function qualityRank(): int
    {
        return $this->quality === 'high' ? 0 : 1;
    }
}

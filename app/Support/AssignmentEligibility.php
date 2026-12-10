<?php

namespace App\Support;

/**
 * Deterministic eligibility result for one vehicle and driver pair.
 *
 * Failures are mandatory safety conditions that block the assignment. Advisories are
 * informational only and never block. The first failure keeps the established
 * user-facing rejection message.
 */
final readonly class AssignmentEligibility
{
    /**
     * @param  list<array{code: string, message: string}>  $failures
     * @param  list<array{code: string, message: string}>  $advisories
     */
    public function __construct(
        public array $failures,
        public array $advisories,
    ) {}

    public function isEligible(): bool
    {
        return $this->failures === [];
    }

    public function firstFailureMessage(): ?string
    {
        return $this->failures[0]['message'] ?? null;
    }

    /** @return list<string> */
    public function failureCodes(): array
    {
        return array_column($this->failures, 'code');
    }

    /**
     * @return array{eligible: bool, failures: list<array{code: string, message: string}>, advisories: list<array{code: string, message: string}>}
     */
    public function toArray(): array
    {
        return [
            'eligible' => $this->isEligible(),
            'failures' => $this->failures,
            'advisories' => $this->advisories,
        ];
    }
}

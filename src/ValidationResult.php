<?php

declare(strict_types=1);

namespace Liebreich\XRechnung;

/**
 * Immutable validation result for a single XML or ZUGFeRD/Factur-X PDF invoice.
 */
final class ValidationResult
{
    /**
     * @param array<string, string> $totals
     * @param array<string, string> $summary
     * @param list<Finding>         $findings
     */
    public function __construct(
        public readonly string $file,
        public readonly bool $valid,
        public readonly string $syntax,
        public readonly string $profile,
        public readonly int $errorCount,
        public readonly int $warningCount,
        public readonly array $totals,
        public readonly array $summary,
        public readonly array $findings,
    ) {
    }

    public function hasRule(string $ruleId): bool
    {
        foreach ($this->findings as $finding) {
            if ($finding->ruleId === $ruleId) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'file' => $this->file,
            'valid' => $this->valid,
            'syntax' => $this->syntax,
            'profile' => $this->profile,
            'errors' => $this->errorCount,
            'warnings' => $this->warningCount,
            'totals' => $this->totals,
            'summary' => $this->summary,
            'findings' => array_map(
                static fn (Finding $f): array => $f->toArray(),
                $this->findings
            ),
        ];
    }
}

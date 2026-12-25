<?php

declare(strict_types=1);

namespace Liebreich\XRechnung;

/**
 * Immutable EN 16931 / XRechnung validation finding.
 */
final class Finding
{
    public function __construct(
        public readonly string $ruleId,
        public readonly string $severity,
        public readonly string $bt,
        public readonly string $title,
        public readonly string $message,
        public readonly string $remediation,
        public readonly string $expected = '',
        public readonly string $actual = '',
    ) {
    }

    /**
     * @return array<string, string>
     */
    public function toArray(): array
    {
        return [
            'rule_id' => $this->ruleId,
            'severity' => $this->severity,
            'bt' => $this->bt,
            'title' => $this->title,
            'message' => $this->message,
            'remediation' => $this->remediation,
            'expected' => $this->expected,
            'actual' => $this->actual,
        ];
    }
}

<?php

declare(strict_types=1);

namespace Liebreich\XRechnung;

/**
 * CI-native formatters (text, json, SARIF 2.1.0, JUnit XML) with tasteful error-only rescue hint.
 */
final class ReportFormatter
{
    public const RULE_DOCS_URL = 'https://liebreichsoftware.com/tools/de/xrechnung-fehler/';
    public const RESCUE_URL = 'https://liebreichsoftware.com/de/e-rechnung-48h-fix/?src=php-cli';
    public const DIAGNOSE_BASE_URL = 'https://liebreichsoftware.com/tools/de/xrechnung-zugferd-pruefen/';
    public const REPO_URL = 'https://github.com/Liebreich-Software/xrechnung-zugferd-php';

    public static function diagnoseUrl(?string $ruleId = null): string
    {
        $code = trim((string) $ruleId);
        if ($code === '') {
            return self::DIAGNOSE_BASE_URL . '#diagnose-ohne-rechnung';
        }
        return self::DIAGNOSE_BASE_URL . '?code=' . rawurlencode(strtoupper($code)) . '#diagnose-ohne-rechnung';
    }

    public static function rescueHint(string $lang = 'de'): string
    {
        if (strtolower($lang) === 'en') {
            return 'Rejected e-invoice before 01.01.2027? 48h export diagnosis & fix pack (390 € Endpreis gemäß § 19 UStG / €390 final, no VAT charged): ' . self::RESCUE_URL;
        }
        return 'E-Rechnung abgelehnt vor dem 01.01.2027? 48h Exportfehler-Diagnose & Fixpaket (390 € Endpreis gemäß § 19 UStG): ' . self::RESCUE_URL;
    }

    /**
     * @param list<ValidationResult> $results
     */
    public static function formatText(array $results, string $lang = 'de'): string
    {
        $lines = [];
        $totalErrors = 0;

        foreach ($results as $r) {
            $totalErrors += $r->errorCount;
            $status = $r->valid ? 'PASS' : 'FAIL';
            $lines[] = "[{$status}] {$r->file} | {$r->syntax} | profile={$r->profile} | errors={$r->errorCount} warnings={$r->warningCount}";
            foreach ($r->findings as $f) {
                $lines[] = "  - [{$f->severity}] {$f->ruleId} ({$f->bt}): {$f->message}";
                $lines[] = "    Fix: {$f->remediation}";
            }
        }

        if ($totalErrors > 0) {
            $firstErrCode = null;
            foreach ($results as $r) {
                foreach ($r->findings as $f) {
                    if ($f->severity === 'ERROR' && $f->ruleId !== '') {
                        $firstErrCode = $f->ruleId;
                        break 2;
                    }
                }
            }
            $lines[] = '';
            $lines[] = 'Rule Docs: ' . self::RULE_DOCS_URL;
            $lines[] = '19 € Einzelfehler-Diagnose (0 Upload, § 19 UStG): ' . self::diagnoseUrl($firstErrCode);
            $lines[] = self::rescueHint($lang);
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * @param list<ValidationResult> $results
     */
    public static function formatJson(array $results, bool $passed, string $lang = 'de'): string
    {
        $totalErrors = 0;
        $totalWarnings = 0;
        foreach ($results as $r) {
            $totalErrors += $r->errorCount;
            $totalWarnings += $r->warningCount;
        }

        $payload = [
            'tool' => 'liebreich/xrechnung-zugferd-validator',
            'version' => Validator::VERSION,
            'zero_egress' => true,
            'files_checked' => count($results),
            'valid' => $passed,
            'total_errors' => $totalErrors,
            'total_warnings' => $totalWarnings,
            'results' => array_map(
                static fn (ValidationResult $r): array => $r->toArray(),
                $results
            ),
        ];

        if ($totalErrors > 0) {
            $payload['help_docs'] = self::RULE_DOCS_URL;
            $payload['export_rescue'] = self::rescueHint($lang);
        }

        return json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    }

    /**
     * @param list<ValidationResult> $results
     */
    public static function formatSarif(array $results): string
    {
        $rulesMap = [];
        $sarifResults = [];

        foreach ($results as $r) {
            $uri = str_replace('\\', '/', $r->file);
            foreach ($r->findings as $f) {
                if (!isset($rulesMap[$f->ruleId])) {
                    $rulesMap[$f->ruleId] = [
                        'id' => $f->ruleId,
                        'shortDescription' => ['text' => "{$f->ruleId} ({$f->bt}): {$f->title}"],
                        'helpUri' => self::RULE_DOCS_URL,
                        'defaultConfiguration' => [
                            'level' => $f->severity === 'ERROR' ? 'error' : 'warning',
                        ],
                    ];
                }
                $sarifResults[] = [
                    'ruleId' => $f->ruleId,
                    'level' => $f->severity === 'ERROR' ? 'error' : 'warning',
                    'message' => ['text' => "[{$f->bt}] {$f->message} — Fix: {$f->remediation}"],
                    'locations' => [
                        [
                            'physicalLocation' => [
                                'artifactLocation' => ['uri' => $uri],
                                'region' => ['startLine' => 1],
                            ],
                        ],
                    ],
                ];
            }
        }

        $sarif = [
            '$schema' => 'https://json.schemastore.org/sarif-2.1.0.json',
            'version' => '2.1.0',
            'runs' => [
                [
                    'tool' => [
                        'driver' => [
                            'name' => 'liebreich/xrechnung-zugferd-validator',
                            'version' => Validator::VERSION,
                            'informationUri' => self::REPO_URL,
                            'rules' => array_values($rulesMap),
                        ],
                    ],
                    'results' => $sarifResults,
                ],
            ],
        ];

        return json_encode($sarif, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    }

    /**
     * @param list<ValidationResult> $results
     */
    public static function formatJunit(array $results): string
    {
        $total = count($results);
        $failures = 0;
        foreach ($results as $r) {
            if (!$r->valid) {
                $failures++;
            }
        }

        $lines = [
            '<?xml version="1.0" encoding="UTF-8"?>',
            "<testsuite name=\"xrechnung-php-check\" tests=\"{$total}\" failures=\"{$failures}\">",
        ];

        foreach ($results as $r) {
            $class = self::xmlEsc('xrechnung-php.' . $r->profile);
            $name = self::xmlEsc($r->file);
            $errors = array_values(array_filter(
                $r->findings,
                static fn (Finding $f): bool => $f->severity === 'ERROR'
            ));

            if ($errors === []) {
                $lines[] = "  <testcase classname=\"{$class}\" name=\"{$name}\" />";
                continue;
            }

            $msgParts = [];
            $bodyParts = [];
            foreach ($errors as $e) {
                $msgParts[] = "{$e->ruleId} ({$e->bt}): {$e->message}";
                $bodyParts[] = "[{$e->ruleId}] {$e->bt} {$e->title}: {$e->message}\nFix: {$e->remediation}";
            }
            $msg = self::xmlEsc(implode(' | ', $msgParts));
            $body = self::xmlEsc(implode("\n\n", $bodyParts));

            $lines[] = "  <testcase classname=\"{$class}\" name=\"{$name}\">";
            $lines[] = "    <failure message=\"{$msg}\" type=\"EN16931ValidationError\">{$body}</failure>";
            $lines[] = '  </testcase>';
        }

        $lines[] = '</testsuite>';
        return implode("\n", $lines) . "\n";
    }

    private static function xmlEsc(string $raw): string
    {
        return htmlspecialchars($raw, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}

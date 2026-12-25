<?php

declare(strict_types=1);

namespace Liebreich\XRechnung;

/**
 * Pure-PHP ZUGFeRD 2.3 / Factur-X PDF/A-3 embedded XML extractor using ext-zlib FlateDecode.
 * Zero external PDF libraries, zero shell calls, zero network egress, bounded decompression cap.
 */
final class PdfXmlExtractor
{
    private const MAX_DECOMPRESSED_BYTES = 10_485_760; // 10 MiB zip-bomb safety cap

    /**
     * Extract embedded EN 16931 XML (CII CrossIndustryInvoice or UBL Invoice/CreditNote)
     * from raw ZUGFeRD / Factur-X PDF bytes.
     */
    public static function extract(string $pdfBytes): ?string
    {
        // 1. Check uncompressed / plain embedded XML directly inside the PDF bytes
        $plain = self::findPlainInvoiceXml($pdfBytes);
        if ($plain !== null) {
            return $plain;
        }

        // 2. Scan PDF stream ... endstream blocks and attempt FlateDecode decompression
        $pos = 0;
        $totalLen = strlen($pdfBytes);
        while ($pos < $totalLen) {
            $sIdx = strpos($pdfBytes, 'stream', $pos);
            if ($sIdx === false) {
                break;
            }
            $start = $sIdx + 6;
            if ($start + 1 < $totalLen && $pdfBytes[$start] === "\r" && $pdfBytes[$start + 1] === "\n") {
                $start += 2;
            } elseif ($start < $totalLen && ($pdfBytes[$start] === "\n" || $pdfBytes[$start] === "\r")) {
                $start += 1;
            } else {
                // Not a valid PDF stream keyword boundary (e.g. "endstream" or dictionary text)
                $pos = $sIdx + 6;
                continue;
            }

            $eIdx = strpos($pdfBytes, 'endstream', $start);
            if ($eIdx === false) {
                break;
            }

            $end = $eIdx;
            while ($end > $start && ($pdfBytes[$end - 1] === "\n" || $pdfBytes[$end - 1] === "\r")) {
                $end--;
            }

            $slice = substr($pdfBytes, $start, $end - $start);
            if ($slice !== '') {
                $decompressed = self::tryInflate($slice);
                if ($decompressed !== null && self::looksLikeInvoiceXml($decompressed)) {
                    $cleaned = self::trimToXmlEnvelope($decompressed);
                    if ($cleaned !== null) {
                        return $cleaned;
                    }
                }
            }

            $pos = $eIdx + 9;
        }

        return null;
    }

    private static function tryInflate(string $slice): ?string
    {
        if (function_exists('gzuncompress')) {
            $out = @gzuncompress($slice, self::MAX_DECOMPRESSED_BYTES);
            if (is_string($out) && $out !== '') {
                return $out;
            }
        }
        if (function_exists('gzinflate')) {
            $out = @gzinflate($slice, self::MAX_DECOMPRESSED_BYTES);
            if (is_string($out) && $out !== '') {
                return $out;
            }
        }
        if (function_exists('zlib_decode')) {
            $out = @zlib_decode($slice, self::MAX_DECOMPRESSED_BYTES);
            if (is_string($out) && $out !== '') {
                return $out;
            }
        }
        return null;
    }

    private static function findPlainInvoiceXml(string $bytes): ?string
    {
        $markers = [
            ['<rsm:CrossIndustryInvoice', '</rsm:CrossIndustryInvoice>'],
            ['<CrossIndustryInvoice', '</CrossIndustryInvoice>'],
            ['<ubl:Invoice', '</ubl:Invoice>'],
            ['<Invoice', '</Invoice>'],
            ['<ubl:CreditNote', '</ubl:CreditNote>'],
            ['<CreditNote', '</CreditNote>'],
        ];

        foreach ($markers as [$open, $close]) {
            $idx = strpos($bytes, $open);
            if ($idx === false) {
                continue;
            }
            $endIdx = strpos($bytes, $close, $idx);
            if ($endIdx === false) {
                continue;
            }
            $searchStart = max(0, $idx - 256);
            $xmlProlog = strrpos(substr($bytes, $searchStart, $idx - $searchStart), '<?xml');
            $start = $xmlProlog !== false ? ($searchStart + $xmlProlog) : $idx;
            return trim(substr($bytes, $start, ($endIdx + strlen($close)) - $start));
        }

        return null;
    }

    private static function looksLikeInvoiceXml(string $text): bool
    {
        if (!str_contains($text, '<')) {
            return false;
        }
        return str_contains($text, 'CrossIndustryInvoice')
            || str_contains($text, ':Invoice')
            || str_contains($text, '<Invoice')
            || str_contains($text, ':CreditNote')
            || str_contains($text, '<CreditNote');
    }

    private static function trimToXmlEnvelope(string $text): ?string
    {
        $trimmed = ltrim($text, "\xEF\xBB\xBF \t\r\n");
        $firstLt = strpos($trimmed, '<');
        $lastGt = strrpos($trimmed, '>');
        if ($firstLt === false || $lastGt === false || $lastGt <= $firstLt) {
            return null;
        }
        return substr($trimmed, $firstLt, ($lastGt - $firstLt) + 1);
    }
}

<?php

declare(strict_types=1);

namespace Liebreich\XRechnung;

/**
 * Pure-PHP German & EU invoice checksum validators (zero bcmath/gmp dependencies).
 */
final class GermanChecksums
{
    /** @var array<string, int> */
    private const IBAN_LENGTHS = [
        'AD' => 24, 'AE' => 23, 'AL' => 28, 'AT' => 20, 'AZ' => 28,
        'BA' => 20, 'BE' => 16, 'BG' => 22, 'BH' => 22, 'BI' => 27,
        'BR' => 29, 'BY' => 28, 'CH' => 21, 'CR' => 22, 'CY' => 28,
        'CZ' => 24, 'DE' => 22, 'DJ' => 27, 'DK' => 18, 'DO' => 28,
        'EE' => 20, 'EG' => 29, 'ES' => 24, 'FI' => 18, 'FK' => 18,
        'FO' => 18, 'FR' => 27, 'GB' => 22, 'GE' => 22, 'GI' => 23,
        'GL' => 18, 'GR' => 27, 'GT' => 28, 'HN' => 28, 'HR' => 21,
        'HU' => 28, 'IE' => 22, 'IL' => 23, 'IQ' => 23, 'IS' => 26,
        'IT' => 27, 'JO' => 30, 'KW' => 30, 'KZ' => 20, 'LB' => 28,
        'LC' => 32, 'LI' => 21, 'LT' => 20, 'LU' => 20, 'LV' => 21,
        'LY' => 25, 'MC' => 27, 'MD' => 24, 'ME' => 22, 'MK' => 19,
        'MN' => 20, 'MR' => 27, 'MT' => 31, 'MU' => 30, 'NI' => 28,
        'NL' => 18, 'NO' => 15, 'OM' => 23, 'PK' => 24, 'PL' => 28,
        'PS' => 29, 'PT' => 25, 'QA' => 29, 'RO' => 24, 'RS' => 22,
        'RU' => 33, 'SA' => 24, 'SC' => 31, 'SD' => 18, 'SE' => 24,
        'SI' => 19, 'SK' => 24, 'SM' => 27, 'SO' => 23, 'ST' => 25,
        'SV' => 28, 'TL' => 23, 'TN' => 24, 'TR' => 26, 'UA' => 29,
        'VA' => 22, 'VG' => 24, 'XK' => 20,
    ];

    /** @var array<string, string> */
    private const AUTHORITY_PREFIXES = [
        '01' => 'Schleswig-Holstein',
        '02' => 'Hamburg',
        '03' => 'Niedersachsen',
        '04' => 'Bremen',
        '05' => 'Nordrhein-Westfalen',
        '06' => 'Hessen',
        '07' => 'Rheinland-Pfalz',
        '08' => 'Baden-Wuerttemberg',
        '09' => 'Bayern',
        '10' => 'Saarland',
        '11' => 'Berlin',
        '12' => 'Brandenburg',
        '13' => 'Mecklenburg-Vorpommern',
        '14' => 'Sachsen',
        '15' => 'Sachsen-Anhalt',
        '16' => 'Thueringen',
        '991' => 'Bund (ZRE)',
        '992' => 'Laender / Kommunen (OZG-RE)',
        '993' => 'Bund / Oeffentliche Auftraggeber',
    ];

    /**
     * Validate ISO 13616 IBAN format, country length (if known), and Mod-97 checksum.
     */
    public static function validateIban(string $raw): bool
    {
        $clean = strtoupper(preg_replace('/\s+/', '', trim($raw)) ?? '');
        if (!preg_match('/^([A-Z]{2})(\d{2})([A-Z0-9]{11,30})$/', $clean, $m)) {
            return false;
        }
        $country = $m[1];
        if (isset(self::IBAN_LENGTHS[$country]) && strlen($clean) !== self::IBAN_LENGTHS[$country]) {
            return false;
        }

        $rearranged = substr($clean, 4) . substr($clean, 0, 4);
        $digits = self::expandAlphanumeric($rearranged);
        return self::mod97($digits) === 1;
    }

    /**
     * Validate German public-sector Leitweg-ID using ISO 7064 Mod 97-10.
     * Ordinary B2B references (e.g. "PO-2027-4711") return looksLikeLeitweg=false, valid=true.
     *
     * @return array{looksLikeLeitweg: bool, valid: bool, expected: string, provided: string, authority: string}
     */
    public static function validateLeitwegId(string $raw): array
    {
        $val = trim($raw);
        if (!preg_match('/^(\d{2,12})(?:-([A-Za-z0-9]{1,30}))?-(\d{2})$/', $val, $m)) {
            return [
                'looksLikeLeitweg' => false,
                'valid' => true,
                'expected' => '',
                'provided' => '',
                'authority' => '',
            ];
        }

        $grob = $m[1];
        $fein = $m[2] ?? '';
        $provided = $m[3];
        $expanded = self::expandAlphanumeric(strtoupper($grob . $fein)) . '00';
        $rem = self::mod97($expanded);
        $expected = str_pad((string) (98 - $rem), 2, '0', STR_PAD_LEFT);

        $authority = self::AUTHORITY_PREFIXES[substr($grob, 0, 3)]
            ?? self::AUTHORITY_PREFIXES[substr($grob, 0, 2)]
            ?? '';

        return [
            'looksLikeLeitweg' => true,
            'valid' => $expected === $provided,
            'expected' => $expected,
            'provided' => $provided,
            'authority' => $authority,
        ];
    }

    /**
     * Validate ISO 8601 YYYY-MM-DD or UN/CEFACT CII format 102 YYYYMMDD calendar dates.
     */
    public static function isValidIsoDate(string $raw): bool
    {
        $s = trim($raw);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m)) {
            return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
        }
        if (preg_match('/^(\d{4})(\d{2})(\d{2})$/', $s, $m)) {
            return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
        }
        return false;
    }

    private static function expandAlphanumeric(string $input): string
    {
        $out = '';
        $len = strlen($input);
        for ($i = 0; $i < $len; $i++) {
            $ord = ord($input[$i]);
            if ($ord >= 48 && $ord <= 57) {
                $out .= $input[$i];
            } elseif ($ord >= 65 && $ord <= 90) {
                $out .= (string) ($ord - 55);
            }
        }
        return $out;
    }

    private static function mod97(string $digits): int
    {
        $rem = 0;
        $len = strlen($digits);
        for ($i = 0; $i < $len; $i++) {
            $rem = (($rem * 10) + (ord($digits[$i]) - 48)) % 97;
        }
        return $rem;
    }
}

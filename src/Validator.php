<?php

declare(strict_types=1);

namespace Liebreich\XRechnung;

use DOMDocument;
use DOMElement;
use DOMNode;

/**
 * Deterministic, zero-egress EN 16931 / XRechnung 3.0.2 / ZUGFeRD 2.3 Validator.
 *
 * Supports UBL 2.1 (Invoice & CreditNote), UN/CEFACT CII (CrossIndustryInvoice),
 * and hybrid ZUGFeRD 2.3 / Factur-X PDF/A-3 files via pure-PHP ext-zlib extraction.
 */
final class Validator
{
    public const VERSION = '1.0.0';
    public const XRECHNUNG_3_0_SPEC_ID = 'urn:cen.eu:en16931:2017#compliant#urn:xeinkauf.de:kosit:xrechnung_3.0';

    private const MAX_XML_BYTES = 10_485_760; // 10 MiB safety cap

    /** @var list<string> */
    private const ALLOWED_XRECHNUNG_TYPE_CODES = ['326', '380', '381', '384', '389', '875', '876', '877'];

    /** @var list<string> */
    private const SEPA_PAYMENT_CODES = ['30', '58', '59'];

    /**
     * Validate an XML or ZUGFeRD/Factur-X PDF file on disk (zero egress).
     */
    public function validateFile(string $path, string $profile = 'auto'): ValidationResult
    {
        if (!is_file($path) || !is_readable($path)) {
            return $this->buildResult(
                $path,
                'UNREADABLE',
                $profile,
                [],
                [],
                [
                    new Finding(
                        'IO-READ-ERROR',
                        'ERROR',
                        'IO',
                        'Cannot read input file',
                        "File '{$path}' does not exist or is not readable.",
                        'Verify file path and read permissions.'
                    ),
                ]
            );
        }

        $raw = file_get_contents($path);
        if ($raw === false) {
            return $this->buildResult(
                $path,
                'UNREADABLE',
                $profile,
                [],
                [],
                [
                    new Finding(
                        'IO-READ-ERROR',
                        'ERROR',
                        'IO',
                        'Failed to read file bytes',
                        "Unable to read bytes from '{$path}'.",
                        'Verify file accessibility and retry.'
                    ),
                ]
            );
        }

        $isPdf = str_ends_with(strtolower($path), '.pdf') || str_starts_with($raw, '%PDF-');
        if ($isPdf) {
            return $this->validatePdfBytes($raw, $path, $profile);
        }

        return $this->validateXml($raw, $path, $profile);
    }

    /**
     * Extract embedded XML from a ZUGFeRD / Factur-X PDF/A-3 binary buffer and validate it.
     */
    public function validatePdfBytes(
        string $pdfBytes,
        string $fileLabel = 'invoice.pdf',
        string $profile = 'auto'
    ): ValidationResult {
        $extracted = PdfXmlExtractor::extract($pdfBytes);
        if ($extracted === null) {
            return $this->buildResult(
                $fileLabel,
                'PDF (no embedded EN 16931 XML)',
                $profile,
                [],
                [],
                [
                    new Finding(
                        'ZUGFERD-PDF-NO-XML',
                        'ERROR',
                        'PDF/A-3',
                        'No embedded ZUGFeRD / Factur-X XML found in PDF',
                        'PDF does not contain an extractable CrossIndustryInvoice or UBL XML stream.',
                        'Re-export as ZUGFeRD 2.3 / Factur-X PDF/A-3 (EN16931 or EXTENDED profile) with embedded factur-x.xml.'
                    ),
                ]
            );
        }

        $res = $this->validateXml($extracted, $fileLabel, $profile);
        return new ValidationResult(
            file: $res->file,
            valid: $res->valid,
            syntax: 'ZUGFeRD/Factur-X PDF (' . $res->syntax . ')',
            profile: $res->profile,
            errorCount: $res->errorCount,
            warningCount: $res->warningCount,
            totals: $res->totals,
            summary: $res->summary,
            findings: $res->findings,
        );
    }

    /**
     * Validate raw UBL 2.1 or UN/CEFACT CII XML bytes (zero egress, XXE-hardened).
     */
    public function validateXml(
        string $xml,
        string $fileLabel = 'invoice.xml',
        string $profile = 'auto'
    ): ValidationResult {
        $findings = [];

        if (strlen($xml) > self::MAX_XML_BYTES) {
            $findings[] = new Finding(
                'XML-SIZE-LIMIT',
                'ERROR',
                'XML',
                'XML payload exceeds safety cap',
                'XML payload exceeds 10 MiB processing limit.',
                'Ensure the input is a valid EN 16931 invoice XML document.'
            );
            return $this->buildResult($fileLabel, 'UNSAFE XML', $profile, [], [], $findings);
        }

        // Strip UTF-8 BOM
        if (str_starts_with($xml, "\xEF\xBB\xBF")) {
            $xml = substr($xml, 3);
        }

        // Hard XXE / SSRF / Null-Byte Guard BEFORE invoking libxml
        if (
            str_contains($xml, "\0")
            || preg_match('/<!\s*(?:DOCTYPE|ENTITY|ELEMENT|ATTLIST|NOTATION)\b|<\?\s*xml-stylesheet\b/i', $xml) === 1
        ) {
            $findings[] = new Finding(
                'XML-XXE-GUARD',
                'ERROR',
                'Security',
                'Forbidden XML DTD / ENTITY / stylesheet declaration',
                'XML contains <!DOCTYPE>, <!ENTITY>, xml-stylesheet, or null byte which is blocked for XXE/SSRF safety.',
                'Remove all DTD, DOCTYPE, ENTITY, and xml-stylesheet declarations from your invoice generator.'
            );
            return $this->buildResult($fileLabel, 'UNSAFE XML', $profile, [], [], $findings);
        }

        $prevErrors = libxml_use_internal_errors(true);
        libxml_clear_errors();

        $dom = new DOMDocument();
        $dom->resolveExternals = false;
        $dom->substituteEntities = false;
        $loaded = trim($xml) !== '' && $dom->loadXML($xml, LIBXML_NONET | LIBXML_NOCDATA);
        $xmlErrors = libxml_get_errors();
        libxml_clear_errors();
        libxml_use_internal_errors($prevErrors);

        if (!$loaded || $dom->documentElement === null) {
            $firstMsg = isset($xmlErrors[0]) ? trim($xmlErrors[0]->message) : 'Malformed or empty XML document.';
            $findings[] = new Finding(
                'XML-WELLFORMED',
                'ERROR',
                'XML',
                'Malformed XML syntax',
                "XML parser error: {$firstMsg}",
                'Fix XML well-formedness (closing tags, escaping &, UTF-8 encoding) before submission.'
            );
            return $this->buildResult($fileLabel, 'UNKNOWN', $profile, [], [], $findings);
        }

        $root = $dom->documentElement;
        $rootLocal = self::localName($root);

        if ($rootLocal === 'Invoice' || $rootLocal === 'CreditNote') {
            $data = $this->extractUbl($root, $rootLocal);
        } elseif ($rootLocal === 'CrossIndustryInvoice') {
            $data = $this->extractCii($root);
        } else {
            $findings[] = new Finding(
                'EN16931-SYNTAX',
                'ERROR',
                'ROOT',
                'Unsupported root element',
                "Root element <{$rootLocal}> is neither UBL 2.1 (Invoice/CreditNote) nor UN/CEFACT CII (CrossIndustryInvoice).",
                'Export the e-invoice as UBL 2.1 Invoice/CreditNote or UN/CEFACT CII CrossIndustryInvoice.'
            );
            return $this->buildResult($fileLabel, $rootLocal, $profile, [], [], $findings);
        }

        $specId = $data['customization_id'];
        $specLower = strtolower($specId);

        // Reject ZUGFeRD / Factur-X MINIMUM and BASIC WL profiles (non-compliant with 01.01.2027 UStG § 14 / EN 16931)
        $isMinimumOrBasicWl = str_contains($specLower, ':minimum')
            || str_contains($specLower, 'factur-x.eu:1p0:minimum')
            || str_contains($specLower, 'zugferd.de:2p0:minimum')
            || str_contains($specLower, ':basicwl')
            || str_contains($specLower, 'basic-wl');

        if ($isMinimumOrBasicWl) {
            $findings[] = new Finding(
                'ZUGFERD-MINIMUM-UNSUPPORTED',
                'ERROR',
                'BT-24',
                'ZUGFeRD / Factur-X MINIMUM or BASIC WL profile rejected',
                "Profile '{$specId}' is a MINIMUM or BASIC WL profile and does NOT meet German B2B E-Rechnung requirements (UStG § 14 / EN 16931 from 01.01.2027).",
                'Upgrade your ERP/shop export profile to EN16931 (COMFORT), EXTENDED, or XRechnung 3.0.2.',
                self::XRECHNUNG_3_0_SPEC_ID,
                $specId
            );
        }

        $detectedXRechnung = str_contains($specLower, 'xrechnung');
        $isXRechnung = $profile === 'xrechnung-3.0' || ($profile === 'auto' && $detectedXRechnung);
        $effectiveProfile = $isXRechnung ? 'xrechnung-3.0' : 'en16931';

        // --- Core EN 16931 Header Rules ---
        if ($specId === '') {
            $findings[] = new Finding(
                'BR-01',
                'ERROR',
                'BT-24',
                'Missing CustomizationID (BT-24)',
                'Specification identifier (BT-24) is mandatory.',
                "Set BT-24 to '" . self::XRECHNUNG_3_0_SPEC_ID . "' (XRechnung 3.0) or the EN 16931 URN.",
                self::XRECHNUNG_3_0_SPEC_ID
            );
        } elseif ($isXRechnung && !str_starts_with($specId, self::XRECHNUNG_3_0_SPEC_ID)) {
            $findings[] = new Finding(
                'BR-DE-21',
                $profile === 'xrechnung-3.0' ? 'ERROR' : 'WARNING',
                'BT-24',
                'Non-XRechnung-3.0 CustomizationID',
                "CustomizationID '{$specId}' does not match XRechnung 3.0.x.",
                "Update BT-24 to '" . self::XRECHNUNG_3_0_SPEC_ID . "'.",
                self::XRECHNUNG_3_0_SPEC_ID,
                $specId
            );
        }

        if ($data['invoice_number'] === '') {
            $findings[] = new Finding(
                'BR-02',
                'ERROR',
                'BT-1',
                'Missing invoice number',
                'Invoice number (BT-1) must not be empty.',
                'Populate <cbc:ID> (UBL) or <ram:ID> inside ExchangedDocument (CII).'
            );
        }

        if ($data['issue_date'] === '' || !GermanChecksums::isValidIsoDate($data['issue_date'])) {
            $findings[] = new Finding(
                'BR-03',
                'ERROR',
                'BT-2',
                'Missing or invalid issue date',
                "Invoice issue date (BT-2) '{$data['issue_date']}' is missing or not a valid calendar date (YYYY-MM-DD / YYYYMMDD).",
                'Provide a valid ISO calendar date (e.g. 2027-01-15 or 20270115).',
                'YYYY-MM-DD',
                $data['issue_date']
            );
        }

        if ($data['type_code'] === '') {
            $findings[] = new Finding(
                'BR-04',
                'ERROR',
                'BT-3',
                'Missing invoice type code',
                'Invoice type code (BT-3) is required.',
                "Set BT-3 to '380' (Commercial Invoice) or '381' (Credit Note).",
                '380'
            );
        } elseif ($isXRechnung && !in_array($data['type_code'], self::ALLOWED_XRECHNUNG_TYPE_CODES, true)) {
            $findings[] = new Finding(
                'BR-DE-17',
                'ERROR',
                'BT-3',
                'Disallowed TypeCode for XRechnung 3.0',
                "TypeCode '{$data['type_code']}' is not permitted in XRechnung 3.0.2.",
                'Use an allowed UNTDID 1001 code: 326, 380, 381, 384, 389, 875, 876, or 877.',
                '380',
                $data['type_code']
            );
        }

        if (preg_match('/^[A-Z]{3}$/', $data['currency']) !== 1) {
            $findings[] = new Finding(
                'BR-05',
                'ERROR',
                'BT-5',
                'Invalid or missing currency code',
                "DocumentCurrencyCode (BT-5) '{$data['currency']}' is not a valid 3-letter ISO 4217 code.",
                "Set BT-5 to a valid ISO 4217 code such as 'EUR'.",
                'EUR',
                $data['currency']
            );
        }

        // --- Seller & Buyer Party Rules ---
        if ($data['seller_name'] === '') {
            $findings[] = new Finding('BR-06', 'ERROR', 'BT-27', 'Missing seller name', 'Seller name (BT-27) is mandatory.', 'Populate seller RegistrationName / Name.');
        }
        if ($data['buyer_name'] === '') {
            $findings[] = new Finding('BR-07', 'ERROR', 'BT-44', 'Missing buyer name', 'Buyer name (BT-44) is mandatory.', 'Populate buyer RegistrationName / Name.');
        }
        if (preg_match('/^[A-Z]{2}$/', $data['seller_country']) !== 1) {
            $findings[] = new Finding('BR-09', 'ERROR', 'BT-40', 'Invalid seller country code', "Seller country '{$data['seller_country']}' must be ISO 3166-1 alpha-2.", "Set seller country code (e.g. 'DE').", 'DE', $data['seller_country']);
        }
        if (preg_match('/^[A-Z]{2}$/', $data['buyer_country']) !== 1) {
            $findings[] = new Finding('BR-11', 'ERROR', 'BT-55', 'Invalid buyer country code', "Buyer country '{$data['buyer_country']}' must be ISO 3166-1 alpha-2.", "Set buyer country code (e.g. 'DE').", 'DE', $data['buyer_country']);
        }

        // Strict PartyTaxScheme / SpecifiedTaxRegistration check (NEVER accepts PartyLegalEntity/CompanyID!)
        $hasSellerTaxRegistration = $data['seller_vat_id'] !== '' || $data['seller_tax_id'] !== '';
        if (!$hasSellerTaxRegistration) {
            if ($isXRechnung) {
                $findings[] = new Finding(
                    'BR-DE-16',
                    'ERROR',
                    'BT-31 / BT-32',
                    'Missing seller VAT ID or tax registration in PartyTaxScheme (BR-DE-16)',
                    'XRechnung requires seller VAT ID (BT-31) or tax registration (BT-32) inside PartyTaxScheme / SpecifiedTaxRegistration (not PartyLegalEntity/CompanyID).',
                    'Add <cac:PartyTaxScheme><cbc:CompanyID>...</cbc:CompanyID><cac:TaxScheme><cbc:ID>VAT</cbc:ID></cac:TaxScheme></cac:PartyTaxScheme> (UBL) or <ram:SpecifiedTaxRegistration> (CII).'
                );
            } else {
                $findings[] = new Finding(
                    'BR-S-02',
                    'ERROR',
                    'BT-31 / BT-32',
                    'Missing seller VAT ID or tax registration',
                    'Seller must provide VAT identifier (BT-31) or tax registration (BT-32) inside PartyTaxScheme / SpecifiedTaxRegistration.',
                    'Add seller VAT ID (schemeID="VA" / TaxScheme="VAT") or tax registration.'
                );
            }
        }

        // IBAN Mod-97 check whenever IBAN is supplied (all profiles)
        if ($data['payee_iban'] !== '' && !GermanChecksums::validateIban($data['payee_iban'])) {
            $findings[] = new Finding(
                'IBAN-MOD97',
                'ERROR',
                'BT-84',
                'Invalid payee IBAN checksum',
                "Payee IBAN '{$data['payee_iban']}' failed ISO 13616 length/Mod-97 checksum validation.",
                'Verify and correct the seller IBAN in BT-84.',
                '',
                $data['payee_iban']
            );
        }

        // --- German XRechnung 3.0.2 Rules (BR-DE-*) ---
        if ($isXRechnung) {
            if ($data['buyer_reference'] === '') {
                $findings[] = new Finding(
                    'BR-DE-15',
                    'ERROR',
                    'BT-10',
                    'Missing BuyerReference / Leitweg-ID (BR-DE-15)',
                    'XRechnung strictly requires BuyerReference (BT-10) — Leitweg-ID for public authorities or order/cost-center reference for B2B.',
                    'Populate <cbc:BuyerReference> (UBL) or <ram:BuyerReference> (CII).'
                );
            } else {
                $lw = GermanChecksums::validateLeitwegId($data['buyer_reference']);
                if ($lw['looksLikeLeitweg'] && !$lw['valid']) {
                    $findings[] = new Finding(
                        'BR-DE-15-CHECKSUM',
                        'ERROR',
                        'BT-10',
                        'Invalid Leitweg-ID ISO 7064 Mod 97-10 check digit',
                        "Leitweg-ID '{$data['buyer_reference']}' has check digit '{$lw['provided']}', expected '{$lw['expected']}'.",
                        "Correct the trailing 2 check digits of BT-10 to '{$lw['expected']}'.",
                        $lw['expected'],
                        $lw['provided']
                    );
                }
            }

            if (!$data['has_payment_means'] || $data['payment_means_code'] === '') {
                $findings[] = new Finding(
                    'BR-DE-1',
                    'ERROR',
                    'BG-16 / BT-81',
                    'Missing payment instructions (BR-DE-1)',
                    'XRechnung requires payment instructions (BG-16) with a valid UNCL 4461 payment means code (BT-81).',
                    'Add PaymentMeans / SpecifiedTradeSettlementPaymentMeans with code 58 (SEPA Credit Transfer) and seller IBAN.',
                    '58'
                );
            } elseif (in_array($data['payment_means_code'], self::SEPA_PAYMENT_CODES, true) && $data['payee_iban'] === '') {
                $findings[] = new Finding(
                    'BR-DE-1',
                    'ERROR',
                    'BT-84',
                    'Missing IBAN for SEPA payment (BR-DE-1 / BR-DE-23-a)',
                    "PaymentMeansCode '{$data['payment_means_code']}' requires a payee IBAN (BT-84).",
                    'Provide PayeeFinancialAccount/ID (UBL) or PayeePartyCreditorFinancialAccount/IBANID (CII).'
                );
            }

            $phoneDigits = preg_replace('/\D+/', '', $data['seller_contact_phone']) ?? '';
            $validEmail = filter_var($data['seller_contact_email'], FILTER_VALIDATE_EMAIL) !== false;
            if (
                !$data['has_seller_contact']
                || $data['seller_contact_name'] === ''
                || strlen($phoneDigits) < 3
                || !$validEmail
            ) {
                $missingParts = [];
                if ($data['seller_contact_name'] === '') {
                    $missingParts[] = 'Name (BT-41)';
                }
                if (strlen($phoneDigits) < 3) {
                    $missingParts[] = 'Telephone (BT-42)';
                }
                if (!$validEmail) {
                    $missingParts[] = 'Email (BT-43)';
                }
                $missingList = implode(', ', $missingParts);
                $findings[] = new Finding(
                    'BR-DE-2',
                    'ERROR',
                    'BG-6',
                    'Missing or incomplete seller contact (BR-DE-2)',
                    "XRechnung requires complete seller contact details in BG-6; missing/invalid: {$missingList}.",
                    'Populate <cac:Contact> (UBL) or <ram:DefinedTradeContact> (CII) with Name, Telephone (>= 3 digits), and valid Email.'
                );
            }

            if ($data['seller_city'] === '') {
                $findings[] = new Finding('BR-DE-3', 'ERROR', 'BT-37', 'Missing seller city', 'Seller postal address city (BT-37) is required in XRechnung.', 'Populate seller CityName.');
            }
            if ($data['seller_postcode'] === '') {
                $findings[] = new Finding('BR-DE-4', 'ERROR', 'BT-38', 'Missing seller postal code', 'Seller postal code (BT-38) is required in XRechnung.', 'Populate seller PostalZone / PostcodeCode.');
            }
            if ($data['buyer_city'] === '') {
                $findings[] = new Finding('BR-DE-8', 'ERROR', 'BT-52', 'Missing buyer city', 'Buyer postal address city (BT-52) is required in XRechnung.', 'Populate buyer CityName.');
            }
            if ($data['buyer_postcode'] === '') {
                $findings[] = new Finding('BR-DE-9', 'ERROR', 'BT-53', 'Missing buyer postal code', 'Buyer postal code (BT-53) is required in XRechnung.', 'Populate buyer PostalZone / PostcodeCode.');
            }
        }

        // --- Invoice Lines & Exact 64-Bit Integer-Cent Math (BR-12..16, BR-CO-10..16, BR-S-08/09, BR-E-*) ---
        if ($data['line_count'] <= 0) {
            $findings[] = new Finding(
                'BR-16',
                'ERROR',
                'BG-25',
                'No invoice lines found',
                'An EN 16931 invoice must contain at least one invoice line (BG-25).',
                'Add at least one InvoiceLine (UBL) or IncludedSupplyChainTradeLineItem (CII).'
            );
        }

        $computedLineSum = 0;
        foreach ($data['line_amounts'] as $lineCents) {
            $computedLineSum += $lineCents;
        }

        $lineExt = $data['line_extension_total'];
        $allowTot = $data['allowance_total'];
        $chargeTot = $data['charge_total'];
        $taxExcl = $data['tax_exclusive_total'];
        $taxTot = $data['tax_total'];
        $taxIncl = $data['tax_inclusive_total'];
        $prepaid = $data['prepaid_amount'] ?? 0;
        $rounding = $data['payable_rounding'] ?? 0;
        $payable = $data['payable_amount'];

        if ($lineExt === null) {
            $findings[] = new Finding(
                'BR-12',
                'ERROR',
                'BT-106',
                'Missing sum of invoice line net amounts',
                'BT-106 (LineExtensionAmount / LineTotalAmount) is mandatory.',
                'Set BT-106 to ' . MoneyMath::formatCents($computedLineSum) . '.',
                MoneyMath::formatCents($computedLineSum)
            );
        } elseif ($data['line_amounts'] !== [] && $lineExt !== $computedLineSum) {
            $findings[] = new Finding(
                'BR-CO-10',
                'ERROR',
                'BT-106',
                'Invoice line net sum mismatch (BR-CO-10)',
                'Reported BT-106 (' . MoneyMath::formatCents($lineExt) . ') != sum of line net amounts (' . MoneyMath::formatCents($computedLineSum) . ').',
                'Recalculate BT-106 as the exact integer-cent sum ' . MoneyMath::formatCents($computedLineSum) . '.',
                MoneyMath::formatCents($computedLineSum),
                MoneyMath::formatCents($lineExt)
            );
        }

        if ($allowTot !== null && $allowTot !== $data['computed_doc_allowances']) {
            $findings[] = new Finding(
                'BR-CO-11',
                'ERROR',
                'BT-107',
                'Document allowances sum mismatch (BR-CO-11)',
                'BT-107 (' . MoneyMath::formatCents($allowTot) . ') != sum of document allowances (' . MoneyMath::formatCents($data['computed_doc_allowances']) . ').',
                'Set BT-107 to ' . MoneyMath::formatCents($data['computed_doc_allowances']) . '.',
                MoneyMath::formatCents($data['computed_doc_allowances']),
                MoneyMath::formatCents($allowTot)
            );
        }

        if ($chargeTot !== null && $chargeTot !== $data['computed_doc_charges']) {
            $findings[] = new Finding(
                'BR-CO-12',
                'ERROR',
                'BT-108',
                'Document charges sum mismatch (BR-CO-12)',
                'BT-108 (' . MoneyMath::formatCents($chargeTot) . ') != sum of document charges (' . MoneyMath::formatCents($data['computed_doc_charges']) . ').',
                'Set BT-108 to ' . MoneyMath::formatCents($data['computed_doc_charges']) . '.',
                MoneyMath::formatCents($data['computed_doc_charges']),
                MoneyMath::formatCents($chargeTot)
            );
        }

        if ($lineExt !== null) {
            $expectedTaxExcl = $lineExt - ($allowTot ?? 0) + ($chargeTot ?? 0);
            if ($taxExcl === null) {
                $findings[] = new Finding(
                    'BR-13',
                    'ERROR',
                    'BT-109',
                    'Missing invoice total without VAT',
                    'BT-109 (TaxExclusiveAmount / TaxBasisTotalAmount) is mandatory.',
                    'Set BT-109 to ' . MoneyMath::formatCents($expectedTaxExcl) . '.',
                    MoneyMath::formatCents($expectedTaxExcl)
                );
            } elseif ($taxExcl !== $expectedTaxExcl) {
                $findings[] = new Finding(
                    'BR-CO-13',
                    'ERROR',
                    'BT-109',
                    'Invoice net total mismatch (BR-CO-13)',
                    'BT-109 (' . MoneyMath::formatCents($taxExcl) . ') != BT-106 - BT-107 + BT-108 (' . MoneyMath::formatCents($expectedTaxExcl) . ').',
                    'Set BT-109 to exact value ' . MoneyMath::formatCents($expectedTaxExcl) . '.',
                    MoneyMath::formatCents($expectedTaxExcl),
                    MoneyMath::formatCents($taxExcl)
                );
            }
        }

        // --- VAT Breakdown & § 19 UStG Category E Validation ---
        $vatBreakdowns = $data['vat_breakdowns'];
        if ($vatBreakdowns !== []) {
            $taxableSum = 0;
            $vatSum = 0;
            foreach ($vatBreakdowns as $vb) {
                if ($vb['taxable'] !== null) {
                    $taxableSum += $vb['taxable'];
                }
                if ($vb['tax_amount'] !== null) {
                    $vatSum += $vb['tax_amount'];
                }

                // § 19 UStG Kleinunternehmer / VAT Exempt Category E rules
                if ($vb['category'] === 'E') {
                    if ($vb['rate_scaled'] !== null && $vb['rate_scaled'] !== 0) {
                        $findings[] = new Finding(
                            'BR-E-05',
                            'ERROR',
                            'BT-119',
                            'VAT Category E (§ 19 UStG / exempt) must have 0% rate',
                            "VAT breakdown category 'E' specifies a non-zero rate '{$vb['rate_raw']}'.",
                            'Set TaxCategory/Percent (BT-119) to 0 (or omit) for § 19 UStG / VAT-exempt invoices.',
                            '0',
                            $vb['rate_raw']
                        );
                    }
                    if ($vb['tax_amount'] !== null && $vb['tax_amount'] !== 0) {
                        $findings[] = new Finding(
                            'BR-E-09',
                            'ERROR',
                            'BT-117',
                            'VAT Category E (§ 19 UStG / exempt) tax amount must be 0.00',
                            'VAT breakdown category E has non-zero tax amount ' . MoneyMath::formatCents($vb['tax_amount']) . '.',
                            'Set BT-117 TaxAmount to 0.00 for VAT-exempt / § 19 UStG invoices.',
                            '0.00',
                            MoneyMath::formatCents($vb['tax_amount'])
                        );
                    }
                    if ($vb['exemption_reason'] === '' && $vb['exemption_code'] === '') {
                        $findings[] = new Finding(
                            'BR-E-10',
                            'ERROR',
                            'BT-120 / BT-121',
                            'Missing VAT exemption reason for Category E (§ 19 UStG)',
                            "VAT breakdown category 'E' requires TaxExemptionReason (BT-120) or TaxExemptionReasonCode (BT-121).",
                            'Add TaxExemptionReason (e.g. "Kein Ausweis von Umsatzsteuer, da Kleinunternehmer gemaess § 19 UStG").'
                        );
                    }
                } elseif ($vb['taxable'] !== null && $vb['rate_scaled'] !== null && $vb['tax_amount'] !== null) {
                    $expectedVat = MoneyMath::computeVatCents($vb['taxable'], $vb['rate_scaled']);
                    if (abs($vb['tax_amount'] - $expectedVat) > 1) {
                        $findings[] = new Finding(
                            'BR-S-09',
                            'ERROR',
                            'BT-117',
                            'VAT category tax amount arithmetic error',
                            "Category '{$vb['category']}' tax " . MoneyMath::formatCents($vb['tax_amount']) . ' != ' . MoneyMath::formatCents($vb['taxable']) . " * {$vb['rate_raw']}% (" . MoneyMath::formatCents($expectedVat) . ').',
                            "Set BT-117 for category '{$vb['category']}' to " . MoneyMath::formatCents($expectedVat) . '.',
                            MoneyMath::formatCents($expectedVat),
                            MoneyMath::formatCents($vb['tax_amount'])
                        );
                    }
                }
            }

            if ($taxExcl !== null && abs($taxableSum - $taxExcl) > 1) {
                $findings[] = new Finding(
                    'BR-S-08',
                    'ERROR',
                    'BT-116 / BT-109',
                    'VAT breakdown taxable bases do not match net total',
                    'Sum of BG-23 taxable amounts (' . MoneyMath::formatCents($taxableSum) . ') != BT-109 (' . MoneyMath::formatCents($taxExcl) . ').',
                    'Reconcile VAT breakdown taxable amounts (BT-116) against BT-109.',
                    MoneyMath::formatCents($taxExcl),
                    MoneyMath::formatCents($taxableSum)
                );
            }

            if ($taxTot !== null && $vatSum !== $taxTot) {
                $findings[] = new Finding(
                    'BR-CO-14',
                    'ERROR',
                    'BT-110',
                    'Invoice total VAT does not match VAT breakdown sum (BR-CO-14)',
                    'BT-110 (' . MoneyMath::formatCents($taxTot) . ') != sum of BG-23 tax amounts (' . MoneyMath::formatCents($vatSum) . ').',
                    'Set BT-110 to ' . MoneyMath::formatCents($vatSum) . '.',
                    MoneyMath::formatCents($vatSum),
                    MoneyMath::formatCents($taxTot)
                );
            }
        }

        if ($taxExcl !== null) {
            $expectedGross = $taxExcl + ($taxTot ?? 0);
            if ($taxIncl === null) {
                $findings[] = new Finding(
                    'BR-14',
                    'ERROR',
                    'BT-112',
                    'Missing invoice total with VAT',
                    'BT-112 (TaxInclusiveAmount / GrandTotalAmount) is mandatory.',
                    'Set BT-112 to ' . MoneyMath::formatCents($expectedGross) . '.',
                    MoneyMath::formatCents($expectedGross)
                );
            } elseif ($taxIncl !== $expectedGross) {
                $findings[] = new Finding(
                    'BR-CO-15',
                    'ERROR',
                    'BT-112',
                    'Invoice gross total mismatch (BR-CO-15)',
                    'BT-112 (' . MoneyMath::formatCents($taxIncl) . ') != BT-109 (' . MoneyMath::formatCents($taxExcl) . ') + BT-110 (' . MoneyMath::formatCents($taxTot ?? 0) . ') = ' . MoneyMath::formatCents($expectedGross) . '.',
                    'Set BT-112 to exact gross total ' . MoneyMath::formatCents($expectedGross) . '.',
                    MoneyMath::formatCents($expectedGross),
                    MoneyMath::formatCents($taxIncl)
                );
            }
        }

        if ($taxIncl !== null) {
            $expectedPayable = $taxIncl - $prepaid + $rounding;
            if ($payable === null) {
                $findings[] = new Finding(
                    'BR-15',
                    'ERROR',
                    'BT-115',
                    'Missing amount due for payment',
                    'BT-115 (PayableAmount / DuePayableAmount) is mandatory.',
                    'Set BT-115 to ' . MoneyMath::formatCents($expectedPayable) . '.',
                    MoneyMath::formatCents($expectedPayable)
                );
            } elseif ($payable !== $expectedPayable) {
                $findings[] = new Finding(
                    'BR-CO-16',
                    'ERROR',
                    'BT-115',
                    'Amount due for payment mismatch (BR-CO-16)',
                    'BT-115 (' . MoneyMath::formatCents($payable) . ') != BT-112 - BT-113 + BT-114 (' . MoneyMath::formatCents($expectedPayable) . ').',
                    'Set BT-115 to ' . MoneyMath::formatCents($expectedPayable) . '.',
                    MoneyMath::formatCents($expectedPayable),
                    MoneyMath::formatCents($payable)
                );
            }
        }

        $totals = [
            'line_extension_reported' => MoneyMath::formatCents($lineExt),
            'line_extension_computed' => MoneyMath::formatCents($computedLineSum),
            'tax_exclusive_reported' => MoneyMath::formatCents($taxExcl),
            'tax_total_reported' => MoneyMath::formatCents($taxTot),
            'tax_inclusive_reported' => MoneyMath::formatCents($taxIncl),
            'payable_reported' => MoneyMath::formatCents($payable),
            'currency' => $data['currency'],
        ];

        $summary = [
            'invoice_id' => $data['invoice_number'],
            'issue_date' => $data['issue_date'],
            'type_code' => $data['type_code'],
            'currency' => $data['currency'],
            'seller_name' => $data['seller_name'],
            'buyer_name' => $data['buyer_name'],
            'buyer_reference' => $data['buyer_reference'],
            'payable_amount' => MoneyMath::formatCents($payable),
            'customization_id' => $specId,
        ];

        return $this->buildResult($fileLabel, $data['syntax'], $effectiveProfile, $totals, $summary, $findings);
    }

    /**
     * @return array<string, mixed>
     */
    private function extractUbl(DOMElement $root, string $rootLocal): array
    {
        $isCreditNote = $rootLocal === 'CreditNote';
        $lineTag = $isCreditNote ? 'CreditNoteLine' : 'InvoiceLine';
        $typeTag = $isCreditNote ? 'CreditNoteTypeCode' : 'InvoiceTypeCode';

        $supplierParty = self::findPath($root, ['AccountingSupplierParty', 'Party']);
        $customerParty = self::findPath($root, ['AccountingCustomerParty', 'Party']);
        $supplierAddr = self::findChild($supplierParty, 'PostalAddress');
        $customerAddr = self::findChild($customerParty, 'PostalAddress');
        $supplierContact = self::findChild($supplierParty, 'Contact');

        // STRICT PartyTaxScheme extraction — NEVER reads PartyLegalEntity/CompanyID!
        $sellerVat = '';
        $sellerTax = '';
        foreach (self::findChildren($supplierParty, 'PartyTaxScheme') as $taxScheme) {
            $cid = self::text(self::findChild($taxScheme, 'CompanyID'));
            $schemeId = strtoupper(self::text(self::findPath($taxScheme, ['TaxScheme', 'ID'])));
            if ($schemeId === 'VAT' && $cid !== '') {
                $sellerVat = $cid;
            } elseif ($cid !== '' && $sellerTax === '') {
                $sellerTax = $cid;
            }
        }

        $paymentMeans = self::findChild($root, 'PaymentMeans');
        $pmCode = self::text(self::findChild($paymentMeans, 'PaymentMeansCode'));
        $payeeIban = self::text(self::findPath($paymentMeans, ['PayeeFinancialAccount', 'ID']));

        $docAllowances = 0;
        $docCharges = 0;
        foreach (self::findChildren($root, 'AllowanceCharge') as $ac) {
            $ind = strtolower(self::text(self::findChild($ac, 'ChargeIndicator')));
            $amt = MoneyMath::parseCents(self::text(self::findChild($ac, 'Amount')));
            if ($amt !== null) {
                if ($ind === 'true') {
                    $docCharges += $amt;
                } elseif ($ind === 'false') {
                    $docAllowances += $amt;
                }
            }
        }

        $lineNodes = self::findChildren($root, $lineTag);
        $lineAmounts = [];
        foreach ($lineNodes as $ln) {
            $amt = MoneyMath::parseCents(self::text(self::findChild($ln, 'LineExtensionAmount')));
            if ($amt !== null) {
                $lineAmounts[] = $amt;
            }
        }

        $taxTotalNode = self::findChild($root, 'TaxTotal');
        $taxTotalAmount = MoneyMath::parseCents(self::text(self::findChild($taxTotalNode, 'TaxAmount')));
        $vatBreakdowns = [];
        foreach (self::findChildren($taxTotalNode, 'TaxSubtotal') as $sub) {
            $cat = self::findChild($sub, 'TaxCategory');
            $rateRaw = self::text(self::findChild($cat, 'Percent'));
            $vatBreakdowns[] = [
                'category' => strtoupper(self::text(self::findChild($cat, 'ID'))),
                'rate_raw' => $rateRaw,
                'rate_scaled' => MoneyMath::parseRateScaled($rateRaw),
                'taxable' => MoneyMath::parseCents(self::text(self::findChild($sub, 'TaxableAmount'))),
                'tax_amount' => MoneyMath::parseCents(self::text(self::findChild($sub, 'TaxAmount'))),
                'exemption_reason' => self::text(self::findChild($cat, 'TaxExemptionReason')),
                'exemption_code' => self::text(self::findChild($cat, 'TaxExemptionReasonCode')),
            ];
        }

        $monetary = self::findChild($root, 'LegalMonetaryTotal');

        return [
            'syntax' => 'UBL 2.1',
            'customization_id' => self::text(self::findChild($root, 'CustomizationID')),
            'invoice_number' => self::text(self::findChild($root, 'ID')),
            'issue_date' => self::text(self::findChild($root, 'IssueDate')),
            'type_code' => self::text(self::findChild($root, $typeTag)),
            'currency' => strtoupper(self::text(self::findChild($root, 'DocumentCurrencyCode'))),
            'buyer_reference' => self::text(self::findChild($root, 'BuyerReference')),
            'seller_name' => self::text(self::findPath($supplierParty, ['PartyLegalEntity', 'RegistrationName']))
                ?: self::text(self::findPath($supplierParty, ['PartyName', 'Name'])),
            'seller_city' => self::text(self::findChild($supplierAddr, 'CityName')),
            'seller_postcode' => self::text(self::findChild($supplierAddr, 'PostalZone')),
            'seller_country' => strtoupper(self::text(self::findPath($supplierAddr, ['Country', 'IdentificationCode']))),
            'seller_vat_id' => $sellerVat,
            'seller_tax_id' => $sellerTax,
            'has_seller_contact' => $supplierContact !== null,
            'seller_contact_name' => self::text(self::findChild($supplierContact, 'Name')),
            'seller_contact_phone' => self::text(self::findChild($supplierContact, 'Telephone')),
            'seller_contact_email' => self::text(self::findChild($supplierContact, 'ElectronicMail')),
            'buyer_name' => self::text(self::findPath($customerParty, ['PartyLegalEntity', 'RegistrationName']))
                ?: self::text(self::findPath($customerParty, ['PartyName', 'Name'])),
            'buyer_city' => self::text(self::findChild($customerAddr, 'CityName')),
            'buyer_postcode' => self::text(self::findChild($customerAddr, 'PostalZone')),
            'buyer_country' => strtoupper(self::text(self::findPath($customerAddr, ['Country', 'IdentificationCode']))),
            'has_payment_means' => $paymentMeans !== null,
            'payment_means_code' => $pmCode,
            'payee_iban' => $payeeIban,
            'line_count' => count($lineNodes),
            'line_amounts' => $lineAmounts,
            'computed_doc_allowances' => $docAllowances,
            'computed_doc_charges' => $docCharges,
            'vat_breakdowns' => $vatBreakdowns,
            'line_extension_total' => MoneyMath::parseCents(self::text(self::findChild($monetary, 'LineExtensionAmount'))),
            'allowance_total' => MoneyMath::parseCents(self::text(self::findChild($monetary, 'AllowanceTotalAmount'))),
            'charge_total' => MoneyMath::parseCents(self::text(self::findChild($monetary, 'ChargeTotalAmount'))),
            'tax_exclusive_total' => MoneyMath::parseCents(self::text(self::findChild($monetary, 'TaxExclusiveAmount'))),
            'tax_total' => $taxTotalAmount,
            'tax_inclusive_total' => MoneyMath::parseCents(self::text(self::findChild($monetary, 'TaxInclusiveAmount'))),
            'prepaid_amount' => MoneyMath::parseCents(self::text(self::findChild($monetary, 'PrepaidAmount'))),
            'payable_rounding' => MoneyMath::parseCents(self::text(self::findChild($monetary, 'PayableRoundingAmount'))),
            'payable_amount' => MoneyMath::parseCents(self::text(self::findChild($monetary, 'PayableAmount'))),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function extractCii(DOMElement $root): array
    {
        $ctx = self::findChild($root, 'ExchangedDocumentContext');
        $doc = self::findChild($root, 'ExchangedDocument');
        $tx = self::findChild($root, 'SupplyChainTradeTransaction');
        $agreement = self::findChild($tx, 'ApplicableHeaderTradeAgreement');
        $settlement = self::findChild($tx, 'ApplicableHeaderTradeSettlement');

        $seller = self::findChild($agreement, 'SellerTradeParty');
        $buyer = self::findChild($agreement, 'BuyerTradeParty');
        $sellerAddr = self::findChild($seller, 'PostalTradeAddress');
        $buyerAddr = self::findChild($buyer, 'PostalTradeAddress');
        $sellerContact = self::findChild($seller, 'DefinedTradeContact');

        $sellerVat = '';
        $sellerTax = '';
        foreach (self::findChildren($seller, 'SpecifiedTaxRegistration') as $reg) {
            $idNode = self::findChild($reg, 'ID');
            $cid = self::text($idNode);
            $scheme = strtoupper($idNode !== null ? $idNode->getAttribute('schemeID') : '');
            if ($scheme === 'VA' && $cid !== '') {
                $sellerVat = $cid;
            } elseif ($cid !== '' && $sellerTax === '') {
                $sellerTax = $cid;
            }
        }

        $paymentMeans = self::findChild($settlement, 'SpecifiedTradeSettlementPaymentMeans');
        $pmCode = self::text(self::findChild($paymentMeans, 'TypeCode'));
        $payeeIban = self::text(self::findPath($paymentMeans, ['PayeePartyCreditorFinancialAccount', 'IBANID']));

        $docAllowances = 0;
        $docCharges = 0;
        foreach (self::findChildren($settlement, 'SpecifiedTradeAllowanceCharge') as $ac) {
            $ind = strtolower(self::text(self::findPath($ac, ['ChargeIndicator', 'Indicator'])));
            $amt = MoneyMath::parseCents(self::text(self::findChild($ac, 'ActualAmount')));
            if ($amt !== null) {
                if ($ind === 'true') {
                    $docCharges += $amt;
                } elseif ($ind === 'false') {
                    $docAllowances += $amt;
                }
            }
        }

        $lineNodes = self::findChildren($tx, 'IncludedSupplyChainTradeLineItem');
        $lineAmounts = [];
        foreach ($lineNodes as $ln) {
            $amt = MoneyMath::parseCents(
                self::text(self::findPath($ln, ['SpecifiedLineTradeSettlement', 'SpecifiedTradeSettlementLineMonetarySummation', 'LineTotalAmount']))
            );
            if ($amt !== null) {
                $lineAmounts[] = $amt;
            }
        }

        $vatBreakdowns = [];
        foreach (self::findChildren($settlement, 'ApplicableTradeTax') as $tax) {
            $rateRaw = self::text(self::findChild($tax, 'RateApplicablePercent'));
            $vatBreakdowns[] = [
                'category' => strtoupper(self::text(self::findChild($tax, 'CategoryCode'))),
                'rate_raw' => $rateRaw,
                'rate_scaled' => MoneyMath::parseRateScaled($rateRaw),
                'taxable' => MoneyMath::parseCents(self::text(self::findChild($tax, 'BasisAmount'))),
                'tax_amount' => MoneyMath::parseCents(self::text(self::findChild($tax, 'CalculatedAmount'))),
                'exemption_reason' => self::text(self::findChild($tax, 'ExemptionReason')),
                'exemption_code' => self::text(self::findChild($tax, 'ExemptionReasonCode')),
            ];
        }

        $monetary = self::findChild($settlement, 'SpecifiedTradeSettlementHeaderMonetarySummation');

        return [
            'syntax' => 'UN/CEFACT CII',
            'customization_id' => self::text(self::findPath($ctx, ['GuidelineSpecifiedDocumentContextParameter', 'ID'])),
            'invoice_number' => self::text(self::findChild($doc, 'ID')),
            'issue_date' => self::text(self::findPath($doc, ['IssueDateTime', 'DateTimeString'])),
            'type_code' => self::text(self::findChild($doc, 'TypeCode')),
            'currency' => strtoupper(self::text(self::findChild($settlement, 'InvoiceCurrencyCode'))),
            'buyer_reference' => self::text(self::findChild($agreement, 'BuyerReference')),
            'seller_name' => self::text(self::findChild($seller, 'Name')),
            'seller_city' => self::text(self::findChild($sellerAddr, 'CityName')),
            'seller_postcode' => self::text(self::findChild($sellerAddr, 'PostcodeCode')),
            'seller_country' => strtoupper(self::text(self::findChild($sellerAddr, 'CountryID'))),
            'seller_vat_id' => $sellerVat,
            'seller_tax_id' => $sellerTax,
            'has_seller_contact' => $sellerContact !== null,
            'seller_contact_name' => self::text(self::findChild($sellerContact, 'PersonName'))
                ?: self::text(self::findChild($sellerContact, 'DepartmentName')),
            'seller_contact_phone' => self::text(self::findPath($sellerContact, ['TelephoneUniversalCommunication', 'CompleteNumber'])),
            'seller_contact_email' => self::text(self::findPath($sellerContact, ['EmailURIUniversalCommunication', 'URIID'])),
            'buyer_name' => self::text(self::findChild($buyer, 'Name')),
            'buyer_city' => self::text(self::findChild($buyerAddr, 'CityName')),
            'buyer_postcode' => self::text(self::findChild($buyerAddr, 'PostcodeCode')),
            'buyer_country' => strtoupper(self::text(self::findChild($buyerAddr, 'CountryID'))),
            'has_payment_means' => $paymentMeans !== null,
            'payment_means_code' => $pmCode,
            'payee_iban' => $payeeIban,
            'line_count' => count($lineNodes),
            'line_amounts' => $lineAmounts,
            'computed_doc_allowances' => $docAllowances,
            'computed_doc_charges' => $docCharges,
            'vat_breakdowns' => $vatBreakdowns,
            'line_extension_total' => MoneyMath::parseCents(self::text(self::findChild($monetary, 'LineTotalAmount'))),
            'allowance_total' => MoneyMath::parseCents(self::text(self::findChild($monetary, 'AllowanceTotalAmount'))),
            'charge_total' => MoneyMath::parseCents(self::text(self::findChild($monetary, 'ChargeTotalAmount'))),
            'tax_exclusive_total' => MoneyMath::parseCents(self::text(self::findChild($monetary, 'TaxBasisTotalAmount'))),
            'tax_total' => MoneyMath::parseCents(self::text(self::findChild($monetary, 'TaxTotalAmount'))),
            'tax_inclusive_total' => MoneyMath::parseCents(self::text(self::findChild($monetary, 'GrandTotalAmount'))),
            'prepaid_amount' => MoneyMath::parseCents(self::text(self::findChild($monetary, 'TotalPrepaidAmount'))),
            'payable_rounding' => MoneyMath::parseCents(self::text(self::findChild($monetary, 'RoundingAmount'))),
            'payable_amount' => MoneyMath::parseCents(self::text(self::findChild($monetary, 'DuePayableAmount'))),
        ];
    }

    /**
     * @param array<string, string> $totals
     * @param array<string, string> $summary
     * @param list<Finding>         $findings
     */
    private function buildResult(
        string $fileLabel,
        string $syntax,
        string $profile,
        array $totals,
        array $summary,
        array $findings
    ): ValidationResult {
        $errors = 0;
        $warnings = 0;
        foreach ($findings as $f) {
            if ($f->severity === 'ERROR') {
                $errors++;
            } elseif ($f->severity === 'WARNING') {
                $warnings++;
            }
        }

        return new ValidationResult(
            file: $fileLabel,
            valid: $errors === 0,
            syntax: $syntax,
            profile: $profile,
            errorCount: $errors,
            warningCount: $warnings,
            totals: $totals,
            summary: $summary,
            findings: $findings,
        );
    }

    private static function localName(DOMNode $node): string
    {
        if (is_string($node->localName) && $node->localName !== '') {
            return $node->localName;
        }
        $name = $node->nodeName;
        $pos = strpos($name, ':');
        return $pos !== false ? substr($name, $pos + 1) : $name;
    }

    private static function findChild(?DOMElement $parent, string $localName): ?DOMElement
    {
        if ($parent === null) {
            return null;
        }
        foreach ($parent->childNodes as $child) {
            if ($child instanceof DOMElement && self::localName($child) === $localName) {
                return $child;
            }
        }
        return null;
    }

    /**
     * @return list<DOMElement>
     */
    private static function findChildren(?DOMElement $parent, string $localName): array
    {
        if ($parent === null) {
            return [];
        }
        $out = [];
        foreach ($parent->childNodes as $child) {
            if ($child instanceof DOMElement && self::localName($child) === $localName) {
                $out[] = $child;
            }
        }
        return $out;
    }

    /**
     * @param list<string> $path
     */
    private static function findPath(?DOMElement $parent, array $path): ?DOMElement
    {
        $cur = $parent;
        foreach ($path as $segment) {
            if ($cur === null) {
                return null;
            }
            $cur = self::findChild($cur, $segment);
        }
        return $cur;
    }

    private static function text(?DOMElement $elem): string
    {
        if ($elem === null) {
            return '';
        }
        return trim($elem->textContent);
    }
}

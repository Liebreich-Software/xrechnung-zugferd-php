<?php

declare(strict_types=1);

require __DIR__ . '/../src/MoneyMath.php';
require __DIR__ . '/../src/GermanChecksums.php';
require __DIR__ . '/../src/PdfXmlExtractor.php';
require __DIR__ . '/../src/Finding.php';
require __DIR__ . '/../src/ValidationResult.php';
require __DIR__ . '/../src/Validator.php';
require __DIR__ . '/../src/ReportFormatter.php';

use Liebreich\XRechnung\GermanChecksums;
use Liebreich\XRechnung\MoneyMath;
use Liebreich\XRechnung\ReportFormatter;
use Liebreich\XRechnung\Validator;

$passed = 0;
$failed = 0;

function assertTrue(bool $cond, string $msg): void
{
    if (!$cond) {
        throw new RuntimeException("Assertion failed: {$msg}");
    }
}

function assertSame(mixed $expected, mixed $actual, string $msg): void
{
    if ($expected !== $actual) {
        $e = var_export($expected, true);
        $a = var_export($actual, true);
        throw new RuntimeException("Assertion failed ({$msg}): expected {$e}, got {$a}");
    }
}

function runTest(string $name, callable $fn): void
{
    global $passed, $failed;
    try {
        $fn();
        $passed++;
        echo "[PASS] {$name}\n";
    } catch (Throwable $e) {
        $failed++;
        echo "[FAIL] {$name}: {$e->getMessage()}\n";
    }
}

const VALID_UBL = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<ubl:Invoice xmlns:ubl="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2"
  xmlns:cac="urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2"
  xmlns:cbc="urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2">
  <cbc:CustomizationID>urn:cen.eu:en16931:2017#compliant#urn:xeinkauf.de:kosit:xrechnung_3.0</cbc:CustomizationID>
  <cbc:ID>RE-2027-0001</cbc:ID>
  <cbc:IssueDate>2027-01-02</cbc:IssueDate>
  <cbc:InvoiceTypeCode>380</cbc:InvoiceTypeCode>
  <cbc:DocumentCurrencyCode>EUR</cbc:DocumentCurrencyCode>
  <cbc:BuyerReference>04011000-1234512345-06</cbc:BuyerReference>
  <cac:AccountingSupplierParty>
    <cac:Party>
      <cac:PostalAddress>
        <cbc:CityName>Berlin</cbc:CityName>
        <cbc:PostalZone>10115</cbc:PostalZone>
        <cac:Country><cbc:IdentificationCode>DE</cbc:IdentificationCode></cac:Country>
      </cac:PostalAddress>
      <cac:PartyTaxScheme>
        <cbc:CompanyID>DE123456789</cbc:CompanyID>
        <cac:TaxScheme><cbc:ID>VAT</cbc:ID></cac:TaxScheme>
      </cac:PartyTaxScheme>
      <cac:PartyLegalEntity><cbc:RegistrationName>Muster GmbH</cbc:RegistrationName></cac:PartyLegalEntity>
      <cac:Contact>
        <cbc:Name>Max Mustermann</cbc:Name>
        <cbc:Telephone>+49 30 1234567</cbc:Telephone>
        <cbc:ElectronicMail>billing@example.de</cbc:ElectronicMail>
      </cac:Contact>
    </cac:Party>
  </cac:AccountingSupplierParty>
  <cac:AccountingCustomerParty>
    <cac:Party>
      <cac:PostalAddress>
        <cbc:CityName>Bremen</cbc:CityName>
        <cbc:PostalZone>28195</cbc:PostalZone>
        <cac:Country><cbc:IdentificationCode>DE</cbc:IdentificationCode></cac:Country>
      </cac:PostalAddress>
      <cac:PartyLegalEntity><cbc:RegistrationName>Kunde AG</cbc:RegistrationName></cac:PartyLegalEntity>
    </cac:Party>
  </cac:AccountingCustomerParty>
  <cac:PaymentMeans>
    <cbc:PaymentMeansCode>58</cbc:PaymentMeansCode>
    <cac:PayeeFinancialAccount><cbc:ID>DE89370400440532013000</cbc:ID></cac:PayeeFinancialAccount>
  </cac:PaymentMeans>
  <cac:TaxTotal>
    <cbc:TaxAmount currencyID="EUR">19.00</cbc:TaxAmount>
    <cac:TaxSubtotal>
      <cbc:TaxableAmount currencyID="EUR">100.00</cbc:TaxableAmount>
      <cbc:TaxAmount currencyID="EUR">19.00</cbc:TaxAmount>
      <cac:TaxCategory>
        <cbc:ID>S</cbc:ID>
        <cbc:Percent>19.00</cbc:Percent>
        <cac:TaxScheme><cbc:ID>VAT</cbc:ID></cac:TaxScheme>
      </cac:TaxCategory>
    </cac:TaxSubtotal>
  </cac:TaxTotal>
  <cac:LegalMonetaryTotal>
    <cbc:LineExtensionAmount currencyID="EUR">100.00</cbc:LineExtensionAmount>
    <cbc:TaxExclusiveAmount currencyID="EUR">100.00</cbc:TaxExclusiveAmount>
    <cbc:TaxInclusiveAmount currencyID="EUR">119.00</cbc:TaxInclusiveAmount>
    <cbc:PayableAmount currencyID="EUR">119.00</cbc:PayableAmount>
  </cac:LegalMonetaryTotal>
  <cac:InvoiceLine>
    <cbc:ID>1</cbc:ID>
    <cbc:LineExtensionAmount currencyID="EUR">100.00</cbc:LineExtensionAmount>
  </cac:InvoiceLine>
</ubl:Invoice>
XML;

const VALID_CII = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<rsm:CrossIndustryInvoice xmlns:rsm="urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100"
  xmlns:ram="urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100"
  xmlns:udt="urn:un:unece:uncefact:data:standard:UnqualifiedDataType:100">
  <rsm:ExchangedDocumentContext>
    <ram:GuidelineSpecifiedDocumentContextParameter>
      <ram:ID>urn:cen.eu:en16931:2017#compliant#urn:xeinkauf.de:kosit:xrechnung_3.0</ram:ID>
    </ram:GuidelineSpecifiedDocumentContextParameter>
  </rsm:ExchangedDocumentContext>
  <rsm:ExchangedDocument>
    <ram:ID>CII-2027-01</ram:ID>
    <ram:TypeCode>380</ram:TypeCode>
    <ram:IssueDateTime><udt:DateTimeString format="102">20270102</udt:DateTimeString></ram:IssueDateTime>
  </rsm:ExchangedDocument>
  <rsm:SupplyChainTradeTransaction>
    <ram:IncludedSupplyChainTradeLineItem>
      <ram:SpecifiedLineTradeSettlement>
        <ram:SpecifiedTradeSettlementLineMonetarySummation>
          <ram:LineTotalAmount>200.00</ram:LineTotalAmount>
        </ram:SpecifiedTradeSettlementLineMonetarySummation>
      </ram:SpecifiedLineTradeSettlement>
    </ram:IncludedSupplyChainTradeLineItem>
    <ram:ApplicableHeaderTradeAgreement>
      <ram:BuyerReference>04011000-1234512345-06</ram:BuyerReference>
      <ram:SellerTradeParty>
        <ram:Name>CII GmbH</ram:Name>
        <ram:DefinedTradeContact>
          <ram:PersonName>Erika Muster</ram:PersonName>
          <ram:TelephoneUniversalCommunication><ram:CompleteNumber>+49 40 99999</ram:CompleteNumber></ram:TelephoneUniversalCommunication>
          <ram:EmailURIUniversalCommunication><ram:URIID>re@example.de</ram:URIID></ram:EmailURIUniversalCommunication>
        </ram:DefinedTradeContact>
        <ram:PostalTradeAddress>
          <ram:PostcodeCode>20095</ram:PostcodeCode>
          <ram:CityName>Hamburg</ram:CityName>
          <ram:CountryID>DE</ram:CountryID>
        </ram:PostalTradeAddress>
        <ram:SpecifiedTaxRegistration><ram:ID schemeID="VA">DE123456789</ram:ID></ram:SpecifiedTaxRegistration>
      </ram:SellerTradeParty>
      <ram:BuyerTradeParty>
        <ram:Name>Empfaenger GmbH</ram:Name>
        <ram:PostalTradeAddress>
          <ram:PostcodeCode>80331</ram:PostcodeCode>
          <ram:CityName>Muenchen</ram:CityName>
          <ram:CountryID>DE</ram:CountryID>
        </ram:PostalTradeAddress>
      </ram:BuyerTradeParty>
    </ram:ApplicableHeaderTradeAgreement>
    <ram:ApplicableHeaderTradeSettlement>
      <ram:InvoiceCurrencyCode>EUR</ram:InvoiceCurrencyCode>
      <ram:SpecifiedTradeSettlementPaymentMeans>
        <ram:TypeCode>58</ram:TypeCode>
        <ram:PayeePartyCreditorFinancialAccount><ram:IBANID>DE89370400440532013000</ram:IBANID></ram:PayeePartyCreditorFinancialAccount>
      </ram:SpecifiedTradeSettlementPaymentMeans>
      <ram:ApplicableTradeTax>
        <ram:CalculatedAmount>38.00</ram:CalculatedAmount>
        <ram:TypeCode>VAT</ram:TypeCode>
        <ram:BasisAmount>200.00</ram:BasisAmount>
        <ram:CategoryCode>S</ram:CategoryCode>
        <ram:RateApplicablePercent>19.00</ram:RateApplicablePercent>
      </ram:ApplicableTradeTax>
      <ram:SpecifiedTradeSettlementHeaderMonetarySummation>
        <ram:LineTotalAmount>200.00</ram:LineTotalAmount>
        <ram:TaxBasisTotalAmount>200.00</ram:TaxBasisTotalAmount>
        <ram:TaxTotalAmount>38.00</ram:TaxTotalAmount>
        <ram:GrandTotalAmount>238.00</ram:GrandTotalAmount>
        <ram:DuePayableAmount>238.00</ram:DuePayableAmount>
      </ram:SpecifiedTradeSettlementHeaderMonetarySummation>
    </ram:ApplicableHeaderTradeSettlement>
  </rsm:SupplyChainTradeTransaction>
</rsm:CrossIndustryInvoice>
XML;

const VALID_USTG19_CATEGORY_E_UBL = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<ubl:Invoice xmlns:ubl="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2"
  xmlns:cac="urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2"
  xmlns:cbc="urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2">
  <cbc:CustomizationID>urn:cen.eu:en16931:2017#compliant#urn:xeinkauf.de:kosit:xrechnung_3.0</cbc:CustomizationID>
  <cbc:ID>KU-2027-001</cbc:ID>
  <cbc:IssueDate>2027-01-05</cbc:IssueDate>
  <cbc:InvoiceTypeCode>380</cbc:InvoiceTypeCode>
  <cbc:DocumentCurrencyCode>EUR</cbc:DocumentCurrencyCode>
  <cbc:BuyerReference>PO-2027-4711</cbc:BuyerReference>
  <cac:AccountingSupplierParty>
    <cac:Party>
      <cac:PostalAddress>
        <cbc:CityName>Ochtrup</cbc:CityName>
        <cbc:PostalZone>48607</cbc:PostalZone>
        <cac:Country><cbc:IdentificationCode>DE</cbc:IdentificationCode></cac:Country>
      </cac:PostalAddress>
      <cac:PartyTaxScheme>
        <cbc:CompanyID>DE999999999</cbc:CompanyID>
        <cac:TaxScheme><cbc:ID>VAT</cbc:ID></cac:TaxScheme>
      </cac:PartyTaxScheme>
      <cac:PartyLegalEntity><cbc:RegistrationName>Kleinunternehmer Beispiel</cbc:RegistrationName></cac:PartyLegalEntity>
      <cac:Contact>
        <cbc:Name>Anna Beispiel</cbc:Name>
        <cbc:Telephone>+49 2553 12345</cbc:Telephone>
        <cbc:ElectronicMail>billing@example.de</cbc:ElectronicMail>
      </cac:Contact>
    </cac:Party>
  </cac:AccountingSupplierParty>
  <cac:AccountingCustomerParty>
    <cac:Party>
      <cac:PostalAddress>
        <cbc:CityName>Muenster</cbc:CityName>
        <cbc:PostalZone>48143</cbc:PostalZone>
        <cac:Country><cbc:IdentificationCode>DE</cbc:IdentificationCode></cac:Country>
      </cac:PostalAddress>
      <cac:PartyLegalEntity><cbc:RegistrationName>Kunde GmbH</cbc:RegistrationName></cac:PartyLegalEntity>
    </cac:Party>
  </cac:AccountingCustomerParty>
  <cac:PaymentMeans>
    <cbc:PaymentMeansCode>58</cbc:PaymentMeansCode>
    <cac:PayeeFinancialAccount><cbc:ID>DE89370400440532013000</cbc:ID></cac:PayeeFinancialAccount>
  </cac:PaymentMeans>
  <cac:TaxTotal>
    <cbc:TaxAmount currencyID="EUR">0.00</cbc:TaxAmount>
    <cac:TaxSubtotal>
      <cbc:TaxableAmount currencyID="EUR">390.00</cbc:TaxableAmount>
      <cbc:TaxAmount currencyID="EUR">0.00</cbc:TaxAmount>
      <cac:TaxCategory>
        <cbc:ID>E</cbc:ID>
        <cbc:Percent>0.00</cbc:Percent>
        <cbc:TaxExemptionReason>Kein Ausweis von Umsatzsteuer, da Kleinunternehmer gemaess § 19 UStG.</cbc:TaxExemptionReason>
        <cac:TaxScheme><cbc:ID>VAT</cbc:ID></cac:TaxScheme>
      </cac:TaxCategory>
    </cac:TaxSubtotal>
  </cac:TaxTotal>
  <cac:LegalMonetaryTotal>
    <cbc:LineExtensionAmount currencyID="EUR">390.00</cbc:LineExtensionAmount>
    <cbc:TaxExclusiveAmount currencyID="EUR">390.00</cbc:TaxExclusiveAmount>
    <cbc:TaxInclusiveAmount currencyID="EUR">390.00</cbc:TaxInclusiveAmount>
    <cbc:PayableAmount currencyID="EUR">390.00</cbc:PayableAmount>
  </cac:LegalMonetaryTotal>
  <cac:InvoiceLine>
    <cbc:ID>1</cbc:ID>
    <cbc:LineExtensionAmount currencyID="EUR">390.00</cbc:LineExtensionAmount>
  </cac:InvoiceLine>
</ubl:Invoice>
XML;

$validator = new Validator();

// 1. Exact integer-cent arithmetic (zero float drift)
runTest('01_money_math_exact_integer_cents', static function (): void {
    assertSame(1999, MoneyMath::parseCents('19.99'), '19.99 must be exact 1999 cents');
    assertSame(1, MoneyMath::parseCents('0.01'), '0.01 must be 1 cent');
    assertSame(-1235, MoneyMath::parseCents('-12.345'), 'negative half-up rounding');
    assertSame(100000000000001, MoneyMath::parseCents('1000000000000.01'), '14-digit cent precision');
    assertSame(null, MoneyMath::parseCents('19,99'), 'comma separator rejected in strict EN 16931 decimal');
    assertSame(null, MoneyMath::parseCents('NaN'), 'NaN rejected');
    assertSame(1900, MoneyMath::computeVatCents(10000, 190000), '19% of 100.00 = 19.00');
    assertSame('390.00', MoneyMath::formatCents(39000), 'format cents');
});

// 2. ISO 13616 IBAN Mod-97 & length checks
runTest('02_iban_mod97_and_country_length', static function (): void {
    assertTrue(GermanChecksums::validateIban('DE89 3704 0044 0532 0130 00'), 'valid DE IBAN with spaces');
    assertTrue(GermanChecksums::validateIban('AT611904300234573201'), 'valid AT IBAN');
    assertTrue(!GermanChecksums::validateIban('DE00370400440532013000'), 'bad DE IBAN check digit rejected');
    assertTrue(!GermanChecksums::validateIban('DE8937040044053201300'), 'truncated DE IBAN rejected');
});

// 3. ISO 7064 Mod 97-10 Leitweg-ID vs ordinary B2B references
runTest('03_leitweg_id_iso7064_mod97_10', static function (): void {
    $ok = GermanChecksums::validateLeitwegId('04011000-1234512345-06');
    assertTrue($ok['looksLikeLeitweg'] && $ok['valid'], 'valid Bremen Leitweg-ID');
    assertSame('Bremen', $ok['authority'], 'authority lookup');

    $bad = GermanChecksums::validateLeitwegId('04011000-1234512345-99');
    assertTrue($bad['looksLikeLeitweg'] && !$bad['valid'], 'corrupted Leitweg-ID check digit caught');
    assertSame('06', $bad['expected'], 'expected check digit');

    $b2b = GermanChecksums::validateLeitwegId('PO-2027-4711');
    assertTrue(!$b2b['looksLikeLeitweg'] && $b2b['valid'], 'ordinary B2B reference allowed');
});

// 4. Valid UBL 2.1 XRechnung 3.0.2 passes with 0 errors
runTest('04_valid_ubl_xrechnung_3_0_passes', static function () use ($validator): void {
    $res = $validator->validateXml(VALID_UBL, 'valid-ubl.xml');
    assertTrue($res->valid, 'Valid UBL should pass: ' . json_encode($res->toArray()));
    assertSame(0, $res->errorCount, '0 errors');
    assertSame('UBL 2.1', $res->syntax, 'syntax');
    assertSame('xrechnung-3.0', $res->profile, 'profile');
});

// 5. Valid UBL 2.1 CreditNote (381) passes
runTest('05_valid_ubl_credit_note_381_passes', static function () use ($validator): void {
    $cn = str_replace(
        ['<ubl:Invoice', '</ubl:Invoice>', 'Invoice-2', 'InvoiceTypeCode', 'InvoiceLine'],
        ['<ubl:CreditNote', '</ubl:CreditNote>', 'CreditNote-2', 'CreditNoteTypeCode', 'CreditNoteLine'],
        VALID_UBL
    );
    $cn = str_replace('>380<', '>381<', $cn);
    $res = $validator->validateXml($cn, 'credit-note.xml');
    assertTrue($res->valid, 'Valid CreditNote should pass: ' . json_encode($res->toArray()));
});

// 6. Valid UN/CEFACT CII XRechnung 3.0.2 passes
runTest('06_valid_cii_xrechnung_3_0_passes', static function () use ($validator): void {
    $res = $validator->validateXml(VALID_CII, 'valid-cii.xml');
    assertTrue($res->valid, 'Valid CII should pass: ' . json_encode($res->toArray()));
    assertSame('UN/CEFACT CII', $res->syntax, 'syntax');
});

// 7. Valid § 19 UStG Kleinunternehmer Category E invoice passes
runTest('07_valid_ustg19_category_e_passes', static function () use ($validator): void {
    $res = $validator->validateXml(VALID_USTG19_CATEGORY_E_UBL, 'ustg19.xml');
    assertTrue($res->valid, 'Valid § 19 UStG Category E should pass: ' . json_encode($res->toArray()));
    assertSame('390.00', $res->totals['payable_reported'], 'payable 390.00');
});

// 8. Cheater-RED: § 19 UStG Category E violations (rate > 0, tax > 0, missing reason)
runTest('08_cheater_red_category_e_violations', static function () use ($validator): void {
    $bad = str_replace(
        [
            '<cbc:Percent>0.00</cbc:Percent>',
            '<cbc:TaxAmount currencyID="EUR">0.00</cbc:TaxAmount>',
            '<cbc:TaxExemptionReason>Kein Ausweis von Umsatzsteuer, da Kleinunternehmer gemaess § 19 UStG.</cbc:TaxExemptionReason>',
        ],
        [
            '<cbc:Percent>19.00</cbc:Percent>',
            '<cbc:TaxAmount currencyID="EUR">74.10</cbc:TaxAmount>',
            '',
        ],
        VALID_USTG19_CATEGORY_E_UBL
    );
    $res = $validator->validateXml($bad, 'bad-cat-e.xml');
    assertTrue(!$res->valid, 'Invalid Category E must fail');
    assertTrue($res->hasRule('BR-E-05'), 'BR-E-05 caught');
    assertTrue($res->hasRule('BR-E-09'), 'BR-E-09 caught');
    assertTrue($res->hasRule('BR-E-10'), 'BR-E-10 caught');
});

// 9. Cheater-RED: ZUGFeRD MINIMUM and BASIC WL rejected
runTest('09_cheater_red_zugferd_minimum_and_basicwl_rejected', static function () use ($validator): void {
    $min = str_replace(
        'urn:cen.eu:en16931:2017#compliant#urn:xeinkauf.de:kosit:xrechnung_3.0',
        'urn:factur-x.eu:1p0:minimum',
        VALID_CII
    );
    $resMin = $validator->validateXml($min, 'minimum.xml');
    assertTrue(!$resMin->valid, 'ZUGFeRD MINIMUM must be rejected');
    assertTrue($resMin->hasRule('ZUGFERD-MINIMUM-UNSUPPORTED'), 'MINIMUM rule triggered');

    $bwl = str_replace(
        'urn:cen.eu:en16931:2017#compliant#urn:xeinkauf.de:kosit:xrechnung_3.0',
        'urn:factur-x.eu:1p0:basicwl',
        VALID_CII
    );
    $resBwl = $validator->validateXml($bwl, 'basicwl.xml');
    assertTrue(!$resBwl->valid && $resBwl->hasRule('ZUGFERD-MINIMUM-UNSUPPORTED'), 'BASIC WL must be rejected');
});

// 10. Cheater-RED: XXE / DOCTYPE / ENTITY / xml-stylesheet / null byte blocked
runTest('10_cheater_red_xxe_dtd_entity_blocked', static function () use ($validator): void {
    $xxe = '<!DOCTYPE foo [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><Invoice><ID>&xxe;</ID></Invoice>';
    $res = $validator->validateXml($xxe, 'xxe.xml');
    assertTrue(!$res->valid && $res->hasRule('XML-XXE-GUARD'), 'XXE DTD blocked');

    $xsl = '<?xml version="1.0"?><?xml-stylesheet type="text/xsl" href="http://evil.invalid/x.xsl"?><Invoice/>';
    $res2 = $validator->validateXml($xsl, 'xsl.xml');
    assertTrue(!$res2->valid && $res2->hasRule('XML-XXE-GUARD'), 'xml-stylesheet blocked');

    $nullByte = VALID_UBL . "\0";
    $res3 = $validator->validateXml($nullByte, 'null.xml');
    assertTrue(!$res3->valid && $res3->hasRule('XML-XXE-GUARD'), 'null byte blocked');
});

// 11. Cheater-RED: Strict BR-DE-16 (PartyLegalEntity/CompanyID must NOT spoof PartyTaxScheme!)
runTest('11_cheater_red_br_de_16_strict_party_tax_scheme', static function () use ($validator): void {
    $spoof = str_replace(
        '<cac:PartyTaxScheme>
        <cbc:CompanyID>DE123456789</cbc:CompanyID>
        <cac:TaxScheme><cbc:ID>VAT</cbc:ID></cac:TaxScheme>
      </cac:PartyTaxScheme>',
        '',
        VALID_UBL
    );
    $spoof = str_replace(
        '<cbc:RegistrationName>Muster GmbH</cbc:RegistrationName>',
        '<cbc:RegistrationName>Muster GmbH</cbc:RegistrationName><cbc:CompanyID>HRB 12345</cbc:CompanyID>',
        $spoof
    );
    $res = $validator->validateXml($spoof, 'spoof-tax.xml');
    assertTrue(!$res->valid && $res->hasRule('BR-DE-16'), 'PartyLegalEntity CompanyID must NOT satisfy BR-DE-16');
});

// 12. Cheater-RED: BR-DE-15 missing BuyerReference & bad Leitweg-ID check digit
runTest('12_cheater_red_br_de_15_missing_and_bad_checksum', static function () use ($validator): void {
    $missing = str_replace('<cbc:BuyerReference>04011000-1234512345-06</cbc:BuyerReference>', '', VALID_UBL);
    $r1 = $validator->validateXml($missing, 'missing-bt10.xml');
    assertTrue(!$r1->valid && $r1->hasRule('BR-DE-15'), 'Missing BT-10 caught');

    $badChk = str_replace('04011000-1234512345-06', '04011000-1234512345-99', VALID_UBL);
    $r2 = $validator->validateXml($badChk, 'bad-lw.xml');
    assertTrue(!$r2->valid && $r2->hasRule('BR-DE-15-CHECKSUM'), 'Bad Leitweg-ID check digit caught');
});

// 13. Cheater-RED: BR-DE-1 missing PaymentMeans, SEPA missing IBAN, IBAN-MOD97
runTest('13_cheater_red_br_de_1_and_iban_mod97', static function () use ($validator): void {
    $noPm = preg_replace('#<cac:PaymentMeans>.*?</cac:PaymentMeans>#s', '', VALID_UBL);
    assertTrue(is_string($noPm), 'regex ok');
    $r1 = $validator->validateXml($noPm, 'no-pm.xml');
    assertTrue(!$r1->valid && $r1->hasRule('BR-DE-1'), 'Missing PaymentMeans caught');

    $badIban = str_replace('DE89370400440532013000', 'DE00370400440532013000', VALID_UBL);
    $r2 = $validator->validateXml($badIban, 'bad-iban.xml');
    assertTrue(!$r2->valid && $r2->hasRule('IBAN-MOD97'), 'Invalid IBAN Mod-97 caught');

    $sepaNoIban = str_replace('<cac:PayeeFinancialAccount><cbc:ID>DE89370400440532013000</cbc:ID></cac:PayeeFinancialAccount>', '', VALID_UBL);
    $r3 = $validator->validateXml($sepaNoIban, 'sepa-no-iban.xml');
    assertTrue(!$r3->valid && $r3->hasRule('BR-DE-1'), 'SEPA 58 without IBAN caught');
});

// 14. Cheater-RED: BR-DE-2 missing or incomplete seller contact
runTest('14_cheater_red_br_de_2_seller_contact', static function () use ($validator): void {
    $noEmail = str_replace('<cbc:ElectronicMail>billing@example.de</cbc:ElectronicMail>', '<cbc:ElectronicMail>not-an-email</cbc:ElectronicMail>', VALID_UBL);
    $r1 = $validator->validateXml($noEmail, 'bad-contact-email.xml');
    assertTrue(!$r1->valid && $r1->hasRule('BR-DE-2'), 'Invalid contact email caught by BR-DE-2');

    $noContact = preg_replace('#<cac:Contact>.*?</cac:Contact>#s', '', VALID_UBL);
    assertTrue(is_string($noContact), 'regex ok');
    $r2 = $validator->validateXml($noContact, 'no-contact.xml');
    assertTrue(!$r2->valid && $r2->hasRule('BR-DE-2'), 'Missing Contact group caught by BR-DE-2');
});

// 15. Cheater-RED: Exact 1-cent arithmetic errors (BR-CO-10, BR-CO-13, BR-CO-15, BR-CO-16)
runTest('15_cheater_red_exact_one_cent_math_br_co_10_13_15_16', static function () use ($validator): void {
    // BR-CO-10: BT-106 off by 0.01
    $c10 = str_replace('<cbc:LineExtensionAmount currencyID="EUR">100.00</cbc:LineExtensionAmount>' . "\n    <cbc:TaxExclusiveAmount", '<cbc:LineExtensionAmount currencyID="EUR">100.01</cbc:LineExtensionAmount>' . "\n    <cbc:TaxExclusiveAmount", VALID_UBL);
    assertTrue($validator->validateXml($c10)->hasRule('BR-CO-10'), 'BR-CO-10 1-cent diff caught');

    // BR-CO-13: BT-109 off by 0.01
    $c13 = str_replace('<cbc:TaxExclusiveAmount currencyID="EUR">100.00</cbc:TaxExclusiveAmount>', '<cbc:TaxExclusiveAmount currencyID="EUR">100.01</cbc:TaxExclusiveAmount>', VALID_UBL);
    assertTrue($validator->validateXml($c13)->hasRule('BR-CO-13'), 'BR-CO-13 1-cent diff caught');

    // BR-CO-15: BT-112 off by 0.01
    $c15 = str_replace('<cbc:TaxInclusiveAmount currencyID="EUR">119.00</cbc:TaxInclusiveAmount>', '<cbc:TaxInclusiveAmount currencyID="EUR">119.01</cbc:TaxInclusiveAmount>', VALID_UBL);
    assertTrue($validator->validateXml($c15)->hasRule('BR-CO-15'), 'BR-CO-15 1-cent diff caught');

    // BR-CO-16: BT-115 off by 0.01
    $c16 = str_replace('<cbc:PayableAmount currencyID="EUR">119.00</cbc:PayableAmount>', '<cbc:PayableAmount currencyID="EUR">119.01</cbc:PayableAmount>', VALID_UBL);
    assertTrue($validator->validateXml($c16)->hasRule('BR-CO-16'), 'BR-CO-16 1-cent diff caught');
});

// 16. Cheater-RED: BR-DE-17 invalid TypeCode & BR-03 invalid calendar date (Feb 30)
runTest('16_cheater_red_typecode_and_calendar_date', static function () use ($validator): void {
    $bad = str_replace(
        ['<cbc:InvoiceTypeCode>380</cbc:InvoiceTypeCode>', '<cbc:IssueDate>2027-01-02</cbc:IssueDate>'],
        ['<cbc:InvoiceTypeCode>999</cbc:InvoiceTypeCode>', '<cbc:IssueDate>2027-02-30</cbc:IssueDate>'],
        VALID_UBL
    );
    $res = $validator->validateXml($bad, 'bad-date-type.xml');
    assertTrue(!$res->valid, 'Bad TypeCode & Feb 30 must fail');
    assertTrue($res->hasRule('BR-DE-17'), 'BR-DE-17 caught');
    assertTrue($res->hasRule('BR-03'), 'BR-03 invalid calendar date caught');
});

// 17. Pure-PHP zlib FlateDecode ZUGFeRD 2.3 PDF/A-3 extraction (valid, broken, and plain non-ZUGFeRD PDF)
runTest('17_zugferd_flatedecode_pdf_extraction', static function () use ($validator): void {
    $compressed = gzcompress(VALID_CII);
    assertTrue(is_string($compressed), 'gzcompress succeeded');
    $pdfValid = "%PDF-1.7\n1 0 obj\n<< /Type /EmbeddedFile /Filter /FlateDecode >>\nstream\n{$compressed}\nendstream\nendobj\n%%EOF\n";

    $resOk = $validator->validatePdfBytes($pdfValid, 'zugferd-ok.pdf');
    assertTrue($resOk->valid, 'Valid FlateDecode ZUGFeRD PDF passes: ' . json_encode($resOk->toArray()));
    assertTrue(str_contains($resOk->syntax, 'ZUGFeRD/Factur-X PDF'), 'PDF syntax tagged');

    // Broken compressed PDF (wrong BT-115 by 1 cent)
    $brokenXml = str_replace('<ram:DuePayableAmount>238.00</ram:DuePayableAmount>', '<ram:DuePayableAmount>238.01</ram:DuePayableAmount>', VALID_CII);
    $pdfBroken = "%PDF-1.7\n1 0 obj\n<< /Filter /FlateDecode >>\nstream\n" . gzcompress($brokenXml) . "\nendstream\nendobj\n%%EOF\n";
    $resBroken = $validator->validatePdfBytes($pdfBroken, 'zugferd-broken.pdf');
    assertTrue(!$resBroken->valid && $resBroken->hasRule('BR-CO-16'), 'Broken FlateDecode PDF caught RED');

    // Plain PDF without embedded XML
    $plainPdf = "%PDF-1.7\n1 0 obj\n<< /Type /Page >>\nendobj\n%%EOF\n";
    $resMissing = $validator->validatePdfBytes($plainPdf, 'plain.pdf');
    assertTrue(!$resMissing->valid && $resMissing->hasRule('ZUGFERD-PDF-NO-XML'), 'Missing ZUGFeRD XML caught');
});

// 18. Pure-PHP uncompressed PDF/A-3 embedded XML extraction
runTest('18_zugferd_uncompressed_pdf_extraction', static function () use ($validator): void {
    $pdfPlainXml = "%PDF-1.7\n1 0 obj\n<< /Type /EmbeddedFile >>\nstream\n" . VALID_UBL . "\nendstream\nendobj\n%%EOF\n";
    $res = $validator->validatePdfBytes($pdfPlainXml, 'plain-xml.pdf');
    assertTrue($res->valid, 'Uncompressed embedded UBL PDF passes');
});

// 19. CLI bin/xrechnung-php-check end-to-end (text, json, sarif, junit, exit codes & error-only rescue hint)
runTest('19_cli_formats_exit_codes_and_error_only_hint', static function (): void {
    $tmpDir = sys_get_temp_dir() . '/xrphp_' . bin2hex(random_bytes(4));
    mkdir($tmpDir . '/sub', 0755, true);
    $okFile = $tmpDir . '/sub/ok.xml';
    file_put_contents($okFile, VALID_UBL);

    $bin = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../bin/xrechnung-php-check');

    // Valid run -> exit 0 and ZERO rescue hint emitted!
    $outOk = [];
    $codeOk = 0;
    exec("{$bin} -r " . escapeshellarg($tmpDir), $outOk, $codeOk);
    $textOk = implode("\n", $outOk);
    assertSame(0, $codeOk, 'CLI exit 0 on valid dir');
    assertTrue(!str_contains($textOk, 'fixpaket-48h'), 'No rescue hint emitted when invoice is valid');

    // Add invalid invoice -> exit 1 + tasteful error-only § 19 UStG hint
    $badFile = $tmpDir . '/sub/bad.xml';
    file_put_contents($badFile, str_replace('04011000-1234512345-06', '', VALID_UBL));

    $outFail = [];
    $codeFail = 0;
    exec("{$bin} -r --format text " . escapeshellarg($tmpDir), $outFail, $codeFail);
    $textFail = implode("\n", $outFail);
    assertSame(1, $codeFail, 'CLI exit 1 on invalid dir');
    assertTrue(str_contains($textFail, 'BR-DE-15'), 'Text output reports BR-DE-15');
    assertTrue(str_contains($textFail, 'https://liebreichsoftware.com/de/fixpaket-48h.html?paket=erechnung-fix-390&src=php-cli'), 'Error-only rescue URL emitted');
    assertTrue(str_contains($textFail, '390 € Endpreis gemäß § 19 UStG'), '§ 19 UStG Endpreis wording emitted');

    // JSON format
    $outJson = [];
    $codeJson = 0;
    exec("{$bin} -r --format json " . escapeshellarg($tmpDir), $outJson, $codeJson);
    assertSame(1, $codeJson, 'JSON exit 1');
    $decoded = json_decode(implode("\n", $outJson), true, 512, JSON_THROW_ON_ERROR);
    assertSame(true, $decoded['zero_egress'], 'JSON zero_egress=true');
    assertSame(2, $decoded['files_checked'], 'JSON checked 2 files');

    // SARIF 2.1.0 format
    $outSarif = [];
    $codeSarif = 0;
    exec("{$bin} -r --format sarif " . escapeshellarg($tmpDir), $outSarif, $codeSarif);
    assertSame(1, $codeSarif, 'SARIF exit 1');
    $sarif = json_decode(implode("\n", $outSarif), true, 512, JSON_THROW_ON_ERROR);
    assertSame('2.1.0', $sarif['version'], 'SARIF 2.1.0 version');
    assertTrue(count($sarif['runs'][0]['results']) >= 1, 'SARIF has failure result');

    // JUnit XML format
    $outJunit = [];
    $codeJunit = 0;
    exec("{$bin} -r --format junit " . escapeshellarg($tmpDir), $outJunit, $codeJunit);
    assertSame(1, $codeJunit, 'JUnit exit 1');
    $junitXml = implode("\n", $outJunit);
    $dom = new DOMDocument();
    assertTrue($dom->loadXML($junitXml), 'JUnit output is valid XML');
    assertTrue(str_contains($junitXml, 'tests="2" failures="1"'), 'JUnit counts 2 tests, 1 failure');

    unlink($okFile);
    unlink($badFile);
    rmdir($tmpDir . '/sub');
    rmdir($tmpDir);
});

// 20. Static Zero-Egress & § 19 UStG compliance self-audit across src/ and bin/
runTest('20_static_zero_egress_and_ustg19_hygiene', static function (): void {
    $srcFiles = glob(__DIR__ . '/../src/*.php') ?: [];
    $srcFiles[] = __DIR__ . '/../bin/xrechnung-php-check';
    assertTrue(count($srcFiles) >= 7, 'Found source files');

    $forbiddenNet = '/\b(?:curl_init|curl_exec|fsockopen|pfsockopen|stream_socket_client|socket_create)\s*\(/i';
    $forbiddenVat = '/(?:zzgl\.?\s*(?:gesetzl\.?\s*)?(?:USt|MwSt)|€\s*netto\b|\bplus\s+VAT\b|\bexcl\.?\s*VAT\b)/i';
    $forbiddenStnr = '/(?<![\/\w])\d{3}\s*\/\s*\d{4}\s*\/\s*\d{4}(?![\/\w])/';

    foreach ($srcFiles as $f) {
        $code = file_get_contents($f);
        assertTrue(is_string($code), "Readable {$f}");
        assertTrue(preg_match($forbiddenNet, $code) !== 1, "Zero network calls in {$f}");
        assertTrue(preg_match($forbiddenVat, $code) !== 1, "Zero § 19 UStG VAT contradictions in {$f}");
        assertTrue(preg_match($forbiddenStnr, $code) !== 1, "Zero German Steuernummer leaks in {$f}");
    }

    // Verify ReportFormatter rescue hint obeys § 19 UStG
    $hintDe = ReportFormatter::rescueHint('de');
    assertTrue(str_contains($hintDe, '§ 19 UStG'), 'DE hint cites § 19 UStG');
    assertTrue(preg_match($forbiddenVat, $hintDe) !== 1, 'DE hint has zero VAT contradictions');
});

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);

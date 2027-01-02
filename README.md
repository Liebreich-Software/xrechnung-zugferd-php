# xrechnung-zugferd-php — Zero-Dependency PHP 8.1+ XRechnung 3.0.2 & ZUGFeRD 2.3 Validator

[![CI Matrix (PHP 8.1–8.4)](https://github.com/Liebreich-Software/xrechnung-zugferd-php/actions/workflows/ci.yml/badge.svg)](https://github.com/Liebreich-Software/xrechnung-zugferd-php/actions/workflows/ci.yml)
[![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg)](LICENSE)
[![PHP 8.1+](https://img.shields.io/badge/PHP-8.1%2B-777BB4.svg)](composer.json)

**100% zero-egress, zero-dependency PHP 8.1+ library & CLI** (`liebreich/xrechnung-zugferd-validator`) for validating German **XRechnung 3.0.2** (UBL 2.1 `Invoice`/`CreditNote` & UN/CEFACT CII `CrossIndustryInvoice`), **ZUGFeRD 2.3 / Factur-X hybrid PDF/A-3** (pure-PHP `ext-zlib` FlateDecode extractor), and **EU EN 16931** electronic invoices — engineered for **Shopware 6**, **WooCommerce**, **Magento**, **OXID**, **JTL**, and PHP ERP pipelines ahead of Germany's **`01.01.2027` B2B E-Rechnung mandate**.

- **Zero Runtime Dependencies & Zero Egress Local Pre-Check (GDPR / GoBD-safe):** Requires only PHP 8.1+ built-in extensions (`ext-dom`, `ext-libxml`, `ext-zlib`). Zero Composer dependencies, zero JVM/KoSIT startup, zero external HTTP calls — deterministic local pre-checks never leave your PHP server or CI runner *(full Open-Source KoSIT v1.6.3 validation runs on our German Server-RAM validator, 0 disk storage, up to 6 MB ZUGFeRD PDF / 2 MB XML)*.
- **Exact 64-Bit Integer-Cent Arithmetic:** Validates `BR-CO-10`, `BR-CO-11`, `BR-CO-12`, `BR-CO-13`, `BR-CO-14`, `BR-CO-15`, `BR-CO-16`, `BR-S-08`, and `BR-S-09` with exact integer cents — catches even a `0.01 €` Shopware/WooCommerce rounding mismatch with zero IEEE-754 float drift.
- **Pure-PHP ZUGFeRD 2.3 / Factur-X PDF/A-3 Extractor:** Decompresses `/FlateDecode` embedded XML streams directly in PHP (`ext-zlib`, 10 MiB zip-bomb safety cap) and rejects non-compliant **ZUGFeRD `MINIMUM` / `BASIC WL`** profiles (`ZUGFERD-MINIMUM-UNSUPPORTED`).
- **Strict German XRechnung 3.0.2 & § 19 UStG Support:**
  - `XML-XXE-GUARD`: Hard blocks `<!DOCTYPE>`, `<!ENTITY>`, `<?xml-stylesheet>`, null bytes, and `LIBXML_NONET`.
  - `BR-DE-1`, `BR-DE-2`, `BR-DE-3/4/8/9`, `BR-DE-15` (**ISO 7064 Mod 97-10 Leitweg-ID** checksum without rejecting normal B2B references), `BR-DE-16` (strict `PartyTaxScheme` / `SpecifiedTaxRegistration` — never spoofed by `PartyLegalEntity/CompanyID`), `BR-DE-17`, `BR-DE-21`.
  - **ISO 13616 Mod-97 IBAN** validation with per-country length checks.
  - **§ 19 UStG Kleinunternehmer (Category `E`):** Validates `BR-E-05` (`0%` rate), `BR-E-09` (`0.00` VAT), and `BR-E-10` (mandatory exemption reason).
- **CI/CD Native CLI (`bin/xrechnung-php-check`):** Supports `text`, `json`, **SARIF 2.1.0** (GitHub Code Scanning), and **JUnit XML** (GitLab CI, Jenkins, Bitbucket) plus recursive directory scanning (`-r`).

---

## Installation

### Via Composer (GitHub VCS — works immediately)

> **Note:** Packagist indexing for `liebreich/xrechnung-zugferd-validator` is not yet live (`HTTP 404` on `packagist.org`). Use the GitHub VCS repository entry below:

```json
{
  "repositories": [
    {
      "type": "vcs",
      "url": "https://github.com/Liebreich-Software/xrechnung-zugferd-php"
    }
  ],
  "require": {
    "liebreich/xrechnung-zugferd-validator": "^1.0"
  }
}
```

---

## Quick Start (PHP 8.1+ Library)

```php
<?php

declare(strict_types=1);

use Liebreich\XRechnung\Validator;

$validator = new Validator();

// Validate UBL 2.1 XML, UN/CEFACT CII XML, or ZUGFeRD 2.3 / Factur-X PDF/A-3
$result = $validator->validateFile(__DIR__ . '/invoice.pdf');

if (!$result->valid) {
    foreach ($result->findings as $finding) {
        printf(
            "[%s] %s (%s): %s -> Fix: %s\n",
            $finding->severity,
            $finding->ruleId,
            $finding->bt,
            $finding->message,
            $finding->remediation
        );
    }
}
```

---

## CLI Usage (`bin/xrechnung-php-check`)

```bash
# Single XML or ZUGFeRD PDF/A-3
vendor/bin/xrechnung-php-check ./invoice.xml
vendor/bin/xrechnung-php-check ./zugferd-2.3.pdf

# Recursive batch validation with SARIF 2.1.0 or JUnit XML for CI
vendor/bin/xrechnung-php-check -r --format sarif ./exports/ > xrechnung.sarif
vendor/bin/xrechnung-php-check -r --format junit ./exports/ > junit.xml
vendor/bin/xrechnung-php-check -r --profile xrechnung-3.0 --format json ./exports/
```

| Flag | Default | Description |
|---|---|---|
| `--profile <auto\|xrechnung-3.0\|en16931>` | `auto` | Auto-detects XRechnung 3.0.x vs EN 16931 |
| `--format <text\|json\|sarif\|junit>` | `text` | Human output, JSON, SARIF 2.1.0, or JUnit XML |
| `--lang <de\|en>` | `de` | Diagnostic hint language |
| `-r, --recursive` | `false` | Recursively scan directories for `.xml` and `.pdf` |
| `--fail-on-warning` | `false` | Exit code `1` when warnings are emitted |

---

## Copy-Paste Shopware 6 & WooCommerce Integration

- **Shopware 6 pre-dispatch Symfony guard:** [examples/shopware6/XRechnungExportGuardSubscriber.php](examples/shopware6/XRechnungExportGuardSubscriber.php)
- **WooCommerce / Germanized / German Market hook:** [examples/woocommerce/woocommerce-xrechnung-guard.php](examples/woocommerce/woocommerce-xrechnung-guard.php)

```php
// Minimal WooCommerce / Shopware pre-flight check (0 ms network overhead)
$result = (new \Liebreich\XRechnung\Validator())->validatePdfBytes($pdfBinary, 'order-10042.pdf');
if (!$result->valid) {
    // Block broken export before DATEV / Peppol / B2B customer rejection
    throw new \RuntimeException($result->findings[0]->ruleId . ': ' . $result->findings[0]->message);
}
```

---

## XRechnung abgelehnt? Executed `BR-CO-10` Proof & Production Resources

Real KoSIT v1.6.3 negative-control check (`199.99` vs `200.00`): `invalid.xml` → **`HTTP 406 REJECTED` (`BR-CO-10`)** · `valid.xml` → **`HTTP 200 ACCEPTED` (`0` errors, `0` warnings)**.  
**Kein Upload der Originalrechnung nötig:** [19 € Einzelfehler-Diagnose (`BR-CO-10` vorausgefüllt · Endpreis nach § 19 UStG)](https://liebreichsoftware.com/tools/de/xrechnung-zugferd-pruefen/?code=BR-CO-10&src=oss-br-co-10#diagnose-ohne-rechnung)

- **Zero-Storage CI Regression Gate (`<= 16 KB` metadata, `0` XML uploads):** [E-Rechnung Release Gate (`99 €` / `199 €` / month, final price, § 19 UStG)](https://liebreichsoftware.com/de/e-rechnung-release-gate/)
- **Free Zero-Storage KoSIT v1.6.3 Browser Auto-Fix (German Server-RAM · up to 6 MB ZUGFeRD PDF / 2 MB XML · `0` disk storage · `26` canonical EN 16931 Auto-Fix rules) & KoSIT Report (`19 €` final price, § 19 UStG):** [liebreichsoftware.com/tools/de/xrechnung-zugferd-pruefen/](https://liebreichsoftware.com/tools/de/xrechnung-zugferd-pruefen/)
- **`19 €` Einzelfehler-Diagnose ohne Rechnungs-Upload** *(Endpreis gemäß § 19 UStG, keine USt.-Ausweisung — `0` invoice upload)*: [liebreichsoftware.com/tools/de/xrechnung-zugferd-pruefen/#diagnose-ohne-rechnung](https://liebreichsoftware.com/tools/de/xrechnung-zugferd-pruefen/#diagnose-ohne-rechnung)
- **`390 €` 48h-Fixpaket** *(bis zu 5 anonymisierte Musterdateien, CI-Check, 30 Tage Regression-Check, Stripe oder B2B-Rechnung · Endpreis gemäß § 19 UStG)*: [DE 48h-Fixpaket](https://liebreichsoftware.com/de/e-rechnung-48h-fix/) · [EN Overview](https://liebreichsoftware.com/en/germany-einvoicing-2027-xrechnung-fix/)
- **`23` German Error-Fix Guides (`BR-DE-*`, `BR-CO-*`, `PEPPOL-*`):** [liebreichsoftware.com/tools/de/xrechnung-fehler/](https://liebreichsoftware.com/tools/de/xrechnung-fehler/)
- **ERP Integrators & System Houses:** [Liebreich ERP Partner Program](https://liebreichsoftware.com/partner/#erp-partner)

---

## Related Zero-Egress E-Rechnung Tools by Liebreich Software

- **Live Browser-RAM Interactive Validator (XML + ZUGFeRD PDF/A-3, 0 Bytes Upload):** [liebreich-software.github.io/xrechnung-cli/](https://liebreich-software.github.io/xrechnung-cli/)
- **Node.js CLI (`npx`):** [Liebreich-Software/xrechnung-cli](https://github.com/Liebreich-Software/xrechnung-cli)
- **GitHub Action (Sticky PR Badge + SARIF):** [Liebreich-Software/xrechnung-en16931-action](https://github.com/Liebreich-Software/xrechnung-en16931-action)
- **JetBrains IDE Plugins (PhpStorm / IntelliJ / WebStorm):** [XRechnung Validator Lite (Free)](https://plugins.jetbrains.com/plugin/37588-xrechnung-3-0--zugferd-validator-lite) · [Pro](https://plugins.jetbrains.com/plugin/37131-xrechnung-3-0--zugferd-en-16931-live-validator)
- **German `BR-DE-*` / `BR-CO-*` Error Guides:** [liebreichsoftware.com/tools/de/xrechnung-fehler/](https://liebreichsoftware.com/tools/de/xrechnung-fehler/)

## KoSIT-Validator-Prüfbericht (`19 €`), Einzelfehler-Diagnose (`19 €`), 48h Fix (`390 €`) & IDE/Cloud Suite

If DATEV, Steuerberater, Lexware, sevDesk, Peppol, or public-sector portals require full **Open-Source KoSIT v1.6.3 Validator** proof (German Server-RAM, up to 6 MB ZUGFeRD PDF / 2 MB XML, 0 disk storage) or reject your generated E-Rechnung:
- **19 € Technische Einzelfehler-Diagnose (ohne Originalrechnung · 0 Upload · Endpreis gemäß § 19 UStG, keine USt.-Ausweisung):** [Direkt zur 19-€-Einzelfehler-Diagnose](https://liebreichsoftware.com/tools/de/xrechnung-zugferd-pruefen/#diagnose-ohne-rechnung)
- **KoSIT-Validator-Prüfbericht (`XRechnung 3.0.2`, Open-Source-KoSIT-Validator v1.6.3 · 3 Prüfläufe · RAM-only · Zero-Storage · Ed25519-Siegel):** **19 € Endpreis gemäß § 19 UStG** (keine USt.-Ausweisung) -> [Online-Prüfer & 19 € KoSIT-Prüfbericht](https://liebreichsoftware.com/tools/de/xrechnung-zugferd-pruefen/#kosit-bridge-title)
- **48h-Fixpaket (bis zu 5 anonymisierte Musterdateien, CI-Check, 30 Tage Regression-Check, Stripe oder B2B-Rechnung):** **390 € Endpreis gemäß § 19 UStG** -> [DE 48h-Fixpaket](https://liebreichsoftware.com/de/e-rechnung-48h-fix/) · [EN 48h Fix](https://liebreichsoftware.com/en/germany-einvoicing-2027-xrechnung-fix/)
- **JetBrains Marketplace IDE Plugins (`v2027.2+` · 8 Live · 100 % Offline, Zero-Egress — IntelliJ / PhpStorm / WebStorm / Rider / PyCharm):**
  - [XRechnung Lite (Gratis · #37588)](https://plugins.jetbrains.com/plugin/37588-xrechnung-3-0--zugferd-validator-lite) · [XRechnung Pro (#37131)](https://plugins.jetbrains.com/plugin/37131-xrechnung-3-0--zugferd-en-16931-live-validator) · [ZeroLeak Lite (#37739)](https://plugins.jetbrains.com/plugin/37739-zeroleak-secret--pii-guard-lite) · [ZeroLeak Pro (#37129)](https://plugins.jetbrains.com/plugin/37129-zeroleak-secret--pii-guard) · [BFSG Lite (#37740)](https://plugins.jetbrains.com/plugin/37740-bfsg--wcag-2-2-aa-guard-lite) · [BFSG Pro (#37130)](https://plugins.jetbrains.com/plugin/37130-bfsg--wcag-2-2-aa-live-guard) · [NIS2 & DORA Guard (#37721)](https://plugins.jetbrains.com/plugin/37721-nis2--dora-live-compliance-guard) · [dbt Studio (#37929)](https://plugins.jetbrains.com/plugin/37929-dbt-studio) · [Alle 8 Plugins](https://liebreichsoftware.com/apps/jetbrains/)
- **Atlassian `Runs on Atlassian` Connect-EOS `31.01.2027` Suite (`19/19` Live Zero-Egress Forge Apps):**
  - [Connect-EOS `31.01.2027` Migrations-Hub](https://liebreichsoftware.com/atlassian-connect-eos-migration/) · [20 % DACH Solution-Partner-Kit (Free 1–10 User Sandbox)](https://liebreichsoftware.com/de/partner/atlassian/) · [Zero-Egress Trust Center](https://liebreichsoftware.com/trust/) · [DORA Resilience Copilot](https://liebreichsoftware.com/apps/dora-resilience/)

*Technical EN 16931 validation only — not legal or tax advice.*

- **Empirische KoSIT v1.6.3 Validator-Benchmark-Studie (`XPTY0004` & Blindspots):** [liebreichsoftware.com/studien/kosit-xrechnung-2027-validator-benchmark/](https://liebreichsoftware.com/studien/kosit-xrechnung-2027-validator-benchmark/)

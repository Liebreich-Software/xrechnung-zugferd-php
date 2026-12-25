<?php

declare(strict_types=1);

/**
 * Copy-paste WooCommerce (Germanized / German Market / WP Overnight PDF Invoices)
 * zero-egress XRechnung 3.0.2 & ZUGFeRD 2.3 pre-flight validator hook.
 *
 * Install via Composer in your theme or mu-plugin:
 *   composer require liebreich/xrechnung-zugferd-validator
 *
 * Then drop this snippet into wp-content/mu-plugins/xrechnung-guard.php.
 */

use Liebreich\XRechnung\Validator;

if (!function_exists('liebreich_wc_validate_einvoice_file')) {
    /**
     * Validate a generated WooCommerce XRechnung XML or ZUGFeRD PDF/A-3 file locally.
     *
     * @return array{valid: bool, errors: int, messages: list<string>}
     */
    function liebreich_wc_validate_einvoice_file(string $filePath, string $profile = 'auto'): array
    {
        $validator = new Validator();
        $result = $validator->validateFile($filePath, $profile);

        $messages = [];
        foreach ($result->findings as $finding) {
            $messages[] = sprintf('[%s] %s (%s): %s', $finding->severity, $finding->ruleId, $finding->bt, $finding->message);
        }

        if (!$result->valid && function_exists('wc_get_logger')) {
            wc_get_logger()->error(
                sprintf('WooCommerce E-Rechnung invalid (%s): %s', basename($filePath), implode(' | ', $messages)),
                ['source' => 'xrechnung-zugferd-validator']
            );
        }

        return [
            'valid' => $result->valid,
            'errors' => $result->errorCount,
            'messages' => $messages,
        ];
    }
}

// Example hook for WordPress / WooCommerce Germanized or custom invoice export pipelines:
if (function_exists('add_action')) {
    add_action(
        'woocommerce_gzdp_invoice_rendered_pdf',
        static function (string $pdfPath, int $orderId): void {
            $check = liebreich_wc_validate_einvoice_file($pdfPath, 'auto');
            if (!$check['valid'] && function_exists('wc_get_order')) {
                $order = wc_get_order($orderId);
                if ($order !== false && method_exists($order, 'add_order_note')) {
                    $order->add_order_note(
                        'EN 16931 / ZUGFeRD pre-flight check FAILED: ' . implode(' ; ', $check['messages'])
                    );
                }
            }
        },
        10,
        2
    );
}

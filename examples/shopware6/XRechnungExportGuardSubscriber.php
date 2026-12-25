<?php

declare(strict_types=1);

namespace App\Subscriber;

use Liebreich\XRechnung\Validator;
use Psr\Log\LoggerInterface;

/**
 * Copy-paste Shopware 6 pre-dispatch XRechnung 3.0.2 / ZUGFeRD 2.3 export guard.
 *
 * Register as a Symfony service in custom/plugins/YourPlugin/src/Resources/config/services.xml
 * and call validateExport() right after your Shopware invoice XML or ZUGFeRD PDF/A-3 is rendered,
 * before emailing the invoice to B2B/B2G customers or uploading it to DATEV / Peppol.
 *
 * 100% zero-egress: runs strictly inside PHP memory without external API calls.
 */
final class XRechnungExportGuardSubscriber
{
    public function __construct(
        private readonly Validator $validator,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Validate a generated Shopware 6 invoice XML or ZUGFeRD PDF binary buffer.
     *
     * @throws \RuntimeException When EN 16931 / XRechnung 3.0.2 compliance fails.
     */
    public function assertCompliantBeforeDispatch(
        string $binaryPayload,
        string $orderNumber,
        bool $isPdf = false,
        string $profile = 'auto',
    ): void {
        $label = sprintf('shopware-order-%s.%s', $orderNumber, $isPdf ? 'pdf' : 'xml');
        $result = $isPdf
            ? $this->validator->validatePdfBytes($binaryPayload, $label, $profile)
            : $this->validator->validateXml($binaryPayload, $label, $profile);

        if ($result->valid) {
            return;
        }

        $rules = array_map(
            static fn ($f): string => sprintf('%s (%s): %s', $f->ruleId, $f->bt, $f->message),
            $result->findings
        );

        $this->logger->error('Shopware E-Rechnung export rejected by EN 16931 pre-flight gate', [
            'orderNumber' => $orderNumber,
            'syntax' => $result->syntax,
            'profile' => $result->profile,
            'errors' => $result->errorCount,
            'rules' => $rules,
        ]);

        throw new \RuntimeException(
            sprintf(
                'Order %s failed EN 16931 validation (%d errors): %s',
                $orderNumber,
                $result->errorCount,
                implode('; ', $rules)
            )
        );
    }
}

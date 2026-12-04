<?php

declare(strict_types=1);

namespace App\Service;

use Dompdf\Dompdf;
use Dompdf\Options;

final class OperationNotificationPdf
{
    /** @param list<string> $lines */
    public function render(string $title, array $lines): string
    {
        $escape = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $content = '';
        foreach ($lines as $line) {
            $content .= '<p>' . nl2br($escape($line)) . '</p>';
        }

        $options = new Options(['isRemoteEnabled' => false, 'isPhpEnabled' => false]);
        $pdf = new Dompdf($options);
        $pdf->setPaper('A4');
        $logo = base64_encode(file_get_contents(__DIR__ . '/../../assets/office-management-logo.png'));
        $pdf->loadHtml('<!doctype html><html lang="fr"><meta charset="utf-8"><style>
            @page { margin: 48pt; }
            body { margin: 0; font-family: "DejaVu Sans", sans-serif; font-size: 10.5pt; color: #243249; }
            header { border-bottom: 2pt solid #0a0a0a; padding-bottom: 13pt; margin-bottom: 17pt; }
            .brand { display: block; width: 165pt; }
            h1 { font-size: 19pt; line-height: 1.2; margin: 12pt 0 0; }
            p { margin: 0 0 6pt; line-height: 1.4; overflow-wrap: anywhere; word-wrap: break-word; }
            p:last-child { margin-bottom: 0; }
            </style><body><header><img class="brand" src="data:image/png;base64,' . $logo . '" alt="Office Management"><h1>'
            . $escape($title) . '</h1></header>' . $content . '</body></html>', 'UTF-8');
        $pdf->render();
        $canvas = $pdf->getCanvas();
        $canvas->page_text(48, 803, 'OMtek  |  Page {PAGE_NUM} / {PAGE_COUNT}', $pdf->getFontMetrics()->getFont('DejaVu Sans'), 8, [0.30, 0.36, 0.45]);

        return $pdf->output();
    }
}

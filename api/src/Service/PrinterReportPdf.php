<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Imprimante;
use App\Entity\RapportImprimante;
use App\Entity\Site;
use Dompdf\Dompdf;
use Dompdf\Options;

final class PrinterReportPdf
{
    public function render(Site $site, Imprimante $printer, ?RapportImprimante $report): string
    {
        $scan = $report?->getLastScanDate() ?? $report?->getDateScan();
        $details = [
            'Site' => $site->getNom(),
            'Modèle' => $printer->getModeleNom(),
            'N° de série' => $printer->getNumeroSerie(),
            'Date du relevé' => $scan?->format('d/m/Y H:i'),
        ];
        $counters = [
            // Les relevés importés ne ventilent pas les pages par mode copie ou impression.
            'Copie - couleur' => null,
            'Copie - noir et blanc' => null,
            'Impression - couleur' => null,
            'Impression - noir et blanc' => null,
            'Total couleur' => $report?->getColorLifeCount(),
            'Total noir et blanc' => $report?->getMonoLifeCount(),
        ];

        $logo = base64_encode(file_get_contents(__DIR__ . '/../../assets/office-management-logo.png'));
        $content = '<header><img src="data:image/png;base64,' . $logo . '" alt="Office Management">'
            . '<h1>Compteurs de pages</h1></header>';
        $content .= '<table class="details"><tbody>' . $this->rows($details) . '</tbody></table>';
        if ($report === null) {
            $content .= '<p>Aucun relevé disponible pour cette imprimante sur ce site.</p>';
        }
        $content .= '<table class="counters"><thead><tr><th>Compteur</th><th>Pages</th></tr></thead><tbody>'
            . $this->rows($counters) . '</tbody></table>';
        $content .= '<footer>Source : OMtek</footer>';

        $pdf = new Dompdf(new Options(['isRemoteEnabled' => false, 'isPhpEnabled' => false]));
        $pdf->setPaper('A4');
        $pdf->loadHtml(<<<HTML
            <!doctype html>
            <html lang="fr"><head><meta charset="utf-8"><title>Compteurs de pages - OMtek</title>
            <style>
                @page { margin: 45pt 52pt; }
                body { font-family: "DejaVu Sans", sans-serif; font-size: 11pt; color: #202124; }
                header img { width: 155pt; height: auto; }
                h1 { margin: 18pt 0; padding: 9pt 0; border-top: 2pt solid; border-bottom: 2pt solid; text-align: center; font-size: 20pt; }
                table { border-collapse: collapse; width: 100%; table-layout: fixed; }
                th, td { text-align: left; word-wrap: break-word; }
                .details { margin-bottom: 20pt; }
                .details th { width: 27%; padding-right: 8pt; }
                .details td { padding: 3pt 0; }
                .counters th, .counters td { border: 0.75pt solid #414348; padding: 8pt 10pt; }
                .counters th:first-child { width: 63%; }
                .counters th:last-child, .counters td { text-align: right; }
                .counters thead, .counters tbody tr:nth-child(n+5) { background: #f1f2f4; font-weight: bold; }
                footer { margin-top: 18pt; color: #45484e; font-size: 9pt; }
            </style></head><body>{$content}</body></html>
            HTML, 'UTF-8');
        $pdf->render();

        return $pdf->output();
    }

    /** @param array<string, ?string> $values */
    private function rows(array $values): string
    {
        $html = '';
        foreach ($values as $label => $value) {
            $label = htmlspecialchars($label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $value = trim($value ?? '');
            $value = $value === '' ? 'Non renseigné' : htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $html .= '<tr><th scope="row">' . $label . '</th><td>' . $value . '</td></tr>';
        }

        return $html;
    }
}

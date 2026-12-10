<?php

namespace App\Service;

use Dompdf\Dompdf;
use Dompdf\Options;
use Twig\Environment;

class DocumentRegisterPdf
{
    public function __construct(private readonly Environment $twig)
    {
    }

    /**
     * @param list<array{sheet: \App\Entity\OfficeDocumentSheet, records: list<\App\Entity\OfficeDocumentRecord>, columns: list<\App\Entity\OfficeDocumentColumn>}> $groups one entry per register tab
     * @param bool $single true when exporting one register (its name becomes the document heading)
     */
    public function render(array $groups, bool $single = true): string
    {
        $options = new Options();
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $pdf = new Dompdf($options);
        $pdf->loadHtml($this->twig->render('staff/document_records/print.html.twig', ['groups' => $groups, 'pdf' => true, 'single' => $single]), 'UTF-8');
        $pdf->setPaper('A4', 'landscape');
        $pdf->render();

        return $pdf->output();
    }
}

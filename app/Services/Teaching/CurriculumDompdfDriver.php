<?php

namespace App\Services\Teaching;

use Dompdf\Canvas;
use Dompdf\Dompdf;
use Dompdf\FontMetrics;
use Spatie\LaravelPdf\Drivers\DomPdfDriver;
use Spatie\LaravelPdf\PdfOptions;

class CurriculumDompdfDriver extends DomPdfDriver
{
    private const POINTS_PER_MILLIMETRE = 72 / 25.4;

    private const RIGHT_MARGIN_MILLIMETRES = 9.0;

    private const TEXT_TOP_FROM_BOTTOM_MILLIMETRES = 8.0;

    private const FONT_SIZE = 8.0;

    public function generatePdf(
        string $html,
        ?string $headerHtml,
        ?string $footerHtml,
        PdfOptions $options,
    ): string {
        $dompdf = $this->buildDompdf($html, $headerHtml, $footerHtml, $options);
        $dompdf->render();

        $this->addPageNumbers($dompdf);

        return $dompdf->output();
    }

    private function addPageNumbers(Dompdf $dompdf): void
    {
        $dompdf->getCanvas()->page_script(function (
            int $pageNumber,
            int $pageCount,
            Canvas $canvas,
            FontMetrics $fontMetrics,
        ): void {
            $font = $fontMetrics->getFont('DejaVu Sans');

            if ($font === null) {
                return;
            }

            $label = "Seite: {$pageNumber}/{$pageCount}";
            $right = $canvas->get_width() - $this->millimetresToPoints(self::RIGHT_MARGIN_MILLIMETRES);
            $textTop = $canvas->get_height() - $this->millimetresToPoints(self::TEXT_TOP_FROM_BOTTOM_MILLIMETRES);

            $canvas->text(
                $right - $fontMetrics->getTextWidth($label, $font, self::FONT_SIZE),
                $textTop,
                $label,
                $font,
                self::FONT_SIZE,
                [0.39, 0.45, 0.55],
            );
        });
    }

    private function millimetresToPoints(float $millimetres): float
    {
        return $millimetres * self::POINTS_PER_MILLIMETRE;
    }
}

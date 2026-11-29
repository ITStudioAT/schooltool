<?php

namespace App\Services;

use App\Models\NetworkTest;
use Barryvdh\DomPDF\Facade\Pdf;
use Brick\Math\BigDecimal;
use Dompdf\Adapter\CPDF;
use Dompdf\FontMetrics;
use RuntimeException;

class NetworkTestAssessmentPdf
{
    public const FILENAME = 'Beurteilung.pdf';

    private const AssessmentNotice = ' Die Vorlage wurde mit KI erstellt und geprüft. Ausgabe ohne Einzelprüfung.';

    public function render(NetworkTest $test): string
    {
        $steps = json_decode(file_get_contents(
            resource_path('js/pages/admin/teachingTools/networkRoomPlanTaskSteps.json')
        ), true, flags: JSON_THROW_ON_ERROR);
        $max = $this->decimal($test->points['build']);
        $criteria = array_map(fn (array $step): array => [
            'title' => $step['title'],
            'weight' => $step['weight'],
            'points' => $this->display($max->multipliedBy($step['weight'])->withPointMovedLeft(2)),
        ], $steps);
        $textAreas = [];
        foreach (['device' => 'Fragen zu Geräten', 'additional' => 'Weitere Fragen'] as $key => $label) {
            $count = $test->question_counts[$key] ?? 0;
            if ($count > 0) {
                $textAreas[] = ['label' => $label, 'count' => $count,
                    'points' => $this->display($this->decimal($test->points[$key]))];
            }
        }

        $created = $test->created_at->toImmutable();
        $html = view('pdfs.networkTestAssessment', [
            'testTitle' => $test->title,
            'stand' => $created->setTimezone('Europe/Vienna')->format('d.m.Y, H:i'),
            'practicalMaximum' => $this->display($max),
            'criteria' => $criteria,
            'textAreas' => $textAreas,
        ])->render();

        return $this->renderHtml($test, $html, self::AssessmentNotice);
    }

    public function renderDocument(NetworkTest $test, array $document): string
    {
        $html = view('pdfs.networkTestDocument', $document + [
            'testTitle' => $test->title,
            'duration' => $test->duration_minutes,
        ])->render();

        return $this->renderHtml($test, $html,
            ' Die PDF-Vorlage wurde mit KI erstellt und geprüft. Ausgabe ohne Einzelprüfung.');
    }

    private function renderHtml(NetworkTest $test, string $html, string $aiNotice): string
    {
        $date = 'D:'.$test->created_at->toImmutable()->utc()->format('YmdHis').'Z';
        $pdf = Pdf::loadHTML($html)->setPaper('a4')->setOption('isRemoteEnabled', false);
        $pdf->render();
        $canvas = $pdf->getDomPDF()->getCanvas();
        if (! $canvas instanceof CPDF) {
            throw new RuntimeException('Das PDF konnte nicht mit dem Schooltool-PDF-Renderer erzeugt werden.');
        }
        $this->addFooter($canvas, $aiNotice);

        // Keep retries byte-stable even if the first PDF upload reached Dropbox without a response.
        $canvas->get_cpdf()->fileIdentifier = substr(hash('sha256', $html), 0, 32);
        $pdf->addInfo(['CreationDate' => $date, 'ModDate' => $date]);

        return $pdf->output();
    }

    private function addFooter(CPDF $canvas, string $aiNotice): void
    {
        $canvas->page_script(function (int $page, int $total, CPDF $canvas, FontMetrics $fonts) use ($aiNotice): void {
            $left = 30 * 72 / 25.4;
            $right = $canvas->get_width() - 38;
            $bottom = $canvas->get_height();
            $ink = [41 / 255, 53 / 255, 68 / 255];
            $petrol = [0, 107 / 255, 120 / 255];
            $normal = $fonts->getFont('DejaVu Sans');
            $bold = $fonts->getFont('DejaVu Sans', 'bold');

            if ($page === $total) {
                $aiLabel = 'KI-Hinweis:';
                $canvas->text($left, $bottom - 92, $aiLabel, $bold, 8.76, $ink);
                $canvas->text($left + $fonts->getTextWidth($aiLabel, $bold, 8.76), $bottom - 92, $aiNotice, $normal, 8.76, $ink);

                $licenseLabel = 'Lizenz:';
                $canvas->text($left, $bottom - 76, $licenseLabel, $bold, 9, $ink);
                $canvas->text($left + $fonts->getTextWidth($licenseLabel, $bold, 9), $bottom - 76,
                    ' Dieses Dokument steht unter der Lizenz', $normal, 9, $ink);
                $license = 'Creative Commons Namensnennung – Nicht kommerziell 4.0 International (CC BY-NC 4.0)';
                $width = $fonts->getTextWidth($license, $normal, 9);
                $canvas->text($left, $bottom - 64, $license, $normal, 9, $petrol);
                $canvas->add_link('https://creativecommons.org/licenses/by-nc/4.0/', $left, $bottom - 64, $width, 11);
                $canvas->line($left, $bottom - 54, $left + $width, $bottom - 54, $petrol, 0.4);
                $canvas->text($left, $bottom - 52, 'Verlinkte Fremdinhalte unterliegen ihren jeweiligen Nutzungsbedingungen.', $normal, 9, $ink);
            }

            $canvas->line($left, $bottom - 38, $right, $bottom - 38, $petrol, 0.5);
            $canvas->text($left, $bottom - 32, 'SchoolTool · Netzwerktest', $normal, 8, $ink);
            $pageLabel = "Seite $page";
            $canvas->text($right - $fonts->getTextWidth($pageLabel, $normal, 8), $bottom - 32, $pageLabel, $normal, 8, $ink);
        });
    }

    private function decimal(int|float|string $number): BigDecimal
    {
        return BigDecimal::of(is_float($number) ? json_encode($number, JSON_THROW_ON_ERROR) : $number);
    }

    private function display(BigDecimal $points): string
    {
        $points = $points->strippedOfTrailingZeros();
        $decimal = $points->toString();
        if (strlen($decimal) <= 24) {
            return str_replace('.', ',', $decimal);
        }

        $digits = $points->getUnscaledValue()->toString();
        $exponent = strlen($digits) - $points->getScale() - 1;

        return $digits[0].(strlen($digits) > 1 ? ','.substr($digits, 1) : '').'e'.$exponent;
    }
}

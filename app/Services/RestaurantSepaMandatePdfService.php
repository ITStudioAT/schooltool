<?php

namespace App\Services;

use App\Models\RestaurantSepaMandate;
use App\Models\School;
use App\Support\SafeHtml;
use Barryvdh\DomPDF\Facade\Pdf as DomPdf;
use Barryvdh\DomPDF\PDF;
use Illuminate\Support\Str;

class RestaurantSepaMandatePdfService
{
    public const PRIVATE_HEADERS = [
        'Cache-Control' => 'private, no-store, max-age=0',
        'Referrer-Policy' => 'no-referrer',
        'X-Content-Type-Options' => 'nosniff',
    ];

    public const PREVIEW_SECONDS = 90;

    public function createPdfContent(RestaurantSepaMandate $mandate): string
    {
        $mandate->loadMissing(['user.selectedSchool']);

        return $this->pdf($this->viewData($mandate))->output();
    }

    public function previewHtml(RestaurantSepaMandate $mandate): string
    {
        $mandate->loadMissing(['user.selectedSchool']);

        return $this->browserPreview($this->viewData($mandate));
    }

    /**
     * @param  array{sepa_payee?: string, sepa_mandate_text?: string}  $settings
     */
    public function createPreviewPdf(School $school, array $settings): string
    {
        return $this->pdf([
            'title' => 'SEPA-Lastschriftmandat',
            'school_name' => (string) ($school->long_name ?: $school->short_name ?: ''),
            'email' => 'vorschau@example.test',
            'account_holder_name' => 'Max Mustermann',
            'address_line' => 'Musterstraße 1',
            'postal_code' => '5020',
            'city' => 'Salzburg',
            'country' => 'Österreich',
            'signature_location' => 'Salzburg',
            'iban' => 'AT611904300234573201',
            'bic' => 'BKAUATWW',
            'child_entries' => [
                [
                    'name' => 'Maria Mustermann',
                    'schoolclass' => '1A',
                ],
            ],
            'sepa_payee' => app(SafeHtml::class)->sanitize($settings['sepa_payee'] ?? ''),
            'sepa_mandate_text' => app(SafeHtml::class)->sanitize($settings['sepa_mandate_text'] ?? ''),
            'confirmed_at_label' => now()->format('d.m.Y'),
            'signature_uuid' => 'VORSCHAU',
            'flow_uuid' => 'VORSCHAU',
        ])->output();
    }

    /**
     * @return array<string, mixed>
     */
    private function viewData(RestaurantSepaMandate $mandate): array
    {
        $user = $mandate->user;
        $school = $user?->selectedSchool;
        $children = collect($mandate->child_entries ?: [])
            ->map(function (array $entry): array {
                return [
                    'name' => trim((string) ($entry['name'] ?? '')),
                    'schoolclass' => trim((string) ($entry['schoolclass'] ?? '')),
                ];
            })
            ->filter(fn (array $entry): bool => $entry['name'] !== '' || $entry['schoolclass'] !== '')
            ->values()
            ->all();

        return [
            'title' => 'SEPA-Lastschriftmandat',
            'school_name' => (string) ($school?->long_name ?: $school?->short_name ?: ''),
            'email' => trim((string) ($user?->email ?? '')),
            'account_holder_name' => trim((string) ($mandate->account_holder_name ?? '')),
            'address_line' => trim((string) ($mandate->address_line ?? '')),
            'postal_code' => trim((string) ($mandate->postal_code ?? '')),
            'city' => trim((string) ($mandate->city ?? '')),
            'country' => trim((string) ($mandate->country ?? 'Österreich')) ?: 'Österreich',
            'signature_location' => trim((string) ($mandate->city ?? '')),
            'iban' => trim((string) ($mandate->iban ?? '')),
            'bic' => trim((string) ($mandate->bic ?? '')),
            'child_entries' => $children,
            'sepa_payee' => app(SafeHtml::class)->sanitize($mandate->sepa_payee_snapshot),
            'sepa_mandate_text' => app(SafeHtml::class)->sanitize($mandate->sepa_mandate_text_snapshot),
            'confirmed_at_label' => $mandate->confirmed_at?->format('d.m.Y') ?? $mandate->accepted_at?->format('d.m.Y') ?? '',
            'signature_uuid' => $mandate->flow_uuid,
            'flow_uuid' => $mandate->flow_uuid,
        ];
    }

    /**
     * @param  array<string, mixed>  $mandate
     */
    private function pdf(array $mandate): PDF
    {
        return DomPdf::loadView('pdfs.restaurantSepaMandate', [
            'mandate' => $mandate,
        ])
            ->setPaper('a4', 'portrait');
    }

    private function browserPreview(array $mandate): string
    {
        foreach (['sepa_payee', 'sepa_mandate_text'] as $field) {
            $mandate[$field] = strip_tags($mandate[$field], '<p><br><ul><ol><li><b><strong><i><em><u><blockquote><div><span>');
        }

        return view('pdfs.restaurantSepaMandate', ['mandate' => $mandate, 'browserPreview' => true])->render();
    }

    public function filename(RestaurantSepaMandate $mandate): string
    {
        return Str::slug('sepa_lastschriftmandat', '_').'_'.Str::slug((string) $mandate->flow_uuid, '_').'.pdf';
    }
}

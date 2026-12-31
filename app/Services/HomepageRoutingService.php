<?php

namespace App\Services;

use App\Models\Licence;
use App\Models\School;

class HomepageRoutingService
{
    public function checkRoute(?string $schoolShort, ?string $legacyToolKey, ?int $licenceId = null): array
    {
        if (! $schoolShort) {
            return ['status' => 'ok', 'redirect' => '/homepage'];
        }

        $school = School::query()->where('short_name', $schoolShort)->first();
        if (! $school) {
            return ['status' => 'error', 'msg' => 'Die Schule konnte nicht gefunden werden.'];
        }

        $redirect = '/homepage/?school='.rawurlencode($schoolShort);
        if ($licenceId === null && ! $legacyToolKey) {
            return ['status' => 'ok', 'redirect' => $redirect];
        }

        $licenceService = app(LicenceService::class);
        $licence = $licenceId === null
            ? $licenceService->findToolLicence($legacyToolKey)
            : Licence::query()->with('moduleBinding')->find($licenceId);

        if (! $licence || ! $licence->moduleBinding) {
            return ['status' => 'error', 'msg' => 'Die Lizenz konnte nicht gefunden werden.'];
        }

        $answer = $licenceService->checkLicence($school, $licence);

        if ($answer['status'] !== 'ok') {
            return $answer;
        }

        return [
            ...$answer,
            'redirect' => $redirect.'&licence='.$licence->moduleBinding->module_key,
            'school' => $school->short_name,
            'tool_key' => $licence->moduleBinding->module_key,
        ];
    }
}

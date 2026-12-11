<?php

use App\Models\TeachingBackup;
use App\Services\TeachingBackupLegacyProvenance;
use Tests\Support\TeachingBackupProvenanceFixture;
use Tests\TestCase;

uses(TestCase::class);

it('allows only an independent signed reference for the exact school, year and original digest', function () {
    $backup = new TeachingBackup(['school_id' => 17, 'schoolyear_id' => 42]);
    $service = app(TeachingBackupLegacyProvenance::class);
    $originalDigest = hash('sha256', 'independently retained synthetic source');
    $resealedDigest = hash('sha256', 'synthetic new sealed container');
    $payload = ['_archive_legacy_sha256' => $resealedDigest, '_archive_integrity' => ['sha256' => $originalDigest]];

    TeachingBackupProvenanceFixture::register(17, 43, $originalDigest);
    expect($service->referenceFor($backup, $payload))->toBeNull();
    TeachingBackupProvenanceFixture::register(17, 42, $resealedDigest);
    expect($service->referenceFor($backup, $payload))->toBeNull();

    TeachingBackupProvenanceFixture::register(17, 42, $originalDigest);
    expect($service->referenceFor($backup, $payload))->toMatchArray(['sha256' => $originalDigest, 'evidence_id' => 'test-inventory-record']);
    $signed = config('teaching_backups.legacy_provenance_references');
    config(['teaching_backups.legacy_provenance_references' => [array_replace($signed[0], ['evidence_id' => 'unattested-inventory-record'])]]);
    expect($service->referenceFor($backup, $payload))->toBeNull();

    config([
        'teaching_backups.legacy_provenance_references' => $signed,
        'teaching_backups.verification_keys' => ['prior-schooltool-key' => config('teaching_backups.legacy_provenance_keys.independent-test-signer')],
    ]);
    expect($service->referenceFor($backup, $payload))->toBeNull();
});

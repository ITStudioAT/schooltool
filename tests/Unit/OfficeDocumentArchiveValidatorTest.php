<?php

use App\Services\OfficeDocumentArchiveValidator;

it('accepts structurally valid office archives within resource budgets', function (string $extension, array $entries) {
    $path = createOfficeDocumentArchiveValidatorFixture($entries);

    try {
        expect((new OfficeDocumentArchiveValidator)->isSafe($path, $extension))->toBeTrue();
    } finally {
        @unlink($path);
    }
})->with([
    'DOCX' => [
        'docx',
        [
            '[Content_Types].xml' => '<?xml version="1.0"?><Types/>',
            'word/document.xml' => '<?xml version="1.0"?><w:document xmlns:w="w"><w:body><w:p/></w:body></w:document>',
        ],
    ],
    'PPTX' => [
        'pptx',
        [
            '[Content_Types].xml' => '<?xml version="1.0"?><Types/>',
            'ppt/presentation.xml' => '<?xml version="1.0"?><p:presentation xmlns:p="p"/>',
        ],
    ],
    'XLSX' => [
        'xlsx',
        [
            '[Content_Types].xml' => '<?xml version="1.0"?><Types/>',
            'xl/workbook.xml' => '<?xml version="1.0"?><workbook/>',
        ],
    ],
    'ODT' => [
        'odt',
        [
            'mimetype' => 'application/vnd.oasis.opendocument.text',
            'content.xml' => '<?xml version="1.0"?><office:document-content xmlns:office="office"/>',
        ],
    ],
    'ODP' => [
        'odp',
        [
            'mimetype' => 'application/vnd.oasis.opendocument.presentation',
            'content.xml' => '<?xml version="1.0"?><office:document-content xmlns:office="office"/>',
        ],
    ],
    'ODS' => [
        'ods',
        [
            'mimetype' => 'application/vnd.oasis.opendocument.spreadsheet',
            'content.xml' => '<?xml version="1.0"?><office:document-content xmlns:office="office"/>',
        ],
    ],
]);

it('accepts ordinary non-archive documents', function () {
    $path = tempnam(sys_get_temp_dir(), 'office-document-validator-pdf-');
    expect($path)->toBeString();
    file_put_contents($path, "%PDF-1.4\nordinary document");

    try {
        expect((new OfficeDocumentArchiveValidator)->isSafe($path, 'pdf'))->toBeTrue();
    } finally {
        @unlink($path);
    }
});

it('rejects archives whose entry compression ratio exceeds the budget', function () {
    $path = createOfficeDocumentArchiveValidatorFixture([
        '[Content_Types].xml' => '<?xml version="1.0"?><Types/>',
        'word/document.xml' => str_repeat('<w:t>repeated</w:t>', 100_000),
    ]);

    try {
        expect((new OfficeDocumentArchiveValidator)->isSafe($path, 'docx'))->toBeFalse();
    } finally {
        @unlink($path);
    }
});

it('rejects archives whose entry count exceeds the budget', function () {
    $entries = [
        '[Content_Types].xml' => '<?xml version="1.0"?><Types/>',
        'word/document.xml' => '<?xml version="1.0"?><w:document xmlns:w="w"/>',
    ];

    for ($index = 0; $index < 1_999; $index++) {
        $entries["word/media/item-{$index}.bin"] = 'x';
    }

    $path = createOfficeDocumentArchiveValidatorFixture($entries);

    try {
        expect((new OfficeDocumentArchiveValidator)->isSafe($path, 'docx'))->toBeFalse();
    } finally {
        @unlink($path);
    }
});

it('rejects unsafe archive names before entry extraction', function () {
    $path = createOfficeDocumentArchiveValidatorFixture([
        '[Content_Types].xml' => '<?xml version="1.0"?><Types/>',
        'word/document.xml' => '<?xml version="1.0"?><w:document xmlns:w="w"/>',
        '../outside.xml' => '<outside/>',
    ]);

    try {
        expect((new OfficeDocumentArchiveValidator)->isSafe($path, 'docx'))->toBeFalse();
    } finally {
        @unlink($path);
    }
});

it('rejects archives missing their required document structure', function () {
    $path = createOfficeDocumentArchiveValidatorFixture([
        '[Content_Types].xml' => '<?xml version="1.0"?><Types/>',
        'word/styles.xml' => '<?xml version="1.0"?><w:styles xmlns:w="w"/>',
    ]);

    try {
        expect((new OfficeDocumentArchiveValidator)->isSafe($path, 'docx'))->toBeFalse();
    } finally {
        @unlink($path);
    }
});

it('rejects archive content hidden behind a non-archive extension', function () {
    $path = createOfficeDocumentArchiveValidatorFixture([
        '[Content_Types].xml' => '<?xml version="1.0"?><Types/>',
        'word/document.xml' => '<?xml version="1.0"?><w:document xmlns:w="w"/>',
    ]);

    try {
        expect((new OfficeDocumentArchiveValidator)->isSafe($path, 'pdf'))->toBeFalse();
    } finally {
        @unlink($path);
    }
});

it('rejects malformed archive content hidden behind a non-archive extension', function () {
    $path = createOfficeDocumentArchiveValidatorFixture([
        '[Content_Types].xml' => '<?xml version="1.0"?><Types/>',
        'word/document.xml' => '<?xml version="1.0"?><w:document xmlns:w="w"/>',
    ]);
    $contents = file_get_contents($path);
    expect($contents)->toBeString();
    file_put_contents($path, substr($contents, 0, -16));

    try {
        expect((new OfficeDocumentArchiveValidator)->isSafe($path, 'pdf'))->toBeFalse();
    } finally {
        @unlink($path);
    }
});

/**
 * @param  array<string, string>  $entries
 */
function createOfficeDocumentArchiveValidatorFixture(array $entries): string
{
    $path = tempnam(sys_get_temp_dir(), 'office-document-validator-');
    if (! is_string($path) || $path === '') {
        throw new RuntimeException('Temporary office archive could not be created.');
    }

    $archive = new ZipArchive;
    if ($archive->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        @unlink($path);

        throw new RuntimeException('Temporary office archive could not be opened.');
    }

    foreach ($entries as $name => $contents) {
        $archive->addFromString($name, $contents);
    }

    $archive->close();

    return $path;
}

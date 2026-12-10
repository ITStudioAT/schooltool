<?php

namespace App\Console\Commands;

use App\Services\PdfTextExtractor;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Smalot\PdfParser\Parser;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

#[Signature('schooltool:extract-pdf-text {path : Local PDF file}')]
#[Description('Extract bounded PDF text for a Schooltool worker process')]
class ExtractPdfText extends Command
{
    public function handle(): int
    {
        $path = $this->argument('path');
        $size = is_file($path) ? filesize($path) : false;
        if ($size === false || $size < 1 || $size > PdfTextExtractor::MAX_FILE_BYTES) {
            return self::FAILURE;
        }

        try {
            $text = (new Parser)->parseFile($path)->getText();
        } catch (Throwable) {
            return self::FAILURE;
        }

        $this->output->write(mb_strcut($text, 0, PdfTextExtractor::MAX_TEXT_BYTES, 'UTF-8'), false, OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }
}

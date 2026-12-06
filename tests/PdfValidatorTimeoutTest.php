<?php

declare(strict_types=1);

namespace KraenzleRitter\FormatValidation\Tests;

use KraenzleRitter\FormatValidation\PdfValidator;

/**
 * The PDF check gets a wait that grows with the file (anton#869): a fixed
 * 60 s threw away valid web versions of large volumes on slow servers.
 */
final class PdfValidatorTimeoutTest extends TestCase
{
    public function test_a_small_pdf_gets_about_the_minimum(): void
    {
        $this->assertSame(60.0, PdfValidator::timeoutFor($this->sized(0)));
        $this->assertSame(62.0, PdfValidator::timeoutFor($this->sized(2)));
    }

    public function test_a_large_pdf_gets_a_second_per_megabyte_more(): void
    {
        $this->assertSame(160.0, PdfValidator::timeoutFor($this->sized(100)));
    }

    public function test_a_missing_file_gets_the_minimum(): void
    {
        $this->assertSame(60.0, PdfValidator::timeoutFor('/no/such/file.pdf'));
    }

    private function sized(int $megabytes): string
    {
        $path = $this->workDir.'/'.uniqid().'.pdf';
        $handle = fopen($path, 'w');
        $this->assertNotFalse($handle);
        ftruncate($handle, $megabytes * 1024 * 1024);
        fclose($handle);

        return $path;
    }
}

<?php

declare(strict_types=1);

namespace KraenzleRitter\FormatValidation\Tests;

use KraenzleRitter\FormatValidation\FormatValidation;
use Symfony\Component\Process\Process;
use ZipArchive;

/**
 * Text, office documents and packages are checked by their structure
 * (anton#795, NDSA Cn-2.1), ported from Anton's StructuralValidationTest:
 * one sound and one damaged file per group. A damage the text survives is a
 * warning; what a parser or reader cannot read is invalid.
 */
final class StructuralValidationTest extends TestCase
{
    public function test_sound_text_is_valid_without_warnings(): void
    {
        $outcome = $this->validate($this->file('notes.txt', "Protokoll der Sitzung\nAnwesend: Frau Grünig\n"));

        $this->assertSame([FormatValidation::STATUS_OK, 'text', 'valid'], [$outcome['status'], $outcome['details']['group'], $outcome['details']['result']]);
        $this->assertArrayNotHasKey('warnings', $outcome['details']);
    }

    public function test_bytes_the_text_encoding_does_not_read_are_a_warning(): void
    {
        $outcome = $this->validate($this->file('notes.txt', "Gr\xFCnig \x81 und M\xFCller\n"));

        $this->assertSame(FormatValidation::STATUS_OK, $outcome['status']);
        $this->assertStringContainsString('not defined in Windows-1252', $outcome['details']['warnings'][0]);
    }

    /**
     * libmagic reads the beginning only; the check reads the whole file.
     */
    public function test_utf8_broken_beyond_what_libmagic_reads_is_a_warning(): void
    {
        $outcome = $this->validate($this->file('long.txt', str_repeat("Zeile mit Umlaut ä\n", 600_000)."kaputt \xC3\x28\n"));

        $this->assertSame(FormatValidation::STATUS_OK, $outcome['status']);
        $this->assertStringStartsWith('bytes that are not UTF-8 after byte ', $outcome['details']['warnings'][0]);
    }

    public function test_a_csv_with_records_of_another_length_has_a_warning(): void
    {
        $sound = $this->validate($this->file('list.csv', "Name;Ort\n\"Müller; Hans\";Bern\n\nGrünig;\"Zürich\nOerlikon\"\n"));
        $uneven = $this->validate($this->file('uneven.csv', "Name;Ort;Jahr\nMüller;Bern;1912\nGrünig;Zürich\n"));

        $this->assertArrayNotHasKey('warnings', $sound['details'], 'quoted delimiters, line breaks and blank lines are no damage');
        $this->assertSame(FormatValidation::STATUS_OK, $uneven['status']);
        $this->assertSame('1 of 3 records do not have the 3 fields of the first: 3 (2)', $uneven['details']['warnings'][0]);
    }

    public function test_xml_that_is_not_well_formed_is_invalid(): void
    {
        $sound = $this->validate($this->file('ead.xml', "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<ead><titel>Grünig</titel></ead>\n"));
        $broken = $this->validate($this->file('ead.xml', "<ead><titel>Grünig</ead>\n"));

        $this->assertSame([FormatValidation::STATUS_OK, 'libxml'], [$sound['status'], $sound['details']['tool']]);
        $this->assertSame(FormatValidation::STATUS_FAILED, $broken['status'], 'also without a declaration, which libmagic calls plain text');
        $this->assertStringStartsWith('line 1: ', $broken['details']['errors'][0]);
    }

    /**
     * No entity of a DTD is expanded and nothing loaded: the check reads
     * the file, not what it points to.
     */
    public function test_xml_entities_are_not_expanded(): void
    {
        $outcome = $this->validate($this->file('xxe.xml', "<?xml version=\"1.0\"?>\n<!DOCTYPE a [<!ENTITY x SYSTEM \"file:///etc/passwd\">]>\n<a>&x;</a>\n"));

        $this->assertSame(FormatValidation::STATUS_OK, $outcome['status']);
    }

    public function test_json_that_does_not_parse_is_invalid(): void
    {
        $this->assertSame(FormatValidation::STATUS_OK, $this->validate($this->file('data.json', '{"titel": "Grünig", "jahr": 1912}'))['status']);

        $broken = $this->validate($this->file('data.json', '{"titel": "Grünig", "jahr": '));
        $this->assertSame([FormatValidation::STATUS_FAILED, 'php-json'], [$broken['status'], $broken['details']['tool']]);
    }

    public function test_sound_office_documents_are_valid(): void
    {
        foreach (['letter.docx', 'letter.odt', 'slides.pptx', 'slides.odp', 'excel-test.xlsx'] as $fixture) {
            $outcome = $this->validate($this->fixture($fixture), FormatValidation::DEEP);

            $this->assertSame([FormatValidation::STATUS_OK, 'office', 'php-zip'], [$outcome['status'], $outcome['details']['group'], $outcome['details']['tool']], $fixture);
        }
    }

    public function test_a_cut_off_docx_is_invalid(): void
    {
        $path = $this->fixture('letter.docx');
        file_put_contents($path, substr((string) file_get_contents($path), 0, (int) (filesize($path) * 0.6)));

        $outcome = $this->validate($path, FormatValidation::DEEP, 'docx');

        $this->assertSame(FormatValidation::STATUS_FAILED, $outcome['status']);
    }

    public function test_a_docx_without_its_main_document_is_invalid(): void
    {
        $path = $this->fixture('letter.docx');
        $zip = new ZipArchive;
        $zip->open($path);
        $zip->deleteName('word/document.xml');
        $zip->close();

        $outcome = $this->validate($path);

        $this->assertSame(FormatValidation::STATUS_FAILED, $outcome['status']);
        $this->assertContains('word/document.xml (the main document) is missing', $outcome['details']['errors']);
    }

    public function test_an_odt_whose_content_is_not_well_formed_is_invalid(): void
    {
        $path = $this->fixture('letter.odt');
        $zip = new ZipArchive;
        $zip->open($path);
        $zip->addFromString('content.xml', '<office:document-content><office:body>');
        $zip->close();

        $outcome = $this->validate($path);

        $this->assertSame(FormatValidation::STATUS_FAILED, $outcome['status']);
        $this->assertStringStartsWith('content.xml: line ', $outcome['details']['errors'][0]);
    }

    public function test_legacy_office_documents_are_opened_with_libreoffice(): void
    {
        $this->requireTool('soffice');

        $sound = $this->validate($this->fixture('letter.doc'));
        $half = $this->fixture('letter.doc');
        file_put_contents($half, substr((string) file_get_contents($half), 0, (int) (filesize($half) / 2)));
        $broken = $this->validate($half, FormatValidation::QUICK, 'doc');
        $message = $this->validate($this->file('mail.msg', (string) file_get_contents($half)), FormatValidation::QUICK, 'msg');

        $this->assertSame([FormatValidation::STATUS_OK, 'office', 'libreoffice'], [$sound['status'], $sound['details']['group'], $sound['details']['tool']]);
        $this->assertNotEmpty($sound['details']['version']);
        $this->assertSame(FormatValidation::STATUS_FAILED, $broken['status'], 'libmagic calls it only an OLE2 container; the extension says DOC');
        $this->assertSame([FormatValidation::STATUS_INFO, 'an OLE2 file that is not DOC, XLS or PPT'], [$message['status'], $message['details']['reason']]);
    }

    /**
     * LibreOffice 26.8 opens an OLE2 file it cannot read as Word or Excel as
     * plain text and saves that, so only the import filter of the format
     * tells a damaged DOC or XLS from a sound one.
     */
    public function test_a_spreadsheet_cut_short_is_invalid(): void
    {
        $this->requireTool('soffice');
        $xls = $this->workDir.'/table.xls';
        (new Process(['soffice', '--headless', '--norestore', '-env:UserInstallation=file://'.$this->workDir.'/profile', '--convert-to', 'xls', '--outdir', $this->workDir, $this->fixture('excel-test.xlsx', 'table.xlsx')]))->setTimeout(120)->mustRun();

        $sound = $this->validate($xls);
        file_put_contents($xls, substr((string) file_get_contents($xls), 0, (int) (filesize($xls) / 2)));
        $broken = $this->validate($xls, FormatValidation::QUICK, 'xls');

        $this->assertSame([FormatValidation::STATUS_OK, 'office', 'libreoffice'], $this->summary($sound));
        $this->assertSame([FormatValidation::STATUS_FAILED, 'office', 'libreoffice'], $this->summary($broken));
    }

    public function test_a_zip_with_a_damaged_entry_is_invalid(): void
    {
        $this->requireTool('unzip');
        $path = $this->zip('lieferung.zip', ['protokoll.txt' => str_repeat('Protokoll der Sitzung vom 3. März 1912. ', 200)]);

        $this->assertSame([FormatValidation::STATUS_OK, 'package', 'unzip'], $this->summary($this->validate($path)));

        // A byte inside the compressed data: the directory is sound, the checksum is not.
        $bytes = (string) file_get_contents($path);
        $bytes[60] = chr(ord($bytes[60]) ^ 0xFF);
        file_put_contents($path, $bytes);

        $this->assertSame([FormatValidation::STATUS_FAILED, 'package', 'unzip'], $this->summary($this->validate($path)));
    }

    public function test_a_tar_gz_is_tested_with_gzip_and_tar(): void
    {
        $this->requireTool('tar');
        $this->requireTool('gzip');
        file_put_contents($this->workDir.'/protokoll.txt', str_repeat('Protokoll ', 500));
        exec('cd '.escapeshellarg($this->workDir).' && tar czf lieferung.tar.gz protokoll.txt');
        $path = $this->workDir.'/lieferung.tar.gz';

        $this->assertSame([FormatValidation::STATUS_OK, 'package', 'tar'], $this->summary($this->validate($path, FormatValidation::QUICK, 'gz')));

        file_put_contents($path, substr((string) file_get_contents($path), 0, (int) (filesize($path) / 2)));
        $this->assertSame([FormatValidation::STATUS_FAILED, 'package', 'gzip'], $this->summary($this->validate($path, FormatValidation::QUICK, 'gz')));
    }

    /**
     * @return array{status: string, details: array<string, mixed>}
     */
    private function validate(string $path, string $depth = FormatValidation::QUICK, ?string $extension = null): array
    {
        $outcome = (new FormatValidation)->validate($path, $depth, null, $extension);
        $this->assertNotNull($outcome, basename($path).' has a validator');

        return $outcome;
    }

    /**
     * @param  array{status: string, details: array<string, mixed>}  $outcome
     * @return array{0: string, 1: string, 2: string}
     */
    private function summary(array $outcome): array
    {
        return [$outcome['status'], $outcome['details']['group'], $outcome['details']['tool']];
    }

    /**
     * @param  array<string, string>  $entries
     */
    private function zip(string $name, array $entries): string
    {
        $path = $this->workDir.'/'.$name;
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE);
        foreach ($entries as $entry => $content) {
            $zip->addFromString($entry, $content);
        }
        $zip->close();

        return $path;
    }
}

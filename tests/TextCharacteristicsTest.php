<?php

declare(strict_types=1);

namespace KraenzleRitter\FormatValidation\Tests;

use KraenzleRitter\FormatValidation\TextCharacteristics;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Plain text (anton#715), ported from Anton's TextCharacteristicsTest: a TXT
 * does not say its encoding, so it is measured and recorded; the text is
 * decoded to UTF-8 from it.
 */
final class TextCharacteristicsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->requireTool('file');
    }

    /** @return array<string, array{0: string, 1: array<string, string>, 2: string}> bytes, facts, the text in UTF-8 */
    public static function texts(): array
    {
        return [
            'UTF-8 with BOM, CRLF' => ["\xEF\xBB\xBFGrüsse aus Zürich\r\nZeile 2\r\n", ['encoding' => 'utf-8', 'bom' => 'utf-8', 'line_endings' => 'CRLF'], "Grüsse aus Zürich\r\nZeile 2\r\n"],
            'Windows-1252 with quotes' => ["\x84Gr\xFCsse\x93 \x96 M\xFCller\n", ['encoding' => 'unknown-8bit', 'line_endings' => 'LF'], "„Grüsse“ – Müller\n"],
            'ISO-8859-1' => ["Stra\xDFe M\xFCller\n", ['encoding' => 'iso-8859-1', 'line_endings' => 'LF'], "Straße Müller\n"],
            'UTF-16LE with BOM' => ["\xFF\xFE".mb_convert_encoding("Grüsse\n", 'UTF-16LE', 'UTF-8'), ['encoding' => 'utf-16le', 'bom' => 'utf-16le'], "Grüsse\n"],
            'ASCII' => ["plain\nold\n", ['encoding' => 'us-ascii', 'line_endings' => 'LF'], "plain\nold\n"],
        ];
    }

    /**
     * @param  array<string, string>  $facts
     */
    #[DataProvider('texts')]
    public function test_the_encoding_is_found_and_the_text_decoded(string $bytes, array $facts, string $utf8): void
    {
        $path = $this->workDir.'/note.txt';
        file_put_contents($path, $bytes);
        $characteristics = (new TextCharacteristics);

        $measured = $characteristics->measure($path);

        $this->assertSame(TextCharacteristics::Command, $measured['command']);
        $this->assertSame('libmagic', $measured['tool']);
        $this->assertSame($facts, $measured['facts']);
        $this->assertSame($utf8, $characteristics->toUtf8($path, $measured['facts']['encoding']));
    }

    public function test_a_csv_has_its_delimiter_and_fields(): void
    {
        $path = $this->workDir.'/list.csv';
        file_put_contents($path, "Name;Ort;Jahr\nMüller;Bern;1912\n");

        $facts = (new TextCharacteristics)->measure($path)['facts'];

        $this->assertSame(['semicolon', 3], [$facts['delimiter'], $facts['fields']]);
    }

    public function test_the_recorded_encoding_names_iconv_s_and_without_one_what_libmagic_finds(): void
    {
        $path = $this->workDir.'/older.txt';
        file_put_contents($path, "Gr\xFCsse\n");
        $text = (new TextCharacteristics);

        $this->assertSame('WINDOWS-1252', $text->iconvName(null, $path));
        $this->assertSame('UTF-16LE', $text->iconvName(['command' => TextCharacteristics::Command, 'facts' => ['encoding' => 'utf-16le']], $path), 'the recorded one wins');
        $this->assertSame('WINDOWS-1252', $text->iconvName(['command' => 'pdf_characteristics', 'facts' => []], $path), 'another characterisation says nothing about it');
    }
}

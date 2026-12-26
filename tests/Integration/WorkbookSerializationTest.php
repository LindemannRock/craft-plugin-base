<?php
/**
 * LindemannRock Plugin Base
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

declare(strict_types=1);

namespace lindemannrock\base\tests\Integration;

use Craft;
use craft\web\Response;
use lindemannrock\base\helpers\DateFormatHelper;
use lindemannrock\base\helpers\ExportHelper;
use lindemannrock\base\testing\IntegrationTestCase;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use Symfony\Component\Process\Process;
use yii\web\BadRequestHttpException;
use ZipArchive;

/**
 * Workbook serialization and download boundaries.
 *
 * @since 5.44.0
 */
final class WorkbookSerializationTest extends IntegrationTestCase
{
    private object $previousResponse;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousResponse = Craft::$app->getResponse();
        Craft::$app->set('response', new Response());
    }

    protected function tearDown(): void
    {
        Craft::$app->set('response', $this->previousResponse);
        parent::tearDown();
    }

    public function testRawAndDownloadedTablesPreserveValuesTypesAndFormatting(): void
    {
        $headers = ['Blank', 'Empty', 'Active', 'Count', 'Code', 'Amount', 'Text', 'Date'];
        $date = '2026-05-22 10:15:30';
        $local = DateFormatHelper::toDateTimeString(DateFormatHelper::toCraftTimezone($date));
        $rows = [
            [null, '', true, 42, '0007', '-1.5', '=1+1', 'created' => $date],
            ['@user', '+cmd', false, '12', '東京', '+14', ' -cmd', 'created' => 'مرحبا'],
        ];
        $expected = ['تقرير - A' => [
            $headers,
            [null, null, true, 42, '0007', -1.5, '=1+1', $local],
            ['@user', '+cmd', false, 12, '東京', 14, ' -cmd', 'مرحبا'],
        ]];
        $options = ['sheetTitle' => ' تقرير /  A ', 'columnWidths' => ['A' => 19]];
        $check = static function(Worksheet $sheet): void {
            self::assertSame(19.0, $sheet->getColumnDimension('A')->getWidth());
            self::assertSame('A2', $sheet->getFreezePane());
            self::assertSame('A1:H3', $sheet->getAutoFilter()->getRange());
            self::assertTrue($sheet->getStyle('H1')->getFont()->getBold());
            self::assertSame('FFFFFF', $sheet->getStyle('A1')->getFont()->getColor()->getRGB());
            self::assertSame('4A5568', $sheet->getStyle('A1')->getFill()->getStartColor()->getRGB());
            self::assertSame('F7FAFC', $sheet->getStyle('A2')->getFill()->getStartColor()->getRGB());
            self::assertSame('thin', $sheet->getStyle('H3')->getBorders()->getBottom()->getBorderStyle());
        };

        $this->assertWorkbook(ExportHelper::excelContent($rows, $headers, ['created'], $options), $expected, $check);
        foreach ([null, 'excel', ' XLSX ', 'xls'] as $format) {
            $response = $format === null
                ? ExportHelper::toExcel($rows, $headers, '../table', ['created'], $options)
                : ExportHelper::dispatchTable($rows, $headers, $format, '../table', ['created'], $options);
            $this->assertWorkbook($this->download($response, 'table'), $expected, $check);
        }
    }

    public function testSectionsKeepSheetOrderOptionsAndLastCells(): void
    {
        $date = '2026-01-01 23:30:00';
        $sections = [
            ['title' => '***', 'headers' => ['ID'], 'rows' => [[1], [2]]],
            'skip',
            [
                'title' => '注文:日',
                'headers' => ['Name', 'Date'],
                'rows' => [['=A2', 'at' => $date]],
                'dateColumns' => ['at'],
                'options' => ['freezeHeader' => false, 'autoFilter' => false],
            ],
            ['title' => 'Header', 'headers' => ['one', 'two']],
        ];
        $expected = [
            'Sheet' => [['ID'], [1], [2]],
            '注文-日' => [['Name', 'Date'], ['=A2', DateFormatHelper::toDateTimeString(DateFormatHelper::toCraftTimezone($date))]],
            'Header' => [['one', 'two']],
        ];
        foreach ([null, 'excel', 'xlsx', 'xls'] as $format) {
            $response = $format === null
                ? ExportHelper::toExcelMulti($sections, 'all.xlsx')
                : ExportHelper::dispatchSections($sections, $format, 'all.xlsx');
            $this->assertWorkbook($this->download($response, 'all.xlsx'), $expected, static function(Worksheet $sheet): void {
                if ($sheet->getTitle() === '注文-日') {
                    self::assertNull($sheet->getFreezePane());
                    self::assertSame('', $sheet->getAutoFilter()->getRange());
                    self::assertGreaterThan(0, $sheet->getColumnDimension('B')->getWidth());
                }
            });
        }
    }

    public function testNumericTokensRoundTripAndOnlyFallbackCellsCarryWarnings(): void
    {
        $numbers = [
            0, 0.0, -0.0, -42, 19.99, round(1 / 3, 2), 1.23456789123456, 0.123456789012345,
            1234567890123.45, 123456.78, 999999999999998, 999999999999999, -999999999999999.0,
            999999999999999.0, 1.0E15, 1.0E-7, 1.0E-300, 2.22507385850721E-308, -9.99999999999999E307,
        ];
        $fallback = [
            0.1 + 0.2, 1.234567891234567, 1000000000000000, -1000000000000001, 1000000000000001.0,
            PHP_INT_MIN, PHP_INT_MAX, 1.0E308, PHP_FLOAT_MAX, PHP_FLOAT_MIN, 2.2250738585072E-308, 5.0E-324,
        ];
        $text = [
            '0.30000000000000004', '1.234567891234567', '1000000000000000', '-1000000000000001', '1000000000000001',
            (string)PHP_INT_MIN, (string)PHP_INT_MAX, '1.0E+308', '1.7976931348623157E+308', '2.2250738585072014E-308',
            '2.2250738585072E-308', '5.0E-324',
        ];
        $rows = array_chunk(array_merge($numbers, $fallback), 1);
        $precision = ini_get('precision');
        $serial = ini_get('serialize_precision');
        try {
            foreach ([14, 5, 17, -1] as $index => $setting) {
                ini_set('precision', (string)$setting);
                $other = (string)[-1, 5, 14, 17][$index];
                ini_set('serialize_precision', $other);
                $bytes = ExportHelper::excelContent($rows, ['Value'], [], ['literalStrings' => (bool)($index % 2)]);
                self::assertSame((string)$setting, ini_get('precision'));
                self::assertSame($other, ini_get('serialize_precision'));
                $path = $this->createTrackedTempDirectory('numbers') . '/numbers.xlsx';
                file_put_contents($path, $bytes);
                $zip = new ZipArchive();
                self::assertTrue($zip->open($path, ZipArchive::CHECKCONS));
                try {
                    $sheet = simplexml_load_string($zip->getFromName('xl/worksheets/sheet1.xml'));
                    $strings = simplexml_load_string($zip->getFromName('xl/sharedStrings.xml'));
                    $styles = simplexml_load_string($zip->getFromName('xl/styles.xml'));
                    // Check rounding independently of whether the writer added disclosure.
                    self::assertSame(0.123456789012345, (float)(string)$sheet->sheetData->row[8]->c->v);
                    self::assertSame(123456.78, (float)(string)$sheet->sheetData->row[10]->c->v);
                    $comments = $zip->getFromName('xl/comments1.xml');
                    self::assertIsString($comments);
                    $notes = simplexml_load_string($comments);
                    self::assertCount(1, $notes->commentList->comment);
                    self::assertSame('A1', (string)$notes->commentList->comment['ref']);
                    self::assertStringContainsString('stored as text', (string)$notes->commentList->comment->text->r->t);
                    self::assertStringContainsString('totals', (string)$notes->commentList->comment->text->r->t);
                    self::assertStringContainsString('/comments', $zip->getFromName('xl/worksheets/_rels/sheet1.xml.rels'));
                    $warning = $styles->numFmts->numFmt[0];
                    self::assertStringContainsString('⚠', (string)$warning['formatCode']);
                    self::assertCount(count($rows) + 1, $sheet->sheetData->row);
                    $values = [];
                    foreach ($rows as $i => [$original]) {
                        $cell = $sheet->sheetData->row[$i + 1]->c;
                        self::assertSame('A' . ($i + 2), (string)$cell['r']);
                        $style = $styles->cellXfs->xf[(int)$cell['s']];
                        $marked = (string)$style['numFmtId'] === (string)$warning['numFmtId'];
                        if ($i < count($numbers)) {
                            self::assertFalse($marked);
                            self::assertContains((string)$cell['t'], ['', 'n']);
                            self::assertTrue(is_numeric((string)$cell->v));
                            $values[] = (float)(string)$cell->v;
                            self::assertSame((float)$original, $values[$i]);
                        } else {
                            self::assertTrue($marked);
                            self::assertSame('s', (string)$cell['t']);
                            $actual = (string)$strings->si[(int)$cell->v]->t;
                            self::assertSame($text[$i - count($numbers)], $actual);
                            self::assertSame($original, is_int($original) ? (int)$actual : (float)$actual);
                        }
                    }
                    self::assertEqualsWithDelta(20.32, $values[4] + $values[5], 1E-12);
                } finally {
                    $zip->close();
                }
            }
        } finally {
            ini_set('precision', $precision);
            ini_set('serialize_precision', $serial);
        }
    }

    public function testLiteralStringsAreIndependentPerSheetAndAcrossDownloadAliases(): void
    {
        $strings = [
            '+971501234567', '+42', '-42', '00123', '12.3400', '1E3', '#N/A', '#DIV/0!', '1.2.3', '=1+2',
            'https://example.test/', " \tline\nnext ", '日本語', 'مرحبا', 'INF', '-INF', 'NAN', '12', '-1.5', '+14',
        ];
        $date = new \DateTime('2026-05-22 10:15:30', new \DateTimeZone('UTC'));
        $local = DateFormatHelper::toDateTimeString(DateFormatHelper::toCraftTimezone(clone $date));
        $row = [...$strings, 2, 3.25, false, null, 'created' => $date];
        $headers = array_fill(0, count($row), '=1+2');
        $options = ['literalStrings' => true, 'sheetTitle' => 'Literal'];
        $rows = [$row];
        $dateColumns = ['created'];
        $expected = ['Literal' => [$headers, [...$strings, 2, 3.25, false, null, $local]]];
        $this->assertWorkbook(ExportHelper::excelContent($rows, $headers, $dateColumns, $options), $expected);
        $sections = [
            compact('headers', 'rows', 'dateColumns', 'options') + ['title' => 'Literal'],
            ['title' => 'Legacy', 'headers' => ['=1+2', '1E3'], 'rows' => [['+14', '=1+2']]],
        ];
        $multi = $expected + ['Legacy' => [['=1+2', '1E3'], [14, '=1+2']]];
        foreach ([null, 'excel', 'xlsx', 'xls'] as $format) {
            $response = $format === null
                ? ExportHelper::toExcel($rows, $headers, 'one', $dateColumns, $options)
                : ExportHelper::dispatchTable($rows, $headers, $format, 'one', $dateColumns, $options);
            $this->assertWorkbook($this->download($response, 'one'), $expected);
            $response = $format === null
                ? ExportHelper::toExcelMulti($sections, 'two')
                : ExportHelper::dispatchSections($sections, $format, 'two');
            $this->assertWorkbook($this->download($response, 'two'), $multi);
        }
        self::assertSame('UTC', $date->getTimezone()->getName());
    }

    public static function headerModes(): iterable
    {
        foreach ([false, true] as $literal) {
            foreach ([false, true] as $multi) {
                yield ($multi ? 'second sheet' : 'table') . ($literal ? ' literal' : ' inferred') => [$literal, $multi];
            }
        }
    }

    #[DataProvider('headerModes')]
    public function testHeadersPreserveTextIndependentlyOfBodyBinding(bool $literal, bool $multi): void
    {
        $headers = [
            'Name', 'Name', '', 42, '001', '=1+2', '_x0041_', '_x0041__x0042_', '_x0041B',
            "東京😀\rمرحبا\r\nnext\n", str_repeat('Q', 32767),
        ];
        $rows = [['1E3', PHP_INT_MAX, true, 4, 5, 6, 7, 8, 9, 10, 11]];
        $options = ['literalStrings' => $literal, 'columnWidths' => ['A' => 19]];
        $bytes = $multi
            ? $this->download(ExportHelper::toExcelMulti([['headers' => ['First']], ['headers' => $headers, 'rows' => $rows, 'options' => $options]], 'labels.xlsx'), 'labels.xlsx')
            : ExportHelper::excelContent($rows, $headers, [], $options);

        $path = $this->createTrackedTempDirectory('labels') . '/labels.xlsx';
        self::assertSame(strlen($bytes), file_put_contents($path, $bytes));
        $zip = new ZipArchive();
        self::assertTrue($zip->open($path, ZipArchive::CHECKCONS));
        try {
            $strings = simplexml_load_string($zip->getFromName('xl/sharedStrings.xml'));
            $number = $multi ? 2 : 1;
            $sheet = simplexml_load_string($zip->getFromName("xl/worksheets/sheet{$number}.xml"));
            $cells = $sheet->sheetData->row[0]->c;
            self::assertCount(count($headers), $cells);
            foreach ($headers as $index => $label) {
                $cell = $cells[$index];
                self::assertSame(Coordinate::stringFromColumnIndex($index + 1) . '1', (string)$cell['r']);
                self::assertFalse(isset($cell->f));
                if ($label === '') {
                    self::assertFalse(isset($cell->v));
                    continue;
                }
                self::assertSame('s', (string)$cell['t']);
                $encoded = (string)$strings->si[(int)$cell->v]->t;
                self::assertSame(preg_replace('/_x([0-9A-F]{4})_/', '_x005F_x$1_', (string)$label), $encoded);
            }
        } finally {
            $zip->close();
        }

        $reader = new Xlsx();
        $reader->setValueBinder((new DefaultValueBinder())->setPreserveCr(true));
        $book = $reader->load($path);
        try {
            $loaded = $book->getSheet((int)$multi);
            $headers[2] = null;
            $headers[3] = '42';
            $rows[0][0] = $literal ? '1E3' : 1000.0;
            $rows[0][1] = (string)PHP_INT_MAX;
            self::assertSame([$headers, ...$rows], $loaded->toArray(null, false, false));
            self::assertSame(['B1'], array_keys($loaded->getComments()));
            self::assertTrue($loaded->getStyle('K1')->getFont()->getBold());
            self::assertSame('A2', $loaded->getFreezePane());
            self::assertSame('A1:K2', $loaded->getAutoFilter()->getRange());
        } finally {
            $book->disconnectWorksheets();
        }
    }

    #[DataProvider('headerModes')]
    public function testLossyHeadersRejectBeforeDeliveryAndAllowRetry(bool $literal, bool $multi): void
    {
        $response = Craft::$app->getResponse();
        $options = ['literalStrings' => $literal, 'sheetTitle' => 'Labels'];
        $rows = [[1, 2, 3]];
        $export = static fn(array $headers) => $multi
            ? ExportHelper::toExcelMulti([['headers' => ['First']], ['headers' => $headers, 'rows' => $rows, 'options' => $options]], 'labels.xlsx')
            : ExportHelper::toExcel($rows, $headers, 'labels.xlsx', [], $options);
        $limit = str_repeat('Q', 32767);
        foreach ([['_x0041_x0042_', '_x0041B'], [$limit . '1', $limit . '2']] as $pair) {
            $response->format = Response::FORMAT_JSON;
            $response->data = ['pending'];
            $response->content = 'original';
            $response->headers->set('Content-Disposition', 'inline');
            $before = $response->headers->toArray();
            $precision = ini_get('precision');
            try {
                $export(["A\rB", ...$pair]);
                self::fail('Lossy header accepted');
            } catch (BadRequestHttpException $e) {
                self::assertSame('Excel cannot preserve the text in Labels!B1.', $e->getMessage());
            }
            self::assertSame($precision, ini_get('precision'));
            self::assertSame(Response::FORMAT_JSON, $response->format);
            self::assertSame(['pending'], $response->data);
            self::assertSame('original', $response->content);
            self::assertSame($before, $response->headers->toArray());

            $headers = ['Name', '_x0041__x0042_', '_x0041B'];
            $expected = $multi ? ['Sheet 1' => [['First']]] : [];
            $expected['Labels'] = [$headers, ...$rows];
            $this->assertWorkbook($this->download($export($headers), 'labels.xlsx'), $expected);
        }
    }

    public function testLiteralTextPreservesLineEndingsAndRejectsTruncation(): void
    {
        $options = ['literalStrings' => true];
        $text = " \r\nline\rnext\n";
        $limit = str_repeat('文', 32767);
        try {
            ExportHelper::excelContent([[$limit . 'x']], ['Text'], [], $options);
            self::fail('Overlong literal silently truncated');
        } catch (BadRequestHttpException $e) {
            self::assertStringContainsString('Export!A2', $e->getMessage());
        }

        $bytes = ExportHelper::excelContent([[$text], [$limit]], ['Text'], [], $options);
        $path = $this->createTrackedTempDirectory('literal') . '/literal.xlsx';
        file_put_contents($path, $bytes);
        $zip = new ZipArchive();
        self::assertTrue($zip->open($path, ZipArchive::CHECKCONS));
        try {
            // The default reader normalizes carriage returns on import.
            $strings = simplexml_load_string($zip->getFromName('xl/sharedStrings.xml'));
            self::assertSame($text, (string)$strings->si[1]->t);
            self::assertSame($limit, (string)$strings->si[2]->t);
        } finally {
            $zip->close();
        }
    }

    public function testLiteralEscapeSequencesSurviveSharedStringEncodingAndReaderImport(): void
    {
        $values = [
            '_x0041_', '_x005F_', '_x000D_', '_x0041__x0042_', '_x005F__x0041__x0042_',
            '日本語 _x0041_ مرحبا _x000D_', '=_x0041_', '_x0041_x004_', '_x0041_ x0042_',
        ];
        $headers = ['Message'];
        $rows = array_chunk($values, 1);
        $options = ['literalStrings' => true];
        $sections = [
            ['headers' => ['Legacy'], 'rows' => [['+14']]],
            compact('headers', 'rows', 'options'),
        ];
        foreach ([
            1 => ExportHelper::excelContent($rows, $headers, [], $options),
            2 => $this->download(ExportHelper::toExcelMulti($sections, 'mixed.xlsx'), 'mixed.xlsx'),
        ] as $number => $bytes) {
            $path = $this->createTrackedTempDirectory('escapes') . '/book.xlsx';
            file_put_contents($path, $bytes);
            $zip = new ZipArchive();
            self::assertTrue($zip->open($path, ZipArchive::CHECKCONS));
            try {
                $strings = simplexml_load_string($zip->getFromName('xl/sharedStrings.xml'));
                $sheet = simplexml_load_string($zip->getFromName("xl/worksheets/sheet{$number}.xml"));
                foreach ($values as $index => $expected) {
                    $cell = $sheet->sheetData->row[$index + 1]->c;
                    self::assertSame('A' . ($index + 2), (string)$cell['r']);
                    self::assertSame('s', (string)$cell['t']);
                    self::assertFalse(isset($cell->f));
                    $raw = (string)$strings->si[(int)$cell->v]->t;
                    // Decode once, independently of the library. An escaped underscore
                    // must never start another escape in the decoded output.
                    $decoded = preg_replace_callback(
                        '/_x([0-9A-F]{4})_/',
                        static fn(array $match): string => mb_chr(hexdec($match[1]), 'UTF-8'),
                        $raw,
                    );
                    self::assertSame($expected, $decoded, $raw);
                }
            } finally {
                $zip->close();
            }

            $book = IOFactory::load($path);
            try {
                self::assertSame([$headers, ...$rows], $book->getSheet($number - 1)->toArray(null, false, false));
                if ($number === 2) {
                    self::assertSame(14, $book->getSheet(0)->getCell('A2')->getValue());
                }
            } finally {
                $book->disconnectWorksheets();
            }
        }
    }

    public function testOverlappingLiteralEscapesRejectBeforePublicationAndAllowRetry(): void
    {
        $response = Craft::$app->getResponse();
        $options = ['literalStrings' => true, 'sheetTitle' => 'Messages'];
        $headers = ['Message'];
        $first = ['headers' => ['Count'], 'rows' => [[42]]];
        foreach (['_x0041_x0042_', '_x005F_x0041_x0042_', '_x0041_x000D_', 'prefix _x005F_x005F_ suffix'] as $value) {
            $rows = [['ordinary'], [$value]];
            $sections = [$first, ['title' => 'Messages'] + compact('headers', 'rows', 'options')];
            foreach ([
                static fn() => ExportHelper::excelContent($rows, $headers, [], $options),
                static fn() => ExportHelper::toExcelMulti($sections, 'bad.xlsx'),
                static fn() => ExportHelper::dispatchTable($rows, $headers, 'xlsx', 'bad.xlsx', [], $options),
                static fn() => ExportHelper::dispatchSections($sections, 'excel', 'bad.xlsx'),
            ] as $export) {
                $response->content = 'unchanged';
                $response->headers->set('Content-Disposition', 'inline');
                $originalHeaders = $response->headers->toArray();
                $precision = ini_get('precision');
                try {
                    $export();
                    self::fail('Lossy literal accepted: ' . $value);
                } catch (BadRequestHttpException $e) {
                    self::assertSame('Excel cannot preserve the text in Messages!A3.', $e->getMessage());
                }
                self::assertSame($precision, ini_get('precision'));
                self::assertSame('unchanged', $response->content);
                self::assertSame($originalHeaders, $response->headers->toArray());
                $retry = ExportHelper::toExcel([['_x0041__x0042_']], $headers, 'ok.xlsx', [], $options);
                $this->assertWorkbook($this->download($retry, 'ok.xlsx'), ['Messages' => [$headers, ['_x0041__x0042_']]]);
            }
        }
    }

    public function testNonfiniteNumbersFailBeforePublicationAndAllowImmediateRetry(): void
    {
        $response = Craft::$app->getResponse();
        $good = ['headers' => ['Good'], 'rows' => [[42]]];
        foreach ([INF, -INF, NAN] as $number) {
            foreach ([0, 1, 2] as $index) {
                $rows = [[1], [2], [3]];
                $rows[$index] = [$number];
                $bad = ['headers' => ['Bad'], 'rows' => $rows, 'options' => ['literalStrings' => true]];
                foreach ([
                    static fn() => ExportHelper::excelContent($rows, ['Bad']),
                    static fn() => ExportHelper::toExcel($rows, ['Bad'], 'bad'),
                    static fn() => ExportHelper::dispatchTable($rows, ['Bad'], 'xls', 'bad'),
                    static fn() => ExportHelper::toExcelMulti([$good, $bad], 'bad'),
                    static fn() => ExportHelper::dispatchSections([$good, $bad], 'xlsx', 'bad'),
                ] as $export) {
                    $response->content = 'original';
                    $response->headers->set('Content-Disposition', 'inline');
                    $headers = $response->headers->toArray();
                    $precision = ini_get('precision');
                    try {
                        $export();
                        self::fail('Nonfinite number accepted');
                    } catch (BadRequestHttpException $e) {
                        self::assertStringContainsString('!A' . ($index + 2), $e->getMessage());
                    }
                    self::assertSame($precision, ini_get('precision'));
                    self::assertSame($headers, $response->headers->toArray());
                    self::assertSame('original', $response->content);
                    self::assertStringStartsWith('PK', $this->download(ExportHelper::toExcel([[2.5]], ['Good'], 'ok'), 'ok'));
                }
            }
        }
    }

    public function testRequiredNumericCellsAndMissingDisclosureRejectFallback(): void
    {
        foreach ([[[PHP_INT_MAX], ['rejectNumericFallback' => true]], [[1, PHP_FLOAT_MAX], []]] as [$row, $options]) {
            try {
                ExportHelper::excelContent([$row], ['Amount'], [], $options);
                self::fail('Unsafe number was accepted');
            } catch (BadRequestHttpException $e) {
                self::assertStringContainsString('Export!', $e->getMessage());
            }
        }
    }

    public function testNestedWorkbooksRestorePrecisionAndPreserveTheFirstFailure(): void
    {
        $previous = ini_get('precision');
        $nested = new class() {
            public array $seen = [];

            public function __toString(): string
            {
                $this->seen[] = ini_get('precision');
                ExportHelper::excelContent([[123456.78]], ['Number']);
                try {
                    ExportHelper::excelContent([[NAN]], ['Bad']);
                } catch (BadRequestHttpException $e) {
                    $this->seen[] = ini_get('precision');
                }
                return 'nested';
            }
        };
        try {
            ini_set('precision', '5');
            $bytes = ExportHelper::excelContent([[$nested], [123456.78]], ['Value']);
            self::assertSame('5', ini_get('precision'));
            self::assertSame(['-1', '-1'], $nested->seen);
            $this->assertWorkbook($bytes, ['Export' => [['Value'], ['nested'], [123456.78]]]);

            $invalid = new class() {
                public function __toString(): string
                {
                    ini_set('precision', '17');
                    throw new \LogicException('Original failure');
                }
            };
            try {
                ExportHelper::excelContent([[$invalid], [NAN]], ['Bad']);
                self::fail('First failure lost');
            } catch (\LogicException $exception) {
                self::assertSame('Original failure', $exception->getMessage());
            }
            self::assertSame('5', ini_get('precision'));
        } finally {
            ini_set('precision', $previous);
        }
    }

    public function testFallbackIsLocalToTheAffectedCellsAndWorksheet(): void
    {
        $sections = [
            ['title' => 'Totals', 'headers' => ['Quantity', 'Amount'], 'rows' => [[3, 19.99]]],
            [
                'title' => 'Detail', 'headers' => ['Quantity', 'Amount'],
                'rows' => [[1, PHP_INT_MAX], [2, 0.1 + 0.2], [3, 19.99]],
                'options' => ['columnWidths' => ['B' => 28], 'literalStrings' => true],
            ],
        ];
        $response = ExportHelper::dispatchSections($sections, 'xlsx', 'detail');
        $this->assertWorkbook($this->download($response, 'detail'), [
            'Totals' => [['Quantity', 'Amount'], [3, 19.99]],
            'Detail' => [['Quantity', 'Amount'], [1, (string)PHP_INT_MAX], [2, '0.30000000000000004'], [3, 19.99]],
        ], static function(Worksheet $sheet): void {
            if ($sheet->getTitle() === 'Totals') {
                self::assertSame([], $sheet->getComments());
                return;
            }
            self::assertSame(['B1'], array_keys($sheet->getComments()));
            self::assertSame('A1:B4', $sheet->getAutoFilter()->getRange());
            self::assertSame(28.0, $sheet->getColumnDimension('B')->getWidth());
            self::assertStringContainsString('⚠', $sheet->getStyle('B3')->getNumberFormat()->getFormatCode());
            self::assertSame('General', $sheet->getStyle('B4')->getNumberFormat()->getFormatCode());
        });
    }

    public function testEmptySheetAndMissingSheetListHaveDistinctResults(): void
    {
        $this->assertWorkbook(ExportHelper::excelContent([['ignored']], []), ['Export' => []]);
        $this->assertWorkbook($this->download(ExportHelper::toExcelMulti([null], 'empty'), 'empty'), ['Worksheet' => []]);
        $this->expectException(BadRequestHttpException::class);
        ExportHelper::toExcelMulti([], 'empty');
    }

    public function testPopulationFailureDoesNotChangeDownloadAndCanBeRetried(): void
    {
        $response = Craft::$app->getResponse();
        $response->content = 'unchanged';
        $response->headers->set('Content-Disposition', 'inline');
        try {
            ExportHelper::toExcelMulti([['headers' => ['A']], ['headers' => ['B'], 'rows' => [[new \stdClass()]]]], 'bad');
            self::fail('Unsupported cell was accepted');
        } catch (\PhpOffice\PhpSpreadsheet\Exception) {
            self::assertSame('unchanged', $response->content);
            self::assertSame('inline', $response->headers->get('Content-Disposition'));
        }
        $this->assertWorkbook($this->download(ExportHelper::toExcelMulti([['headers' => ['OK']]], 'ok'), 'ok'), ['Sheet 1' => [['OK']]]);
    }

    public function testShortFinalWriteIsNeverDeliveredAndRetrySucceeds(): void
    {
        // Intercept only the final ZipStream write in a child with real dependencies.
        // Both the position and the stream size will agree on the truncated length.
        $probe = <<<'PHP'
            namespace ZipStream {
                function fwrite($stream, $data, ...$args) {
                    if ($GLOBALS['short'] && str_starts_with($data, "PK\x05\x06")) {
                        $GLOBALS['writes'][] = \fwrite($stream, $data, strlen($data) - 1);
                        return end($GLOBALS['writes']);
                    }
                    return \fwrite($stream, $data, ...$args);
                }
            }
            namespace {
                class Craft {
                    public static function t($category, $message) { return $message; }
                }
            }
            namespace yii\web {
                class BadRequestHttpException extends \Exception {}
            }
            namespace lindemannrock\base\helpers {
                require $argv[1];
                require $argv[2];
                $short = true;
                $writes = [];
                foreach ([false, true] as $multi) {
                    try {
                        if ($multi) {
                            ExportHelper::toExcelMulti([['headers' => ['a']], ['headers' => ['b']]], 'all');
                        } else {
                            ExportHelper::excelContent([[1]], ['a']);
                        }
                        throw new \LogicException('Delivered partial output');
                    } catch (\yii\web\BadRequestHttpException $e) {
                        echo $e->getMessage() . "\n";
                    }
                }
                echo implode(',', $writes) . "\n";
                $short = false;
                echo base64_encode(ExportHelper::excelContent([[1]], ['a']));
            }
            PHP;
        $process = new Process([
            PHP_BINARY, '-d', 'sys_temp_dir=' . $this->createTrackedTempDirectory('short-write'),
            '-r', $probe, '--', Craft::$app->getVendorPath() . '/autoload.php', (new ReflectionClass(ExportHelper::class))->getFileName(),
        ]);
        $process->mustRun();
        self::assertSame('', $process->getErrorOutput());
        [$single, $multiple, $counts, $retry] = explode("\n", $process->getOutput());
        self::assertSame('Failed to read generated Excel file.', $single);
        self::assertSame($single, $multiple);
        self::assertSame('21,21', $counts);
        $this->assertWorkbook(base64_decode($retry, true), ['Export' => [['a'], [1]]]);
    }

    public function testWorkbookFailuresReleaseResourcesAndPreserveFirstException(): void
    {
        // Keep doubles out of the application. Empty headers bypass cell formatting.
        $probe = <<<'PHP'
            namespace {
                class Craft {
                    public static function t($category, $message) { return $message; }
                }
                function reject($step) {
                    if (in_array($step, $GLOBALS['faults'], true)) {
                        throw new RuntimeException($step);
                    }
                }
            }
            namespace yii\web {
                class BadRequestHttpException extends \Exception {}
            }
            namespace PhpOffice\PhpSpreadsheet\Worksheet {
                class Worksheet {
                    function setTitle($title) { reject('title'); }
                }
            }
            namespace PhpOffice\PhpSpreadsheet {
                class Spreadsheet {
                    function __construct() { reject('construct'); }
                    function getActiveSheet() { return new Worksheet\Worksheet(); }
                    function createSheet() { reject('sheet'); return $this->getActiveSheet(); }
                    function disconnectWorksheets() {
                        ++$GLOBALS['disconnected'];
                        reject('disconnect');
                    }
                }
            }
            namespace PhpOffice\PhpSpreadsheet\Writer {
                class Xlsx {
                    function __construct($book) { reject('writer'); }
                    function save($file) {
                        if ($GLOBALS['fault'] === 'empty') { return; }
                        fwrite($file, str_repeat('X', 30));
                        reject('save');
                        if ($GLOBALS['fault'] !== 'malformed') {
                            fwrite($file, "PK\x05\x06" . str_repeat("\0", 18));
                        }
                    }
                }
            }
            namespace lindemannrock\base\helpers {
                require $argv[1];
                function fopen($path, $mode) {
                    if ($path !== 'php://memory') { throw new \LogicException('Spillable output'); }
                    return $GLOBALS['stream'] = $GLOBALS['fault'] === 'open' ? false : \fopen($path, $mode);
                }
                function fflush($file) { return $GLOBALS['fault'] !== 'flush' && \fflush($file); }
                function ftell($file) { return $GLOBALS['fault'] === 'tell' ? false : \ftell($file); }
                function fstat($file) {
                    return match ($GLOBALS['fault']) {
                        'stat' => false,
                        'size' => ['size' => \ftell($file) + 1],
                        default => \fstat($file),
                    };
                }
                function rewind($file) { return $GLOBALS['fault'] !== 'seek' && \rewind($file); }
                function stream_get_contents($file) {
                    $bytes = \stream_get_contents($file);
                    return match ($GLOBALS['fault']) {
                        'read' => false,
                        'short' => substr($bytes, 1),
                        default => $bytes,
                    };
                }
                function fclose($file) {
                    \fclose($file);
                    reject('closing');
                    return $GLOBALS['fault'] !== 'close';
                }
                foreach ([false, true] as $multi) {
                    foreach (array_slice($argv, 2) as $fault) {
                        if ($fault === 'sheet' && !$multi) { continue; }
                        $faults = explode(',', $fault);
                        $stream = null;
                        $disconnected = 0;
                        try {
                            if ($multi) {
                                ExportHelper::toExcelMulti([[], []], 'all');
                            } else {
                                ExportHelper::excelContent([], []);
                            }
                            throw new \LogicException("Accepted $fault");
                        } catch (\yii\web\BadRequestHttpException|\RuntimeException $e) {
                            echo $e->getMessage() . "\n";
                        }
                        if (is_resource($stream) || $disconnected !== (int)($fault !== 'construct')) {
                            throw new \LogicException("Cleanup failed for $fault");
                        }
                    }
                }
            }
            PHP;
        $throws = ['construct', 'title', 'writer', 'save', 'closing', 'disconnect', 'save,closing,disconnect', 'title,disconnect'];
        $failures = ['empty', 'malformed', 'flush', 'tell', 'stat', 'size', 'seek', 'read', 'short', 'close'];
        $process = new Process([
            PHP_BINARY, '-r', $probe, '--', (new ReflectionClass(ExportHelper::class))->getFileName(),
            ...$throws, 'open', ...$failures, 'sheet',
        ]);
        $process->mustRun();
        self::assertSame('', $process->getErrorOutput());
        $expected = "construct\ntitle\nwriter\nsave\nclosing\ndisconnect\nsave\ntitle\nFailed to create temporary Excel file.\n";
        $expected .= str_repeat("Failed to read generated Excel file.\n", count($failures));
        self::assertSame($expected . $expected . "sheet\n", $process->getOutput());
    }

    private function download(Response $response, string $filename): string
    {
        self::assertSame('attachment; filename="' . $filename . '"', $response->headers->get('Content-Disposition'));
        self::assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet; charset=utf-8', $response->headers->get('Content-Type'));
        self::assertSame('no-cache, no-store, must-revalidate', $response->headers->get('Cache-Control'));
        self::assertIsString($response->content);
        return $response->content;
    }

    private function assertWorkbook(string $bytes, array $expected, ?callable $check = null): void
    {
        $path = $this->createTrackedTempDirectory('workbook') . '/book.xlsx';
        self::assertSame(strlen($bytes), file_put_contents($path, $bytes));
        $zip = new ZipArchive();
        self::assertTrue($zip->open($path, ZipArchive::CHECKCONS));
        try {
            $xml = static function(string $name) use ($zip): \SimpleXMLElement {
                $part = $zip->getFromName($name);
                self::assertIsString($part, $name);
                $parsed = simplexml_load_string($part);
                self::assertInstanceOf(\SimpleXMLElement::class, $parsed);
                return $parsed;
            };
            $xml('[Content_Types].xml');
            $xml('_rels/.rels');
            $xml('xl/styles.xml');
            $workbook = $xml('xl/workbook.xml');
            self::assertCount(count($expected), $workbook->sheets->sheet);
            $targets = [];
            foreach ($xml('xl/_rels/workbook.xml.rels')->Relationship as $rel) {
                if (str_ends_with((string)$rel['Type'], '/worksheet')) {
                    $targets[(string)$rel['Id']] = (string)$rel['Target'];
                }
            }
            self::assertCount(count($expected), $targets);
            foreach (array_keys($expected) as $index => $title) {
                $sheet = $workbook->sheets->sheet[$index];
                self::assertSame($title, (string)$sheet['name']);
                $id = (string)$sheet->attributes('r', true)['id'];
                self::assertSame('worksheets/sheet' . ($index + 1) . '.xml', $targets[$id]);
                $data = $xml('xl/' . $targets[$id])->sheetData;
                self::assertCount(count($expected[$title]), $data->row);
                foreach ($expected[$title] as $row => $values) {
                    self::assertSame($row + 1, (int)$data->row[$row]['r']);
                    self::assertSame(Coordinate::stringFromColumnIndex(count($values)) . ($row + 1), (string)$data->row[$row]->c[count($values) - 1]['r']);
                }
            }
        } finally {
            $zip->close();
        }

        $book = IOFactory::load($path);
        try {
            self::assertSame(array_keys($expected), $book->getSheetNames());
            foreach ($book->getAllSheets() as $sheet) {
                $rows = $expected[$sheet->getTitle()];
                self::assertSame($rows ?: [[null]], $sheet->toArray(null, false, false));
                foreach ($rows as $row => $values) {
                    foreach ($values as $col => $value) {
                        $type = match (gettype($value)) {
                            'NULL' => 'null',
                            'boolean' => 'b',
                            'string' => 's',
                            default => 'n',
                        };
                        self::assertSame($type, $sheet->getCell([$col + 1, $row + 1])->getDataType());
                    }
                }
                if ($check !== null) {
                    $check($sheet);
                }
            }
        } finally {
            $book->disconnectWorksheets();
        }
    }
}

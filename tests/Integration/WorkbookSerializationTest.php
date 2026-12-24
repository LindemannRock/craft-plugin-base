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
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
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

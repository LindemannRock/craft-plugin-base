<?php
/**
 * LindemannRock Plugin Base
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

declare(strict_types=1);

namespace lindemannrock\base\tests\Integration;

use lindemannrock\base\export\StreamingXlsxWriter;
use lindemannrock\base\export\XlsxArchive;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\Process\Process;
use ZipArchive;

/**
 * @since 5.44.0
 */
final class StreamingXlsxWriterTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir() . '/base-xlsx-' . bin2hex(random_bytes(12));
        mkdir($this->directory, 0700);
        file_put_contents($this->directory . '/other', 'keep');
    }

    protected function tearDown(): void
    {
        try {
            foreach (glob($this->directory . '/*') as $path) {
                unlink($path);
            }
            rmdir($this->directory);
        } finally {
            parent::tearDown();
        }
    }

    public function testFinishedWorkbookTransfersOnlyTheVerifiedFile(): void
    {
        $writer = new StreamingXlsxWriter($this->directory);
        $writer->beginSheet('A/B', ['=1+1', 'Phone', 'Qty', 'Flag', 'Blank', 'Empty'], [32, 22, 12, 10, 9, 8]);
        $writer->row(["  東京 & دبي 😀\r\n\t\r ", '+001', 19.99, false, null, '']);
        $writer->row(['_x0041__x005F_', 'https://example.org', -999999999999999, true, null, '001']);
        $writer->endSheet();
        $writer->beginSheet('Empty', ['Column'], filter: false, freeze: false);
        $writer->endSheet();
        $result = $writer->finish();
        $writer->abort();
        $writer->abort();
        $path = $result['path'];
        self::assertSame($this->directory, dirname($path));
        self::assertSame(filesize($path), $result['bytes']);
        self::assertSame(hash_file('sha256', $path), $result['sha256']);
        self::assertSame([3, 1], array_column($result['sheets'], 'rows'));
        self::assertSame([6, 1], array_column($result['sheets'], 'columns'));
        self::assertCount(2, glob($this->directory . '/*'));
        $zip = new ZipArchive();
        self::assertTrue($zip->open($path));
        try {
            $xml = $zip->getFromName('xl/worksheets/sheet1.xml');
            self::assertStringContainsString('😀&#13;' . "\n\t" . '&#13; ', $xml);
            self::assertStringContainsString('_x005F_x0041__x005F_x005F_', $xml);
            self::assertStringContainsString('<c r="E2" s="0"/><c r="F2" s="0" t="inlineStr"><is><t xml:space="preserve"></t>', $xml);
            self::assertStringNotContainsString('<f', $xml);
            self::assertStringNotContainsString('hyperlink', $xml);
        } finally {
            $zip->close();
        }
        $book = IOFactory::load($path);
        try {
            self::assertSame(['A-B', 'Empty'], $book->getSheetNames());
            $sheet = $book->getSheet(0);
            self::assertSame('A2', $sheet->getFreezePane());
            self::assertSame('A1:F3', $sheet->getAutoFilter()->getRange());
            self::assertTrue($sheet->getStyle('A1')->getFont()->getBold());
            self::assertSame(32.0, $sheet->getColumnDimension('A')->getWidth());
            self::assertSame('=1+1', (string)$sheet->getCell('A1')->getValue());
            self::assertSame('+001', (string)$sheet->getCell('B2')->getValue());
            self::assertSame(19.99, $sheet->getCell('C2')->getValue());
            self::assertFalse($sheet->getCell('D2')->getValue());
            self::assertNull($sheet->getCell('E2')->getValue());
            self::assertSame(1, $book->getSheet(1)->getHighestRow());
            self::assertSame('', $book->getSheet(1)->getAutoFilter()->getRange());
        } finally {
            $book->disconnectWorksheets();
        }
        unlink($path);
        $this->assertClean();
    }

    public function testUnsupportedCellsRejectTheWholeAttemptWithLocationOnly(): void
    {
        foreach ([INF, -INF, NAN, PHP_FLOAT_MIN, PHP_FLOAT_MIN / 2, PHP_FLOAT_MAX, 0.1 + 0.2, 1000000000000000,
            -1000000000000000, [], new \stdClass(), "secret\0", "secret\xff", '_x000D_x0041_',
            str_repeat('😀', 16384), str_repeat("\n", 254), ] as $bad) {
            $writer = new StreamingXlsxWriter($this->directory);
            $writer->beginSheet('Private', ['A', 'B']);
            try {
                $writer->row(['secret', $bad]);
                self::fail('Accepted lossy data');
            } catch (RuntimeException $e) {
                self::assertMatchesRegularExpression('/^XLSX sheet 1 cell B2 cannot preserve (text|value)\.$/', $e->getMessage());
            }
            $this->assertClean();
        }
        $this->healthy();
    }

    public function testSheetLimitsShapeAndLifecycleAreFailClosed(): void
    {
        foreach ([
            fn($w) => $w->beginSheet('history', ['A']),
            fn($w) => $w->beginSheet(str_repeat('😀', 16), ['A']),
            fn($w) => $w->beginSheet('a:b', ['A']),
            fn($w) => $w->beginSheet('B', [1]),
            fn($w) => $w->beginSheet('B', ['A'], [256]),
            fn($w) => $w->beginSheet('B', array_fill(0, 16385, 'X')),
            fn($w) => $w->row([1]),
            fn($w) => $w->endSheet(),
        ] as $invalid) {
            $writer = new StreamingXlsxWriter($this->directory);
            $writer->beginSheet('A/B', ['A']);
            $writer->endSheet();
            try {
                $invalid($writer);
                self::fail('Accepted invalid sheet');
            } catch (RuntimeException) {
                $this->assertClean();
            }
        }
        foreach ([[], [1, 2], ['key' => 1]] as $row) {
            $writer = new StreamingXlsxWriter($this->directory);
            $writer->beginSheet('A', ['A']);
            try {
                $writer->row($row);
                self::fail('Accepted invalid row');
            } catch (RuntimeException) {
                $writer->abort();
                $this->assertClean();
            }
        }
    }

    public function testValidZipCannotHideMissingOrChangedCellsOrBrokenXml(): void
    {
        $writer = new StreamingXlsxWriter($this->directory);
        $writer->beginSheet('Rows', ['A', 'B']);
        $writer->row(['original', 12]);
        $writer->endSheet();
        $sheets = (new ReflectionProperty($writer, 'sheets'))->getValue($writer);
        $path = $writer->finish()['path'];
        $zip = new ZipArchive();
        $key = 'xl/worksheets/sheet1.xml';
        self::assertTrue($zip->open($path));
        $xml = $zip->getFromName($key);
        $zip->close();
        foreach ([
            preg_replace('~<row r="2">.*?</row>~', '', $xml),
            str_replace('<c r="B2" s="0" t="n"><v>12</v></c>', '', $xml),
            str_replace('original', 'modified', $xml),
            str_replace('>12<', '>13<', $xml),
            str_replace('r="B2"', 'r="A2"', $xml),
            str_replace('s="1"', 's="0"', $xml),
            str_replace('t="n"', 't="b"', $xml),
            substr($xml, 0, -1),
            $xml . '<trailing',
            '<!DOCTYPE worksheet SYSTEM "file:///unreachable">' . $xml,
        ] as $changed) {
            self::assertNotSame($xml, $changed);
            self::assertTrue($zip->open($path));
            self::assertTrue($zip->addFromString($key, $changed));
            self::assertTrue($zip->close());
            // Even a producer that signed the wrong bytes must fail semantic readback.
            $sheets[1]['length'] = strlen($changed);
            $sheets[1]['sha'] = hash('sha256', $changed);
            try {
                XlsxArchive::verify($path, $sheets);
                self::fail('Damaged sheet verified');
            } catch (RuntimeException $e) {
                self::assertStringContainsString('XLSX', $e->getMessage());
            }
        }
        unlink($path);
        $this->assertClean();
    }

    public function testShortWritesAndArchiveCloseUnderQuotaFailAndRecover(): void
    {
        $probe = <<<'PHP'
            require $argv[1];
            use lindemannrock\base\export\StreamingXlsxWriter;
            pcntl_signal(SIGXFSZ, SIG_IGN);
            $writer = new StreamingXlsxWriter($argv[2]);
            $writer->beginSheet('Probe', ['A']);
            if ($argv[3] === 'zip') {
                $writer->endSheet();
            }
            if (!posix_setrlimit(POSIX_RLIMIT_FSIZE, 1024, 1024)) {
                exit(2);
            }
            try {
                if ($argv[3] === 'zip') {
                    $writer->finish();
                } else {
                    $writer->row([str_repeat('X', 8192)]);
                }
                exit(3);
            } catch (RuntimeException $e) {
                echo $e->getMessage();
            }
            $writer->abort();
            PHP;
        foreach (['write' => 'short write', 'zip' => 'archive transfer'] as $mode => $expected) {
            $process = new Process([PHP_BINARY, '-d', 'display_errors=stderr', '-r', $probe, '--',
                dirname((new \ReflectionClass(\Composer\Autoload\ClassLoader::class))->getFileName(), 2) . '/autoload.php', $this->directory, $mode, ]);
            $process->mustRun();
            self::assertStringContainsString($expected, $process->getOutput());
            $this->assertClean();
            $this->healthy();
        }
    }

    private function healthy(): void
    {
        $writer = new StreamingXlsxWriter($this->directory);
        $writer->beginSheet('Healthy', ['Value']);
        foreach ([0.0, -0.0, 2.22507385850721E-308, 9.99999999999999E+307, 0.3, str_repeat('😀', 16383) . 'Z', str_repeat("\n", 253)] as $value) {
            $writer->row([$value]);
        }
        $writer->endSheet();
        $file = $writer->finish();
        self::assertSame(8, $file['sheets'][0]['rows']);
        unlink($file['path']);
        $this->assertClean();
    }

    private function assertClean(): void
    {
        self::assertSame(['.', '..', 'other'], scandir($this->directory));
        self::assertSame('keep', file_get_contents($this->directory . '/other'));
    }
}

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
use craft\web\Response as WebResponse;
use DateTime;
use DateTimeZone;
use lindemannrock\base\helpers\DateFormatHelper;
use lindemannrock\base\helpers\ExportHelper;
use lindemannrock\base\testing\IntegrationTestCase;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use ReflectionClass;
use Symfony\Component\Process\Process;
use ZipArchive;

/**
 * Pins the contract for {@see ExportHelper::getConfig()} — the 4-layer cascade
 * resolving the `exports` enable map for each plugin.
 *
 * Cascade order (low → high priority):
 *   1. DEFAULT_FORMATS (hardcoded)
 *   2. Base config:     'exports' in config/lindemannrock-base.php
 *   3. Plugin Settings: $settings->exportsCsv / exportsJson / exportsExcel
 *   4. Plugin config:   'exports' in config/{handle}.php
 *
 * The May 2026 rollout introduced two bugs in this cascade that the umbrella
 * partial's override-warning UX caught only after browser testing: an
 * incorrect priority (Settings model used to win over plugin config) and
 * dynamic property access PHPStan flagged. These tests pin the post-fix
 * behaviour. Driving real config-file inputs through the helper still
 * requires a stub for Craft's config service that this suite doesn't have —
 * tests below exercise the cache + shape contract directly.
 *
 * @since 5.25.0
 */
final class ExportHelperTest extends IntegrationTestCase
{
    private object $originalResponse;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalResponse = Craft::$app->getResponse();
        Craft::$app->set('response', new WebResponse());

        // Each test starts from an empty cache so on-disk config (if any)
        // re-resolves cleanly per case.
        ExportHelper::clearConfigCache();
    }

    protected function tearDown(): void
    {
        ExportHelper::clearConfigCache();
        Craft::$app->set('response', $this->originalResponse);

        parent::tearDown();
    }

    public function testGetConfigReturnsHashWithCsvJsonExcelBooleanKeys(): void
    {
        $config = ExportHelper::getConfig();

        // The format key set is fixed at exactly these three. Adding a key
        // here would require updating ExportFormatSettingsTrait, the
        // partial, and the umbrella dispatch — pin so a drive-by addition
        // doesn't slip in.
        self::assertSame(['csv', 'json', 'excel'], array_keys($config));
        foreach ($config as $format => $enabled) {
            self::assertIsBool($enabled, "format '$format' must resolve to a bool");
        }
    }

    public function testGetConfigPopulatesCacheKeyedByPluginHandle(): void
    {
        ExportHelper::getConfig();
        ExportHelper::getConfig('some-handle');

        $cache = self::readConfigCache();

        // No handle uses the `__base__` sentinel so the no-plugin path is
        // cacheable too. Without this, every page render that calls
        // getConfig() reads config files fresh.
        self::assertArrayHasKey('__base__', $cache);
        self::assertArrayHasKey('some-handle', $cache);
    }

    public function testRepeatCallsReturnCachedResultWithoutReReadingConfig(): void
    {
        // Poison the cache directly so we know the helper isn't going back
        // to disk. If anyone refactors getConfig() to skip the cache check,
        // this returns the on-disk shape (default ['csv'=>true,…]) instead
        // of the sentinel and the assertion fails.
        self::writeConfigCache(['__base__' => ['csv' => false, 'json' => false, 'excel' => false]]);

        $config = ExportHelper::getConfig();

        self::assertSame(['csv' => false, 'json' => false, 'excel' => false], $config);
    }

    public function testClearConfigCacheEmptiesAllEntries(): void
    {
        self::writeConfigCache([
            '__base__' => ['csv' => true, 'json' => false, 'excel' => true],
            'some-handle' => ['csv' => false, 'json' => false, 'excel' => false],
        ]);

        ExportHelper::clearConfigCache();

        self::assertSame([], self::readConfigCache());
    }

    public function testGetConfigWithNonExistentPluginHandleDoesNotErrorAndReturnsExpectedShape(): void
    {
        // A handle that no plugin owns — `getPlugin()` returns null and the
        // helper must fall through silently to the base+defaults layers
        // rather than throwing. Pin this so a future refactor that assumes
        // `getPlugin()` is non-null doesn't break consumer plugins.
        $config = ExportHelper::getConfig('definitely-not-a-real-plugin-' . uniqid());

        self::assertSame(['csv', 'json', 'excel'], array_keys($config));
        foreach ($config as $enabled) {
            self::assertIsBool($enabled);
        }
    }

    public function testIsFormatEnabledAliasesXlsxToExcel(): void
    {
        // Poison the cache so we know what 'excel' resolves to without
        // depending on on-disk config state.
        self::writeConfigCache(['__base__' => ['csv' => true, 'json' => false, 'excel' => true]]);

        // The FORMAT_ALIASES map ('xlsx' / 'xls' → 'excel') is what lets
        // URL params and Excel-file extensions pass through `isFormatEnabled`
        // without callers having to canonicalize first.
        self::assertTrue(ExportHelper::isFormatEnabled('xlsx'));
        self::assertTrue(ExportHelper::isFormatEnabled('xls'));
        self::assertTrue(ExportHelper::isFormatEnabled('excel'));

        // And the negative case — alias still routes when the format is off.
        self::writeConfigCache(['__base__' => ['csv' => true, 'json' => false, 'excel' => false]]);
        self::assertFalse(ExportHelper::isFormatEnabled('xlsx'));
    }

    public function testNormalizeFormatAndExtensionForFormatHandleExcelAliases(): void
    {
        self::assertSame('excel', ExportHelper::normalizeFormat(' XLSX '));
        self::assertSame('excel', ExportHelper::normalizeFormat('xls'));
        self::assertSame('csv', ExportHelper::normalizeFormat('CSV'));
        self::assertSame('xlsx', ExportHelper::extensionForFormat('excel'));
        self::assertSame('xlsx', ExportHelper::extensionForFormat('xlsx'));
        self::assertSame('json', ExportHelper::extensionForFormat('json'));
    }

    public function testAssertFormatEnabledThrowsForDisabledFormat(): void
    {
        self::writeConfigCache(['__base__' => ['csv' => true, 'json' => false, 'excel' => true]]);

        ExportHelper::assertFormatEnabled('csv');

        $this->expectException(\yii\web\BadRequestHttpException::class);
        ExportHelper::assertFormatEnabled('json');
    }

    public function testMergeFormatConfigPinsCascadePriority(): void
    {
        $config = ExportHelper::mergeFormatConfig(
            ['csv' => true, 'json' => false, 'excel' => true],
            ['json' => true, 'excel' => false],
            ['json' => false, 'excel' => null],
            ['csv' => false],
        );

        self::assertSame(
            [
                'csv' => false,
                'json' => false,
                'excel' => false,
            ],
            $config,
        );
    }

    public function testGetEnabledFormatsReturnsOnlyTrueKeys(): void
    {
        self::writeConfigCache(['__base__' => ['csv' => true, 'json' => false, 'excel' => true]]);

        // Order is insertion-order from the underlying config hash; assert
        // the set, not the sequence, so a future reorder doesn't break this.
        self::assertEqualsCanonicalizing(['csv', 'excel'], ExportHelper::getEnabledFormats());
    }

    public function testNativeNumbersRoundTripAcrossRuntimePrecisionSettings(): void
    {
        $numbers = [
            0.0, -0.0, 1.0, -4.0, 12.34, round(12.345, 2), 0.1 + 0.2, 1.23456789123456,
            1234567890123.45, 123456.78, 999999999999999.0, 1000000000000000.0,
            999999999999999, 1000000000000001, PHP_INT_MIN, PHP_INT_MAX,
            -1.2e-300, 1.2e300, -1e20, 1e-8, PHP_FLOAT_MAX, PHP_FLOAT_MIN, 5e-324,
        ];
        $precision = ini_get('precision');
        $serialization = ini_get('serialize_precision');
        try {
            foreach ([14, 5, 17, -1] as $p) {
                ini_set('precision', (string)$p);
                foreach ([-1, 5, 14, 17] as $s) {
                    ini_set('serialize_precision', (string)$s);
                    $csv = self::parseCsv(ExportHelper::csvContent([$numbers], ['Values']))[1];
                    $json = ExportHelper::jsonContent($numbers, [], false);
                    $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
                    self::assertStringStartsWith('[0,-0,1,-4,12.34,12.35,0.30000000000000004,1.23456789123456,1234567890123.45,123456.78,', $json);
                    self::assertSame(['0', '-0', '1', '-4', '12.34', '12.35', '0.30000000000000004'], array_slice($csv, 0, 7));
                    foreach ($numbers as $i => $number) {
                        self::assertTrue(is_numeric($csv[$i]));
                        if (is_int($number)) {
                            self::assertSame((string)$number, $csv[$i]);
                            self::assertSame($number, $decoded[$i]);
                        } else {
                            self::assertSame(pack('E', $number), pack('E', (float)$csv[$i]));
                            self::assertTrue(is_int($decoded[$i]) || is_float($decoded[$i]));
                            self::assertSame($number, (float)$decoded[$i]);
                        }
                    }
                    self::assertSame((string)$p, ini_get('precision'));
                    self::assertSame((string)$s, ini_get('serialize_precision'));
                }
            }
        } finally {
            ini_set('precision', $precision);
            ini_set('serialize_precision', $serialization);
        }
    }

    public function testCsvDistinguishesNativeExponentsFromGuardedStringsThroughDelivery(): void
    {
        $rows = [[1234567890123.45, -1.2e-300, '-1.2E-300', '12.3400', '+971501234567', '00123', '=2', "東京;\n|", true, false, null]];
        $headers = ['Values'];
        self::assertSame(
            "Values\n1234567890123.45;-1.2E-300;'-1.2E-300;12.3400;+971501234567;00123;'=2;|東京;\n|||;1;;\n",
            ExportHelper::csvContent($rows, $headers, [], ';', '|'),
        );
        $expected = "Values\n1234567890123.45,-1.2E-300,'-1.2E-300,12.3400,+971501234567,00123,'=2,\"東京;\n|\",1,,\n";
        self::assertSame($expected, ExportHelper::toCsv($rows, $headers, 'data.csv')->content);
        self::assertSame($expected, ExportHelper::dispatchTable($rows, $headers, 'csv', 'data.csv')->content);
        $sections = [['filename' => 'data', 'headers' => $headers, 'rows' => $rows]];
        self::assertZipMembers(ExportHelper::dispatchSections($sections, 'csv', 'data.zip')->content, ['data.csv' => $expected]);
    }

    public function testJsonDownloadsPreserveProjectedNumbersAndLiteralStrings(): void
    {
        $previous = ini_set('serialize_precision', '5');
        try {
            $rows = [['amount' => 123456.78, 'date' => '2026-05-22 10:15:30']];
            $payload = ['ratio' => (object)['video' => 16 / 9], 'texts' => ['12.3400', '00123', '+971501234567', "東京\n\xff"]];
            $expected = '{"ratio":{"video":1.7777777777777777},"texts":["12.3400","00123","+971501234567","東京\n�"]}';
            self::assertSame($expected, ExportHelper::toJson($payload, 'a.json', [], false)->content);
            $pretty = ExportHelper::dispatchTable($rows, [], 'json', 'a.json', [], [], $payload)->content;
            self::assertStringContainsString("\n    \"ratio\": {", $pretty);
            self::assertEquals(json_decode($expected), json_decode($pretty));
            $table = ExportHelper::dispatchTable($rows, [], 'json', 'a.json', ['date']);
            $item = json_decode($table->content)[0];
            self::assertSame(123456.78, $item->amount);
            self::assertSame(DateFormatHelper::toApiString(DateFormatHelper::toCraftTimezone($rows[0]['date'])), $item->date);
            $sections = [['key' => 'summary', 'rows' => $rows]];
            $default = ExportHelper::dispatchSections($sections, 'json', 'a.json')->content;
            self::assertSame($rows, json_decode($default, true)['summary']['rows']);
            self::assertSame($pretty, ExportHelper::dispatchSections($sections, 'json', 'a.json', $payload)->content);
            self::assertSame('5', ini_get('serialize_precision'));
        } finally {
            ini_set('serialize_precision', $previous);
        }
    }

    public function testJsonCallbacksAndFailuresLeaveWorkerPrecisionIntact(): void
    {
        $value = new class() implements \JsonSerializable {
            public int $calls = 0;

            public function jsonSerialize(): array
            {
                if (++$this->calls === 2) {
                    throw new \RuntimeException('Callback failed');
                }
                return [ini_get('serialize_precision'), ExportHelper::jsonContent([123456.78], [], false), 16 / 9];
            }
        };
        $previous = ini_set('serialize_precision', '5');
        try {
            $expected = '[{"nested":["-1","[123456.78]",1.7777777777777777]}]';
            $data = [(object)['nested' => $value]];
            self::assertSame($expected, ExportHelper::jsonContent($data, [], false));
            try {
                ExportHelper::jsonContent($data);
                self::fail('Expected callback failure');
            } catch (\RuntimeException $error) {
                self::assertSame('Callback failed', $error->getMessage());
            }
            self::assertSame('5', ini_get('serialize_precision'));
            $recursive = [];
            $recursive[] = &$recursive;
            foreach ([INF, -INF, NAN, $recursive] as $invalid) {
                try {
                    ExportHelper::jsonContent([$invalid]);
                    self::fail('Expected JSON rejection');
                } catch (\yii\web\BadRequestHttpException $error) {
                    self::assertSame(400, $error->statusCode);
                }
                self::assertSame('5', ini_get('serialize_precision'));
            }
            self::assertSame($expected, ExportHelper::jsonContent($data, [], false));
            self::assertSame(3, $value->calls);
            self::assertSame("Value\nINF\n-INF\n", ExportHelper::csvContent([[INF], [-INF]], ['Value']));
        } finally {
            ini_set('serialize_precision', $previous);
        }
    }

    public function testJsonCapturesReferencedAmountsAtEachCallback(): void
    {
        $shared = (object)['amount' => 0.0];
        $item = static fn(float $amount) => new class($shared, $amount) implements \JsonSerializable {
            public function __construct(private object $shared, private float $amount)
            {
            }

            public function jsonSerialize(): array
            {
                $this->shared->amount = $this->amount;
                return ['amount' => &$this->shared->amount];
            }
        };
        $rows = [$item(12.34), $item(56.78)];
        $previous = ini_get('serialize_precision');
        try {
            foreach (['5', '17', '14', '-1'] as $setting) {
                ini_set('serialize_precision', $setting);
                $result = json_decode(ExportHelper::jsonContent($rows, [], false), true, 512, JSON_THROW_ON_ERROR);
                self::assertSame([['amount' => 12.34], ['amount' => 56.78]], $result);
                self::assertSame(56.78, $shared->amount);
                self::assertSame($setting, ini_get('serialize_precision'));
            }
        } finally {
            ini_set('serialize_precision', $previous);
        }
    }

    public function testJsonCapturesMutableObjectsBeforeTheNextCallback(): void
    {
        $cursor = new DateTime('2026-12-01', new DateTimeZone('UTC'));
        $day = static fn(int $day) => new class($cursor, $day) implements \JsonSerializable {
            public function __construct(private DateTime $cursor, private int $day)
            {
            }

            public function jsonSerialize(): array
            {
                $this->cursor->setDate(2026, 12, $this->day);
                return ['day' => $this->cursor];
            }
        };
        $rows = [$day(1), $day(2)];
        $previous = ini_get('serialize_precision');
        try {
            foreach (['5', '17', '14', '-1'] as $setting) {
                ini_set('serialize_precision', $setting);
                $result = json_decode(ExportHelper::jsonContent($rows, [], false), false, 512, JSON_THROW_ON_ERROR);
                self::assertSame('2026-12-01 00:00:00.000000', $result[0]->day->date);
                self::assertSame('2026-12-02 00:00:00.000000', $result[1]->day->date);
                self::assertSame('02', $cursor->format('d'));
                self::assertSame($setting, ini_get('serialize_precision'));
            }
        } finally {
            ini_set('serialize_precision', $previous);
        }
    }

    public function testJsonRejectsAChangedPrecisionAndRecoversOnTheNextCall(): void
    {
        $changesPrecision = new class() implements \JsonSerializable {
            public function jsonSerialize(): float
            {
                ini_set('serialize_precision', '5');
                return 123456.78;
            }
        };
        $previous = ini_get('serialize_precision');
        try {
            foreach (['-1', '17'] as $setting) {
                ini_set('serialize_precision', $setting);
                try {
                    ExportHelper::jsonContent([$changesPrecision]);
                    self::fail('Expected rejection of a changed encoding precision.');
                } catch (\RuntimeException $error) {
                    self::assertSame('JSON precision changed during encoding.', $error->getMessage());
                }
                self::assertSame($setting, ini_get('serialize_precision'));
                self::assertSame('[123456.78]', ExportHelper::jsonContent([123456.78], [], false));
            }
        } finally {
            ini_set('serialize_precision', $previous);
        }
    }

    public function testJsonHonorsObjectShapeAndRestoresExactSettingsAfterCallbackChanges(): void
    {
        $previous = ini_get('serialize_precision');
        $value = new class() implements \JsonSerializable {
            public float $amount = 123456.78;

            public function jsonSerialize(): self
            {
                return $this;
            }
        };
        $mutating = new class() implements \JsonSerializable {
            public function jsonSerialize(): never
            {
                ini_set('serialize_precision', '14');
                throw new \RuntimeException('Failure after a setting change');
            }
        };
        try {
            foreach (['05', '-1'] as $setting) {
                ini_set('serialize_precision', $setting);
                $date = new class('2026-01-01T12:00:00+00:00') extends \DateTimeImmutable {
                };
                self::assertSame(json_encode([$date]), ExportHelper::jsonContent([$date], [], false));
                $items = [&$value, (object)[], [], (object)['0' => 16 / 9], new \ArrayObject(['nested' => $value])];
                self::assertSame('[{"amount":123456.78},{},[],{"0":1.7777777777777777},{"nested":{"amount":123456.78}}]', ExportHelper::jsonContent($items, [], false));
                self::assertInstanceOf(\JsonSerializable::class, $value);
                self::assertSame($setting, ini_get('serialize_precision'));
                try {
                    ExportHelper::jsonContent([$mutating]);
                    self::fail('Expected the original callback exception');
                } catch (\RuntimeException $error) {
                    self::assertSame('Failure after a setting change', $error->getMessage());
                }
                self::assertSame($setting, ini_get('serialize_precision'));
            }
        } finally {
            ini_set('serialize_precision', $previous);
        }
    }

    public function testRestrictedRuntimeNeverReturnsRoundedJson(): void
    {
        $probe = <<<'PHP'
            require $argv[1];
            use lindemannrock\base\helpers\ExportHelper;
            echo ExportHelper::csvContent([[123456.78]], ['N']);
            try {
                echo ExportHelper::jsonContent([123456.78], [], false);
            } catch (RuntimeException $error) {
                echo 'unavailable';
            }
            echo '/', ini_get('serialize_precision');
            PHP;
        foreach (['5' => 'unavailable', '-1' => '[123456.78]'] as $setting => $expected) {
            $process = new Process([
                PHP_BINARY, '-d', 'disable_functions=ini_set', '-d', 'precision=5', '-d', "serialize_precision=$setting",
                '-r', $probe, '--', (new ReflectionClass(ExportHelper::class))->getFileName(),
            ]);
            $process->mustRun();
            self::assertSame('', $process->getErrorOutput());
            self::assertSame("N\n123456.78\n$expected/$setting", $process->getOutput());
        }
    }

    public function testCsvLabelsUseTheRowGuardWithoutChangingJsonOrCallerData(): void
    {
        $headers = [
            'Name', '=1+2', '+A1', '-A1', '@name', '  =x', "\tX", "\rX", "\nX", '+42', '-12,50',
            '+971501234567', '001', '1E3', '-1e3', '12.00', '#N/A', 'a"b', 'a,b', 'a\\b', 'عربي', '東京', '', 'Name', "a\nb",
        ];
        $guarded = [
            'Name', "'=1+2", "'+A1", "'-A1", "'@name", "'  =x", "'\tX", "'\rX", "'\nX", '+42', '-12,50',
            '+971501234567', '001', '1E3', "'-1e3", '12.00', '#N/A', 'a"b', 'a,b', 'a\\b', 'عربي', '東京', '', 'Name', "a\nb",
        ];
        $record = "Name,'=1+2,'+A1,'-A1,'@name,\"'  =x\",\"'\tX\",\"'\rX\",\"'\nX\",+42,\"-12,50\","
            . "+971501234567,001,1E3,'-1e3,12.00,#N/A,\"a\"\"b\",\"a,b\",\"a\\b\",عربي,東京,,Name,\"a\nb\"\n";
        $rows = [$headers];
        $sections = [['key' => 'labels', 'title' => 'Labels', 'filename' => 'labels', 'headers' => $headers, 'rows' => $rows]];
        $before = serialize([$headers, $rows, $sections]);
        $csv = ExportHelper::csvContent($rows, $headers);
        self::assertSame($record . $record, $csv);
        self::assertSame([$guarded, $guarded], self::parseCsv($csv));
        $response = ExportHelper::toCsv($rows, $headers, 'labels.csv');
        (new \ReflectionMethod($response, 'prepare'))->invoke($response);
        self::assertSame($csv, $response->content);
        self::assertSame($csv, ExportHelper::dispatchTable($rows, $headers, 'csv', 'again.csv')->content);
        self::assertZipMembers(ExportHelper::dispatchSections($sections, 'csv', 'labels.zip')->content, ['labels.csv' => $csv]);
        self::assertZipMembers(ExportHelper::zipContent(['raw.csv' => "=1+2\n"]), ['raw.csv' => "=1+2\n"]);
        $json = ExportHelper::dispatchSections($sections, 'json', 'labels.json')->content;
        self::assertSame(['labels' => ['title' => 'Labels', 'headers' => $headers, 'rows' => $rows]], json_decode($json, true));
        $data = [['=1+2' => '@name', '+A1' => $headers]];
        $json = ExportHelper::dispatchTable($rows, $headers, 'json', 'labels.json', jsonData: $data)->content;
        self::assertSame($data, json_decode($json, true));
        self::assertSame($before, serialize([$headers, $rows, $sections]));
    }

    public function testGuardedHeadersKeepCustomCsvQuotingAndLargeFields(): void
    {
        $large = '=' . str_repeat('x', 2097153);
        $invalid = new class() {
            public function __toString(): string
            {
                throw new \RuntimeException('Cannot encode label');
            }
        };
        try {
            ExportHelper::toCsv([], ['=1+2', $invalid], 'failed.csv');
            self::fail('Invalid header accepted.');
        } catch (\RuntimeException $error) {
            self::assertSame('Cannot encode label', $error->getMessage());
            self::assertNull(Craft::$app->getResponse()->content);
        }
        $csv = ExportHelper::csvContent([], ['=1+2', "l'été;Paris", "a\\'b", $large], delimiter: ';', enclosure: "'");
        self::assertSame("'''=1+2';'l''été;Paris';'a\\'b';'''$large'\n", $csv);
        self::assertSame(["'=1+2", "l'été;Paris", "a\\'b", "'" . $large], str_getcsv($csv, ';', "'", '\\'));
    }

    public function testWorkbookLabelsAreLiteralAcrossSheetsAndDownloads(): void
    {
        $headers = [
            '=1+2', '+42', '1E3', '12.00', '#N/A', '001', '+971501234567', '-42', '+A1', '-A1',
            '@name', '  =x', "\tX", "\rX", "\nX", 'a"b,c\\d', 'عربي', '東京', '', '東京', "a\nb", 'Name',
        ];
        $rows = [$headers];
        $sheets = [
            ['title' => 'First', 'headers' => $headers, 'rows' => $rows],
            ['title' => 'Last', 'headers' => $headers, 'rows' => $rows, 'options' => ['columnWidths' => ['A' => 31]]],
        ];
        $before = serialize($sheets);
        try {
            ExportHelper::toExcel([[new \stdClass()]], $headers, 'failed.xlsx');
            self::fail('Invalid cell accepted.');
        } catch (\PhpOffice\PhpSpreadsheet\Exception) {
            self::assertNull(Craft::$app->getResponse()->content);
        }
        self::assertWorkbookLabels(ExportHelper::excelContent($rows, $headers), $headers, ['Export']);
        $response = ExportHelper::toExcel($rows, $headers, 'labels.xlsx');
        (new \ReflectionMethod($response, 'prepare'))->invoke($response);
        self::assertWorkbookLabels($response->content, $headers, ['Export']);
        self::assertWorkbookLabels(ExportHelper::dispatchTable($rows, $headers, 'xlsx', 'labels.xlsx')->content, $headers, ['Export']);
        self::assertWorkbookLabels(ExportHelper::toExcelMulti($sheets, 'both.xlsx')->content, $headers, ['First', 'Last']);
        self::assertWorkbookLabels(ExportHelper::dispatchSections($sheets, 'excel', 'both.xlsx')->content, $headers, ['First', 'Last']);
        self::assertSame($before, serialize($sheets));
    }

    private static function assertWorkbookLabels(string $bytes, array $headers, array $titles): void
    {
        $path = self::writeTempFile($bytes, 'xlsx');
        $zip = new ZipArchive();
        $opened = false;
        try {
            $opened = $zip->open($path, ZipArchive::CHECKCONS);
            self::assertTrue($opened);
            $xml = static function(string $name) use ($zip): \SimpleXMLElement {
                $source = $zip->getFromName("xl/$name.xml");
                self::assertIsString($source);
                return new \SimpleXMLElement($source);
            };
            $styles = $xml('styles');
            $strings = $xml('sharedStrings')->si;
            $sheets = $xml('workbook')->sheets->sheet;
            self::assertCount(count($titles), $sheets);
            foreach ($titles as $index => $title) {
                self::assertSame($title, (string)$sheets[$index]['name']);
                $sheet = $xml('worksheets/sheet' . ($index + 1));
                $cells = $sheet->sheetData->row[0]->c;
                self::assertCount(count($headers), $cells);
                foreach ($headers as $i => $header) {
                    $cell = $cells[$i];
                    self::assertSame(chr(65 + $i) . '1', (string)$cell['r']);
                    self::assertFalse(isset($cell->f));
                    if ($header === '') {
                        // The writer emits a styled blank without a shared string.
                        self::assertFalse(isset($cell->v));
                        continue;
                    }
                    self::assertSame('s', (string)$cell['t']);
                    self::assertTrue(isset($cell->v));
                    self::assertSame(str_replace("\r", "\n", $header), (string)$strings[(int)$cell->v]->t);
                }
                $data = $sheet->sheetData->row[1]->c;
                self::assertSame('s', (string)$data[0]['t']);
                self::assertFalse(isset($data[0]->f));
                self::assertSame('=1+2', (string)$strings[(int)$data[0]->v]->t);
                self::assertSame('42', (string)$data[1]->v);
                self::assertSame(1000.0, (float)$data[2]->v);
                self::assertSame('e', (string)$data[4]['t']);
                self::assertNotSame((string)$data[0]['s'], (string)$cells[0]['s']);
                $style = $styles->cellXfs->xf[(int)$cells[0]['s']];
                self::assertSame('1', (string)$styles->fonts->font[(int)$style['fontId']]->b['val']);
                self::assertSame('FF4A5568', (string)$styles->fills->fill[(int)$style['fillId']]->patternFill->fgColor['rgb']);
                self::assertSame('frozen', (string)$sheet->sheetViews->sheetView->pane['state']);
                self::assertSame('A2', (string)$sheet->sheetViews->sheetView->pane['topLeftCell']);
                self::assertSame('A1:V2', (string)$sheet->autoFilter['ref']);
                $column = $sheet->cols->col[0];
                if ($index === 0) {
                    self::assertSame('true', (string)$column['bestFit']);
                    self::assertGreaterThan(0, (float)$column['width']);
                } else {
                    self::assertSame(31.0, (float)$column['width']);
                }
            }
        } finally {
            if ($opened === true) {
                $zip->close();
            }
            unlink($path);
        }
    }

    public function testCsvContentIncludesEmptyHeadersAndEmptyRecords(): void
    {
        self::assertSame("\n", ExportHelper::csvContent([], []));
        self::assertSame("A,B\n", ExportHelper::csvContent([], ['A', 'B']));
        self::assertSame("A,B,C,D\n\n,1,,\n", ExportHelper::csvContent([[], [null, true, false, '']], ['A', 'B', 'C', 'D']));
    }

    public function testCsvContentPreservesEveryRecordAcrossTheSpillThreshold(): void
    {
        $field = str_repeat('a', 1023);
        $rows = array_fill(0, 2047, [$field]);
        $prefix = "h\n" . str_repeat($field . "\n", 2047);
        foreach ([2097151, 2097152, 2097153] as $size) {
            $last = str_repeat('z', $size - strlen($prefix) - 1);
            self::assertSame($prefix . $last . "\n", ExportHelper::csvContent([...$rows, [$last]], ['h']));
        }
    }

    public function testCsvDownloadPreservesOversizedHeadersAndFinalFieldsAroundShortRecords(): void
    {
        $header = str_repeat('H', 2097153);
        $last = str_repeat('界', 1000000);
        $response = ExportHelper::dispatchTable(
            [['b' => 'first', 'a' => '-42'], ['=x', '+12'], ["$last,\n\"end\"", null]],
            [$header, 'N'],
            'csv',
            'records.csv',
        );
        self::assertSame("$header,N\nfirst,-42\n'=x,+12\n\"$last,\n\"\"end\"\"\",\n", $response->content);
    }

    public function testCsvSectionsContainCompleteIndependentMembers(): void
    {
        $value = str_repeat('x', 1024);
        $sections = [
            ['filename' => 'data/large', 'headers' => ['h'], 'rows' => array_fill(0, 3000, [$value])],
            ['filename' => 'tail', 'headers' => ['Name'], 'rows' => [['a,b'], ['@end']]],
        ];
        $response = ExportHelper::dispatchSections($sections, 'csv', 'records.zip');
        self::assertZipMembers($response->content, [
            'data/large.csv' => "h\n" . str_repeat($value . "\n", 3000),
            'tail.csv' => "Name\n\"a,b\"\n'@end\n",
        ]);
    }

    public function testCsvEncodingFailureLeavesTheResponseUntouchedAndAllowsRetry(): void
    {
        $response = Craft::$app->getResponse();
        $response->content = 'original';
        $headers = $response->headers->toArray();
        $value = new class() {
            public function __toString(): string
            {
                throw new \RuntimeException('Cannot encode value');
            }
        };

        try {
            ExportHelper::toCsv([['first'], [$value]], ['Name'], 'failed.csv');
            self::fail('Expected the encoding exception.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Cannot encode value', $exception->getMessage());
        }
        self::assertSame('original', $response->content);
        self::assertSame($headers, $response->headers->toArray());
        self::assertSame("Name\nok\n", ExportHelper::toCsv([['ok']], ['Name'], 'retry.csv')->content);
    }

    public function testCsvStreamFailuresRejectPartialOutputAndReleaseTheStream(): void
    {
        // Keep namespace overrides confined to a child. Native memory streams have
        // no disk quota to exhaust, so inject failures at the PHP call boundaries.
        $probe = <<<'PHP'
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
                function fopen($path, $mode) {
                    global $fault, $stream;
                    return $stream = $fault === 'open' ? false : \fopen($path, $mode);
                }
                function fputcsv($file, $fields, ...$options) {
                    global $fault;
                    if ($fields === ['header']) {
                        return $fault === 'header' ? false : \fputcsv($file, $fields, ...$options);
                    }
                    return match ($fault) {
                        'write' => false,
                        'zero' => 0,
                        'partial' => fwrite($file, 'par'),
                        'count' => \fputcsv($file, $fields, ...$options) - 1,
                        'both' => throw new \RuntimeException('primary'),
                        default => \fputcsv($file, $fields, ...$options),
                    };
                }
                function rewind($file) {
                    return $GLOBALS['fault'] !== 'seek' && \rewind($file);
                }
                function stream_get_contents($file) {
                    return match ($GLOBALS['fault']) {
                        'read' => false,
                        'short' => "h\n",
                        default => \stream_get_contents($file),
                    };
                }
                function ftruncate($file, $size) {
                    return $GLOBALS['fault'] !== 'reset' && \ftruncate($file, $size);
                }
                function fclose($file) {
                    \fclose($file);
                    if ($GLOBALS['fault'] === 'both') {
                        throw new \RuntimeException('secondary');
                    }
                    return $GLOBALS['fault'] !== 'close';
                }
                foreach (array_slice($argv, 2) as $fault) {
                    try {
                        ExportHelper::csvContent([['partial']], ['header']);
                        throw new \LogicException("Accepted $fault");
                    } catch (\yii\web\BadRequestHttpException $exception) {
                        echo "$fault\n";
                    } catch (\RuntimeException $exception) {
                        echo $exception->getMessage() . "\n";
                    }
                    if (is_resource($stream)) {
                        throw new \LogicException("Leaked stream on $fault");
                    }
                }
            }
            PHP;
        $faults = ['open', 'header', 'write', 'zero', 'partial', 'count', 'seek', 'read', 'short', 'reset', 'close'];
        $process = new Process([PHP_BINARY, '-r', $probe, '--', (new ReflectionClass(ExportHelper::class))->getFileName(), ...$faults, 'both']);
        $process->mustRun();
        self::assertSame('', $process->getErrorOutput());
        self::assertSame(implode("\n", $faults) . "\nprimary\n", $process->getOutput());
    }

    public function testCsvContentQuotesCommasQuotesAndNewlines(): void
    {
        $csv = ExportHelper::csvContent(
            [
                [
                    'name' => 'Alice',
                    'note' => "comma, quote \" and\nnewline",
                    'score' => 42,
                ],
            ],
            ['Name', 'Note', 'Score'],
        );

        self::assertSame(
            "Name,Note,Score\nAlice,\"comma, quote \"\" and\nnewline\",42\n",
            $csv,
        );
    }

    public function testCsvContentPreservesBackslashesInHeadersAndQuotedValues(): void
    {
        $csv = ExportHelper::csvContent(
            [['C:\\docs\\\\file', "東京, \"مرحبا\"\na\\\"b", '', '=1+2']],
            ['File\\Name', 'Note', 'Empty', 'Formula'],
        );

        $expected = <<<'CSV'
            "File\Name",Note,Empty,Formula
            "C:\docs\\file","東京, ""مرحبا""
            a\"b",,'=1+2
            CSV;
        self::assertSame($expected . "\n", $csv);
    }

    public function testCsvContentEscapesCustomEnclosuresWithASemicolonDelimiter(): void
    {
        $csv = ExportHelper::csvContent(
            [["a\\'b", "l'été;Paris"]],
            ['A', 'B'],
            delimiter: ';',
            enclosure: "'",
        );

        self::assertSame("A;B\n'a\\'b';'l''été;Paris'\n", $csv);
    }

    public function testCsvContentSanitizesFormulaInjectionValues(): void
    {
        $csv = ExportHelper::csvContent(
            [
                ['value' => '=cmd|calc'],
                ['value' => '+SUM(A1:A2)'],
                ['value' => '-SUM(A1:A2)'],
                ['value' => '@HYPERLINK("https://example.test")'],
                ['value' => "\t=tab-prefixed"],
                ['value' => "\r=carriage-return-prefixed"],
                ['value' => "\n=newline-prefixed"],
                ['value' => '+123'],
                ['value' => '-123.45'],
            ],
            ['Value'],
        );

        self::assertSame(
            [
                ['Value'],
                ["'=cmd|calc"],
                ["'+SUM(A1:A2)"],
                ["'-SUM(A1:A2)"],
                ['\'@HYPERLINK("https://example.test")'],
                ["'\t=tab-prefixed"],
                ["'\r=carriage-return-prefixed"],
                ["'\n=newline-prefixed"],
                ['+123'],
                ['-123.45'],
            ],
            self::parseCsv($csv),
        );
    }

    public function testIsDangerousValueAllowsSignedNumericValuesOnly(): void
    {
        self::assertFalse(ExportHelper::isDangerousValue('+123'));
        self::assertFalse(ExportHelper::isDangerousValue('-123'));
        self::assertFalse(ExportHelper::isDangerousValue('+12.5'));
        self::assertFalse(ExportHelper::isDangerousValue('-12,5'));

        self::assertTrue(ExportHelper::isDangerousValue('+foo'));
        self::assertTrue(ExportHelper::isDangerousValue('-foo'));
        self::assertTrue(ExportHelper::isDangerousValue('  +foo'));
        self::assertTrue(ExportHelper::isDangerousValue('  =SUM(A1:A2)'));
    }

    public function testDateColumnFormattingUsesDatabaseStringsForCsvExcelAndApiStringsForJson(): void
    {
        $rows = [
            [
                'label' => 'sent',
                'dateCreated' => '2026-05-22 10:15:30',
                'untouched' => null,
            ],
        ];

        $localDate = DateFormatHelper::toCraftTimezone($rows[0]['dateCreated']);

        self::assertInstanceOf(DateTime::class, $localDate);
        self::assertSame(
            [
                [
                    'label' => 'sent',
                    'dateCreated' => DateFormatHelper::toDateTimeString($localDate),
                    'untouched' => null,
                ],
            ],
            ExportHelper::formatDateColumns($rows, ['dateCreated', 'untouched']),
        );
        self::assertSame(
            [
                [
                    'label' => 'sent',
                    'dateCreated' => DateFormatHelper::toApiString($localDate),
                    'untouched' => null,
                ],
            ],
            ExportHelper::formatDateColumnsForApi($rows, ['dateCreated', 'untouched']),
        );
    }

    public function testToJsonFormatsDateColumnsAndSetsDownloadHeaders(): void
    {
        $response = ExportHelper::toJson(
            [
                [
                    'name' => 'München',
                    'dateCreated' => '2026-05-22 10:15:30',
                ],
            ],
            "../unsafe\nname.json",
            ['dateCreated'],
        );

        $decoded = json_decode((string)$response->content, true);
        $localDate = DateFormatHelper::toCraftTimezone('2026-05-22 10:15:30');

        self::assertIsArray($decoded);
        self::assertInstanceOf(DateTime::class, $localDate);
        self::assertSame('München', $decoded[0]['name']);
        self::assertSame(DateFormatHelper::toApiString($localDate), $decoded[0]['dateCreated']);
        self::assertSame('application/json; charset=utf-8', $response->headers->get('Content-Type'));
        self::assertSame('attachment; filename="unsafename.json"', $response->headers->get('Content-Disposition'));
    }

    public function testJsonContentSupportsCompactOutputAndDateFormatting(): void
    {
        $json = ExportHelper::jsonContent(
            [
                [
                    'name' => 'Alice',
                    'dateCreated' => '2026-05-22 10:15:30',
                ],
            ],
            ['dateCreated'],
            false,
        );
        $decoded = json_decode($json, true);
        $localDate = DateFormatHelper::toCraftTimezone('2026-05-22 10:15:30');

        self::assertIsArray($decoded);
        self::assertInstanceOf(DateTime::class, $localDate);
        self::assertSame(DateFormatHelper::toApiString($localDate), $decoded[0]['dateCreated']);
        self::assertStringNotContainsString("\n", $json);
    }

    public function testToCsvSetsHeadersAndSanitizesFilename(): void
    {
        $response = ExportHelper::toCsv(
            [['name' => 'Alice']],
            ['Name'],
            "../unsafe\rname.csv",
        );

        self::assertSame("Name\nAlice\n", $response->content);
        self::assertSame('text/csv; charset=utf-8', $response->headers->get('Content-Type'));
        self::assertSame('attachment; filename="unsafename.csv"', $response->headers->get('Content-Disposition'));
    }

    public function testExcelContentFormatsDatesAndWritesDangerousValuesAsStrings(): void
    {
        $rows = [
            [
                'label' => '=SUM(A1:A2)',
                'dateCreated' => '2026-05-22 10:15:30',
            ],
        ];
        $content = ExportHelper::excelContent(
            $rows,
            ['Label', 'Date Created'],
            ['dateCreated'],
            ['sheetTitle' => 'Dangerous / Dates'],
        );
        $tempFile = self::writeTempFile($content, 'xlsx');

        try {
            $spreadsheet = IOFactory::load($tempFile);
            $sheet = $spreadsheet->getActiveSheet();
            $localDate = DateFormatHelper::toCraftTimezone($rows[0]['dateCreated']);

            self::assertInstanceOf(DateTime::class, $localDate);
            self::assertSame('Dangerous - Dates', $sheet->getTitle());
            self::assertSame('Label', $sheet->getCell('A1')->getValue());
            self::assertSame('=SUM(A1:A2)', $sheet->getCell('A2')->getValue());
            self::assertSame(DataType::TYPE_STRING, $sheet->getCell('A2')->getDataType());
            self::assertSame(DateFormatHelper::toDateTimeString($localDate), $sheet->getCell('B2')->getValue());

            $spreadsheet->disconnectWorksheets();
        } finally {
            @unlink($tempFile);
        }
    }

    public function testZipPreservesOrderedMembersAcrossNormalizationAndCollisions(): void
    {
        $binary = random_bytes(1048576);
        $large = str_repeat("界\0", 524288);
        $files = [
            '../Raw Data\\Data!.BIN' => $binary,
            ['name' => 'raw-data/./data.bin', 'content' => $large],
            ['name' => 'raw-data/data.bin', 'content' => ''],
            ['content' => 'ignored'],
            ['name' => '0', 'content' => 'ignored'],
            'ignored',
            'Résumé/東京/Report.txt' => 'Café 東京',
            ['name' => 'last', 'content' => "\0\xffend"],
        ];
        $expected = [
            'raw-data/data.bin' => $binary,
            'raw-data/data-2.bin' => $large,
            'raw-data/data-3.bin' => '',
            'r-sum/file-2/report.txt' => 'Café 東京',
            'last' => "\0\xffend",
        ];
        self::assertZipMembers(ExportHelper::zipContent($files), $expected);
        $response = ExportHelper::toZip($files, 'bundle.zip');
        self::assertSame('attachment; filename="bundle.zip"', $response->headers->get('Content-Disposition'));
        self::assertZipMembers($response->content, $expected);
    }

    public function testZipFailuresLeaveTheDownloadUntouchedAndAllowRetry(): void
    {
        $response = Craft::$app->getResponse();
        $response->content = 'original';
        $headers = $response->headers->toArray();
        $invalid = new class() {
            public function __toString(): string
            {
                throw new \RuntimeException('Cannot prepare member');
            }
        };
        foreach ([[], [['name' => false], ['content' => 'skip']], ['a' => 'ok', str_repeat('a/', 32768) . 'x' => 'end']] as $files) {
            try {
                ExportHelper::toZip($files, 'invalid');
                self::fail('Expected rejection of an empty or unrepresentable archive.');
            } catch (\yii\web\BadRequestHttpException $exception) {
                self::assertSame('Failed to read generated ZIP file.', $exception->getMessage());
            }
        }
        try {
            ExportHelper::toZip(['a' => 'ok', 'b' => $invalid], 'invalid');
            self::fail('Expected member preparation to fail.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Cannot prepare member', $exception->getMessage());
        }
        self::assertSame('original', $response->content);
        self::assertSame($headers, $response->headers->toArray());
        self::assertZipMembers(ExportHelper::toZip(['empty' => ''], 'retry')->content, ['empty' => '']);
    }

    public function testZipRejectsFailedOperationsAndReleasesTheWriterBeforeCleanup(): void
    {
        // An isolated PHP process can substitute the extension and filesystem without
        // changing the application. Model a readable placeholder and a stale stat cache.
        $probe = <<<'PHP'
            namespace {
                class Craft {
                    public static function t($category, $message) { return $message; }
                }
                class ZipArchive {
                    const CREATE = 1, OVERWRITE = 8;
                    public $numFiles = 0;
                    function open($path, $flags) {
                        $GLOBALS['writer'] = WeakReference::create($this);
                        return $GLOBALS['fault'] === 'open' ? 11 : true;
                    }
                    function addFromString($name, $content) {
                        global $fault;
                        if ($fault === 'rollback') throw new RuntimeException('primary');
                        if ($fault !== 'count') {
                            $this->numFiles++;
                        }
                        return $fault !== "add-$name";
                    }
                    function unchangeAll() {
                        if ($GLOBALS['fault'] === 'rollback') throw new RuntimeException('secondary');
                        return true;
                    }
                    function close() {
                        global $fault, $data;
                        $data = match ($fault) {
                            'missing' => null,
                            'empty' => '',
                            default => 'complete',
                        };
                        if ($fault === 'throw' || $fault === 'both') {
                            throw new RuntimeException('primary');
                        }
                        return $fault !== 'close';
                    }
                }
            }
            namespace yii\web {
                class BadRequestHttpException extends \Exception {}
            }
            namespace lindemannrock\base\helpers {
                require $argv[1];
                class SafeSegmentHelper {
                    static function filenamePart($part, ...$args) { return $part; }
                }
                function tempnam($dir, $prefix) {
                    global $fault, $data, $fresh;
                    $fresh = false;
                    if ($fault === 'allocate') return false;
                    $data = '';
                    return 'owned';
                }
                function clearstatcache($realpath, $path) { $GLOBALS['fresh'] = $path === 'owned'; }
                function filesize($path) {
                    global $fresh, $fault, $data;
                    if (!$fresh || $data === null) return false;
                    return strlen($data) + ($fault === 'size' ? 1 : 0);
                }
                function file_get_contents($path) {
                    return match ($GLOBALS['fault']) {
                        'read' => false,
                        'short' => 'part',
                        default => $GLOBALS['data'],
                    };
                }
                function file_exists($path) { return $GLOBALS['data'] !== null; }
                function unlink($path) {
                    global $fault, $writer, $data;
                    if ($path !== 'owned' || $writer->get() !== null) throw new \LogicException('unsafe unlink');
                    if ($fault === 'both') throw new \RuntimeException('secondary');
                    if ($fault === 'cleanup') return false;
                    $data = null;
                    return true;
                }
                function error_log($message) { echo "$message\n"; }
                $data = null;
                foreach (array_slice($argv, 2) as $fault) {
                    try {
                        ExportHelper::toZip(['a' => 'one', 'b' => 'two'], 'broken');
                        throw new \LogicException("Accepted $fault");
                    } catch (\yii\web\BadRequestHttpException $exception) {
                        echo "$fault\n";
                    } catch (\RuntimeException $exception) {
                        echo $exception->getMessage() . "\n";
                    }
                    if (($data !== null) !== in_array($fault, ['cleanup', 'both'], true)) {
                        throw new \LogicException("Wrong cleanup on $fault");
                    }
                    $data = null;
                    $fault = 'retry';
                    if (ExportHelper::zipContent(['retry' => 'ok']) !== 'complete' || $data !== null) {
                        throw new \LogicException('Retry failed');
                    }
                }
            }
            PHP;
        $faults = ['allocate', 'open', 'add-a', 'add-b', 'count', 'close', 'missing', 'empty', 'read', 'short', 'size'];
        $source = (new ReflectionClass(ExportHelper::class))->getFileName();
        $process = new Process([PHP_BINARY, '-n', '-r', $probe, '--', $source, ...$faults, 'throw', 'rollback', 'cleanup', 'both']);
        $process->mustRun();
        self::assertSame('', $process->getErrorOutput());
        self::assertSame(implode("\n", $faults) . "\nprimary\nprimary\nCannot remove temporary ZIP file.\nsecondary\nprimary\n", $process->getOutput());
    }

    /**
     * @param array<string, string> $expected
     */
    private static function assertZipMembers(string $bytes, array $expected): void
    {
        $path = tempnam(sys_get_temp_dir(), 'zip_read_');
        self::assertIsString($path);
        try {
            self::assertSame(strlen($bytes), file_put_contents($path, $bytes));
            $archive = new ZipArchive();
            self::assertTrue($archive->open($path, ZipArchive::CHECKCONS));
            try {
                self::assertSame(count($expected), $archive->numFiles);
                $index = 0;
                foreach ($expected as $name => $content) {
                    self::assertSame($name, $archive->getNameIndex($index));
                    self::assertSame($content, $archive->getFromIndex($index));
                    $index++;
                }
            } finally {
                $archive->close();
            }
        } finally {
            unlink($path);
        }
    }

    public function testToZipIncludesNamedAndKeyedFilesAndAddsZipExtension(): void
    {
        $response = ExportHelper::toZip(
            [
                ['name' => 'summary.csv', 'content' => "Name\nAlice\n"],
                'raw/data.json' => '{"ok":true}',
            ],
            'exports',
        );
        $tempFile = self::writeTempFile((string)$response->content, 'zip');
        $zip = new ZipArchive();

        try {
            self::assertSame('application/zip; charset=utf-8', $response->headers->get('Content-Type'));
            self::assertSame('attachment; filename="exports.zip"', $response->headers->get('Content-Disposition'));
            self::assertTrue($zip->open($tempFile));
            self::assertSame("Name\nAlice\n", $zip->getFromName('summary.csv'));
            self::assertSame('{"ok":true}', $zip->getFromName('raw/data.json'));
        } finally {
            $zip->close();
            @unlink($tempFile);
        }
    }

    public function testZipContentReturnsArchiveBytes(): void
    {
        $content = ExportHelper::zipContent([
            'summary.csv' => "Name\nAlice\n",
        ]);
        $tempFile = self::writeTempFile($content, 'zip');
        $zip = new ZipArchive();

        try {
            self::assertTrue($zip->open($tempFile));
            self::assertSame("Name\nAlice\n", $zip->getFromName('summary.csv'));
        } finally {
            $zip->close();
            @unlink($tempFile);
        }
    }

    public function testZipContentSanitizesEntryNamesAndPreservesSafeSubfolders(): void
    {
        $content = ExportHelper::zipContent([
            '../Raw Data/Unsafe "Name".csv' => "Name\nAlice\n",
            ['name' => '..\\Raw Data\\Unsafe Name.csv', 'content' => "Name\nBob\n"],
            '../../../' => "Name\nCarol\n",
        ]);
        $tempFile = self::writeTempFile($content, 'zip');
        $zip = new ZipArchive();

        try {
            self::assertTrue($zip->open($tempFile));
            self::assertSame("Name\nAlice\n", $zip->getFromName('raw-data/unsafe-name.csv'));
            self::assertSame("Name\nBob\n", $zip->getFromName('raw-data/unsafe-name-2.csv'));
            self::assertSame("Name\nCarol\n", $zip->getFromName('export-file.txt'));
        } finally {
            $zip->close();
            @unlink($tempFile);
        }
    }

    public function testDispatchTableRoutesCsvJsonAndExcelAliases(): void
    {
        $rows = [
            [
                'name' => '=SUM(A1:A2)',
                'dateCreated' => '2026-05-22 10:15:30',
            ],
        ];
        $headers = ['Name', 'Date Created'];

        $csv = ExportHelper::dispatchTable($rows, $headers, 'csv', 'users.csv', ['dateCreated']);
        self::assertSame('text/csv; charset=utf-8', $csv->headers->get('Content-Type'));
        self::assertStringContainsString("'=SUM(A1:A2)", (string)$csv->content);

        Craft::$app->set('response', new WebResponse());
        $json = ExportHelper::dispatchTable(
            $rows,
            $headers,
            'json',
            'users.json',
            [],
            [],
            ['meta' => ['count' => 1]],
        );
        self::assertSame(['meta' => ['count' => 1]], json_decode((string)$json->content, true));

        Craft::$app->set('response', new WebResponse());
        $excel = ExportHelper::dispatchTable($rows, $headers, 'xlsx', 'users.xlsx', ['dateCreated']);

        self::assertSame(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet; charset=utf-8',
            $excel->headers->get('Content-Type'),
        );
    }

    public function testDispatchSectionsRoutesExcelJsonAndCsvZip(): void
    {
        $sections = [
            [
                'key' => 'summary',
                'title' => 'Summary',
                'filename' => 'summary.csv',
                'headers' => ['Name', 'Created'],
                'rows' => [
                    ['name' => 'Alice', 'dateCreated' => '2026-05-22 10:15:30'],
                ],
                'dateColumns' => ['dateCreated'],
            ],
            [
                'key' => 'rawRows',
                'title' => 'Raw Rows',
                'headers' => ['Name'],
                'rows' => [
                    ['name' => 'Bob'],
                ],
            ],
        ];

        $excel = ExportHelper::dispatchSections($sections, 'excel', 'sections.xlsx');
        self::assertSame(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet; charset=utf-8',
            $excel->headers->get('Content-Type'),
        );

        Craft::$app->set('response', new WebResponse());
        $json = ExportHelper::dispatchSections($sections, 'json', 'sections.json');
        self::assertSame(['summary', 'rawRows'], array_keys(json_decode((string)$json->content, true)));

        Craft::$app->set('response', new WebResponse());
        $zip = ExportHelper::dispatchSections($sections, 'csv', 'sections.zip');
        $tempFile = self::writeTempFile((string)$zip->content, 'zip');
        $archive = new ZipArchive();

        try {
            self::assertTrue($archive->open($tempFile));
            $date = DateFormatHelper::toDateTimeString(DateFormatHelper::toCraftTimezone('2026-05-22 10:15:30'));
            self::assertSame("Name,Created\nAlice,\"$date\"\n", $archive->getFromName('summary.csv'));
            self::assertSame("Name\nBob\n", $archive->getFromName('raw-rows.csv'));
        } finally {
            $archive->close();
            @unlink($tempFile);
        }
    }

    public function testFilenameSupportsExactPrefixAndSettingsPatterns(): void
    {
        $before = time();
        $settings = new class() {
            public function getLowerDisplayName(): string
            {
                return 'Search Manager';
            }
        };

        self::assertSame('exact-name.csv', ExportHelper::filename('exact-name.csv'));

        $simple = ExportHelper::filename('Logs & Reports', 'CSV');
        $withParts = ExportHelper::filename($settings, ['Analytics', null, 'Last 30 days', '../Unsafe "Part"'], 'XLSX');
        $after = time();

        self::assertMatchesRegularExpression('/^logs-reports-\d{4}-\d{2}-\d{2}-\d{6}\.csv$/', $simple);
        self::assertMatchesRegularExpression(
            '/^search-manager-analytics-last-30-days-unsafe-part-\d{4}-\d{2}-\d{2}-\d{6}\.xlsx$/',
            $withParts,
        );
        self::assertTimestampInRange($simple, 'logs-reports-', '.csv', $before, $after);
        self::assertTimestampInRange($withParts, 'search-manager-analytics-last-30-days-unsafe-part-', '.xlsx', $before, $after);
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    /**
     * Read the private static config cache via reflection. Tests that want
     * to assert on cache state (vs. just the helper's return value) use this.
     *
     * @return array<string, array<string, bool>>
     */
    private static function readConfigCache(): array
    {
        $property = (new ReflectionClass(ExportHelper::class))->getProperty('configCache');
        /** @var array<string, array<string, bool>> $value */
        $value = $property->getValue();
        return $value;
    }

    /**
     * Write the private static config cache via reflection. Tests use this
     * to inject controlled values without going through real config files.
     *
     * @param array<string, array<string, bool>> $value
     */
    private static function writeConfigCache(array $value): void
    {
        $property = (new ReflectionClass(ExportHelper::class))->getProperty('configCache');
        $property->setValue(null, $value);
    }

    /**
     * @return list<list<string|null>>
     */
    private static function parseCsv(string $csv): array
    {
        $stream = fopen('php://temp', 'r+');
        self::assertIsResource($stream);
        fwrite($stream, $csv);
        rewind($stream);

        $rows = [];
        while (($row = fgetcsv($stream, escape: '\\')) !== false) {
            $rows[] = $row;
        }
        fclose($stream);

        return $rows;
    }

    private static function writeTempFile(string $content, string $extension): string
    {
        $path = tempnam(sys_get_temp_dir(), 'export_helper_test_');
        self::assertIsString($path);
        $target = $path . '.' . $extension;
        rename($path, $target);
        file_put_contents($target, $content);

        return $target;
    }

    private static function assertTimestampInRange(
        string $filename,
        string $prefix,
        string $suffix,
        int $before,
        int $after,
    ): void {
        $timestamp = substr($filename, strlen($prefix), -strlen($suffix));
        $date = DateTime::createFromFormat(
            'Y-m-d-His',
            $timestamp,
            new DateTimeZone(Craft::$app->getTimeZone()),
        );

        self::assertInstanceOf(DateTime::class, $date);
        self::assertGreaterThanOrEqual($before, $date->getTimestamp());
        self::assertLessThanOrEqual($after, $date->getTimestamp());
    }
}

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
use craft\services\Sites;
use craft\web\Request;
use craft\web\Response;
use lindemannrock\base\helpers\ExportHelper;
use lindemannrock\base\testing\IntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use yii\web\BadRequestHttpException;
use yii\web\Cookie;

/**
 * Attachment delivery through Craft and Yii response preparation.
 *
 * @since 5.44.0
 */
final class ExportResponseTest extends IntegrationTestCase
{
    private object $originalResponse;
    private Response $response;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalResponse = Craft::$app->getResponse();
        $this->response = new Response();
        Craft::$app->set('response', $this->response);
    }

    protected function tearDown(): void
    {
        Craft::$app->set('response', $this->originalResponse);
        parent::tearDown();
    }

    public static function downloads(): iterable
    {
        $rows = [['東京']];
        $headers = ['Name'];
        $sections = [
            ['title' => 'First', 'headers' => $headers, 'rows' => $rows],
            ['title' => 'Last', 'headers' => $headers, 'rows' => [['End']]],
        ];
        $excel = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

        yield 'CSV' => [static fn() => ExportHelper::toCsv($rows, $headers, "../a\"b\\c\r\n\x7f.csv"), 'text/csv', 'abc.csv'];
        yield 'JSON' => [static fn() => ExportHelper::toJson($rows, 'safe.json'), 'application/json', 'safe.json'];
        yield 'ZIP' => [static fn() => ExportHelper::toZip(['entry' => "\x00\xff"], 'bundle'), 'application/zip', 'bundle.zip'];
        yield 'workbook' => [static fn() => ExportHelper::toExcel($rows, $headers, 'table'), $excel, 'table'];
        yield 'multiple sheets' => [static fn() => ExportHelper::toExcelMulti($sections, 'all.xlsx'), $excel, 'all.xlsx'];
        yield 'CSV table' => [static fn() => ExportHelper::dispatchTable($rows, $headers, 'csv', "../\n"), 'text/csv', 'export'];
        yield 'JSON table' => [static fn() => ExportHelper::dispatchTable($rows, $headers, 'json', 'data.json'), 'application/json', 'data.json'];
        yield 'CSV sections' => [static fn() => ExportHelper::dispatchSections($sections, 'csv', 'data.zip'), 'application/zip', 'data.zip'];
        yield 'JSON sections' => [static fn() => ExportHelper::dispatchSections($sections, 'json', 'all.json'), 'application/json', 'all.json'];
        foreach (['excel', ' XLSX ', 'xls'] as $format) {
            yield "table $format" => [static fn() => ExportHelper::dispatchTable($rows, $headers, $format, 'one.xlsx'), $excel, 'one.xlsx'];
            yield "sections $format" => [static fn() => ExportHelper::dispatchSections($sections, $format, 'two.xlsx'), $excel, 'two.xlsx'];
        }
    }

    #[DataProvider('downloads')]
    public function testPreparationPreservesAttachmentAndApplicationState(callable $download, string $type, string $filename): void
    {
        $response = $this->response;
        $response->setStatusCode(201);
        $response->headers->set('X-Trace', 'keep');
        $cookie = new Cookie(['name' => 'fixture', 'value' => 'keep']);
        $response->cookies->add($cookie);

        foreach ([Response::FORMAT_HTML => null, Response::FORMAT_RAW => 'stale', Response::FORMAT_JSON => ['old'], Response::FORMAT_XML => 'old'] as $format => $data) {
            $response->format = $format;
            $response->data = $data;
            $response->content = 'previous';
            self::assertSame($response, $download());
            $bytes = $response->content;
            self::assertNotEmpty($bytes);
            self::assertNotSame('previous', $bytes);

            // Run the real formatter without sending headers from the PHPUnit process.
            (new ReflectionMethod($response, 'prepare'))->invoke($response);
            self::assertSame($type . '; charset=utf-8', $response->headers->get('Content-Type'));
            self::assertSame($bytes, $response->content, $format);
            self::assertNull($response->data);
            self::assertSame(Response::FORMAT_RAW, $response->format);
            self::assertSame('attachment; filename="' . $filename . '"', $response->headers->get('Content-Disposition'));
            self::assertSame('no-cache, no-store, must-revalidate', $response->headers->get('Cache-Control'));
            self::assertSame('no-cache', $response->headers->get('Pragma'));
            self::assertSame('0', $response->headers->get('Expires'));
            self::assertSame('keep', $response->headers->get('X-Trace'));
            self::assertSame($cookie, $response->cookies->get('fixture'));
            self::assertSame(201, $response->getStatusCode());
        }
    }

    public function testJsonAcceptHeaderDoesNotChangeCsvDelivery(): void
    {
        $original = Craft::$app->getRequest();
        $request = new Request([
            'isCpRequest' => true,
            'sites' => new Sites(),
            'scriptUrl' => '/index.php',
            'url' => '/admin/actions/export',
        ]);
        $request->headers->set('Accept', 'application/json');
        Craft::$app->set('request', $request);
        try {
            self::assertTrue($request->getAcceptsJson());
            $response = ExportHelper::toCsv([['ok']], ['Name'], 'data.csv');
            (new ReflectionMethod($response, 'prepare'))->invoke($response);
            self::assertSame('text/csv; charset=utf-8', $response->headers->get('Content-Type'));
            self::assertSame("Name\nok\n", $response->content);
        } finally {
            Craft::$app->set('request', $original);
        }
    }

    public function testGenerationFailuresPreserveNegotiationAndAllowRetry(): void
    {
        $invalid = new class() {
            public function __toString(): string
            {
                throw new \RuntimeException('Cannot encode value');
            }
        };
        $response = $this->response;
        $response->headers->set('X-Trace', 'keep');
        $response->headers->set('Content-Disposition', 'inline');
        $headers = $response->headers->toArray();
        $response->setStatusCode(202);
        $response->format = Response::FORMAT_JSON;
        $response->data = ['message' => 'pending'];
        $response->content = 'original';

        foreach ([
            [static fn() => ExportHelper::toCsv([[$invalid]], ['Name'], 'a.csv'), \RuntimeException::class],
            [static fn() => ExportHelper::toJson([INF], 'a.json'), BadRequestHttpException::class],
            [static fn() => ExportHelper::toZip([], 'a.zip'), BadRequestHttpException::class],
            [static fn() => ExportHelper::toExcel([[new \stdClass()]], ['Name'], 'a.xlsx'), \PhpOffice\PhpSpreadsheet\Exception::class],
            [static fn() => ExportHelper::toExcelMulti([], 'a.xlsx'), BadRequestHttpException::class],
            [static fn() => ExportHelper::dispatchTable([], [], 'unknown', 'a'), BadRequestHttpException::class],
            [static fn() => ExportHelper::dispatchSections([], 'unknown', 'a'), BadRequestHttpException::class],
        ] as [$generate, $expected]) {
            try {
                $generate();
                self::fail('Invalid export succeeded.');
            } catch (\Exception $exception) {
                self::assertInstanceOf($expected, $exception);
            }
            self::assertSame($response, Craft::$app->getResponse());
            self::assertSame($headers, $response->headers->toArray());
            self::assertSame(202, $response->getStatusCode());
            self::assertSame(Response::FORMAT_JSON, $response->format);
            self::assertSame(['message' => 'pending'], $response->data);
            self::assertSame('original', $response->content);
        }

        ExportHelper::toCsv([['ok']], ['Name'], 'retry.csv');
        (new ReflectionMethod($response, 'prepare'))->invoke($response);
        self::assertSame('text/csv; charset=utf-8', $response->headers->get('Content-Type'));
        self::assertSame("Name\nok\n", $response->content);
    }
}

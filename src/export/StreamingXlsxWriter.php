<?php
/**
 * LindemannRock Base Module for Craft CMS 5.x
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

declare(strict_types=1);

namespace lindemannrock\base\export;

use HashContext;
use RuntimeException;
use Throwable;

/**
 * Single-use, fixed-layout workbook in a caller-owned private attempt directory.
 *
 * @since 5.44.0
 */
final class StreamingXlsxWriter
{
    private string $prefix;
    private bool $closed = false;
    private array $sheets = [];
    private array $names = [];
    private array $owned = [];
    private array $columns = [];
    private string $widthXml = '';
    private int $row = 0;
    private int $total = 0;
    private int $length = 0;
    private bool $filter = false;
    private bool $rollover = false;
    private HashContext $bytes;
    private HashContext $expected;
    /** @var resource|null */
    private $stream = null;

    public function __construct(string $directory)
    {
        $root = realpath($directory);
        if ($directory === '' || $root === false || !is_dir($root) || !is_writable($root)
            || ($permissions = fileperms($root)) === false || ($permissions & 0077) !== 0
        ) {
            throw new RuntimeException('Expected a private local XLSX directory.');
        }
        $this->prefix = $root . DIRECTORY_SEPARATOR . bin2hex(random_bytes(16));
    }

    private function __clone()
    {
    }

    /**
     * @param list<string> $headers
     * @param list<int> $widths Column widths in characters, default 18.
     */
    public function beginSheet(string $name, array $headers, array $widths = [], bool $filter = true, bool $freeze = true, bool $rollover = false): void
    {
        try {
            $count = count($headers);
            if ($this->closed || $this->stream !== null || !array_is_list($headers)
                || $count < 1 || $count > 16384 || !array_is_list($widths)
            ) {
                throw new RuntimeException('Invalid XLSX sheet or header dimensions.');
            }

            if ($widths === []) {
                $widths = array_fill(0, $count, 18);
            } elseif (count($widths) !== $count) {
                throw new RuntimeException('Invalid XLSX width count.');
            }
            $this->columns = [];
            $this->widthXml = '';
            for ($i = 1; $i <= $count; $i++) {
                $width = $widths[$i - 1];
                if (!is_int($width) || $width < 1 || $width > 255) {
                    throw new RuntimeException("Invalid XLSX column width at column $i.");
                }
                // Reuse the already computed prefix (27 = A + A, 703 = AA + A).
                $prefix = intdiv($i - 1, 26);
                $this->columns[] = ($prefix ? $this->columns[$prefix - 1] : '') . chr(65 + ($i - 1) % 26);
                $this->widthXml .= "<col min=\"$i\" max=\"$i\" width=\"$width\" customWidth=\"1\"/>";
            }
            $this->rollover = $rollover;
            $this->start($name, $filter, $freeze);
            $this->append($headers, true);
        } catch (Throwable $e) {
            $this->abort();
            throw $e;
        }
    }

    /** @param list<string|int|float|bool|null> $values */
    public function row(array $values): void
    {
        try {
            if ($this->stream === null || !array_is_list($values) || count($values) !== count($this->columns)) {
                throw new RuntimeException('Expected an active XLSX sheet and exact-width positional row.');
            }
            if ($this->row === 1048576) {
                if (!$this->rollover) {
                    throw new RuntimeException('XLSX sheet row limit exceeded.');
                }
                $this->seal();
                $i = count($this->sheets) + 1;
                while (isset($this->names["sheet$i"])) {
                    $i++;
                }
                $this->start("Sheet$i", false, false, false);
            }
            $this->append($values, false);
        } catch (Throwable $e) {
            $this->abort();
            throw $e;
        }
    }

    public function endSheet(): void
    {
        try {
            if ($this->stream === null) {
                throw new RuntimeException('No active XLSX sheet.');
            }
            $this->seal();
        } catch (Throwable $e) {
            $this->abort();
            throw $e;
        }
    }

    /**
     * Transfers ownership of the verified file to the caller. Counts include headers.
     *
     * @return array{path:string,bytes:int,sha256:string,sheets:list<array{name:string,rows:int,columns:int}>}
     */
    public function finish(): array
    {
        try {
            if ($this->closed || !$this->sheets || $this->stream !== null) {
                throw new RuntimeException('Expected a complete XLSX workbook.');
            }
            $this->closed = true;
            $path = $this->prefix . '.xlsx';
            XlsxArchive::write($path, $this->sheets, $this->owned);
            $proof = XlsxArchive::verify($path, $this->sheets);
            $counts = [];
            foreach ($this->sheets as $sheet) {
                $counts[] = array_intersect_key($sheet, ['name' => true, 'rows' => true, 'columns' => true]);
                $this->remove($sheet['path']);
            }
            unset($this->owned[$path]);
            return ['path' => $path, 'sheets' => $counts] + $proof;
        } catch (Throwable $e) {
            $this->abort();
            throw $e;
        }
    }

    /** Safe after completion or a previous abort. Retry failed removals. */
    public function abort(): void
    {
        $this->closed = true;
        $failure = null;
        if (is_resource($this->stream)) {
            try {
                $this->close();
            } catch (Throwable $e) {
                $failure = $e;
            }
        }
        foreach (array_keys($this->owned) as $path) {
            try {
                $this->remove($path);
            } catch (Throwable $e) {
                $failure ??= $e;
            }
        }
        if ($failure !== null) {
            throw new RuntimeException('XLSX staging cleanup failed.', 0, $failure);
        }
    }

    private function remove(string $path): void
    {
        if (!unlink($path)) {
            throw new RuntimeException('XLSX removal failed.');
        }
        unset($this->owned[$path]);
    }

    private function start(string $name, bool $filter, bool $freeze, bool $header = true): void
    {
        $id = count($this->sheets) + 1;
        if (strlen($name) > 256) {
            throw new RuntimeException("Invalid XLSX sheet $id name.");
        }
        $name = trim(str_replace(['\\', '/', '?', '*', '[', ']', ':'], '-', $name), " '");
        $key = mb_convert_case($name, MB_CASE_FOLD, 'UTF-8');
        if ($id > 256 || $key === '' || $key === 'history' || isset($this->names[$key])
            || preg_match('/[\x00-\x1F\x{FFFE}\x{FFFF}]|_[xX][0-9a-fA-F]{4}_/u', $name) !== 0
            || strlen(mb_convert_encoding($name, 'UTF-16LE', 'UTF-8')) > 62
        ) {
            throw new RuntimeException("Invalid XLSX sheet $id name or sheet limit exceeded.");
        }
        $this->names[$key] = true;
        $path = "$this->prefix-$id.xml";
        $stream = fopen($path, 'xb');
        if (!$stream) {
            throw new RuntimeException('Cannot create XLSX sheet.');
        }
        $this->owned[$path] = true;
        $this->stream = $stream;
        $this->sheets[$id] = ['header' => $header, 'name' => $name, 'path' => $path, 'columns' => count($this->columns)];
        $this->filter = $filter;
        $this->length = $this->row = 0;
        $this->bytes = hash_init('sha256');
        $this->expected = hash_init('sha256');
        $pane = $freeze ? '<pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/>' : '';
        $this->write('<worksheet xmlns="' . XlsxArchive::NS . '"><sheetViews><sheetView workbookViewId="0">'
            . $pane . '</sheetView></sheetViews><cols>' . $this->widthXml . '</cols><sheetData>');
    }

    private function append(array $values, bool $header): void
    {
        $r = ++$this->row;
        $sheet = count($this->sheets);
        $style = $header ? '1' : '0';
        $xml = "<row r=\"$r\">";
        foreach ($values as $i => $value) {
            $address = $this->columns[$i] . $r;
            $error = "XLSX sheet $sheet cell $address";
            $xml .= "<c r=\"$address\" s=\"$style\"";
            if (is_string($value)) {
                if (strlen($value) > 98301 || substr_count($value, "\n") > 253
                    || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x{FFFE}\x{FFFF}]|_[xX][0-9A-Fa-f]{4}_[xX][0-9A-Fa-f]{4}_/u', $value) !== 0
                    || (strlen($value) > 32767 && strlen(mb_convert_encoding($value, 'UTF-16LE', 'UTF-8')) > 65534)
                ) {
                    throw new RuntimeException("$error cannot preserve text.");
                }
                $text = preg_replace('/_(?=[xX][0-9A-Fa-f]{4}_)/', '_x005F_', $value);
                if ($text === null) {
                    throw new RuntimeException("$error cannot encode text.");
                }
                $text = str_replace("\r", '&#13;', htmlspecialchars($text, ENT_XML1, 'UTF-8'));
                $xml .= ' t="inlineStr"><is><t xml:space="preserve">' . $text . '</t></is></c>';
            } elseif ($header) {
                throw new RuntimeException("$error requires a text header.");
            } elseif ($value === null) {
                $xml .= '/>';
            } elseif (is_bool($value)) {
                $xml .= ' t="b"><v>' . (int)$value . '</v></c>';
            } elseif ((is_int($value) || is_float($value)) && ($token = ExcelNumber::token($value)) !== null) {
                $xml .= ' t="n"><v>' . $token . '</v></c>';
                $value = (float)$value;
            } else {
                throw new RuntimeException("$error cannot preserve value.");
            }
            // Hash the input, independent of escaping, numeric formatting and XML types.
            hash_update($this->expected, serialize([$address, $style, is_float($value) ? [pack('E', $value)] : $value]));
            if (strlen($xml) > 4194304) {
                throw new RuntimeException("$error exceeds XLSX row size.");
            }
        }
        $this->write($xml . '</row>');
    }

    private function write(string $xml): void
    {
        $size = strlen($xml);
        $this->length += $size;
        $this->total += $size;
        if ($this->total > 2000000000 || fwrite($this->stream, $xml) !== $size) {
            throw new RuntimeException('XLSX sheet size limit or short write.');
        }
        hash_update($this->bytes, $xml);
    }

    private function close(): void
    {
        $stream = $this->stream;
        $this->stream = null;
        if (!fclose($stream)) {
            throw new RuntimeException('XLSX sheet close failed.');
        }
    }

    private function seal(): void
    {
        $last = end($this->columns) . $this->row;
        $filter = $this->filter ? "<autoFilter ref=\"A1:$last\"/>" : '';
        $this->write('</sheetData>' . $filter . '</worksheet>');
        if (!fflush($this->stream) || ftell($this->stream) !== $this->length) {
            throw new RuntimeException('XLSX sheet flush failed.');
        }
        $this->close();
        $this->sheets[count($this->sheets)] += [
            'rows' => $this->row,
            'length' => $this->length,
            'sha' => hash_final($this->bytes),
            'expected' => hash_final($this->expected),
        ];
    }
}

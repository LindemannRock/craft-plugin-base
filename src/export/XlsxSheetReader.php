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
use XMLParser;

/**
 * Streaming readback of the fixed sheet grammar against the caller's typed rows.
 *
 * @internal
 * @since 5.44.0
 */
final class XlsxSheetReader
{
    private XMLParser $parser;
    private HashContext $hash;
    private string $tail = '';
    private array $stack = [];
    private int $row = 0;
    private int $column = 0;
    private string $type = '';
    private string $address = '';
    private string $style = '';
    private ?string $value = null;
    private bool $complete = false;

    public function __construct(private readonly int $width, private readonly bool $header)
    {
        $this->hash = hash_init('sha256');
        $this->parser = xml_parser_create('UTF-8');
        self::check(xml_parser_set_option($this->parser, XML_OPTION_CASE_FOLDING, false));
        xml_set_element_handler($this->parser, $this->start(...), $this->end(...));
        xml_set_character_data_handler($this->parser, $this->text(...));
    }

    public function feed(string $chunk): void
    {
        // The format has no declarations, DTDs, entities, comments or PIs.
        $probe = $this->tail . $chunk;
        self::check(!str_contains($probe, '<!') && !str_contains($probe, '<?') && !str_contains($probe, "\0"));
        $this->tail = substr($chunk, -1);
        self::check(xml_parse($this->parser, $chunk) === 1);
    }

    public function finish(int $rows, string $digest): void
    {
        self::check(xml_parse($this->parser, '', true) === 1 && $this->complete
            && $this->row === $rows && hash_final($this->hash) === $digest);
        unset($this->parser);
    }

    private function start(XMLParser $parser, string $name, array $attrs): void
    {
        $parent = end($this->stack);
        $this->stack[] = $name;
        switch ($name) {
            case 'worksheet':
                self::check(!$parent && $attrs === ['xmlns' => XlsxArchive::NS]);
                break;
            case 'sheetViews':
            case 'cols':
            case 'sheetData':
            case 'autoFilter':
                self::check($parent === 'worksheet');
                break;
            case 'sheetView':
                self::check($parent === 'sheetViews');
                break;
            case 'pane':
                self::check($parent === 'sheetView');
                break;
            case 'col':
                self::check($parent === 'cols');
                break;
            case 'row':
                $this->column = 0;
                self::check($parent === 'sheetData' && $attrs === ['r' => (string)++$this->row]);
                break;
            case 'c':
                $this->address = ($attrs['r'] ?? '');
                $this->style = ($attrs['s'] ?? '');
                $this->type = ($attrs['t'] ?? '');
                $this->value = null;
                self::check($parent === 'row' && ++$this->column <= $this->width
                    && $this->address === self::columnName($this->column) . $this->row
                    && $this->style === ($this->header && $this->row === 1 ? '1' : '0')
                    && count($attrs) === ($this->type === '' ? 2 : 3));
                break;
            case 'is':
                self::check($parent === 'c' && $this->type === 'inlineStr' && !$attrs && $this->value === null);
                break;
            case 't':
                self::check($parent === 'is' && $attrs === ['xml:space' => 'preserve'] && $this->value === null);
                $this->value = '';
                break;
            case 'v':
                self::check($parent === 'c' && !$attrs && $this->value === null && in_array($this->type, ['n', 'b'], true));
                $this->value = '';
                break;
            default:
                self::check(false);
        }
    }

    private static function columnName(int $index): string
    {
        $column = '';
        do {
            $index--;
            $column = chr(65 + $index % 26) . $column;
            $index = intdiv($index, 26);
        } while ($index);
        return $column;
    }

    private function text(XMLParser $parser, string $text): void
    {
        self::check(in_array(end($this->stack), ['v', 't'], true));
        $this->value .= $text;
        self::check(strlen($this->value) <= 262144);
    }

    private function end(XMLParser $parser, string $name): void
    {
        array_pop($this->stack);
        if ($name === 'c') {
            $raw = $this->value;
            $value = match (true) {
                $this->type === '' && $raw === null => null,
                $this->type === 'inlineStr' && $raw !== null => self::literal($raw),
                $this->type === 'b' && in_array($raw, ['1', '0'], true) => $raw === '1',
                $this->type === 'n' && is_numeric($raw) && ExcelNumber::token((float)$raw) === $raw => [pack('E', (float)$raw)],
                default => throw new RuntimeException('Invalid XLSX cell encoding.'),
            };
            hash_update($this->hash, serialize([$this->address, $this->style, $value]));
        } elseif ($name === 'row') {
            self::check($this->column === $this->width);
        } elseif ($name === 'worksheet') {
            $this->complete = true;
        }
    }

    private static function literal(string $raw): string
    {
        // Only an escaped underscore may introduce an OOXML control sequence.
        if (!str_contains($raw, '_')) {
            return $raw;
        }
        $decoded = preg_replace_callback('/_[xX][0-9A-Fa-f]{4}_/', static function(array $match): string {
            self::check($match[0] === '_x005F_');
            return '_';
        }, $raw);
        self::check($decoded !== null);
        return $decoded;
    }

    private static function check(bool $ok): void
    {
        if (!$ok) {
            throw new RuntimeException('XLSX worksheet verification failed.');
        }
    }
}

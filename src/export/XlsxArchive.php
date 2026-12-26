<?php
/**
 * LindemannRock Base Module for Craft CMS 5.x
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

declare(strict_types=1);

namespace lindemannrock\base\export;

use DOMDocument;
use RuntimeException;
use ZipArchive;

/**
 * Fixed workbook package and closed-file verification.
 *
 * @internal
 * @since 5.44.0
 */
final class XlsxArchive
{
    public const NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    private const REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    public static function write(string $path, array $sheets, array &$owned): void
    {
        $zip = new ZipArchive();
        self::check($zip->open($path, ZipArchive::CREATE | ZipArchive::EXCL) === true);
        try {
            foreach (self::parts($sheets) as $key => $xml) {
                self::check($zip->addFromString($key, $xml));
            }
            foreach ($sheets as $id => $sheet) {
                self::check($zip->addFile($sheet['path'], "xl/worksheets/sheet$id.xml"));
            }
        } finally {
            try {
                self::check($zip->close());
            } finally {
                if (is_file($path)) {
                    $owned[$path] = true;
                }
            }
        }
        self::check(chmod($path, 0600));
    }

    /** @return array{bytes:int,sha256:string} */
    public static function verify(string $path, array $sheets): array
    {
        $zip = new ZipArchive();
        self::check($zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) === true);
        try {
            $parts = self::parts($sheets);
            self::check($zip->numFiles === count($parts) + count($sheets));
            $documents = [];
            foreach ($parts as $key => $xml) {
                $stat = $zip->statName($key);
                self::check($stat && $stat['size'] === strlen($xml) && $stat['crc'] === crc32($xml)
                    && $zip->getFromName($key) === $xml);
                $doc = new DOMDocument();
                self::check($doc->loadXML($xml, LIBXML_NONET));
                $documents[$key] = $doc;
            }
            self::verifyLinks($documents, $sheets);
            foreach ($sheets as $id => $sheet) {
                self::verifySheet($zip, "xl/worksheets/sheet$id.xml", $sheet);
            }
        } finally {
            self::check($zip->close());
        }

        $file = fopen($path, 'rb');
        self::check(is_resource($file));
        try {
            $size = fstat($file)['size'];
            $hash = hash_init('sha256');
            self::check($size > 0 && $size < 2147483648 && hash_update_stream($hash, $file) === $size && feof($file));
            return ['bytes' => $size, 'sha256' => hash_final($hash)];
        } finally {
            self::check(fclose($file));
        }
    }

    /** @param array<string, DOMDocument> $documents */
    private static function verifyLinks(array $documents, array $sheets): void
    {
        $root = $documents['_rels/.rels']->getElementsByTagName('Relationship');
        self::check($root->length === 1 && $root->item(0)->getAttribute('Target') === 'xl/workbook.xml'
            && $root->item(0)->getAttribute('Type') === self::REL . '/officeDocument');

        $targets = [];
        foreach ($documents['xl/_rels/workbook.xml.rels']->getElementsByTagName('Relationship') as $link) {
            $id = $link->getAttribute('Id');
            self::check(!isset($targets[$id]) && !$link->hasAttribute('TargetMode'));
            $targets[$id] = [$link->getAttribute('Type'), $link->getAttribute('Target')];
        }
        self::check(count($targets) === count($sheets) + 1
            && ($targets['style'] ?? null) === [self::REL . '/styles', 'styles.xml']);
        $nodes = $documents['xl/workbook.xml']->getElementsByTagNameNS(self::NS, 'sheet');
        self::check($nodes->length === count($sheets));
        foreach ($sheets as $id => $sheet) {
            $node = $nodes->item($id - 1);
            $key = $node->getAttributeNS(self::REL, 'id');
            self::check($node->getAttribute('name') === $sheet['name'] && $node->getAttribute('sheetId') === (string)$id
                && ($targets[$key] ?? null) === [self::REL . '/worksheet', "worksheets/sheet$id.xml"]);
        }
    }

    private static function verifySheet(ZipArchive $zip, string $key, array $sheet): void
    {
        $stat = $zip->statName($key);
        self::check($stat && $stat['size'] === $sheet['length']);
        $stream = $zip->getStream($key);
        self::check(is_resource($stream));
        try {
            $hash = hash_init('sha256');
            $crc = hash_init('crc32b');
            $reader = new XlsxSheetReader($sheet['columns'], $sheet['header']);
            $length = 0;
            while (!feof($stream)) {
                $chunk = fread($stream, 65536);
                self::check($chunk !== false && ($chunk !== '' || feof($stream)));
                $length += strlen($chunk);
                self::check($length <= $sheet['length']);
                hash_update($hash, $chunk);
                hash_update($crc, $chunk);
                $reader->feed($chunk);
            }
            self::check($length === $sheet['length'] && hash_final($hash) === $sheet['sha']
                && hexdec(hash_final($crc)) === $stat['crc']);
            $reader->finish($sheet['rows'], $sheet['expected']);
        } finally {
            self::check(fclose($stream));
        }
    }

    private static function check(bool $ok): void
    {
        if (!$ok) {
            throw new RuntimeException('XLSX archive transfer or verification failed.');
        }
    }

    private static function parts(array $sheets): array
    {
        $rel = self::REL;
        $head = '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
        $types = '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>';
        $ct = 'application/vnd.openxmlformats-officedocument.spreadsheetml.';
        $types .= '<Override PartName="/xl/workbook.xml" ContentType="' . $ct . 'sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="' . $ct . 'styles+xml"/>';
        $book = '<workbook xmlns="' . self::NS . '" xmlns:r="' . $rel . '"><bookViews><workbookView/></bookViews><sheets>';
        $rels = $head . "<Relationship Id=\"style\" Type=\"$rel/styles\" Target=\"styles.xml\"/>";
        foreach ($sheets as $id => $sheet) {
            $name = htmlspecialchars($sheet['name'], ENT_XML1 | ENT_QUOTES, 'UTF-8');
            $types .= "<Override PartName=\"/xl/worksheets/sheet$id.xml\" ContentType=\"{$ct}worksheet+xml\"/>";
            $book .= "<sheet name=\"$name\" sheetId=\"$id\" r:id=\"r$id\"/>";
            $rels .= "<Relationship Id=\"r$id\" Type=\"$rel/worksheet\" Target=\"worksheets/sheet$id.xml\"/>";
        }

        return [
            '[Content_Types].xml' => $types . '</Types>',
            '_rels/.rels' => $head . "<Relationship Id=\"r1\" Type=\"$rel/officeDocument\" Target=\"xl/workbook.xml\"/></Relationships>",
            'xl/workbook.xml' => $book . '</sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => $rels . '</Relationships>',
            'xl/styles.xml' => self::styles(),
        ];
    }

    private static function styles(): string
    {
        $edge = '<color rgb="FFE2E8F0"/>';
        $border = '';
        foreach (['left', 'right', 'top', 'bottom'] as $side) {
            $border .= "<$side style=\"thin\">$edge</$side>";
        }
        return '<styleSheet xmlns="' . self::NS . '">'
            . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
            . '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFE5E7EB"/></patternFill></fill></fills>'
            . '<borders count="2"><border/><border>' . $border . '</border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="2">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment wrapText="1"/></xf>'
            . '<xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyBorder="1" applyAlignment="1" applyFont="1" applyFill="1"><alignment wrapText="1"/></xf>'
            . '</cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';
    }
}

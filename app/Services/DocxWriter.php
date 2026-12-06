<?php

namespace App\Services;

/**
 * DOCX of a list (R-G_CORE-72, old Simple_docx): landscape A4, margins 567 twips (1 cm), equal column widths, header row repeated on every page,
 * rows never split across pages, row fills (Refunded F5B7B1, loss FDECEA – the colours of the PDF / XLSX), title 16 pt + grey subtitle (the filters),
 * a summary line "Label: value | …", an empty-list text. Built without the php-zip extension: the .docx package is written by zip() below (stored entries).
 */
class DocxWriter
{
    public const PAGE_W = 16838, PAGE_H = 11906, MARGIN = 567;

    /** $rows: list of cell lists; $fills: row index => hex fill (no #); $numeric: column indexes shown right-aligned. */
    public static function table(string $title, string $sub, array $summary, array $headers, array $rows, array $fills = [], array $numeric = [], string $empty = 'No rows.'): string
    {
        $x = fn ($v) => htmlspecialchars((string) $v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $run = fn ($t, bool $b = false, int $sz = 14, ?string $color = null) => '<w:r><w:rPr>' . ($b ? '<w:b/>' : '') . ($color ? "<w:color w:val=\"$color\"/>" : '') . "<w:sz w:val=\"$sz\"/></w:rPr>"
            . implode('<w:br/>', array_map(fn ($l) => '<w:t xml:space="preserve">' . $x($l) . '</w:t>', explode("\n", (string) $t))) . '</w:r>';
        $p = fn ($t, bool $b = false, int $sz = 14, bool $right = false, ?string $color = null) => '<w:p><w:pPr>' . ($right ? '<w:jc w:val="right"/>' : '') . '<w:spacing w:after="40"/></w:pPr>' . $run($t, $b, $sz, $color) . '</w:p>';
        $n = max(1, count($headers)); $w = intdiv(self::PAGE_W - 2 * self::MARGIN, $n);
        $cell = fn ($t, bool $b = false, bool $right = false, ?string $fill = null) => "<w:tc><w:tcPr><w:tcW w:w=\"$w\" w:type=\"dxa\"/>" . ($fill ? "<w:shd w:val=\"clear\" w:color=\"auto\" w:fill=\"$fill\"/>" : '') . '</w:tcPr>' . $p($t, $b, 12, $right) . '</w:tc>';
        $body = $p($title, true, 32) . $p($sub, false, 16, false, '666666');
        if ($summary) $body .= $p(implode(' | ', array_map(fn ($s) => $s[0] . ': ' . $s[1], $summary)), true, 14);
        $body .= '<w:tbl><w:tblPr><w:tblW w:w="' . ($w * $n) . '" w:type="dxa"/><w:tblLayout w:type="fixed"/><w:tblBorders>' . implode('', array_map(fn ($b) => "<w:$b w:val=\"single\" w:sz=\"4\" w:space=\"0\" w:color=\"B8C4CF\"/>", ['top', 'left', 'bottom', 'right', 'insideH', 'insideV'])) . '</w:tblBorders></w:tblPr>';
        $body .= '<w:tblGrid>' . str_repeat("<w:gridCol w:w=\"$w\"/>", $n) . '</w:tblGrid>';
        $body .= '<w:tr><w:trPr><w:tblHeader/><w:cantSplit/></w:trPr>' . implode('', array_map(fn ($h, $i) => $cell($h, true, in_array($i, $numeric, true), 'D9E8F5'), $headers, array_keys($headers))) . '</w:tr>';
        foreach (array_values($rows) as $ri => $r) $body .= '<w:tr><w:trPr><w:cantSplit/></w:trPr>' . implode('', array_map(fn ($v, $i) => $cell($v, false, in_array($i, $numeric, true), $fills[$ri] ?? null), array_values($r), array_keys(array_values($r)))) . '</w:tr>';
        if (! $rows) $body .= '<w:tr>' . "<w:tc><w:tcPr><w:tcW w:w=\"" . ($w * $n) . "\" w:type=\"dxa\"/><w:gridSpan w:val=\"$n\"/></w:tcPr>" . $p($empty, false, 12) . '</w:tc></w:tr>';
        $body .= '</w:tbl>';
        return self::package($body, "$title - $sub", $title, true);
    }

    private static function pic(string $rid, int $id, string $name, int $wMm, int $hMm, bool $behind = false): string
    {
        $cx = $wMm * 36000; $cy = $hMm * 36000;
        $g = '<a:graphic><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture"><pic:pic><pic:nvPicPr><pic:cNvPr id="' . $id . '" name="' . $name . '"/><pic:cNvPicPr/></pic:nvPicPr><pic:blipFill><a:blip r:embed="' . $rid . '"/><a:stretch><a:fillRect/></a:stretch></pic:blipFill>'
            . '<pic:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="' . $cx . '" cy="' . $cy . '"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></pic:spPr></pic:pic></a:graphicData></a:graphic>';
        if (! $behind) return '<w:r><w:drawing><wp:inline distT="0" distB="0" distL="0" distR="0"><wp:extent cx="' . $cx . '" cy="' . $cy . '"/><wp:docPr id="' . $id . '" name="' . $name . '"/><wp:cNvGraphicFramePr/>' . $g . '</wp:inline></w:drawing></w:r>';
        return '<w:r><w:drawing><wp:anchor distT="0" distB="0" distL="0" distR="0" simplePos="0" relativeHeight="0" behindDoc="1" locked="1" layoutInCell="1" allowOverlap="1"><wp:simplePos x="0" y="0"/>'
            . '<wp:positionH relativeFrom="page"><wp:align>center</wp:align></wp:positionH><wp:positionV relativeFrom="page"><wp:align>center</wp:align></wp:positionV><wp:extent cx="' . $cx . '" cy="' . $cy . '"/><wp:effectExtent l="0" t="0" r="0" b="0"/><wp:wrapNone/>'
            . '<wp:docPr id="' . $id . '" name="' . $name . '"/><wp:cNvGraphicFramePr/>' . $g . '</wp:anchor></w:drawing></w:r>';
    }

    /**
     * The .docx package around a body. Owner 06-12: the MoreOrderz logo at the top of every page, the light watermark behind the text, "Made with MoreOrderz"
     * + the reference + the company stamp at the foot, and the reference in the file's properties (seen again when the file comes back).
     */
    public static function package(string $body, string $footText, string $title, bool $landscape = false): string
    {
        $ns = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture"';
        $x = fn ($v) => htmlspecialchars((string) $v, ENT_XML1 | ENT_QUOTES, 'UTF-8'); $ref = Brand::ref(); $line = Brand::line($ref); $m = self::MARGIN;
        [$pw, $ph] = $landscape ? [self::PAGE_W, self::PAGE_H] : [self::PAGE_H, self::PAGE_W]; $wmMm = (int) round(min($pw, $ph) / 56.7 * 0.55);
        $stamp = Brand::mark();      // the MoreOrderz seal, or the uploaded company stamp
        $doc = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:document ' . $ns . '><w:body>' . $body
            . '<w:sectPr><w:headerReference w:type="default" r:id="rId2"/><w:footerReference w:type="default" r:id="rId1"/><w:pgSz w:w="' . $pw . '" w:h="' . $ph . '"' . ($landscape ? ' w:orient="landscape"' : '') . "/><w:pgMar w:top=\"$m\" w:right=\"$m\" w:bottom=\"$m\" w:left=\"$m\" w:header=\"284\" w:footer=\"284\" w:gutter=\"0\"/></w:sectPr></w:body></w:document>";
        $header = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:hdr ' . $ns . '><w:p><w:pPr><w:jc w:val="right"/><w:spacing w:after="0"/></w:pPr>' . self::pic('rIdL', 1, 'logo', 12, 12) . self::pic('rIdW', 2, 'watermark', $wmMm, (int) round($wmMm * 1.03), true) . '</w:p></w:hdr>';
        $grey = fn ($t) => '<w:r><w:rPr><w:color w:val="8A8F98"/><w:sz w:val="14"/></w:rPr><w:t xml:space="preserve">' . $x($t) . '</w:t></w:r>';
        $footer = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:ftr ' . $ns . '><w:p><w:pPr><w:spacing w:after="0"/></w:pPr>' . $grey($footText) . '</w:p><w:p><w:pPr><w:spacing w:after="0"/></w:pPr>' . $grey($line) . ($stamp ? self::pic('rIdS', 3, 'stamp', 16, 16) : '') . '</w:p></w:ftr>';
        $rel = fn (array $r) => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . implode('', array_map(fn ($id, $t) => '<Relationship Id="' . $id . '" Type="' . $t[0] . '" Target="' . $t[1] . '"/>', array_keys($r), $r)) . '</Relationships>';
        $img = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/image';
        $files = [
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Default Extension="png" ContentType="image/png"/><Default Extension="jpg" ContentType="image/jpeg"/>'
                . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/><Override PartName="/word/footer1.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.footer+xml"/><Override PartName="/word/header1.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.header+xml"/><Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/></Types>',
            '_rels/.rels' => $rel(['rId1' => ['http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument', 'word/document.xml'], 'rId2' => ['http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties', 'docProps/core.xml']]),
            'docProps/core.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
                . '<dc:title>' . $x($title) . '</dc:title><dc:creator>MoreOrderz</dc:creator><cp:keywords>MoreOrderz ' . $ref . '</cp:keywords><dc:description>' . $x($line) . '</dc:description><dcterms:created xsi:type="dcterms:W3CDTF">' . gmdate('Y-m-d\TH:i:s\Z') . '</dcterms:created></cp:coreProperties>',
            'word/_rels/document.xml.rels' => $rel(['rId1' => ['http://schemas.openxmlformats.org/officeDocument/2006/relationships/footer', 'footer1.xml'], 'rId2' => ['http://schemas.openxmlformats.org/officeDocument/2006/relationships/header', 'header1.xml']]),
            'word/_rels/header1.xml.rels' => $rel(['rIdL' => [$img, 'media/logo.' . (str_ends_with(Brand::file(), '.png') ? 'png' : 'jpg')], 'rIdW' => [$img, 'media/watermark.png']]),
            'word/_rels/footer1.xml.rels' => $rel($stamp ? ['rIdS' => [$img, 'media/stamp.' . (str_ends_with($stamp, '.png') ? 'png' : 'jpg')]] : []),
            'word/document.xml' => $doc, 'word/header1.xml' => $header, 'word/footer1.xml' => $footer,
            'word/media/logo.' . (str_ends_with(Brand::file(), '.png') ? 'png' : 'jpg') => (string) file_get_contents(Brand::file()),
            'word/media/watermark.png' => (string) file_get_contents(base_path(Brand::WATERMARK)),
        ];
        if ($stamp) $files['word/media/stamp.' . (str_ends_with($stamp, '.png') ? 'png' : 'jpg')] = (string) file_get_contents($stamp);
        return self::zip($files);
    }

    /** A ZIP of stored (not compressed) entries, written by hand – no php-zip needed. */
    public static function zip(array $files): string
    {
        $out = ''; $dir = ''; $n = 0; [$t, $d] = self::dosTime();
        foreach ($files as $name => $data) {
            $crc = crc32($data); $len = strlen($data); $off = strlen($out); $n++;
            $out .= pack('VvvvvvVVVvv', 0x04034b50, 20, 0x0800, 0, $t, $d, $crc, $len, $len, strlen($name), 0) . $name . $data;
            $dir .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0x0800, 0, $t, $d, $crc, $len, $len, strlen($name), 0, 0, 0, 0, 0, $off) . $name;
        }
        return $out . $dir . pack('VvvvvVVv', 0x06054b50, 0, 0, $n, $n, strlen($dir), strlen($out), 0);
    }

    private static function dosTime(): array
    {
        $g = getdate();
        return [($g['hours'] << 11) | ($g['minutes'] << 5) | intdiv($g['seconds'], 2), (($g['year'] - 1980) << 9) | ($g['mon'] << 5) | $g['mday']];
    }
}

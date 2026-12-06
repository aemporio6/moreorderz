<?php

namespace App\Services;

/**
 * The company logo on every A4 PDF (PO, GRN, prints, cycle reports). Owner answer 21 Nov 2026: use the approved MoreOrderz logo
 * ("Engineering seal", the same as in the app). A company may upload its own file later (setting COMPANY_LOGO = a stored file path);
 * without it the seal is used. Embedded as a data URI so dompdf needs no network.
 */
class Brand
{
    public const SEAL = 'resources/brand/moreorderz-seal.png';

    public static function file(?int $ent = null): string
    {
        $own = (string) (Settings::get('COMPANY_LOGO', $ent, '') ?? '');
        if ($own !== '' && is_file($p = self::path($own)) && in_array(strtolower(pathinfo($p, PATHINFO_EXTENSION)), ['png', 'jpg', 'jpeg'], true)) return $p;
        return base_path(self::SEAL);
    }

    public static function dataUri(?int $ent = null, ?string $file = null): string
    {
        $f = $file ?? self::file($ent); $type = strtolower(pathinfo($f, PATHINFO_EXTENSION)) === 'png' ? 'png' : 'jpeg';
        return 'data:image/' . $type . ';base64,' . base64_encode((string) file_get_contents($f));
    }

    public const WATERMARK = 'resources/brand/moreorderz-watermark.png';
    /** Pages smaller than this (labels, thermal slips) get no watermark and no extra header logo. */
    public const MIN_MM = 120;

    /**
     * Owner 21 Nov 2026: every A4 / letter-size PDF page carries a very light watermark (the seal + "VARTLEAVES LIMITED"), and the
     * logo at the top when the document has none of its own. position:fixed repeats it on every page in dompdf.
     */
    public static function stamp(string $html, float $wMm, float $hMm, ?int $ent = null): string
    {
        if (min($wMm, $hMm) < self::MIN_MM || str_contains($html, 'data-wm="1"')) return $html;
        $w = round(min($wMm, $hMm) * 0.55); $left = round(($wMm - $w) / 2); $top = round(($hMm - $w * 1.03) / 2);
        $wm = '<div data-wm="1" style="position:fixed;left:' . $left . 'mm;top:' . $top . 'mm;width:' . $w . 'mm;z-index:-1"><img src="data:image/png;base64,' . base64_encode((string) file_get_contents(base_path(self::WATERMARK))) . '" style="width:' . $w . 'mm"></div>';
        $logo = str_contains($html, 'alt="logo"') ? '' : '<div style="text-align:right;margin:0 0 2mm">' . self::img($ent, 12) . '</div>';
        $st = self::mark($ent);      // owner 06-12: "Made with MoreOrderz" + the MoreOrderz seal (or the uploaded company stamp) at the foot of every page
        $foot = '<div data-mofoot="1" style="position:fixed;left:0;right:0;bottom:0;font-family:DejaVu Sans,sans-serif;font-size:6.5pt;color:#8a8f98">'
            . ($st ? '<img src="' . self::dataUri($ent, $st) . '" alt="stamp" style="float:right;height:16mm;opacity:.85">' : '') . htmlspecialchars(self::line()) . '</div>';
        if (preg_match('~<body[^>]*>~i', $html, $m, PREG_OFFSET_CAPTURE)) { $at = $m[0][1] + strlen($m[0][0]); return substr($html, 0, $at) . $wm . $foot . $logo . substr($html, $at); }
        return $wm . $foot . $logo . $html;
    }

    /**
     * The logo on every Excel export (owner 21 Nov 2026): a picture at the top right of each sheet, next to the table (the data keeps row 1,
     * so a file can still be imported again), and in the printed page header with "Vartleaves Limited". A CSV file cannot hold a picture.
     */
    public static function xlsx(\PhpOffice\PhpSpreadsheet\Spreadsheet $book, ?int $ent = null): void
    {
        $ref = null;
        foreach ($book->getAllSheets() as $sh) {
            $col = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($sh->getHighestColumn()) + 2;
            $d = new \PhpOffice\PhpSpreadsheet\Worksheet\Drawing(); $d->setName('MoreOrderz'); $d->setDescription('logo'); $d->setPath(self::file($ent)); $d->setHeight(64);
            $d->setCoordinates(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($col) . '1'); $d->setWorksheet($sh);
            $h = new \PhpOffice\PhpSpreadsheet\Worksheet\HeaderFooterDrawing(); $h->setName('logo'); $h->setPath(self::file($ent)); $h->setHeight(36);
            $sh->getHeaderFooter()->addImage($h, \PhpOffice\PhpSpreadsheet\Worksheet\HeaderFooter::IMAGE_HEADER_LEFT);
            $sh->getHeaderFooter()->setOddHeader('&L&G&RVartleaves Limited');
            // owner 06-12: the light MoreOrderz watermark behind the cells, and "Made with MoreOrderz" + page + the company stamp in the printed foot
            $sh->setBackgroundImage((string) file_get_contents(base_path(self::WATERMARK)));
            if ($st = self::mark($ent)) { $f = new \PhpOffice\PhpSpreadsheet\Worksheet\HeaderFooterDrawing(); $f->setName('stamp'); $f->setPath($st); $f->setHeight(40);
                $sh->getHeaderFooter()->addImage($f, \PhpOffice\PhpSpreadsheet\Worksheet\HeaderFooter::IMAGE_FOOTER_RIGHT); }
            $sh->getHeaderFooter()->setOddFooter('&L&8' . str_replace('&', '&&', $ref ?? ($ref = self::line())) . '&C&8Page &P of &N' . (self::mark($ent) ? '&R&G' : ''));
        }
        $p = $book->getProperties(); $code = self::code($ref ?? self::line());      // the file says where it came from (seen again when it is imported)
        $p->setCreator('MoreOrderz')->setLastModifiedBy('MoreOrderz')->setCompany('MoreOrderz · app.moreorderz.com')->setKeywords('MoreOrderz ' . $code)->setDescription(self::line($code))
            ->setCustomProperty('MoreOrderz', $code);
    }

    // ---------- owner 06-12: the company's own logo, stamp and signature; a reference in every file ----------
    public const OWN = ['logo' => 'COMPANY_LOGO', 'stamp' => 'COMPANY_STAMP', 'signature' => 'OWNER_SIGNATURE'];
    public const OWN_LABEL = ['logo' => 'Company logo', 'stamp' => 'Company stamp', 'signature' => 'Owner signature'];

    /** The uploaded picture of a kind (stored path → full path), or null. */
    public static function own(string $kind, ?int $ent = null): ?string
    {
        $ent ??= Context::ent() ? (int) Context::ent() : null;      // the signed-in company when none is named
        $rel = (string) (Settings::get(self::OWN[$kind] ?? '-', $ent, '') ?? '');
        return $rel !== '' && is_file($p = self::path($rel)) ? $p : null;
    }

    /** A stored picture: on the files disk (uploads), else under storage/app (older settings). */
    private static function path(string $rel): string
    {
        $d = \Illuminate\Support\Facades\Storage::disk('local')->path(ltrim($rel, '/'));
        return is_file($d) ? $d : storage_path('app/' . ltrim($rel, '/'));
    }

    /** Owner 06-12 21:20: the tool's own signature at the foot of every file – the uploaded company stamp when there is one, else the MoreOrderz seal. */
    public static function mark(?int $ent = null): string
    {
        return self::own('stamp', $ent) ?? base_path(self::SEAL);
    }

    /** One reference per file: MO-261206-1450-3F2A. */
    public static function ref(): string { return 'MO-' . date('ymd-Hi') . '-' . strtoupper(bin2hex(random_bytes(2))); }

    private static function code(string $line): string { return preg_match('/MO-\d{6}-\d{4}-[0-9A-F]{4}/', $line, $m) ? $m[0] : self::ref(); }

    /** The foot line of every file. */
    public static function line(?string $ref = null): string
    {
        return 'Made with MoreOrderz · app.moreorderz.com · ' . date('j M Y H:i') . ' · Ref ' . ($ref ?? self::ref());
    }

    /** The reference inside a file that came from the tool (xlsx / docx properties), else null. */
    public static function refOf(string $path): ?string
    {
        if (class_exists(\ZipArchive::class)) { $z = new \ZipArchive(); if ($z->open($path) !== true) return null;
            $xml = (string) ($z->getFromName('docProps/custom.xml') ?: '') . (string) ($z->getFromName('docProps/core.xml') ?: ''); $z->close(); }
        else $xml = (string) @file_get_contents($path, false, null, 0, 4 * 1024 * 1024);      // no php-zip: the tool's own .docx is stored uncompressed
        return preg_match('/MO-\d{6}-\d{4}-[0-9A-F]{4}/', $xml, $m) ? $m[0] : null;
    }

    /** The Owner uploads a picture (PNG or JPG, at most 3 MB); kept outside the public folder. */
    public static function upload(int $ent, string $kind, \Illuminate\Http\UploadedFile $f, int $userId): array
    {
        if (! isset(self::OWN[$kind])) throw new \InvalidArgumentException('Unknown picture.');
        $ext = strtolower($f->getClientOriginalExtension()); $info = @getimagesize($f->getRealPath());
        if (! in_array($ext, ['png', 'jpg', 'jpeg'], true) || ! $info || ! in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG], true)) throw new \InvalidArgumentException('Choose a PNG or JPG picture.');
        if ($f->getSize() > 3 * 1024 * 1024) throw new \InvalidArgumentException('The picture is larger than 3 MB.');
        $rel = 'brand/' . $ent . '-' . $kind . '-' . date('YmdHis') . '.' . ($info[2] === IMAGETYPE_PNG ? 'png' : 'jpg');
        \Illuminate\Support\Facades\Storage::disk('local')->put($rel, (string) file_get_contents($f->getRealPath()));
        $old = Settings::get(self::OWN[$kind], $ent, ''); Settings::set(self::OWN[$kind], $rel, $ent);
        Audit::log('sys_settings', 0, 'UPDATE', [self::OWN[$kind] => [$old ?: null, $rel]], self::OWN_LABEL[$kind] . ' uploaded', $ent);
        return self::state($ent);
    }

    public static function remove(int $ent, string $kind, int $userId): array
    {
        if (! isset(self::OWN[$kind])) throw new \InvalidArgumentException('Unknown picture.');
        $old = Settings::get(self::OWN[$kind], $ent, ''); Settings::set(self::OWN[$kind], '', $ent);
        Audit::log('sys_settings', 0, 'UPDATE', [self::OWN[$kind] => [$old ?: null, null]], self::OWN_LABEL[$kind] . ' removed', $ent);
        return self::state($ent);
    }

    public static function state(int $ent): array
    {
        $out = [];
        foreach (self::OWN_LABEL as $k => $l) { $p = self::own($k, $ent); $out[] = ['kind' => $k, 'label' => $l, 'set' => (bool) $p, 'url' => $p ? '/api/brand/' . $k . '?v=' . filemtime($p) : null]; }
        return ['pictures' => $out, 'sign_formal' => Choices::get('SIGN_FORMAL_DOCS', $ent), 'line' => self::line('MO-000000-0000-0000')];
    }

    /** The Owner's signature on a formal document (PO …) – only when he uploaded one and chose SIGN_FORMAL_DOCS = ON. */
    public static function signature(?int $ent = null, int $mm = 14): string
    {
        $p = self::own('signature', $ent);
        if (! $p || Choices::get('SIGN_FORMAL_DOCS', $ent ?: 1) !== 'ON') return '';
        return '<img src="' . self::dataUri($ent, $p) . '" alt="signature" style="height:' . $mm . 'mm">';
    }

    /** <img> for a PDF header; $mm = height in millimetres. */
    public static function img(?int $ent = null, int $mm = 16): string
    {
        return '<img src="' . self::dataUri($ent) . '" alt="logo" style="height:' . $mm . 'mm;width:' . $mm . 'mm">';
    }
}

<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * Owner 26-11 22:28 – ONE importer for everything (MY TOOL's Smart Import, docbrain and "Where does this go?" together, and further):
 * whatever comes in – files of any kind, many at once, a whole Drive folder, a Drive / web link, a pasted table, a pasted screenshot – is kept
 * (nothing is lost), read (tables, Excel, Word, PDF text; pictures and scanned PDFs are read in the browser and the text comes with them),
 * understood (what it is, which supplier, which PO, which products, amount / currency / date / invoice no.) and offered to its place:
 *   open  – a table goes to the screen whose importer takes it (that screen keeps its own checks, mapping and undo; the file is handed over)
 *   attach – a document goes onto its record (PO, supplier, product, payment) as a Document, and shows there in every list
 *   form  – a new thing it names (an unknown supplier, a payment on a receipt) opens its form already filled in; saved → the file goes onto it
 *   keep  – kept in Documents of the company; skip – set aside (still listed under "Set aside", never deleted).
 * Every proposal says why; the best one is chosen by itself; nothing is written until the person presses.
 */
class Intake
{
    public const MAX_MB = 25;
    public const TABLE = ['csv', 'tsv', 'txt', 'xlsx', 'xls'];
    public const PICTURE = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'bmp', 'heic'];

    /** The real kind of a file from its first bytes, then its name (MY TOOL filetype: names without an ending are common). */
    /**
     * THE BIG PLAN 3.1: the best place of a file / capture on the confidence scale. SURE (an attach / vault, e.g. the PO number written in it, or a place
     * taught LEARN_AUTO_AFTER times) → done by itself, with Undo, noted on Automatic steps; LIKELY → noted as a suggestion (one press there or on the
     * capture screen); a file that came before is never placed by itself again.
     */
    private static function autoPlace(int $ent, object $u, int $id, array $a, bool $again): array
    {
        $top = ($a['proposals'] ?? [])[0] ?? null; if (! $top || ! in_array($top['action'] ?? '', ['attach', 'vault'], true)) return $a;      // only when the BEST place is to attach (never over "load it" / "put the cartons in")
        $sc = (int) ($top['score'] ?? 0); $title = 'File ' . mb_substr((string) $a['name'], 0, 60) . ' → ' . mb_substr((string) $top['title'], 0, 120);
        $sug = ['action' => $top['action'], 'entity' => $top['entity'] ?? '', 'entity_id' => (int) ($top['entity_id'] ?? 0), 'category' => $top['category'] ?? null, 'kind' => $top['kind'] ?? null];
        $lv = Confidence::level($sc, $ent);
        // owner 24-12: a supplier's paper with goods on it waits for its window – put away by itself, its order, shipment and cartons would never be asked for
        $pp = (json_decode((string) DB::table('mo_intake')->where('id', $id)->value('facts_json'), true) ?: [])['paper'] ?? null; if (! $again && $lv === 'SURE' && $pp && ! empty($pp['lines']) && in_array($pp['kind'], ['Proforma invoice (PI)', 'Commercial invoice', 'Packing list', 'Product information', 'Freight invoice'], true)) { Confidence::note($ent, 'file', 'intake:' . $id, Confidence::likely($ent), $title, (string) ($top['why'] ?? '') . ' · its figures wait on the document desk', 'mo_intake', $id, $sug); return $a; }
        if ($lv !== 'SURE' || $again) { Confidence::note($ent, 'file', 'intake:' . $id, $again && $lv === 'SURE' ? Confidence::likely($ent) : $sc, $title, (string) ($top['why'] ?? '') . ($again ? ' · the same file came before – not placed by itself' : ''), 'mo_intake', $id, $sug); return $a; }
        try { $res = self::decide($ent, $id, $sug, $u, true); }
        catch (\Throwable $e) { Confidence::note($ent, 'file', 'intake:' . $id, Confidence::likely($ent), $title, (string) ($top['why'] ?? '') . ' · could not be done by itself: ' . mb_substr($e->getMessage(), 0, 80), 'mo_intake', $id, $sug); return $a; }
        Confidence::note($ent, 'file', 'intake:' . $id, $sc, $title, (string) ($top['why'] ?? ''), 'mo_intake', $id, $sug);
        return self::row(DB::table('mo_intake')->where('id', $id)->first()) + ['auto' => ['message' => 'Put by itself: ' . $top['title'] . ' (sure – ' . ($top['why'] ?? '') . ')', 'undo' => $res['undo'] ?? null, 'link' => '#/rec/' . $sug['entity'] . '/' . $sug['entity_id']]];
    }

    public static function sniff(string $head, string $name): string
    {
        $e = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (str_starts_with($head, '%PDF')) return 'pdf';
        if (str_starts_with($head, "\x89PNG")) return 'png';
        if (str_starts_with($head, "\xFF\xD8\xFF")) return 'jpg';
        if (str_starts_with($head, 'GIF8')) return 'gif';
        if (str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP') return 'webp';
        if (str_starts_with($head, "\xD0\xCF\x11\xE0")) return in_array($e, ['doc', 'xls'], true) ? $e : 'xls';
        if (str_starts_with($head, "PK\x03\x04")) return str_contains($head, 'word/') ? 'docx' : (str_contains($head, 'xl/') ? 'xlsx' : (in_array($e, ['docx', 'xlsx', 'zip'], true) ? $e : 'zip'));
        if ($e !== '') return $e;
        return preg_match('/[\t,;].*\n/', substr($head, 0, 2000)) ? 'csv' : 'txt';
    }

    /** Take one thing in: keep the bytes, read what can be read here, understand it. $text = what the browser read (PDF / picture). */
    public static function take(int $ent, object $u, string $bytes, string $name, string $source = 'UPLOAD', ?string $url = null, ?string $text = null, ?string $readBy = null, ?array $ctx = null): array
    {
        if ($bytes === '') throw new \InvalidArgumentException("$name is empty.");
        if (strlen($bytes) > self::MAX_MB * 1048576) throw new \InvalidArgumentException("$name is larger than " . self::MAX_MB . ' MB – keep it in Drive and paste its link.');
        $ext = self::sniff(substr($bytes, 0, 4096), $name); $sha = hash('sha256', $bytes);
        $name = mb_substr(trim(preg_replace('/[\x00-\x1F\/\\\\]+/u', ' ', $name)) ?: 'pasted', 0, 180); if (! pathinfo($name, PATHINFO_EXTENSION)) $name .= '.' . $ext;
        $before = DB::table('mo_intake')->where('fk_id_ent', $ent)->where('sha256', $sha)->orderByDesc('id')->first();
        if ($before) {      /* owner 11-12 12:50 / 13:17: the same file sent again (5 times from the phone) is never a new copy – the one already here opens, with where it went */
            $upd = ['updated_at' => now()]; if ($before->status === 'SKIPPED') $upd['status'] = 'NEW';
            if (($c = self::ctx($ctx)) && empty($before->ctx_entity)) { $upd['ctx_entity'] = $c[0]; $upd['ctx_id'] = $c[1]; }
            DB::table('mo_intake')->where('id', $before->id)->update($upd);
            $a = ! empty($upd['ctx_entity']) ? self::analyse((int) $before->id) : self::row(DB::table('mo_intake')->where('id', $before->id)->first());
            return $a + ['was' => $before->status, 'again' => 'Already here – the same file came in on ' . substr((string) $before->created_at, 0, 16) . (in_array($before->status, ['NEW', 'SKIPPED'], true) ? ' and waits to be placed' : ' and was ' . strtolower((string) $before->status)) . '. No second copy was made.', 'same_as' => (int) $before->id];
        }
        $path = 'intake/' . $ent . '/' . date('Ym') . '/' . bin2hex(random_bytes(8)) . '.' . $ext;
        Storage::disk('local')->put($path, $bytes);
        $id = (int) DB::table('mo_intake')->insertGetId(['fk_id_ent' => $ent, 'user_id' => $u->id, 'name' => $name, 'ext' => $ext, 'mime' => mb_substr((string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes), 0, 100),
            'size_bytes' => strlen($bytes), 'sha256' => $sha, 'path' => $path, 'source' => $source, 'url' => $url ? mb_substr($url, 0, 500) : null, 'status' => 'NEW', 'created_at' => now(), 'updated_at' => now()]
            + (($c = self::ctx($ctx)) ? ['ctx_entity' => $c[0], 'ctx_id' => $c[1]] : []));
        $t = $text !== null && trim($text) !== '' ? $text : self::read(Storage::disk('local')->path($path), $ext);
        DB::table('mo_intake')->where('id', $id)->update(['text' => mb_substr((string) $t, 0, 200000), 'read_by' => $text !== null && trim($text) !== '' ? ($readBy ?: 'browser') : ($t !== '' ? 'server' : null)]);
        $a = self::analyse($id);
        if ($source !== 'PHONE_LIST') $a = self::autoPlace($ent, $u, $id, $a, (bool) $before);      // THE BIG PLAN 3.1: sure → put in place by itself (with Undo); fairly sure → suggested
        return $a;
    }

    /**
     * Next #3 "File a document from anywhere": the record the person was on when he filed it. [form key, id] or null.
     * The browser sends a form key (record page) or a table (PO, cycle, product pages); it must exist and be a real record.
     */
    public static function ctx(?array $c): ?array
    {
        if (! $c || empty($c['entity']) || (int) ($c['id'] ?? 0) <= 0) return null;
        $e = (string) $c['entity']; if (! Registry::exists($e)) $e = (string) (RecordService::formOfTable($e) ?: '');
        if ($e === '' || ! Registry::exists($e)) return null; $t = Registry::table($e);
        return $t && DB::table($t)->where('id', (int) $c['id'])->exists() ? [mb_substr($e, 0, 60), (int) $c['id']] : null;
    }

    /** "PO P-0012" / "supplier Shenzhen Toys" – what the record is called, for the proposal. */
    public static function ctxLabel(string $e, int $id): string
    {
        $t = (string) Registry::table($e); $col = $t ? Registry::labelColumn($t) : null;
        $v = $t && $col ? trim((string) DB::table($t)->where('id', $id)->value($col)) : '';
        $what = ['t_src_po' => 'PO', 't_src_suppliers' => 'supplier', 't_product_vendors' => 'product', 't_src_cycles' => 'cycle', 't_sales' => 'order', 't_invoices' => 'invoice', 't_branches' => 'shop'][$t] ?? 'this record';
        return $what . ' ' . ($v !== '' && $col !== 'id' ? mb_substr($v, 0, 60) : '#' . $id);
    }

    /** Text of what the server can read itself: tables, Excel, Word, PDF (when the PDF tool is there). */
    public static function read(string $path, string $ext): string
    {
        try {
            if (in_array($ext, ['csv', 'tsv', 'txt'], true)) return mb_convert_encoding((string) file_get_contents($path, false, null, 0, 2000000), 'UTF-8', 'UTF-8, UTF-16LE, Windows-1252, GB18030');
            if (in_array($ext, ['xlsx', 'xls'], true)) {
                $book = \PhpOffice\PhpSpreadsheet\IOFactory::load($path); $out = [];
                foreach ($book->getAllSheets() as $sh) { $out[] = '## ' . $sh->getTitle(); foreach ($sh->toArray(null, true, true, false) as $i => $r) { if ($i >= 400) break; $out[] = implode("\t", array_map(fn ($v) => (string) $v, $r)); } }
                return implode("\n", $out);
            }
            if ($ext === 'docx') { $z = new \ZipArchive(); if ($z->open($path) !== true) return ''; $x = (string) $z->getFromName('word/document.xml'); $z->close();
                return trim(html_entity_decode(strip_tags(str_replace(['</w:p>', '<w:tab/>', '<w:br/>'], ["\n", "\t", "\n"], $x)), ENT_QUOTES | ENT_XML1, 'UTF-8')); }
            if ($ext === 'pdf') foreach (['/usr/bin/pdftotext', '/usr/local/bin/pdftotext'] as $tool) if (is_executable($tool)) {
                $p = new \Symfony\Component\Process\Process([$tool, '-layout', '-l', '6', '-enc', 'UTF-8', $path, '-']); $p->setTimeout(30); $p->run(); return $p->isSuccessful() ? $p->getOutput() : ''; }
        } catch (\Throwable $e) { report($e); }
        return '';
    }

    /** What it is, what it belongs to and where it can go – stored with the row and returned. */
    public static function analyse(int $id): array
    {
        $r = DB::table('mo_intake')->where('id', $id)->first() ?? throw new \InvalidArgumentException('Not found.');
        $ent = (int) $r->fk_id_ent; $text = (string) $r->text; $ext = (string) $r->ext; $path = Storage::disk('local')->path((string) $r->path);
        $props = []; $facts = ['read' => $text !== '' ? (mb_strlen($text) . ' characters read' . ($r->read_by ? " ({$r->read_by})" : '')) : 'nothing could be read from it'];
        $kind = null; $paper = PaperRead::of($path, $ext, $text); $facts['reader'] = PaperRead::VERSION; if ($paper) $facts['paper'] = $paper;      /* owner 24-12: a supplier's paper is read by its cells and proves its own total; the amount is right or empty */
        $text = PaperRead::part($text, $paper);      // numbers and names of an "Instructions" or example sheet are not this paper's
        $isTable = in_array($ext, self::TABLE, true) && ! $paper;
        // 0. a Seller Central report (owner 03-12) → the Amazon reports screen
        if (in_array($ext, ['txt', 'tsv', 'csv', 'xlsx', 'xlsm'], true)) { try { if ($ar = AmazonReports::read($path, (string) $r->name)) { $kind = 'Amazon: ' . AmazonReports::KINDS[$ar['kind']];
            $props[] = ['action' => 'open', 'screen' => '#/amazon-reports', 'title' => 'Load it in Amazon reports (' . count($ar['rows']) . ' SKUs)', 'why' => 'the headings of Amazon\'s ' . AmazonReports::KINDS[$ar['kind']], 'score' => 99]; } } catch (\Throwable $e) { } }
        // 1. a table → the screen whose importer takes it
        if ($isTable && ! $props) {
            try { $rec = Importer::recommend($path, (string) $r->name); $kind = $rec['best']['title'];
                foreach (array_merge([$rec['best']], $rec['others']) as $i => $o) $props[] = ['action' => 'open', 'screen' => $o['screen'], 'title' => 'Load it in ' . $o['title'], 'why' => $o['why'], 'score' => (int) $o['score']];
            } catch (\Throwable $e) { $facts['table'] = $e->getMessage(); }
        }
        // 2. carrier labels
        if ($ext === 'pdf' && $text !== '') foreach (CarrierLabels::KNOWN_TRACKING as $re) if (preg_match_all($re, $text, $m) && count($m[0]) >= 1) {
            $kind = 'Carrier labels'; $props[] = ['action' => 'open', 'screen' => '#/labels', 'title' => 'Load the labels (' . count(array_unique($m[0])) . ' tracking numbers found)', 'why' => 'tracking numbers of a carrier in the text', 'score' => 96]; break; }
        // 3. a document: kind, supplier, PO, products, amounts
        if (! $kind || ! $isTable) {
            $dk = $paper ? $paper['kind'] : (DocDesk::bankOnly($text) ? 'Bank account details' : SupplierUploads::kind((string) $r->name, $text, $ext)); $kind ??= $dk;      /* owner 11-12: a bank account letter is not an invoice */
            $hay = mb_strtoupper($text . ' ' . $r->name);
            $sup = null; if ($text !== '') foreach (DB::table('t_src_suppliers')->where(fn ($q) => $q->where('fk_id_ent', $ent)->orWhereNull('fk_id_ent')->orWhere('fk_id_ent', 0))->where('f_active', 1)->get(['id', 'supplier_name']) as $s)
                if (mb_strlen(trim((string) $s->supplier_name)) >= 4 && str_contains($hay, mb_strtoupper(trim((string) $s->supplier_name))) && (! $sup || mb_strlen($s->supplier_name) > mb_strlen($sup->supplier_name))) $sup = $s;
            if (! $sup && $text !== '') {      /* owner 10-12 08:43: the name on the paper is rarely typed like ours ("Joyce Wen" / "JOYACE WEN", a company with Co., Ltd) – every word of our name close to a word of the paper counts */
                $words = array_values(array_unique(array_filter(preg_split('/[^A-Z0-9]+/u', $hay), fn ($w) => mb_strlen($w) >= 3))); $best = 0;
                foreach (DB::table('t_src_suppliers')->where(fn ($q) => $q->where('fk_id_ent', $ent)->orWhereNull('fk_id_ent')->orWhere('fk_id_ent', 0))->where('f_active', 1)->get(['id', 'supplier_name']) as $s2) {
                    $nw = array_values(array_filter(preg_split('/[^A-Z0-9]+/u', mb_strtoupper((string) $s2->supplier_name)), fn ($w) => mb_strlen($w) >= 3 && ! in_array($w, ['LTD', 'LIMITED', 'CO', 'COMPANY', 'TRADING', 'THE', 'AND', 'INC'], true))); if (! $nw) continue; $hit = 0;
                    foreach ($nw as $w) foreach ($words as $x) if ($x === $w || (mb_strlen($w) >= 4 && abs(mb_strlen($x) - mb_strlen($w)) <= 1 && levenshtein($x, $w) <= 1)) { $hit++; break; }
                    if ($hit === count($nw) && $hit > $best) { $best = $hit; $sup = $s2; $facts['supplier_like'] = 'name close to the one on the paper'; }
                }
            }
            $pos = [];
            foreach (DB::table('t_src_po')->where('fk_id_ent', $ent)->where('f_active', 1)->orderByDesc('id')->limit(3000)->get(['id', 'po_code', 'po_number', 'fk_id_supplier', 'po_total', 'fk_id_cycle', 'notes']) as $p) {
                foreach ([$p->po_number, $p->po_code] as $no) if ($no && mb_strlen((string) $no) >= 4 && preg_match('~(?<![A-Z0-9])' . preg_quote(mb_strtoupper((string) $no), '~') . '(?![A-Z0-9])~u', $hay)) { $pos[$p->id] = $p; break; }
                /* owner 10-12 08:43: a supplier's invoice / PI never carries OUR PO number – it carries the supplier's own reference, kept on the PO ("Order ref: WAP-UK-JW20261103003"); spaces, dashes and line breaks in the PDF do not matter */
                if (! isset($pos[$p->id]) && preg_match('/^Order ref:\s*([^\r\n]+)/i', (string) $p->notes, $rm)) { $ref = preg_replace('/[^A-Z0-9]/', '', mb_strtoupper($rm[1])); $flat ??= preg_replace('/[^A-Z0-9]/', '', $hay);
                    if (strlen($ref) >= 6 && preg_match('/\d/', $ref) && str_contains($flat, $ref)) { $pos[$p->id] = $p; $facts['po_by_ref'] = trim($rm[1]); } }
            }
            if (! $pos && $sup && ($g = SupplierUploads::guessPo($ent, (int) $sup->id, $text))) { $p = DB::table('t_src_po')->where('id', $g[0])->first(); if ($p) { $pos[$p->id] = $p; $facts['po_guess'] = $g[1]; } }
            $skus = []; if ($text !== '') foreach (DB::table('t_product_vendors')->where('fk_id_ent', $ent)->where('f_active', 1)->whereRaw('CHAR_LENGTH(SKU_VENDOR) >= 4')->limit(8000)->pluck('SKU_VENDOR', 'id') as $pid => $sku)
                if (preg_match('~(?<![A-Z0-9-])' . preg_quote(mb_strtoupper((string) $sku), '~') . '(?![A-Z0-9-])~u', $hay)) { $skus[$pid] = $sku; if (count($skus) >= 30) break; }
            $money = $paper ? ['amount' => $paper['total'], 'cur' => (string) $paper['cur'], 'date' => (string) $paper['date'], 'refs' => $paper['no'] ? [$paper['no']] : []] : self::money($text);
            if (count($pos) > 1 && $money['amount']) uasort($pos, fn ($a, $b) => abs((float) $a->po_total - $money['amount']) <=> abs((float) $b->po_total - $money['amount']));      /* the same invoice number stands on several orders: the one with this total comes first */
            $facts += array_filter(['kind' => $dk, 'supplier' => $sup->supplier_name ?? null, 'pos' => array_values(array_map(fn ($p) => $p->po_number ?: $p->po_code, $pos)) ?: null,
                'products' => array_values($skus) ?: null, 'amount' => $money['amount'], 'currency' => $money['cur'] ?: null, 'date' => $money['date'] ?: null, 'refs' => $money['refs'] ?: null]);
            // owner 04-12 21:28: a tracking number or an order number in it (a chat, a screenshot, a label) → that sale order is proposed first
            $saleProps = [];
            if ($text !== '') { $toks = array_values(array_unique(array_filter(preg_split('/[\s,;:()\[\]"\']+/u', mb_strtoupper($text . ' ' . $r->name)), fn ($t) => mb_strlen($t) >= 6 && preg_match('/\d/', $t))));
                if ($toks) { $toks = array_slice($toks, 0, 200); $sf = RecordService::formOfTable('t_sales') ?: 't_sales';
                    foreach (DB::table('t_sales')->where('fk_id_ent', $ent)->where(fn ($w) => $w->whereIn('order_no', $toks)->orWhereIn('tracking_no', $toks))->orderByDesc('id')->limit(3)->get(['id', 'order_no', 'tracking_no', 'sku', 'd_order']) as $so) {
                        $byTrack = $so->tracking_no && in_array(mb_strtoupper((string) $so->tracking_no), $toks, true);
                        $saleProps[] = ['action' => 'attach', 'entity' => $sf, 'entity_id' => (int) $so->id, 'category' => $byTrack ? 'Shipping proof' : 'Order evidence', 'title' => 'Put it on order ' . $so->order_no . ($so->sku ? ' (' . $so->sku . ')' : ''),
                            'why' => $byTrack ? 'its tracking number ' . $so->tracking_no . ' is in it' : 'the order number is in it', 'score' => $byTrack ? 94 : 91]; }
                    if ($saleProps) { $facts['orders'] = array_values(array_unique(array_map(fn ($x) => preg_replace('/^Put it on order /', '', $x['title']), $saleProps))); $kind = $kind && $kind !== 'Other' ? $kind : ($saleProps[0]['category']); }
                    elseif (preg_grep('/^(1Z[0-9A-Z]{16}|[A-Z]{2}\d{9}[A-Z]{2}|\d{12,22})$/', $toks)) $facts['tracking'] = 'a tracking number – no order with it in the tool yet'; } }
            $props = array_merge($props, $saleProps);
            if ($text !== '') { [$shp, $shf] = ShipmentMatch::propose($ent, $text, $money, $sup, $dk); $props = array_merge($props, $shp); $facts += $shf; }      /* owner 10-12: a shipping / freight paper is recognised by its cartons, weight, CBM, container, amount */
            $poForm = RecordService::formOfTable('t_src_po') ?: 't_src_po'; $supForm = RecordService::formOfTable('t_src_suppliers') ?: 't_src_suppliers';
            $far = fn ($p) => $paper && $paper['total'] && (float) $p->po_total > 0 && abs((float) $p->po_total - $paper['total']) > $paper['total'] * 0.005;      /* the number alone is not enough: suppliers use one number twice */
            if ($pos && $far(reset($pos))) $facts['far'] = [reset($pos)->po_number ?: reset($pos)->po_code, (float) reset($pos)->po_total];
            foreach (array_slice($pos, 0, 3, true) as $p) $props[] = ['action' => 'attach', 'entity' => $poForm, 'entity_id' => (int) $p->id, 'category' => $dk, 'title' => 'Put it on ' . (RecordFace::of('t_src_po', (int) $p->id) ?? ($p->po_number ?: $p->po_code)) . ' as ' . $dk,
                'why' => (isset($facts['po_guess']) ? $facts['po_guess'] : 'the PO number is written in it') . ($far($p) ? ' – but this paper says ' . number_format($paper['total'], 2) . ' and the order ' . number_format((float) $p->po_total, 2) : ''), 'score' => $far($p) ? 72 : (isset($facts['po_guess']) ? 80 : 92)];
            if ($sup) $props[] = ['action' => 'attach', 'entity' => $supForm, 'entity_id' => (int) $sup->id, 'category' => $dk, 'title' => "Put it on the supplier {$sup->supplier_name}", 'why' => 'the supplier\'s name is in it', 'score' => $pos ? 60 : 85];
            // owner 05-12 (better than MY TOOL): no number written in it – the AMOUNT and the GOODS WORDS still point to the order
            if (! $pos && $money['amount']) { $amt = (float) $money['amount'];
                foreach (DB::table('t_src_po')->where('fk_id_ent', $ent)->where('f_active', 1)->whereBetween('po_total', [$amt * 0.995, $amt * 1.005])->orderByDesc('id')->limit(2)->get(['id', 'po_number', 'po_code', 'po_total']) as $p) {
                    $props[] = ['action' => 'attach', 'entity' => $poForm, 'entity_id' => (int) $p->id, 'category' => $dk, 'title' => 'Put it on ' . (RecordFace::of('t_src_po', (int) $p->id) ?? ($p->po_number ?: $p->po_code)) . ' as ' . $dk, 'why' => 'the amount ' . number_format($amt, 2) . ' is this PO\'s total', 'score' => 78]; }
                $payForm = RecordService::formOfTable('t_src_payments');
                if ($payForm) foreach (DB::table('t_src_payments')->where('fk_id_ent', $ent)->whereBetween('payment_amount', [$amt * 0.999, $amt * 1.001])->orderByDesc('payment_date')->limit(2)->get(['id', 'payment_amount', 'payment_date', 'fk_id_po']) as $pm) {
                    $props[] = ['action' => 'attach', 'entity' => $payForm, 'entity_id' => (int) $pm->id, 'category' => $dk === 'Other' ? 'Payment proof' : $dk, 'title' => 'Put it on the supplier payment of ' . number_format((float) $pm->payment_amount, 2) . ' (' . substr((string) $pm->payment_date, 0, 10) . ')', 'why' => 'a payment of exactly this amount', 'score' => preg_match('/\b(paid|payment|transfer|remittance|receipt)\b/i', $text) ? 86 : 74]; } }
            if (! $skus && ! $pos && $text !== '' && ! ($paper && $paper['lines'])) {      // the goods named in words (toilet brush, plunger…) → the product
                $words = array_values(array_unique(array_filter(preg_split('/[^a-z]+/', mb_strtolower($text . ' ' . $r->name)), fn ($w) => strlen($w) >= 4 && ! in_array($w, ['with', 'from', 'this', 'that', 'your', 'have', 'order', 'total', 'price', 'thanks', 'please', 'delivered', 'parcel', 'today'], true))));
                if (count($words) >= 1) { $best = [];
                    foreach (DB::table('t_product_vendors')->where('fk_id_ent', $ent)->where('f_active', 1)->where(fn ($w) => array_map(fn ($x) => $w->orWhere('product_name_vendor', 'like', '%' . $x . '%'), array_slice($words, 0, 12)))->limit(300)->get(['id', 'SKU_VENDOR', 'product_name_vendor']) as $pv) {
                        $nw = array_filter(preg_split('/[^a-z]+/', mb_strtolower((string) $pv->product_name_vendor)), fn ($w) => strlen($w) >= 4); $hit = array_values(array_intersect($nw, $words));
                        if (count($hit) >= 2) $best[] = [count($hit) / max(1, count($nw)), $pv, $hit]; }
                    usort($best, fn ($a, $b) => $b[0] <=> $a[0]);
                    foreach (array_slice($best, 0, 2) as [$sc, $pv, $hit]) $props[] = ['action' => 'attach', 'entity' => RecordService::formOfTable('t_product_vendors') ?: 't_product_vendor', 'entity_id' => (int) $pv->id, 'category' => $dk, 'title' => 'Put it on ' . $pv->SKU_VENDOR . ' · ' . $pv->product_name_vendor, 'why' => 'the goods named in it: ' . implode(', ', $hit), 'score' => (int) round(55 + 25 * min(1, $sc))]; } }
            if (count($skus) === 1 && ! $pos) { $pid = array_key_first($skus); $props[] = ['action' => 'attach', 'entity' => RecordService::formOfTable('t_product_vendors') ?: 't_product_vendor', 'entity_id' => (int) $pid, 'category' => $dk, 'title' => 'Put it on the product ' . $skus[$pid], 'why' => 'its SKU is in it', 'score' => 70]; }
            $paidWords = preg_match('/\b(paid|payment|transfer(red)?|remittance|receipt|debited|successful)\b|付款|转账|汇款|成功/iu', $text);
            if ($money['amount'] && $paidWords && (! $paper || ($paper['kind'] === 'Payment receipt' && empty($paper['unpaid'])))) $props[] = ['action' => 'form', 'form' => 'src_payment', 'title' => 'Record a supplier payment of ' . number_format($money['amount'], 2) . ' ' . ($money['cur'] ?: ''),
                'preset' => array_filter(['payment_amount' => $money['amount'], 'payment_date' => $money['date'] ?: null, 'fk_id_supplier' => $sup ? (int) $sup->id : ($pos ? (int) reset($pos)->fk_id_supplier : null), 'fk_id_cycle' => $pos ? (int) reset($pos)->fk_id_cycle : null,
                    'fk_id_currency' => $money['cur'] ? DB::table('cat_currency')->where('currency_code', $money['cur'] === 'CNY' ? 'CNY' : $money['cur'])->value('id') : null]), 'entity_after' => RecordService::formOfTable('t_src_payments') ?: 'src_payment', 'why' => 'it reads like a payment receipt (amount' . ($money['date'] ? ', date' : '') . ')', 'score' => $pos ? 88 : 75];
            if (! $sup && in_array($dk, ['Proforma invoice (PI)', 'Commercial invoice', 'Packing list', 'Contract'], true) && ($nm = self::sellerName($text)))
                $props[] = ['action' => 'form', 'form' => $supForm, 'title' => "New supplier “{$nm}”", 'preset' => ['supplier_name' => $nm, '__label' => $nm], 'why' => 'this seller is not among your suppliers yet', 'score' => 65];
        }
        if (! empty($r->ctx_entity) && $r->ctx_id) {      // filed from a record: that record comes first, with its kind
            $dk = $dk ?? SupplierUploads::kind((string) $r->name, $text, $ext); $lbl = self::ctxLabel((string) $r->ctx_entity, (int) $r->ctx_id);
            $props = array_values(array_filter($props, fn ($p) => ! ($p['action'] === 'attach' && $p['entity'] === $r->ctx_entity && (int) $p['entity_id'] === (int) $r->ctx_id)));
            $props[] = ['action' => 'attach', 'entity' => (string) $r->ctx_entity, 'entity_id' => (int) $r->ctx_id, 'category' => $dk, 'title' => 'Put it on ' . $lbl . ' as ' . $dk, 'why' => 'you filed it from this record; its kind is guessed from ' . ($text !== '' ? 'what it says' : 'its name'), 'score' => 99];
            $facts['from'] = $lbl;
        }
        // owner 27-11 02:31 a supplier's packing list: its carton figures go into the products' packaging – "shall I put it in?"
        if ($text !== '' && (($dk ?? '') === 'Packing list' || preg_match('/pcs ?\/ ?ctn|carton size|meas(urement)?|g\.?\s?w\.?/iu', $text)) && ($pk = Packaging::proposal($ent, $text))) {
            $props[] = ['action' => 'packaging', 'rows' => $pk, 'title' => 'Put the carton figures of ' . count($pk) . ' product(s) in: ' . implode(', ', array_slice(array_column($pk, 'sku'), 0, 4)) . (count($pk) > 4 ? ' …' : ''),
                'why' => implode('; ', array_slice(array_map(fn ($r) => $r['sku'] . ': ' . implode(', ', array_map(fn ($k, $c) => str_replace('_', ' ', $k) . ' ' . ($c['from'] ?: '—') . ' → ' . $c['to'], array_keys($r['changes']), $r['changes'])), $pk), 0, 3)), 'score' => 95];
            $facts['packing'] = count($pk) . ' product(s) with carton figures';
        }
        // owner 27-11 02:31 the product vault: a product file (picture, artwork, label, A+, dieline …) goes to its place in its product's vault
        $vk = ProductVault::guess((string) $r->name, $ext, $text); $ctxProd = ! empty($r->ctx_entity) && Registry::table((string) $r->ctx_entity) === 't_product_vendors' ? (int) $r->ctx_id : 0;
        $vp = $ctxProd ?: (in_array($ext, array_merge(ProductVault::IMAGE, ProductVault::VECTOR, ['pdf', 'mp4', 'mov']), true) || $vk !== 'OTHER' ? ProductVault::productOf($ent, (string) $r->name, $vk === 'OTHER' ? '' : $text) : null);
        if ($vp && ($ctxProd || $vk !== 'OTHER' || in_array($ext, ProductVault::IMAGE, true))) {
            $sku = (string) DB::table('t_product_vendors')->where('id', $vp)->value('SKU_VENDOR'); $mp = $vk === 'LISTING' ? ProductVault::marketplaceOf((string) $r->name, $ent) : null;
            $props[] = ['action' => 'vault', 'entity' => RecordService::formOfTable('t_product_vendors') ?: 't_product_vendor', 'entity_id' => $vp, 'kind' => $vk, 'marketplace' => $mp, 'category' => ProductVault::KINDS[$vk],
                'title' => "Put it in the vault of {$sku} › " . ProductVault::KINDS[$vk], 'why' => ($ctxProd ? 'you filed it from this product' : 'its SKU is in the ' . (str_contains(mb_strtoupper((string) $r->name), mb_strtoupper($sku)) ? 'file name' : 'text')) . '; the place is read from its name and type', 'score' => $ctxProd ? 100 : 93];
            $facts['vault'] = "$sku › " . ProductVault::KINDS[$vk];
        }
        $props[] = ['action' => 'keep', 'title' => 'Keep it in Documents', 'why' => 'kept with the company, found by search', 'score' => 30];
        $props[] = ['action' => 'skip', 'title' => 'Set aside', 'why' => 'nothing is done; it stays listed under Set aside', 'score' => 1];
        if ($kind) foreach (Learn::suggest($ent, 'intake', (string) $kind, 1) as $l) foreach ($props as &$pp) {      // owner 03-12: what was done with this kind of file before comes first
            if (self::sig($pp) === $l['value']) { $pp['score'] = $l['times'] >= Learn::autoAfter($ent) ? max((int) $pp['score'], 90) + min(9, $l['times']) : max((int) $pp['score'], 70) + min(9, $l['times']);      /* THE BIG PLAN 3.1: sure only after LEARN_AUTO_AFTER times */ $pp['why'] = trim(($pp['why'] ?? '') . ' · ' . $l['why'], ' ·'); $pp['learned'] = true; } } unset($pp);
        usort($props, fn ($a, $b) => $b['score'] <=> $a['score']);
        foreach ($props as &$pp) $pp['level'] = Confidence::level((int) $pp['score'], $ent); unset($pp);      // THE BIG PLAN 3.1: the same scale everywhere
        DB::table('mo_intake')->where('id', $id)->update(['kind' => mb_substr((string) $kind, 0, 60) ?: null, 'facts_json' => json_encode($facts, JSON_UNESCAPED_UNICODE), 'proposals_json' => json_encode($props, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
        return self::row(DB::table('mo_intake')->where('id', $id)->first());
    }

    /** Amount, currency, date and reference numbers a receipt / invoice shows (MY TOOL ocrFacts, made stricter). */
    public static function money(string $text): array
    {
        $out = ['amount' => null, 'cur' => '', 'date' => '', 'refs' => []]; if (trim($text) === '') return $out;
        $flat = preg_replace('/\s+/u', ' ', $text);
        $curOf = fn (string $s) => preg_match('/¥|￥|RMB|CNY|元|人民币/u', $s) ? 'CNY' : (preg_match('/£|GBP/u', $s) ? 'GBP' : (preg_match('/€|EUR/u', $s) ? 'EUR' : (preg_match('/\$|USD/u', $s) ? 'USD' : '')));
        $num = function (string $v): float { $v = str_replace(' ', '', $v); if (preg_match('/^\d{1,3}(\.\d{3})+,\d{2}$/', $v)) $v = str_replace(['.', ','], ['', '.'], $v); elseif (preg_match('/^\d+,\d{1,2}$/', $v)) $v = str_replace(',', '.', $v); else $v = str_replace(',', '', $v); return (float) $v; };      // 1,250 = 1250 · 1.250,00 = 1250 · 12,50 = 12.5
        $N = '(\d{1,3}(?:,\d{3})+(?:\.\d{1,2})?|\d{1,3}(?:\.\d{3})+,\d{2}|\d+(?:[.,]\d{1,2})?)(?![\d,.]*\d)(?![,.] \d)';      // 04-12: "1,250 USD" was read as 1,25 → 125
        $best = null;
        if (preg_match_all('/(total|amount|grand total|sum|paid|payment|合计|总计|金额|实付)[^0-9£$€¥￥]{0,25}([£$€¥￥]|RMB|CNY|USD|GBP|EUR)?\s?' . $N . '/iu', $flat, $m, PREG_SET_ORDER))
            foreach ($m as $x) { $v = $num($x[3]); if ($x[2] === '' && ! preg_match('/[.,]\d/', $x[3]) && $v < 1000) continue;      /* owner 24-12: "in a few seconds (4)", "total 3 boxes" is not an amount */
                if ($v > 0 && (! $best || preg_match('/total|合计|总计/iu', $x[1]))) { $best = $v; $out['cur'] = $curOf($x[2] . ' ' . $x[0]) ?: $out['cur']; } }
        if (! $best && preg_match_all('/([£$€¥￥]|RMB|CNY|USD|GBP|EUR)\s?' . $N . '/u', $flat, $m, PREG_SET_ORDER)) { $vals = []; foreach ($m as $x) $vals[] = [$num($x[2]), $curOf($x[1])]; usort($vals, fn ($a, $b) => $b[0] <=> $a[0]); $best = $vals[0][0]; $out['cur'] = $vals[0][1]; }
        $out['amount'] = $best ? round($best, 2) : null; if (! $out['cur']) $out['cur'] = $curOf($flat);
        if (preg_match('/\b(20\d{2})[-\/.年](\d{1,2})[-\/.月](\d{1,2})/u', $flat, $d)) $out['date'] = sprintf('%04d-%02d-%02d', $d[1], $d[2], $d[3]);
        elseif (preg_match('/\b(\d{1,2})[-\/. ](\d{1,2}|[A-Za-z]{3,9})[-\/. ](20\d{2})\b/', $flat, $d)) { $mo = is_numeric($d[2]) ? (int) $d[2] : (int) date('n', strtotime('1 ' . $d[2] . ' 2000')); if ($mo >= 1 && $mo <= 12 && (int) $d[1] <= 31) $out['date'] = sprintf('%04d-%02d-%02d', $d[3], $mo, $d[1]); }
        if (preg_match_all('/\b(?:invoice|inv|pi|order|ref(?:erence)?|transaction|txn|no)\.?\s*(?:no\.?|number|#|id)?\s*[:#]?\s*([A-Z0-9][A-Z0-9\-\/]{4,24})/iu', $flat, $m)) $out['refs'] = array_values(array_unique(array_filter($m[1], fn ($x) => preg_match('/\d/', $x))));
        $out['refs'] = array_slice($out['refs'], 0, 5);
        return $out;
    }

    /** The seller named on a PI / invoice: "Seller: …", "Exporter …", or a line with Co., Ltd / Limited / 有限公司. */
    public static function sellerName(string $text): ?string
    {
        if (preg_match('/(?:seller|supplier|exporter|shipper|vendor|beneficiary|卖方|供应商)\s*[:：]\s*([^\n]{4,80})/iu', $text, $m)) return trim(preg_replace('/\s{2,}.*$/u', '', $m[1]));
        foreach (preg_split('/\R/u', $text) as $l) { $l = trim($l); if (preg_match('/^(.{3,70}(?:Co\.,?\s*Ltd\.?|Limited|LTD\.?|有限公司))/iu', $l, $m)) return trim($m[1]); }
        foreach (preg_split('/\R/u', $text) as $l) { $l = trim($l); if (mb_strlen($l) <= 70 && preg_match('/\b(Trading|Factory|Industrial|Manufactur\w*)\b/iu', $l) && ! preg_match('/\d{3,}/', $l)) return $l; }
        return null;
    }

    public static function row(object $r): array
    {
        return ['id' => (int) $r->id, 'name' => $r->name, 'ext' => $r->ext, 'size' => (int) $r->size_bytes, 'source' => $r->source, 'kind' => $r->kind, 'status' => $r->status, 'at' => $r->created_at,
            'facts' => array_diff_key(json_decode((string) $r->facts_json, true) ?: [], ['paper' => 1]), 'proposals' => json_decode((string) $r->proposals_json, true) ?: [], 'done' => json_decode((string) $r->done_json, true) ?: null,
            'read_by' => $r->read_by, 'ctx' => ! empty($r->ctx_entity) ? ['entity' => $r->ctx_entity, 'id' => (int) $r->ctx_id] : null, 'preview' => mb_substr((string) $r->text, 0, 600), 'document' => $r->fk_id_document ? (int) $r->fk_id_document : null];
    }

    public static function list(int $ent, string $status = 'NEW', ?array $ctx = null): array
    {
        $q = DB::table('mo_intake')->where('fk_id_ent', $ent)->orderByDesc('id')->limit(200);
        if ($c = self::ctx($ctx)) $q->where('ctx_entity', $c[0])->where('ctx_id', $c[1]);
        if ($status !== 'ALL') $q->where('status', $status);
        return ['items' => $q->get()->map(fn ($r) => self::row($r))->all(), 'counts' => DB::table('mo_intake')->where('fk_id_ent', $ent)->groupBy('status')->selectRaw('status, COUNT(*) n')->pluck('n', 'status')];
    }

    /** Do what was chosen. attach / keep make a Document (the file is served by the tool); open / form only mark it, the screen does the work. */
    /** What a proposal / decision is, for learning: open:<screen>, attach:<form>, vault, keep, skip. */
    public static function sig(array $p): string
    {
        $a = (string) ($p['action'] ?? ''); return $a === 'open' ? 'open:' . ($p['screen'] ?? '') : ($a === 'attach' ? 'attach:' . ($p['entity'] ?? '') : $a);
    }

    public static function decide(int $ent, int $id, array $in, object $u, bool $auto = false): array
    {
        return DB::transaction(function () use ($ent, $id, $in, $u, $auto) {      // audit 24-12: the paper is held – two people placing it make one document
            DB::table('mo_intake')->where('id', $id)->where('fk_id_ent', $ent)->lockForUpdate()->first(['id']);
            return self::place($ent, $id, $in, $u, $auto);
        });
    }

    private static function place(int $ent, int $id, array $in, object $u, bool $auto): array
    {
        if (! $auto) Confidence::byHand($ent, 'file', 'intake:' . $id, (int) $u->id);      // THE BIG PLAN 3.1: a person placed it
        $r = DB::table('mo_intake')->where('id', $id)->where('fk_id_ent', $ent)->first() ?? throw new \InvalidArgumentException('Not found.');
        $act = (string) ($in['action'] ?? ''); if (! $auto && $r->kind && in_array($act, ['open', 'attach', 'vault', 'keep'], true)) Learn::note($ent, 'intake', (string) $r->kind, self::sig($in));
        if ($act === 'skip') { DB::table('mo_intake')->where('id', $id)->update(['status' => 'SKIPPED', 'done_json' => json_encode(['action' => 'skip', 'by' => $u->id, 'at' => now()->toDateTimeString()]), 'updated_at' => now()]); return ['message' => 'Set aside.']; }
        if ($act === 'open') { DB::table('mo_intake')->where('id', $id)->update(['status' => 'DONE', 'done_json' => json_encode(['action' => 'open', 'screen' => (string) ($in['screen'] ?? ''), 'by' => $u->id, 'at' => now()->toDateTimeString()]), 'updated_at' => now()]); return ['message' => 'Handed to the screen.']; }
        $packed = null; if ($act === 'packaging') {      // the packing list's carton figures into the products, then the file is kept
            $pp = collect(json_decode((string) $r->proposals_json, true) ?: [])->firstWhere('action', 'packaging'); if (! $pp) throw new \InvalidArgumentException('Nothing to put in.');
            $packed = Packaging::apply($ent, $pp['rows'], $u); $act = 'keep'; }
        $vault = $act === 'vault'; if ($vault) $act = 'attach';      // the vault = attached to the product + its place in the vault
        if (! in_array($act, ['attach', 'keep'], true)) throw new \InvalidArgumentException('Choose what to do with it.');
        $entity = $act === 'keep' ? 'company' : (string) ($in['entity'] ?? ''); $eid = $act === 'keep' ? $ent : (int) ($in['entity_id'] ?? 0);
        if ($act === 'attach') { abort_unless(Registry::exists($entity) && $eid > 0, 422, 'Choose the record.'); Perm::need($u, "form:$entity:EDIT");
            $t = Registry::table($entity); abort_unless($t && DB::table($t)->where('id', $eid)->exists(), 422, 'That record does not exist.'); }
        $doc = $r->fk_id_document;
        if (! $doc) {
            $facts = json_decode((string) $r->facts_json, true) ?: []; $cat = (string) ($in['category'] ?? '') ?: (string) ($facts['kind'] ?? $r->kind ?? 'Other');
            $doc = (int) DB::table('sys_documents')->insertGetId(RecordService::fillNotNull('sys_documents', ['fk_id_ent' => $ent, 'doc_no' => 'TMP-' . bin2hex(random_bytes(6)), 'fk_id_doc_type' => self::docType($ent, $cat),
                'title' => mb_substr($cat . ' – ' . $r->name, 0, 200), 'drive_url' => mb_substr(url('/api/intake/' . $id . '/file'), 0, 500), 'stored_name' => $r->path, 'orig_name' => $r->name, 'mime' => $r->mime, 'size_bytes' => (int) $r->size_bytes,
                'sha256' => $r->sha256, 'ref_no' => isset($facts['refs'][0]) ? mb_substr((string) $facts['refs'][0], 0, 80) : null, 'd_doc' => $facts['date'] ?? null, 'amount' => $facts['amount'] ?? null,
                'version' => 1, 'status' => 'ACTIVE', 'uploaded_by' => $u->id, 'created_at' => now(), 'notes' => 'From Import anything (' . strtolower((string) $r->source) . ')' . DocDesk::extraText($facts)]));
            DB::table('sys_documents')->where('id', $doc)->update(['doc_no' => mb_substr(Numbering::next('DOC', $ent), 0, 30)]);
            self::searchable((int) $doc, $r);      // owner 27-11: what a document says is found by the search too
        }
        if (! DB::table('sys_document_links')->where(['fk_id_document' => $doc, 'entity' => $entity, 'entity_id' => $eid])->exists()) DB::table('sys_document_links')->insert(['fk_id_document' => $doc, 'entity' => mb_substr($entity, 0, 60), 'entity_id' => $eid]);
        DB::table('mo_intake')->where('id', $id)->update(['status' => 'DONE', 'fk_id_document' => $doc, 'done_json' => json_encode(['action' => $act, 'entity' => $entity, 'entity_id' => $eid, 'by' => $u->id, 'at' => now()->toDateTimeString()]), 'updated_at' => now()]);
        Audit::log('sys_documents', $doc, 'UPDATE', ['linked' => [null, "$entity #$eid"], 'from' => [null, 'intake #' . $id]], 'Import anything', $ent);
        if ($vault) { abort_unless(Registry::table($entity) === 't_product_vendors', 422, 'The vault is a product\'s.'); ProductVault::put($ent, $eid, (int) $doc, (string) ($in['kind'] ?? ProductVault::guess((string) $r->name, (string) $r->ext)), ! empty($in['marketplace']) ? (int) $in['marketplace'] : null, $u);
            DB::table('mo_intake')->where('id', $id)->update(['done_json' => json_encode(['action' => 'vault', 'entity' => $entity, 'entity_id' => $eid, 'kind' => $in['kind'] ?? null, 'by' => $u->id, 'at' => now()->toDateTimeString()])]); }
        if ($entity === 't_src_po' || $entity === RecordService::formOfTable('t_src_po')) EventBus::fire('DOC_ADDED', 't_src_po', $eid, ['via' => 'import anything', 'document' => $doc], $ent);
        if ($packed) return ['message' => $packed['message'] . ' The list is kept in Documents.', 'document' => $doc, 'updated' => $packed['updated']];
        $undo = ! $vault && ! $packed ? Undo::offer('attach', ($act === 'keep' ? 'Kept in Documents: ' : 'Put on ' . (RecordService::refText($entity, $eid) ?? $entity) . ': ') . $r->name, ['doc' => (int) $doc, 'entity' => $entity, 'entity_id' => $eid, 'intake' => $id], $u) : null;      // THE BIG PLAN 1.6
        if ($undo) return ['message' => $act === 'keep' ? 'Kept in Documents.' : 'Put on the record – it shows in its Documents.', 'document' => $doc, 'undo' => $undo];
        return ['message' => $vault ? 'Put in the product\'s vault.' : ($act === 'keep' ? 'Kept in Documents.' : 'Put on the record – it shows in its Documents.'), 'document' => $doc];
    }

    /** The document in "search everything" with its own words (the text read from it, its file name and kind), so a word inside a PDF finds it. */
    public static function searchable(int $doc, object $r): void
    {
        try { $form = RecordService::formOfTable('sys_documents'); if ($form) SearchIndex::put($form, 'sys_documents', $doc, (int) $r->fk_id_ent);
            $words = trim(preg_replace('/\s+/u', ' ', mb_substr((string) $r->text, 0, 3500))); if ($words === '') return;
            $row = DB::table('sys_search_index')->where('entity', 'sys_documents')->where('entity_id', $doc)->first(['id', 'title', 'search_text']);
            if (! $row) DB::table('sys_search_index')->insert(['fk_id_ent' => (int) $r->fk_id_ent, 'entity' => 'sys_documents', 'entity_id' => $doc, 'department' => $form ?: 'document', 'title' => mb_substr((string) DB::table('sys_documents')->where('id', $doc)->value('title'), 0, 255),
                'subtitle' => 'Document', 'search_text' => mb_substr($r->name . ' ' . $words, 0, 4000), 'squash' => SearchIndex::squash($r->name . ' ' . $words), 'url' => '#/rec/' . ($form ?: 'document') . '/' . $doc, 'updated_at' => now()]);
            else DB::table('sys_search_index')->where('id', $row->id)->update(['search_text' => mb_substr($row->search_text . ' ' . $r->name . ' ' . $words, 0, 4000), 'squash' => SearchIndex::squash($row->title . ' ' . $row->search_text . ' ' . $r->name . ' ' . $words)]);
        } catch (\Throwable $e) { report($e); }
    }

    private static function docType(int $ent, string $name): int
    {
        $id = DB::table('cat_doc_types')->whereRaw('LOWER(doc_type_name) = ?', [mb_strtolower($name)])->where(fn ($q) => $q->where('fk_id_ent', $ent)->orWhere('fk_id_ent', 0))->value('id');
        return (int) ($id ?: DB::table('cat_doc_types')->insertGetId(RecordService::fillNotNull('cat_doc_types', ['fk_id_ent' => 0, 'doc_type_name' => mb_substr($name, 0, 60), 'f_active' => 1, 'iso_doc_type' => strtoupper(substr(md5(mb_strtolower($name)), 0, 6))]))      /* 04-12 (THE BIG PLAN 2.4): its own code – with an empty one only ONE new kind could ever be made (unique company + code) */);
    }

    /** A link never reaches inside the server – asked again at every turn the link takes (audit 24-12). */
    private static function outsideOnly(string $link): void
    {
        $host = strtolower(trim((string) parse_url($link, PHP_URL_HOST), '[]')); $ip = filter_var($host, FILTER_VALIDATE_IP) ? $host : (string) gethostbyname($host);
        if ($host === '' || $host === 'localhost' || (filter_var($ip, FILTER_VALIDATE_IP) && ! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE))) throw new \InvalidArgumentException('That link points inside the server – not allowed.');
    }

    /**
     * A link: a Google Drive file (shared "anyone with the link") is fetched; a Drive folder is walked with the Google Drive connection
     * (every file comes in, sub-folders too, up to 60 files); any other https link to a file is fetched. The link itself is kept with each file.
     */
    public static function fromLink(int $ent, object $u, string $link): array
    {
        $link = trim($link); if (! preg_match('~^https://~i', $link)) throw new \InvalidArgumentException('Paste a link that starts with https://');
        self::outsideOnly($link);
        if (preg_match('~drive\.google\.com/(?:drive/(?:u/\d+/)?folders/|open\?id=)([A-Za-z0-9_-]{15,})~', $link, $m) && str_contains($link, 'folders')) {
            $c = Connect\DriveFolders::connection() ?? throw new \InvalidArgumentException('A Drive folder is read with the Google Drive connection (Data & Reports › API connections). Until then, open the folder and drop its files here.');
            $ad = Connect\Connections::adapter($c); $out = []; $todo = [[$m[1], '']]; $seen = 0;
            while ($todo && $seen < 60) { [$fid, $prefix] = array_shift($todo);
                foreach ($ad->files($fid) as $f) { if ($seen >= 60) break;
                    if (($f['mimeType'] ?? '') === 'application/vnd.google-apps.folder') { $todo[] = [$f['id'], $prefix . $f['name'] . ' / ']; continue; }
                    try { [$p, $nm] = $ad->download($f); $out[] = self::take($ent, $u, (string) file_get_contents($p), $prefix . $nm, 'DRIVE', 'https://drive.google.com/file/d/' . $f['id'] . '/view'); @unlink($p); $seen++; }
                    catch (\Throwable $e) { $out[] = ['error' => ($f['name'] ?? 'file') . ': ' . $e->getMessage()]; } } }
            return $out;
        }
        $get = $link; $name = basename((string) parse_url($link, PHP_URL_PATH)) ?: 'linked file';
        if (preg_match('~drive\.google\.com/(?:file/d/|open\?id=|uc\?(?:.*&)?id=)([A-Za-z0-9_-]{15,})~', $link, $m)) $get = 'https://drive.google.com/uc?export=download&id=' . $m[1];
        elseif (preg_match('~docs\.google\.com/spreadsheets/d/([A-Za-z0-9_-]{15,})~', $link, $m)) { $get = 'https://docs.google.com/spreadsheets/d/' . $m[1] . '/export?format=xlsx'; $name = 'Google sheet.xlsx'; }
        $resp = Http::timeout(60)->withOptions(['allow_redirects' => ['max' => 5, 'protocols' => ['https'], 'on_redirect' => fn ($q, $a, $to) => self::outsideOnly((string) $to)]])->get($get);
        if ($resp->failed()) throw new \InvalidArgumentException('The link could not be fetched (' . $resp->status() . '). Is it shared as "anyone with the link"?');
        $body = $resp->body(); $ct = (string) $resp->header('Content-Type');
        if (str_contains($ct, 'text/html') && preg_match('/<title>/i', substr($body, 0, 3000))) throw new \InvalidArgumentException('The link opened a web page, not a file – in Drive choose Share › "Anyone with the link", or download the file and drop it here.');
        if (preg_match('/filename\*?=(?:UTF-8\'\')?"?([^";]+)/i', (string) $resp->header('Content-Disposition'), $fm)) $name = rawurldecode($fm[1]);
        return [self::take($ent, $u, $body, $name, 'LINK', $link)];
    }
}

<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * The document desk (owner 11-12 12:50 – "like Apron"): a paper that came in (phone agent, upload, paste) opens on ONE screen –
 * the paper on the left, a form already filled from it on the right (each box says where it was read and how sure), the goods lines
 * as a table matched to our products, checks (lines add up, PO total, same invoice twice), and "Where does it go?".
 * What the person corrects is remembered per supplier (the words in front of the value), so the next paper of that supplier comes filled right.
 */
class DocDesk
{
    /** The boxes of the form, with the words a paper puts in front of each value (English, Chinese). */
    public const FIELDS = [
        'invoice_no' => ['Invoice / PI number', '(?:commercial\s+)?invoice\s*(?:no\.?|number|#)|inv\.?\s*no\.?|p\.?\s?i\.?\s*(?:no\.?|number)|proforma\s*(?:invoice\s*)?(?:no\.?|number)|document\s*no\.?|发票号(?:码)?|编号|单号'],
        'date' => ['Date', '(?:invoice\s+|issue\s+|pi\s+)?date|日期|开票日期'],
        'due_date' => ['Due date', 'due\s*date|payment\s*due|pay\s*before|到期日'],
        'seller' => ['Seller / supplier', 'seller|supplier|exporter|shipper|vendor|from|卖方|供应商|出口商'],
        'buyer' => ['Buyer', 'buyer|bill\s*to|sold\s*to|consignee|importer|to|买方|收货人'],
        'currency' => ['Currency', 'currency|币种'],
        'total' => ['Total', 'grand\s*total|total\s*amount|amount\s*due|total\s*\(?[a-z]{3}\)?|total|合计|总计|总金额'],
        'deposit' => ['Deposit', 'deposit|advance|down\s*payment|定金|预付'],
        'balance' => ['Balance', 'balance(?:\s*due)?|尾款|余款'],
        'terms' => ['Payment terms', 'payment\s*terms?|terms\s*of\s*payment|付款方式'],
        'beneficiary' => ['Beneficiary (account name)', 'beneficiary(?:\s*name)?|account\s*name|收款人|户名'],
        'bank_name' => ['Bank', 'bank\s*name|beneficiary\s*bank|开户行|银行名称'],
        'account_no' => ['Account number', 'account\s*(?:no\.?|number)|a/c\s*no\.?|账号|帐号'],
        'swift' => ['SWIFT / BIC', 'swift(?:\s*/\s*bic)?(?:\s*code)?|bic'],
        'iban' => ['IBAN', 'iban'],
    ];

    /** A bank account letter (only bank details, no goods and no amount to pay). */
    public static function bankOnly(string $text): bool
    {
        $t = mb_strtolower($text);
        $bank = preg_match('/\bswift|\biban\b|account\s*(no|number)|收款账户|开户行/u', $t) && preg_match('/account\s*name|beneficiary|收款人|户名/u', $t);
        $goods = preg_match('/\b(qty|quantity|unit\s*price|pcs|ctns?|amount\s*due|grand\s*total|total\s*amount|total)\b|数量|单价|合计/u', $t);
        return (bool) $bank && ! $goods;
    }

    /** The whole desk of one paper. */
    public static function open(int $ent, int $id): array
    {
        $r = DB::table('mo_intake')->where('id', $id)->where('fk_id_ent', $ent)->first() ?? abort(404, 'Not found.');
        $text = (string) $r->text; $facts = json_decode((string) $r->facts_json, true) ?: [];
        if ($r->status === 'NEW' && empty($facts['desk']) && ($facts['reader'] ?? 0) < PaperRead::VERSION) { Intake::analyse($id); $r = DB::table('mo_intake')->where('id', $id)->first(); $facts = json_decode((string) $r->facts_json, true) ?: []; }
        $saved = $facts['desk'] ?? null;      // what a person already checked here
        $whole = $text; $text = PaperRead::part($text, $facts['paper'] ?? null);      // an "Instructions" or template sheet is not this paper
        $sup = self::supplier($ent, $text, $facts);
        $fields = $saved['fields'] ?? self::fields($ent, $text, $sup, $facts);
        $paper = $facts['paper'] ?? null; $lines = $saved['lines'] ?? ($paper ? self::paperLines($ent, $paper, (int) ($sup->id ?? 0)) : self::lines($ent, $text));      /* owner 24-12: the paper as it was really read */
        $kind = $saved['kind'] ?? (self::bankOnly($text) && ! $paper ? 'Bank account details' : ($facts['kind'] ?? $r->kind ?? 'Other'));
        $po = self::fromRecord($ent, $r) ?? self::po($ent, $facts);
        $opts = self::opts($ent, $sup, $fields, $text);
        $picks = ($saved['picks'] ?? []) + ['po' => $po['id'] ?? null, 'currency' => $opts['currency'], 'bank' => $opts['bank']] + ($opts['buyer'] ? ['co' => $opts['buyer']] : []);
        if (! empty($saved['picks']['po']) && (! $po || $po['id'] !== (int) $saved['picks']['po']) && ($pp = DB::table('t_src_po')->where('fk_id_ent', $ent)->where('id', (int) $saved['picks']['po'])->first(['id', 'po_number', 'po_code', 'po_total'])))
            $po = ['id' => (int) $pp->id, 'no' => $pp->po_number ?: $pp->po_code, 'total' => (float) $pp->po_total, 'why' => 'chosen on the desk'];
        $ids = array_filter(array_column($lines, 'product')); $sk = $ids ? DB::table('t_product_vendors')->whereIn('id', $ids)->pluck('SKU_VENDOR', 'id')->all() : [];
        foreach ($lines as &$ln) $ln['sku'] = $ln['product'] ? ($sk[$ln['product']] ?? null) : null; unset($ln);
        return ['id' => (int) $r->id, 'name' => $r->name, 'ext' => $r->ext, 'mime' => $r->mime, 'status' => $r->status, 'source' => $r->source, 'at' => (string) $r->created_at,
            'file' => '/api/intake/' . $r->id . '/file', 'text' => mb_substr($whole, 0, 60000), 'read_by' => $r->read_by, 'kind' => $kind, 'kinds' => array_values(array_unique(array_merge(SupplierUploads::kinds(), ['Bank account details', 'Payment receipt', 'Freight invoice', 'Product information']))),
            'supplier' => $sup ? ['id' => (int) $sup->id, 'name' => $sup->supplier_name, 'why' => $sup->why] : null, 'po' => $po,
            'grid' => in_array($r->ext, ['xlsx', 'xls', 'csv'], true) && $r->path ? ['sheet' => $paper['sheet'] ?? null, 'at' => $paper['at'] ?? [], 'head' => $paper['head'] ?? null] : null,
            'fields' => $fields, 'labels' => array_map(fn ($f) => $f[0], self::FIELDS), 'lines' => $lines, 'checks' => array_merge(self::checks($ent, $fields, $lines, $po, $sup, (int) $r->id), $paper ? self::paperChecks($paper + ['far' => $po ? null : ($facts['far'] ?? null)], $fields) : []),
            'targets' => self::targets($ent, $r, $kind, $sup, $fields, $po), 'checked' => (bool) $saved, 'done' => json_decode((string) $r->done_json, true),
            'extra' => $saved['extra'] ?? [], 'extra_names' => self::extraNames($ent), 'opts' => $opts, 'picks' => $picks, 'contact' => self::contact($text),
            'suppliers' => DB::table('t_src_suppliers')->where(fn ($q) => $q->where('fk_id_ent', $ent)->orWhereNull('fk_id_ent')->orWhere('fk_id_ent', 0))->where('f_active', 1)->orderBy('supplier_name')->limit(3000)->get(['id', 'supplier_name as name'])->all()];
    }

    /** The supplier of the paper: the one the inbox found, else the beneficiary / seller name close to one of ours. */
    public static function supplier(int $ent, string $text, array $facts): ?object
    {
        $all = DB::table('t_src_suppliers')->where(fn ($q) => $q->where('fk_id_ent', $ent)->orWhereNull('fk_id_ent')->orWhere('fk_id_ent', 0))->where('f_active', 1)->get(['id', 'supplier_name']);
        if (! empty($facts['supplier'])) foreach ($all as $s) if ($s->supplier_name === $facts['supplier']) { $s->why = 'its name is on the paper'; return $s; }
        $names = array_filter([self::value($text, self::FIELDS['beneficiary'][1]), self::value($text, self::FIELDS['seller'][1]), Intake::sellerName($text)]);
        $words = fn (string $s) => array_values(array_filter(preg_split('/[^A-Z0-9]+/u', mb_strtoupper($s)), fn ($w) => mb_strlen($w) >= 3 && ! in_array($w, ['LTD', 'LIMITED', 'CO', 'COMPANY', 'TRADING', 'THE', 'AND', 'INC', 'INTERNATIONAL', 'SHENZHEN', 'YIWU', 'GUANGZHOU', 'NINGBO', 'CHINA'], true)));
        foreach ($names as $n) { $nw = $words($n); if (! $nw) continue; $best = null; $bs = 0;
            foreach ($all as $s) { $sw = $words((string) $s->supplier_name); if (! $sw) continue; $hit = count(array_intersect($sw, $nw)); $sc = $hit / max(count($sw), 1);
                if ($hit >= 1 && $sc >= 0.6 && $sc > $bs) { $bs = $sc; $best = $s; } }
            if ($best) { $best->why = 'the name “' . mb_substr($n, 0, 60) . '” on the paper is close to it'; return $best; } }
        return null;
    }

    /** The value after a label – at the start of a line, or followed by ":" (never a word inside a sentence); on the next line when the label stands alone. */
    public static function value(string $text, string $labelRe, bool $withLine = false)
    {
        $lines = preg_split('/\R/u', $text);
        foreach ($lines as $i => $l) {
            if (! preg_match('~^\s*(?:' . $labelRe . ')(?![a-z])\s*[:：#.\-]?\s*(.*)$~iu', $l, $m) && ! preg_match('~(?:^|[\s|(])(?:' . $labelRe . ')\s*[:：]\s*(.*)$~iu', $l, $m)) continue;
            $v = trim(preg_replace('/\s{3,}.*$/u', '', trim($m[1])), " \t:：-|");
            if ($v === '' && isset($lines[$i + 1])) { $v = trim($lines[$i + 1]); $l = $lines[$i + 1]; }
            if ($v === '' || mb_strlen($v) > 120) continue;
            return $withLine ? [$v, trim($l)] : $v;
        }
        return $withLine ? [null, null] : null;
    }

    /** Every box: value, where it was read, how sure. A label learnt for this supplier is tried first. */
    public static function fields(int $ent, string $text, ?object $sup, array $facts): array
    {
        $out = [];
        foreach (self::FIELDS as $k => [$label, $re]) {
            $v = null; $from = null; $level = 'NONE'; $why = null;
            if ($sup && ($l = Learn::suggest($ent, 'desk', $sup->id . ':' . $k, 1))) { [$v, $from] = self::value($text, preg_quote($l[0]['value'], '~'), true); if ($v !== null) { $level = 'SURE'; $why = 'read where you showed it before for this supplier'; } }
            if ($v === null) { [$v, $from] = self::value($text, $re, true); if ($v !== null) { $level = 'LIKELY'; $why = 'read after “' . mb_substr(trim(preg_replace('/\s+/u', ' ', (string) $from)), 0, 40) . '”'; } }
            $out[$k] = ['value' => $v, 'from' => $from ? mb_substr($from, 0, 160) : null, 'level' => $level, 'why' => $why];
        }
        $money = Intake::money($text);      // the amounts, the date and the currency as the inbox reads them (stricter)
        foreach (['total' => 'amount', 'date' => 'date', 'currency' => 'cur'] as $k => $mk) if ($money[$mk] && ($out[$k]['value'] === null || ($k === 'total' && self::num((string) $out[$k]['value']) === null)))
            $out[$k] = ['value' => (string) $money[$mk], 'from' => null, 'level' => 'LIKELY', 'why' => 'read from the amounts on the paper'];
        foreach (['total', 'deposit', 'balance'] as $k) if ($out[$k]['value'] !== null) { $n = self::num((string) $out[$k]['value']); $out[$k]['value'] = $n !== null ? (string) $n : null; if ($n === null) $out[$k]['level'] = 'NONE'; }
        if ($out['date']['value'] && ($d = self::date((string) $out['date']['value']))) $out['date']['value'] = $d; elseif ($out['date']['value']) $out['date']['level'] = 'GUESS';
        if ($out['due_date']['value'] && ($d = self::date((string) $out['due_date']['value']))) $out['due_date']['value'] = $d;
        if ($out['currency']['value']) { $c = mb_strtoupper((string) $out['currency']['value']); $out['currency']['value'] = preg_match('/RMB|CNY|¥|元/u', $c) ? 'CNY' : (preg_match('/USD|\$/u', $c) ? 'USD' : (preg_match('/GBP|£/u', $c) ? 'GBP' : (preg_match('/EUR|€/u', $c) ? 'EUR' : mb_substr($c, 0, 3)))); }
        if (! $out['currency']['value'] && ($money['cur'] ?? '')) $out['currency'] = ['value' => $money['cur'], 'from' => null, 'level' => 'GUESS', 'why' => 'the currency sign on the paper'];
        foreach (['swift', 'iban', 'account_no'] as $k) if ($out[$k]['value']) $out[$k]['value'] = preg_replace('/[^A-Z0-9]/', '', mb_strtoupper(preg_replace('/\(.*$/u', '', (string) $out[$k]['value'])));
        if ($out['swift']['value'] && ! preg_match('/^[A-Z]{6}[A-Z0-9]{2}([A-Z0-9]{3})?$/', $out['swift']['value'])) $out['swift']['level'] = 'GUESS';
        if ($out['swift']['level'] === 'GUESS') $out['swift'] = ['value' => null, 'from' => null, 'level' => 'NONE', 'why' => null];      // right or empty (owner 24-12)
        foreach (['beneficiary', 'bank_name', 'buyer'] as $k) if ($out[$k]['value'] !== null && preg_match('/^(information|details|name|\(bill to\))\b/iu', (string) $out[$k]['value'])) $out[$k] = ['value' => null, 'from' => null, 'level' => 'NONE', 'why' => null];
        if (! empty($facts['paper'])) $out = self::paperFields($facts['paper'], $out, $text);
        if ($sup) $out['seller'] = ['value' => $sup->supplier_name, 'from' => $out['seller']['from'] ?? null, 'level' => 'SURE', 'why' => $sup->why];
        return $out;
    }

    public static function num(string $v): ?float
    {
        if (! preg_match('/-?\d[\d,. ]*/', $v, $m)) return null; $x = rtrim(str_replace(' ', '', $m[0]), '.,');
        if (preg_match('/^\d{1,3}(\.\d{3})+,\d{1,2}$/', $x)) $x = str_replace(['.', ','], ['', '.'], $x); elseif (preg_match('/^\d+,\d{1,2}$/', $x)) $x = str_replace(',', '.', $x); else $x = str_replace(',', '', $x);
        return is_numeric($x) ? round((float) $x, 2) : null;
    }

    public static function date(string $v): ?string
    {
        $v = preg_replace(['/(\d)\s*(?:st|nd|rd|th)\b/iu', '/\s*[,，.\/]+\s*(?=[A-Za-z]{3})|(?<=[A-Za-z]{3})\s*[,，.\/]+\s*/u'], ['$1', ' '], $v);      // "5th ,June.2026", "Jan/5th/2026"
        if (preg_match('/(20\d{2})[-\/.年](\d{1,2})[-\/.月](\d{1,2})/u', $v, $d)) return sprintf('%04d-%02d-%02d', $d[1], $d[2], $d[3]);
        if (preg_match('/(\d{1,2})[-\/. ](\d{1,2}|[A-Za-z]{3,9})[-\/., ]+(20\d{2})/', $v, $d)) { $mo = is_numeric($d[2]) ? (int) $d[2] : (int) date('n', strtotime('1 ' . substr($d[2], 0, 3) . ' 2000') ?: 0); if ($mo > 12 && (int) $d[1] <= 12) [$mo, $d[1]] = [(int) $d[1], $mo]; if ($mo >= 1 && $mo <= 12 && (int) $d[1] <= 31) return sprintf('%04d-%02d-%02d', $d[3], $mo, $d[1]); }
        if (preg_match('/([A-Za-z]{3,9})\.?\s+(\d{1,2})[\s,.\/]+(20\d{2})/', $v, $d) && ($t = strtotime($d[2] . ' ' . substr($d[1], 0, 3) . ' ' . $d[3]))) return date('Y-m-d', $t);
        return null;
    }

    /** The goods lines: a line whose quantity × price = amount. Each is matched to our product by its SKU, else by its words. */
    public static function lines(int $ent, string $text): array
    {
        $out = [];
        foreach (preg_split('/\R/u', $text) as $l) {
            if (! preg_match_all('/(?<![\w.])\d{1,3}(?:,\d{3})+(?:\.\d+)?|(?<![\w.])\d+(?:\.\d+)?(?![\w])/u', $l, $m, PREG_OFFSET_CAPTURE)) continue;
            $nums = array_map(fn ($x) => [(float) str_replace(',', '', $x[0]), $x[1]], $m[0]); $n = count($nums); if ($n < 3) continue; $hit = null;
            for ($a = $n - 1; $a >= 2 && ! $hit; $a--) for ($p = $a - 1; $p >= 1 && ! $hit; $p--) for ($q = $p - 1; $q >= 0 && ! $hit; $q--) {
                [$qv, $pv, $av] = [$nums[$q][0], $nums[$p][0], $nums[$a][0]];
                if ($qv > 0 && $pv > 0 && $av > 0 && abs($qv * $pv - $av) <= max(0.02, $av * 0.005)) $hit = [$q, $p, $a];
            }
            if (! $hit) continue;
            $desc = trim(preg_replace('/^\s*\d{1,3}[.)]?\s+/u', '', substr($l, 0, $nums[$hit[0]][1])), " \t|-:");
            if ($desc === '' || preg_match('/^(total|subtotal|合计|总计)/iu', $desc)) continue;
            [$pid, $how, $sure] = self::productFor($ent, $l, $desc);
            $out[] = ['desc' => mb_substr($desc, 0, 160), 'qty' => $nums[$hit[0]][0], 'rate' => $nums[$hit[1]][0], 'amount' => $nums[$hit[2]][0], 'product' => $pid, 'how' => $how, 'sure' => $sure, 'from' => mb_substr(trim($l), 0, 200)];
            if (count($out) >= 200) break;
        }
        return $out;
    }

    /** Colours as one word each, and how many pieces are in one pack – the two things that make a wrong product look right. */
    private static function traits(string $t): array
    {
        $t = ' ' . mb_strtolower($t) . ' '; $c = [];
        foreach (['white' => 'white|wht', 'black' => 'black|blk', 'grey' => 'gr[ea]y|gry', 'blue' => 'blue|blu', 'red' => 'red', 'green' => 'green|grn', 'pink' => 'pink', 'purple' => 'purple', 'yellow' => 'yellow', 'brown' => 'brown', 'gold' => 'gold', 'silver' => 'silver', 'orange' => 'orange', 'beige' => 'beige', 'clear' => 'clear|transparent'] as $k => $re) if (preg_match('/(?<![a-z])(?:' . $re . ')(?![a-z])/u', $t)) $c[] = $k;
        $p = preg_match('/pack\s*(?:of\s*)?(\d{1,3})\b|\b(\d{1,3})\s*[- ]?\s*packs?\b|\bset\s*of\s*(\d{1,3})\b|\bp(\d{1,2})\b/u', $t, $m) ? (int) (array_values(array_filter(array_slice($m, 1), fn ($x) => $x !== ''))[0] ?? 0) : null;
        return [$c, $p ?: null];
    }

    /**
     * Our product of a line – right or empty (owner 24-12): its SKU or its ASIN (our listings) on the line, or what a person chose for this supplier's same line before.
     * Words alone count only when ALL words of one single product are there with the same colour and pack; otherwise nothing is filled and up to three are offered.
     * [product, why, sure, offers]
     */
    private static function productFor(int $ent, string $line, string $desc, int $sup = 0, bool $offer = false): array
    {
        static $all = [], $asin = []; $tag = $ent . '|' . DB::table('t_product_vendors')->where('fk_id_ent', $ent)->max('id');
        $all[$tag] ??= DB::table('t_product_vendors')->where('fk_id_ent', $ent)->where('f_active', 1)->whereRaw('CHAR_LENGTH(SKU_VENDOR) >= 4')->limit(20000)->get(['id', 'SKU_VENDOR', 'product_name_vendor'])->map(function ($s) {
            $s->u = mb_strtoupper(trim((string) $s->SKU_VENDOR)); $s->w = array_values(array_unique(array_filter(preg_split('/[^a-z]+/', mb_strtolower((string) $s->product_name_vendor)), fn ($x) => strlen($x) >= 4 && ! in_array($x, ['pack', 'with', 'packs'], true)))); return $s; })->all();
        $U = mb_strtoupper($line); $hit = null;
        foreach ($all[$tag] as $s) if (str_contains($U, $s->u) && (! str_contains($s->u, ' ') || strlen($s->u) >= 9) && preg_match('/\d/', $s->u) + (strlen($s->u) >= 6 ? 1 : 0) > 0 && preg_match('~(?<![A-Z0-9-])' . preg_quote($s->u, '~') . '(?![A-Z0-9-])~u', $U) && (! $hit || strlen($s->u) > strlen($hit->u))) $hit = $s;
        if ($hit) return [(int) $hit->id, 'its SKU ' . $hit->SKU_VENDOR . ' is on the line', true, []];
        if (preg_match_all('/\bB0[A-Z0-9]{8}\b/', $U, $m)) foreach (array_unique($m[0]) as $a) { $k = $ent . '|' . $a; if (! array_key_exists($k, $asin)) $asin[$k] = SkuResolver::find($ent, 0, $a); if ($asin[$k]) return [$asin[$k][0], 'its ASIN ' . $a . ' is on our listing', true, []]; }
        if ($sup && ($l = Learn::suggest($ent, 'deskline', $sup . ':' . md5(mb_strtolower(trim($desc))), 1)) && DB::table('t_product_vendors')->where('id', (int) $l[0]['value'])->where('fk_id_ent', $ent)->where('f_active', 1)->exists()) return [(int) $l[0]['value'], 'you chose it for this line of this supplier before', true, []];
        $w = array_values(array_unique(array_filter(preg_split('/[^a-z]+/', mb_strtolower($desc)), fn ($x) => strlen($x) >= 4))); if (count($w) < 2) return [null, null, false, []];
        [$col, $pack] = self::traits($desc); $full = []; $near = [];
        foreach ($all[$tag] as $s) { $h = count(array_intersect($s->w, $w)); if ($h < 2) continue; [$c2, $p2] = self::traits($s->product_name_vendor . ' ' . str_replace(['-', '_'], ' ', $s->SKU_VENDOR));
            if (($col && $c2 && array_diff($col, $c2)) || ($pack && $p2 && $pack !== $p2)) continue;      // another colour or another pack is another product
            if ($h === count($s->w) && $pack === $p2 && $col == $c2) $full[] = $s; $near[] = [$h * 10 + ($pack && $pack === $p2 ? 6 : 0) + ($col && $col == $c2 ? 6 : 0) - count($s->w), $s]; }
        if (count($full) === 1) return [(int) $full[0]->id, 'all words of its name are on the line – check', false, []];
        if (! $offer) return [null, null, false, []]; usort($near, fn ($a, $b) => $b[0] <=> $a[0]);
        return [null, null, false, array_map(fn ($x) => ['id' => (int) $x[1]->id, 'sku' => $x[1]->SKU_VENDOR, 'name' => mb_substr((string) $x[1]->product_name_vendor, 0, 90)], array_slice($near, 0, 3))];
    }

    /** An Excel / CSV shown beside the form: its visible sheets as plain rows (the first 400 of each). */
    public static function grid(int $ent, int $id): array
    {
        $r = DB::table('mo_intake')->where('id', $id)->where('fk_id_ent', $ent)->first(); abort_unless($r && $r->path && in_array($r->ext, ['xlsx', 'xls', 'csv'], true) && \Illuminate\Support\Facades\Storage::disk('local')->exists($r->path), 404, 'No table to show.');
        $cut = fn ($v) => is_string($v) ? mb_substr($v, 0, 400) : (is_float($v) ? round($v, 4) : $v);
        return ['sheets' => array_map(fn ($s) => ['name' => $s[0], 'count' => count($s[1]), 'rows' => array_map(fn ($x) => array_map($cut, $x), array_slice($s[1], 0, 400))], PaperRead::sheets(\Illuminate\Support\Facades\Storage::disk('local')->path($r->path)))];
    }

    /** The lines the paper reader found, each with our product. */
    private static function paperLines(int $ent, array $p, int $sup = 0): array
    {
        return array_map(function ($l) use ($ent, $sup) { $txt = trim(($l['code'] ?? '') . ' ' . $l['desc'] . ' ' . ($l['colour'] ?? '')); $d = mb_substr(trim($l['desc'] . (! empty($l['colour']) && ! str_contains(mb_strtolower($l['desc']), mb_strtolower($l['colour'])) ? ' · ' . $l['colour'] : '')), 0, 160); [$pid, $how, $sure, $maybe] = $l['fee'] ? [null, null, true, []] : self::productFor($ent, $txt, $d, $sup, true);
            return ['desc' => $d, 'fee' => $l['fee'], 'sure' => $sure, 'maybe' => $maybe, 'qty' => (float) ($l['qty'] ?? (float) $l['ctns'] * (float) $l['per']), 'rate' => (float) $l['rate'], 'amount' => (float) $l['amount'], 'product' => $pid, 'how' => $how, 'from' => $l['code'] ?? null, 'ctns' => $l['ctns'], 'per' => $l['per'], 'row' => $l['row'] ?? null, 'state' => $l['ok'] === false ? 'BAD' : ($l['ok'] ? 'OK' : null)]; }, $p['lines']);
    }

    /** The boxes as the paper reader filled them. What it could not prove or find behind its label stays empty. */
    private static function paperFields(array $p, array $out, string $text): array
    {
        $none = ['value' => null, 'from' => null, 'level' => 'NONE', 'why' => null]; $keep = fn ($k) => ($out[$k]['level'] ?? '') === 'SURE';      // learnt for this supplier: the person showed it
        $put = function (string $k, $v, string $lv, string $why) use (&$out, $none, $keep, $text) { if ($keep($k) && $v === null) return; $from = null; if ($v !== null && $v !== '') foreach (is_numeric($v) ? [number_format((float) $v, 2), number_format((float) $v, 2, '.', ''), number_format((float) $v), (string) $v] : [(string) $v] as $w) if ($w !== '' && str_contains($text, $w)) { $from = $w; break; }
            $out[$k] = $v === null || $v === '' ? $none : ['value' => (string) $v, 'from' => $from, 'level' => $lv, 'why' => $why]; };
        $put('total', $p['total'], $p['level'], (string) $p['why']); if ($p['level'] === 'SURE' && $p['total'] !== null) $out['total']['proof'] = $p['why'];
        if ($p['total'] === null && ! in_array($p['kind'], ['Packing list', 'Product information'], true)) $out['total']['why'] = 'the paper does not prove a total – type it from the paper';
        $put('invoice_no', $p['no'], 'SURE', 'read beside its label'); $put('date', $p['date'], 'SURE', 'read beside its label'); $put('currency', $p['cur'], 'LIKELY', 'on the paper');
        $put('deposit', $p['deposit'], 'LIKELY', 'read beside its label'); $put('balance', $p['balance'], 'LIKELY', 'read beside its label');
        if ($p['buyer']) $put('buyer', $p['buyer'], 'LIKELY', 'the company under “Buyer”'); if ($p['seller']) $put('seller', $p['seller'], 'LIKELY', $p['kind'] === 'Payment receipt' ? 'paid to' : 'the company under “Supplier”');
        return $out;
    }

    /** What the paper itself says about being complete. */
    private static function paperChecks(array $p, array $f): array
    {
        $c = []; $bad = count(array_filter($p['lines'], fn ($l) => $l['ok'] === false)); $n = fn ($x) => rtrim(rtrim(number_format((float) $x, 2), '0'), '.');
        if (! empty($p['unpaid'])) $c[] = ['ok' => false, 'text' => 'NOT PAID YET – this screen still says “Pay now”. No payment is offered from it.'];
        if ($bad) $c[] = ['ok' => false, 'text' => $bad . ' line(s) where quantity × price is not the amount – look at the red ones.'];
        if ($k = $p['pack']) $c[] = $k['ok'] === true ? ['ok' => true, 'text' => $n($k['ctns']) . ' cartons · ' . $n($k['pcs']) . ' pieces, the same as the TOTAL row.'] : ($k['ok'] === false ? ['ok' => false, 'text' => 'The lines give ' . $n($k['ctns']) . ' cartons · ' . $n($k['pcs']) . ' pieces, the TOTAL row says ' . $n($k['total_ctns']) . ' · ' . $n($k['total_pcs']) . '.'] : ['ok' => null, 'text' => $n($k['ctns']) . ' cartons · ' . $n($k['pcs']) . ' pieces (no TOTAL row to compare).']);
        if (! empty($p['far'])) $c[] = ['ok' => null, 'text' => 'The number on it is also on ' . $p['far'][0] . ' (total ' . number_format($p['far'][1], 2) . '), this paper says ' . number_format((float) $p['total'], 2) . ' – no order was chosen.'];
        if ($p['total'] === null && ($f['total']['value'] ?? null) === null && ! in_array($p['kind'], ['Packing list', 'Product information'], true)) $c[] = ['ok' => null, 'text' => 'No total is filled: the figures on the paper do not prove one. Type it from the paper.'];
        if (($p['sheets'] ?? 1) > 1) $c[] = ['ok' => null, 'text' => 'The file has ' . $p['sheets'] . ' filled sheets; “' . $p['sheet'] . '” is the one read here.'];
        return $c;
    }

    /** Our PO the paper belongs to (as the inbox found it, by its number, its supplier's own reference or a guess). */
    public static function po(int $ent, array $facts): ?array
    {
        $no = $facts['pos'][0] ?? null; if (! $no) return null;
        $p = DB::table('t_src_po')->where('fk_id_ent', $ent)->where(fn ($w) => $w->where('po_number', $no)->orWhere('po_code', $no))->orderByDesc('id')->first(['id', 'po_number', 'po_code', 'po_total', 'fk_id_supplier']);
        $tot = (float) ($facts['paper']['total'] ?? 0); if ($p && $tot > 0 && (float) $p->po_total > 0 && abs($p->po_total - $tot) > $tot * 0.005) return null;      /* the number alone does not choose the order (24-12): its total must be the paper's */
        return $p ? ['id' => (int) $p->id, 'no' => $p->po_number ?: $p->po_code, 'total' => (float) $p->po_total, 'why' => $facts['po_guess'] ?? (isset($facts['po_by_ref']) ? 'the supplier\'s order reference ' . $facts['po_by_ref'] . ' is on it' : 'the PO number is written on it')] : null;
    }

    /** Names offered for a box made by hand: the boxes of an order and a shipment, and the names used before. */
    public static function extraNames(int $ent): array
    {
        $n = array_column(PaperSave::boxes($ent, 'ship', false), 'label'); foreach (Learn::suggest($ent, 'deskbox', 'name', 40) as $l) $n[] = $l['value'];
        return array_values(array_unique(array_merge($n, ['HS code', 'Country of origin', 'Contact person', 'Bank charge', 'Customer reference'])));
    }

    /** The boxes made by hand, as words kept with the document and the order. */
    public static function extraText(array $facts): string
    {
        $o = ''; foreach ($facts['desk']['extra'] ?? [] as [$n, $v]) if ($v !== '') $o .= "\n" . ($n !== '' ? $n . ': ' : '') . $v; return $o;
    }

    /** Our own companies (not a supplier's), as in the list at the top of the tool. */
    public static function companies(int $ent): array
    {
        return DB::table('cat_company_house')->where('f_active', 1)->whereIn('fk_id_ent', [0, $ent])->where(fn ($w) => $w->whereNull('f_external')->orWhere('f_external', 0))->orderBy('company_name')->limit(300)->get(['id', 'company_name as name'])->all();
    }

    /** The company the paper is written to: its buyer is exactly one of ours (Ltd = Limited). Without a buyer on the paper: the only one of ours whose full name stands in it. */
    public static function companyOf(array $companies, string $buyer, string $text): ?int
    {
        $k = fn (string $s) => ' ' . trim(preg_replace(['/[^\p{L}\p{N}]+/u', '/\bLIMITED\b/u'], [' ', 'LTD'], mb_strtoupper($s))) . ' ';
        if (trim($buyer) !== '') { $b = $k($buyer); $hit = array_values(array_filter($companies, fn ($c) => $k((string) $c->name) === $b)) ?: array_values(array_filter($companies, fn ($c) => str_contains($b, $k((string) $c->name)))); return count($hit) === 1 ? (int) $hit[0]->id : null; }
        $t = $k($text); $hit = array_values(array_filter($companies, fn ($c) => mb_strlen((string) $c->name) >= 6 && str_contains($t, $k((string) $c->name)))); return count($hit) === 1 ? (int) $hit[0]->id : null;
    }

    /** The paper was brought from an order's own page: it is that order's. */
    private static function fromRecord(int $ent, object $r): ?array
    {
        if (empty($r->ctx_entity) || ! $r->ctx_id || (Registry::table((string) $r->ctx_entity) ?: $r->ctx_entity) !== 't_src_po') return null;
        $p = DB::table('t_src_po')->where('fk_id_ent', $ent)->where('id', (int) $r->ctx_id)->where('f_active', 1)->first(['id', 'po_number', 'po_code', 'po_total']);
        return $p ? ['id' => (int) $p->id, 'no' => $p->po_number ?: $p->po_code, 'total' => (float) $p->po_total, 'why' => 'you brought it from this order'] : null;
    }

    /** What does not add up – shown before anything is sent. */
    public static function checks(int $ent, array $f, array $lines, ?array $po, ?object $sup, int $id): array
    {
        $c = []; $tot = is_numeric($f['total']['value'] ?? null) ? (float) $f['total']['value'] : null; $sum = round(array_sum(array_column($lines, 'amount')), 2);
        if ($lines && $tot !== null && ! empty($f['total']['proof'])) $c[] = ['ok' => true, 'text' => 'The total ' . number_format($tot, 2) . ' is proved: ' . $f['total']['proof'] . '.'];
        elseif ($lines && $sum > 0 && $tot !== null) $c[] = abs($sum - $tot) <= max(0.05, $tot * 0.002) ? ['ok' => true, 'text' => 'The lines add up to the total (' . number_format($sum, 2) . ').'] : ['ok' => false, 'text' => 'The lines add up to ' . number_format($sum, 2) . ' but the total says ' . number_format($tot, 2) . ' – a line is missing or a charge (freight, bank fee) is outside the lines.'];
        if ($po && $tot !== null && $po['total'] > 0) $c[] = abs($po['total'] - $tot) <= max(0.05, $tot * 0.002) ? ['ok' => true, 'text' => 'Same total as PO ' . $po['no'] . '.'] : ['ok' => null, 'text' => 'PO ' . $po['no'] . ' total is ' . number_format($po['total'], 2) . ', this paper says ' . number_format($tot, 2) . ' (deposit, part shipment or a change?).'];
        $dep = is_numeric($f['deposit']['value'] ?? null) ? (float) $f['deposit']['value'] : null; $bal = is_numeric($f['balance']['value'] ?? null) ? (float) $f['balance']['value'] : null;
        if ($dep !== null && $bal !== null && $tot !== null) $c[] = abs($dep + $bal - $tot) <= 0.05 ? ['ok' => true, 'text' => 'Deposit + balance = total.'] : ($dep + $bal < $tot && $dep > 0 && $bal > 0 ? ['ok' => null, 'text' => 'Deposit ' . number_format($dep, 2) . ' + balance ' . number_format($bal, 2) . ' – ' . number_format($tot - $dep - $bal, 2) . ' of the total is due in between (another stage).'] : ['ok' => false, 'text' => 'Deposit ' . number_format($dep, 2) . ' + balance ' . number_format($bal, 2) . ' is not the total ' . number_format($tot, 2) . '.']);
        $no = trim((string) ($f['invoice_no']['value'] ?? ''));
        if ($no !== '' && ($d = DB::table('sys_documents')->where('fk_id_ent', $ent)->where('ref_no', $no)->where('status', 'ACTIVE')->whereNotIn('id', DB::table('mo_intake')->where('id', $id)->whereNotNull('fk_id_document')->pluck('fk_id_document'))->first(['doc_no', 'created_at'])))
            $c[] = ['ok' => false, 'text' => 'Invoice ' . $no . ' is already in Documents (' . $d->doc_no . ', ' . substr((string) $d->created_at, 0, 10) . ') – it may be the same invoice twice.'];
        if ($sup && ($f['account_no']['value'] ?? null)) { $known = DB::table('t_account_banks')->where('fk_id_src_supplier', $sup->id)->pluck('account_no')->map(fn ($x) => preg_replace('/[^A-Z0-9]/', '', mb_strtoupper((string) $x)))->all();
            $c[] = in_array($f['account_no']['value'], $known, true) ? ['ok' => true, 'text' => 'This bank account is already on ' . $sup->supplier_name . '.'] : ['ok' => $known ? false : null, 'text' => $known ? 'A NEW bank account for ' . $sup->supplier_name . ' – different from the one(s) we have. Check with the supplier by phone before paying to it.' : 'No bank account of ' . $sup->supplier_name . ' yet – it can be added below.']; }
        if (! $sup) $c[] = ['ok' => null, 'text' => 'The supplier is not known yet – pick it in the Seller box or add it as new.'];
        return $c;
    }

    /** "Where does it go?" – the inbox's places plus what the desk adds (bank account on the supplier, a new supplier). */
    public static function targets(int $ent, object $r, string $kind, ?object $sup, array $f, ?array $po = null): array
    {
        $t = []; $v = fn ($k) => $f[$k]['value'] ?? null; $poForm = RecordService::formOfTable('t_src_po') ?: 't_src_po';
        if ($po) $t[] = ['action' => 'attach', 'entity' => $poForm, 'entity_id' => $po['id'], 'category' => $kind, 'title' => 'Put it on PO ' . $po['no'] . ' as ' . $kind, 'why' => $po['why'], 'score' => $po['why'] === 'chosen on the desk' ? 99 : 92];
        if ($v('account_no') && $sup && Registry::exists('supplier_bank')) $t[] = ['action' => 'form', 'form' => 'supplier_bank', 'title' => 'Add this bank account to ' . $sup->supplier_name, 'why' => 'the paper gives a bank account', 'score' => $kind === 'Bank account details' ? 97 : 60,
            'preset' => array_filter(['fk_id_src_supplier' => (int) $sup->id, 'account_no' => $v('account_no'), 'iban_no' => $v('iban'), 'swift_code' => $v('swift'), 'beneficiary_name' => $v('beneficiary'), 'fk_currency_id' => $v('currency') ? DB::table('cat_currency')->where('currency_code', $v('currency'))->value('id') : null, 'f_active' => 1]), 'entity_after' => 'supplier_bank'];
        foreach (json_decode((string) $r->proposals_json, true) ?: [] as $p) if (! str_starts_with((string) ($p['title'] ?? ''), 'New supplier')) $t[] = $p;      // the desk makes its own (beneficiary first, contact details filled)
        if (! $sup && ($v('beneficiary') || $v('seller')) && Registry::exists('supplier')) $t[] = ['action' => 'form', 'form' => 'supplier', 'title' => 'New supplier / forwarder “' . ($v('beneficiary') ?: $v('seller')) . '”', 'why' => 'this name is not among your suppliers yet', 'score' => $kind === 'Bank account details' ? 96 : 64, 'preset' => self::supplierPreset($ent, $v('beneficiary') ?: $v('seller'), (string) $r->text), 'then_bank' => (bool) $v('account_no')];
        try { if (\Illuminate\Support\Facades\Schema::hasTable('pc_ventures')) $t = array_merge($t, PartnerCapital::paperTargets($ent, $r, $kind, $f)); } catch (\Throwable $e) { }      // owner 20-12: partner capital lines from a paper
        $seen = []; $t = array_values(array_filter($t, function ($p) use (&$seen) { $k = ($p['action'] ?? '') . '|' . ($p['form'] ?? $p['entity'] ?? '') . '|' . ($p['entity_id'] ?? '') . '|' . (($p['action'] ?? '') === 'attach' ? '' : ($p['title'] ?? '')); if (isset($seen[$k])) return false; return $seen[$k] = true; }));
        usort($t, fn ($a, $b) => ($b['score'] ?? 0) <=> ($a['score'] ?? 0));
        foreach ($t as &$p) $p['level'] ??= Confidence::level((int) ($p['score'] ?? 0), $ent); unset($p);
        return $t;
    }

    /** The person checked the boxes: keep them on the paper and learn, for this supplier, the words in front of every corrected value. */
    public static function save(int $ent, int $id, array $in, object $u): array
    {
        $r = DB::table('mo_intake')->where('id', $id)->where('fk_id_ent', $ent)->first() ?? abort(404, 'Not found.');
        $facts = json_decode((string) $r->facts_json, true) ?: []; $text = (string) $r->text; $before = self::open($ent, $id);
        $fields = $before['fields']; $learnt = 0; $draft = ! empty($in['draft']); $supId = (int) ($in['supplier'] ?? ($before['supplier']['id'] ?? 0));
        foreach ((array) ($in['fields'] ?? []) as $k => $val) { if (! isset(self::FIELDS[$k]) || $k === 'seller') continue; $val = trim((string) $val); $old = (string) ($fields[$k]['value'] ?? '');
            if ($val === $old) continue; $fields[$k] = ['value' => $val === '' ? null : mb_substr($val, 0, 200), 'from' => null, 'level' => 'SURE', 'why' => 'checked by ' . ($u->name ?? 'a person')];
            if (! $draft && $supId && $val !== '' && ($lbl = self::labelBefore($text, $val))) { Learn::note($ent, 'desk', $supId . ':' . $k, $lbl); $learnt++; } }
        $lines = isset($in['lines']) && is_array($in['lines']) ? array_values(array_map(fn ($l) => ['desc' => mb_substr((string) ($l['desc'] ?? ''), 0, 160), 'qty' => (float) ($l['qty'] ?? 0), 'rate' => (float) ($l['rate'] ?? 0), 'amount' => (float) ($l['amount'] ?? 0), 'product' => self::productOf($ent, (array) $l), 'how' => $l['how'] ?? null, 'from' => $l['from'] ?? null, 'ctns' => is_numeric($l['ctns'] ?? null) ? (float) $l['ctns'] : null, 'per' => is_numeric($l['per'] ?? null) ? (float) $l['per'] : null, 'row' => is_numeric($l['row'] ?? null) ? (int) $l['row'] : null, 'fee' => ! empty($l['fee']), 'sure' => self::productOf($ent, (array) $l) !== null && ($l['sure'] ?? true) !== false, 'state' => ! empty($l['fee']) || ! (float) ($l['amount'] ?? 0) || ! (float) ($l['rate'] ?? 0) ? null : (abs((float) $l['qty'] * (float) $l['rate'] - (float) $l['amount']) <= max(0.02, abs((float) $l['amount']) * 0.001) ? 'OK' : 'BAD')], array_slice($in['lines'], 0, 1000))) : $before['lines'];
        // the product a person chose for a line of this supplier comes by itself next time (only when the same words never meant two products on this paper)
        if (! $draft && $supId && isset($in['lines'])) { $was = []; foreach ($before['lines'] as $l) $was[mb_strtolower(trim((string) $l['desc']))] = (int) ($l['product'] ?? 0); $by = []; foreach ($lines as $l) if (! empty($l['product'])) $by[mb_strtolower(trim($l['desc']))][(int) $l['product']] = true;
            foreach ($by as $d => $ps) if (count($ps) === 1 && mb_strlen($d) >= 6 && ($was[$d] ?? 0) !== ($pid = array_key_first($ps))) { Learn::note($ent, 'deskline', $supId . ':' . md5($d), (string) $pid); $learnt++; } }
        foreach ($lines as &$ln) unset($ln['sku']); unset($ln);
        $kind = in_array($in['kind'] ?? '', $before['kinds'], true) ? $in['kind'] : $before['kind'];
        if ($supId && ($sn = DB::table('t_src_suppliers')->where('id', $supId)->value('supplier_name'))) { $facts['supplier'] = $sn; $fields['seller'] = ['value' => $sn, 'from' => $fields['seller']['from'] ?? null, 'level' => 'SURE', 'why' => 'checked']; }
        $picks = array_map(fn ($x) => (int) $x ?: null, array_intersect_key((array) ($in['picks'] ?? []), array_flip(['po', 'co', 'currency', 'bank'])));
        if (! empty($picks['currency'])) $fields['currency']['value'] = DB::table('cat_currency')->where('id', $picks['currency'])->value('currency_code') ?: $fields['currency']['value'];
        if (! empty($picks['bank'])) $fields['bank_name']['value'] = DB::table('cat_banks')->where('id', $picks['bank'])->value('bank_name') ?: $fields['bank_name']['value'];
        if (! empty($picks['co'])) $fields['buyer']['value'] = DB::table('cat_company_house')->where('id', $picks['co'])->value('company_name') ?: $fields['buyer']['value'];
        $extra = isset($in['extra']) && is_array($in['extra']) ? array_values(array_filter(array_map(fn ($x) => [mb_substr(trim((string) (((array) $x)[0] ?? '')), 0, 60), mb_substr(trim((string) (((array) $x)[1] ?? '')), 0, 300)], array_slice($in['extra'], 0, 40)), fn ($x) => $x[0] !== '' || $x[1] !== '')) : ($facts['desk']['extra'] ?? []);
        if (! $draft) foreach ($extra as [$n, $v]) if ($n !== '' && $v !== '') Learn::note($ent, 'deskbox', 'name', $n);      // a box made by hand is offered by its name next time
        $win = isset($in['win']) && is_array($in['win']) ? $in['win'] : ($facts['desk']['win'] ?? null); if ($win && strlen(json_encode($win)) > 60000) $win = null;
        $facts['desk'] = ['extra' => $extra, 'win' => $win, 'fields' => $fields, 'lines' => $lines, 'kind' => $kind, 'picks' => $picks + (array) ($facts['desk']['picks'] ?? []), 'by' => $u->id, 'at' => now()->toDateTimeString()];
        foreach (['total' => 'amount', 'currency' => 'currency', 'date' => 'date'] as $k => $fk) if ($fields[$k]['value'] ?? null) $facts[$fk] = $fields[$k]['value'];
        if ($fields['invoice_no']['value'] ?? null) $facts['refs'] = array_values(array_unique(array_merge([$fields['invoice_no']['value']], (array) ($facts['refs'] ?? []))));
        $facts['kind'] = $kind;
        DB::table('mo_intake')->where('id', $id)->update(['facts_json' => json_encode($facts, JSON_UNESCAPED_UNICODE), 'kind' => mb_substr($kind, 0, 60), 'updated_at' => now()]);
        if ($draft) return ['ok' => true];      // kept while working: nothing is learnt from half-typed words
        return self::open($ent, $id) + ['message' => 'Checked and kept on the paper' . ($learnt ? " – $learnt box(es) learnt for this supplier, the next paper comes filled." : '.')];
    }

    /** The words in front of a value on its line (what to look for next time), or the line above when the value stands alone. */
    public static function labelBefore(string $text, string $val): ?string
    {
        $lines = preg_split('/\R/u', $text); $vv = preg_replace('/\s+/u', '', mb_strtoupper($val));
        foreach ($lines as $i => $l) { $flat = preg_replace('/\s+/u', '', mb_strtoupper($l)); if ($vv === '' || ! str_contains($flat, $vv)) continue;
            $pos = mb_stripos($l, $val); $before = $pos !== false ? trim(mb_substr($l, 0, $pos), " \t:：#-|") : '';
            if ($before === '' && $i > 0) $before = trim($lines[$i - 1], " \t:：#-|");
            $before = trim(mb_substr(preg_replace('/\s+/u', ' ', $before), -40));
            if (mb_strlen($before) >= 2 && ! preg_match('/^\d+$/', $before)) return $before; }
        return null;
    }

    /** A line's product: the SKU typed on the desk wins, else the one it had. */
    private static function productOf(int $ent, array $l): ?int
    {
        $sku = trim((string) ($l['sku'] ?? '')); if ($sku !== '') return (int) DB::table('t_product_vendors')->where('fk_id_ent', $ent)->where('SKU_VENDOR', $sku)->value('id') ?: null;
        return (int) ($l['product'] ?? 0) ?: null;
    }

    /** The dropdowns of the desk – every list from the tool itself, so a box is chosen, never typed. */
    public static function opts(int $ent, ?object $sup, array $f, string $text): array
    {
        $own = fn ($q) => $q->where(fn ($w) => $w->where('fk_id_ent', $ent)->orWhereNull('fk_id_ent')->orWhere('fk_id_ent', 0));
        $companies = self::companies($ent); $buyer = self::companyOf($companies, (string) ($f['buyer']['value'] ?? ''), $text);      /* owner 24-12: our own companies, not the workspaces */
        $cur = DB::table('cat_currency')->orderBy('currency_code')->get(['id', 'currency_code as name'])->unique('name')->values()->all();
        $curId = ($f['currency']['value'] ?? null) ? (collect($cur)->firstWhere('name', $f['currency']['value'])->id ?? null) : null;
        $banks = Registry::table('supplier_bank') ? $own(DB::table('cat_banks'))->where('f_active', 1)->orderBy('bank_name')->limit(2000)->get(['id', 'bank_name as name', 'bank_short_name as short'])->all() : [];
        $bankId = null; if ($bn = mb_strtoupper((string) ($f['bank_name']['value'] ?? ''))) foreach ($banks as $b) { $k = mb_strtoupper(trim((string) $b->name)); $sh = mb_strtoupper(trim((string) $b->short));
            if (($k !== '' && (str_contains($bn, $k) || str_contains($k, preg_replace('/,.*$/', '', $bn)))) || (strlen($sh) >= 3 && preg_match('/\b' . preg_quote($sh, '/') . '\b/', $bn))) { $bankId = (int) $b->id; break; } }
        $pos = DB::table('t_src_po')->where('fk_id_ent', $ent)->where('f_active', 1)->when($sup, fn ($q) => $q->where('fk_id_supplier', $sup->id))->orderByDesc('id')->limit(300)->get(['id', DB::raw("COALESCE(NULLIF(po_number,''), po_code) as name"), 'po_total as total'])->all();
        $products = DB::table('t_product_vendors')->where('fk_id_ent', $ent)->where('f_active', 1)->orderBy('SKU_VENDOR')->limit(6000)->get(['id', 'SKU_VENDOR as sku', 'product_name_vendor as name'])->all();
        $country = preg_match('/china|中国|shenzhen|guangzhou|yiwu|ningbo|zhejiang|guangdong|hong\s*kong/iu', $text) ? DB::table('cat_country')->where('country_name', 'like', preg_match('/hong\s*kong/iu', $text) && ! preg_match('/china|中国/iu', $text) ? 'Hong Kong%' : 'China%')->value('id') : null;
        return ['companies' => $companies, 'buyer' => $buyer, 'currencies' => $cur, 'currency' => $curId, 'banks' => $banks, 'bank' => $bankId, 'pos' => $pos, 'products' => $products, 'country' => $country];
    }

    /** E-mail, phone, website, address, WeChat written on the paper. */
    public static function contact(string $text): array
    {
        $o = [];
        if (preg_match('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', $text, $m)) $o['email'] = mb_strtolower($m[0]);
        if (preg_match('/(?:tel|phone|mob(?:ile)?|whatsapp|电话|手机)\s*[:：.]?\s*(\+?[\d][\d\s\-()]{6,20}\d)/iu', $text, $m) || preg_match('/(\+86[\d\s\-]{8,16}\d|\+852[\d\s\-]{7,12}\d)/', $text, $m)) $o['phone'] = trim(preg_replace('/\s{2,}/', ' ', $m[1]));
        if (preg_match('/(?:https?:\/\/)?(?:www\.)[a-z0-9.-]+\.[a-z]{2,}(?:\/\S*)?/i', $text, $m)) $o['website'] = $m[0];
        if (preg_match('/(?:wechat|微信)\s*[:：]?\s*([A-Za-z0-9_\-+]{5,30})/iu', $text, $m)) $o['wechat'] = $m[1];
        if ($a = self::value($text, 'address|add\.|地址')) $o['address'] = mb_substr($a, 0, 300);
        return $o;
    }

    /** The new supplier / forwarder form, filled from the paper. */
    public static function supplierPreset(int $ent, string $name, string $text): array
    {
        $c = self::contact($text); $cur = (Intake::money($text)['cur'] ?? '') ?: null;
        $o = ['currency' => $cur ? DB::table('cat_currency')->where('currency_code', $cur)->value('id') : null, 'country' => preg_match('/china|中国|shenzhen|guangzhou|yiwu|ningbo|zhejiang|guangdong/iu', $text) ? DB::table('cat_country')->where('country_name', 'like', 'China%')->value('id') : null];
        return array_filter(['name' => trim($name), 'supplier_name' => trim($name), '__label' => trim($name), 'email' => $c['email'] ?? null, 'phone' => $c['phone'] ?? null, 'website' => $c['website'] ?? null, 'wechat' => $c['wechat'] ?? null, 'address' => $c['address'] ?? null,
            'kind' => self::typeOf($name . ' ' . mb_substr($text, 0, 600)), 'country' => $o['country'] ?: null, 'currency' => $o['currency'] ?: null, 'notes' => 'Made on the document desk from a paper (' . date('Y-m-d') . ').']);
    }

    /** The supplier type from the paper: a forwarder / logistics name → Forwarder, a factory → Factory (from the tool's own Supplier types list). */
    public static function typeOf(string $hay): ?string
    {
        $want = preg_match('/forward|logistic|freight|shipping|express|cargo|货代|物流/iu', $hay) ? 'forward|logistic' : (preg_match('/factory|manufactur|工厂|制造/iu', $hay) ? 'factory|manufactur' : (preg_match('/trading|贸易/iu', $hay) ? 'trad' : null));
        if (! $want) return null;
        foreach (DB::table('reference_items as i')->join('cat_references as r', 'r.id', '=', 'i.fk_reference_id')->where('r.ref_code', 'SUPPLIER_TYPE')->where('i.f_active', 1)->get(['i.id', 'i.reference_name']) as $x)
            if (preg_match('/' . $want . '/i', (string) $x->reference_name)) return (string) $x->id;
        return null;
    }
}

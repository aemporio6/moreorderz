<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Owner 18-12: the SKU centre. ONE product stays the same everywhere; under it sits the SKU of every place – the warehouse (central) SKU, the SKU of each
 * marketplace shop (with its item number / ASIN), the old names the tool remembers – and its batches (lots: supplier, day, cost, what is left).
 * The screen has the whole set of filters; the "SKU here" column follows the chosen place while the product stays. A SKU is added in ONE place for the shops chosen;
 * where none is typed the system makes one in the pattern of that shop's other SKUs and marks it "made by the system". The same SKU, the same barcode or a name
 * that is nearly the same is found before anything is saved – no double entry. Read from the tables every other screen already uses (nothing is copied).
 * Shown on the practice copy first; on the real tool when the setting SKU_CENTRE_ON is 1.
 */
class SkuCentre
{
    public static function on(): bool { return Sandbox::site() || (string) Settings::get('SKU_CENTRE_ON', Context::ent(), '0') === '1'; }

    private static function need(?object $u): void
    {
        if (! self::on()) throw new \InvalidArgumentException('The SKU centre is not switched on in this tool yet.');
        if (! in_array(($u->role_code ?? ''), ['OWNER', 'MANAGER'], true)) throw new \InvalidArgumentException('The SKU centre is for the Owner and the Manager.');
    }

    private static function norm(string $s): string { return trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($s)))); }

    /** $f: marketplace, shop, vendor, batch, stock (yes|no), has (yes|no – a SKU for the chosen place), q, place (ALL | WAREHOUSE). */
    public static function overview(?object $u, array $f): array
    {
        self::need($u); $ent = (int) Context::ent(); $mp = (int) ($f['marketplace'] ?? 0); $shop = (int) ($f['shop'] ?? 0); $vendor = (int) ($f['vendor'] ?? 0); $batch = trim((string) ($f['batch'] ?? '')); $q = trim((string) ($f['q'] ?? ''));
        $stock = (string) ($f['stock'] ?? ''); $has = (string) ($f['has'] ?? ''); $place = $shop ? 'SHOP' : ($mp ? 'MARKETPLACE' : ((string) ($f['place'] ?? '') === 'WAREHOUSE' ? 'WAREHOUSE' : 'ALL'));
        $lst = fn () => DB::table('t_product_listings as l')->whereColumn('l.fk_id_product', 'p.id')->when($shop, fn ($x) => $x->where('l.fk_id_branch', $shop))->when($mp && ! $shop, fn ($x) => $x->where('l.fk_id_marketplace', $mp))->whereRaw("TRIM(COALESCE(l.marketplace_sku,'')) <> ''");
        $base = DB::table('t_product_vendors as p')->where('p.fk_id_ent', $ent)->where('p.f_active', 1)
            ->when($vendor, fn ($x) => $x->where('p.fk_id_vendor', $vendor))
            ->when($stock === 'yes', fn ($x) => $x->where('p.stock', '>', 0))->when($stock === 'no', fn ($x) => $x->where(fn ($w) => $w->whereNull('p.stock')->orWhere('p.stock', '<=', 0)))
            ->when($batch !== '', fn ($x) => $x->whereExists(fn ($w) => $w->from('fin_lots as o')->whereColumn('o.fk_id_product', 'p.id')->where(fn ($y) => $y->where('o.batch_no', $batch)->orWhere('o.lot_code', $batch))))
            ->when($q !== '', fn ($x) => $x->where(fn ($w) => $w->where('p.product_name_vendor', 'like', "%$q%")->orWhere('p.SKU_VENDOR', 'like', "%$q%")->orWhere('p.ean', 'like', "%$q%")
                ->orWhereExists(fn ($y) => $y->from('t_product_listings as l2')->whereColumn('l2.fk_id_product', 'p.id')->where(fn ($z) => $z->where('l2.marketplace_sku', 'like', "%$q%")->orWhere('l2.item_id', 'like', "%$q%")->orWhere('l2.asin', 'like', "%$q%")))))
            ->when($place === 'WAREHOUSE' && $has !== '', fn ($x) => $has === 'yes' ? $x->whereRaw("TRIM(COALESCE(p.SKU_VENDOR,'')) <> ''") : $x->whereRaw("TRIM(COALESCE(p.SKU_VENDOR,'')) = ''"))
            ->when(in_array($place, ['SHOP', 'MARKETPLACE'], true) && $has === 'yes', fn ($x) => $x->whereExists(fn ($w) => $w->select(DB::raw(1))->from('t_product_listings as l')->whereColumn('l.fk_id_product', 'p.id')->when($shop, fn ($y) => $y->where('l.fk_id_branch', $shop))->when($mp && ! $shop, fn ($y) => $y->where('l.fk_id_marketplace', $mp))->whereRaw("TRIM(COALESCE(l.marketplace_sku,'')) <> ''")))
            ->when(in_array($place, ['SHOP', 'MARKETPLACE'], true) && $has === 'no', fn ($x) => $x->whereNotExists(fn ($w) => $w->select(DB::raw(1))->from('t_product_listings as l')->whereColumn('l.fk_id_product', 'p.id')->when($shop, fn ($y) => $y->where('l.fk_id_branch', $shop))->when($mp && ! $shop, fn ($y) => $y->where('l.fk_id_marketplace', $mp))->whereRaw("TRIM(COALESCE(l.marketplace_sku,'')) <> ''")));
        $total = (clone $base)->count(); $limit = 300;
        $rows = (clone $base)->leftJoin('t_vendors as v', 'v.id', '=', 'p.fk_id_vendor')->orderBy('p.product_name_vendor')->limit($limit)->get(['p.id', 'p.product_name_vendor as name', 'p.SKU_VENDOR as sku', 'p.ean', 'p.stock', 'p.variant', 'v.vendor_name as vendor'])->map(fn ($r) => (array) $r)->all();
        $ids = array_column($rows, 'id'); $L = []; $B = [];
        if ($ids) {
            foreach (DB::table('t_product_listings as l')->leftJoin('t_branches as b', 'b.id', '=', 'l.fk_id_branch')->leftJoin('cat_marketplaces as m', 'm.id', '=', 'l.fk_id_marketplace')->whereIn('l.fk_id_product', $ids)
                ->get(['l.id', 'l.fk_id_product', 'l.fk_id_branch', 'l.fk_id_marketplace', 'l.marketplace_sku', 'l.item_id', 'l.asin', 'l.f_active', 'l.f_sku_by_system', 'b.shop_no', 'm.marketplace_short']) as $l)
                $L[$l->fk_id_product][] = ['id' => (int) $l->id, 'shop' => (int) $l->fk_id_branch, 'mp' => (int) $l->fk_id_marketplace, 'marketplace' => (string) $l->marketplace_short, 'shop_no' => (string) $l->shop_no, 'sku' => trim((string) $l->marketplace_sku), 'item_id' => (string) $l->item_id, 'asin' => (string) $l->asin, 'on' => (int) $l->f_active === 1, 'by_system' => (bool) $l->f_sku_by_system];
            foreach (DB::table('fin_lots')->whereIn('fk_id_product', $ids)->where(fn ($w) => $w->whereNull('lot_status')->orWhere('lot_status', '<>', 'VOID'))->orderByDesc('received_date')->get(['fk_id_product', 'batch_no', 'lot_code', 'received_date', 'qty', 'qty_left', 'unit_cost_gbp', 'source']) as $o)
                $B[$o->fk_id_product][] = ['batch' => trim((string) ($o->batch_no ?: $o->lot_code)), 'day' => substr((string) $o->received_date, 0, 10), 'qty' => (float) $o->qty, 'left' => (float) $o->qty_left, 'cost' => (float) $o->unit_cost_gbp, 'source' => (string) $o->source];
        }
        $withSku = 0;
        foreach ($rows as &$r) { $r['listings'] = $L[$r['id']] ?? []; $r['batches'] = $B[$r['id']] ?? []; $r['sku'] = trim((string) $r['sku']); $r['stock'] = (float) $r['stock'];
            $here = match ($place) { 'WAREHOUSE' => $r['sku'] !== '' ? [$r['sku']] : [], 'SHOP' => array_values(array_unique(array_column(array_filter($r['listings'], fn ($l) => $l['shop'] === $shop && $l['sku'] !== ''), 'sku'))),
                'MARKETPLACE' => array_values(array_unique(array_column(array_filter($r['listings'], fn ($l) => $l['mp'] === $mp && $l['sku'] !== ''), 'sku'))), default => array_values(array_unique(array_filter(array_merge([$r['sku']], array_column($r['listings'], 'sku'))))) };
            $r['here'] = $here; if ($here) $withSku++; $r['left'] = array_sum(array_column($r['batches'], 'left')); } unset($r);
        return ['rows' => $rows, 'total' => $total, 'shown' => count($rows), 'place' => $place, 'filters' => ['marketplace' => $mp, 'shop' => $shop, 'vendor' => $vendor, 'batch' => $batch, 'stock' => $stock, 'has' => $has, 'q' => $q, 'place' => $place === 'WAREHOUSE' ? 'WAREHOUSE' : ''],
            'tiles' => ['Products' => $total, 'Shown' => count($rows), 'With a SKU here' => $withSku, 'Without a SKU here' => count($rows) - $withSku, 'In stock' => count(array_filter($rows, fn ($r) => $r['stock'] > 0)), 'With batches' => count(array_filter($rows, fn ($r) => $r['batches']))],
            'options' => ['marketplaces' => DB::table('cat_marketplaces')->where('f_active', 1)->orderBy('marketplace_short')->get(['id', 'marketplace_short as name'])->all(),
                'shops' => DB::table('t_branches')->where('fk_id_ent', $ent)->where('f_active', 1)->orderBy('shop_no')->get(['id', 'shop_no', 'shop_name', 'fk_id_marketplace'])->map(fn ($b) => ['id' => (int) $b->id, 'name' => SalesImport::label($b), 'mp' => (int) $b->fk_id_marketplace])->all(),
                'vendors' => DB::table('t_vendors as v')->whereIn('v.id', DB::table('t_product_vendors')->where('fk_id_ent', $ent)->where('f_active', 1)->select('fk_id_vendor'))->orderBy('v.vendor_name')->get(['v.id', 'v.vendor_name as name'])->all(),
                'batches' => DB::table('fin_lots')->whereRaw("TRIM(COALESCE(batch_no, lot_code, '')) <> ''")->orderByDesc('id')->limit(400)->pluck(DB::raw("TRIM(COALESCE(NULLIF(batch_no,''), lot_code)) as b"))->unique()->values()->all()]];
    }

    /** Where this SKU / barcode / name already is. [['what' => 'SKU'|'Barcode'|'Name', 'where' => text, 'product' => id, 'name' => product name]] */
    public static function check(?object $u, array $in): array
    {
        self::need($u); $ent = (int) Context::ent(); $sku = trim((string) ($in['sku'] ?? '')); $ean = trim((string) ($in['ean'] ?? '')); $name = trim((string) ($in['name'] ?? '')); $not = (int) ($in['product'] ?? 0); $out = [];
        $pname = fn (int $id) => (string) DB::table('t_product_vendors')->where('id', $id)->value('product_name_vendor');
        if ($sku !== '') { $low = mb_strtolower($sku);
            foreach (DB::table('t_product_vendors')->where('fk_id_ent', $ent)->whereRaw('LOWER(TRIM(SKU_VENDOR)) = ?', [$low])->limit(5)->get(['id', 'product_name_vendor']) as $p) $out[] = ['what' => 'SKU', 'where' => 'the warehouse SKU of a product', 'product' => (int) $p->id, 'name' => (string) $p->product_name_vendor];
            foreach (DB::table('t_product_listings as l')->leftJoin('t_branches as b', 'b.id', '=', 'l.fk_id_branch')->where('l.fk_id_ent', $ent)->whereRaw('LOWER(TRIM(l.marketplace_sku)) = ?', [$low])->limit(8)->get(['l.fk_id_product', 'b.shop_no']) as $l) $out[] = ['what' => 'SKU', 'where' => 'a listing SKU of shop ' . $l->shop_no, 'product' => (int) $l->fk_id_product, 'name' => $pname((int) $l->fk_id_product)];
            foreach (DB::table('mo_sku_aliases')->where('fk_id_ent', $ent)->whereRaw('LOWER(TRIM(alias_key)) = ?', [$low])->limit(5)->get(['fk_id_product']) as $a) $out[] = ['what' => 'SKU', 'where' => 'a remembered old name', 'product' => (int) $a->fk_id_product, 'name' => $pname((int) $a->fk_id_product)]; }
        if ($ean !== '' && strlen(preg_replace('/\D/', '', $ean)) >= 8) foreach (DB::table('t_product_vendors')->where('fk_id_ent', $ent)->where('f_active', 1)->where('ean', $ean)->limit(5)->get(['id', 'product_name_vendor']) as $p) $out[] = ['what' => 'Barcode', 'where' => 'the barcode of a product', 'product' => (int) $p->id, 'name' => (string) $p->product_name_vendor];
        if ($name !== '' && mb_strlen($name) >= 6) { $n = self::norm($name); $first = explode(' ', $n)[0];
            foreach (DB::table('t_product_vendors')->where('fk_id_ent', $ent)->where('f_active', 1)->where('product_name_vendor', 'like', $first . '%')->limit(400)->get(['id', 'product_name_vendor']) as $p) { $m = self::norm((string) $p->product_name_vendor); similar_text($n, $m, $pc);
                if ($m === $n || $pc >= 92) $out[] = ['what' => 'Name', 'where' => $m === $n ? 'a product with the same name' : 'a product with nearly the same name (' . (int) round($pc) . '%)', 'product' => (int) $p->id, 'name' => (string) $p->product_name_vendor]; } }
        return array_values(array_filter($out, fn ($o) => ! $not || $o['product'] !== $not));
    }

    /** A SKU for this product in this shop, made the way the shop's other SKUs are made: the commonest "prefix + number" → the next free number; else the warehouse SKU + shop number. */
    public static function suggest(int $productId, int $shopId): array
    {
        $shop = DB::table('t_branches')->where('id', $shopId)->first() ?? throw new \InvalidArgumentException('Shop not found.'); $pre = []; $max = [];
        foreach (DB::table('t_product_listings')->where('fk_id_branch', $shopId)->whereRaw("TRIM(COALESCE(marketplace_sku,'')) <> ''")->orderByDesc('id')->limit(2000)->pluck('marketplace_sku') as $s)
            if (preg_match('/^(.*?[^\d])(\d{2,})$/', trim((string) $s), $m)) { $pre[$m[1]] = ($pre[$m[1]] ?? 0) + 1; $max[$m[1]] = max($max[$m[1]] ?? 0, (int) $m[2]); $len[$m[1]] = max($len[$m[1]] ?? 0, strlen($m[2])); }
        arsort($pre); $p = array_key_first($pre);
        if ($p !== null && $pre[$p] >= 3) { $n = $max[$p] + 1; do { $sku = $p . str_pad((string) $n, $len[$p], '0', STR_PAD_LEFT); $n++; } while (DB::table('t_product_listings')->where('fk_id_branch', $shopId)->where('marketplace_sku', $sku)->exists());
            return ['sku' => $sku, 'pattern' => $p . str_repeat('#', $len[$p]), 'why' => 'Made like the other SKUs of shop ' . $shop->shop_no . ' (' . $pre[$p] . ' of them start with "' . $p . '") – the next free number.']; }
        $base = trim((string) DB::table('t_product_vendors')->where('id', $productId)->value('SKU_VENDOR')); if ($base === '') $base = 'P' . $productId; $sku = $base . '-' . $shop->shop_no; $i = 1; while (DB::table('t_product_listings')->where('fk_id_branch', $shopId)->where('marketplace_sku', $sku)->exists()) $sku = $base . '-' . $shop->shop_no . '-' . (++$i);
        return ['sku' => $sku, 'pattern' => '<warehouse SKU>-<shop number>', 'why' => 'Shop ' . $shop->shop_no . ' has no clear pattern yet – the warehouse SKU with the shop number.'];
    }

    /** One place to give a product its SKU in the shops chosen. $in: shops [id…], sku (typed – used for every shop chosen; empty = the system makes one per shop). */
    public static function add(?object $u, int $productId, array $in): array
    {
        self::need($u); $ent = (int) Context::ent(); $p = DB::table('t_product_vendors')->where('id', $productId)->where('fk_id_ent', $ent)->first() ?? throw new \InvalidArgumentException('Product not found.');
        $shops = array_values(array_unique(array_filter(array_map('intval', (array) ($in['shops'] ?? []))))); if (! $shops) throw new \InvalidArgumentException('Choose at least one shop.'); $typed = trim((string) ($in['sku'] ?? '')); $done = [];
        if ($typed !== '' && ($dup = array_filter(self::check($u, ['sku' => $typed, 'product' => $productId]), fn ($d) => $d['what'] === 'SKU'))) { $d = reset($dup); throw new \InvalidArgumentException('SKU "' . $typed . '" is already ' . $d['where'] . ': ' . $d['name'] . '. The same SKU cannot stand for two products – use another one.'); }
        DB::transaction(function () use ($shops, $typed, $p, $ent, $u, &$done) {
            foreach ($shops as $sid) { $shop = DB::table('t_branches')->where('id', $sid)->where('fk_id_ent', $ent)->where('f_active', 1)->first() ?? throw new \InvalidArgumentException('Shop not found or not active.');
                if ($have = DB::table('t_product_listings')->where('fk_id_product', $p->id)->where('fk_id_branch', $sid)->whereRaw("TRIM(COALESCE(marketplace_sku,'')) <> ''")->first()) { $done[] = ['shop' => $shop->shop_no, 'sku' => $have->marketplace_sku, 'state' => 'ALREADY']; continue; }
                $sg = $typed === '' ? self::suggest((int) $p->id, $sid) : null; $sku = $typed !== '' ? $typed : $sg['sku'];
                $empty = DB::table('t_product_listings')->where('fk_id_product', $p->id)->where('fk_id_branch', $sid)->first();
                if ($empty) { DB::table('t_product_listings')->where('id', $empty->id)->update(['marketplace_sku' => $sku, 'f_sku_by_system' => $typed === '' ? 1 : 0, 'updated_by' => $u->id, 'updated_at' => now()]); $id = (int) $empty->id; }
                else $id = (int) DB::table('t_product_listings')->insertGetId(RecordService::fillNotNull('t_product_listings', ['fk_id_ent' => $ent, 'fk_id_product' => $p->id, 'fk_id_branch' => $sid, 'fk_id_marketplace' => $shop->fk_id_marketplace, 'marketplace_sku' => $sku, 'listing_title' => mb_substr((string) $p->product_name_vendor, 0, 250), 'status' => 'DRAFT', 'f_active' => 1, 'f_sku_by_system' => $typed === '' ? 1 : 0, 'created_by' => $u->id, 'created_at' => now(), 'updated_at' => now()]));
                Audit::log('t_product_listings', $id, $empty ? 'UPDATE' : 'INSERT', ['marketplace_sku' => [null, $sku], 'by' => $typed === '' ? 'the system' : 'typed'], 'SKU centre', $ent);
                $done[] = ['shop' => $shop->shop_no, 'sku' => $sku, 'state' => $typed === '' ? 'MADE' : 'ADDED', 'why' => $sg['why'] ?? null]; }
        });
        $n = count(array_filter($done, fn ($d) => $d['state'] !== 'ALREADY'));
        return ['lines' => $done, 'message' => $n ? "$n SKU(s) added" . (count($done) > $n ? ', ' . (count($done) - $n) . ' shop(s) already had one' : '') . '.' : 'Every chosen shop already has a SKU for this product.'];
    }

    /** Many products at once: every product given that has no SKU in this shop gets one made by the system (owner 18-12: the system makes the missing ones and says so). At most 300 a time. */
    public static function fill(?object $u, array $in): array
    {
        self::need($u); $shop = (int) ($in['shop'] ?? 0); if (! $shop) throw new \InvalidArgumentException('Choose one shop in the filters first.');
        $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', (array) ($in['products'] ?? []))))), 0, 300); if (! $ids) throw new \InvalidArgumentException('No product to make a SKU for.'); $lines = [];
        foreach ($ids as $id) { $l = self::add($u, $id, ['shops' => [$shop]])['lines'][0]; $lines[] = $l + ['product' => $id]; }
        $n = count(array_filter($lines, fn ($l) => $l['state'] === 'MADE'));
        return ['lines' => $lines, 'made' => $n, 'message' => "$n SKU(s) made by the system for this shop" . (count($lines) > $n ? ', ' . (count($lines) - $n) . ' already had one' : '') . '. Each is marked "made by the system".'];
    }

    /** The health of the SKUs – what is wrong, found by the system itself, before it costs a wrong order or a wrong stock figure. */
    public static function problems(?object $u): array
    {
        self::need($u); $ent = (int) Context::ent(); $out = [];
        $names = fn (array $ids) => DB::table('t_product_vendors')->whereIn('id', $ids)->pluck('product_name_vendor', 'id');
        // 1. one SKU standing for two products (listing SKUs and warehouse SKUs together)
        $rows = DB::select("SELECT k, COUNT(DISTINCT pid) n, GROUP_CONCAT(DISTINCT pid) ids FROM (
              SELECT CONVERT(LOWER(TRIM(marketplace_sku)) USING utf8mb4) COLLATE utf8mb4_unicode_ci k, fk_id_product pid FROM t_product_listings WHERE fk_id_ent = ? AND f_active = 1 AND TRIM(COALESCE(marketplace_sku,'')) <> ''
              UNION ALL SELECT CONVERT(LOWER(TRIM(SKU_VENDOR)) USING utf8mb4) COLLATE utf8mb4_unicode_ci, id FROM t_product_vendors WHERE fk_id_ent = ? AND f_active = 1 AND TRIM(COALESCE(SKU_VENDOR,'')) <> '') x GROUP BY k HAVING n > 1 ORDER BY n DESC LIMIT 100", [$ent, $ent]);
        $items = []; foreach ($rows as $r) { $ids = array_map('intval', explode(',', (string) $r->ids)); $nm = $names($ids); $items[] = ['key' => $r->k, 'products' => array_map(fn ($i) => ['id' => $i, 'name' => (string) ($nm[$i] ?? '')], array_slice($ids, 0, 6))]; }
        $out[] = ['code' => 'SAME_SKU', 'title' => 'One SKU on two products', 'why' => 'An order with this SKU cannot know which product it sold – stock and cost go to the wrong one.', 'n' => count($items), 'items' => $items, 'level' => 'err'];
        // 2. one barcode on two products
        $rows = DB::select("SELECT TRIM(ean) k, COUNT(*) n, GROUP_CONCAT(id) ids FROM t_product_vendors WHERE fk_id_ent = ? AND f_active = 1 AND CHAR_LENGTH(TRIM(COALESCE(ean,''))) >= 8 GROUP BY TRIM(ean) HAVING n > 1 ORDER BY n DESC LIMIT 100", [$ent]);
        $items = []; foreach ($rows as $r) { $ids = array_map('intval', explode(',', (string) $r->ids)); $nm = $names($ids); $items[] = ['key' => $r->k, 'products' => array_map(fn ($i) => ['id' => $i, 'name' => (string) ($nm[$i] ?? '')], array_slice($ids, 0, 6))]; }
        $out[] = ['code' => 'SAME_BARCODE', 'title' => 'One barcode on two products', 'why' => 'Most likely the same product entered twice – its stock is split in two.', 'n' => count($items), 'items' => $items, 'level' => 'warn'];
        // 3. no warehouse SKU   4. in stock but listed nowhere
        $q = DB::table('t_product_vendors as p')->where('p.fk_id_ent', $ent)->where('p.f_active', 1);
        $noSku = (clone $q)->whereRaw("TRIM(COALESCE(p.SKU_VENDOR,'')) = ''"); $out[] = ['code' => 'NO_CENTRAL', 'title' => 'Products without a warehouse SKU', 'why' => 'The warehouse SKU is the one name the whole system knows the product by.', 'n' => (clone $noSku)->count(), 'level' => 'warn',
            'items' => (clone $noSku)->limit(50)->get(['p.id', 'p.product_name_vendor as name'])->map(fn ($p) => ['key' => '', 'products' => [['id' => (int) $p->id, 'name' => (string) $p->name]]])->all()];
        $idle = (clone $q)->where('p.stock', '>', 0)->whereNotExists(fn ($x) => $x->select(DB::raw(1))->from('t_product_listings as l')->whereColumn('l.fk_id_product', 'p.id')->where('l.f_active', 1)->whereRaw("TRIM(COALESCE(l.marketplace_sku,'')) <> ''"));
        $out[] = ['code' => 'STOCK_NOT_LISTED', 'title' => 'In stock but on sale nowhere', 'why' => 'Money sitting on the shelf – no shop has a SKU for it.', 'n' => (clone $idle)->count(), 'level' => 'info',
            'items' => (clone $idle)->orderByDesc('p.stock')->limit(50)->get(['p.id', 'p.product_name_vendor as name', 'p.SKU_VENDOR as sku', 'p.stock'])->map(fn ($p) => ['key' => (string) $p->sku . ' · stock ' . (0 + $p->stock), 'products' => [['id' => (int) $p->id, 'name' => (string) $p->name]]])->all()];
        return ['problems' => $out, 'total' => array_sum(array_column($out, 'n'))];
    }
}

<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Owner 04-12 17:43 (8.2e): web research into a product – one press opens Google / Images / Shopping / eBay (and its sold items) / Amazon for it;
 * a pasted link (an eBay item, an Amazon page, any shop) is read here – title, price, pictures, bullet points / item specifics, description –
 * and shown beside our product; each part goes in only on a press: a picture into the vault, words into the listing text, the price kept as a
 * competitor's price with its link and date. Every change is in the history. Searching Google from inside the tool needs Google's key (Phase 7).
 */
class WebResearch
{
    private static function product(int $ent, int $id): object
    {
        return DB::table('t_product_vendors')->where('id', $id)->where('fk_id_ent', $ent)->first(['id', 'SKU_VENDOR', 'product_name_vendor', 'ean', 'sale_price', 'fk_id_brand']) ?? throw new \InvalidArgumentException('Product not found.');
    }

    /** The search links and what was read before. */
    public static function page(int $ent, int $id): array
    {
        $p = self::product($ent, $id);
        $asin = DB::table('t_product_listings')->where('fk_id_product', $id)->whereNotNull('asin')->where('asin', '<>', '')->value('asin');
        $brand = $p->fk_id_brand ? (string) DB::table('cat_brands')->where('id', $p->fk_id_brand)->value('brand_name') : '';
        $name = trim(preg_replace('/\s+/', ' ', (string) $p->product_name_vendor)); $q = $name !== '' ? $name : (string) $p->SKU_VENDOR;
        $u = fn ($base, $s) => $base . rawurlencode($s);
        $links = [
            ['label' => 'Google', 'url' => $u('https://www.google.com/search?q=', $q)],
            ['label' => 'Google Images', 'url' => $u('https://www.google.com/search?tbm=isch&q=', $q)],
            ['label' => 'Google Shopping', 'url' => $u('https://www.google.com/search?tbm=shop&q=', $q)],
            ['label' => 'eBay UK', 'url' => $u('https://www.ebay.co.uk/sch/i.html?_nkw=', $q)],
            ['label' => 'eBay sold', 'url' => $u('https://www.ebay.co.uk/sch/i.html?LH_Sold=1&LH_Complete=1&_nkw=', $q), 'hint' => 'What really sold, at what price'],
            ['label' => 'Amazon UK', 'url' => $u('https://www.amazon.co.uk/s?k=', $q)],
        ];
        if ($p->ean) { $links[] = ['label' => 'EAN ' . $p->ean, 'url' => $u('https://www.google.com/search?q=', (string) $p->ean)]; $links[] = ['label' => 'eBay by EAN', 'url' => $u('https://www.ebay.co.uk/sch/i.html?_nkw=', (string) $p->ean)]; }
        if ($asin) $links[] = ['label' => 'Amazon ' . $asin, 'url' => 'https://www.amazon.co.uk/dp/' . rawurlencode((string) $asin)];
        $finds = DB::table('product_web_finds')->where('fk_id_ent', $ent)->where('fk_id_product', $id)->orderByDesc('id')->limit(20)->get()
            ->map(fn ($f) => ['id' => (int) $f->id, 'url' => $f->url, 'site' => $f->site, 'title' => $f->title, 'price' => $f->price !== null ? (float) $f->price : null, 'currency' => $f->currency, 'kept_price' => (bool) $f->f_price, 'read_ok' => (bool) $f->read_ok, 'note' => $f->note, 'at' => substr((string) $f->created_at, 0, 10)])->all();
        return ['product' => ['id' => (int) $p->id, 'sku' => $p->SKU_VENDOR, 'name' => $name, 'ean' => $p->ean, 'asin' => $asin, 'brand' => $brand, 'our_price' => $p->sale_price !== null ? (float) $p->sale_price : null],
            'links' => $links, 'finds' => $finds, 'google_key' => false, 'google_note' => 'Searching Google from inside the tool needs Google\'s search key – set in the last stage (APIs / keys). Until then the buttons open the search in a new tab.'];
    }

    /** Read a page (server side). Nothing is written to the product – the read is kept in product_web_finds with its link. */
    public static function read(int $ent, int $id, string $url, ?object $u = null, ?string $html = null): array
    {
        self::product($ent, $id); $url = trim($url);
        if (! preg_match('~^https://~i', $url)) throw new \InvalidArgumentException('Paste a link that starts with https://');
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($host === '' || in_array($host, ['localhost', '127.0.0.1'], true) || preg_match('/^(10|127|0|169\.254|192\.168|172\.(1[6-9]|2\d|3[01]))\./', (string) gethostbyname($host))) throw new \InvalidArgumentException('That link points inside the server – not allowed.');
        $note = null;
        if ($html === null) {
            try { $res = Http::timeout(20)->withOptions(['allow_redirects' => ['max' => 5]])->withHeaders(['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36', 'Accept-Language' => 'en-GB,en;q=0.9'])->get($url);
                $html = $res->successful() ? $res->body() : ''; if (! $res->successful()) $note = 'The site refused to be read (' . $res->status() . ').'; }
            catch (\Throwable $e) { $html = ''; $note = 'The page could not be reached.'; }
        }
        $r = $html !== '' ? self::parse($html, $url) : ['title' => null, 'price' => null, 'currency' => null, 'pictures' => [], 'bullets' => [], 'specifics' => [], 'description' => null];
        if ($html !== '' && ! $r['title'] && ! $r['pictures']) $note = 'The site answered without the product (it may ask for a robot check) – open it yourself; the link is kept.';
        $ok = $note === null;
        $fid = (int) DB::table('product_web_finds')->insertGetId(['fk_id_ent' => $ent, 'fk_id_product' => $id, 'url' => mb_substr($url, 0, 1000), 'site' => mb_substr($host, 0, 120), 'title' => $r['title'] ? mb_substr($r['title'], 0, 500) : null,
            'price' => $r['price'], 'currency' => $r['currency'], 'read_ok' => $ok ? 1 : 0, 'note' => $note, 'created_by' => $u->id ?? null, 'created_at' => now()]);
        return $r + ['find' => $fid, 'url' => $url, 'site' => $host, 'ok' => $ok, 'note' => $note ?? 'Read. Nothing is put in the product until you press.'];
    }

    /** Title, price, pictures, bullets / item specifics, description – from JSON-LD, Open Graph, then the page's own parts (eBay, Amazon). */
    public static function parse(string $html, string $url = ''): array
    {
        $out = ['title' => null, 'price' => null, 'currency' => null, 'pictures' => [], 'bullets' => [], 'specifics' => [], 'description' => null];
        $txt = fn ($s) => trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) $s), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        $abs = function ($src) use ($url) { $src = html_entity_decode(trim((string) $src)); if ($src === '' || str_starts_with($src, 'data:')) return null; if (str_starts_with($src, '//')) return 'https:' . $src;
            if (preg_match('~^https?://~i', $src)) return $src; $b = parse_url($url); return isset($b['host']) ? 'https://' . $b['host'] . '/' . ltrim($src, '/') : null; };
        // JSON-LD Product
        if (preg_match_all('~<script[^>]+application/ld\+json[^>]*>(.*?)</script>~is', $html, $mm)) foreach ($mm[1] as $j) {
            $d = json_decode(trim($j), true); if (! is_array($d)) continue; $list = isset($d['@graph']) ? $d['@graph'] : (array_is_list($d) ? $d : [$d]);
            foreach ($list as $x) { if (! is_array($x) || ! in_array('Product', (array) ($x['@type'] ?? []), true)) continue;
                $out['title'] ??= isset($x['name']) ? $txt($x['name']) : null; $out['description'] ??= isset($x['description']) ? $txt($x['description']) : null;
                foreach ((array) ($x['image'] ?? []) as $im) if ($a = $abs(is_array($im) ? ($im['url'] ?? '') : $im)) $out['pictures'][] = $a;
                $of = $x['offers'] ?? null; if (is_array($of)) { $of = array_is_list($of) ? ($of[0] ?? []) : $of; $pr = $of['price'] ?? $of['lowPrice'] ?? null;
                    if ($pr !== null && $out['price'] === null && is_numeric(str_replace(',', '', (string) $pr))) { $out['price'] = round((float) str_replace(',', '', (string) $pr), 2); $out['currency'] = isset($of['priceCurrency']) ? strtoupper(substr((string) $of['priceCurrency'], 0, 3)) : null; } }
                foreach ((array) ($x['additionalProperty'] ?? []) as $ap) if (is_array($ap) && isset($ap['name'], $ap['value'])) $out['specifics'][$txt($ap['name'])] = $txt(is_array($ap['value']) ? implode(', ', $ap['value']) : $ap['value']); } }
        $meta = function ($k) use ($html) { foreach (["property=\"$k\"", "name=\"$k\"", "itemprop=\"$k\""] as $a) if (preg_match('~<meta[^>]+' . preg_quote($a, '~') . '[^>]+content="([^"]*)"~i', $html, $m) || preg_match('~<meta[^>]+content="([^"]*)"[^>]+' . preg_quote($a, '~') . '~i', $html, $m)) return html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'); return null; };
        $out['title'] ??= ($t = $meta('og:title')) ? $txt($t) : null;
        if (preg_match('~id="productTitle"[^>]*>(.*?)</span>~is', $html, $m)) $out['title'] = $txt($m[1]);      // Amazon
        if (preg_match('~<h1[^>]*class="[^"]*x-item-title[^"]*"[^>]*>(.*?)</h1>~is', $html, $m)) $out['title'] = $txt($m[1]);      // eBay
        if (! $out['title'] && preg_match('~<title[^>]*>(.*?)</title>~is', $html, $m)) $out['title'] = $txt($m[1]) ?: null;
        if ($out['price'] === null) { $pr = $meta('product:price:amount') ?? $meta('og:price:amount') ?? $meta('price');
            if ($pr !== null && is_numeric(str_replace(',', '', $pr))) { $out['price'] = round((float) str_replace(',', '', $pr), 2); $out['currency'] = strtoupper((string) ($meta('product:price:currency') ?? $meta('og:price:currency') ?? $meta('priceCurrency') ?? '')) ?: null; } }
        if ($out['price'] === null && preg_match('~class="a-offscreen">\s*([£$€])\s*([\d,]+\.\d{2})~u', $html, $m)) { $out['price'] = (float) str_replace(',', '', $m[2]); $out['currency'] = ['£' => 'GBP', '$' => 'USD', '€' => 'EUR'][$m[1]]; }      // Amazon
        if ($out['price'] === null && preg_match('~x-price-primary.*?(£|US \$|\$|EUR|€)\s?([\d,]+\.\d{2})~su', $html, $m)) { $out['price'] = (float) str_replace(',', '', $m[2]); $out['currency'] = ['£' => 'GBP', 'US $' => 'USD', '$' => 'USD', 'EUR' => 'EUR', '€' => 'EUR'][$m[1]] ?? null; }      // eBay
        if ($im = $meta('og:image')) if ($a = $abs($im)) array_unshift($out['pictures'], $a);
        if (preg_match_all('~"hiRes":"(https:[^"]+)"~', $html, $m)) foreach ($m[1] as $a) $out['pictures'][] = stripslashes($a);      // Amazon gallery
        if (preg_match_all('~data-zoom-src="(https://[^"]+)"~', $html, $m)) foreach ($m[1] as $a) $out['pictures'][] = $a;      // eBay gallery
        $out['pictures'] = array_slice(array_values(array_unique(array_filter($out['pictures'], fn ($p) => preg_match('~\.(jpe?g|png|webp)(\?|$)~i', $p) || str_contains($p, 'images') || str_contains($p, 'ebayimg')))), 0, 12);
        if (preg_match('~id="feature-bullets"(.*?)</ul>~is', $html, $m) && preg_match_all('~<li[^>]*>(.*?)</li>~is', $m[1], $li)) foreach ($li[1] as $b) if (($t = $txt($b)) !== '') $out['bullets'][] = mb_substr($t, 0, 500);      // Amazon
        if (preg_match_all('~ux-labels-values__labels[^>]*>(.*?)</div>\s*</div>\s*<div[^>]*ux-labels-values__values[^>]*>(.*?)</div>\s*</div>~is', $html, $m, PREG_SET_ORDER)) foreach ($m as $s) { $k = rtrim($txt($s[1]), ':'); $v = $txt($s[2]); if ($k !== '' && $v !== '') $out['specifics'][$k] = $v; }      // eBay item specifics
        $out['description'] ??= ($d = $meta('og:description') ?? $meta('description')) ? $txt($d) : null;
        $out['bullets'] = array_slice($out['bullets'], 0, 10); $out['specifics'] = array_slice($out['specifics'], 0, 30, true);
        if ($out['title'] !== null) $out['title'] = mb_substr($out['title'], 0, 300);
        return $out;
    }

    /** One part goes in, on a press: picture → vault · bullets / description → the listing text · price → kept as a competitor price. */
    public static function take(int $ent, int $id, array $in, object $u): array
    {
        $p = self::product($ent, $id); $part = (string) ($in['part'] ?? ''); $find = (int) ($in['find'] ?? 0);
        $f = $find ? DB::table('product_web_finds')->where('id', $find)->where('fk_id_product', $id)->first() : null;
        if ($part === 'picture') {
            $src = trim((string) ($in['url'] ?? '')); if (! preg_match('~^https://~i', $src)) throw new \InvalidArgumentException('Only a picture link that starts with https:// can go in.');
            if (DB::table('sys_documents as d')->join('product_assets as a', 'a.fk_id_document', '=', 'd.id')->where('a.fk_id_product', $id)->where('d.drive_url', $src)->exists()) return ['message' => 'This picture is already in the vault.'];
            $form = RecordService::formOfTable('t_product_vendors') ?: 't_product_vendors';
            $doc = Documents::add($ent, $form, $id, ['title' => mb_substr('Picture from ' . ($f->site ?? parse_url($src, PHP_URL_HOST)) . ' – ' . $p->SKU_VENDOR, 0, 200), 'type' => 'Product image', 'drive_url' => mb_substr($src, 0, 500), 'notes' => 'From the web: ' . ($f->url ?? $src)], $u);
            $hasMain = DB::table('product_assets')->where('fk_id_product', $id)->where('kind', 'IMAGE_MAIN')->exists();
            ProductVault::put($ent, $id, (int) $doc['id'], (string) ($in['kind'] ?? ($hasMain ? 'IMAGE' : 'IMAGE_MAIN')), null, $u);
            return ['message' => 'Put in the vault (' . ($hasMain ? 'Product images' : 'Main image') . ') – kept as its link.'];
        }
        if ($part === 'text') {
            $cur = ListingReady::text($ent, $id); $bul = $cur['bullets']; $desc = $cur['description'];
            if (isset($in['bullets'])) { $new = array_values(array_filter(array_map(fn ($x) => trim((string) $x), (array) $in['bullets']), fn ($x) => $x !== ''));
                if (! empty($in['add'])) { $free = array_keys(array_filter($bul, fn ($x) => trim($x) === '')); foreach ($new as $t) { if (! $free) break; $bul[array_shift($free)] = $t; } }
                else $bul = array_pad(array_slice($new, 0, 5), 5, ''); }
            if (isset($in['description'])) $desc = trim((string) $in['description']);
            $r = ListingReady::saveText($ent, $id, ['bullets' => $bul, 'description' => $desc]);
            return ['message' => 'Put in the listing text – every shop\'s listing file uses it. Change it any time on Listing readiness.'];
        }
        if ($part === 'price') {
            $f ?? throw new \InvalidArgumentException('Read the link first.'); if ($f->price === null) throw new \InvalidArgumentException('No price was read on that page.');
            DB::table('product_web_finds')->where('id', $f->id)->update(['f_price' => 1]);
            Audit::log('t_product_vendors', $id, 'UPDATE', ['competitor_price' => [null, $f->currency . ' ' . $f->price . ' · ' . $f->site]], 'Competitor price from the web', $ent);
            return ['message' => 'Kept as a competitor price beside ours, with its link and date.'];
        }
        throw new \InvalidArgumentException('Choose what to put in.');
    }
}

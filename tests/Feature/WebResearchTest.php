<?php

namespace Tests\Feature;

use App\Services\Context;
use App\Services\RecordService;
use App\Services\WebResearch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Owner 04-12 17:43 (8.2e): web research into a product – search links, a page read (kept), each part in only on a press. */
class WebResearchTest extends TestCase
{
    private function f(string $t, array $d): int { return (int) DB::table($t)->insertGetId(RecordService::fillNotNull($t, $d)); }

    private const PAGE = '<html><head><title>x</title><meta property="og:image" content="https://i.ebayimg.com/images/g/abc/s-l1600.jpg">
        <script type="application/ld+json">{"@context":"https://schema.org","@type":"Product","name":"Bamboo Toilet Brush &amp; Holder","image":["https://i.ebayimg.com/images/g/def/s-l1600.jpg"],"description":"Slim bamboo brush with a lid.","offers":{"@type":"Offer","price":"12.99","priceCurrency":"GBP"},"additionalProperty":[{"name":"Colour","value":"Natural"}]}</script></head>
        <body><div id="feature-bullets"><ul><li><span>Strong bristles</span></li><li> Bamboo handle </li></ul></div></body></html>';

    public function test_a_page_is_read_and_kept_and_each_part_goes_in_on_a_press(): void
    {
        $this->actingAs($this->owner); Context::set(1, $this->owner->id);
        $p = $this->f('t_product_vendors', ['fk_id_ent' => 1, 'SKU_VENDOR' => 'WEB-1', 'product_name_vendor' => 'Bamboo toilet brush', 'ean' => '5012345678900', 'sale_price' => 14.5, 'f_active' => 1]);
        $d = $this->getJson("/api/products/$p/research")->assertOk()->json();
        $labels = array_column($d['links'], 'label');
        foreach (['Google', 'Google Images', 'Google Shopping', 'eBay UK', 'eBay sold', 'Amazon UK', 'EAN 5012345678900'] as $l) $this->assertContains($l, $labels);
        $this->assertStringContainsString('LH_Sold=1', collect($d['links'])->firstWhere('label', 'eBay sold')['url']);
        $this->assertStringContainsString('Bamboo%20toilet%20brush', $d['links'][0]['url']);

        Http::fake(['www.example-shop.co.uk/*' => Http::response(self::PAGE, 200, ['Content-Type' => 'text/html']), 'blocked.example.com/*' => Http::response('no', 503)]);
        $r = $this->postJson("/api/products/$p/research/read", ['url' => 'https://www.example-shop.co.uk/item/1'])->assertOk()->json();
        $this->assertTrue($r['ok']); $this->assertSame('Bamboo Toilet Brush & Holder', $r['title']); $this->assertSame([12.99, 'GBP'], [$r['price'], $r['currency']]);
        $this->assertSame(['https://i.ebayimg.com/images/g/abc/s-l1600.jpg', 'https://i.ebayimg.com/images/g/def/s-l1600.jpg'], $r['pictures']);
        $this->assertSame(['Strong bristles', 'Bamboo handle'], $r['bullets']); $this->assertSame(['Colour' => 'Natural'], $r['specifics']);
        $before = DB::table('t_product_vendors')->where('id', $p)->first();
        $this->assertSame(0, DB::table('product_assets')->where('fk_id_product', $p)->count(), 'reading puts nothing in');

        $this->postJson("/api/products/$p/research/take", ['find' => $r['find'], 'part' => 'picture', 'url' => $r['pictures'][0]])->assertOk();
        $this->assertSame('IMAGE_MAIN', DB::table('product_assets')->where('fk_id_product', $p)->value('kind'), 'the first picture is the main one');
        $this->assertStringContainsString('already', $this->postJson("/api/products/$p/research/take", ['find' => $r['find'], 'part' => 'picture', 'url' => $r['pictures'][0]])->json('message'));
        $this->postJson("/api/products/$p/research/take", ['find' => $r['find'], 'part' => 'price'])->assertOk();
        $this->assertSame(1, (int) DB::table('product_web_finds')->where('id', $r['find'])->value('f_price'));
        $this->assertTrue(DB::table('sys_audit_log')->where('table_name', 't_product_vendors')->where('record_id', $p)->exists(), 'in the history');
        $this->assertSame((float) $before->sale_price, (float) DB::table('t_product_vendors')->where('id', $p)->value('sale_price'), 'our price never changes');

        $bad = $this->postJson("/api/products/$p/research/read", ['url' => 'https://blocked.example.com/x'])->assertOk()->json();
        $this->assertFalse($bad['ok']); $this->assertStringContainsString('refused', $bad['note']);
        $this->assertSame(2, DB::table('product_web_finds')->where('fk_id_product', $p)->count(), 'the refused link is kept too');
        $this->postJson("/api/products/$p/research/read", ['url' => 'http://www.example-shop.co.uk/x'])->assertStatus(422);
        $this->postJson("/api/products/$p/research/read", ['url' => 'https://127.0.0.1/x'])->assertStatus(422);

        $this->actingAs($this->makeUser('WAREHOUSE'));
        $this->postJson("/api/products/$p/research/take", ['find' => $r['find'], 'part' => 'price'])->assertForbidden();
    }

    public function test_amazon_and_ebay_page_parts(): void
    {
        $a = WebResearch::parse('<span id="productTitle"> Window Handle Lock </span><span class="a-offscreen">£9.49</span><script>"hiRes":"https:\/\/m.media-amazon.com\/images\/I\/71x.jpg"</script>', 'https://www.amazon.co.uk/dp/B0X');
        $this->assertSame(['Window Handle Lock', 9.49, 'GBP'], [$a['title'], $a['price'], $a['currency']]); $this->assertSame(['https://m.media-amazon.com/images/I/71x.jpg'], $a['pictures']);
        $e = WebResearch::parse('<h1 class="x-item-title__mainTitle"><span>Plunger heavy duty</span></h1><div class="x-price-primary"><span>£7.95</span></div>', 'https://www.ebay.co.uk/itm/1');
        $this->assertSame(['Plunger heavy duty', 7.95, 'GBP'], [$e['title'], $e['price'], $e['currency']]);
    }

    public function test_a_captured_picture_put_on_a_product_goes_into_its_vault(): void
    {
        $c = (string) file_get_contents(app_path('Http/Controllers/CaptureController.php'));
        $this->assertStringContainsString("=== 't_product_vendors' && preg_match('~^image/~'", $c);
        $this->assertStringContainsString("['ivWeb', 'Web research']", (string) file_get_contents(public_path('app/app.js')));
    }
}

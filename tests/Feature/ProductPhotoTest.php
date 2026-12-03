<?php

namespace Tests\Feature;

use App\Services\ProductPhoto;
use App\Services\RecordService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 03-12 19:23: a product without a picture of its own shows the twin SKU's (same ASIN) or its family's. */
class ProductPhotoTest extends TestCase
{
    private function p(string $sku, array $x = []): int { return (int) DB::table('t_product_vendors')->insertGetId(RecordService::fillNotNull('t_product_vendors', $x + ['fk_id_ent' => 1, 'SKU_VENDOR' => $sku, 'product_name_vendor' => $sku, 'f_active' => 1])); }
    private function l(int $p, string $asin, int $shop): void { DB::table('t_product_listings')->insert(RecordService::fillNotNull('t_product_listings', ['fk_id_ent' => 1, 'fk_id_product' => $p, 'fk_id_branch' => $shop, 'fk_id_marketplace' => 1, 'asin' => $asin, 'marketplace_sku' => "S$p", 'status' => 'ACTIVE', 'f_active' => 1])); }

    public function test_own_then_same_asin_then_family(): void
    {
        $own = $this->p('PP-OWN', ['product_img' => 'https://img.example/own.jpg']); $twinA = $this->p('PP-TWIN-A'); $twinB = $this->p('PP-TWIN-B', ['product_img' => 'https://img.example/twin.jpg']);
        $this->l($twinA, 'B0PPTWIN01', 901); $this->l($twinB, 'B0PPTWIN01', 902);
        $par = $this->p('PP-PARENT', ['f_parent' => 2]); $k1 = $this->p('PP-K1', ['f_parent' => 3, 'f_id_parent' => $par]); $k2 = $this->p('PP-K2', ['f_parent' => 3, 'f_id_parent' => $par, 'product_img' => 'https://img.example/k2.jpg']); $none = $this->p('PP-NONE');
        DB::table('t_product_vendors_images')->insert(RecordService::fillNotNull('t_product_vendors_images', ['fk_id_product_vendors' => $own, 'fk_id_marketplace' => 1, 'image_url' => 'https://img.example/list1.jpg', 'f_main' => 1, 'sort_no' => 1]));
        $m = ProductPhoto::map([$own, $twinA, $twinB, $par, $k1, $k2, $none]);
        $this->assertSame(['https://img.example/list1.jpg', 'https://img.example/twin.jpg', 'https://img.example/twin.jpg', 'https://img.example/k2.jpg', 'https://img.example/k2.jpg', 'https://img.example/k2.jpg'], [$m[$own], $m[$twinA], $m[$twinB], $m[$par], $m[$k1], $m[$k2]]);
        $this->assertArrayNotHasKey($none, $m); $this->assertNull(ProductPhoto::of($none));
    }
}

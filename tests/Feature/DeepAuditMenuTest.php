<?php

namespace Tests\Feature;

use App\Http\Controllers\AppController;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Deep audit 04-12 (menu): a built screen never shows as "Coming soon", and each menu line opens its own screen. */
class DeepAuditMenuTest extends TestCase
{
    public function test_every_menu_line_with_an_address_opens_it_and_dispatch_lines_open_their_own_tab(): void
    {
        $rows = DB::table('sidebar_modules')->where('e_status', 'ACTIVE')->get()->keyBy('screen_no');
        foreach (['3.19' => '#/sourcing-reports', '4.16' => '#/warehouse-mode', '4.17' => '#/putaway', '4.18' => '#/inbound', '4.19' => '#/stock-alerts', '7.8' => '#/lost-parcels', '17.30' => '#/settings/sourcing', '17.31' => '#/settings/warehouse', '6.10' => '#/gen1',
            '7.1' => '#/orders', '7.2' => '#/work?tab=pick', '7.3' => '#/work?tab=pack', '7.5' => '#/work?tab=handover', '8.3' => '#/customers', '5.8' => '#/not-listed'] as $no => $route) $this->assertSame($route, AppController::routeOf($rows[$no]), "menu line $no");
        $this->assertSame('#/label-designer', AppController::routeOf(DB::table('sidebar_modules')->where('module_key', 'M_LABEL_DESIGNER')->first()));
        $soon = []; foreach (DB::table('sidebar_modules')->where('e_status', 'ACTIVE')->whereNotNull('parent_id')->get() as $m) if (str_starts_with(AppController::routeOf($m), '#/screen/') && str_starts_with((string) $m->url, '#/') && ! str_starts_with((string) $m->url, '#/screen/')) $soon[] = $m->module_name;
        $this->assertSame([], $soon, 'no built screen is shown as "Coming soon"');
    }
}

<?php

use App\Http\Controllers\AppController;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BuyingController;
use App\Http\Controllers\CloseController;
use App\Http\Controllers\ConnectController;
use App\Http\Controllers\MoneyController;
use App\Http\Controllers\OrdersController;
use App\Http\Controllers\PartnerController;
use App\Http\Controllers\PrintController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\StockController;
use App\Http\Controllers\WorkController;
use App\Http\Middleware\SetContext;
use Illuminate\Support\Facades\Route;

Route::get('/login', [AuthController::class, 'form'])->name('login');
Route::post('/login', [AuthController::class, 'login']);
Route::get('/login/wait', [AuthController::class, 'waitForm']);      // owner 06-12 login approval
Route::get('/login/wait/state', [AuthController::class, 'waitState'])->middleware('throttle:60,1');
Route::post('/login/wait/again', [AuthController::class, 'waitAgain'])->middleware('throttle:6,1');
Route::get('/login/code', [AuthController::class, 'codeForm']);
Route::post('/login/code', [AuthController::class, 'code']);
Route::get('/login/setup', [AuthController::class, 'setupForm']);      // Phase 9.6 two-step set up once
Route::post('/login/setup', [AuthController::class, 'setup']);
Route::get('/login/recovery', [AuthController::class, 'recovery']);
Route::post('/login/passkey/options', [AuthController::class, 'passkeyOptions'])->middleware('throttle:20,1');      // Phase 9.7 fingerprint as the second step
Route::post('/login/passkey', [AuthController::class, 'passkey'])->middleware('throttle:20,1');
Route::post('/login/passkey-first/options', [AuthController::class, 'passkeyFirstOptions'])->middleware('throttle:20,1');      // owner 19-12 22:03: fingerprint / face alone
Route::post('/login/passkey-first', [AuthController::class, 'passkeyFirst'])->middleware('throttle:20,1');
Route::post('/push/act/{token}', fn (string $token) => response()->json(\App\Services\PushActions::act($token)))->where('token', '[a-f0-9]{40}')->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class])->middleware('throttle:30,1');      // owner 19-12 22:12: a button on the phone notification (one-time key)
Route::post('/logout', [AuthController::class, 'logout']);
Route::post('/signup', [AuthController::class, 'signup'])->middleware('throttle:5,10');
Route::get('/signup/confirm/{token}', [AuthController::class, 'signupConfirm'])->where('token', '[a-f0-9]{48}')->middleware('throttle:20,10');      // owner 19-12 19:38: a person makes his own login
Route::get('/practice-enter', [AuthController::class, 'practiceEnter'])->middleware('throttle:20,10');      // owner 20-12: the practice copy opened from the real tool
Route::post('/login/link', [AuthController::class, 'linkAsk'])->middleware('throttle:5,10');      // owner 20-12 13:08: sign-in without a password – a one-time link
Route::get('/login/link/{token}', [AuthController::class, 'linkOpen'])->where('token', '[0-9a-f]{48}')->middleware('throttle:20,10');
Route::get('/forgot', [AuthController::class, 'forgotForm']);      // R-G_CORE-65
Route::post('/forgot', [AuthController::class, 'forgot'])->middleware('throttle:5,10');
Route::get('/reset/{token}', [AuthController::class, 'resetForm'])->where('token', '[0-9a-f]{48}');
Route::post('/reset/{token}', [AuthController::class, 'reset'])->where('token', '[0-9a-f]{48}')->middleware('throttle:10,10');
// print helper on the packing PC: no sign-in, its own token (connection PRINT_AGENT)
Route::get('/print-agent/next', [\App\Http\Controllers\PrintController::class, 'agentNext'])->middleware('throttle:240,1');
// Share to MoreOrderz (owner 27-11): the phone app's service worker takes the shared files; this answers only when it is not installed yet – nothing is kept without sign-in
Route::post('/agent-log', function (\Illuminate\Http\Request $r) {      // owner 05-12 03:22: the phone agent's own report – steps and errors only
    $rows = array_slice((array) $r->input('events', []), 0, 60); $n = 0;
    foreach ($rows as $e) { if (! is_array($e) || empty($e['event'])) continue; $n++;
        \Illuminate\Support\Facades\DB::table('sys_agent_log')->insert(['install' => mb_substr((string) $r->input('install', '?'), 0, 40), 'ver' => mb_substr((string) $r->input('ver', ''), 0, 12), 'model' => mb_substr((string) $r->input('model', ''), 0, 60), 'android' => mb_substr((string) $r->input('android', ''), 0, 12),
            'event' => mb_substr((string) $e['event'], 0, 40), 'ok' => ! array_key_exists('ok', $e) || (bool) $e['ok'], 'detail' => mb_substr((string) ($e['detail'] ?? ''), 0, 1000), 'created_at' => now()]); }
    return ['kept' => $n];
})->middleware('throttle:120,1,agentlog');
// owner 06-12 04:32: Meta needs a public privacy policy and data deletion page before the WhatsApp app can be published (nothing private on them)
Route::get('/privacy', fn () => view('legal', ['page' => 'privacy', 'title' => 'Privacy policy', 'updated' => '6 December 2026']));
Route::get('/data-deletion', fn () => view('legal', ['page' => 'deletion', 'title' => 'Data deletion', 'updated' => '6 December 2026']));
Route::get('/android-version', fn () => \App\Http\Controllers\DeviceController::androidReleased())->middleware('throttle:60,1');      // owner 04-12 23:48: the phone agent asks if it is up to date (nothing private)
Route::post('/share-in', fn () => redirect('/#/capture?share=missed'))->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class])->middleware('throttle:30,1');
Route::post('/print-agent/{id}/done', [\App\Http\Controllers\PrintController::class, 'agentDone'])->whereNumber('id')->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class])->middleware('throttle:240,1');
// WhatsApp webhook: no sign-in, no CSRF; only bodies signed with the app secret of a WhatsApp connection are read
// R-B_SOURCING-64 supplier link without login: one record, one purpose; unknown / expired / revoked links answer 410
Route::get('/v/{id}-{sig}.{ext}', [\App\Http\Controllers\ShareController::class, 'vaultPicture'])->where(['id' => '[0-9]+', 'sig' => '[a-f0-9]{32}', 'ext' => '[a-z]{3,4}'])->middleware('throttle:120,1');      // owner 27-11 a vault picture without a login
Route::get('/s/{token}', [\App\Http\Controllers\ShareController::class, 'page'])->where('token', '[a-f0-9]{64}')->middleware('throttle:60,1');
Route::get('/s/{token}/file/{id}', [\App\Http\Controllers\ShareController::class, 'file'])->where('token', '[a-f0-9]{64}')->whereNumber('id')->middleware('throttle:60,1');
Route::post('/s/{token}/{action}', [\App\Http\Controllers\ShareController::class, 'act'])->where('token', '[a-f0-9]{64}')->whereIn('action', ['accept', 'change', 'photos', 'date', 'upload'])->middleware('throttle:20,1');
Route::get('/wa/inbound', [ConnectController::class, 'waVerify']);
// Owner 26-11 20:08: MY TOOL direct link (Bearer link key, no session, CORS) – MY TOOL docs/moreorderz-link.md
Route::options('/api/mytool/{any}', [\App\Http\Controllers\MyToolLinkController::class, 'preflight'])->where('any', 'hello|receive|send')->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class]);
Route::get('/api/mytool/hello', [\App\Http\Controllers\MyToolLinkController::class, 'hello'])->middleware('throttle:60,1');
Route::post('/api/mytool/receive', [\App\Http\Controllers\MyToolLinkController::class, 'receive'])->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class])->middleware('throttle:30,1');
Route::get('/api/mytool/send', [\App\Http\Controllers\MyToolLinkController::class, 'send'])->middleware('throttle:30,1');
// THE BIG PLAN 2.0: one press, once – a phone / the Chrome extension links itself (start → the person presses Allow in the tool → claim); then the device door with its own key
Route::options('/api/device/{any}', [\App\Http\Controllers\DeviceController::class, 'preflight'])->where('any', 'start|claim|me|rotate|undo.*|capture.*');      // CSRF: the outside doors are listed in bootstrap/app.php
Route::post('/api/device/start', [\App\Http\Controllers\DeviceController::class, 'start'])->middleware('throttle:10,1,dv-start');
Route::post('/api/device/claim', [\App\Http\Controllers\DeviceController::class, 'claim'])->middleware('throttle:90,1,dv-claim');
Route::post('/device/session', [\App\Http\Controllers\DeviceController::class, 'session'])->middleware('throttle:20,1,dv-session');
Route::middleware([\App\Http\Middleware\DeviceAuth::class, 'throttle:240,1,dv-door'])->group(function () {
    Route::get('/api/device/me', [\App\Http\Controllers\DeviceController::class, 'me']);
    Route::get('/api/device/now', [\App\Http\Controllers\DeviceController::class, 'now']);      // owner 24-12: the phone agent shows what needs him on top of any app
    Route::post('/api/device/rotate', [\App\Http\Controllers\DeviceController::class, 'rotate']);
    Route::post('/api/device/undo/{id}', [AdminController::class, 'undo'])->whereNumber('id');      // THE BIG PLAN 2.3: Undo right after Do it, in the extension too
    // THE BIG PLAN 2.1: the capture screen through the device door (phone, Chrome extension)
    Route::get('/api/device/capture/kinds', [\App\Http\Controllers\CaptureController::class, 'kinds']); Route::get('/api/device/capture/find', [\App\Http\Controllers\CaptureController::class, 'find']); Route::get('/api/device/capture/docs', [\App\Http\Controllers\CaptureController::class, 'docs']);
    Route::post('/api/device/capture', [\App\Http\Controllers\CaptureController::class, 'take']); Route::post('/api/device/capture/{id}/text', [\App\Http\Controllers\CaptureController::class, 'text'])->whereNumber('id');
    Route::post('/api/device/capture/{id}/back', [\App\Http\Controllers\CaptureController::class, 'back'])->whereNumber('id');      // owner 25-12: sent by mistake
    Route::post('/api/device/capture/{id}/place', [\App\Http\Controllers\CaptureController::class, 'place'])->whereNumber('id'); Route::post('/api/device/capture/{id}/add', [\App\Http\Controllers\CaptureController::class, 'add'])->whereNumber('id');
});
Route::post('/wa/inbound', [ConnectController::class, 'waInbound'])->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class])->middleware('throttle:120,1');

Route::middleware(['auth', SetContext::class, \App\Http\Middleware\ExportWatch::class])->group(function () {
    Route::get('/practice-go', [AuthController::class, 'practiceGo']);      // owner 20-12: open the practice copy without a second password      // Phase 9.8 exports watched
    Route::get('/', [AppController::class, 'shell']);
    // short links for messages (old tool: My, T): after sign-in the person lands on the task list / the task
    Route::get('/my', fn () => redirect('/#/tasks'));
    Route::get('/t/{id}', fn (int $id) => redirect('/#/task/' . $id))->whereNumber('id');
    Route::get('/r/{n}', [AppController::class, 'shortLink'])->whereNumber('n');
    Route::get('/connect/google-drive/start', [AdminController::class, 'driveStart']);      // Phase 10.4 the Owner signs in at Google himself
    Route::get('/connect/google-drive/back', [AdminController::class, 'driveBack']);
    Route::get('/connect/google-mail/start', [AdminController::class, 'mailStart']);      // owner 19-12: the company mailbox, read only – the Owner signs in at Google himself
    Route::get('/connect/google-mail/back', [AdminController::class, 'mailBack']);      // MR-0089 a short link of any record: after the sign-in (WhatsApp code when set) it opens the record
    Route::prefix('api')->group(function () {
        Route::get('boot', [AppController::class, 'boot']);
        Route::post('company', [AppController::class, 'company']);
        Route::get('form/{key}', [AppController::class, 'form']);
        Route::get('form/{key}/live', [AppController::class, 'formLive']);
        Route::post('form/{key}/calc', [AppController::class, 'formCalc']);
        Route::get('people/{id}/jobs', [AppController::class, 'jobs'])->whereNumber('id');
        Route::get('products/{id}/research', [AppController::class, 'webResearch'])->whereNumber('id');      // 8.2e
        Route::post('products/{id}/research/read', [AppController::class, 'webRead'])->whereNumber('id')->middleware('throttle:30,1,webread');
        Route::post('products/{id}/research/take', [AppController::class, 'webTake'])->whereNumber('id');
        Route::get('devices/agent-log', fn () => (\Illuminate\Support\Facades\Auth::user()->role_code ?? '') === 'OWNER' ? ['rows' => \Illuminate\Support\Facades\DB::table('sys_agent_log')->orderByDesc('id')->limit(60)->get()] : response()->json(['message' => 'Owner only'], 403));      // the phone agent's own report
        Route::get('people-hub', [AppController::class, 'peopleHub']);      // 8.2c
        Route::get('companies/{id}/hub', [AppController::class, 'companyHub'])->whereNumber('id');
        Route::get('people/{id}/security-questions', [AppController::class, 'securityHealth'])->whereNumber('id');
        Route::match(['get', 'post'], 'people/{id}/access', [AdminController::class, 'personAccess'])->whereNumber('id');      // R-C-44
        Route::get('parties', [AppController::class, 'parties']);      // R-C-1
        Route::get('shops/{id}/kit', [AppController::class, 'shopKit'])->whereNumber('id');      // R-C-30
        Route::get('people/external', [AppController::class, 'externalList']);      // R-C-19
        Route::get('mytool-link', [\App\Http\Controllers\MyToolLinkController::class, 'page']);
        Route::post('mytool-link', [\App\Http\Controllers\MyToolLinkController::class, 'saveSettings']);
        Route::post('mytool-link/key', [\App\Http\Controllers\MyToolLinkController::class, 'makeKey']);
        Route::post('mytool-link/revoke', [\App\Http\Controllers\MyToolLinkController::class, 'revoke']);
        Route::post('mytool-link/apply', [\App\Http\Controllers\MyToolLinkController::class, 'apply']);
        Route::post('mytool-import', [\App\Http\Controllers\CoreExtrasController::class, 'mytool']);      // owner 26-11 MY TOOL purchase history
        Route::get('guide-now', [\App\Http\Controllers\CoreExtrasController::class, 'guideNow']);      // owner 26-11 20:14
        Route::get('inspect/{key}/{id}', [\App\Http\Controllers\CoreExtrasController::class, 'inspect'])->whereNumber('id');      // MR-0941
        Route::get('lineage/{key}/{id}', [\App\Http\Controllers\CoreExtrasController::class, 'lineage'])->whereNumber('id');      // MR-1539
        Route::get('docs/{key}/{id}', [\App\Http\Controllers\CoreExtrasController::class, 'docs'])->whereNumber('id'); Route::post('docs/{key}/{id}', [\App\Http\Controllers\CoreExtrasController::class, 'docAdd'])->whereNumber('id');      // MR-1266 / MR-1418
        Route::post('doc/{doc}', [\App\Http\Controllers\CoreExtrasController::class, 'docEdit'])->whereNumber('doc'); Route::post('doc/{doc}/version', [\App\Http\Controllers\CoreExtrasController::class, 'docVersion'])->whereNumber('doc'); Route::post('doc/{doc}/remove', [\App\Http\Controllers\CoreExtrasController::class, 'docRemove'])->whereNumber('doc');
        Route::post('practice-company', [\App\Http\Controllers\CoreExtrasController::class, 'sandbox']);      // MR-1541
        Route::get('practice/files', [\App\Http\Controllers\CoreExtrasController::class, 'practiceFiles']);      // owner 18-12: real files into the practice copy only
        Route::post('practice/drop', [\App\Http\Controllers\CoreExtrasController::class, 'practiceDrop']);
        Route::post('practice/load-ebay', [\App\Http\Controllers\CoreExtrasController::class, 'practiceLoadEbay']);
        Route::post('practice/buy-notes', [\App\Http\Controllers\CoreExtrasController::class, 'practiceBuyNotes']);
        Route::post('practice/load-audit', [\App\Http\Controllers\CoreExtrasController::class, 'practiceLoadAudit']);
        Route::get('mail', [\App\Http\Controllers\CoreExtrasController::class, 'mail']);
        Route::post('mail/pull', [\App\Http\Controllers\CoreExtrasController::class, 'mailPull']);
        Route::get('marks', [\App\Http\Controllers\CoreExtrasController::class, 'marks']); Route::post('marks', [\App\Http\Controllers\CoreExtrasController::class, 'markPut']); Route::post('marks/{id}/done', [\App\Http\Controllers\CoreExtrasController::class, 'markDone'])->whereNumber('id');      // owner 20-12: highlight / right-wrong / notes on any screen
        Route::post('value-uses', [\App\Http\Controllers\CoreExtrasController::class, 'valueUses']); Route::post('value-replace', [\App\Http\Controllers\CoreExtrasController::class, 'valueReplace']);      // owner 20-12 04:18: the same e-mail / phone / SKU elsewhere – here only, everywhere or chosen
        Route::get('rates-on', [\App\Http\Controllers\CoreExtrasController::class, 'ratesOn']);      // owner 20-12: the calculator & converter and the calendar use the rate of the date
        Route::get('partner-capital', [\App\Http\Controllers\CoreExtrasController::class, 'pcPage']);      // owner 20-12: partner capital by ventures
        Route::post('partner-capital/venture/{id?}', [\App\Http\Controllers\CoreExtrasController::class, 'pcVenture'])->whereNumber('id');
        Route::post('partner-capital/member/{id?}', [\App\Http\Controllers\CoreExtrasController::class, 'pcMember'])->whereNumber('id');
        Route::post('partner-capital/event', [\App\Http\Controllers\CoreExtrasController::class, 'pcEvent']);
        Route::post('partner-capital/event/{id}/reverse', [\App\Http\Controllers\CoreExtrasController::class, 'pcReverse'])->whereNumber('id');
        Route::post('partner-capital/venture/{id}/pull', [\App\Http\Controllers\CoreExtrasController::class, 'pcPull'])->whereNumber('id');
        Route::post('partner-capital/product/{id?}', [\App\Http\Controllers\CoreExtrasController::class, 'pcProduct'])->whereNumber('id');
        Route::post('partner-capital/cash', [\App\Http\Controllers\CoreExtrasController::class, 'pcCash']);      // owner 20-12: the pool's cash watch
        Route::post('partner-capital/cash/{id}/reverse', [\App\Http\Controllers\CoreExtrasController::class, 'pcCashReverse'])->whereNumber('id');
        Route::post('partner-capital/cash/{id}/mark', [\App\Http\Controllers\CoreExtrasController::class, 'pcCashMark'])->whereNumber('id');
        Route::post('partner-capital/venture/{id}/bank', [\App\Http\Controllers\CoreExtrasController::class, 'pcBank'])->whereNumber('id');
        Route::post('partner-capital/venture/{id}/fund', [\App\Http\Controllers\CoreExtrasController::class, 'pcFund'])->whereNumber('id');
        Route::post('partner-capital/owner-sales/pull', [\App\Http\Controllers\CoreExtrasController::class, 'pcOwnerPull']);
        Route::post('partner-capital/owner-sales', [\App\Http\Controllers\CoreExtrasController::class, 'pcOwnerSale']);
        Route::post('partner-capital/product/{id}/treatment', [\App\Http\Controllers\CoreExtrasController::class, 'pcTreatment'])->whereNumber('id');
        Route::post('partner-capital/party', [\App\Http\Controllers\CoreExtrasController::class, 'pcParty']);
        Route::post('partner-capital/what-if/clear', [\App\Http\Controllers\CoreExtrasController::class, 'pcWhatIfClear']);
        Route::post('partner-capital/shared-cost', [\App\Http\Controllers\CoreExtrasController::class, 'pcSplit']);      // owner 20-12: one bill, many ventures
        Route::get('partner-capital/holdings', [\App\Http\Controllers\CoreExtrasController::class, 'phShow']);      // owner 23-12: where the partners' goods and money are
        Route::post('partner-capital/holdings', [\App\Http\Controllers\CoreExtrasController::class, 'phAdd']);
        Route::post('partner-capital/holdings/{id}/reverse', [\App\Http\Controllers\CoreExtrasController::class, 'phReverse'])->whereNumber('id');
        Route::post('partner-capital/holdings/pull/{id}', [\App\Http\Controllers\CoreExtrasController::class, 'phPull'])->whereNumber('id');
        Route::get('partner-capital/people', [\App\Http\Controllers\CoreExtrasController::class, 'ppShow']);      // owner 23-12: people's % and salary by account, and expenses
        Route::get('partner-capital/courier', [\App\Http\Controllers\CoreExtrasController::class, 'ppCourier']);      // owner 23-12 18:06: the courier account from the mailbox
        Route::post('partner-capital/courier/file', [\App\Http\Controllers\CoreExtrasController::class, 'ppCourierFile']);
        Route::get('partner-capital/export', [\App\Http\Controllers\CoreExtrasController::class, 'peFile']);      // owner 23-12 23:45: everything in one Excel file
        Route::get('partner-capital/bleeding', [\App\Http\Controllers\CoreExtrasController::class, 'pbShow']);      // owner 23-12 23:00: profit, bleeding and expenses
        Route::post('partner-capital/bleeding/{what}', [\App\Http\Controllers\CoreExtrasController::class, 'pbDo'])->whereIn('what', ['item', 'loss', 'out-item', 'out-loss', 'pull', 'rate']);
        Route::get('partner-capital/periods', [\App\Http\Controllers\CoreExtrasController::class, 'ppPeriods']);
        Route::post('partner-capital/people/do/{what}/{id?}', [\App\Http\Controllers\CoreExtrasController::class, 'ppDo'])->whereIn('what', ['person', 'rule', 'preview', 'cost', 'figure', 'figures', 'out-rule', 'out-cost', 'out-adjust', 'adjust', 'cost-state', 'book', 'check', 'courier-read', 'courier-account', 'courier-price', 'courier-line', 'close-preview', 'close', 'open'])->whereNumber('id');
        Route::post('partner-capital/snapshot', [\App\Http\Controllers\CoreExtrasController::class, 'pcSnapshot']);
        Route::get('push/key', [\App\Http\Controllers\CoreExtrasController::class, 'pushKey']);
        Route::post('push/on', [\App\Http\Controllers\CoreExtrasController::class, 'pushOn']);
        Route::post('push/off', [\App\Http\Controllers\CoreExtrasController::class, 'pushOff']);
        Route::post('mail/history', [\App\Http\Controllers\CoreExtrasController::class, 'mailHistory']);
        Route::post('mail/tick', [\App\Http\Controllers\CoreExtrasController::class, 'mailTick']);
        Route::get('mail/{id}/body', [\App\Http\Controllers\CoreExtrasController::class, 'mailBody'])->whereNumber('id');
        Route::post('mail/rule/{id?}', [\App\Http\Controllers\CoreExtrasController::class, 'mailRule'])->whereNumber('id');
        Route::post('mail/{id}/done', [\App\Http\Controllers\CoreExtrasController::class, 'mailDone'])->whereNumber('id');
        Route::post('mail/{id}/link', [\App\Http\Controllers\CoreExtrasController::class, 'mailLink'])->whereNumber('id');
        Route::post('mail/{id}/junk', [\App\Http\Controllers\CoreExtrasController::class, 'mailJunk'])->whereNumber('id');
        Route::get('va-scores', [\App\Http\Controllers\CoreExtrasController::class, 'vaScores']);
        Route::get('va-scores/chase', [\App\Http\Controllers\CoreExtrasController::class, 'vaChase']);
        Route::post('close/lock-all-clean', [\App\Http\Controllers\CoreExtrasController::class, 'lockAllClean']);
        Route::get('sku-centre', [\App\Http\Controllers\CoreExtrasController::class, 'skuCentre']);      // owner 18-12: the SKU centre – one product, the SKU of every place, batches
        Route::get('sku-centre/problems', [\App\Http\Controllers\CoreExtrasController::class, 'skuCentreProblems']);
        Route::post('sku-centre/fill', [\App\Http\Controllers\CoreExtrasController::class, 'skuCentreFill']);
        Route::post('sku-centre/sheet', [\App\Http\Controllers\CoreExtrasController::class, 'skuCentreSheet']);      // a SKU sheet checked against the centre: found / new / written twice
        Route::get('sku-centre/codes', [\App\Http\Controllers\CoreExtrasController::class, 'skuCodes']);      // owner 22:49: what the letters in front of a SKU mean
        Route::post('sku-centre/codes', [\App\Http\Controllers\CoreExtrasController::class, 'skuCodesSave']);
        Route::post('sku-centre/sheet/opening', [\App\Http\Controllers\CoreExtrasController::class, 'skuSheetOpening']);
        Route::post('sku-centre/sheet/decide', [\App\Http\Controllers\CoreExtrasController::class, 'skuSheetDecide']);
        Route::post('accounts-register/{id}/same-as/{into}', [\App\Http\Controllers\CoreExtrasController::class, 'acctMerge'])->whereNumber('id')->whereNumber('into');
        Route::get('sku-centre/scan', [\App\Http\Controllers\CoreExtrasController::class, 'skuScan']);      // owner 19-12: our SKUs found in every sheet; outside products get our own SKU
        Route::post('sku-centre/scan', [\App\Http\Controllers\CoreExtrasController::class, 'skuScanDecide']);
        Route::post('sku-centre/check', [\App\Http\Controllers\CoreExtrasController::class, 'skuCentreCheck']);
        Route::get('sku-centre/{id}/suggest/{shop}', [\App\Http\Controllers\CoreExtrasController::class, 'skuCentreSuggest'])->whereNumber('id')->whereNumber('shop');
        Route::post('sku-centre/{id}/add', [\App\Http\Controllers\CoreExtrasController::class, 'skuCentreAdd'])->whereNumber('id');
        Route::post('accounts-register/sheet', [\App\Http\Controllers\CoreExtrasController::class, 'acctSheet']);      // owner 18-12 18:41: his accounts sheet → the register and its Locker
        Route::get('accounts-register/{id}/lines', [\App\Http\Controllers\CoreExtrasController::class, 'acctLines'])->whereNumber('id');
        Route::post('accounts-register/line/{id}/open', [\App\Http\Controllers\CoreExtrasController::class, 'acctOpen'])->whereNumber('id');
        Route::get('accounts-register', [\App\Http\Controllers\CoreExtrasController::class, 'acctRegister']);      // owner 18-12: the Accounts register (stage 1)
        Route::post('accounts-register/from-shops', [\App\Http\Controllers\CoreExtrasController::class, 'acctRegisterFromShops']);
        Route::post('accounts-register/{id}', [\App\Http\Controllers\CoreExtrasController::class, 'acctRegisterSave'])->whereNumber('id');
        Route::post('accounts-register/{id}/bank', [\App\Http\Controllers\CoreExtrasController::class, 'acctRegisterBank'])->whereNumber('id');
        Route::post('accounts-register/bank-change/{id}', [\App\Http\Controllers\CoreExtrasController::class, 'acctRegisterDecide'])->whereNumber('id');
        Route::post('practice/load-money', [\App\Http\Controllers\CoreExtrasController::class, 'practiceLoadMoney']);
        Route::get('intake', [\App\Http\Controllers\IntakeController::class, 'index']);      // owner 26-11 22:28 the one importer
        Route::post('intake', [\App\Http\Controllers\IntakeController::class, 'take'])->middleware('throttle:60,1');
        Route::post('intake/{id}', [\App\Http\Controllers\IntakeController::class, 'decide'])->whereNumber('id');
        Route::post('intake/{id}/again', [\App\Http\Controllers\IntakeController::class, 'again'])->whereNumber('id');
        Route::get('intake/{id}/file', [\App\Http\Controllers\IntakeController::class, 'file'])->whereNumber('id');
        Route::get('intake/{id}/desk', [\App\Http\Controllers\IntakeController::class, 'desk'])->whereNumber('id');      // owner 11-12 12:50 the document desk
        Route::get('intake/{id}/grid', [\App\Http\Controllers\IntakeController::class, 'grid'])->whereNumber('id');      // owner 24-12 the Excel as a table beside its form
        Route::post('file-look', [\App\Http\Controllers\IntakeController::class, 'look'])->middleware('throttle:60,1');      // owner 24-12 the file beside what was understood, before its importer
        Route::get('intake/{id}/all', [\App\Http\Controllers\IntakeController::class, 'all'])->whereNumber('id'); Route::post('intake/{id}/all', [\App\Http\Controllers\IntakeController::class, 'allSave'])->whereNumber('id');      // owner 24-12 one Save
        Route::post('intake/{id}/desk', [\App\Http\Controllers\IntakeController::class, 'deskSave'])->whereNumber('id');
        Route::post('import/recommend', [\App\Http\Controllers\CoreExtrasController::class, 'importRecommend']);      // MR-1262
        Route::get('fee-check', [\App\Http\Controllers\CoreExtrasController::class, 'feeCheck']); Route::get('fee-check/proof', [\App\Http\Controllers\CoreExtrasController::class, 'feeProof']);      // MR-1536
        Route::get('whats-new', [\App\Http\Controllers\CoreExtrasController::class, 'whatsNew']); Route::post('whats-new/flag', [\App\Http\Controllers\CoreExtrasController::class, 'featureSet']);      // MR-1542
        Route::get('return-abuse', [\App\Http\Controllers\CoreExtrasController::class, 'returnAbuse']); Route::get('return-abuse/check/{sale}', [\App\Http\Controllers\CoreExtrasController::class, 'returnAbuseCheck'])->whereNumber('sale');      // MR-1544
        Route::get('roadmap', function (\Illuminate\Http\Request $r) {      // owner 26-11 23:23 the one list of everything: done / building / next / discussed
            abort_unless(in_array($r->user()->role_code, ['OWNER', 'PARTNER', 'MANAGER'], true), 403, 'This page is for the Owner, partners and managers.');
            $f = base_path('docs/ROADMAP.md'); return ['text' => is_file($f) ? (string) file_get_contents($f) : '', 'updated' => is_file($f) ? date('Y-m-d H:i', filemtime($f)) : null];
        });
        Route::get('inventory', [\App\Http\Controllers\InventoryController::class, 'index']);      // owner 26-11 23:14 the inventory screen
        Route::get('partner-view', [\App\Http\Controllers\PartnerViewController::class, 'index']);      // owner 26-11 23:19 each partner's whole account
        Route::get('partner-view/{acc}', [\App\Http\Controllers\PartnerViewController::class, 'show'])->whereNumber('acc');
        Route::get('inventory/fba', [\App\Http\Controllers\InventoryController::class, 'fbaRecon']);      // inventory (d) FBA report vs ledger
        Route::get('short-link', [AppController::class, 'shortLinkOf']);      // MR-0089
        Route::get('inventory-setup', [\App\Http\Controllers\InventoryController::class, 'setup']);      // R-D-45
        Route::post('inventory-setup/{kind}', [\App\Http\Controllers\InventoryController::class, 'setupReason'])->where('kind', 'adjust|price');
        Route::get('product/{id}/purchases', [\App\Http\Controllers\InventoryController::class, 'purchases'])->whereNumber('id');      // R-D-42
        Route::get('vault/{id}', [\App\Http\Controllers\InventoryController::class, 'vault'])->whereNumber('id');      // owner 27-11 02:31 the product's vault
        Route::post('vault/asset/{id}', [\App\Http\Controllers\InventoryController::class, 'vaultAsset'])->whereNumber('id');
        Route::get('packaging/product/{id}', [\App\Http\Controllers\InventoryController::class, 'packaging'])->whereNumber('id');      // owner 27-11 02:31
        Route::get('packaging/po/{id}', [\App\Http\Controllers\InventoryController::class, 'packagingPo'])->whereNumber('id');
        Route::get('stock-send', [\App\Http\Controllers\InventoryController::class, 'stockSend']);      // owner 24-12: stock to the marketplaces
        Route::get('stock-send/{shop}', [\App\Http\Controllers\InventoryController::class, 'stockSendShop'])->whereNumber('shop');
        Route::post('stock-send/stop', [\App\Http\Controllers\InventoryController::class, 'stockSendStop']);
        Route::post('stock-send/{shop}', [\App\Http\Controllers\InventoryController::class, 'stockSendAct'])->whereNumber('shop');
        Route::get('inventory/shop-check', [\App\Http\Controllers\InventoryController::class, 'shopCheck']);      // inventory (d) each shop's quantity vs available
        Route::get('inventory/families', [\App\Http\Controllers\InventoryController::class, 'families']);      // owner 03-12 one family, one parent
        Route::post('inventory/families/group', [\App\Http\Controllers\InventoryController::class, 'familyGroup']);
        Route::post('inventory/families/ungroup', [\App\Http\Controllers\InventoryController::class, 'familyUngroup']);
        Route::get('amazon-reports', [\App\Http\Controllers\InventoryController::class, 'amzReports']);      // owner 03-12 Seller Central reports
        Route::post('amazon-reports', [\App\Http\Controllers\InventoryController::class, 'amzReportsRead']);
        Route::post('amazon-reports/load', [\App\Http\Controllers\InventoryController::class, 'amzReportsLoad']);
        Route::post('inventory/fba/link', [\App\Http\Controllers\InventoryController::class, 'fbaLink']);
        Route::post('inventory/fba', [\App\Http\Controllers\InventoryController::class, 'fbaBook']);
        Route::get('inventory/{id}/options', [\App\Http\Controllers\InventoryController::class, 'options'])->whereNumber('id');      // inventory (e) actions
        Route::post('inventory/{id}/transfer', [\App\Http\Controllers\InventoryController::class, 'transfer'])->whereNumber('id');
        Route::post('inventory/{id}/owner', [\App\Http\Controllers\InventoryController::class, 'owner'])->whereNumber('id');
        Route::get('inventory/{id}', [\App\Http\Controllers\InventoryController::class, 'story'])->whereNumber('id');
        Route::get('decisions', function (\Illuminate\Http\Request $r) {      // MR-1443 … 1450 decision engine (reads only)
            $u = $r->user(); if (! \App\Services\Perm::has($u, 'money.SEE') && ! \App\Services\Perm::has($u, 'buying.SEE')) return response()->json(['message' => 'You do not have the right to open this page – ask the Owner.'], 403);
            return \App\Services\Decisions::all((int) \App\Services\Context::ent(), $r->query('code') ?: null);
        });
        Route::get('icc', [\App\Http\Controllers\IccController::class, 'board']);      // MR-0031 07_ICC
        Route::get('icc/{id}', [\App\Http\Controllers\IccController::class, 'show'])->whereNumber('id');
        Route::post('icc/{id}', [\App\Http\Controllers\IccController::class, 'save'])->whereNumber('id');
        Route::get('people/{id}/audit', [\App\Http\Controllers\FinanceAreaController::class, 'accountAudit'])->whereNumber('id');      // MR-1271
        Route::get('money/bank-cash', [\App\Http\Controllers\FinanceAreaController::class, 'bankCash']);      // R-FIN-64
        Route::get('money/home', [\App\Http\Controllers\FinanceAreaController::class, 'home']);      // R-FIN-65
        Route::get('money/product-period', [\App\Http\Controllers\FinanceAreaController::class, 'productPeriod']);      // R-FIN-44
        Route::get('money/ad-spend', [\App\Http\Controllers\FinanceAreaController::class, 'adSpend']);      // MR-1264
        Route::get('money/decisions', [\App\Http\Controllers\FinanceAreaController::class, 'decisions']);      // MR-0080
        Route::post('money/scenario', [\App\Http\Controllers\FinanceAreaController::class, 'scenario']);      // MR-0081
        Route::get('money/how', [\App\Http\Controllers\FinanceAreaController::class, 'sources']);      // R-FIN-12
        Route::post('money/recode', [\App\Http\Controllers\FinanceAreaController::class, 'recode']);      // R-FIN-73
        Route::get('sales/month-status', [\App\Http\Controllers\FinanceAreaController::class, 'monthStatus']);      // R-INV-13
        Route::get('sales/{id}/profit', [\App\Http\Controllers\FinanceAreaController::class, 'lineProfit'])->whereNumber('id');      // MR-0079
        Route::get('tax', [\App\Http\Controllers\FinanceAreaController::class, 'tax']);      // R-TAX-6
        Route::get('tax/next', [\App\Http\Controllers\FinanceAreaController::class, 'taxNext']);
        Route::get('tax/{id}', [\App\Http\Controllers\FinanceAreaController::class, 'taxPeriod'])->whereNumber('id');      // R-TAX-1 / 2 / 3 / 5
        Route::post('tax/{id}/fill', [\App\Http\Controllers\FinanceAreaController::class, 'taxFill'])->whereNumber('id');
        Route::get('people/company-preview/{id}', [AppController::class, 'companyPreview'])->whereNumber('id');      // R-C-36
        Route::get('people/external/new', [AppController::class, 'externalForm']);
        Route::post('people/external/new', [AppController::class, 'externalSave']);
        Route::post('people/external/progress', [AppController::class, 'externalProgress']);      // R-C-11
        Route::get('people/{id}/header', [AppController::class, 'personHeader'])->whereNumber('id');
        Route::get('people/{id}/where-used', [AppController::class, 'personUsed'])->whereNumber('id');
        Route::post('people/{id}/delete', [AppController::class, 'personDelete'])->whereNumber('id');
        Route::post('people/{id}/convert', [AppController::class, 'personConvert'])->whereNumber('id');      // R-C-2
        Route::get('people/sections', [AppController::class, 'personSections']);
        Route::get('people/roles', [AppController::class, 'peopleRoles']);
        Route::post('people/roles/add', [AppController::class, 'peopleAddRole']);      // R-C-16
        Route::post('people/sections/{id}', [AppController::class, 'personSectionSet'])->whereNumber('id');
        Route::post('people/{id}/restore', [AppController::class, 'personRestore'])->whereNumber('id');
        Route::get('people/{id}/shops', [AppController::class, 'personShops'])->whereNumber('id');
        Route::post('people/{id}/shops/{aid?}', [AppController::class, 'personShopSave'])->whereNumber('id')->whereNumber('aid');
        Route::post('people/{id}/shops/{aid}/delete', [AppController::class, 'personShopRemove'])->whereNumber('id')->whereNumber('aid');
        Route::get('options/{key}/{field}/saved', [AppController::class, 'savedLabels']);
        Route::get('options/{key}/{field}', [AppController::class, 'options']);
        Route::post('form-hints/{key}', [AppController::class, 'formHints']);      // Phase 14.5
        Route::get('focus', [AppController::class, 'focus']);      // owner 09-12 20:58 Focus
        Route::post('focus', [AppController::class, 'setFocus']);
        Route::get('pick-map', fn (\Illuminate\Http\Request $r) => \App\Services\PickMap::map((string) $r->query('route', ''), (array) $r->query('names', [])));      // owner 26-11 22:28 the one dropdown on hand-built screens
        Route::post('options/{key}/{field}', [AppController::class, 'addOption']);
        Route::get('lookalike/{key}', [AppController::class, 'lookalike']);
        Route::get('suggest/{key}/{field}', [AppController::class, 'suggest']);
        Route::get('list/{key}', [AppController::class, 'list']);
        Route::get('list/{key}/filters', [AppController::class, 'listFilters']);      // Phase 14.1 filter centre
        Route::post('screen-filters', [AppController::class, 'saveScreenFilter']);
        Route::get('record/{key}/{id}', [AppController::class, 'record'])->whereNumber('id');
        Route::post('record/{key}/draft', [AppController::class, 'draft']);
        Route::post('record/{key}/{id?}', [AppController::class, 'save'])->whereNumber('id');
        Route::post('reveal/{key}/{id}', [AppController::class, 'reveal'])->whereNumber('id');
        Route::post('me/secure-code', [AppController::class, 'secureCode']);
        Route::get('page/{key}/{id}', [WorkController::class, 'page'])->whereNumber('id');
        Route::get('search', [WorkController::class, 'search']);
        Route::get('guide/list/{key}', [WorkController::class, 'guideList']);
        Route::get('guide/record/{key}/{id}', [WorkController::class, 'guideRecord'])->whereNumber('id');
        Route::get('playbooks/{workflow}', [WorkController::class, 'playbooks']);
        Route::get('playbook-coverage', [WorkController::class, 'playbookCoverage']);
        Route::get('nav', [WorkController::class, 'nav']);
        Route::post('nav', [WorkController::class, 'navVisit']);
        Route::post('tasks/{id}/stuck', [WorkController::class, 'taskStuck'])->whereNumber('id');
        Route::get('bulk/{key}', [WorkController::class, 'bulkActions']);
        Route::post('bulk/{key}', [WorkController::class, 'bulk']);
        Route::match(['get', 'post'], 'bulk/{key}/reassign', [WorkController::class, 'bulkReassign']);
        Route::post('bulk-jobs/{id}/undo', [WorkController::class, 'bulkUndo'])->whereNumber('id');
        Route::get('bulk-jobs', [WorkController::class, 'bulkHistory']);
        Route::get('bell', [WorkController::class, 'bell']);
        Route::post('bell/read', [WorkController::class, 'bellRead']);
        Route::get('find', [WorkController::class, 'find']);
        Route::post('find/opened', [WorkController::class, 'findOpened']);
        Route::get('export/{key}', [WorkController::class, 'export']);
        Route::get('export-templates/{key}', [WorkController::class, 'exportTemplates']);
        Route::post('export-templates/{key}', [WorkController::class, 'saveExportTemplate']);
        Route::get('export-template/{id}/download', [WorkController::class, 'runExportTemplate'])->whereNumber('id');
        Route::post('export-template/{id}/remove', [WorkController::class, 'removeExportTemplate'])->whereNumber('id');
        Route::get('prefs/{page}', [WorkController::class, 'prefs'])->where('page', '[A-Za-z0-9_.:*-]+');
        Route::post('prefs/{page}', [WorkController::class, 'savePrefs'])->where('page', '[A-Za-z0-9_.:*-]+');
        Route::get('list-values/{key}', [AppController::class, 'listValues']);
        Route::get('filter-meta', [AppController::class, 'filterMeta']);
        Route::get('home', [AdminController::class, 'home']);
        Route::get('today', [AdminController::class, 'today']);      // THE BIG PLAN 1.1
        Route::get('control', [AdminController::class, 'control']); Route::post('control/run', [AdminController::class, 'controlRun']);      // THE BIG PLAN 1.5
        Route::get('devices', [\App\Http\Controllers\DeviceController::class, 'list']); Route::get('devices/pending/{code}', [\App\Http\Controllers\DeviceController::class, 'pending'])->where('code', '[A-Za-z0-9]+');      // THE BIG PLAN 2.0 My devices
        Route::post('devices/allow', [\App\Http\Controllers\DeviceController::class, 'allow']); Route::post('devices/here', [\App\Http\Controllers\DeviceController::class, 'here']);
        Route::get('devices/chrome-extension', [\App\Http\Controllers\DeviceController::class, 'chromeZip']);      // THE BIG PLAN 2.3
        Route::get('devices/android-app', [\App\Http\Controllers\DeviceController::class, 'androidApp']);      // THE BIG PLAN 2.5
        Route::post('devices/{id}/off', [\App\Http\Controllers\DeviceController::class, 'off'])->whereNumber('id'); Route::post('devices/{id}/rename', [\App\Http\Controllers\DeviceController::class, 'rename'])->whereNumber('id');
        Route::get('capture/kinds', [\App\Http\Controllers\CaptureController::class, 'kinds']); Route::get('capture/find', [\App\Http\Controllers\CaptureController::class, 'find']); Route::get('capture/docs', [\App\Http\Controllers\CaptureController::class, 'docs']); Route::post('capture', [\App\Http\Controllers\CaptureController::class, 'take'])->middleware('throttle:60,1,capture');      // THE BIG PLAN 2.1
        Route::post('capture/{id}/text', [\App\Http\Controllers\CaptureController::class, 'text'])->whereNumber('id'); Route::post('capture/{id}/place', [\App\Http\Controllers\CaptureController::class, 'place'])->whereNumber('id'); Route::post('capture/{id}/add', [\App\Http\Controllers\CaptureController::class, 'add'])->whereNumber('id');
        Route::get('captures', [\App\Http\Controllers\CaptureController::class, 'log']); Route::post('capture/{id}/money', [\App\Http\Controllers\CaptureController::class, 'money'])->whereNumber('id');      // THE BIG PLAN 2.4
        Route::get('four-eyes', fn () => \App\Services\FourEyes::coverage((int) \App\Services\Context::ent()));      // THE BIG PLAN 3.4
        Route::get('alarms', [AdminController::class, 'alarms']); Route::post('alarms/scan', [AdminController::class, 'alarmsScan']); Route::post('alarms/{id}/dismiss', [AdminController::class, 'alarmDismiss'])->whereNumber('id');      // THE BIG PLAN 3.3
        Route::get('auto-steps', [AdminController::class, 'autoSteps']); Route::post('auto-steps/{id}/{what}', [AdminController::class, 'autoStep'])->whereNumber('id')->whereIn('what', ['accept', 'reject']);      // THE BIG PLAN 3.1
        Route::get('forecasts', [AdminController::class, 'forecasts']);      // THE BIG PLAN 5.2
        Route::post('ask', [AdminController::class, 'ask'])->middleware('throttle:60,1,ask'); Route::get('ask', [AdminController::class, 'askRecent']); Route::post('ask/teach', [AdminController::class, 'askTeach']); Route::post('ask/phrases/{id}/forget', [AdminController::class, 'askForget'])->whereNumber('id');      // 8.1b      // THE BIG PLAN 5.1
        Route::get('paths', [AdminController::class, 'paths']); Route::get('paths/{job}', [AdminController::class, 'path'])->where('job', '[a-z]+');      // THE BIG PLAN 4.1
        Route::post('paths/{job}/{go}', [AdminController::class, 'pathMove'])->where('job', '[a-z]+')->whereIn('go', ['next', 'back', 'skip', 'again']);
        Route::get('undo', [AdminController::class, 'undoList']); Route::post('undo/{id}', [AdminController::class, 'undo'])->whereNumber('id');      // THE BIG PLAN 1.6
        Route::get('users', [AdminController::class, 'users']);
        Route::get('permissions', [AdminController::class, 'permissions']);
        Route::post('permissions/role', [AdminController::class, 'permRole']);
        Route::post('permissions/set', [AdminController::class, 'permSet']);
        Route::post('permissions/user', [AdminController::class, 'permUser']);
        Route::post('permissions/scope', [AdminController::class, 'permScope']);
        Route::post('permissions/roles', [AdminController::class, 'permExtraRoles']);
        Route::get('access-cards', [AdminController::class, 'accessCards']);
        Route::get('access-cards/{id}', [AdminController::class, 'accessCard'])->whereNumber('id');      // Phase 9.6c
        Route::post('access-cards/{id}', [AdminController::class, 'accessSave'])->whereNumber('id');
        Route::get('access-cards/{id}/role-preview', [AdminController::class, 'rolePreview'])->whereNumber('id');      // Phase 11.7
        Route::post('permissions/field', [AdminController::class, 'permField']);
        Route::post('permissions/request', [AdminController::class, 'permRequest']);
        Route::post('permissions/requests/{id}', [AdminController::class, 'permDecide'])->whereNumber('id');
        Route::get('permissions/why', [AdminController::class, 'permWhy']);
        Route::get('menu-builder', [AdminController::class, 'menuTree']);
        Route::post('menu-builder/order', [AdminController::class, 'menuOrder']);
        Route::post('menu-builder/{id}/rename', [AdminController::class, 'menuRename'])->whereNumber('id');
        Route::post('menu-builder/{id}/role', [AdminController::class, 'menuRole'])->whereNumber('id');
        Route::get('permissions/migration', [AdminController::class, 'permMigration']);
        Route::post('permissions/migration', [AdminController::class, 'permMigrationApply']);
        Route::post('permissions/view-as', [AdminController::class, 'permViewAs']);
        Route::post('users/{id?}', [AdminController::class, 'saveUser'])->whereNumber('id');
        Route::post('users/bulk-role', [AdminController::class, 'usersBulkRole']);
        Route::post('users/{id}/reset-password', [AdminController::class, 'userReset'])->whereNumber('id');      // R-C-45
        Route::post('users/{id}/signin-link', [AdminController::class, 'userSignInLink'])->whereNumber('id');      // owner 20-12: sign-in without a password
        Route::post('users/{id}/two-step-off', [AdminController::class, 'twoStepOff'])->whereNumber('id');
        Route::post('me/password', [AdminController::class, 'password']);
        Route::post('me/name', [AdminController::class, 'myName']);      // owner 26-11
        Route::get('me/two-step', [AdminController::class, 'twoStepSetup']);
        Route::post('me/two-step', [AdminController::class, 'twoStepEnable']);
        Route::post('me/two-step/new-phone', [AdminController::class, 'twoStepNewPhone'])->middleware('throttle:8,5,two-step-phone');
        Route::post('me/two-step-off', [AdminController::class, 'twoStepOff']);
        Route::post('me/recovery-codes', [AdminController::class, 'recoveryCodes']);      // Phase 9.6
        Route::get('me/passkeys', [AdminController::class, 'passkeys']);      // Phase 9.7
        Route::post('me/passkeys/options', [AdminController::class, 'passkeyCreateOptions']);
        Route::post('me/passkeys', [AdminController::class, 'passkeyAdd']);
        Route::post('me/passkeys/{id}/remove', [AdminController::class, 'passkeyRemove'])->whereNumber('id');
        Route::post('me/secure-passkey/options', [AdminController::class, 'securePasskeyOptions']);
        Route::post('me/secure-passkey', [AdminController::class, 'securePasskey']);
        Route::post('me/confirm/options', [AdminController::class, 'confirmOptions']);      // Phase 9.6b
        Route::post('me/confirm', [AdminController::class, 'confirm']);
        Route::get('choices', [AdminController::class, 'choices']);
        Route::post('choices', [AdminController::class, 'saveChoice']);
        Route::get('settings', [AdminController::class, 'settings']);
        Route::post('settings', [AdminController::class, 'saveSetting']);
        Route::get('audit', [AdminController::class, 'audit']);
        Route::get('setup', [AdminController::class, 'setup']);
        Route::get('contacts', [\App\Http\Controllers\ContactsController::class, 'index']);      // owner 27-11 communication hub
        Route::get('contacts/file/{line}', [\App\Http\Controllers\ContactsController::class, 'file'])->whereNumber('line');
        Route::get('people/{id}/story', [\App\Http\Controllers\ContactsController::class, 'story'])->whereNumber('id');
        Route::get('wa/chat/{id}', [\App\Http\Controllers\WaChatController::class, 'thread'])->whereNumber('id');      // owner 06-12 WhatsApp chat window
        Route::post('wa/chat/{id}', [\App\Http\Controllers\WaChatController::class, 'send'])->whereNumber('id')->middleware('throttle:60,1');
        Route::get('wa/chat-new', [\App\Http\Controllers\WaChatController::class, 'fresh']);
        Route::post('wa/chat/{id}/knock', [\App\Http\Controllers\WaChatController::class, 'knock'])->whereNumber('id')->middleware('throttle:20,1');
        Route::get('wa/conversations', [\App\Http\Controllers\WaChatController::class, 'summary']);
        Route::post('risk/visit', [\App\Http\Controllers\RiskController::class, 'visit'])->middleware('throttle:120,1');      // Phase 11.1 / 11.2
        Route::get('risk-map', [\App\Http\Controllers\RiskController::class, 'page']);
        Route::post('risk/evidence', [\App\Http\Controllers\RiskController::class, 'evidence'])->middleware('throttle:60,1');      // Phase 11.3
        Route::get('risk/evidence/{id}', [\App\Http\Controllers\RiskController::class, 'picture'])->whereNumber('id');
        Route::post('risk-map', [\App\Http\Controllers\RiskController::class, 'set']);
        Route::get('login-approvals', [\App\Http\Controllers\LoginApprovalController::class, 'page']);      // owner 06-12 login approval
        Route::post('login-approvals/{id}/{what}', [\App\Http\Controllers\LoginApprovalController::class, 'decide'])->whereNumber('id')->whereIn('what', ['approve', 'refuse']);
        Route::post('users/{id}/stop-access', [\App\Http\Controllers\LoginApprovalController::class, 'stop'])->whereNumber('id');
        Route::get('google', [\App\Http\Controllers\GoogleController::class, 'state']);      // owner 06-12: every Google product joined
        Route::post('google/doc', [\App\Http\Controllers\GoogleController::class, 'doc']);
        Route::post('people/{id}/meeting', [\App\Http\Controllers\GoogleController::class, 'meeting'])->whereNumber('id');
        Route::post('tasks/{id}/google-calendar', [\App\Http\Controllers\GoogleController::class, 'task'])->whereNumber('id');
        Route::get('contacts/record/{table}/{id}', [\App\Http\Controllers\ContactsController::class, 'forRecord'])->where('table', '[\w-]+')->whereNumber('id');
        Route::post('contacts/evidence/{line}', [\App\Http\Controllers\ContactsController::class, 'evidence'])->whereNumber('line');
        Route::get('contacts/{type}/{id}', [\App\Http\Controllers\ContactsController::class, 'thread'])->whereIn('type', ['supplier', 'forwarder', 'person', 'SUPPLIER', 'FORWARDER', 'PERSON'])->whereNumber('id');
        Route::post('contacts/{type}/{id}', [\App\Http\Controllers\ContactsController::class, 'say'])->whereIn('type', ['supplier', 'forwarder', 'person', 'SUPPLIER', 'FORWARDER', 'PERSON'])->whereNumber('id')->middleware('throttle:120,1');
        Route::post('contacts/{type}/{id}/contact', [\App\Http\Controllers\ContactsController::class, 'addContact'])->whereIn('type', ['supplier', 'forwarder', 'person', 'SUPPLIER', 'FORWARDER', 'PERSON'])->whereNumber('id');
        Route::post('tracking-carriers', [AdminController::class, 'addTrackingCarrier'])->middleware('throttle:30,1');      // owner 27-11 tracking links
        Route::get('tracking-link', [AdminController::class, 'trackingLink']);
        Route::get('record-link', [AdminController::class, 'recordLink'])->middleware('throttle:120,1');      // owner 27-11 11:55 everything connected
        Route::get('logos', [AdminController::class, 'logos']);      // owner 27-11 09:26 logos everywhere
        Route::post('brand-whatsapp-photo', [AdminController::class, 'brandWhatsappPhoto'])->middleware('throttle:10,1');      // owner 10-12 09:27
        Route::get('brand', [AdminController::class, 'brand']);      // owner 06-12 stamp & signature on every file
        Route::post('brand/{kind}', [AdminController::class, 'brandUpload'])->whereIn('kind', ['logo', 'stamp', 'signature'])->middleware('throttle:30,1');
        Route::post('brand/{kind}/remove', [AdminController::class, 'brandRemove'])->whereIn('kind', ['logo', 'stamp', 'signature']);
        Route::get('brand/{kind}', [AdminController::class, 'brandPicture'])->whereIn('kind', ['logo', 'stamp', 'signature']);
        Route::post('logos', [AdminController::class, 'logoSave'])->middleware('throttle:60,1');
        Route::post('logos/{id}', [AdminController::class, 'logoSave'])->whereNumber('id')->middleware('throttle:60,1');
        Route::post('logos/{id}/fetch', [AdminController::class, 'logoFetch'])->whereNumber('id')->middleware('throttle:30,1');
        Route::get('logo/{id}', [AdminController::class, 'logoPicture'])->whereNumber('id');
        Route::get('logos/pack', [AdminController::class, 'logoPack'])->middleware('throttle:10,1');      // owner 06-12 every logo as an icon, one zip
        Route::get('my-brands', [AdminController::class, 'myBrands']);      // owner 27-11 09:30
        Route::get('my-brands/{id}', [AdminController::class, 'myBrand'])->whereNumber('id');
        Route::post('my-brands/{id}/own', [AdminController::class, 'myBrandOwn'])->whereNumber('id');
        Route::get('guide', [AppController::class, 'guide']);      // owner 27-11 08:00 user guide
        Route::get('owner-options', [AdminController::class, 'ownerOptions']);      // owner 27-11 07:24
        Route::post('owner-options/workspace/{id}', [AdminController::class, 'ownerWorkspace'])->whereNumber('id');
        Route::post('owner-options/bank/{id}', [AdminController::class, 'ownerBank'])->whereNumber('id');
        Route::post('owner-options/bank/{id}/code', [AdminController::class, 'ownerBankCode'])->whereNumber('id');      // owner 03-12
        Route::post('owner-options/bank/{id}/attach', [AdminController::class, 'ownerBankAttach'])->whereNumber('id');      // owner 03-12 19:23
        Route::get('person-tree', [AdminController::class, 'personTree']);      // owner 03-12 23:55
        Route::get('person-tree/{id}', [AdminController::class, 'personTreeOne'])->whereNumber('id');
        Route::post('person-tree/set', [AdminController::class, 'personTreeSet']);
        Route::get('learned', [AdminController::class, 'learned']);
        Route::post('learned/{id}', [AdminController::class, 'learnedSet'])->whereNumber('id');
        Route::post('owner-options/bank/{id}/merge', [AdminController::class, 'ownerBankMerge'])->whereNumber('id');
        Route::post('setup/tick', [AdminController::class, 'setupTick']);
        Route::get('sessions', [AdminController::class, 'sessions']);
        Route::get('accounts-dash', [AdminController::class, 'accounts']);
        Route::get('vat-return', [\App\Http\Controllers\FinanceExtrasController::class, 'vat']);
        Route::post('vat-return/company', [\App\Http\Controllers\FinanceExtrasController::class, 'vatSwitch']);      // owner 24-12: a VAT switch per company
        Route::post('vat-return/book', [\App\Http\Controllers\FinanceExtrasController::class, 'vatBook']);
        Route::post('vat-return/{id}/pay', [\App\Http\Controllers\FinanceExtrasController::class, 'vatPay'])->whereNumber('id');
        Route::get('loans', [\App\Http\Controllers\FinanceExtrasController::class, 'loans']);
        Route::post('loans', [\App\Http\Controllers\FinanceExtrasController::class, 'loanNew']);
        Route::post('loans/{id}/cancel', [\App\Http\Controllers\FinanceExtrasController::class, 'loanCancel'])->whereNumber('id');
        Route::post('loans/{id}/pay', [\App\Http\Controllers\FinanceExtrasController::class, 'loanPay'])->whereNumber('id');
        Route::get('budgets', [\App\Http\Controllers\FinanceExtrasController::class, 'budgets']);
        Route::post('budgets', [\App\Http\Controllers\FinanceExtrasController::class, 'budgetSet']);
        Route::get('capital-calls', [\App\Http\Controllers\FinanceExtrasController::class, 'calls']);
        Route::post('capital-calls', [\App\Http\Controllers\FinanceExtrasController::class, 'callNew']);
        Route::post('capital-calls/answer/{id}', [\App\Http\Controllers\FinanceExtrasController::class, 'callAnswer'])->whereNumber('id');
        Route::post('statements/{id}/answer', [\App\Http\Controllers\FinanceExtrasController::class, 'statementAnswer'])->whereNumber('id');
        Route::post('statement-questions/{id}/reply', [\App\Http\Controllers\FinanceExtrasController::class, 'statementReply'])->whereNumber('id');
        Route::get('statement-questions', [\App\Http\Controllers\FinanceExtrasController::class, 'questions']);
        Route::get('connections', [ConnectController::class, 'connections']);
        Route::post('connections/{id?}', [ConnectController::class, 'saveConnection'])->whereNumber('id');
        Route::post('connections/{id}/test', [ConnectController::class, 'testConnection'])->whereNumber('id');
        Route::post('connections/{id}/switch', [ConnectController::class, 'switchConnection'])->whereNumber('id');
        Route::post('connections/{id}/pull', [ConnectController::class, 'pull'])->whereNumber('id');
        Route::get('track/{carrier}/{no}', [ConnectController::class, 'track'])->whereNumber('carrier');
        Route::post('labels-buy', [ConnectController::class, 'buyLabels']);
        Route::get('hubs', [ConnectController::class, 'hubs']);
        Route::get('marketplace-ops', [ConnectController::class, 'marketplaces']);      // Phase 13.3
        Route::get('messages', [ConnectController::class, 'messages']);
        Route::post('messages/send', [ConnectController::class, 'sendNow']);
        Route::post('messages/{kind}/{id}/retry', [ConnectController::class, 'retryMessage'])->whereIn('kind', ['wa', 'mail'])->whereNumber('id');
        Route::post('statements/{id}/send', [ConnectController::class, 'sendStatement'])->whereNumber('id');
        Route::get('drive', [ConnectController::class, 'drive']);
        Route::post('drive/link', [ConnectController::class, 'driveLink']);
        Route::post('drive/make', [ConnectController::class, 'driveMake']);
        Route::post('drive/setup', [ConnectController::class, 'driveSetup']);
        Route::post('drive/check', [ConnectController::class, 'driveCheck']);
        Route::post('drive/load/{id}', [ConnectController::class, 'driveLoad'])->whereNumber('id');
        Route::get('subscriptions', [ConnectController::class, 'subscriptions']);
        Route::post('subscriptions/{id}/paid', [ConnectController::class, 'subscriptionPaid'])->whereNumber('id');
        Route::post('sessions/end', [AdminController::class, 'endSession']);
        Route::post('ip-rules', [AdminController::class, 'ipRule']);
        Route::post('ip-rules/{id}/remove', [AdminController::class, 'ipRuleRemove'])->whereNumber('id');
        Route::get('views/{page}', [AdminController::class, 'views'])->where('page', '[A-Za-z0-9_.:-]+');
        Route::post('views', [AdminController::class, 'saveView']);
        Route::post('views/{id}/remove', [AdminController::class, 'deleteView'])->whereNumber('id');
        Route::get('sku-homes', [StockController::class, 'homes']);
        Route::post('sku-homes', [StockController::class, 'homeSave']);
        Route::post('sku-homes/move', [StockController::class, 'homeMove']);
        Route::get('sku-homes/suggest', [StockController::class, 'homeSuggest']);
        Route::post('sku-homes/{id}/refill', [StockController::class, 'homeRefill'])->whereNumber('id');
        Route::post('sku-homes/{id}/remove', [StockController::class, 'homeRemove'])->whereNumber('id');
        Route::get('health', [AdminController::class, 'health']);
        Route::post('backups/key', [AdminController::class, 'backupKey']);      // Phase 10.1
        Route::post('backups/sets/{set}/verify', [AdminController::class, 'backupVerify'])->where('set', '[0-9_\-]+');
        Route::get('backups', [AdminController::class, 'backups']);      // Phase 10.3
        Route::get('exports', [AdminController::class, 'exports']);      // Phase 9.8
        Route::get('approval-skips', [\App\Http\Controllers\MoneyController::class, 'approvalSkips']);      // owner 10-12 08:41
        Route::post('approval-skips', [\App\Http\Controllers\MoneyController::class, 'approvalSkip']);
        Route::get('security', [AdminController::class, 'security']);
        Route::post('security/{id}/login-fix', [AdminController::class, 'loginFix'])->whereNumber('id');      // owner 10-12 08:41      // Phase 9.9
        Route::post('security/{id}/sign-out', [AdminController::class, 'securitySignOut'])->whereNumber('id');
        Route::post('security/{id}/login', [AdminController::class, 'securityLogin'])->whereNumber('id');
        Route::get('backups/size', [AdminController::class, 'backupSize']);
        Route::get('backups/download', [AdminController::class, 'backupDownload']);
        Route::post('backups/sets/{set}/delete', [AdminController::class, 'backupDelete'])->where('set', '[0-9_\-]+');
        Route::post('backups/now', [AdminController::class, 'backupNow']);
        Route::post('backups/drive-folder', [AdminController::class, 'backupFolder']);      // owner 10-12 22:53
        Route::post('backups/sets/{set}/restore', [AdminController::class, 'backupRestoreAsk'])->where('set', '[0-9_\-]+');      // Phase 10.5 (asks only)
        Route::post('zone/close', [AdminController::class, 'zoneClose']);
        Route::get('trusted-devices', [AdminController::class, 'trustedDevices']);      // Phase 9.5
        Route::post('trusted-devices/{id}/end', [AdminController::class, 'trustedEnd'])->whereNumber('id');      // Phase 9.4
        Route::get('zone', [AdminController::class, 'zone']);
        Route::post('health/retry', [AdminController::class, 'retryEvents']);
        Route::get('ledger', [AdminController::class, 'ledger']);
        Route::get('ledger/lines', [AdminController::class, 'ledgerLines']);      // deep audit 27-11: account → its lines, journal → its lines and source
        Route::get('stock/on-hand', [StockController::class, 'onHand'])->middleware(\App\Http\Middleware\AllCompaniesView::class);
        Route::get('products', [StockController::class, 'products']);
        Route::get('products/bin', [StockController::class, 'productBin']);
        Route::get('investor-map', [StockController::class, 'investorMap']);
        Route::post('investor-map', [StockController::class, 'investorMapRun']);
        Route::get('products/{id}/investors', [StockController::class, 'productInvestors'])->whereNumber('id');
        Route::post('products/{id}/investors', [StockController::class, 'productInvestorsSave'])->whereNumber('id');
        Route::get('warehouse/mode', [StockController::class, 'whMode']);
        Route::post('warehouse/mode', [StockController::class, 'whModeApply']);
        Route::get('putaway', [StockController::class, 'putaways']);
        Route::get('settings/warehouse', [StockController::class, 'warehouseSettings']);
        Route::post('settings/warehouse', [StockController::class, 'warehouseSettingSave']);
        Route::get('settings/sourcing', [StockController::class, 'sourcingSettings']);
        Route::post('settings/sourcing', [StockController::class, 'sourcingSettingSave']);
        Route::get('sku-check', [StockController::class, 'skuCheck']);
        Route::get('stock-alerts', [StockController::class, 'stockAlerts']);
        Route::post('stock-alerts/{id}', [StockController::class, 'stockAlertUpdate'])->whereNumber('id');
        Route::get('inbound', [StockController::class, 'inboundList']);
        Route::post('inbound', [StockController::class, 'inboundCreate']);
        Route::get('inbound/{id}', [StockController::class, 'inboundShow'])->whereNumber('id');
        Route::post('inbound/{id}/{act}', [StockController::class, 'inboundAction'])->whereNumber('id')->whereIn('act', ['reserve', 'pick', 'ship', 'receive', 'cartons-file']);
        Route::post('putaway/{id}', [StockController::class, 'putaway'])->whereNumber('id');
        Route::get('products/{id}/visibility', [StockController::class, 'visibility'])->whereNumber('id');
        Route::post('products/{id}/visibility', [StockController::class, 'visibilitySave'])->whereNumber('id');
        Route::post('products/{id}/hide', [StockController::class, 'productHide'])->whereNumber('id');
        Route::post('products/{id}/delete', [StockController::class, 'productDelete'])->whereNumber('id');
        Route::match(['get', 'post'], 'products/{id}/duplicate', [StockController::class, 'productDuplicate'])->whereNumber('id');
        Route::post('products/{id}/restore', [StockController::class, 'productRestore'])->whereNumber('id');
        Route::get('mp-fields', [\App\Http\Controllers\MarketplaceFieldController::class, 'index']);
        Route::get('mp-fields/name', [\App\Http\Controllers\MarketplaceFieldController::class, 'name']);
        Route::post('mp-fields', [\App\Http\Controllers\MarketplaceFieldController::class, 'save']);
        Route::post('mp-fields/{id}', [\App\Http\Controllers\MarketplaceFieldController::class, 'save'])->whereNumber('id');
        Route::post('mp-fields/{id}/delete', [\App\Http\Controllers\MarketplaceFieldController::class, 'delete'])->whereNumber('id');
        Route::get('products/{id}/mp-fields', [\App\Http\Controllers\MarketplaceFieldController::class, 'product'])->whereNumber('id');
        Route::post('products/{id}/mp-fields/{mp}', [\App\Http\Controllers\MarketplaceFieldController::class, 'saveProduct'])->whereNumber('id')->whereNumber('mp');
        Route::get('not-listed', [StockController::class, 'notListed']);
        Route::post('not-listed/tasks', [StockController::class, 'notListedTasks']);
        Route::get('listing-ready', [StockController::class, 'listingReady']);      // owner 03-12
        Route::match(['get', 'post'], 'listing-ready/{id}/text', [StockController::class, 'listingReadyText'])->whereNumber('id');
        Route::post('listing-ready/family', [StockController::class, 'listingReadyFamily']);
        Route::post('listing-ready/{id}', [StockController::class, 'listingReadySave'])->whereNumber('id');
        Route::get('not-listed/preview', [StockController::class, 'notListedPreview']);      // owner 03-12: listings made from the tool's inventory
        Route::get('not-listed/file', [StockController::class, 'notListedFile']);
        Route::post('products/view', [StockController::class, 'productsView']);
        Route::get('products/export/{format}', [StockController::class, 'productsExport'])->where('format', 'csv|xlsx|pdf');
        Route::get('stock/product/{id}', [StockController::class, 'product'])->whereNumber('id');
        Route::match(['get', 'post'], 'stock/old-location-qty', [StockController::class, 'oldLocationQty']);      // R-D-44 (GET = dry run)
        Route::post('stock/product/{id}/location-note', [StockController::class, 'productLocationNote'])->whereNumber('id');      // R-D-44
        Route::get('stock/ledger', [StockController::class, 'ledger']);
        Route::get('stock/lots', [StockController::class, 'lots'])->middleware(\App\Http\Middleware\AllCompaniesView::class);
        Route::post('stock/lots/{id}/cost', [StockController::class, 'lotCost'])->whereNumber('id');
        Route::post('stock/lots/{id}/void', [StockController::class, 'lotVoid'])->whereNumber('id');      // R-D-43
        Route::get('stock/pick', [StockController::class, 'pick']);
        Route::get('stock/check', [StockController::class, 'check']);
        Route::post('stock/opening', [StockController::class, 'opening']);
        Route::post('stock/transfer', [StockController::class, 'transfer']);
        Route::post('stock/adjust', [StockController::class, 'adjust']);
        Route::post('stock/ownership', [StockController::class, 'ownership']);
        Route::get('stock/pool', [StockController::class, 'pool']);
        Route::post('stock/pool/cover', [StockController::class, 'poolCover']);      // MR-1272
        Route::get('stock/held', [StockController::class, 'held']);
        Route::get('stock/counts', [StockController::class, 'counts']);
        Route::post('stock/counts', [StockController::class, 'countOpen']);
        Route::get('stock/counts/{id}', [StockController::class, 'count'])->whereNumber('id');
        Route::post('stock/counts/{id}/lines', [StockController::class, 'countEnter'])->whereNumber('id');
        Route::post('stock/counts/{id}/recount', [StockController::class, 'countRecount'])->whereNumber('id');
        Route::post('stock/missing/{productId}/write-off', [StockController::class, 'missingWriteOff'])->whereNumber('productId');
        Route::post('stock/counts/{id}/{step}', [StockController::class, 'countStep'])->whereNumber('id')->whereIn('step', ['submit', 'approve', 'post', 'cancel']);
        Route::get('prices/{productId}', [StockController::class, 'prices'])->whereNumber('productId');
        Route::post('prices/{productId}', [StockController::class, 'setPrice'])->whereNumber('productId');
        Route::get('variations/{id}', [StockController::class, 'variations'])->whereNumber('id');
        Route::post('product-imports/family/{step}', [StockController::class, 'familyLinks'])->whereIn('step', ['check', 'import']);      // R-D-52
        Route::post('product-imports/family/undo/{job}', [StockController::class, 'familyUndo'])->whereNumber('job');
        Route::get('product-imports/legacy-listings', [StockController::class, 'legacyListings']);      // R-D-60 (dry run, writes nothing)
        Route::post('product-imports/legacy-listings', [StockController::class, 'legacyListingsApply']);
        Route::post('product-imports/legacy-listings/undo/{job}', [StockController::class, 'legacyListingsUndo'])->whereNumber('job');
        Route::post('product-imports/old-bulk', [StockController::class, 'oldBulkStage']);      // R-D-51 (preview – saves nothing but the person's staging)
        Route::post('product-imports/old-bulk/{job}/confirm', [StockController::class, 'oldBulkConfirm'])->whereNumber('job');
        Route::post('product-imports/old-bulk/undo/{job}', [StockController::class, 'oldBulkUndo'])->whereNumber('job');
        Route::get('data-quality', [StockController::class, 'dataQuality']);      // R-G_CORE-82
        Route::post('data-quality/run', [StockController::class, 'dataQualityRun']);
        Route::post('product-imports/staged/undo/{job}', [StockController::class, 'stagedUndo'])->whereNumber('job');      // R-G_CORE-74
        Route::get('allocation-plan', [StockController::class, 'allocPlan']);      // R-F_SETUP-47
        Route::post('allocation-plan/{id}/confirm', [StockController::class, 'allocConfirm'])->whereNumber('id');
        Route::post('allocation-plan/{id}/dismiss', [StockController::class, 'allocDismiss'])->whereNumber('id');
        Route::get('stock/bin-code-preview', [StockController::class, 'binCodePreview']);      // R-H-4 live preview (reads only)
        Route::match(['get', 'post'], 'stock/bin-rename', [StockController::class, 'binRename']);      // GET = preview
        Route::post('stock/bin-rename/undo/{job}', [StockController::class, 'binRenameUndo'])->whereNumber('job');
        Route::get('charts/{which}', [AdminController::class, 'charts'])->where('which', 'home|buying|money|tasks')->middleware(\App\Http\Middleware\AllCompaniesView::class);      // R-G_CORE-103
        Route::get('inventory-sharing', [StockController::class, 'sharing']);      // R-D-94
        Route::post('inventory-sharing', [StockController::class, 'sharingBulk']);
        Route::get('product-imports/staged/template', [StockController::class, 'stagedTemplate']);      // R-G_CORE-74
        Route::get('product-imports/staged/meta', [StockController::class, 'stagedMeta']);      // R-D-53
        Route::post('product-imports/staged/clear', [StockController::class, 'stagedClear']);
        Route::post('product-imports/staged', [StockController::class, 'stagedStage']);
        Route::get('product-imports/staged/{job}', [StockController::class, 'stagedPreview'])->whereNumber('job');
        Route::post('product-imports/staged/{job}/confirm', [StockController::class, 'stagedConfirm'])->whereNumber('job');
        Route::get('variations/{id}/panel', [StockController::class, 'variationsPanel'])->whereNumber('id');      // R-D-6
        Route::get('variation-axes', [StockController::class, 'variationAxes']);      // Phase 14.4 builder
        Route::post('variations/{id}/preview', [StockController::class, 'variationPreview'])->whereNumber('id');
        Route::post('variation-axes/{axis}/value', [StockController::class, 'variationValue'])->where('axis', '[A-Za-z0-9_]+');
        Route::post('variations/{id}', [StockController::class, 'variationsSave'])->whereNumber('id');
        Route::post('variations/{id}/copy-parent', [StockController::class, 'variationsCopy'])->whereNumber('id');
        Route::post('variations/{id}/{child}/remove', [StockController::class, 'variationRemove'])->whereNumber('id')->whereNumber('child');
        Route::get('variations/{id}/{child}/duplicate', [StockController::class, 'variationDuplicate'])->whereNumber('id')->whereNumber('child');
        Route::get('prices/{productId}/marketplaces', [StockController::class, 'mpPrices'])->whereNumber('productId');
        Route::get('tariff-3pl', [StockController::class, 'tariff']);
        Route::post('tariff-3pl/{mp}', [StockController::class, 'tariffSave'])->whereNumber('mp');
        Route::post('prices/{productId}/marketplace/{mp}', [StockController::class, 'mpPriceSave'])->whereNumber('productId')->whereNumber('mp');
        Route::post('stock/bins', [StockController::class, 'bins']);
        Route::get('buying', [BuyingController::class, 'dashboard'])->middleware(\App\Http\Middleware\AllCompaniesView::class);
        Route::get('buying/pick', [BuyingController::class, 'pick']);
        Route::get('research/{id}', [BuyingController::class, 'research'])->whereNumber('id');
        Route::post('research/{id}/numbers', [BuyingController::class, 'researchNumbers'])->whereNumber('id');
        Route::post('research/{id}/status', [BuyingController::class, 'researchStatus'])->whereNumber('id');
        Route::post('research/{id}/go', [BuyingController::class, 'go'])->whereNumber('id');
        Route::post('research/{id}/{kind}', [BuyingController::class, 'researchChild'])->whereNumber('id')->whereIn('kind', ['competitor', 'supplier']);
        Route::get('cycle/{id}', [BuyingController::class, 'cycle'])->whereNumber('id');
        Route::get('shipment/{id}/pos', [BuyingController::class, 'shipmentPos'])->whereNumber('id');
        Route::post('shipment/{id}/pos', [BuyingController::class, 'shipmentPoSave'])->whereNumber('id');
        Route::post('shipment/{id}/pos/{po}/remove', [BuyingController::class, 'shipmentPoRemove'])->whereNumber('id')->whereNumber('po');
        Route::get('cycle/{id}/overview', [BuyingController::class, 'cycleOverview'])->whereNumber('id');
        Route::post('cycle/next', [BuyingController::class, 'cycleNext']);
        Route::get('cycle/{id}/journey', [BuyingController::class, 'journey'])->whereNumber('id');
        Route::get('cycle/{id}/summary', [BuyingController::class, 'summary'])->whereNumber('id');
        Route::get('cycle/{id}/context', [BuyingController::class, 'cycleContext'])->whereNumber('id');
        Route::get('cycle/{id}/pager', [BuyingController::class, 'cyclePager'])->whereNumber('id');
        Route::get('cycle/{id}/map', [BuyingController::class, 'cycleMap'])->whereNumber('id');
        Route::post('cycle/{id}/old-entry/resend', [BuyingController::class, 'oldEntryResend'])->whereNumber('id');
        Route::get('cycle/{id}/details', [BuyingController::class, 'cycleDetails'])->whereNumber('id');
        Route::post('cycle/{id}/details', [BuyingController::class, 'cycleDetailsSave'])->whereNumber('id');
        Route::get('cycle/{id}/products', [BuyingController::class, 'cycleProducts'])->whereNumber('id');
        Route::post('cycle/{id}/products/{row?}', [BuyingController::class, 'cycleProductSave'])->whereNumber('id')->whereNumber('row');
        Route::post('cycle/{id}/products/{row}/delete', [BuyingController::class, 'cycleProductDelete'])->whereNumber('id')->whereNumber('row');
        Route::get('stock-health', [BuyingController::class, 'stockHealth']);
        Route::post('cycle/{id}/whatsapp', [BuyingController::class, 'cycleWhatsapp'])->whereNumber('id');
        Route::get('src-report/landed/{id}', [BuyingController::class, 'repLanded'])->whereNumber('id');
        Route::get('period/{card}', fn (\Illuminate\Http\Request $r, string $card) => \App\Services\Period::forCard((int) $r->user()->id, $card, $r->query('period'), $r->query('from'), $r->query('to')))->where('card', '[a-z_]+');
        Route::get('buying/card/{card}', [BuyingController::class, 'card'])->where('card', '[a-z]+')->middleware(\App\Http\Middleware\AllCompaniesView::class);
        Route::get('buying/contacts', [BuyingController::class, 'contactsToday']);
        Route::post('buying/contacts/whatsapp', [BuyingController::class, 'contactsWa']);
        Route::get('buying/shipments', [BuyingController::class, 'shipBoard']);
        Route::get('src-report/in-transit', [BuyingController::class, 'repTransit']);
        Route::get('src-report/suppliers', [BuyingController::class, 'repSuppliers']);
        Route::get('src-report/inventory', [BuyingController::class, 'repInventory']);
        Route::get('src-report/investors', [BuyingController::class, 'repInvestors']);
        Route::get('src-report/outstanding', [BuyingController::class, 'repOutstanding']);
        Route::get('po/{id}/position', [BuyingController::class, 'poPosition'])->whereNumber('id');
        Route::post('src-payments/{id}/link-term', [BuyingController::class, 'linkTerm'])->whereNumber('id');
        Route::get('src-pick/cycles', [BuyingController::class, 'pickCycles']);
        Route::get('src-pick/pos', [BuyingController::class, 'pickPos']);
        Route::get('po/{id}/pdf', [BuyingController::class, 'poPdf'])->whereNumber('id');
        Route::post('po/{id}/send', [BuyingController::class, 'poSend'])->whereNumber('id');
        Route::get('po/{id}/documents', [BuyingController::class, 'poDocs'])->whereNumber('id');
        Route::get('cycle/{id}/documents', [BuyingController::class, 'cycleDocs'])->whereNumber('id');
        Route::get('src-product/{id}/documents', [BuyingController::class, 'productDocs'])->whereNumber('id');
        Route::get('cycle-product/{id}/documents', [BuyingController::class, 'cycleProductDocs'])->whereNumber('id');
        Route::post('cycle/{id}/repeat', [BuyingController::class, 'cycleRepeat'])->whereNumber('id');
        Route::get('grn/{id}/pdf', [BuyingController::class, 'grnPdf'])->whereNumber('id');
        Route::post('grn/{id}/claim', [BuyingController::class, 'grnClaim'])->whereNumber('id');
        Route::get('grn/{id}/claim', [BuyingController::class, 'grnClaimShow'])->whereNumber('id');
        Route::post('grn-lines/{lineId}/claim', [BuyingController::class, 'grnClaimLine'])->whereNumber('lineId');
        Route::post('payments/credit-note', [BuyingController::class, 'payCredit']);
        Route::get('src-doc-requirements', [BuyingController::class, 'docRequirements']);
        Route::post('src-doc-requirements', [BuyingController::class, 'docRequirementSave']);
        Route::post('rfq/{id}/accept', [BuyingController::class, 'acceptRfq'])->whereNumber('id');
        Route::post('po', [BuyingController::class, 'createPo']);
        Route::get('direct-po/prefill', [BuyingController::class, 'directPoPrefill']);
        Route::get('direct-po/supplier-for', [BuyingController::class, 'directPoSupplierFor']);
        Route::post('direct-po', [BuyingController::class, 'directPo']);
        Route::get('po/{id}', [BuyingController::class, 'po'])->whereNumber('id');
        Route::get('po/{id}/panel', [BuyingController::class, 'poPanel'])->whereNumber('id');
        Route::get('paper/{table}/{id}/panel', [BuyingController::class, 'paperPanel'])->whereIn('table', \App\Services\PaperCards::TABLES)->whereNumber('id');      // 15.3 / 15.4      // owner 10-12 07:52: the PO beside its list
        Route::post('po/{id}/confirm', [BuyingController::class, 'confirmPo'])->whereNumber('id');
        Route::post('po/{id}/landed', [BuyingController::class, 'landed'])->whereNumber('id');
        Route::post('po/{id}/landed/preview', [BuyingController::class, 'landedPreview'])->whereNumber('id');
        Route::get('landed/{runId}', [BuyingController::class, 'landedRun'])->whereNumber('runId');
        Route::post('landed-lines/{lineId}/override', [BuyingController::class, 'landedOverride'])->whereNumber('lineId');
        Route::post('pay', [BuyingController::class, 'pay']);
        Route::get('fx/note', [BuyingController::class, 'fxNote']);
        Route::get('pay/bank-info', [BuyingController::class, 'payBankInfo']);
        Route::post('supplier-banks/{id}/phone-check', [BuyingController::class, 'bankPhoneCheck'])->whereNumber('id');
        Route::post('shipment', [BuyingController::class, 'shipment']);
        Route::get('shipment/{id}/lines', [BuyingController::class, 'shipmentLines'])->whereNumber('id');
        Route::get('receive/open', [BuyingController::class, 'receiveOpen']);      // R-H-21 phone receiving
        Route::get('receive/product', [BuyingController::class, 'receiveProduct']);
        Route::post('grn', [BuyingController::class, 'grn']);
        Route::get('cycle/{id}/extras', [BuyingController::class, 'extras'])->whereNumber('id');
        Route::post('samples', [BuyingController::class, 'sample']);
        Route::post('samples/{id}/{step}', [BuyingController::class, 'sampleStep'])->whereNumber('id')->whereIn('step', ['received', 'decide', 'book']);
        Route::post('qc/photo', [BuyingController::class, 'qcPhoto']);
        Route::get('qc/photo/{id}', [BuyingController::class, 'qcPhotoShow'])->whereNumber('id');
        Route::post('qc', [BuyingController::class, 'qc']);
        Route::post('qc/{id}/action', [BuyingController::class, 'qcAction'])->whereNumber('id');
        Route::post('customs', [BuyingController::class, 'customs']);
        Route::post('customs/{id}/pay', [BuyingController::class, 'customsPay'])->whereNumber('id');
        Route::post('quick-buy', [BuyingController::class, 'quickBuy']);
        Route::get('buying/duplicate-check', [BuyingController::class, 'duplicateCheck']);
        Route::post('po/{id}/line', [BuyingController::class, 'poLine'])->whereNumber('id');
        Route::post('bank-lines/{id}/split', [MoneyController::class, 'split'])->whereNumber('id');
        Route::get('split-targets', [MoneyController::class, 'splitTargets']);
        Route::get('cash-forecast', [MoneyController::class, 'forecast']);
        Route::get('supplier-schedule', [MoneyController::class, 'supplierSchedule']);
        Route::post('supplier-schedule/{id}/not-owed', [MoneyController::class, 'termWaive'])->whereNumber('id');      // owner 10-12 13:03
        Route::post('grn/{id}/post', [BuyingController::class, 'postGrn'])->whereNumber('id');
        Route::match(['get', 'post'], 'fx', [BuyingController::class, 'fx']);
        Route::get('reports', [ReportController::class, 'index']);
        Route::get('reports/{key}', [ReportController::class, 'show'])->where('key', '[a-z_]+')->middleware(\App\Http\Middleware\AllCompaniesView::class);
        Route::get('reports/{key}/csv', [ReportController::class, 'csv'])->where('key', '[a-z_]+');
        Route::get('reports/team_engagements/xlsx', [ReportController::class, 'teamXlsx']);
        Route::get('my-account', [PartnerController::class, 'myAccount']);
        Route::post('my-account/notify', [PartnerController::class, 'myNotify']);
        Route::post('my-account/reinvest', [PartnerController::class, 'myReinvest']);
        Route::get('partners', [PartnerController::class, 'index']);
        Route::get('partners/waterfall', [PartnerController::class, 'waterfall']);
        Route::post('partners/split', [PartnerController::class, 'split']);
        Route::post('partners/split/{id}/retire', [PartnerController::class, 'retireSplit'])->whereNumber('id');
        Route::post('partners/route', [PartnerController::class, 'route']);
        Route::post('partners/adjust', [PartnerController::class, 'adjust']);
        Route::get('statements/{id}/pdf', [PartnerController::class, 'statementPdf'])->whereNumber('id');
        Route::get('partners/{id}', [PartnerController::class, 'show'])->whereNumber('id');
        Route::post('partners/agreement', [PartnerController::class, 'agreement']);
        Route::post('partners/agreement/{id}/end', [PartnerController::class, 'endAgreement'])->whereNumber('id');
        Route::post('partners/{id}/capital', [PartnerController::class, 'capital'])->whereNumber('id');
        Route::post('partners/{id}/withdraw', [PartnerController::class, 'withdraw'])->whereNumber('id');
        Route::post('partners/{id}/reinvest', [PartnerController::class, 'reinvest'])->whereNumber('id');
        Route::post('partners/{id}/onboarding', [PartnerController::class, 'onboarding'])->whereNumber('id');
        Route::get('close', [CloseController::class, 'overview']);
        Route::match(['get', 'post'], 'opening', [CloseController::class, 'opening']);      // R-G_CORE-87
        Route::post('opening/lock', [CloseController::class, 'openingLock']);
        Route::post('opening/unlock', [CloseController::class, 'openingUnlock']);
        Route::match(['get', 'post'], 'opening/rows', [CloseController::class, 'openingRows']);      // R-FIN-20 the cut-over wizard rows
        Route::get('close/month', [CloseController::class, 'page']);
        // Phase 12: the shop month file
        Route::get('risk-activity', [\App\Http\Controllers\RiskController::class, 'activity']);      // Phase 11.4
        Route::get('access/people', [\App\Http\Controllers\PersonAccessController::class, 'people']);      // Phase 13.1 / 13.2
        Route::post('feedback', [\App\Http\Controllers\FeedbackController::class, 'store']);      // Phase 13.2b
        Route::get('feedback', [\App\Http\Controllers\FeedbackController::class, 'index']);
        Route::get('feedback/meta', [\App\Http\Controllers\FeedbackController::class, 'meta']);
        Route::get('ref-codes', [\App\Http\Controllers\RefCodesController::class, 'index']);      // Phase 13.7 reference-code book
        Route::get('ref-codes/map', [\App\Http\Controllers\RefCodesController::class, 'map']);
        Route::post('ref-codes/{src}/{id}', [\App\Http\Controllers\RefCodesController::class, 'save'])->whereIn('src', ['opt', 'ref'])->whereNumber('id');
        Route::post('feedback/{id}/move', [\App\Http\Controllers\FeedbackController::class, 'move'])->whereNumber('id');
        Route::get('feedback/{id}/picture', [\App\Http\Controllers\FeedbackController::class, 'picture'])->whereNumber('id');
        Route::get('access/person/{id}', [\App\Http\Controllers\PersonAccessController::class, 'page'])->whereNumber('id');
        Route::get('access/grants/{id}', [\App\Http\Controllers\CoreExtrasController::class, 'grants'])->whereNumber('id');      // owner 19-12 19:38: access for a while
        Route::post('access/grants', [\App\Http\Controllers\CoreExtrasController::class, 'grantGive']);
        Route::post('access/grants/{id}/end', [\App\Http\Controllers\CoreExtrasController::class, 'grantEnd'])->whereNumber('id');
        Route::post('access/person/{id}/scope', [\App\Http\Controllers\PersonAccessController::class, 'scope'])->whereNumber('id');
        Route::post('access/person/{id}/right', [\App\Http\Controllers\PersonAccessController::class, 'right'])->whereNumber('id');
        Route::post('access/person/{id}/option', [\App\Http\Controllers\PersonAccessController::class, 'option'])->whereNumber('id');
        // owner 26-12 16:21: people and access on one page (AccessDesk), what a person did / has / needs (PersonActivity)
        Route::controller(\App\Http\Controllers\AccessDeskController::class)->prefix('access/desk')->group(function () {
            Route::get('', 'board'); Route::get('person/{id}', 'person')->whereNumber('id'); Route::post('save', 'save'); Route::post('new', 'create'); Route::post('act', 'act'); Route::post('stop', 'stop'); Route::post('open/{id}', 'open')->whereNumber('id');
            Route::post('undo/{id}', 'undo')->whereNumber('id'); Route::get('did/{id}', 'did')->whereNumber('id'); Route::get('about/{id}', 'about')->whereNumber('id'); Route::get('why/{id}', 'why')->whereNumber('id'); Route::post('words', 'words'); Route::get('shop/{id}', 'shop')->whereNumber('id'); Route::get('task/{id}', 'task')->whereNumber('id'); Route::post('outside/{id}', 'outsideAdd')->whereNumber('id'); Route::post('outside-back/{id}', 'outsideBack')->whereNumber('id');
        });
        Route::post('area-use', [\App\Http\Controllers\RiskController::class, 'areaUse']);      // Phase 11.10
        Route::post('access-review', [\App\Http\Controllers\RiskController::class, 'reviewApply']);
        Route::post('create-harvest', [\App\Http\Controllers\AppController::class, 'createHarvest']);      // owner 07-12: + Add pulls every make-button by itself
        Route::get('shop-month', [\App\Http\Controllers\ShopMonthController::class, 'overview']);
        Route::get('shop-month/history/{shop}', [\App\Http\Controllers\ShopMonthController::class, 'history'])->whereNumber('shop');
        Route::get('shop-month/doc/{id}', [\App\Http\Controllers\ShopMonthController::class, 'doc'])->whereNumber('id');
        Route::post('shop-month/doc/{id}/remove', [\App\Http\Controllers\ShopMonthController::class, 'removeDoc'])->whereNumber('id');
        Route::post('shop-month/fixed/{shop}', [\App\Http\Controllers\ShopMonthController::class, 'fixed'])->whereNumber('shop');
        Route::get('shop-month/{shop}/{month}', [\App\Http\Controllers\ShopMonthController::class, 'page'])->whereNumber('shop');
        Route::get('shop-month/{shop}/{month}/pdf', [\App\Http\Controllers\ShopMonthController::class, 'pdf'])->whereNumber('shop');
        Route::post('shop-month/{shop}/{month}/upload', [\App\Http\Controllers\ShopMonthController::class, 'upload'])->whereNumber('shop');
        Route::post('shop-month/{shop}/{month}/book', [\App\Http\Controllers\ShopMonthController::class, 'book'])->whereNumber('shop');
        Route::post('close/check', [CloseController::class, 'check']);
        Route::post('close/waive', [CloseController::class, 'waive']);
        Route::post('close/lock', [CloseController::class, 'lock']);
        Route::get('money', [MoneyController::class, 'dashboard'])->middleware(\App\Http\Middleware\AllCompaniesView::class);
        Route::get('profit/trace', [MoneyController::class, 'profitTrace'])->middleware(\App\Http\Middleware\AllCompaniesView::class);      // MR-1285
        Route::get('profit', [MoneyController::class, 'profit'])->middleware(\App\Http\Middleware\AllCompaniesView::class);
        Route::get('refunds', [MoneyController::class, 'refunds']);
        Route::post('refunds/manual', [MoneyController::class, 'refundManual']);
        Route::post('refunds/{id}', [MoneyController::class, 'refundDecide'])->whereNumber('id');
        Route::get('refunds/{id}/candidates', [MoneyController::class, 'refundCandidates'])->whereNumber('id');
        Route::post('refunds/{id}/{what}', [MoneyController::class, 'refundExtra'])->whereNumber('id');
        Route::get('bank', [MoneyController::class, 'bank']);
        Route::post('bank', [MoneyController::class, 'bankCreate']);
        Route::post('bank/{id}/import', [MoneyController::class, 'bankImport'])->whereNumber('id');
        Route::post('bank/{id}/import/check', [MoneyController::class, 'bankImportCheck'])->whereNumber('id');
        Route::post('bank/import/apply', [MoneyController::class, 'bankImportApply']);
        Route::get('settings/finance', [MoneyController::class, 'financeSettings']);
        Route::post('settings/finance', [MoneyController::class, 'financeSettingSave']);
        Route::post('settings/finance/company', [MoneyController::class, 'financeCompanySave']);
        Route::post('bank/{id}/match', [MoneyController::class, 'rematch'])->whereNumber('id');
        Route::post('bank-lines/{id}/{what}', [MoneyController::class, 'lineAction'])->whereNumber('id')->whereIn('what', ['categorise', 'transfer', 'ignore', 'unmatch', 'payout', 'many', 'match']);
        Route::get('bank-lines/{id}/targets', [MoneyController::class, 'matchTargets'])->whereNumber('id');      // R-FIN-28
        Route::get('bank-lines/{id}/payables', [MoneyController::class, 'payables'])->whereNumber('id');      // R-FIN-70
        Route::get('bank-lines/{id}/payouts', [MoneyController::class, 'payouts'])->whereNumber('id');
        Route::get('money/export/ledger', [MoneyController::class, 'exportLedger']);
        Route::get('money/export/valuation', [MoneyController::class, 'exportValuation']);
        Route::get('money/report-board', [MoneyController::class, 'reportBoard']);
        Route::get('money/alerts', [MoneyController::class, 'alerts']);
        Route::get('money/product-profit', [MoneyController::class, 'productProfit']);
        Route::match(['get', 'post'], 'money/stock-snapshot', [MoneyController::class, 'stockSnapshot']);
        Route::post('money/alerts/run', [MoneyController::class, 'alertsRun']);
        Route::post('money/alerts/{code}', [MoneyController::class, 'alertRule'])->where('code', 'FA[0-9]+');
        Route::get('expenses', [MoneyController::class, 'expenses']);
        Route::post('expenses', [MoneyController::class, 'expenseAdd']);
        Route::post('expenses/{id}/cancel', [MoneyController::class, 'expenseCancel'])->whereNumber('id');
        Route::get('approvals', [MoneyController::class, 'approvals']);
        Route::post('approvals/{id}', [MoneyController::class, 'decide'])->whereNumber('id');
        Route::get('settlements', [MoneyController::class, 'settlements']);
        Route::post('settlements/import', [MoneyController::class, 'settlementImport']);
        Route::post('settlements/post-all', [MoneyController::class, 'settlementPostAll']);
        Route::post('settlements/{id}/{step}', [MoneyController::class, 'settlementStep'])->whereNumber('id')->whereIn('step', ['post', 'unpost']);
        Route::post('print', [PrintController::class, 'print']);
        Route::get('label-designs', [PrintController::class, 'designs']);      // MR-0134
        Route::get('label-designs/products', [PrintController::class, 'designProducts']);
        Route::post('label-designs', [PrintController::class, 'designSave']);
        Route::post('label-designs/{id}/remove', [PrintController::class, 'designRemove'])->whereNumber('id');
        Route::match(['get', 'post'], 'label-designs/preview', [PrintController::class, 'designPreview']);
        Route::get('print-jobs', [PrintController::class, 'queue']);
        Route::get('print-jobs/{id}/pdf', [PrintController::class, 'pdf'])->whereNumber('id');
        Route::post('print-jobs/{id}/reprint', [PrintController::class, 'reprint'])->whereNumber('id');
        Route::post('print-jobs/{id}/problem', [PrintController::class, 'problem'])->whereNumber('id');
        Route::get('printers', [PrintController::class, 'printers']);
        Route::post('printers', [PrintController::class, 'savePrinter']);
        Route::post('printers/{id}/status', [PrintController::class, 'status'])->whereNumber('id');
        Route::get('printers/media', [PrintController::class, 'mediaBoard']);      // R-G_CORE-114
        Route::post('printers/{id}/media', [PrintController::class, 'switchMedia'])->whereNumber('id');
        Route::post('printers/{id}/test', [PrintController::class, 'test'])->whereNumber('id');
        Route::post('printers/{id}/test-result', [PrintController::class, 'testResult'])->whereNumber('id');
        Route::post('printers/{id}/replace', [PrintController::class, 'replace'])->whereNumber('id');
        Route::post('print-routes', [PrintController::class, 'route']);
        Route::get('orders', [OrdersController::class, 'board']);
        Route::get('sales', [OrdersController::class, 'saleLines'])->middleware(\App\Http\Middleware\AllCompaniesView::class);
        Route::get('marketplaces', [OrdersController::class, 'marketplaces']);
        Route::post('marketplaces', [OrdersController::class, 'marketplaceSave']);
        Route::post('marketplaces/country', [OrdersController::class, 'marketplaceCountry']);
        Route::get('marketplaces/iso', [OrdersController::class, 'marketplaceIso']);
        Route::get('marketplaces/{mp}/questions', [OrdersController::class, 'marketplaceQuestions'])->whereNumber('mp');
        Route::post('marketplaces/{mp}/questions', [OrdersController::class, 'marketplaceQuestionSave'])->whereNumber('mp');
        Route::get('shops/{shop}/checklist', [OrdersController::class, 'shopChecklist'])->whereNumber('shop');
        Route::post('shops/{shop}/checklist', [OrdersController::class, 'shopChecklistTick'])->whereNumber('shop');
        Route::get('carriers/matrix', [OrdersController::class, 'carrierMatrix']);
        Route::get('carriers/cheapest', [OrdersController::class, 'carrierCheapest']);
        Route::get('carriers/rates/{kind}/{id}', [OrdersController::class, 'carrierRateHistory'])->where('kind', 'carrier|packing')->whereNumber('id');
        Route::post('carriers/{what}', [OrdersController::class, 'carrierSave'])->where('what', 'carrier|package|service|packing|preset|preset-delete|rate');
        Route::get('shop-reminders', [OrdersController::class, 'shopReminders']);
        Route::post('shop-reminders', [OrdersController::class, 'shopReminderSave']);
        Route::post('shop-reminders/template', [OrdersController::class, 'shopReminderTemplate']);
        Route::post('shop-reminders/{id}/{what}', [OrdersController::class, 'shopReminderDo'])->whereNumber('id')->where('what', 'resolve|revert|remove');
        Route::get('va-statements', [OrdersController::class, 'vaStatements']);
        Route::get('payroll', [OrdersController::class, 'payroll']);      // owner 17-12 team pay
        Route::get('payroll/slip/{id}', [OrdersController::class, 'payrollSlip'])->whereNumber('id');
        Route::get('payroll/preview', [OrdersController::class, 'payrollPreview']);
        Route::get('payroll/contracts', [OrdersController::class, 'payrollContracts']);
        Route::get('payroll/setup', [OrdersController::class, 'paySetup']);
        Route::post('payroll/setup/apply', [OrdersController::class, 'paySetupApply']);
        Route::post('payroll/{id}/reopen', [OrdersController::class, 'payrollReopen'])->whereNumber('id');
        Route::get('payroll/slip/{id}/pdf', [OrdersController::class, 'payrollSlipPdf'])->whereNumber('id');
        Route::post('payroll/slip/{id}/send', [OrdersController::class, 'payrollSlipSend'])->whereNumber('id');
        Route::post('payroll/slip/{id}/waive', [OrdersController::class, 'payrollWaive'])->whereNumber('id');
        Route::post('payroll/import', [OrdersController::class, 'payrollImport']);
        Route::get('payroll/import/unmatched', [OrdersController::class, 'payrollUnmatched']);
        Route::post('payroll/import/choose', [OrdersController::class, 'payrollChoose']);
        Route::post('payroll/rules', [OrdersController::class, 'payrollRules']);
        Route::post('payroll/import/skip', [OrdersController::class, 'payrollSkip']);
        Route::post('payroll/import/rematch', [OrdersController::class, 'payrollRematch']);
        Route::get('payroll/import/months', [OrdersController::class, 'payrollImportMonths']);
        Route::post('payroll/contracts/{id}', [OrdersController::class, 'payrollContractSave'])->whereNumber('id');
        Route::post('payroll/estimate', [OrdersController::class, 'payrollEstimate']);
        Route::post('payroll/run', [OrdersController::class, 'payrollRun']);
        Route::post('payroll/{id}/approve', [OrdersController::class, 'payrollApprove'])->whereNumber('id');
        Route::post('payroll/slip/{id}/mark', [OrdersController::class, 'payrollMark'])->whereNumber('id');
        Route::get('va-statements/preview', [OrdersController::class, 'vaStatementPreview']);
        Route::post('va-statements', [OrdersController::class, 'vaStatementMake']);
        Route::post('va-statements/{id}/approve', [OrdersController::class, 'vaStatementApprove'])->whereNumber('id');
        Route::post('va-statements/{id}/reject', [OrdersController::class, 'vaStatementReject'])->whereNumber('id');
        Route::get('va-statements/{id}/pdf', [OrdersController::class, 'vaStatementPdf'])->whereNumber('id');
        Route::get('shops/labels', [OrdersController::class, 'shopLabels']);
        Route::get('sales/reports/annual', [OrdersController::class, 'saleReportAnnual'])->middleware(\App\Http\Middleware\AllCompaniesView::class);
        Route::get('sales/reports/detailed', [OrdersController::class, 'saleReportDetailed'])->middleware(\App\Http\Middleware\AllCompaniesView::class);
        Route::get('sales/reports/{report}/{format}', [OrdersController::class, 'saleReportDownload'])->where(['report' => 'annual|detailed', 'format' => 'csv|xlsx|pdf']);
        Route::post('sales/import/{id}/refresh-va', [OrdersController::class, 'saleRefreshVa'])->whereNumber('id');
        Route::post('sales/{id}/margin-accept', [OrdersController::class, 'saleMarginAccept'])->whereNumber('id');
        Route::get('sales/ds-conflicts', [OrdersController::class, 'saleDsConflicts']);
        Route::post('sales/{id}/ds-pick', [OrdersController::class, 'saleDsPick'])->whereNumber('id');
        Route::post('sales/out-of-period', [OrdersController::class, 'saleOutOfPeriod']);
        Route::get('sales/bulk-delete', [OrdersController::class, 'saleBulkPreview']);
        Route::post('sales/bulk-delete', [OrdersController::class, 'saleBulkDelete']);
        Route::post('sales/rematch', [OrdersController::class, 'saleRematch']);
        Route::get('sales/not-matched.csv', [OrdersController::class, 'saleNotMatchedCsv']);
        Route::get('sales/{id}/match', [OrdersController::class, 'saleMatch'])->whereNumber('id');
        Route::get('sales/{id}/ds-candidates', [OrdersController::class, 'saleDsCandidates'])->whereNumber('id');
        Route::post('sales/{id}/ds-link', [OrdersController::class, 'saleDsLink'])->whereNumber('id');
        Route::post('sales/{id}/ds-unlink', [OrdersController::class, 'saleDsUnlink'])->whereNumber('id');
        Route::post('sales/view-columns', [OrdersController::class, 'saleViewColumns']);
        Route::get('sales/extra/{mp}', [OrdersController::class, 'saleExtra'])->whereNumber('mp');
        Route::post('sales/extra/{mp}', [OrdersController::class, 'saleExtraSave'])->whereNumber('mp');
        Route::post('sales/export/queue', [OrdersController::class, 'saleExportQueue']);
        Route::get('sales/export/job/{id}', [OrdersController::class, 'saleExportJob'])->whereNumber('id');
        Route::get('sales/export/check', [OrdersController::class, 'saleExportCheck']);
        Route::get('sales/export', [OrdersController::class, 'saleExport']);
        Route::get('sales/carrier-file', [OrdersController::class, 'saleCarrierFile']);
        Route::get('gen1', [OrdersController::class, 'gen1List']);
        Route::get('gen1/{id}/{view}', [OrdersController::class, 'gen1'])->whereNumber('id')->whereIn('view', ['summary', 'sales', 'buys', 'match']);
        Route::get('gen1/meta', [OrdersController::class, 'gen1Meta']);      // R-A_SALES-58
        Route::post('gen1', [OrdersController::class, 'gen1Create']);
        Route::get('gen1/{id}/head', [OrdersController::class, 'gen1Head'])->whereNumber('id');
        Route::post('gen1/{id}/delete', [OrdersController::class, 'gen1Delete'])->whereNumber('id');
        Route::post('gen1/{id}/sale-remove', [OrdersController::class, 'gen1SaleRemove'])->whereNumber('id');
        Route::post('gen1/{id}/sale-file/{step}', [OrdersController::class, 'gen1SaleFile'])->whereNumber('id')->whereIn('step', ['check', 'import']);      // R-A_SALES-54 / 55
        Route::post('gen1/{id}/buy-file/{step}', [OrdersController::class, 'gen1BuyFile'])->whereNumber('id')->whereIn('step', ['check', 'import']);      // R-A_SALES-56
        Route::get('sales/unlock', [OrdersController::class, 'saleUnlockInfo']);
        Route::post('sales/unlock', [OrdersController::class, 'saleUnlock']);
        Route::get('fulfilment', [OrdersController::class, 'fulfilment']);
        Route::post('fulfilment', [OrdersController::class, 'fulfilmentSave']);
        Route::post('fulfilment/bulk', [OrdersController::class, 'fulfilmentBulk']);
        Route::post('fulfilment/close-daily', [OrdersController::class, 'fulfilmentCloseDaily']);
        Route::post('fulfilment/import', [OrdersController::class, 'fulfilmentImport']);
        Route::get('profiles', [OrdersController::class, 'profiles']);
        Route::get('acc-company/{id}', [OrdersController::class, 'accCompany'])->whereNumber('id');
        Route::post('acc-company/{id}', [OrdersController::class, 'accCompanySave'])->whereNumber('id');
        Route::get('profiles/{id}/mappings', [OrdersController::class, 'profileMappings'])->whereNumber('id');
        Route::post('profiles/{id}/report', [OrdersController::class, 'profileReportSave'])->whereNumber('id');
        Route::post('profiles/{id}/bucket', [OrdersController::class, 'profileBucketSave'])->whereNumber('id');
        Route::post('close/hub-figures', [OrdersController::class, 'hubFigures']);
        Route::post('csv-convert', [OrdersController::class, 'csvConvertUpload']);
        Route::post('csv-convert/format', [OrdersController::class, 'csvConvertFormat']);
        Route::post('csv-convert/format/{id}/delete', [OrdersController::class, 'csvConvertFormatDelete'])->whereNumber('id');
        Route::post('csv-convert/format/{id}/approve', [OrdersController::class, 'csvConvertFormatApprove'])->whereNumber('id');      // R-D-54
        Route::post('csv-convert/preview', [OrdersController::class, 'csvConvertPreview']);
        Route::post('csv-convert/download', [OrdersController::class, 'csvConvertDownload']);
        Route::post('csv-convert/queue', [OrdersController::class, 'csvConvertQueue']);
        Route::post('csv-convert/update', [OrdersController::class, 'csvConvertUpdate']);
        Route::post('csv-convert/update/undo', [OrdersController::class, 'csvConvertUndo']);
        Route::post('fulfilment/{id}', [OrdersController::class, 'fulfilmentSave'])->whereNumber('id');
        Route::get('sale-cases', [OrdersController::class, 'saleCases']);
        Route::get('sale-cases/types', [OrdersController::class, 'saleCaseTypes']);
        Route::post('sales/{id}/case', [OrdersController::class, 'saleCaseRaise'])->whereNumber('id');
        Route::post('sale-cases/{id}/facts', [OrdersController::class, 'saleCaseFacts'])->whereNumber('id');      // R-A_SALES-90
        Route::get('sale-cases/{id}', [OrdersController::class, 'saleCaseThread'])->whereNumber('id');
        Route::post('sale-cases/{id}/{what}', [OrdersController::class, 'saleCaseDo'])->whereNumber('id');
        Route::get('shop-health', [OrdersController::class, 'shopHealth']);
        Route::post('shop-health', [OrdersController::class, 'shopHealthSave']);
        Route::post('shop-health/import', [OrdersController::class, 'shopHealthImport']);
        Route::get('shop-health/{shop}/trend', [OrdersController::class, 'shopHealthTrend'])->whereNumber('shop');
        Route::get('ds-orders', [OrdersController::class, 'dsOrders']);
        Route::get('ds-orders/{id}', [OrdersController::class, 'dsOrder'])->whereNumber('id');
        Route::get('ds-orders/{id}/sales', [OrdersController::class, 'dsOrderSales'])->whereNumber('id');
        Route::post('ds-orders/{id}/rematch', [OrdersController::class, 'dsOrderRematch'])->whereNumber('id');
        Route::post('ds-orders/{id}/delete', [OrdersController::class, 'dsOrderDelete'])->whereNumber('id');
        Route::get('ds-upload', [OrdersController::class, 'dsUploadHome']);
        Route::post('ds-upload', [OrdersController::class, 'dsUploadStage']);
        Route::post('ds-upload/run', [OrdersController::class, 'dsUploadRun']);
        Route::get('ds-upload/{id}/errors', [OrdersController::class, 'dsUploadErrors'])->whereNumber('id');
        Route::post('ds-upload/{id}/undo', [OrdersController::class, 'dsUploadUndo'])->whereNumber('id');
        Route::post('ds-upload/platform', [OrdersController::class, 'dsPlatformAdd']);
        Route::get('sales/import', [OrdersController::class, 'saleImportHome']);
        Route::get('sales/import/fee', [OrdersController::class, 'saleImportFee']);
        Route::get('sales/import/name', [OrdersController::class, 'saleImportName']);
        Route::post('sales/import/detect', [OrdersController::class, 'saleImportDetect']);
        Route::post('sales/import', [OrdersController::class, 'saleImportRun']);
        Route::get('sales/import/sku', [OrdersController::class, 'saleImportSku']);
        Route::get('customer/{id}', [OrdersController::class, 'customer'])->whereNumber('id');      // MR-0072 customer page
        Route::post('customer/{id}/flag', [OrdersController::class, 'customerFlag'])->whereNumber('id');
        Route::post('customers/sync', [OrdersController::class, 'customersSync']);
        Route::get('customers', [OrdersController::class, 'customers']);
        Route::post('sales/import/restore', [OrdersController::class, 'saleImportRestore']);
        Route::get('sales/import/{id}/errors', [OrdersController::class, 'saleImportErrors'])->whereNumber('id');
        Route::get('sales/import/{id}/unmatched', [OrdersController::class, 'saleImportUnmatched'])->whereNumber('id');
        Route::post('sales/import/{id}/delete', [OrdersController::class, 'saleImportDelete'])->whereNumber('id');
        Route::post('sales/link/{id}', [OrdersController::class, 'saleImportLink'])->whereNumber('id');
        Route::get('sales/columns/{mp}', [OrdersController::class, 'saleColumns'])->whereNumber('mp');
        Route::post('sales/columns/{mp}', [OrdersController::class, 'saleColumnsSave'])->whereNumber('mp');
        Route::post('sales/columns/{mp}/propose', [OrdersController::class, 'saleColumnsPropose'])->whereNumber('mp');
        Route::post('sales/columns/{mp}/learn', [OrdersController::class, 'saleColumnsLearn'])->whereNumber('mp');
        Route::get('sales/month', [OrdersController::class, 'saleMonthInfo']);
        Route::post('sales/month/delete', [OrdersController::class, 'saleDeleteMonth']);
        Route::post('sales/restore', [OrdersController::class, 'saleRestore']);
        Route::post('sales/{id}/edit', [OrdersController::class, 'saleEdit'])->whereNumber('id');
        Route::get('sales/{id}/carrier', [OrdersController::class, 'saleCarrierOptions'])->whereNumber('id');
        Route::post('sales/{id}/carrier', [OrdersController::class, 'saleCarrier'])->whereNumber('id');
        Route::get('sales/{id}/refund', [OrdersController::class, 'saleRefundInfo'])->whereNumber('id');
        Route::post('sales/{id}/refund', [OrdersController::class, 'saleRefund'])->whereNumber('id');
        Route::post('sales/{id}/delete', [OrdersController::class, 'saleDelete'])->whereNumber('id');
        Route::get('sales/{id}/log', [OrdersController::class, 'saleLog'])->whereNumber('id');
        Route::get('sales/{id}/details', [OrdersController::class, 'saleDetails'])->whereNumber('id');
        Route::post('orders', [OrdersController::class, 'enter']);
        Route::post('orders/import', [OrdersController::class, 'importFile']);
        Route::get('labels', [OrdersController::class, 'labels']);
        Route::get('tracking-upload', [OrdersController::class, 'trackingUpload']);
        Route::get('tracking-due', [OrdersController::class, 'trackingDue']);
        Route::get('tracking-due/{shop}/export', [OrdersController::class, 'trackingDueExport'])->whereNumber('shop');
        Route::post('tracking-layouts', [OrdersController::class, 'saveTrackingLayout']);
        Route::get('import-history', [AdminController::class, 'importHistory']);
        Route::get('old-tool-check', [AdminController::class, 'oldToolCheck']);      // owner 27-11 01:30
        Route::get('legacy-compare', [AdminController::class, 'legacyCompare']);
        Route::get('merges', [AdminController::class, 'merges']);
        Route::post('merges', [AdminController::class, 'mergeDo']);
        Route::post('merges/{id}/undo', [AdminController::class, 'mergeUndo'])->whereNumber('id');
        Route::get('person-codes', [AdminController::class, 'personCodes']); Route::post('person-codes', [AdminController::class, 'personCodesApply']); Route::post('person-codes/{id}/undo', [AdminController::class, 'personCodesUndo'])->whereNumber('id');      // 8.2f
        Route::get('people/{id}/handover', [AdminController::class, 'handoverPreview'])->whereNumber('id'); Route::post('people/{id}/handover', [AdminController::class, 'handoverRun'])->whereNumber('id'); Route::post('handovers/{id}/undo', [AdminController::class, 'handoverUndo'])->whereNumber('id');      // THE BIG PLAN 8.1f
        Route::post('merges/dismiss', [AdminController::class, 'mergeDismiss']);
        Route::get('registry', [AdminController::class, 'registry']);
        Route::post('labels/import', [OrdersController::class, 'labelImport']);
        Route::post('labels/{id}/pick', [OrdersController::class, 'labelPick'])->whereNumber('id');
        Route::post('labels/batch/{id}/undo', [OrdersController::class, 'labelUndo'])->whereNumber('id');
        Route::get('labels/file/{id}', [OrdersController::class, 'labelFile'])->whereNumber('id');
        Route::post('orders/{id}/cancel', [OrdersController::class, 'cancel'])->whereNumber('id');
        Route::post('orders/{id}/reserve', [OrdersController::class, 'reserveNow'])->whereNumber('id');      // 15.5
        Route::post('pick-lists', [OrdersController::class, 'buildPick']);
        Route::get('pick-lists/{id}', [OrdersController::class, 'pickList'])->whereNumber('id');
        Route::get('pick-lists', [OrdersController::class, 'pickLists']);      // R-H-28
        Route::post('pick-lists/{id}/release', [OrdersController::class, 'pickRelease'])->whereNumber('id');
        Route::post('pick-lists/{id}/reassign', [OrdersController::class, 'pickReassign'])->whereNumber('id');
        Route::post('pick-lines/{lineId}', [OrdersController::class, 'pick'])->whereNumber('lineId');
        Route::post('pick-lines/{lineId}/scan', [OrdersController::class, 'pickScan'])->whereNumber('lineId');      // R-H-26
        Route::post('pick-empty', [OrdersController::class, 'pickEmpty']);
        Route::post('pack', [OrdersController::class, 'pack']);
        Route::get('lost-parcels', [OrdersController::class, 'lostParcels']);
        Route::post('lost-parcels/{id}/{act}', [OrdersController::class, 'lostParcelAct'])->whereNumber('id')->where('act', 'open|claim|settle|resend');
        Route::get('pack/check', [OrdersController::class, 'packCheck']);
        Route::post('pack/short', [OrdersController::class, 'packShort']);
        Route::post('handover', [OrdersController::class, 'openHandover']);
        Route::post('handover/{id}/scan', [OrdersController::class, 'scan'])->whereNumber('id');
        Route::post('handover/{id}/close', [OrdersController::class, 'closeHandover'])->whereNumber('id');
        Route::post('handover/{id}/unscan', [OrdersController::class, 'unscan'])->whereNumber('id');      // R-H-35
        Route::get('handover/recent', [OrdersController::class, 'handoverRecent']);
        Route::post('parcels/{id}/void', [OrdersController::class, 'voidLabel'])->whereNumber('id');      // R-H-32
        Route::get('slotting', [OrdersController::class, 'slotting']);      // R-H-50
        Route::post('slotting/{id}', [OrdersController::class, 'slottingDecide'])->whereNumber('id');
        Route::post('parcels/{id}/new-label', [OrdersController::class, 'newLabel'])->whereNumber('id');
        Route::post('sales/{id}/address', [OrdersController::class, 'address'])->whereNumber('id');
        Route::post('sales/{id}/putback', [OrdersController::class, 'putback'])->whereNumber('id');      // R-H-17
        Route::get('confirm', [OrdersController::class, 'confirmPreview']);
        Route::post('confirm', [OrdersController::class, 'confirm']);
        Route::get('returns', [OrdersController::class, 'returns']);
        Route::post('returns', [OrdersController::class, 'receiveReturn']);
        Route::get('tasks', [WorkController::class, 'tasks']);
        Route::get('tasks/dashboard', [WorkController::class, 'tasksDashboard']);
        Route::get('tasks/team', [WorkController::class, 'tasksTeam']);
        Route::get('compliance', [\App\Http\Controllers\InvoicesController::class, 'compliance']);      // R-ACC-1 … 9
        Route::post('compliance/{id}', [\App\Http\Controllers\InvoicesController::class, 'complianceUpdate'])->whereNumber('id');      // R-ACC-10
        Route::post('compliance/{id}/document', [\App\Http\Controllers\InvoicesController::class, 'complianceDocument'])->whereNumber('id');
        Route::post('compliance/generate', [\App\Http\Controllers\InvoicesController::class, 'complianceGenerate']);
        Route::get('old-entry', [\App\Http\Controllers\BuyingController::class, 'oldEntryMeta']);      // R-B_SOURCING-5 / 8 / 13
        Route::get('old-entry/rate', [\App\Http\Controllers\BuyingController::class, 'oldEntryRate']);
        Route::post('old-entry', [\App\Http\Controllers\BuyingController::class, 'oldEntrySave']);
        Route::post('old-entry/csv/check', [\App\Http\Controllers\BuyingController::class, 'oldEntryCheck']);      // dry run – never writes
        Route::post('old-entry/csv', [\App\Http\Controllers\BuyingController::class, 'oldEntryCsv']);
        Route::post('old-entry/csv/{job}/undo', [\App\Http\Controllers\BuyingController::class, 'oldEntryUndo'])->whereNumber('job');
        Route::post('cycles/csv/{step}', [\App\Http\Controllers\BuyingController::class, 'cycleCsv'])->whereIn('step', ['check', 'import']);      // R-B_SOURCING-14 (check never writes)
        Route::post('cycles/csv/{job}/undo', [\App\Http\Controllers\BuyingController::class, 'cycleCsvUndo'])->whereNumber('job');
        Route::post('supplier-orders/{step}', [\App\Http\Controllers\BuyingController::class, 'supplierOrders'])->whereIn('step', ['check', 'import']);      // R-A_SALES-80
        Route::match(['get', 'post'], 'supplier-orders/match', [\App\Http\Controllers\BuyingController::class, 'supplierOrdersMatch']);      // GET = check, POST = apply
        Route::post('supplier-orders/quick-buy', [\App\Http\Controllers\BuyingController::class, 'supplierOrdersQuickBuy']);
        Route::get('supplier-orders/template', [\App\Http\Controllers\BuyingController::class, 'supplierOrdersTemplate']);
        Route::get('po/{po}/share-links', [\App\Http\Controllers\ShareController::class, 'index'])->whereNumber('po');      // R-B_SOURCING-64
        Route::post('po/{po}/share-links', [\App\Http\Controllers\ShareController::class, 'create'])->whereNumber('po');
        Route::post('po/{po}/ship-date/accept', [\App\Http\Controllers\ShareController::class, 'acceptDate'])->whereNumber('po');
        Route::post('suppliers/{id}/upload-link', [\App\Http\Controllers\ShareController::class, 'supplierLink'])->whereNumber('id');      // owner 26-11 21:31 supplier upload link
        Route::get('supplier-inbox', [\App\Http\Controllers\ShareController::class, 'supplierInbox']);
        Route::post('supplier-inbox/{id}', [\App\Http\Controllers\ShareController::class, 'supplierDecide'])->whereNumber('id');
        Route::get('supplier-inbox/{id}/file', [\App\Http\Controllers\ShareController::class, 'supplierFile'])->whereNumber('id');
        Route::post('share-links/{id}/revoke', [\App\Http\Controllers\ShareController::class, 'revoke'])->whereNumber('id');
        Route::post('src/brands/add', [\App\Http\Controllers\BuyingController::class, 'brandAdd']);      // R-B_SOURCING-12
        Route::get('cycles/csv/template', [\App\Http\Controllers\BuyingController::class, 'cycleCsvTemplate']);
        Route::get('old-entry/template', [\App\Http\Controllers\BuyingController::class, 'oldEntryTemplate']);
        Route::get('preset-groups', [\App\Http\Controllers\PresetGroupController::class, 'index']);      // R-D-62
        Route::post('preset-groups', [\App\Http\Controllers\PresetGroupController::class, 'store']);
        Route::post('preset-groups/sort', [\App\Http\Controllers\PresetGroupController::class, 'sort']);
        Route::post('preset-groups/{id}', [\App\Http\Controllers\PresetGroupController::class, 'update'])->whereNumber('id');
        Route::post('preset-groups/{id}/star', [\App\Http\Controllers\PresetGroupController::class, 'star'])->whereNumber('id');
        Route::post('preset-groups/{id}/copy', [\App\Http\Controllers\PresetGroupController::class, 'copy'])->whereNumber('id');
        Route::delete('preset-groups/{id}', [\App\Http\Controllers\PresetGroupController::class, 'destroy'])->whereNumber('id');
        Route::get('preset-groups/{id}/combos', [\App\Http\Controllers\PresetGroupController::class, 'combos'])->whereNumber('id');      // R-D-63
        Route::post('preset-groups/{id}/presets', [\App\Http\Controllers\PresetGroupController::class, 'addPresets'])->whereNumber('id');
        Route::get('carrier-dropdown', [\App\Http\Controllers\PresetGroupController::class, 'dropdown']);      // R-D-65
        Route::get('carrier-values/review', [\App\Http\Controllers\PresetGroupController::class, 'review']);      // R-D-66
        Route::post('carrier-values/review/{id}', [\App\Http\Controllers\PresetGroupController::class, 'resolve'])->whereNumber('id');
        Route::get('preset-groups/{id}/items', [\App\Http\Controllers\PresetGroupController::class, 'items'])->whereNumber('id');      // R-D-64
        Route::post('preset-groups/{id}/items/{preset}/pin', [\App\Http\Controllers\PresetGroupController::class, 'itemPin'])->whereNumber('id')->whereNumber('preset');
        Route::post('preset-groups/{id}/items/order', [\App\Http\Controllers\PresetGroupController::class, 'itemOrder'])->whereNumber('id');
        Route::post('preset-groups/{id}/items/default', [\App\Http\Controllers\PresetGroupController::class, 'itemDefault'])->whereNumber('id');
        Route::delete('preset-groups/{id}/items/{preset}', [\App\Http\Controllers\PresetGroupController::class, 'itemRemove'])->whereNumber('id')->whereNumber('preset');
        Route::post('preset-groups/{id}/scope', [\App\Http\Controllers\PresetGroupController::class, 'scope'])->whereNumber('id');
        Route::get('preset-groups/{id}/history', [\App\Http\Controllers\PresetGroupController::class, 'history'])->whereNumber('id');
        Route::get('listings-qty', [\App\Http\Controllers\PurchaseAuditController::class, 'listingQty']);      // R-H-20
        Route::get('listings-qty/export', [\App\Http\Controllers\PurchaseAuditController::class, 'listingQtyCsv']);
        Route::get('listings-qty/zero', [\App\Http\Controllers\PurchaseAuditController::class, 'listingZero']);
        Route::post('listings-qty/zero', [\App\Http\Controllers\PurchaseAuditController::class, 'listingZeroCsv']);
        Route::get('listings-import', [\App\Http\Controllers\PurchaseAuditController::class, 'listingBatches']);      // R-D-59
        Route::post('listings-import', [\App\Http\Controllers\PurchaseAuditController::class, 'listings']);
        Route::post('listings-import/{job}/undo', [\App\Http\Controllers\PurchaseAuditController::class, 'listingsUndo'])->whereNumber('job');
        Route::post('money/finance-report', [\App\Http\Controllers\MoneyController::class, 'financeReport']);      // R-FIN-22
        Route::get('purchase-audit', [\App\Http\Controllers\PurchaseAuditController::class, 'index']);      // R-A_SALES-60 … 64
        Route::post('purchase-audit', [\App\Http\Controllers\PurchaseAuditController::class, 'create']);
        Route::get('purchase-audit/suppliers', [\App\Http\Controllers\PurchaseAuditController::class, 'suppliers']);
        Route::post('purchase-audit/suppliers/{vendor}', [\App\Http\Controllers\PurchaseAuditController::class, 'profile'])->whereNumber('vendor');
        Route::get('purchase-audit/{id}', [\App\Http\Controllers\PurchaseAuditController::class, 'show'])->whereNumber('id');
        Route::post('purchase-audit/{id}/ebay', [\App\Http\Controllers\PurchaseAuditController::class, 'ebay'])->whereNumber('id');
        Route::post('purchase-audit/{id}/supplier/{vendor}', [\App\Http\Controllers\PurchaseAuditController::class, 'supplier'])->whereNumber(['id', 'vendor']);
        Route::match(['get', 'post'], 'purchase-audit/{id}/gd-copy/{vendor}', [\App\Http\Controllers\PurchaseAuditController::class, 'gdCopy'])->whereNumber(['id', 'vendor']);      // R-G_CORE-81 (GET = preview)
        Route::post('purchase-audit/gd-copy/undo/{job}', [\App\Http\Controllers\PurchaseAuditController::class, 'gdCopyUndo'])->whereNumber('job');
        Route::post('purchase-audit/{id}/accept/{sale}', [\App\Http\Controllers\PurchaseAuditController::class, 'accept'])->whereNumber(['id', 'sale']);
        Route::post('purchase-audit/{id}/status', [\App\Http\Controllers\PurchaseAuditController::class, 'status'])->whereNumber('id');
        Route::post('purchase-audit/{id}/delete', [\App\Http\Controllers\PurchaseAuditController::class, 'destroy'])->whereNumber('id');
        Route::post('purchase-audit/{id}/create-missing', [\App\Http\Controllers\PurchaseAuditController::class, 'createMissing'])->whereNumber('id');
        Route::post('purchase-audit/{id}/delete-extra/{sale}', [\App\Http\Controllers\PurchaseAuditController::class, 'deleteExtra'])->whereNumber(['id', 'sale']);
        Route::get('compliance/hub', [\App\Http\Controllers\InvoicesController::class, 'hubSettings']);      // R-ACC-20 / 22
        Route::post('compliance/hub', [\App\Http\Controllers\InvoicesController::class, 'hubSettingsSave']);
        Route::post('compliance/hub/team/{user}', [\App\Http\Controllers\InvoicesController::class, 'hubMember'])->whereNumber('user');
        Route::post('compliance/hub/close-before', [\App\Http\Controllers\InvoicesController::class, 'hubCloseBefore']);
        Route::post('compliance/hub/run', [\App\Http\Controllers\InvoicesController::class, 'hubRunJob']);
        Route::get('compliance/person/{acc}', [\App\Http\Controllers\InvoicesController::class, 'hubPerson'])->whereNumber('acc');      // R-ACC-18
        Route::post('compliance/person/{acc}', [\App\Http\Controllers\InvoicesController::class, 'hubPersonSave'])->whereNumber('acc');
        Route::post('compliance/person/{acc}/reveal', [\App\Http\Controllers\InvoicesController::class, 'hubPersonReveal'])->whereNumber('acc');
        Route::get('compliance/types', [\App\Http\Controllers\InvoicesController::class, 'complianceTypes']);      // R-ACC-11
        Route::post('compliance/types/{code}', [\App\Http\Controllers\InvoicesController::class, 'complianceTypeSave'])->where('code', '[A-Za-z0-9_]+');
        Route::post('compliance/items', [\App\Http\Controllers\InvoicesController::class, 'complianceCreate']);      // R-ACC-14
        Route::delete('compliance/{id}', [\App\Http\Controllers\InvoicesController::class, 'complianceDelete'])->whereNumber('id');
        Route::get('compliance/companies', [\App\Http\Controllers\InvoicesController::class, 'complianceCompanies']);      // R-ACC-19
        Route::post('compliance/check', [\App\Http\Controllers\InvoicesController::class, 'complianceCheck']); Route::post('compliance/reminders', [\App\Http\Controllers\InvoicesController::class, 'complianceReminders']);      // owner 24-12: Companies House, reminders per company
        Route::get('compliance/people', [\App\Http\Controllers\InvoicesController::class, 'compliancePeople']);
        Route::get('compliance/documents', [\App\Http\Controllers\InvoicesController::class, 'complianceDocs']);      // R-ACC-15
        Route::post('compliance/documents', [\App\Http\Controllers\InvoicesController::class, 'complianceDocUpload']);
        Route::get('compliance/documents/{id}', [\App\Http\Controllers\InvoicesController::class, 'complianceDocShow'])->whereNumber('id');
        Route::delete('compliance/documents/{id}', [\App\Http\Controllers\InvoicesController::class, 'complianceDocRemove'])->whereNumber('id');
        Route::post('compliance/rebuild/{company}', [\App\Http\Controllers\InvoicesController::class, 'complianceRebuild'])->whereNumber('company');
        Route::get('invoices', [\App\Http\Controllers\InvoicesController::class, 'index']);      // R-D-83 / 84
        Route::get('invoices/{id}', [\App\Http\Controllers\InvoicesController::class, 'show'])->whereNumber('id');
        Route::post('invoices/generate/{period}', [\App\Http\Controllers\InvoicesController::class, 'generate'])->whereNumber('period');
        Route::get('invoices/{id}/pdf', [\App\Http\Controllers\InvoicesController::class, 'pdf'])->whereNumber('id');
        Route::get('invoices/outstanding', [\App\Http\Controllers\InvoicesController::class, 'outstanding']);
        Route::get('invoices/margin', [\App\Http\Controllers\InvoicesController::class, 'margin']);
        Route::get('portal/home', [\App\Http\Controllers\InvoicesController::class, 'portalHome']);
        Route::get('portal/sales', [\App\Http\Controllers\InvoicesController::class, 'portalSales']);
        Route::get('portal/export/{kind}', [\App\Http\Controllers\InvoicesController::class, 'portalExport'])->whereIn('kind', ['stock', 'statements', 'invoices']);      // R-INV-16
        Route::get('portal/invoices', [\App\Http\Controllers\InvoicesController::class, 'portal']);
        Route::post('portal/invoices/{id}/pay', [\App\Http\Controllers\InvoicesController::class, 'portalPay'])->whereNumber('id');
        Route::post('portal/invoices/{id}/email', [\App\Http\Controllers\InvoicesController::class, 'portalEmail'])->whereNumber('id');
        Route::post('portal/invoices/generate/{period}', [\App\Http\Controllers\InvoicesController::class, 'portalGenerate'])->whereNumber('period');      // R-D-83 portal
        Route::get('invoices/settle/{import}', [\App\Http\Controllers\InvoicesController::class, 'settlePreview'])->whereNumber('import');      // R-D-81 / 82 (preview never writes)
        Route::post('invoices/settle/{import}', [\App\Http\Controllers\InvoicesController::class, 'settle'])->whereNumber('import');
        Route::post('invoices/reopen/{period}', [\App\Http\Controllers\InvoicesController::class, 'reopen'])->whereNumber('period');
        Route::post('invoices/{id}/pay', [\App\Http\Controllers\InvoicesController::class, 'pay'])->whereNumber('id');
        Route::post('invoices/payments/{payment}/delete', [\App\Http\Controllers\InvoicesController::class, 'unpay'])->whereNumber('payment');
        Route::post('invoices/{id}/cancel', [\App\Http\Controllers\InvoicesController::class, 'cancel'])->whereNumber('id');
        Route::post('invoices/{id}/email', [\App\Http\Controllers\InvoicesController::class, 'email'])->whereNumber('id');
        Route::post('warehouse/sites/{id}/manage', [StockController::class, 'siteManage'])->whereNumber('id');      // R-H-3
        Route::get('warehouse/sites/{id}/go-live', [StockController::class, 'siteGoLive'])->whereNumber('id');      // R-H-14 dry run
        Route::post('warehouse/sites/{id}/go-live', [StockController::class, 'siteGoLive'])->whereNumber('id');
        Route::get('warehouse/csv/{type}', [StockController::class, 'whCsvExport'])->whereIn('type', ['WH_LOCATIONS', 'WH_SKU_HOMES']);      // R-H-6
        Route::post('warehouse/csv/{type}/{step}', [StockController::class, 'whCsv'])->whereIn('type', ['WH_LOCATIONS', 'WH_SKU_HOMES'])->whereIn('step', ['check', 'import']);
        Route::post('warehouse/csv/undo/{job}', [StockController::class, 'whCsvUndo'])->whereNumber('job');
        Route::get('bins/{id}/contents', [StockController::class, 'binContents'])->whereNumber('id');      // R-H-8
        Route::get('tasks/absence-calendar', [WorkController::class, 'absenceCalendar']);
        Route::post('absence/{id}/end', [WorkController::class, 'absenceEnd'])->whereNumber('id');
        Route::post('delegation/{id}/end', [WorkController::class, 'delegationEnd'])->whereNumber('id');
        Route::post('delegation/propose', [WorkController::class, 'delegationPropose']);
        Route::get('tasks/weekly', [WorkController::class, 'tasksWeekly']);
        Route::get('task-templates', [WorkController::class, 'taskTemplates']);
        Route::post('task-templates/{id}/create', [WorkController::class, 'taskTemplateCreate'])->whereNumber('id');
        Route::get('tasks/attention', [WorkController::class, 'tasksAttention']);
        Route::get('tasks/export', [WorkController::class, 'tasksExport']);
        Route::get('tasks/{id}/page', [WorkController::class, 'taskPage'])->whereNumber('id');
        Route::post('tasks/{id}/proof-off', [WorkController::class, 'taskProofOff'])->whereNumber('id');
        Route::post('tasks/{id}/proof-on', [WorkController::class, 'taskProofOn'])->whereNumber('id');
        Route::post('tasks/{id}/comment', [WorkController::class, 'taskComment'])->whereNumber('id');
        Route::post('tasks/{id}/proof', [WorkController::class, 'taskProof'])->whereNumber('id');
        Route::post('tasks/{id}/checklist', [WorkController::class, 'taskItem'])->whereNumber('id');
        Route::get('tasks/{id}/history', [WorkController::class, 'taskHistory'])->whereNumber('id');
        Route::get('help/tasks', [WorkController::class, 'tasksGuide']);
        Route::post('task-checklist/{id}/tick', [WorkController::class, 'taskTick'])->whereNumber('id');
        Route::get('task-import/template', [WorkController::class, 'taskImportTemplate']);
        Route::post('task-import', [WorkController::class, 'taskImport']);
        Route::post('task-import/{id}/undo', [WorkController::class, 'taskImportUndo'])->whereNumber('id');
        Route::get('tasks/new', [WorkController::class, 'taskForm']);
        Route::get('tasks/new/prefill', [WorkController::class, 'taskPrefill']);
        Route::get('tasks/new/records', [WorkController::class, 'taskRecords']);
        Route::get('tasks/new/depends', [WorkController::class, 'taskFind']);
        Route::post('tasks/new', [WorkController::class, 'taskCreate']);
        Route::get('alerts', [WorkController::class, 'alerts']);
        Route::post('alerts/rules/{code}', [WorkController::class, 'alertRule'])->where('code', '[A-Z0-9]+');
        Route::post('alerts/texts/{key}/{lang}', [WorkController::class, 'alertText'])->where(['key' => '[a-z_]+', 'lang' => '[a-z]{2}']);
        Route::post('alerts/thresholds/{key}', [WorkController::class, 'alertThreshold'])->where('key', '[a-z_]+');
        Route::get('due', [WorkController::class, 'due']);
        Route::get('deadlines', [WorkController::class, 'deadlines']); Route::get('deadlines/ics', [WorkController::class, 'deadlinesIcs']);      // MR-1545
        Route::post('due/{id}/done', [WorkController::class, 'dueDone'])->whereNumber('id');
        Route::get('due-sources', [WorkController::class, 'dueSources']); Route::post('due-sources/{id}', [WorkController::class, 'dueSourceSave'])->whereNumber('id');      // owner 10-12: what is watched, set in the tool
        Route::post('tasks/{id}/status', [WorkController::class, 'taskStatus'])->whereNumber('id');
        Route::post('tasks/{id}/approve', [WorkController::class, 'taskApprove'])->whereNumber('id');
        Route::post('tasks/{id}/rework', [WorkController::class, 'taskRework'])->whereNumber('id');
        Route::get('tasks/{id}/score', [WorkController::class, 'taskScore'])->whereNumber('id');
        Route::get('tasks/{id}/panel', [WorkController::class, 'taskPanel'])->whereNumber('id');
        Route::post('tasks/{id}/take-out', [WorkController::class, 'taskTakeOut'])->whereNumber('id');      // owner 24-12: old tasks in one line
        Route::post('tasks/{id}/ack', [WorkController::class, 'taskAck'])->whereNumber('id');
        Route::post('tasks/{id}/waits', [WorkController::class, 'taskWaits'])->whereNumber('id');
        Route::post('tasks/{id}/due', [WorkController::class, 'taskDue'])->whereNumber('id');
        Route::post('tasks/{id}/due-request', [WorkController::class, 'taskDueRequest'])->whereNumber('id');
        Route::post('tasks/{id}/due-decide', [WorkController::class, 'taskDueDecide'])->whereNumber('id');
        Route::post('tasks/{id}/reassign', [WorkController::class, 'taskReassign'])->whereNumber('id');
        Route::post('tasks/{id}/undo-cancel', [WorkController::class, 'taskUndo'])->whereNumber('id');
        Route::get('task-evidence/{id}/file', [WorkController::class, 'taskEvidenceFile'])->whereNumber('id');
        Route::post('task-evidence/{id}/hide', [WorkController::class, 'taskHideEvidence'])->whereNumber('id');
        Route::post('tasks/{id}/remind', [WorkController::class, 'taskRemind'])->whereNumber('id');
        Route::post('tasks/{id}/close-rule', [WorkController::class, 'taskCloseRule'])->whereNumber('id');
        Route::post('tasks/{id}/end-snooze', [WorkController::class, 'taskEndSnooze'])->whereNumber('id');
        Route::get('tasks/digest-preview', [WorkController::class, 'taskDigestPreview']);
        Route::get('messages/log', [WorkController::class, 'messageLog']);
        Route::get('messages/log.csv', [WorkController::class, 'messageLogCsv']);
        Route::get('tasks/{id}/messages', [WorkController::class, 'taskMessages'])->whereNumber('id');
        Route::get('rec-messages/{key}/{id}', [WorkController::class, 'recordMessages'])->whereNumber('id');
        Route::get('tasks/board', [WorkController::class, 'taskBoard']);      // R-G_CORE-104 kanban + calendar
        Route::post('tasks/board/view', [WorkController::class, 'taskBoardView']);
        Route::post('tasks/{id}/drop', [WorkController::class, 'taskDrop'])->whereNumber('id');
        Route::post('tasks/bulk', [WorkController::class, 'taskBulk']);
        Route::post('tasks/bulk/{id}/undo', [WorkController::class, 'taskBulkUndo'])->whereNumber('id');
    });
});

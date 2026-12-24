<?php

namespace App\Http\Controllers;

use App\Services\Audit;
use App\Services\Context;
use App\Services\Devices;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** THE BIG PLAN 2.0: one press, once – linking a phone or the Chrome extension (Devices). */
class DeviceController extends Controller
{
    public static function cors($res)
    {
        $res->headers->set('Access-Control-Allow-Origin', '*'); $res->headers->set('Access-Control-Allow-Headers', 'Authorization, Content-Type'); $res->headers->set('Access-Control-Allow-Methods', 'GET, POST, OPTIONS');
        return $res;
    }
    private function run(callable $fn, bool $cors = false)
    {
        try { $res = response()->json($fn()); } catch (\InvalidArgumentException $e) { $res = response()->json(['message' => $e->getMessage()], 422); }
        return $cors ? self::cors($res) : $res;
    }

    public function preflight() { return self::cors(response('', 204)); }

    // ---- the device side (no session) ----
    public function start(Request $r) { return $this->run(fn () => Devices::start((string) $r->input('kind', 'CHROME'), $r->input('name'), $r->userAgent(), $r->ip()), true); }
    public function claim(Request $r) { return $this->run(fn () => Devices::claim((string) $r->input('pair'), (string) $r->input('secret'), $r->ip()), true); }
    public function me(Request $r) { $d = $r->attributes->get('device'); return ['device' => $d->name, 'kind' => $d->kind, 'user' => Auth::user()->display_name, 'company' => (string) \DB::table('t_enterprise')->where('id', $d->fk_id_ent)->value('ent_name'), 'until' => (string) \DB::table('sys_devices')->where('id', $d->id)->value('expires_at')]; }
    public function now(Request $r) { return \App\Services\WebPush::forAgent($r->attributes->get('device'), $r->user() ?? Auth::user()); }
    public function rotate(Request $r) { return Devices::rotate($r->attributes->get('device'), $r->ip()); }

    /** A linked phone opens the app without a password (only a phone key, only its person, his network rules). */
    public function session(Request $r)
    {
        $a = Devices::auth((string) $r->input('token'), $r->ip());
        if (! $a || $a['device']->kind !== 'PHONE') return response()->json(['message' => 'This phone is not linked any more – sign in once and press "Keep this phone connected".'], 401);
        if ($why = \App\Services\PartnerOnboarding::blocked($a['user'])) return response()->json(['message' => $why], 403);
        if (\App\Services\LoginApproval::needed($a['user'])) return response()->json(['message' => 'Your access needs the Owner\'s approval – sign in with your password to ask for it.'], 403);
        Auth::login($a['user']); $r->session()->regenerate(); $r->session()->put('ent', (int) $a['device']->fk_id_ent);
        \App\Services\Access::start($r, $a['user']); \DB::table('t_users')->where('id', $a['user']->id)->update(['last_login_at' => now()]);
        Audit::log('t_users', $a['user']->id, 'LOGIN', ['device' => $a['device']->name], 'Linked phone', (int) $a['device']->fk_id_ent);
        return ['ok' => true];
    }

    // ---- the tool side (signed in) ----
    /** THE BIG PLAN 2.5: the Android app (MoreOrderz in the text menu and in Share) – built by tools/android/build.sh. */
    /** The version of the app file that lies ready (tools/android/RELEASED) – the source may already be further; the phone is told only of a file it can really take. */
    public static function androidReleased(): array { $t = (string) @file_get_contents(base_path('tools/android/RELEASED')); return ['code' => preg_match('/^code=(\d+)/m', $t, $m) ? (int) $m[1] : 0, 'name' => preg_match('/^name=(\S+)/m', $t, $m) ? $m[1] : '']; }
    public static function androidVersion(): string { return self::androidReleased()['name']; }
    public function androidApp(Request $r)
    {
        $f = base_path('tools/android/MoreOrderzCapture.apk'); abort_unless(is_file($f), 404, 'The Android app is not built yet.');
        $v = self::androidVersion();
        return response()->download($f, 'MoreOrderzCapture' . ($v !== '' ? '-v' . $v : '') . '.apk', ['Content-Type' => 'application/vnd.android.package-archive', 'Cache-Control' => 'no-store']);      // owner 04-12 22:37: the version in the file name – an old download is never opened by mistake
    }

    /** THE BIG PLAN 2.3: the Chrome extension as a zip, made for THIS tool (its address inside; no key – the extension links itself with one press). */
    public function chromeZip(Request $r)
    {
        $src = base_path('tools/chrome-extension'); $base = rtrim((string) config('app.url'), '/');
        $tmp = tempnam(sys_get_temp_dir(), 'mox'); $z = new \ZipArchive(); $z->open($tmp, \ZipArchive::OVERWRITE);
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) { $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($src) + 1)); if ($rel === 'manifest.template.json' || $rel === 'README.md') continue; $z->addFile($f->getPathname(), $rel); }      /* owner 04-12 15:41: no folder inside the zip – "Extract All" gives the folder Chrome takes */
        $z->addFromString('manifest.json', str_replace('__BASE__', $base, (string) file_get_contents("$src/manifest.template.json")));
        $z->addFromString('config.js', 'self.MO_BASE = ' . json_encode($base, JSON_UNESCAPED_SLASHES) . ";\n");
        $z->close();
        return response()->download($tmp, 'moreorderz-capture.zip', ['Content-Type' => 'application/zip'])->deleteFileAfterSend();
    }

    public function list(Request $r) { return Devices::list($r->user()) + ['android_version' => self::androidVersion()]; }
    public function pending(Request $r, string $code) { return $this->run(fn () => Devices::pending($code)); }
    public function allow(Request $r) { return $this->run(fn () => Devices::allow($r->user(), (int) Context::ent(), (string) $r->input('pair'), $r->boolean('yes', true))); }
    public function here(Request $r) { return $this->run(fn () => Devices::here($r->user(), (int) Context::ent(), (string) $r->input('kind', 'PHONE'), $r->input('name'), $r->userAgent(), $r->ip())); }
    public function off(Request $r, int $id) { return $this->run(fn () => Devices::off($r->user(), $id)); }
    public function rename(Request $r, int $id) { return $this->run(fn () => Devices::rename($r->user(), $id, (string) $r->input('name'))); }
}

<?php

namespace Tests\Feature;

use App\Services\BackupSet;
use App\Services\Connect\Connections;
use App\Services\Connect\GoogleDrive;
use App\Services\Context;
use App\Services\DriveBackup;
use App\Services\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Phase 10.4: every backup set also goes to the Owner's Google Drive – folders made once, files in pieces with their checksum, failed → tried again, nothing deleted unless chosen. */
class DriveBackupTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp(); \App\Services\Choices::set('SECURE_2FA', 'IF_SET_UP', 1);
        $this->tmp = sys_get_temp_dir() . '/mo-bdrv-' . bin2hex(random_bytes(4));
        mkdir("$this->tmp/up", 0777, true); file_put_contents("$this->tmp/up/a.pdf", random_bytes(3000));
        file_put_contents("$this->tmp/dump.sql.gz", gzencode("-- Dump completed\n"));
        BackupSet::$uploadsBase = "$this->tmp/up"; BackupSet::$setsRoot = "$this->tmp/sets";
        Settings::set(BackupSet::KEY_SETTING, '', 0); Settings::flush();
        foreach (['2026-12-03_031500', '2026-12-04_031500'] as $s) BackupSet::make($s, "$this->tmp/dump.sql.gz");
    }

    protected function tearDown(): void
    {
        BackupSet::$uploadsBase = BackupSet::$setsRoot = null; DriveBackup::$adapter = null; exec('rm -rf ' . escapeshellarg($this->tmp));
        parent::tearDown();
    }

    private function fake(bool $spoil = false): object
    {
        return new class($spoil) {
            public array $folders = []; public array $files = []; public array $deleted = []; public bool $spoil;
            public function __construct(bool $spoil) { $this->spoil = $spoil; }
            public function folder(string $name, ?string $parent = null): array { $id = 'F' . count($this->folders); $this->folders[$id] = [$name, $parent]; return ['id' => $id, 'url' => "https://drive/$id"]; }
            public function uploadFile(string $folder, string $name, string $path): array { $this->files[] = [$folder, $name]; return ['id' => 'X' . count($this->files), 'md5' => $this->spoil && $name === 'files.tar.gz' ? 'bad' : md5_file($path), 'size' => filesize($path)]; }
            public function delete(string $id): void { $this->deleted[] = $id; }
        };
    }

    public function test_no_drive_yet_every_set_waits_with_its_reason(): void
    {
        $r = DriveBackup::run(); $this->assertSame(2, $r['waiting']);
        $this->assertSame(['WAITING', 'WAITING'], DB::table('sys_backup_drive')->orderBy('backup_set')->pluck('status')->all());
        $this->assertStringContainsString('not connected', (string) DB::table('sys_backup_drive')->value('why'));
    }

    public function test_sets_go_into_year_month_day_folders_made_once_and_a_bad_checksum_is_tried_again(): void
    {
        DriveBackup::$adapter = $f = $this->fake(true);
        $r = DriveBackup::run(); $this->assertSame(['done' => 0, 'failed' => 2, 'waiting' => 0, 'removed' => 0], $r);
        $this->assertStringContainsString('checksum', (string) DB::table('sys_backup_drive')->where('backup_set', '2026-12-04_031500')->value('why'));
        $names = array_column($f->folders, 0);
        $this->assertSame(['MoreOrderz Backups', '2026', '12-December', '2026-12-03 Thu', '03-15-00', '2026-12-04 Fri', '03-15-00'], $names, 'the year and month folders are made once');
        $f->spoil = false; $r = DriveBackup::run(); $this->assertSame(2, $r['done'], 'tried again → done');
        $this->assertCount(7, $f->folders, 'no folder made twice');
        $this->assertSame(['DONE', 'DONE'], DB::table('sys_backup_drive')->orderBy('backup_set')->pluck('status')->all());
        $this->assertSame(2, (int) DB::table('sys_backup_drive')->where('backup_set', '2026-12-04_031500')->value('tries'));
        $n = count($f->files); DriveBackup::run(); $this->assertCount($n, $f->files, 'a set on Drive is not sent again');
        // the server drops a set: Drive keeps it, unless the Owner chose to follow
        BackupSet::delete('2026-12-03_031500', (int) $this->owner->id); DriveBackup::run(); $this->assertSame([], $f->deleted);
        \App\Services\Choices::set('BACKUP_DRIVE_FOLLOW', 'YES', 1); Settings::flush(); DriveBackup::run();
        $this->assertCount(1, $f->deleted); $this->assertSame('REMOVED', DB::table('sys_backup_drive')->where('backup_set', '2026-12-03_031500')->value('status'));
        $this->actingAs($this->owner); $d = $this->getJson('/api/backups')->assertOk()->json();
        $this->assertSame('DONE', $d['drive_sets']['2026-12-04_031500']['status']);
    }

    public function test_the_real_upload_goes_in_pieces_and_the_sign_in_comes_back_into_the_vault(): void
    {
        $this->actingAs($this->owner); Context::set(1, $this->owner->id);
        $id = Connections::save(['adapter' => 'GOOGLE_DRIVE', 'secrets' => ['oauth_client_id' => 'cid-123.apps', 'oauth_client_secret' => 'csecret-xyz']]);
        $this->assertFalse(DriveBackup::state()['signed_in']); $this->assertTrue(DriveBackup::state()['signin_ready']);
        // Connect: off to Google's page with our state; back with the code → the lasting sign-in in the vault, never on screen or in a log
        $go = $this->get('/connect/google-drive/start')->assertRedirect(); $url = $go->headers->get('Location');
        $this->assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth?', $url); parse_str(parse_url($url, PHP_URL_QUERY), $q);
        $this->assertSame(['cid-123.apps', 'offline', 'consent'], [$q['client_id'], $q['access_type'], $q['prompt']]);
        $this->get('/connect/google-drive/back?state=wrong&code=abc')->assertRedirect('/#/backups?drive=bad');
        $this->get('/connect/google-drive/start'); $state = session('drive_state');
        Http::fake(['oauth2.googleapis.com/token' => Http::response(['access_token' => 'at-1', 'refresh_token' => 'rt-LASTING-9', 'expires_in' => 3600])]);
        $this->get("/connect/google-drive/back?state=$state&code=good-code")->assertRedirect('/#/backups?drive=ok');
        $c = DB::table('api_connections')->where('id', $id)->first(); $this->assertSame('rt-LASTING-9', Connections::secrets($c)['refresh_token']);
        $this->assertTrue(DriveBackup::state()['signed_in']);
        foreach (['sys_audit_log', 'sys_api_log', 'api_connections'] as $t) $this->assertSame(0, DB::table($t)->whereRaw('CAST(' . ($t === 'api_connections' ? 'token_ref' : ($t === 'sys_api_log' ? 'CONCAT(url, COALESCE(error, \'\'))' : 'changes_json')) . ' AS CHAR) LIKE ?', ['%rt-LASTING%'])->count(), "no lasting sign-in in $t");
        $this->assertStringNotContainsString('rt-LASTING', json_encode($this->getJson('/api/backups')->json()));
        // resumable upload: start → Location; pieces with Content-Range (308 = go on); the last answer carries the MD5
        $path = "$this->tmp/big.bin"; file_put_contents($path, random_bytes(600 * 1024));
        $seen = [];
        Http::fake(function ($req) use (&$seen, $path) {
            if (str_contains($req->url(), 'oauth2.googleapis.com')) return Http::response(['access_token' => 'at-2', 'expires_in' => 3600]);
            if ($req->method() === 'POST' && str_contains($req->url(), 'uploadType=resumable')) return Http::response('', 200, ['Location' => 'https://www.googleapis.com/upload/session/xyz']);
            if ($req->method() === 'PUT') { $seen[] = $req->header('Content-Range')[0];
                return str_ends_with($seen[count($seen) - 1], '614399/614400') ? Http::response(['id' => 'FILE1', 'md5Checksum' => md5_file($path), 'size' => '614400']) : Http::response('', 308); }
            return Http::response([], 404);
        });
        $up = Connections::adapter(DB::table('api_connections')->where('id', $id)->first())->uploadFile('FOLDER', 'big.bin', $path, 'application/octet-stream', 256 * 1024);
        $this->assertSame(['bytes 0-262143/614400', 'bytes 262144-524287/614400', 'bytes 524288-614399/614400'], $seen);
        $this->assertSame(['FILE1', md5_file($path)], [$up['id'], $up['md5']]);
    }

    public function test_the_screen_shows_drive_and_says_what_is_missing(): void
    {
        $this->actingAs($this->owner);
        $d = $this->getJson('/api/backups')->assertOk()->json('drive'); $this->assertFalse($d['signed_in']); $this->assertStringContainsString('keys stage', $d['why']);
        $this->get('/connect/google-drive/start')->assertRedirect('/#/backups?drive=missing');
        $this->actingAs($this->makeUser('MANAGER'))->get('/connect/google-drive/start')->assertRedirect('/#/backups?drive=owner');
        $js = (string) file_get_contents(public_path('app/app.js')); $this->assertStringContainsString('/connect/google-drive/start', $js); $this->assertStringContainsString('<th>Google Drive</th>', $js);
    }

    public function test_the_owners_own_folder_gets_backups_code_and_documents_folder_inside_folder(): void
    {
        $d = $this->fake(); DriveBackup::$adapter = $d;
        DriveBackup::run();      // first into the tool's own folder
        mkdir("$this->tmp/up/private/invoices/2026", 0777, true); file_put_contents("$this->tmp/up/private/invoices/2026/inv-1.pdf", 'INVOICE');
        $zip = "$this->tmp/code.zip"; file_put_contents($zip, 'PK-code'); \App\Services\DriveArchive::$codeZip = $zip;
        $r = \App\Services\DriveArchive::setRoot('https://drive.google.com/drive/folders/1THDP4-TestFolderId_xyz?usp=sharing', $this->owner->id);
        $this->assertSame('1THDP4-TestFolderId_xyz', $r['folder']);
        $d->files = [];
        $out = DriveBackup::run();
        $names = array_column($d->folders, 0); $parentOf = fn ($n) => collect($d->folders)->first(fn ($f) => $f[0] === $n)[1] ?? null;
        foreach ([\App\Services\DriveArchive::BACKUPS, \App\Services\DriveArchive::CODE, \App\Services\DriveArchive::DOCS] as $top) $this->assertSame('1THDP4-TestFolderId_xyz', $parentOf($top), "$top sits right in his folder");
        $this->assertContains('Invoices', $names); $this->assertContains('2026', $names);
        $sent = array_column($d->files, 1);
        $this->assertContains('inv-1.pdf', $sent); $this->assertContains('a.pdf', $sent, 'every uploaded file goes');
        $this->assertContains('HOW TO PUT THE TOOL BACK.txt', $sent); $this->assertContains(\App\Services\DriveArchive::README, $sent);
        $this->assertTrue((bool) collect($names)->first(fn ($n) => str_contains($n, 'night backup') && str_ends_with($n, 'MB')), 'a backup folder says what it is and how big');
        $this->assertTrue((bool) collect($sent)->first(fn ($n) => str_ends_with($n, 'MoreOrderz program code.zip')), 'the program goes too');
        $this->assertSame(2, collect($sent)->filter(fn ($n) => $n === 'manifest.json')->count(), 'both sets go into the new folder as well');
        $this->assertSame(1, $out['code']); $this->assertGreaterThanOrEqual(2, $out['documents']);
        // the next run sends nothing again; a changed document goes again as a new version
        $d->files = []; DriveBackup::run(); $this->assertSame([], $d->files);
        file_put_contents("$this->tmp/up/private/invoices/2026/inv-1.pdf", 'INVOICE v2'); DriveBackup::run();
        $this->assertCount(1, $d->files); $this->assertStringStartsWith('inv-1.pdf (changed ', $d->files[0][1]);
        $this->assertSame([], $d->deleted, 'nothing is ever deleted there');
        \App\Services\DriveArchive::$codeZip = null;
        $this->assertSame(['Invoices', ['2026']], \App\Services\DriveArchive::kindOf('private/invoices/2026/x.pdf'));
    }
}

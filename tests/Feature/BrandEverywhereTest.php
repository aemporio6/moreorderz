<?php

namespace Tests\Feature;

use App\Services\Brand;
use App\Services\Settings;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Owner 06-12 14:44: the MoreOrderz logo, watermark, foot line, stamp and reference on every file; his signature only on formal documents. */
class BrandEverywhereTest extends TestCase
{
    private function png(string $name): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, (string) file_get_contents(base_path(Brand::SEAL)));
    }

    public function test_the_owner_uploads_stamp_and_signature_and_every_file_carries_the_marks(): void
    {
        Storage::fake('local'); $this->actingAs($this->owner);
        $this->post('/api/brand/stamp', ['file' => $this->png('stamp.png')], ['Accept' => 'application/json'])->assertOk();
        $this->post('/api/brand/signature', ['file' => $this->png('sign.png')], ['Accept' => 'application/json'])->assertOk();
        $this->post('/api/brand/stamp', ['file' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])->assertStatus(422);
        $d = $this->getJson('/api/brand')->assertOk()->json();
        $this->assertTrue(collect($d['pictures'])->firstWhere('kind', 'stamp')['set']); $this->assertStringStartsWith('Made with MoreOrderz · app.moreorderz.com', $d['line']);
        $this->get('/api/brand/stamp')->assertOk();

        // Excel: watermark behind, foot line, the reference inside the file
        $x = $this->get('/api/export/t_account?format=XLSX')->assertOk(); $this->assertStringContainsString('MoreOrderz_t_account_', $x->headers->get('Content-Disposition'));
        $f = tempnam(sys_get_temp_dir(), 'bx') . '.xlsx'; file_put_contents($f, $x->getContent());
        $book = \PhpOffice\PhpSpreadsheet\IOFactory::load($f); $sh = $book->getActiveSheet();
        $this->assertSame('MoreOrderz', $book->getProperties()->getCreator());
        $this->assertMatchesRegularExpression('/^MO-\d{6}-\d{4}-[0-9A-F]{4}$/', (string) Brand::refOf($f));
        $this->assertStringContainsString('Made with MoreOrderz', $sh->getHeaderFooter()->getOddFooter());

        // Word: logo + watermark in the header, stamp + reference at the foot
        $w = $this->get('/api/export/t_account?format=DOCX')->assertOk(); $doc = $w->getContent();
        foreach (['word/header1.xml', 'word/media/watermark.png', 'word/media/stamp.png', 'behindDoc="1"', 'Made with MoreOrderz'] as $part) $this->assertTrue(str_contains($doc, $part), $part . ' missing');
        $g = tempnam(sys_get_temp_dir(), 'bw') . '.docx'; file_put_contents($g, $doc); $this->assertNotNull(Brand::refOf($g));

        // PDF: the foot line and the stamp on every page
        $html = Brand::stamp('<html><body><p>x</p></body></html>', 210, 297, 1);
        $this->assertStringContainsString('Made with MoreOrderz', $html); $this->assertStringContainsString('alt="stamp"', $html);

        // signature: only on a formal document and only when chosen
        $this->assertSame('', Brand::signature(1));
        Settings::set('SIGN_FORMAL_DOCS', 'ON', 1); Settings::flush();
        $this->assertStringContainsString('alt="signature"', Brand::signature(1));

        // a partner may not touch the signature; a VA sees nothing
        $this->actingAs($this->makeUser('VA'))->getJson('/api/brand')->assertForbidden();
        $this->assertStringContainsString('async function brandCard(', (string) file_get_contents(public_path('app/app.js')));
    }
}

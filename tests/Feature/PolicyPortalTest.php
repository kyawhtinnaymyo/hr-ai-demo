<?php

namespace Tests\Feature;

use App\Models\PolicyDocument;
use App\Models\User;
use App\Services\PolicyText;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** No policy service, no Groq key, no network: the HTTP calls are faked and files go to a fake disk. */
class PolicyPortalTest extends TestCase
{
    use RefreshDatabase;

    private const MD = "<!-- page 1 -->\n## 1. Leave\nCasual leave is 6 days per year.\n\n<!-- page 2 -->\n## 2. Rules\nApply 3 days ahead.";

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoSeeder::class);
        Storage::fake('local');
        config(['policy.url' => 'http://policy.test', 'policy.key' => 'secret']);
    }

    /** Pretend this demo user is logged in. */
    private function actingAsDemo(string $email): static
    {
        $user = User::where('email', $email)->firstOrFail();

        return $this->withSession(['demo_user_id' => $user->id]);
    }

    private function doc(array $overrides = []): PolicyDocument
    {
        return PolicyDocument::create($overrides + [
            'company_id' => 1, 'title' => 'Leave policy', 'file_name' => 'leave.md', 'visibility' => 'all',
            'status' => 'needs_review', 'extraction' => 'text', 'extracted_text' => self::MD,
        ]);
    }

    // ---------------------------------------------------------------- who may use it

    public function test_only_hr_can_open_the_portal(): void
    {
        $this->get('/policies')->assertForbidden(); // not logged in
        $this->actingAsDemo('mgmg@demo.test')->get('/policies')->assertForbidden();
        $this->actingAsDemo('ko@demo.test')->get('/policies')->assertForbidden();
        $this->actingAsDemo('hr@demo.test')->get('/policies')->assertOk();
    }

    public function test_non_hr_cannot_upload(): void
    {
        $file = UploadedFile::fake()->createWithContent('leave.md', self::MD);

        $this->actingAsDemo('mgmg@demo.test')->post('/policies', ['file' => $file, 'visibility' => 'all'])->assertForbidden();

        $this->assertSame(0, PolicyDocument::count());
    }

    // ---------------------------------------------------------------- upload

    public function test_markdown_upload_goes_to_review_for_the_own_company_and_ignores_a_forged_company(): void
    {
        Http::fake();
        $file = UploadedFile::fake()->createWithContent('leave policy.md', self::MD);

        $this->actingAsDemo('hr@demo.test')->post('/policies', [
            'file' => $file, 'title' => 'Leave policy', 'visibility' => 'managers',
            'effective_date' => '2026-06-30', 'company_id' => 2, // forged: must be ignored
        ])->assertRedirect();

        $doc = PolicyDocument::firstOrFail();
        $this->assertSame(1, $doc->company_id);
        $this->assertSame('needs_review', $doc->status);
        $this->assertSame('managers', $doc->visibility);
        $this->assertSame('text', $doc->extraction);
        $this->assertStringContainsString('<!-- page 2 -->', $doc->extracted_text);
        Storage::disk('local')->assertExists($doc->stored_path);
        Http::assertNothingSent();
    }

    public function test_pdf_upload_is_read_by_the_service_and_marked_ocr(): void
    {
        Http::fake(['*/extract' => Http::response(['pages' => [
            ['page' => 1, 'text' => "## 1. Leave\nCasual leave 6 days", 'method' => 'ocr'],
        ]], 200)]);
        $pdf = UploadedFile::fake()->createWithContent('policy.pdf', "%PDF-1.4\nfake");

        $this->actingAsDemo('hr@demo.test')->post('/policies', ['file' => $pdf, 'visibility' => 'all'])->assertRedirect();

        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/extract')
            && $r['file_name'] === 'policy.pdf'
            && base64_decode($r['content_base64']) === "%PDF-1.4\nfake"
            && $r->hasHeader('X-Service-Key', 'secret'));
        $doc = PolicyDocument::firstOrFail();
        $this->assertSame('ocr', $doc->extraction);
        $this->assertSame('needs_review', $doc->status);
    }

    public function test_wrong_file_types_are_rejected(): void
    {
        $exe = UploadedFile::fake()->createWithContent('evil.exe', 'MZ');
        $this->actingAsDemo('hr@demo.test')->post('/policies', ['file' => $exe, 'visibility' => 'all'])
            ->assertSessionHasErrors('file');

        $fakePdf = UploadedFile::fake()->createWithContent('notpdf.pdf', 'this is only text');
        $this->actingAsDemo('hr@demo.test')->post('/policies', ['file' => $fakePdf, 'visibility' => 'all'])
            ->assertSessionHasErrors('file');

        $this->assertSame(0, PolicyDocument::count());
    }

    public function test_a_failed_pdf_read_shows_an_error_and_stores_nothing(): void
    {
        Http::fake(['*/extract' => Http::response(['detail' => 'could not read the file: bad pdf'], 502)]);
        $pdf = UploadedFile::fake()->createWithContent('policy.pdf', "%PDF-1.4\nfake");

        $this->actingAsDemo('hr@demo.test')->post('/policies', ['file' => $pdf, 'visibility' => 'all'])
            ->assertSessionHasErrors('file');

        $this->assertSame(0, PolicyDocument::count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_uploading_the_same_file_again_keeps_the_old_version_live_until_approved(): void
    {
        Http::fake();
        $live = $this->doc(['status' => 'live', 'indexed_at' => now()]);
        $file = UploadedFile::fake()->createWithContent('leave.md', self::MD);

        $this->actingAsDemo('hr@demo.test')->post('/policies', ['file' => $file, 'visibility' => 'all'])->assertRedirect();

        $this->assertSame(1, PolicyDocument::count());
        $live->refresh();
        $this->assertSame('needs_review', $live->status);
        $this->assertNotNull($live->indexed_at); // the old version is still in the search index
        Http::assertNothingSent();
    }

    // ---------------------------------------------------------------- company isolation

    public function test_another_companys_documents_cannot_be_seen_changed_or_deleted(): void
    {
        Http::fake();
        $other = $this->doc(['company_id' => 2, 'title' => 'Secret B policy', 'file_name' => 'b.md', 'status' => 'live', 'indexed_at' => now()]);

        $hr = $this->actingAsDemo('hr@demo.test');
        $hr->get("/policies/{$other->id}")->assertNotFound();
        $hr->post("/policies/{$other->id}/approve", ['extracted_text' => self::MD])->assertNotFound();
        $hr->post("/policies/{$other->id}/delete")->assertNotFound();
        $hr->get('/policies')->assertOk()->assertDontSee('Secret B policy');

        $this->assertDatabaseHas('policy_documents', ['id' => $other->id]);
        Http::assertNothingSent();
    }

    public function test_each_company_sees_only_its_own_list(): void
    {
        $this->doc(['title' => 'Company one policy']);
        $this->doc(['company_id' => 2, 'title' => 'Company two policy', 'file_name' => 'two.md']);

        $this->actingAsDemo('hr@demo.test')->get('/policies')->assertSee('Company one policy')->assertDontSee('Company two policy');
        $this->actingAsDemo('otherhr@demo.test')->get('/policies')->assertSee('Company two policy')->assertDontSee('Company one policy');
    }

    // ---------------------------------------------------------------- review, approve, delete

    public function test_approve_publishes_the_edited_text_for_the_documents_own_company(): void
    {
        $doc = $this->doc(['visibility' => 'managers', 'effective_date' => '2026-06-30', 'extracted_text' => 'old text']);
        Http::fake(['*/ingest' => Http::response(['file_name' => 'leave.md', 'chunks' => 2], 200)]);
        $edited = "<!-- page 1 -->\n## 1. Leave\nCasual leave is 8 days per year.\n\n<!-- page 2 -->\n## 2. Rules\nApply 5 days ahead.";

        $this->actingAsDemo('hr@demo.test')
            ->post("/policies/{$doc->id}/approve", ['extracted_text' => $edited, 'company_id' => 2])
            ->assertRedirect('/policies');

        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/ingest')
            && $r['company_id'] === 1
            && $r['file_name'] === 'leave.md'
            && $r['visibility'] === 'managers'
            && $r['effective_date'] === '2026-06-30'
            && count($r['pages']) === 2
            && str_contains($r['pages'][0]['text'], '8 days')
            && $r->hasHeader('X-Service-Key', 'secret'));
        $doc->refresh();
        $this->assertSame('live', $doc->status);
        $this->assertNotNull($doc->indexed_at);
        $this->assertStringContainsString('8 days', $doc->extracted_text);
    }

    public function test_a_failed_publish_keeps_the_document_in_review(): void
    {
        $doc = $this->doc();
        Http::fake(['*/ingest' => Http::response(['detail' => 'boom'], 500)]);

        $this->actingAsDemo('hr@demo.test')
            ->post("/policies/{$doc->id}/approve", ['extracted_text' => self::MD])
            ->assertSessionHasErrors('extracted_text');

        $doc->refresh();
        $this->assertSame('needs_review', $doc->status);
        $this->assertNull($doc->indexed_at);
        $this->assertStringContainsString('boom', (string) $doc->error);
    }

    public function test_empty_text_cannot_be_published(): void
    {
        $doc = $this->doc();
        Http::fake();

        $this->actingAsDemo('hr@demo.test')
            ->post("/policies/{$doc->id}/approve", ['extracted_text' => '   '])
            ->assertSessionHasErrors('extracted_text');

        Http::assertNothingSent();
    }

    public function test_delete_removes_the_index_entry_the_file_and_the_row(): void
    {
        Storage::disk('local')->put('policies/1/x.md', 'data');
        $doc = $this->doc(['status' => 'live', 'indexed_at' => now(), 'stored_path' => 'policies/1/x.md']);
        Http::fake(['*/documents/delete' => Http::response(['deleted' => 'leave.md'], 200)]);

        $this->actingAsDemo('hr@demo.test')->post("/policies/{$doc->id}/delete")->assertRedirect('/policies');

        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/documents/delete')
            && $r['company_id'] === 1 && $r['file_name'] === 'leave.md');
        $this->assertDatabaseMissing('policy_documents', ['id' => $doc->id]);
        Storage::disk('local')->assertMissing('policies/1/x.md');
    }

    public function test_deleting_a_never_published_document_does_not_call_the_service(): void
    {
        $doc = $this->doc();
        Http::fake();

        $this->actingAsDemo('hr@demo.test')->post("/policies/{$doc->id}/delete")->assertRedirect('/policies');

        Http::assertNothingSent();
        $this->assertDatabaseMissing('policy_documents', ['id' => $doc->id]);
    }

    // ---------------------------------------------------------------- text helper

    public function test_policy_text_splits_and_joins_pages(): void
    {
        $pages = PolicyText::pages(self::MD);
        $this->assertCount(2, $pages);
        $this->assertSame(1, $pages[0]['page']);
        $this->assertStringContainsString('6 days', $pages[0]['text']);
        $this->assertSame(2, $pages[1]['page']);

        $this->assertCount(1, PolicyText::pages("just text, no markers\nsecond line"));
        $this->assertSame([], PolicyText::pages("   \n"));
        $clean = fn (array $list) => array_map(fn ($p) => ['page' => $p['page'], 'text' => trim($p['text'])], $list);
        $this->assertSame($clean($pages), $clean(PolicyText::pages(PolicyText::fromPages($pages))));
    }
}

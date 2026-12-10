<?php

namespace Tests\Feature;

use App\Models\Applicant;
use App\Models\Requirement;
use App\Models\User;
use App\Support\Requirements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Walks the system flowchart through the real routes. */
class RequirementsFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Requirements::flush();
    }

    private function registrar(): User
    {
        return User::create(['name' => 'Registrar', 'email' => 'reg@test.local', 'password' => 'registrar-pass-1', 'role' => 'registrar']);
    }

    private function student(string $name = 'Maria Santos', string $email = 'maria@test.local'): User
    {
        $this->postJson('/api/auth/register', [
            'name' => $name, 'program' => 'BS Information Technology', 'email' => $email, 'password' => 'password123',
        ])->assertCreated();
        return User::where('email', $email)->first();
    }

    private function pdf(string $name = 'doc.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n% test\n%%EOF\n");
    }

    private function png(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('photo.png', "\x89PNG\r\n\x1a\n" . str_repeat('x', 32));
    }

    private function upload(User $u, string $type)
    {
        $file = (Requirements::spec($type)['accepts'] ?? 'any') === 'image' ? $this->png() : $this->pdf();
        return $this->actingAs($u)->post('/api/my/documents/' . $type, ['file' => $file], ['Accept' => 'application/json']);
    }

    /** Student uploads and the registrar verifies one requirement. */
    private function verifyOne(User $reg, User $u, string $type)
    {
        $this->upload($u, $type)->assertOk();
        $id = $u->applicant->documents()->where('type', $type)->first()->id;
        $count = count(Requirements::spec($type)['checklist']);
        return $this->actingAs($reg)->postJson("/api/registrar/documents/{$id}/verify", ['checks' => array_fill(0, $count, true)]);
    }

    public function test_config_lists_the_required_documents_from_the_database(): void
    {
        $this->getJson('/api/config')->assertOk()->assertJsonCount(5, 'documents');
    }

    public function test_student_api_needs_login(): void
    {
        $this->getJson('/api/my/application')->assertStatus(401);
    }

    public function test_registration_gives_a_reference_code_and_a_blank_document_per_requirement(): void
    {
        $res = $this->postJson('/api/auth/register', [
            'name' => 'Maria Santos', 'program' => 'BS Information Technology', 'email' => 'Maria@Test.local', 'password' => 'password123',
        ])->assertCreated();
        $this->assertMatchesRegularExpression('/^PUPC-\d{2}-0001$/', $res->json('ref'));
        $this->assertDatabaseCount('documents', 5);
        $this->assertDatabaseHas('users', ['email' => 'maria@test.local', 'role' => 'student']);
    }

    public function test_duplicate_email_is_rejected(): void
    {
        $this->student();
        $this->postJson('/api/auth/register', [
            'name' => 'Someone Else', 'program' => 'BS Entrepreneurship', 'email' => 'maria@test.local', 'password' => 'password123',
        ])->assertStatus(409);
    }

    public function test_upload_checks_the_file_signature_not_the_name(): void
    {
        $u = $this->student();
        $fake = UploadedFile::fake()->createWithContent('not-really.pdf', 'just some text');
        $this->actingAs($u)->post('/api/my/documents/psa', ['file' => $fake], ['Accept' => 'application/json'])
            ->assertStatus(400)->assertJson(['error' => 'Upload a PDF, JPG or PNG file.']);
    }

    public function test_uploaded_document_joins_the_review_queue(): void
    {
        $u = $this->student();
        $this->upload($u, 'psa')->assertOk();
        $this->actingAs($this->registrar())->getJson('/api/registrar/queue')
            ->assertOk()->assertJsonCount(1)->assertJsonPath('0.name', 'Maria Santos')->assertJsonPath('0.docName', 'PSA Birth Certificate');
    }

    public function test_verify_needs_the_whole_checklist(): void
    {
        $u = $this->student();
        $this->upload($u, 'psa');
        $id = $u->applicant->documents()->where('type', 'psa')->first()->id;
        $reg = $this->registrar();
        $this->actingAs($reg)->postJson("/api/registrar/documents/{$id}/verify", ['checks' => [true, true, false]])->assertStatus(400);
        $this->actingAs($reg)->postJson("/api/registrar/documents/{$id}/verify", ['checks' => [true, true, true]])->assertOk();
        $this->assertSame('verified', $u->applicant->documents()->where('type', 'psa')->first()->status);
    }

    public function test_returned_document_needs_remarks_and_can_be_corrected(): void
    {
        $u = $this->student();
        $this->upload($u, 'form137');
        $id = $u->applicant->documents()->where('type', 'form137')->first()->id;
        $reg = $this->registrar();
        $this->actingAs($reg)->postJson("/api/registrar/documents/{$id}/return", ['remarks' => ''])->assertStatus(400);
        $this->actingAs($reg)->postJson("/api/registrar/documents/{$id}/return", ['remarks' => 'Signature is missing'])->assertOk();

        $app = $this->actingAs($u)->getJson('/api/my/application')->assertOk();
        $app->assertJsonPath('status.label', 'Waiting on student');
        $this->assertSame('Signature is missing', $app->json('documents.0.remarks'));

        $this->upload($u, 'form137')->assertOk();
        $this->assertSame('submitted', $u->applicant->documents()->where('type', 'form137')->first()->status);
    }

    public function test_every_requirement_verified_clears_the_student(): void
    {
        $u = $this->student();
        $reg = $this->registrar();
        foreach (Requirements::typeKeys() as $type) {
            $this->verifyOne($reg, $u, $type)->assertOk();
        }
        $app = $this->actingAs($u)->getJson('/api/my/application')->assertOk();
        $app->assertJsonPath('status.label', 'Cleared for enrollment');
        $app->assertJsonPath('progress.percent', 100);
        $this->assertStringStartsWith('CS-PUPC-', $app->json('clearance.number'));

        // Verified documents cannot be replaced or removed.
        $this->upload($u, 'psa')->assertStatus(409);
        $this->actingAs($u)->deleteJson('/api/my/documents/psa')->assertStatus(409);
    }

    public function test_progress_bar_counts_verified_requirements(): void
    {
        $u = $this->student();
        $reg = $this->registrar();
        $first = $this->actingAs($u)->getJson('/api/my/application')->assertOk();
        $first->assertJsonPath('progress.total', 5)->assertJsonPath('progress.percent', 0);

        $this->verifyOne($reg, $u, 'psa')->assertOk();
        $this->upload($u, 'medical')->assertOk();
        $app = $this->actingAs($u)->getJson('/api/my/application')->assertOk();
        $app->assertJsonPath('progress.verified', 1)->assertJsonPath('progress.submitted', 1)
            ->assertJsonPath('progress.missing', 3)->assertJsonPath('progress.percent', 20);
    }

    public function test_student_can_remove_a_file_uploaded_by_mistake(): void
    {
        $u = $this->student();
        $this->upload($u, 'form137')->assertOk();
        $doc = $u->applicant->documents()->where('type', 'form137')->first();
        $stored = $doc->stored_name;
        Storage::disk('local')->assertExists('uploads/' . $stored);

        $this->actingAs($u)->deleteJson('/api/my/documents/form137')->assertOk();

        $doc->refresh();
        $this->assertSame('missing', $doc->status);
        $this->assertNull($doc->stored_name);
        Storage::disk('local')->assertMissing('uploads/' . $stored);
        $this->actingAs($this->registrar())->getJson('/api/registrar/queue')->assertOk()->assertJsonCount(0);

        // Nothing left to remove, and a fresh upload works afterwards.
        $this->actingAs($u)->deleteJson('/api/my/documents/form137')->assertStatus(409);
        $this->upload($u, 'form137')->assertOk();
    }

    public function test_photo_requirement_only_accepts_images(): void
    {
        $u = $this->student();
        $this->actingAs($u)->post('/api/my/documents/photo', ['file' => $this->pdf()], ['Accept' => 'application/json'])
            ->assertStatus(400)->assertJson(['error' => 'This requirement needs a JPG or PNG image.']);
        $this->upload($u, 'photo')->assertOk();
    }

    public function test_a_requirement_added_later_shows_up_and_must_be_verified_before_clearance(): void
    {
        $u = $this->student();
        $reg = $this->registrar();
        foreach (['form137', 'psa', 'goodmoral', 'medical'] as $type) {
            $this->verifyOne($reg, $u, $type)->assertOk();
        }
        Requirement::create(['key' => 'nbi', 'name' => 'NBI Clearance', 'purpose' => 'Police clearance', 'checklist' => ['Valid', 'Readable'], 'sort_order' => 6]);
        Requirements::flush();

        $app = $this->actingAs($u)->getJson('/api/my/application')->assertOk();
        $app->assertJsonPath('progress.total', 6);

        $this->verifyOne($reg, $u, 'photo')->assertOk()->assertJsonPath('cleared', false);
        $this->actingAs($u)->getJson('/api/my/application')->assertJsonPath('status.label', 'Documents needed')->assertJsonPath('clearance', null);
        $this->verifyOne($reg, $u, 'nbi')->assertOk()->assertJsonPath('cleared', true);
    }

    public function test_public_tracker_shows_status_only(): void
    {
        $u = $this->student();
        $ref = $u->applicant->ref;
        $res = $this->getJson('/api/track/' . strtolower($ref))->assertOk();
        $res->assertJsonPath('ref', $ref);
        $this->assertStringNotContainsString('Maria', $res->getContent());
        $this->assertStringNotContainsString('maria@test.local', $res->getContent());
        $this->getJson('/api/track/PUPC-00-9999')->assertStatus(404);
    }

    public function test_students_cannot_use_registrar_routes(): void
    {
        $u = $this->student();
        $this->actingAs($u)->getJson('/api/registrar/queue')->assertStatus(403);
    }

    public function test_idle_applicant_is_flagged_at_risk_and_reminders_are_limited(): void
    {
        $u = $this->student();
        $this->upload($u, 'psa');
        $a = $u->applicant;
        Applicant::whereKey($a->id)->update(['touched_at' => now()->subDays(15)]);
        $reg = $this->registrar();

        $list = $this->actingAs($reg)->getJson('/api/registrar/applicants')->assertOk();
        $this->assertContains('No activity for 15 days', $list->json('0.risk'));

        $this->actingAs($reg)->postJson("/api/registrar/applicants/{$a->id}/remind")->assertOk();
        $this->actingAs($reg)->postJson("/api/registrar/applicants/{$a->id}/remind")->assertStatus(409);
        $notices = $this->actingAs($u)->getJson('/api/my/application')->json('notices');
        $this->assertStringContainsString('Reminder', $notices[0]['message']);
    }

    public function test_student_cannot_read_another_students_file(): void
    {
        $a = $this->student('Maria Santos', 'maria@test.local');
        $b = $this->student('Jerome Villanueva', 'jerome@test.local');
        $this->upload($a, 'form137')->assertOk();
        $this->actingAs($a)->get('/api/my/documents/form137/file')->assertOk();
        $this->actingAs($b)->getJson('/api/my/documents/form137/file')->assertStatus(404);
    }

    public function test_registrar_can_change_the_deadline(): void
    {
        $reg = $this->registrar();
        $this->actingAs($reg)->putJson('/api/registrar/settings', ['deadline' => '2026-12-15'])->assertOk();
        $this->getJson('/api/config')->assertJsonPath('deadline', '2026-12-15');
        $this->actingAs($reg)->putJson('/api/registrar/settings', ['deadline' => '2026-02-31'])->assertStatus(400);
    }
}

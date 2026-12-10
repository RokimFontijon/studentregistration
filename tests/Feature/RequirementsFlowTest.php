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
        $this->getJson('/api/config')->assertOk()->assertJsonCount(4, 'documents');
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
        $this->assertDatabaseCount('documents', 4);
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
        $first->assertJsonPath('progress.total', 4)->assertJsonPath('progress.percent', 0);

        $this->verifyOne($reg, $u, 'psa')->assertOk();
        $this->upload($u, 'medical')->assertOk();
        $app = $this->actingAs($u)->getJson('/api/my/application')->assertOk();
        $app->assertJsonPath('progress.verified', 1)->assertJsonPath('progress.submitted', 1)
            ->assertJsonPath('progress.missing', 2)->assertJsonPath('progress.percent', 25);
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

    private function request(User $reg, ?User $u, string $name, bool $required = true, string $accepts = 'any')
    {
        return $this->actingAs($reg)->postJson('/api/registrar/requests', [
            'applicantId' => $u?->applicant->id, 'name' => $name, 'instructions' => 'Latest copy, with the seal',
            'required' => $required, 'accepts' => $accepts,
        ]);
    }

    private function keyFor(User $u, string $name): string
    {
        return Requirement::where('name', $name)->where('active', true)->where('kind', '!=', 'main')->where(fn ($q) => $q->whereNull('applicant_id')->orWhere('applicant_id', $u->applicant->id))->value('key');
    }

    public function test_id_photo_is_no_longer_a_default_requirement(): void
    {
        $u = $this->student();
        $this->actingAs($u)->post('/api/my/documents/photo', ['file' => $this->png()], ['Accept' => 'application/json'])->assertStatus(404);
    }

    public function test_other_requirements_start_empty(): void
    {
        $u = $this->student();
        $docs = $this->actingAs($u)->getJson('/api/my/application')->assertOk()->json('documents');
        $this->assertSame(['main'], array_values(array_unique(array_column($docs, 'kind'))));
    }

    public function test_registrar_can_request_an_image_only_document_from_one_student(): void
    {
        $u = $this->student();
        $other = $this->student('Jerome Villanueva', 'jerome@test.local');
        $reg = $this->registrar();
        $this->request($reg, $u, '2x2 ID Photo', true, 'image')->assertCreated();

        $app = $this->actingAs($u)->getJson('/api/my/application')->assertOk();
        $app->assertJsonPath('progress.total', 5)->assertJsonPath('documents.4.kind', 'request')->assertJsonPath('documents.4.required', true);
        $this->assertStringContainsString('2x2 ID Photo', $app->json('notices.0.message'));
        $this->actingAs($other)->getJson('/api/my/application')->assertJsonPath('progress.total', 4);

        $key = $this->keyFor($u, '2x2 ID Photo');
        $this->actingAs($u)->post("/api/my/documents/{$key}", ['file' => $this->pdf()], ['Accept' => 'application/json'])
            ->assertStatus(400)->assertJson(['error' => 'This requirement needs a JPG or PNG image.']);
        $this->upload($u, $key)->assertOk();
        // Another student cannot upload to it.
        $this->upload($other, $key)->assertStatus(404);
    }

    public function test_required_request_holds_up_clearance_and_optional_does_not(): void
    {
        $u = $this->student();
        $reg = $this->registrar();
        $this->request($reg, $u, 'Barangay Clearance', true)->assertCreated();
        $this->request($reg, $u, 'Certificate of Awards', false)->assertCreated();
        foreach (Requirements::typeKeys() as $type) {
            $this->verifyOne($reg, $u, $type)->assertOk()->assertJsonPath('cleared', false);
        }
        $this->actingAs($u)->getJson('/api/my/application')->assertJsonPath('progress.total', 5)->assertJsonPath('progress.percent', 80);
        $this->verifyOne($reg, $u, $this->keyFor($u, 'Barangay Clearance'))->assertOk()->assertJsonPath('cleared', true);
    }

    public function test_cancelling_the_last_required_request_clears_the_student(): void
    {
        $u = $this->student();
        $reg = $this->registrar();
        $this->request($reg, $u, 'Barangay Clearance', true)->assertCreated();
        foreach (Requirements::typeKeys() as $type) {
            $this->verifyOne($reg, $u, $type)->assertOk();
        }
        $id = $this->actingAs($reg)->getJson('/api/registrar/requests')->assertOk()->assertJsonCount(1)->json('0.id');
        $this->actingAs($reg)->deleteJson("/api/registrar/requests/{$id}")->assertOk();
        $this->actingAs($u)->getJson('/api/my/application')->assertJsonPath('status.label', 'Cleared for enrollment');
        $this->actingAs($reg)->getJson('/api/registrar/requests')->assertJsonCount(0);
    }

    public function test_request_to_all_students_reaches_everyone_not_yet_cleared(): void
    {
        $a = $this->student('Maria Santos', 'maria@test.local');
        $b = $this->student('Jerome Villanueva', 'jerome@test.local');
        $reg = $this->registrar();
        $this->request($reg, null, 'NBI Clearance', true)->assertCreated();
        foreach ([$a, $b] as $u) {
            $this->actingAs($u)->getJson('/api/my/application')->assertJsonPath('progress.total', 5)->assertJsonPath('documents.4.name', 'NBI Clearance');
        }
        // Students who register later get it too.
        $c = $this->student('Ana Cruz', 'ana@test.local');
        $this->actingAs($c)->getJson('/api/my/application')->assertJsonPath('progress.total', 5);
        // It is not shown as a main requirement on the register page.
        $this->getJson('/api/config')->assertJsonCount(4, 'documents');
    }

    public function test_request_needs_a_name_and_a_required_choice(): void
    {
        $u = $this->student();
        $reg = $this->registrar();
        $this->actingAs($reg)->postJson('/api/registrar/requests', ['applicantId' => $u->applicant->id, 'name' => 'x', 'required' => true])->assertStatus(400);
        $this->actingAs($reg)->postJson('/api/registrar/requests', ['applicantId' => $u->applicant->id, 'name' => 'Barangay Clearance'])->assertStatus(400);
        $this->actingAs($u)->postJson('/api/registrar/requests', ['name' => 'Barangay Clearance', 'required' => true])->assertStatus(403);
    }

    public function test_student_can_add_and_remove_an_other_document(): void
    {
        $u = $this->student();
        $this->actingAs($u)->post('/api/my/other-documents', ['name' => 'Transfer Credential', 'note' => 'From my old school', 'file' => $this->pdf()], ['Accept' => 'application/json'])
            ->assertCreated();
        $app = $this->actingAs($u)->getJson('/api/my/application')->assertOk();
        $app->assertJsonPath('documents.4.kind', 'student')->assertJsonPath('documents.4.required', false)
            ->assertJsonPath('documents.4.status', 'submitted')->assertJsonPath('progress.total', 4);

        $this->actingAs($this->registrar())->getJson('/api/registrar/queue')->assertJsonCount(1)->assertJsonPath('0.docName', 'Transfer Credential');

        $key = $app->json('documents.4.type');
        $stored = $u->applicant->documents()->where('type', $key)->value('stored_name');
        $this->actingAs($u)->deleteJson("/api/my/documents/{$key}")->assertOk();
        Storage::disk('local')->assertMissing('uploads/' . $stored);
        $this->actingAs($u)->getJson('/api/my/application')->assertJsonCount(4, 'documents');
    }

    public function test_student_added_document_needs_a_name_and_a_real_file(): void
    {
        $u = $this->student();
        $this->actingAs($u)->post('/api/my/other-documents', ['name' => 'ab', 'file' => $this->pdf()], ['Accept' => 'application/json'])->assertStatus(400);
        $fake = UploadedFile::fake()->createWithContent('x.pdf', 'not a pdf');
        $this->actingAs($u)->post('/api/my/other-documents', ['name' => 'Affidavit', 'file' => $fake], ['Accept' => 'application/json'])->assertStatus(400);
        $this->assertSame(0, Requirement::where('kind', 'student')->count());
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

    public function test_registrar_can_open_one_students_page_with_their_history(): void
    {
        $u = $this->student();
        $this->student('Jerome Villanueva', 'jerome@test.local');
        $this->upload($u, 'psa')->assertOk();
        $reg = $this->registrar();
        $res = $this->actingAs($reg)->getJson('/api/registrar/applicants/' . $u->applicant->id)->assertOk();
        $res->assertJsonPath('name', 'Maria Santos')->assertJsonCount(4, 'documents')->assertJsonPath('history.0.message', 'Uploaded PSA Birth Certificate');
        $this->assertCount(2, $res->json('history'));
        $this->actingAs($reg)->getJson('/api/registrar/applicants/999')->assertStatus(404);
        $this->actingAs($u)->getJson('/api/registrar/applicants/' . $u->applicant->id)->assertStatus(403);
    }

    public function test_registrar_can_change_the_deadline(): void
    {
        $reg = $this->registrar();
        $this->actingAs($reg)->putJson('/api/registrar/settings', ['deadline' => '2026-12-15'])->assertOk();
        $this->getJson('/api/config')->assertJsonPath('deadline', '2026-12-15');
        $this->actingAs($reg)->putJson('/api/registrar/settings', ['deadline' => '2026-02-31'])->assertStatus(400);
    }
}

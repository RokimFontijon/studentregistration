<?php

namespace App\Http\Controllers;

use App\Models\Applicant;
use App\Models\AuditLog;
use App\Models\Document;
use App\Models\Notice;
use App\Models\Requirement;
use App\Models\Setting;
use App\Support\Api;
use App\Support\Files;
use App\Support\Requirements;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class RegistrarController extends Controller
{
    private function allApplicants(): array
    {
        $dl = Setting::deadline();
        Requirements::syncDocuments();
        return Applicant::with(['user', 'documents'])->get()
            ->map(fn ($a) => Requirements::applicantDto($a, $a->documents, $dl))->all();
    }

    public function summary()
    {
        $list = collect($this->allApplicants());
        return response()->json([
            'inQueue' => Document::where('status', 'submitted')->whereIn('type', Requirements::activeKeys())->count(),
            'atRisk' => $list->filter(fn ($a) => count($a['risk']) > 0)->count(),
            'cleared' => $list->filter(fn ($a) => $a['clearedAt'])->count(),
            'applicants' => $list->count(),
            'deadline' => Setting::deadlineValue(),
        ]);
    }

    // Flowchart: documents join the review queue, oldest first.
    public function queue()
    {
        $active = Requirements::activeKeys();
        $rows = Document::with('applicant.user')->where('status', 'submitted')->whereIn('type', $active)
            ->orderBy('submitted_at')->orderBy('id')->get();
        return response()->json($rows->map(fn ($d) => [
            'id' => $d->id, 'type' => $d->type, 'fileName' => $d->original_name, 'size' => $d->size,
            'submittedAt' => Requirements::ms($d->submitted_at),
            'applicantId' => $d->applicant_id, 'ref' => $d->applicant->ref, 'program' => $d->applicant->program,
            'name' => $d->applicant->user->name, 'docName' => Requirements::docName($d->type),
            'checklist' => Requirements::spec($d->type)['checklist'] ?? [],
            'kind' => Requirements::spec($d->type)['kind'] ?? 'main',
            'required' => Requirements::spec($d->type)['required'] ?? true,
            'purpose' => Requirements::spec($d->type)['purpose'] ?? '',
        ])->values()->all());
    }

    public function applicants(Request $request)
    {
        $q = strtolower(trim((string) $request->query('q', '')));
        $list = collect($this->allApplicants());
        if ($q !== '') {
            $list = $list->filter(function ($a) use ($q) {
                foreach ([$a['name'], $a['ref'], $a['email'], $a['program']] as $v) {
                    if (str_contains(strtolower($v), $q)) {
                        return true;
                    }
                }
                return false;
            });
        }
        return response()->json($list->sortBy('touchedAt')->values()->all());
    }

    /** One student's page: their documents and their own history from the audit trail. */
    public function showApplicant(int $id)
    {
        $a = Applicant::with(['user', 'documents'])->find($id);
        if (!$a) {
            return Api::fail(404, 'Applicant not found.');
        }
        Requirements::syncDocuments($a);
        $a->load('documents');
        $dto = Requirements::applicantDto($a, $a->documents, Setting::deadline());
        $dto['history'] = AuditLog::where('applicant_id', $a->id)->orderByDesc('created_at')->orderByDesc('id')->limit(50)->get()
            ->map(fn ($r) => ['id' => $r->id, 'ts' => Requirements::ms($r->created_at), 'role' => $r->actor_role, 'actor' => $r->actor_name, 'message' => $r->message])
            ->all();
        return response()->json($dto);
    }

    public function documentFile(Request $request, int $id)
    {
        return Files::respond($request, Document::find($id));
    }

    public function verify(Request $request, int $id)
    {
        $d0 = Document::find($id);
        if (!$d0) {
            return Api::fail(404, 'Document not found.');
        }
        $spec = Requirements::spec($d0->type);
        if (!$spec) {
            return Api::fail(404, 'Requirement not found.');
        }
        $checks = $request->input('checks');
        if (!is_array($checks) || count($checks) !== count($spec['checklist']) || !collect($checks)->every(fn ($c) => $c === true)) {
            return Api::fail(400, 'Complete every item on the verification checklist first.');
        }

        $user = $request->user();
        $out = DB::transaction(function () use ($d0, $user) {
            $d = Document::lockForUpdate()->find($d0->id);
            if ($d->status !== 'submitted') {
                return ['conflict' => true];
            }
            $a = Applicant::find($d->applicant_id);
            $d->update(['status' => 'verified', 'reviewed_at' => now(), 'reviewed_by' => $user->id, 'remarks' => null]);
            $a->bump();
            AuditLog::record($user, $a, 'Marked ' . Requirements::docName($d->type) . ' Verified');
            Notice::send($a->id, Requirements::docName($d->type) . ' was verified.');
            return ['cleared' => Requirements::clearIfDone($a)];
        });

        if (!empty($out['conflict'])) {
            return Api::fail(409, 'This document is no longer waiting for review.');
        }
        return response()->json(['ok' => true, 'cleared' => $out['cleared']]);
    }

    public function returnDocument(Request $request, int $id)
    {
        $remarks = is_string($request->input('remarks')) ? trim($request->input('remarks')) : '';
        if (mb_strlen($remarks) < 5 || mb_strlen($remarks) > 500) {
            return Api::fail(400, 'Add remarks (5 to 500 characters) so the student knows what to fix.');
        }
        $user = $request->user();
        $out = DB::transaction(function () use ($id, $remarks, $user) {
            $d = Document::lockForUpdate()->find($id);
            if (!$d) {
                return ['notFound' => true];
            }
            if ($d->status !== 'submitted') {
                return ['conflict' => true];
            }
            $a = Applicant::find($d->applicant_id);
            $d->update(['status' => 'returned', 'remarks' => $remarks, 'reviewed_at' => now(), 'reviewed_by' => $user->id]);
            $a->bump();
            AuditLog::record($user, $a, 'Sent back ' . Requirements::docName($d->type) . ' with remarks');
            Notice::send($a->id, Requirements::docName($d->type) . ' was sent back: ' . $remarks);
            return [];
        });
        if (!empty($out['notFound'])) {
            return Api::fail(404, 'Document not found.');
        }
        if (!empty($out['conflict'])) {
            return Api::fail(409, 'This document is no longer waiting for review.');
        }
        return response()->json(['ok' => true]);
    }

    public function remind(Request $request, int $id)
    {
        $a = Applicant::with(['user', 'documents'])->find($id);
        if (!$a) {
            return Api::fail(404, 'Applicant not found.');
        }
        Requirements::syncDocuments($a);
        $a->load('documents');
        if (!Requirements::riskReasons($a, $a->documents, Setting::deadline())) {
            return Api::fail(409, 'This applicant is not flagged At risk.');
        }
        if ($a->reminded_at && now()->getTimestamp() - $a->reminded_at->getTimestamp() < Requirements::DAY) {
            return Api::fail(409, 'A reminder was already sent in the last 24 hours.');
        }
        $need = Requirements::applicableDocs($a->documents)->filter(fn ($d) => in_array($d->status, ['missing', 'returned'], true))
            ->map(fn ($d) => Requirements::docName($d->type))->values()->all();
        $user = $request->user();
        DB::transaction(function () use ($a, $need, $user) {
            $a->update(['reminded_at' => now()]);
            Notice::send($a->id, 'Reminder from the registrar: please submit '
                . ($need ? implode(', ', $need) : 'your remaining requirements') . ' before ' . Setting::deadlineValue() . '.');
            AuditLog::record($user, $a, 'Sent a reminder to the student');
        });
        return response()->json(['ok' => true]);
    }

    /** Active "Request a document" items, newest first. */
    public function requests()
    {
        $rows = Requirement::with('applicant.user')->where('kind', 'request')->where('active', true)->orderByDesc('id')->get();
        $docs = Document::whereIn('type', $rows->pluck('key'))->get(['type', 'status'])->groupBy('type');
        return response()->json($rows->map(function ($r) use ($docs) {
            $st = $docs->get($r->key, collect())->countBy('status');
            return [
                'id' => $r->id, 'name' => $r->name, 'instructions' => $r->purpose ?? '', 'required' => $r->required,
                'accepts' => $r->accepts, 'forAll' => $r->for_all, 'createdAt' => Requirements::ms($r->created_at),
                'applicantId' => $r->applicant_id,
                'student' => $r->applicant ? ['name' => $r->applicant->user->name, 'ref' => $r->applicant->ref] : null,
                'counts' => [
                    'missing' => $st->get('missing', 0), 'submitted' => $st->get('submitted', 0),
                    'returned' => $st->get('returned', 0), 'verified' => $st->get('verified', 0),
                ],
            ];
        })->values()->all());
    }

    /** Registrar asks one student (applicantId) or every student not yet cleared (no applicantId) for a document. */
    public function storeRequest(Request $request)
    {
        $name = is_string($request->input('name')) ? trim($request->input('name')) : '';
        $instructions = is_string($request->input('instructions')) ? trim($request->input('instructions')) : '';
        $required = $request->input('required');
        $accepts = $request->input('accepts', 'any');
        $applicantId = $request->input('applicantId');

        if (mb_strlen($name) < 3 || mb_strlen($name) > 80) {
            return Api::fail(400, 'Enter the document name (3 to 80 characters).');
        }
        if (mb_strlen($instructions) > 300) {
            return Api::fail(400, 'Keep the instructions under 300 characters.');
        }
        if (!is_bool($required)) {
            return Api::fail(400, 'Choose Required or Optional.');
        }
        if (!in_array($accepts, ['any', 'image'], true)) {
            return Api::fail(400, 'Choose which files to accept.');
        }
        $one = null;
        if ($applicantId !== null) {
            $one = is_int($applicantId) ? Applicant::find($applicantId) : null;
            if (!$one) {
                return Api::fail(404, 'Applicant not found.');
            }
            if ($one->cleared_at) {
                return Api::fail(409, 'This student is already cleared for enrollment.');
            }
        }

        $user = $request->user();
        $r = DB::transaction(function () use ($name, $instructions, $required, $accepts, $one, $user) {
            $r = Requirement::create([
                'key' => 'req-' . Str::lower(Str::random(10)), 'name' => $name, 'purpose' => $instructions,
                'checklist' => Requirements::REQUEST_CHECKLIST, 'accepts' => $accepts, 'active' => true,
                'for_all' => !$one, 'applicant_id' => $one?->id, 'kind' => 'request', 'required' => $required,
                'sort_order' => 1000, 'created_at' => now(),
            ]);
            Requirements::flush();
            $tag = $required ? 'required' : 'optional';
            $msg = "The registrar is asking for {$name} ({$tag})." . ($instructions !== '' ? " {$instructions}" : '');
            if ($one) {
                Document::create(['applicant_id' => $one->id, 'type' => $r->key]);
                $one->bump();
                Notice::send($one->id, $msg);
                AuditLog::record($user, $one, "Requested {$name} ({$tag})");
            } else {
                Requirements::syncDocuments();
                foreach (Applicant::whereNull('cleared_at')->pluck('id') as $id) {
                    Notice::send($id, $msg);
                }
                AuditLog::record($user, null, "Requested {$name} ({$tag}) from every student not yet cleared");
            }
            return $r;
        });
        return response()->json(['ok' => true, 'id' => $r->id], 201);
    }

    /** Cancels a request. Uploaded files are kept for the record but no longer count. */
    public function cancelRequest(Request $request, int $id)
    {
        $r = Requirement::where('kind', 'request')->where('active', true)->find($id);
        if (!$r) {
            return Api::fail(404, 'Request not found.');
        }
        $user = $request->user();
        DB::transaction(function () use ($r, $user) {
            $r->update(['active' => false]);
            Requirements::flush();
            $ids = Document::where('type', $r->key)->pluck('applicant_id');
            foreach (Applicant::whereIn('id', $ids)->get() as $a) {
                // A cancelled required document may have been the last thing holding up clearance.
                Requirements::clearIfDone($a);
            }
            $one = $r->applicant_id ? Applicant::find($r->applicant_id) : null;
            if ($one) {
                Notice::send($one->id, "The registrar no longer needs {$r->name}.");
            }
            AuditLog::record($user, $one, "Cancelled the request for {$r->name}");
        });
        return response()->json(['ok' => true]);
    }

    public function audit(Request $request)
    {
        $limit = min(max((int) $request->query('limit', 30) ?: 30, 1), 200);
        $offset = max((int) $request->query('offset', 0), 0);
        $rows = AuditLog::orderByDesc('created_at')->orderByDesc('id')->skip($offset)->take($limit)->get();
        return response()->json($rows->map(fn ($r) => [
            'id' => $r->id, 'ts' => Requirements::ms($r->created_at), 'role' => $r->actor_role,
            'actor' => $r->actor_name, 'ref' => $r->ref, 'message' => $r->message,
        ])->all());
    }

    public function updateSettings(Request $request)
    {
        $v = $request->input('deadline');
        if (!is_string($v) || !Requirements::validDate($v)) {
            return Api::fail(400, 'Enter the deadline as a date.');
        }
        Setting::setDeadline($v);
        AuditLog::record($request->user(), null, "Set the document deadline to {$v}");
        return response()->json(['deadline' => $v]);
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\Applicant;
use App\Models\AuditLog;
use App\Models\Document;
use App\Models\Notice;
use App\Models\Setting;
use App\Support\Api;
use App\Support\Files;
use App\Support\Requirements;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class RegistrarController extends Controller
{
    private const SYSTEM = ['role' => 'system', 'name' => 'System'];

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

            // Flowchart: every requirement verified? -> cleared for enrollment, clearance slip issued
            Requirements::syncDocuments($a);
            $docs = Requirements::applicableDocs($a->documents()->get());
            $cleared = false;
            if ($docs->isNotEmpty() && $docs->every(fn ($x) => $x->status === 'verified')) {
                $n = $docs->count();
                $a->update(['cleared_at' => now()]);
                AuditLog::record(self::SYSTEM, $a, "All {$n} requirements verified. Cleared for enrollment, clearance slip issued");
                Notice::send($a->id, "All {$n} requirements are verified. You are cleared for enrollment. Your clearance slip is ready.");
                $cleared = true;
            }
            return ['cleared' => $cleared];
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

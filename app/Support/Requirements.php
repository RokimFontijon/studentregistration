<?php

namespace App\Support;

use App\Models\Applicant;
use App\Models\AuditLog;
use App\Models\Document;
use App\Models\Notice;
use App\Models\Requirement;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Business rules taken from the system flowchart: document types, checklists,
 * at-risk and status rules, and the JSON shapes sent to the frontend.
 */
class Requirements
{
    public const DAY = 86400;
    public const STALL_DAYS = 14;       // "stalled 14+ days"
    public const DEADLINE_WINDOW = 7;   // "near deadline"

    public const PROGRAMS = [
        'BS Information Technology',
        'BS Business Administration',
        'BS Entrepreneurship',
        'Bachelor of Elementary Education',
    ];

    private static ?Collection $catalog = null;

    /** All requirements (active or not), in display order, keyed by key. */
    public static function catalog(): Collection
    {
        return self::$catalog ??= Requirement::orderBy('sort_order')->orderBy('id')->get()->keyBy('key');
    }

    /** Call after changing the requirements table. */
    public static function flush(): void
    {
        self::$catalog = null;
    }

    public const MAX_STUDENT_ADDED = 10;

    /** Checklists for "other" documents, since the registrar or student only gives a name. */
    public const REQUEST_CHECKLIST = ['Matches what the registrar asked for', 'File is clear and readable'];
    public const STUDENT_CHECKLIST = ['File is clear and readable', 'Document is relevant to the student’s application'];

    private static function shape(Requirement $r): array
    {
        return [
            'type' => $r->key, 'name' => $r->name, 'purpose' => $r->purpose ?? '',
            'checklist' => $r->checklist ?? [], 'accepts' => $r->accepts,
            'kind' => $r->kind ?? 'main', 'required' => (bool) ($r->required ?? true),
        ];
    }

    /** The main requirements every student sees on the register page (Form 137, PSA, ...). */
    public static function types(): array
    {
        return self::catalog()->filter(fn ($r) => $r->active && $r->for_all && ($r->kind ?? 'main') === 'main')
            ->map(fn ($r) => self::shape($r))->values()->all();
    }

    public static function typeKeys(): array
    {
        return array_column(self::types(), 'type');
    }

    /** Every active requirement given to all students: the main ones plus registrar requests sent to everyone. */
    public static function syncKeys(): array
    {
        return self::catalog()->filter(fn ($r) => $r->active && $r->for_all)->keys()->all();
    }

    /** Every active requirement, including ones asked from specific students only. */
    public static function activeKeys(): array
    {
        return self::catalog()->filter(fn ($r) => $r->active)->keys()->all();
    }

    public static function spec(string $type): ?array
    {
        $r = self::catalog()->get($type);
        return $r ? self::shape($r) : null;
    }

    public static function docName(string $type): string
    {
        return self::spec($type)['name'] ?? $type;
    }

    /** Documents that currently count: their requirement is still active. Sorted like the catalog. */
    public static function applicableDocs(Collection $docs): Collection
    {
        $active = array_flip(self::activeKeys());
        $order = self::catalog()->keys()->flip();
        return $docs->filter(fn ($d) => isset($active[$d->type]))
            ->sortBy(fn ($d) => sprintf('%05d-%08d', $order[$d->type] ?? 99999, $d->id))->values();
    }

    /**
     * Makes sure students have a (blank) document row for every active requirement.
     * Students who are already cleared keep what they were cleared under.
     */
    public static function syncDocuments(?Applicant $only = null): void
    {
        $keys = self::syncKeys();
        $applicants = $only ? collect([$only]) : Applicant::whereNull('cleared_at')->get(['id', 'cleared_at']);
        $applicants = $applicants->filter(fn ($a) => !$a->cleared_at);
        if ($applicants->isEmpty() || !$keys) {
            return;
        }
        $have = Document::whereIn('applicant_id', $applicants->pluck('id'))->get(['applicant_id', 'type'])
            ->groupBy('applicant_id')->map(fn ($g) => $g->pluck('type')->all());
        foreach ($applicants as $a) {
            foreach (array_diff($keys, $have->get($a->id, [])) as $type) {
                Document::create(['applicant_id' => $a->id, 'type' => $type]);
            }
        }
    }

    /** A date-only deadline ("2026-11-30") ends at 23:59 Philippine time. */
    public static function deadline(string $value): Carbon
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return Carbon::parse($value . ' 23:59:00', 'Asia/Manila');
        }
        return Carbon::parse($value);
    }

    public static function validDate(string $value): bool
    {
        return (bool) preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m)
            && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    /** Flowchart: "Missing docs near deadline or stalled 14+ days?" -> At risk */
    public static function riskReasons(Applicant $a, Collection $docs, Carbon $deadline, ?Carbon $now = null): array
    {
        $now ??= Carbon::now();
        if ($a->cleared_at) {
            return [];
        }
        $docs = self::applicableDocs($docs);
        $reasons = [];
        $idle = (int) floor(($now->getTimestamp() - $a->touched_at->getTimestamp()) / self::DAY);
        if ($idle >= self::STALL_DAYS) {
            $reasons[] = "No activity for {$idle} days";
        }
        $need = self::requiredDocs($docs)->filter(fn ($d) => in_array($d->status, ['missing', 'returned'], true))->count();
        $left = (int) ceil(($deadline->getTimestamp() - $now->getTimestamp()) / self::DAY);
        if ($need && $left <= self::DEADLINE_WINDOW) {
            $word = $need > 1 ? 'documents' : 'document';
            $when = $left < 0 ? 'passed' : 'in ' . $left . ($left === 1 ? ' day' : ' days');
            $reasons[] = "{$need} {$word} still needed, deadline {$when}";
        }
        return $reasons;
    }

    public static function overallStatus(Applicant $a, Collection $docs): array
    {
        if ($a->cleared_at) {
            return ['label' => 'Cleared for enrollment', 'tone' => 'ok'];
        }
        $docs = self::applicableDocs($docs);
        $st = $docs->pluck('status')->all();
        if (in_array('returned', $st, true)) {
            return ['label' => 'Waiting on student', 'tone' => 'bad'];
        }
        if (in_array('submitted', $st, true)) {
            return ['label' => 'Under review', 'tone' => 'info'];
        }
        return ['label' => 'Documents needed', 'tone' => 'idle'];
    }

    /** The frontend works in epoch milliseconds. */
    public static function ms(?Carbon $c): ?int
    {
        return $c ? $c->getTimestamp() * 1000 : null;
    }

    /** Only required documents count for progress, risk and clearance. Optional ones never block. */
    public static function requiredDocs(Collection $docs): Collection
    {
        return $docs->filter(fn ($d) => self::spec($d->type)['required'] ?? true)->values();
    }

    /**
     * Flowchart: every required document verified? -> cleared for enrollment, clearance slip issued.
     * Call inside a transaction after anything that can finish a student's requirements.
     */
    public static function clearIfDone(Applicant $a): bool
    {
        if ($a->cleared_at) {
            return false;
        }
        self::syncDocuments($a);
        $docs = self::requiredDocs(self::applicableDocs($a->documents()->get()));
        if ($docs->isEmpty() || !$docs->every(fn ($x) => $x->status === 'verified')) {
            return false;
        }
        $n = $docs->count();
        $a->update(['cleared_at' => now()]);
        AuditLog::record(['role' => 'system', 'name' => 'System'], $a, "All {$n} required documents verified. Cleared for enrollment, clearance slip issued");
        Notice::send($a->id, "All {$n} required documents are verified. You are cleared for enrollment. Your clearance slip is ready.");
        return true;
    }

    public static function docDto(Document $d): array
    {
        $spec = self::spec($d->type);
        return [
            'id' => $d->id, 'type' => $d->type, 'name' => self::docName($d->type), 'status' => $d->status,
            'purpose' => $spec['purpose'] ?? '', 'accepts' => $spec['accepts'] ?? 'any',
            'kind' => $spec['kind'] ?? 'main', 'required' => $spec['required'] ?? true,
            'fileName' => $d->original_name, 'size' => $d->size,
            'submittedAt' => self::ms($d->submitted_at), 'reviewedAt' => self::ms($d->reviewed_at),
            'remarks' => $d->status === 'returned' ? $d->remarks : null,
            'removable' => in_array($d->status, ['submitted', 'returned'], true),
        ];
    }

    public static function progress(Applicant $a, Collection $docs): array
    {
        $docs = self::requiredDocs($docs);
        $total = $docs->count();
        $verified = $docs->where('status', 'verified')->count();
        return [
            'verified' => $verified,
            'submitted' => $docs->where('status', 'submitted')->count(),
            'returned' => $docs->where('status', 'returned')->count(),
            'missing' => $docs->where('status', 'missing')->count(),
            'total' => $total,
            'percent' => $a->cleared_at ? 100 : ($total ? (int) round($verified / $total * 100) : 0),
        ];
    }

    public static function applicantDto(Applicant $a, Collection $docs, Carbon $deadline): array
    {
        $docs = self::applicableDocs($docs);
        $progress = self::progress($a, $docs);
        return [
            'id' => $a->id, 'ref' => $a->ref, 'name' => $a->user->name, 'email' => $a->user->email, 'program' => $a->program,
            'createdAt' => self::ms($a->created_at), 'touchedAt' => self::ms($a->touched_at),
            'clearedAt' => self::ms($a->cleared_at), 'remindedAt' => self::ms($a->reminded_at),
            'documents' => $docs->map(fn ($d) => self::docDto($d))->all(),
            'verified' => $progress['verified'],
            'progress' => $progress,
            'status' => self::overallStatus($a, $docs),
            'risk' => self::riskReasons($a, $docs, $deadline),
        ];
    }
}

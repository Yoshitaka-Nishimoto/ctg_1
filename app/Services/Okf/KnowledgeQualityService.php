<?php

namespace App\Services\Okf;

use App\Models\DecisionTrace;
use App\Models\GraphEdge;
use App\Models\Knowhow;
use App\Models\User;
use App\Services\ContextGraph\DecisionRecorder;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Quality and freshness management for know-hows (OKF Stage 3: sources / verified / stale_after, D-0040).
 *
 * Every verification, freshness refresh, or stale flag writes an append-only decision trace
 * via DecisionRecorder so the history of why a piece of knowledge was trusted or expired stays auditable.
 */
class KnowledgeQualityService
{
    public const MIN_REASON_CHARS = 10;

    /** @var array<string, string> */
    public const FRESHNESS_LABELS = [
        'fresh' => '鮮度良好',
        'expiring' => '期限間近',
        'stale' => '鮮度切れ',
    ];

    /** @var array<string, string> */
    public const ISSUE_LABELS = [
        'chat_unverified' => 'チャット由来・未検証',
        'missing_evidence' => '根拠リンクなし',
        'has_contradiction' => '矛盾あり',
        'low_confidence' => '確信度が低い',
    ];

    /** @var list<string> */
    public const FILTERS = [
        'all',
        'stale',
        'expiring',
        'unverified',
        'verified',
        'chat_unverified',
        'missing_evidence',
        'contradicted',
        'low_confidence',
    ];

    public function __construct(private readonly DecisionRecorder $recorder) {}

    public function defaultStaleDaysFor(Knowhow|string $knowhowOrCategory): int
    {
        $category = $knowhowOrCategory instanceof Knowhow ? (string) $knowhowOrCategory->category : $knowhowOrCategory;
        $map = (array) config('ctg.quality.category_stale_days', []);

        if (isset($map[$category]) && is_numeric($map[$category])) {
            return max(1, (int) $map[$category]);
        }

        return max(1, (int) config('ctg.okf.default_stale_days', 180));
    }

    public function defaultStaleAfterFor(Knowhow $knowhow, ?Carbon $base = null): Carbon
    {
        $tz = (string) config('ctg.display_timezone', 'Asia/Tokyo');
        $anchor = ($base ?? $knowhow->verified_at ?? $knowhow->created_at ?? now())->copy()->setTimezone($tz)->startOfDay();

        return $anchor->addDays($this->defaultStaleDaysFor($knowhow));
    }

    public function effectiveStaleAfter(Knowhow $knowhow): Carbon
    {
        $tz = (string) config('ctg.display_timezone', 'Asia/Tokyo');

        if ($knowhow->stale_after !== null) {
            return Carbon::createFromFormat('Y-m-d', $knowhow->stale_after->format('Y-m-d'), $tz)->startOfDay();
        }

        return $this->defaultStaleAfterFor($knowhow);
    }

    /** @return 'fresh'|'expiring'|'stale' */
    public function freshness(Knowhow $knowhow, ?Carbon $today = null): string
    {
        $today = $today ?? $this->today();
        $deadline = $this->effectiveStaleAfter($knowhow);

        if ($deadline->lessThanOrEqualTo($today)) {
            return 'stale';
        }

        $expiringDays = max(1, (int) config('ctg.quality.expiring_soon_days', 30));
        if ($deadline->lessThanOrEqualTo($today->copy()->addDays($expiringDays))) {
            return 'expiring';
        }

        return 'fresh';
    }

    /**
     * Evaluate verification, freshness, and source quality signals for one know-how.
     *
     * @return array{
     *     verified: bool,
     *     verified_at: ?Carbon,
     *     freshness: 'fresh'|'expiring'|'stale',
     *     effective_stale_after: string,
     *     issues: list<string>
     * }
     */
    public function assess(Knowhow $knowhow, ?bool $hasContradiction = null, ?Carbon $today = null): array
    {
        $knowhow->loadMissing('source:id,kind');
        $today = $today ?? $this->today();

        $verified = $knowhow->isVerified();
        $deadline = $this->effectiveStaleAfter($knowhow);
        $freshness = $this->freshness($knowhow, $today);

        $issues = [];

        if ($knowhow->source?->kind === 'chat' && ! $verified) {
            $issues[] = 'chat_unverified';
        }

        if (empty($knowhow->evidence)) {
            $issues[] = 'missing_evidence';
        }

        $contradicted = $hasContradiction ?? isset($this->contradictedKnowhowIds([$knowhow->id])[$knowhow->id]);
        if ($contradicted) {
            $issues[] = 'has_contradiction';
        }

        $lowThreshold = (float) config('ctg.quality.low_confidence_threshold', 0.65);
        if ($knowhow->confidence !== null && (float) $knowhow->confidence < $lowThreshold) {
            $issues[] = 'low_confidence';
        }

        return [
            'verified' => $verified,
            'verified_at' => $knowhow->verified_at,
            'freshness' => $freshness,
            'effective_stale_after' => $deadline->format('Y-m-d'),
            'issues' => $issues,
        ];
    }

    /**
     * Mark a know-how as human-verified and set its freshness deadline.
     */
    public function verify(Knowhow $knowhow, User $user, string $reason, ?string $staleAfter = null): DecisionTrace
    {
        return $this->applyVerification($knowhow, $user, $reason, $staleAfter, 'knowhow.verify');
    }

    /**
     * Re-confirm a know-how and extend its freshness deadline.
     */
    public function refresh(Knowhow $knowhow, User $user, string $reason, ?string $staleAfter = null): DecisionTrace
    {
        return $this->applyVerification($knowhow, $user, $reason, $staleAfter, 'knowhow.refresh');
    }

    /**
     * Explicitly expire a know-how so it surfaces as stale in `/quality`, OKF, and `/ask`.
     */
    public function flagStale(Knowhow $knowhow, User $user, string $reason): DecisionTrace
    {
        $this->assertActive($knowhow);
        $reason = $this->assertValidReason($reason);

        $expiredDate = $this->today()->copy()->subDay()->format('Y-m-d');

        return DB::transaction(function () use ($knowhow, $user, $reason, $expiredDate): DecisionTrace {
            $locked = Knowhow::query()->whereKey($knowhow->id)->lockForUpdate()->firstOrFail();
            $previousStaleAfter = $this->effectiveStaleAfter($locked)->format('Y-m-d');

            $locked->update([
                'stale_after' => $expiredDate,
            ]);

            return $this->recorder->record(
                action: 'knowhow.flag_stale',
                actorType: 'human',
                actorId: (string) $user->id,
                subject: $locked,
                rationale: $reason,
                outcome: 'applied',
                inputs: [
                    'previous_stale_after' => $previousStaleAfter,
                    'new_stale_after' => $expiredDate,
                    'was_verified' => $locked->isVerified(),
                ],
                isPrecedent: false,
            );
        });
    }

    /**
     * Audit all active know-hows and return summary counts plus filtered, priority-sorted items.
     *
     * @return array{
     *     counts: array<string, int>,
     *     items: Collection<int, array{knowhow: Knowhow, assessment: array<string, mixed>}>
     * }
     */
    public function audit(string $filter = 'all', ?Carbon $today = null): array
    {
        if (! in_array($filter, self::FILTERS, true)) {
            $filter = 'all';
        }

        $today = $today ?? $this->today();
        $knowhows = Knowhow::query()
            ->with(['source:id,kind,title,url,video_id', 'verifier:id,name'])
            ->where('status', 'active')
            ->orderBy('id')
            ->get();

        $contradicted = $this->contradictedKnowhowIds($knowhows->pluck('id')->all());

        $counts = [
            'total' => $knowhows->count(),
            'verified' => 0,
            'unverified' => 0,
            'fresh' => 0,
            'expiring' => 0,
            'stale' => 0,
            'chat_unverified' => 0,
            'missing_evidence' => 0,
            'contradicted' => 0,
            'low_confidence' => 0,
        ];

        $evaluated = $knowhows->map(function (Knowhow $k) use ($contradicted, $today, &$counts): array {
            $assessment = $this->assess($k, isset($contradicted[$k->id]), $today);

            $counts[$assessment['verified'] ? 'verified' : 'unverified']++;
            $counts[$assessment['freshness']]++;

            foreach ($assessment['issues'] as $issue) {
                if ($issue === 'has_contradiction') {
                    $counts['contradicted']++;
                } elseif (isset($counts[$issue])) {
                    $counts[$issue]++;
                }
            }

            return ['knowhow' => $k, 'assessment' => $assessment];
        });

        $filtered = $evaluated->filter(static function (array $row) use ($filter): bool {
            $a = $row['assessment'];

            return match ($filter) {
                'stale' => $a['freshness'] === 'stale',
                'expiring' => $a['freshness'] === 'expiring',
                'unverified' => ! $a['verified'],
                'verified' => $a['verified'],
                'chat_unverified' => in_array('chat_unverified', $a['issues'], true),
                'missing_evidence' => in_array('missing_evidence', $a['issues'], true),
                'contradicted' => in_array('has_contradiction', $a['issues'], true),
                'low_confidence' => in_array('low_confidence', $a['issues'], true),
                default => true,
            };
        });

        $freshnessPriority = ['stale' => 0, 'expiring' => 1, 'fresh' => 2];

        $sorted = $filtered->sort(static function (array $a, array $b) use ($freshnessPriority): int {
            $fa = $freshnessPriority[$a['assessment']['freshness']] ?? 3;
            $fb = $freshnessPriority[$b['assessment']['freshness']] ?? 3;
            if ($fa !== $fb) {
                return $fa <=> $fb;
            }

            $va = $a['assessment']['verified'] ? 1 : 0;
            $vb = $b['assessment']['verified'] ? 1 : 0;
            if ($va !== $vb) {
                return $va <=> $vb;
            }

            return strcmp($a['assessment']['effective_stale_after'], $b['assessment']['effective_stale_after']);
        })->values();

        return [
            'counts' => $counts,
            'items' => $sorted,
        ];
    }

    /** Count of active know-hows currently past their effective stale_after date (for nav badges). */
    public function staleCount(?Carbon $today = null): int
    {
        $today = $today ?? $this->today();

        return Knowhow::query()
            ->where('status', 'active')
            ->get(['id', 'category', 'verified_at', 'stale_after', 'created_at'])
            ->filter(fn (Knowhow $k): bool => $this->freshness($k, $today) === 'stale')
            ->count();
    }

    /**
     * Format a short Japanese reliability/freshness label for prompts (e.g. AskService).
     */
    public function promptBadge(Knowhow $knowhow, ?bool $hasContradiction = null, ?Carbon $today = null): string
    {
        $a = $this->assess($knowhow, $hasContradiction, $today);
        $tags = [$a['verified'] ? '検証済み' : '未検証'];

        if (in_array('chat_unverified', $a['issues'], true)) {
            $tags[] = 'チャット由来';
        }

        if ($a['freshness'] === 'stale') {
            $tags[] = "鮮度切れ: {$a['effective_stale_after']}";
        } elseif ($a['freshness'] === 'expiring') {
            $tags[] = "期限間近: {$a['effective_stale_after']}";
        } else {
            $tags[] = "鮮度期限: {$a['effective_stale_after']}";
        }

        return implode(' / ', $tags);
    }

    /**
     * @param  list<int>  $knowhowIds
     * @return array<int, true>
     */
    public function contradictedKnowhowIds(array $knowhowIds): array
    {
        if ($knowhowIds === []) {
            return [];
        }

        $edges = GraphEdge::query()
            ->active()
            ->where('relation', 'contradicts')
            ->where('from_type', 'knowhow')
            ->where('to_type', 'knowhow')
            ->where(fn ($q) => $q->whereIn('from_id', $knowhowIds)->orWhereIn('to_id', $knowhowIds))
            ->get(['from_id', 'to_id']);

        $lookup = [];
        foreach ($edges as $edge) {
            $lookup[(int) $edge->from_id] = true;
            $lookup[(int) $edge->to_id] = true;
        }

        return $lookup;
    }

    private function applyVerification(
        Knowhow $knowhow,
        User $user,
        string $reason,
        ?string $staleAfter,
        string $action,
    ): DecisionTrace {
        $this->assertActive($knowhow);
        $reason = $this->assertValidReason($reason);

        $today = $this->today();
        $deadline = $this->parseFutureDeadline($knowhow, $staleAfter, $today);

        return DB::transaction(function () use ($knowhow, $user, $reason, $deadline, $action, $today): DecisionTrace {
            $locked = Knowhow::query()->with('source:id,kind')->whereKey($knowhow->id)->lockForUpdate()->firstOrFail();
            $beforeAssessment = $this->assess($locked, today: $today);
            $previousVerifiedAt = $locked->verified_at?->copy()->utc()->toIso8601String();
            $previousStaleAfter = $beforeAssessment['effective_stale_after'];

            $now = now();
            $locked->update([
                'verified_at' => $now,
                'verified_by' => $user->id,
                'stale_after' => $deadline->format('Y-m-d'),
            ]);

            return $this->recorder->record(
                action: $action,
                actorType: 'human',
                actorId: (string) $user->id,
                subject: $locked,
                rationale: $reason,
                outcome: 'applied',
                inputs: [
                    'previous_verified_at' => $previousVerifiedAt,
                    'previous_stale_after' => $previousStaleAfter,
                    'new_stale_after' => $deadline->format('Y-m-d'),
                    'source_kind' => $locked->source?->kind,
                    'issues_before' => $beforeAssessment['issues'],
                ],
                isPrecedent: false,
            );
        });
    }

    private function parseFutureDeadline(Knowhow $knowhow, ?string $staleAfter, Carbon $today): Carbon
    {
        if ($staleAfter === null || trim($staleAfter) === '') {
            return $this->defaultStaleAfterFor($knowhow, now());
        }

        $trimmed = trim($staleAfter);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed) !== 1) {
            throw new DomainException('鮮度期限（stale_after）は YYYY-MM-DD 形式で指定してください。');
        }

        $tz = (string) config('ctg.display_timezone', 'Asia/Tokyo');
        $parsed = Carbon::createFromFormat('!Y-m-d', $trimmed, $tz);

        if ($parsed === false || $parsed->format('Y-m-d') !== $trimmed) {
            throw new DomainException('鮮度期限（stale_after）に存在しない日付が指定されました。');
        }

        if ($parsed->lessThanOrEqualTo($today)) {
            throw new DomainException('鮮度期限（stale_after）は明日以降の日付を指定してください。');
        }

        return $parsed;
    }

    private function assertActive(Knowhow $knowhow): void
    {
        if ($knowhow->status !== 'active') {
            throw new DomainException("状態が {$knowhow->status} のノウハウは検証・鮮度更新できません。");
        }
    }

    private function assertValidReason(string $reason): string
    {
        $trimmed = trim($reason);
        if (mb_strlen($trimmed) < self::MIN_REASON_CHARS) {
            throw new DomainException('理由は '.self::MIN_REASON_CHARS.' 字以上で入力してください。');
        }

        return $trimmed;
    }

    private function today(): Carbon
    {
        return now((string) config('ctg.display_timezone', 'Asia/Tokyo'))->startOfDay();
    }
}

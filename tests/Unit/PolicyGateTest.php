<?php

namespace Tests\Unit;

use App\Services\ContextGraph\PolicyGate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** contextGraph.md §5: P-002 – P-005, D-0020, D-0028. */
class PolicyGateTest extends TestCase
{
    private function gate(): PolicyGate
    {
        return new PolicyGate(dupReviewThreshold: 0.88, autoLinkConfidence: 0.80);
    }

    /**
     * @return array<string, array{0: string, 1: float, 2: float, 3: bool, 4: string, 5: list<string>}>
     *                                                                                                   relation, confidence, similarity, conflicts with precedent, outcome, policy ids
     */
    public static function cases(): array
    {
        return [
            // P-002: duplicate_of is never applied automatically
            'P-002 duplicate, similar enough → review' => ['duplicate_of', 0.99, 0.88, false, 'needs_review', ['P-002']],
            'P-002 duplicate, not similar enough → skipped' => ['duplicate_of', 0.99, 0.87, false, 'skipped', ['P-002']],
            // P-003: contradicts always goes to a human
            'P-003 contradicts, even at full confidence' => ['contradicts', 1.0, 0.9, false, 'needs_review', ['P-003']],
            // P-004: auto-apply at or above the threshold
            'P-004 supports at threshold → applied' => ['supports', 0.80, 0.8, false, 'applied', ['P-004']],
            'P-004 extends below threshold → review' => ['extends', 0.79, 0.8, false, 'needs_review', ['P-004']],
            'P-004 prerequisite_of high → applied' => ['prerequisite_of', 0.95, 0.5, false, 'applied', ['P-004']],
            // P-005: a disagreeing human precedent wins over everything below it
            'P-005 confident supports that disagrees → review' => ['supports', 0.99, 0.9, true, 'needs_review', ['P-005']],
            'P-005 duplicate below similarity that disagrees → review' => ['duplicate_of', 0.99, 0.5, true, 'needs_review', ['P-005']],
            'P-005 also covers none (D-0028)' => ['none', 0.95, 0.7, true, 'needs_review', ['P-005']],
            // none, proposals, vocabulary for other node types
            'none → skipped' => ['none', 0.95, 0.7, false, 'skipped', []],
            'proposed relation → review' => ['other:alternative_to', 0.9, 0.8, false, 'needs_review', []],
            'D-0020 related_to is not a know-how link → skipped' => ['related_to', 0.99, 0.9, false, 'skipped', []],
            'D-0020 even when a precedent disagrees' => ['mentions', 0.99, 0.9, true, 'skipped', []],
            'accepted vocabulary outside P-004 → review' => ['alternative_to', 0.99, 0.9, false, 'needs_review', []],
        ];
    }

    #[DataProvider('cases')]
    public function test_decide_link(string $relation, float $confidence, float $similarity, bool $conflict, string $outcome, array $policyIds): void
    {
        $decision = $this->gate()->decideLink($relation, $confidence, $similarity, $conflict);

        $this->assertSame($outcome, $decision['outcome']);
        $this->assertSame($policyIds, $decision['policy_ids']);
        $this->assertNotSame('', $decision['reason']);
    }
}

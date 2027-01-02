<?php

namespace Database\Seeders;

use App\Models\RelationType;
use Illuminate\Database\Seeder;

/**
 * Initial relation vocabulary (status = core), contextGraph.md §3.2.
 * Idempotent: re-running updates labels/direction but keeps usage_count.
 */
class RelationTypeSeeder extends Seeder
{
    /** key => [label_ja, directed] */
    public const CORE = [
        'extracted_from' => ['抽出元', true],      // knowhow -> source
        'summarized_as' => ['要約', true],         // source -> summary
        'mentions' => ['言及', true],              // knowhow/source -> concept
        'supports' => ['補強する', true],          // knowhow -> knowhow
        'contradicts' => ['矛盾する', false],      // knowhow <-> knowhow
        'extends' => ['発展させる', true],         // knowhow -> knowhow
        'prerequisite_of' => ['前提となる', true], // knowhow/concept -> knowhow
        'example_of' => ['具体例である', true],    // knowhow -> concept
        'duplicate_of' => ['重複', true],             // knowhow -> knowhow (merge target)
        'related_to' => ['関連', false],              // concept <-> concept
        // D-0049: MarketResearch Phase 1 relations
        'solves_pain' => ['課題を解決する', true],     // knowhow -> knowhow
        'competes_with' => ['競合する', false],       // knowhow <-> knowhow
        'evidences_demand' => ['需要を裏付ける', true], // knowhow -> knowhow
    ];

    public function run(): void
    {
        foreach (self::CORE as $key => [$label, $directed]) {
            RelationType::updateOrCreate(
                ['key' => $key],
                ['label_ja' => $label, 'directed' => $directed, 'status' => 'core'],
            );
        }
    }
}

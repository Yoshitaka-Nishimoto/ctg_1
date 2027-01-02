<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Add MarketResearch Phase 1 relation vocabulary to relation_types (D-0049).
 */
return new class extends Migration
{
    /** @var array<string, array{0: string, 1: bool}> */
    private const RELATIONS = [
        'solves_pain' => ['課題を解決する', true],
        'competes_with' => ['競合する', false],
        'evidences_demand' => ['需要を裏付ける', true],
    ];

    public function up(): void
    {
        $now = now();

        foreach (self::RELATIONS as $key => [$label, $directed]) {
            DB::table('relation_types')->updateOrInsert(
                ['key' => $key],
                [
                    'label_ja' => $label,
                    'directed' => $directed,
                    'status' => 'core',
                    'updated_at' => $now,
                    'created_at' => $now,
                ],
            );
        }
    }

    public function down(): void
    {
        DB::table('relation_types')
            ->whereIn('key', array_keys(self::RELATIONS))
            ->where('usage_count', 0)
            ->delete();
    }
};

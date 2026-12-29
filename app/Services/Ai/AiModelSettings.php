<?php

namespace App\Services\Ai;

use App\Models\AiSetting;
use App\Models\User;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Throwable;

/**
 * Resolves and persists runtime text-model selections (D-0044).
 *
 * Falls back to config('ctg.summary_model') / config('ctg.fast_model') when
 * nothing is saved in ai_settings (or before migrations have run).
 */
class AiModelSettings
{
    public const KEY_SUMMARY_MODEL = 'summary_model';

    public const KEY_FAST_MODEL = 'fast_model';

    /** @return array<string, string> model id => display label */
    public function availableTextModels(): array
    {
        $models = (array) config('ai_usage.text_models', []);

        foreach ([(string) config('ctg.summary_model'), (string) config('ctg.fast_model')] as $configured) {
            if ($configured !== '' && ! array_key_exists($configured, $models)) {
                $models[$configured] = $configured;
            }
        }

        return $models;
    }

    public function summaryModel(): string
    {
        return $this->getSetting(self::KEY_SUMMARY_MODEL) ?: (string) config('ctg.summary_model');
    }

    public function fastModel(): string
    {
        return $this->getSetting(self::KEY_FAST_MODEL) ?: (string) config('ctg.fast_model');
    }

    public function save(string $summaryModel, string $fastModel, ?User $user = null): void
    {
        $available = $this->availableTextModels();

        if (! array_key_exists($summaryModel, $available)) {
            throw new InvalidArgumentException("選択できないモデルです: {$summaryModel}");
        }

        if (! array_key_exists($fastModel, $available)) {
            throw new InvalidArgumentException("選択できないモデルです: {$fastModel}");
        }

        foreach ([self::KEY_SUMMARY_MODEL => $summaryModel, self::KEY_FAST_MODEL => $fastModel] as $key => $value) {
            AiSetting::query()->updateOrCreate(
                ['key' => $key],
                ['value' => $value, 'updated_by' => $user?->id],
            );
        }
    }

    public function resetToDefaults(?User $user = null): void
    {
        AiSetting::query()->whereIn('key', [self::KEY_SUMMARY_MODEL, self::KEY_FAST_MODEL])->delete();
    }

    private function getSetting(string $key): ?string
    {
        try {
            if (! Schema::hasTable('ai_settings')) {
                return null;
            }

            $value = AiSetting::query()->where('key', $key)->value('value');

            return is_string($value) && trim($value) !== '' ? trim($value) : null;
        } catch (Throwable) {
            return null;
        }
    }
}

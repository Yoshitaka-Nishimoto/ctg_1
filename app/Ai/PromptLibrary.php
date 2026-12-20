<?php

namespace App\Ai;

use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * Loads prompt templates from resources/prompts/{name}.md.
 * The version recorded on traces is config('ctg.prompt_version'); bump it whenever a
 * prompt or policy changes (contextGraph.md §5).
 */
class PromptLibrary
{
    /** @param  array<string, string|int|float>  $vars  replaces {{key}} */
    public static function get(string $name, array $vars = []): string
    {
        $path = resource_path("prompts/{$name}.md");

        if (! File::exists($path)) {
            throw new RuntimeException("Prompt [{$name}] not found at {$path}.");
        }

        $text = File::get($path);

        foreach ($vars + self::defaults() as $key => $value) {
            $text = str_replace('{{'.$key.'}}', (string) $value, $text);
        }

        return $text;
    }

    public static function version(): string
    {
        return (string) config('ctg.prompt_version');
    }

    /** @return array<string, string|int|float> */
    private static function defaults(): array
    {
        return [
            'quote_max_chars' => (int) config('ctg.quote_max_chars'),
            'auto_link_confidence' => (float) config('ctg.auto_link_confidence'),
            'dup_review_threshold' => (float) config('ctg.dup_review_threshold'),
        ];
    }
}

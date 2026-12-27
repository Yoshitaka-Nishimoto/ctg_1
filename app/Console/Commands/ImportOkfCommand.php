<?php

namespace App\Console\Commands;

use App\Services\Okf\OkfImporter;
use DomainException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Import validated OKF v0.3 know-how files into PostgreSQL with diff preview and DecisionTrace logging (D-0039).
 */
#[Signature('ctg:import-okf
    {path : OKF file or directory path}
    {--dry-run : Preview diffs without writing to the database}
    {--actor=human : Actor type (human or agent)}
    {--actor-id= : Actor identifier (e.g. user ID, claude-code, codex)}
    {--reason= : Change reason (required unless --dry-run; at least 10 characters)}
    {--allow-create : Allow creating new know-hows when id / x-ctg-id is omitted}
    {--force : Override updated_at optimistic concurrency conflicts}')]
#[Description('Validate and import OKF v0.3 files into PostgreSQL')]
class ImportOkfCommand extends Command
{
    public function handle(OkfImporter $importer): int
    {
        $path = (string) $this->argument('path');
        $dryRun = (bool) $this->option('dry-run');
        $actorType = (string) $this->option('actor');
        $actorId = $this->option('actor-id') !== null ? (string) $this->option('actor-id') : null;
        $reason = (string) ($this->option('reason') ?? '');
        $allowCreate = (bool) $this->option('allow-create');
        $force = (bool) $this->option('force');

        if (! in_array($actorType, OkfImporter::ALLOWED_ACTORS, true)) {
            $this->error('actor は human または agent を指定してください。');

            return self::FAILURE;
        }

        if (! $dryRun && mb_strlen(trim($reason)) < OkfImporter::MIN_REASON_CHARS) {
            $this->error('--reason は '.OkfImporter::MIN_REASON_CHARS.' 字以上で指定してください（差分確認だけなら --dry-run を使用）。');

            return self::FAILURE;
        }

        try {
            $files = $importer->discoverFiles($path);
        } catch (DomainException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($files === []) {
            $this->warn("No .okf.md files found under {$path}.");

            return self::SUCCESS;
        }

        $applied = 0;
        $previewed = 0;
        $unchanged = 0;
        $readonly = 0;
        $invalid = 0;

        foreach ($files as $file) {
            try {
                $result = $dryRun
                    ? $importer->inspectFile($file, $actorType, $allowCreate, $force)
                    : $importer->importFile($file, $reason, $actorType, $actorId, $allowCreate, $force);
            } catch (DomainException $e) {
                $invalid++;
                $this->error("[NG] {$file}: {$e->getMessage()}");

                continue;
            }

            if (! $result->isValid()) {
                $invalid++;
                $this->error("[NG] {$file}");
                foreach ($result->allErrors() as $error) {
                    $this->error("  - {$error}");
                }

                continue;
            }

            if ($result->status === 'readonly') {
                $readonly++;
                $this->line("[SKIP] {$file} — source (read-only)");
            } elseif ($result->status === 'unchanged') {
                $unchanged++;
                $this->line("[SAME] {$file} — no changes");
            } elseif ($result->status === 'preview') {
                $previewed++;
                $diff = $result->diff;
                $fields = $diff ? implode(', ', array_keys($diff->fieldChanges)) : '';
                $this->info(sprintf(
                    '[DRY-RUN] %s — %s%s%s',
                    $file,
                    $diff?->action ?? 'update',
                    $fields !== '' ? " (fields: {$fields})" : '',
                    $diff?->needsReembed ? ' [re-embed]' : '',
                ));
            } else {
                $applied++;
                $this->info(sprintf(
                    '[OK] %s — knowhow #%d (%s%s)',
                    $file,
                    $result->knowhow?->id ?? 0,
                    $result->diff?->action ?? 'applied',
                    $result->reembedded ? ', re-embedded' : '',
                ));
            }

            foreach ($result->allWarnings() as $warning) {
                $this->warn("  ! {$warning}");
            }
        }

        $this->info($dryRun
            ? sprintf('Dry-run complete: %d with changes, %d unchanged, %d read-only, %d invalid.', $previewed, $unchanged, $readonly, $invalid)
            : sprintf('Import complete: %d applied, %d unchanged, %d read-only, %d invalid.', $applied, $unchanged, $readonly, $invalid));

        return $invalid === 0 ? self::SUCCESS : self::FAILURE;
    }
}

<?php

namespace App\Console\Commands;

use App\Services\Okf\OkfImporter;
use DomainException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Validate OKF v0.3 files against schema, DB references, and ctg_1 policies without writing to DB (D-0039).
 */
#[Signature('ctg:validate-okf
    {path : OKF file or directory path}
    {--allow-create : Allow documents without an existing ID as new know-hows}
    {--force : Ignore updated_at optimistic concurrency conflicts}')]
#[Description('Validate OKF v0.3 files without modifying the database')]
class ValidateOkfCommand extends Command
{
    public function handle(OkfImporter $importer): int
    {
        $path = (string) $this->argument('path');
        $allowCreate = (bool) $this->option('allow-create');
        $force = (bool) $this->option('force');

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

        $validCount = 0;
        $invalidCount = 0;

        foreach ($files as $file) {
            $result = $importer->inspectFile($file, 'human', $allowCreate, $force);

            if ($result->isValid()) {
                $validCount++;
                $summary = match ($result->status) {
                    'readonly' => 'OK (source / read-only)',
                    'unchanged' => 'OK (no changes)',
                    default => sprintf('OK (%s)', $result->diff?->action ?? 'valid'),
                };
                $this->line("[OK] {$file} — {$summary}");
            } else {
                $invalidCount++;
                $this->error("[NG] {$file}");
                foreach ($result->allErrors() as $error) {
                    $this->error("  - {$error}");
                }
            }

            foreach ($result->allWarnings() as $warning) {
                $this->warn("  ! {$warning}");
            }
        }

        $this->info(sprintf('Validated %d file(s): %d valid, %d invalid.', count($files), $validCount, $invalidCount));

        return $invalidCount === 0 ? self::SUCCESS : self::FAILURE;
    }
}

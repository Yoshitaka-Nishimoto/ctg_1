<?php

namespace App\Services\Okf;

use App\Models\DecisionTrace;
use App\Models\Knowhow;

/**
 * Outcome of inspecting or importing a single OKF document (D-0039).
 */
class OkfImportResult
{
    /**
     * @param  'applied'|'unchanged'|'preview'|'readonly'|'invalid'  $status
     * @param  list<string>  $warnings
     * @param  list<string>  $errors
     * @param  list<DecisionTrace>  $traces
     */
    public function __construct(
        public readonly string $status,
        public readonly ?string $path,
        public readonly ?OkfDocument $document,
        public readonly OkfValidationResult $validation,
        public readonly ?OkfDiff $diff = null,
        public readonly ?Knowhow $knowhow = null,
        public readonly array $traces = [],
        public readonly bool $reembedded = false,
        public readonly array $warnings = [],
        public readonly array $errors = [],
    ) {}

    public function isValid(): bool
    {
        return $this->errors === [] && $this->validation->isValid();
    }

    public function isApplied(): bool
    {
        return $this->status === 'applied';
    }

    /** @return list<string> */
    public function allErrors(): array
    {
        return array_values(array_unique([...$this->validation->errors, ...$this->errors]));
    }

    /** @return list<string> */
    public function allWarnings(): array
    {
        return array_values(array_unique([...$this->validation->warnings, ...$this->warnings]));
    }
}

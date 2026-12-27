<?php

namespace App\Services\Okf;

/**
 * Validation result for an OKF v0.3 document (D-0039).
 */
class OkfValidationResult
{
    /**
     * @param  list<string>  $errors
     * @param  list<string>  $warnings
     */
    public function __construct(
        public readonly array $errors = [],
        public readonly array $warnings = [],
        public readonly bool $hasConflict = false,
    ) {}

    public function isValid(): bool
    {
        return $this->errors === [];
    }

    public function hasWarnings(): bool
    {
        return $this->warnings !== [];
    }
}

<?php

namespace App\Exceptions;

use App\Models\DecisionTrace;
use LogicException;

/**
 * Thrown when code tries to update or delete a decision trace (append-only, D-0002).
 */
class ImmutableDecisionTraceException extends LogicException
{
    public static function forUpdate(DecisionTrace $trace): self
    {
        return new self("Decision trace #{$trace->getKey()} is append-only and cannot be updated. Record a new trace with parent_trace_id instead.");
    }

    public static function forDelete(DecisionTrace $trace): self
    {
        return new self("Decision trace #{$trace->getKey()} is append-only and cannot be deleted.");
    }
}

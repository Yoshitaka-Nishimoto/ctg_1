<?php

namespace App\Services\Web;

use RuntimeException;

/**
 * A page could not be turned into text. The message is shown to the user.
 */
class WebPageException extends RuntimeException
{
    /**
     * @param  bool  $needsPaste  the page exists but the server cannot read it (login, JavaScript): a human can paste the text
     * @param  bool  $temporary  worth retrying (connection error, 429, 5xx)
     */
    public function __construct(string $message, public readonly bool $needsPaste = false, public readonly bool $temporary = false)
    {
        parent::__construct($message);
    }
}

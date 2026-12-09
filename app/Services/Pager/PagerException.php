<?php

namespace App\Services\Pager;

use RuntimeException;

class PagerException extends RuntimeException
{
    /** @param  bool  $refused  ntfy answered no, so asking again soon won't help. */
    public function __construct(string $message, public readonly bool $refused = false)
    {
        parent::__construct($message);
    }
}

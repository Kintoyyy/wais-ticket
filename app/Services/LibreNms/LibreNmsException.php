<?php

namespace App\Services\LibreNms;

use RuntimeException;

class LibreNmsException extends RuntimeException
{
    public function __construct(string $message, public readonly ?int $status = null)
    {
        parent::__construct($message);
    }
}

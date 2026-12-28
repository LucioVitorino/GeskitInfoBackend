<?php

namespace App\Exceptions;

use RuntimeException;

class IdempotencyKeyConflictException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct(
            'Esta chave de idempotência já foi utilizada com dados diferentes.'
        );
    }
}
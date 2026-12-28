<?php

namespace App\Exceptions;

use RuntimeException;

class EmailAlreadyRegisteredException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct(
            'Este endereço de e-mail já está registado.'
        );
    }
}
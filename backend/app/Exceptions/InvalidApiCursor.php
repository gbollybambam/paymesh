<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

class InvalidApiCursor extends RuntimeException
{
    public function __construct(public readonly string $param)
    {
        parent::__construct('The pagination cursor is invalid.');
    }
}

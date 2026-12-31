<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

class MerchantOperationConflict extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly ?string $param = null,
    ) {
        parent::__construct($message);
    }
}

<?php

declare(strict_types=1);

namespace App\Exceptions;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class TenantAccessNotFound extends NotFoundHttpException
{
    public function __construct(
        public readonly string $targetMerchantPublicId,
        public readonly string $action,
    ) {
        parent::__construct();
    }
}

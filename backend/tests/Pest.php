<?php

declare(strict_types=1);

use Tests\TestCase;

uses(TestCase::class)->in('Feature');

function expectApiRequestId(?string $requestId): void
{
    expect($requestId)->toMatch('/^req_[A-Za-z0-9]{32}$/');
}

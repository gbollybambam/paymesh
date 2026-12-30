<?php

declare(strict_types=1);

namespace App\Enums;

enum MerchantRole: string
{
    case Owner = 'owner';
    case Admin = 'admin';
    case Developer = 'developer';
    case Viewer = 'viewer';
}

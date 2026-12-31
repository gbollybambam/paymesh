<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use Illuminate\Support\Facades\DB;
use RuntimeException;

class BackfillMerchantOwners
{
    public function copyOwners(): void
    {
        DB::statement(
            "INSERT INTO merchant_user (merchant_id, user_id, role, created_at, updated_at)
             SELECT id, user_id, 'owner', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
             FROM merchants
             WHERE user_id IS NOT NULL
             ON CONFLICT (merchant_id, user_id) DO NOTHING",
        );
    }

    public function assertEveryMerchantHasOwner(): void
    {
        $merchantsWithoutOwner = DB::table('merchants')
            ->leftJoin('merchant_user', function ($join): void {
                $join->on('merchant_user.merchant_id', '=', 'merchants.id')
                    ->where('merchant_user.role', '=', 'owner');
            })
            ->whereNull('merchant_user.user_id')
            ->count();

        if ($merchantsWithoutOwner > 0) {
            throw new RuntimeException('Cannot migrate merchants without an owner.');
        }
    }
}

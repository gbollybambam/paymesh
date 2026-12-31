<?php

declare(strict_types=1);

use App\Services\Dashboard\BackfillMerchantOwners;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('merchant_user', function (Blueprint $table): void {
            $table->foreignId('merchant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('role');
            $table->timestamps();
            $table->unique(['merchant_id', 'user_id']);
        });

        DB::statement(
            "ALTER TABLE merchant_user
             ADD CONSTRAINT merchant_user_role_check
             CHECK (role IN ('owner', 'admin', 'developer', 'viewer'))",
        );

        Schema::create('merchant_invitations', function (Blueprint $table): void {
            $table->id();
            $table->string('public_id')->unique();
            $table->foreignId('merchant_id')->constrained()->cascadeOnDelete();
            $table->string('email');
            $table->string('role');
            $table->string('token_hash')->nullable()->unique();
            $table->foreignId('invited_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('expires_at');
            $table->timestamp('accepted_at')->nullable();
            $table->timestamps();
            $table->index(['merchant_id', 'email']);
        });

        DB::statement(
            "ALTER TABLE merchant_invitations
             ADD CONSTRAINT merchant_invitations_role_check
             CHECK (role IN ('admin', 'developer', 'viewer'))",
        );
        DB::statement(
            'CREATE UNIQUE INDEX merchant_invitations_pending_email_unique
             ON merchant_invitations (merchant_id, email)
             WHERE accepted_at IS NULL',
        );
        $backfill = new BackfillMerchantOwners;
        $backfill->copyOwners();
        $backfill->assertEveryMerchantHasOwner();

        Schema::table('merchants', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('user_id');
        });
    }

    public function down(): void
    {
        Schema::table('merchants', function (Blueprint $table): void {
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
        });

        DB::statement(
            "UPDATE merchants
             SET user_id = (
                 SELECT user_id
                 FROM merchant_user
                 WHERE merchant_user.merchant_id = merchants.id
                   AND merchant_user.role = 'owner'
                 ORDER BY user_id
                 LIMIT 1
             )",
        );
        DB::statement('ALTER TABLE merchants ALTER COLUMN user_id SET NOT NULL');

        Schema::dropIfExists('merchant_invitations');
        Schema::dropIfExists('merchant_user');
    }
};

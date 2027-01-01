<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('api_keys', function (Blueprint $table): void {
            $table->id();
            $table->string('public_id')->unique();
            $table->foreignId('merchant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->text('name');
            $table->string('key_type');
            $table->boolean('livemode');
            $table->string('lookup_prefix');
            $table->string('last_four', 4);
            $table->char('secret_hash', 64);
            $table->string('pepper_version');
            $table->jsonb('scopes');
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->index(['lookup_prefix', 'last_four'], 'api_keys_credential_lookup_index');
            $table->index(
                ['merchant_id', 'livemode', 'created_at', 'id'],
                'api_keys_merchant_mode_cursor_index',
            );
        });

        DB::statement(
            "ALTER TABLE api_keys
             ADD CONSTRAINT api_keys_key_type_check
             CHECK (key_type IN ('secret', 'restricted'))",
        );

        Schema::create('api_idempotency_records', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('merchant_id')->constrained()->cascadeOnDelete();
            $table->boolean('livemode');
            $table->string('method', 8);
            $table->string('path');
            $table->char('key_digest', 64);
            $table->char('payload_hash', 64);
            $table->string('status');
            $table->uuid('claim_token')->nullable();
            $table->timestamp('lease_expires_at')->nullable();
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->text('response_body')->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();
            $table->unique(
                ['merchant_id', 'livemode', 'method', 'path', 'key_digest'],
                'api_idempotency_scope_unique',
            );
            $table->index('expires_at', 'api_idempotency_expiry_index');
        });

        DB::statement(
            "ALTER TABLE api_idempotency_records
             ADD CONSTRAINT api_idempotency_status_check
             CHECK (status IN ('in_progress', 'completed'))",
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('api_idempotency_records');
        Schema::dropIfExists('api_keys');
    }
};

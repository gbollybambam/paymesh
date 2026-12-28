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
        Schema::create('email_outbox', function (Blueprint $table): void {
            $table->id();
            $table->string('idempotency_key')->unique();
            $table->string('job_type');
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->jsonb('payload');
            $table->integer('attempts')->default(0);
            $table->timestamp('locked_until')->nullable();
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
        });

        DB::statement(
            'CREATE INDEX email_outbox_pending_claim_idx
             ON email_outbox (locked_until, id)
             WHERE dispatched_at IS NULL AND failed_at IS NULL AND sent_at IS NULL',
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('email_outbox');
    }
};

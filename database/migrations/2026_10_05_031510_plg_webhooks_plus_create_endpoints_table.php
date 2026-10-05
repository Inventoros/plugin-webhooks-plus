<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Webhooks+ options for one core webhook (an "endpoint"): timeout and retry
 * overrides, signature v2, encrypted custom headers, and the auto-disable
 * circuit breaker. Keyed by the core webhook id; the core webhooks table is
 * never altered.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plg_webhooks_plus_endpoints', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('webhook_id')->constrained('webhooks')->cascadeOnDelete();
            $table->unsignedSmallInteger('timeout_seconds')->nullable();
            $table->unsignedSmallInteger('max_attempts')->nullable();
            $table->json('backoff')->nullable();
            $table->boolean('signature_v2')->default(false);
            $table->text('headers')->nullable();
            $table->unsignedInteger('auto_disable_after')->nullable();
            $table->unsignedInteger('consecutive_failures')->default(0);
            $table->timestamp('auto_disabled_at')->nullable();
            $table->string('disabled_reason', 255)->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->timestamp('last_failure_at')->nullable();
            $table->timestamps();

            $table->unique('webhook_id', 'plg_whp_endpoints_webhook_unique');
            $table->index('organization_id', 'plg_whp_endpoints_org_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plg_webhooks_plus_endpoints');
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per delivery attempt (from core's webhook_delivery_attempted
 * hook): outcome, HTTP status and latency, for the delivery dashboard.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plg_webhooks_plus_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('webhook_id')->constrained('webhooks')->cascadeOnDelete();
            $table->foreignId('delivery_id')->constrained('webhook_deliveries')->cascadeOnDelete();
            $table->unsignedSmallInteger('attempt');
            $table->boolean('successful');
            $table->unsignedSmallInteger('status_code')->nullable();
            $table->unsignedInteger('duration_ms');
            $table->string('error', 1000)->nullable();
            $table->timestamp('created_at');

            $table->index(['webhook_id', 'created_at'], 'plg_whp_attempts_webhook_time_idx');
            $table->index('delivery_id', 'plg_whp_attempts_delivery_idx');
            $table->index(['organization_id', 'created_at'], 'plg_whp_attempts_org_time_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plg_webhooks_plus_attempts');
    }
};

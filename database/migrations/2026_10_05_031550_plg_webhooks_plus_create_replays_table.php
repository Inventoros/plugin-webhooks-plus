<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Deliveries Webhooks+ created itself: replays of a past delivery (single
 * or bulk) and test fires with sample payloads. The new delivery is an
 * ordinary core webhook_deliveries row sent by core's delivery job.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plg_webhooks_plus_replays', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('webhook_id')->constrained('webhooks')->cascadeOnDelete();
            $table->foreignId('delivery_id')->constrained('webhook_deliveries')->cascadeOnDelete();
            $table->foreignId('original_delivery_id')->nullable()->constrained('webhook_deliveries')->nullOnDelete();
            $table->string('kind', 10);
            $table->string('batch', 36)->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at');

            $table->unique('delivery_id', 'plg_whp_replays_delivery_unique');
            $table->index('original_delivery_id', 'plg_whp_replays_original_idx');
            $table->index(['webhook_id', 'created_at'], 'plg_whp_replays_webhook_time_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plg_webhooks_plus_replays');
    }
};

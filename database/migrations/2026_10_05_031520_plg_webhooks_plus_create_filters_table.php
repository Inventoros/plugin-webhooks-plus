<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Delivery filters: for one endpoint and one event (or every event, "*"),
 * a list of conditions on payload fields that must all (or any) hold for
 * the event to be sent to that endpoint.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plg_webhooks_plus_filters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('webhook_id')->constrained('webhooks')->cascadeOnDelete();
            $table->string('event', 150)->default('*');
            $table->string('match', 3)->default('all');
            $table->json('conditions');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['webhook_id', 'is_active'], 'plg_whp_filters_webhook_idx');
            $table->index('organization_id', 'plg_whp_filters_org_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plg_webhooks_plus_filters');
    }
};

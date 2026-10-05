<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Payload templates: for one endpoint and one event (or every event, "*"),
 * either a list of fields to keep or a JSON mapping with {{ path }}
 * placeholders. Rendered with a data-only renderer: no code runs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plg_webhooks_plus_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('webhook_id')->constrained('webhooks')->cascadeOnDelete();
            $table->string('event', 150)->default('*');
            $table->string('mode', 10)->default('fields');
            // Text, not json: MySQL's JSON type reorders object keys, and a
            // template's key order is the order receivers see.
            $table->longText('definition');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['webhook_id', 'event'], 'plg_whp_templates_webhook_event_unique');
            $table->index('organization_id', 'plg_whp_templates_org_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plg_webhooks_plus_templates');
    }
};

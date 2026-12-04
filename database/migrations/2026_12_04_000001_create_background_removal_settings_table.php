<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One settings row for background removal.
 *
 * The row is created on first use by BackgroundRemovalSetting::current(), so a
 * fresh install starts with PHP-only removal and no provider key.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('background_removal_settings', function (Blueprint $table) {
            $table->id();
            $table->boolean('enabled')->default(true);
            $table->boolean('auto_apply')->default(false);
            $table->unsignedTinyInteger('php_threshold')->default(60);
            $table->string('provider', 24)->default('none');
            $table->text('provider_key')->nullable();
            $table->string('provider_endpoint')->nullable();
            $table->string('provider_header', 48)->default('x-api-key');
            $table->boolean('keep_original')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('background_removal_settings');
    }
};

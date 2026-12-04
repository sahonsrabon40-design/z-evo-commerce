<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One settings row for the shop-wide watermark.
 *
 * The row is created on first use by WatermarkSetting::current(), so a fresh
 * install still has sensible defaults without a seeder.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('watermark_settings', function (Blueprint $table) {
            $table->id();
            $table->boolean('use_text')->default(true);
            $table->boolean('use_image')->default(false);
            $table->string('text')->nullable();
            $table->string('image_path')->nullable();
            $table->string('position', 24)->default('bottom-right');
            $table->unsignedTinyInteger('size_percent')->default(20);
            $table->unsignedTinyInteger('opacity')->default(60);
            $table->unsignedSmallInteger('offset_x')->default(12);
            $table->unsignedSmallInteger('offset_y')->default(12);
            $table->string('scaling_mode', 24)->default('fit_width');
            $table->unsignedTinyInteger('jpeg_quality')->default(85);
            $table->boolean('backup_original')->default(true);
            $table->boolean('default_apply')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('watermark_settings');
    }
};

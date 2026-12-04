<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Watermark type is stored as one column, never two flags fighting each other,
 * and the watermark image is a media-library row referenced by id.
 *
 * Media rows also carry the WordPress attachment fields so the details panel
 * has real columns to read and write instead of guessing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('watermark_settings', function (Blueprint $table) {
            $table->string('type', 10)->default('text')->after('id');
            $table->unsignedBigInteger('watermark_media_id')->nullable()->after('image_path');
            $table->boolean('auto_apply')->default(false)->after('default_apply');
            $table->json('apply_types')->nullable()->after('auto_apply');
        });

        Schema::table('media_items', function (Blueprint $table) {
            $table->string('title')->nullable()->after('original_name');
            $table->string('alt_text')->nullable()->after('title');
            $table->string('caption')->nullable()->after('alt_text');
            $table->text('description')->nullable()->after('caption');
            $table->string('source', 120)->nullable()->after('uploaded_by')->index();
        });
    }

    public function down(): void
    {
        Schema::table('watermark_settings', function (Blueprint $table) {
            $table->dropColumn(['type', 'watermark_media_id', 'auto_apply', 'apply_types']);
        });

        Schema::table('media_items', function (Blueprint $table) {
            $table->dropColumn(['title', 'alt_text', 'caption', 'description', 'source']);
        });
    }
};

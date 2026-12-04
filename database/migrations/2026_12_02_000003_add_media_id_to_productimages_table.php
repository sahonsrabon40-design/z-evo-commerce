<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Link a gallery row back to its library entry.
 *
 * The existing `image` path column stays authoritative for rendering, so no
 * frontend view or legacy row has to change. `media_id` is metadata only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('productimages', function (Blueprint $table) {
            $table->unsignedBigInteger('media_id')->nullable()->after('image')->index();
        });
    }

    public function down(): void
    {
        Schema::table('productimages', function (Blueprint $table) {
            $table->dropColumn('media_id');
        });
    }
};

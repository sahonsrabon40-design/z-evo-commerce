<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Records which library images went through background removal and by which
 * route, so the admin screen can show the result and the original stays
 * traceable through media_items.original_path.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media_items', function (Blueprint $table) {
            if (! Schema::hasColumn('media_items', 'bg_removed')) {
                $table->boolean('bg_removed')->default(false)->after('watermarked');
            }
            if (! Schema::hasColumn('media_items', 'bg_removed_percent')) {
                $table->decimal('bg_removed_percent', 5, 2)->nullable()->after('bg_removed');
            }
            if (! Schema::hasColumn('media_items', 'bg_route')) {
                $table->string('bg_route', 16)->nullable()->after('bg_removed_percent');
            }
        });
    }

    public function down(): void
    {
        Schema::table('media_items', function (Blueprint $table) {
            foreach (['bg_route', 'bg_removed_percent', 'bg_removed'] as $column) {
                if (Schema::hasColumn('media_items', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};

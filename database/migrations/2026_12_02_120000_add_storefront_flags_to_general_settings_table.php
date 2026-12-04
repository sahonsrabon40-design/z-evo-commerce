<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Storefront flags the admin can now toggle:
 *  - cod_enabled: Cash On Delivery is offered at checkout (default on).
 *  - review_auto_approve: new reviews publish without moderation.
 *  - review_require_delivered: only delivered orders may be reviewed.
 *  - review_show_rating_summary: product page shows the rating summary.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('general_settings', function (Blueprint $table) {
            $table->boolean('cod_enabled')->default(true)->after('status');
            $table->boolean('review_auto_approve')->default(false)->after('cod_enabled');
            $table->boolean('review_require_delivered')->default(true)->after('review_auto_approve');
            $table->boolean('review_show_rating_summary')->default(true)->after('review_require_delivered');
        });
    }

    public function down(): void
    {
        Schema::table('general_settings', function (Blueprint $table) {
            $table->dropColumn([
                'cod_enabled',
                'review_auto_approve',
                'review_require_delivered',
                'review_show_rating_summary',
            ]);
        });
    }
};

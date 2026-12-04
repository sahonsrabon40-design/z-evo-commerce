<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Child categories now carry an image, the same as category and subcategory.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('childcategories', function (Blueprint $table) {
            $table->string('image')->nullable()->after('slug');
        });
    }

    public function down(): void
    {
        Schema::table('childcategories', function (Blueprint $table) {
            $table->dropColumn('image');
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Media rows can belong to a category.
 *
 * The library is global, but a product picker should show the images that
 * belong to the product's category first and fall back to uncategorised rows.
 * Existing product media is backfilled from productimages -> products, so the
 * filter works on the current library immediately, without a manual retag.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media_items', function (Blueprint $table) {
            $table->unsignedBigInteger('category_id')->nullable()->after('original_name')->index();
        });

        if (Schema::hasTable('productimages') && Schema::hasTable('products')) {
            // Existing gallery rows do not always carry media_id, so the path
            // is the reliable link. Only paths owned by a single category are
            // tagged: a shared placeholder (for example the default product
            // image used by many categories) stays uncategorised and visible
            // in every picker.
            $owners = DB::table('productimages')
                ->join('products', 'products.id', '=', 'productimages.product_id')
                ->whereNotNull('products.category_id')
                ->select('productimages.image as path', DB::raw('MIN(products.category_id) as category_id'))
                ->groupBy('productimages.image')
                ->havingRaw('COUNT(DISTINCT products.category_id) = 1')
                ->get();

            foreach ($owners as $owner) {
                if (! $owner->path) {
                    continue;
                }

                DB::table('media_items')
                    ->where('path', $owner->path)
                    ->whereNull('category_id')
                    ->update(['category_id' => $owner->category_id]);
            }

            // Rows that already point at a library id keep that explicit link.
            DB::table('productimages')
                ->join('products', 'products.id', '=', 'productimages.product_id')
                ->whereNotNull('productimages.media_id')
                ->whereNotNull('products.category_id')
                ->select('productimages.media_id', 'products.category_id')
                ->orderBy('productimages.id')
                ->chunk(200, function ($rows): void {
                    foreach ($rows as $row) {
                        DB::table('media_items')
                            ->where('id', $row->media_id)
                            ->whereNull('category_id')
                            ->update(['category_id' => $row->category_id]);
                    }
                });
        }
    }

    public function down(): void
    {
        Schema::table('media_items', function (Blueprint $table) {
            $table->dropColumn('category_id');
        });
    }
};

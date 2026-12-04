<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Deterministic Dhaka delivery keys.
 *
 * The policy rows used to be locked by their Bangla name. The name is now a
 * label an admin may rename; `zone_key` (inside_dhaka / outside_dhaka) is the
 * stable identity the code resolves against.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipping_charges', function (Blueprint $table) {
            $table->string('zone_key', 32)->nullable()->after('name')->index();
        });

        $rows = DB::table('shipping_charges')->select('id', 'name')->orderBy('id')->get();

        foreach ($rows as $row) {
            $name = (string) $row->name;
            $normalized = mb_strtolower(trim(str_replace(['।', '.'], '', $name)));

            $key = null;
            if (str_contains($normalized, 'ভিতরে') || str_contains($normalized, 'inside')) {
                $key = 'inside_dhaka';
            } elseif (str_contains($normalized, 'বাহিরে') || str_contains($normalized, 'বাইরে') || str_contains($normalized, 'outside')) {
                $key = 'outside_dhaka';
            }

            if ($key !== null) {
                DB::table('shipping_charges')->where('id', $row->id)->update(['zone_key' => $key]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('shipping_charges', function (Blueprint $table) {
            $table->dropColumn('zone_key');
        });
    }
};

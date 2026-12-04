<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Two SMS providers, one table (work/Evo Docs/SMS-SERVICE-TWO-PROVIDERS.md 3.1).
 *
 * `provider` says which payload shape a gateway row speaks:
 *
 *   bulksmsbd      -> api_key, senderid, number, message
 *   smsbangladesh  -> api_key, contacts, type=text, senderid, msg
 *
 * `priority` is the fallback order: the smallest value is tried first, and the
 * next row is tried when a send is refused. Existing rows default to
 * `smsbangladesh`, which is the payload shape every send used before this
 * column existed, so nothing changes for an install that never opens the new
 * form.
 *
 * The `serderid` column keeps its misspelling on purpose: renaming it would
 * break existing rows and every query that already reads it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sms_gateways')) {
            return;
        }

        Schema::table('sms_gateways', function (Blueprint $table) {
            if (! Schema::hasColumn('sms_gateways', 'provider')) {
                $table->string('provider', 30)->default('smsbangladesh')->after('url');
            }

            if (! Schema::hasColumn('sms_gateways', 'priority')) {
                $table->unsignedSmallInteger('priority')->default(1)->after('provider');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('sms_gateways')) {
            return;
        }

        Schema::table('sms_gateways', function (Blueprint $table) {
            $columns = array_values(array_filter(
                ['provider', 'priority'],
                fn (string $column) => Schema::hasColumn('sms_gateways', $column)
            ));

            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};

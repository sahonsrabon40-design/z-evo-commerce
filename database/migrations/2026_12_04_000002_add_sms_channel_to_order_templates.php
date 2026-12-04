<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Put SMS on the order templates (work/Evo Docs/SMS-SERVICE-TWO-PROVIDERS.md 3.4).
 *
 * Two independent changes:
 *
 *  1. `order.placed` gains the `sms` channel so the customer gets a text when
 *     the client-side order path fires OrderPlaced. The wording is whatever the
 *     admin has in the body; this migration only switches the channel on.
 *
 *  2. `order.confirmed` is inserted when missing, channels `sms`, with the
 *     wording from the doc. It is a template for the day the order-status path
 *     dispatches it; seeding it early lets the admin edit the text now.
 *
 * `admin.order.placed` deliberately does NOT get `sms`. The dispatcher resolves
 * the SMS recipient from the `customer_phone` variable, and the users table has
 * no phone column - an SMS channel on the admin copy would text the customer a
 * copy of the internal note instead of reaching an admin. It gets `mail`
 * instead, which is what the doc's "database, mail" half means and what the
 * users table can actually receive.
 *
 * Existing rows are only touched where the channel is missing; an admin who
 * unticked SMS afterwards keeps their choice on the next deploy because this
 * migration runs once.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('notification_templates')
            || ! Schema::hasColumn('notification_templates', 'event_key')) {
            return;
        }

        $now = now();

        $this->addChannel('order.placed', 'sms');
        $this->addChannel('admin.order.placed', 'mail');

        $exists = DB::table('notification_templates')
            ->where('event_key', 'order.confirmed')
            ->exists();

        if (! $exists) {
            DB::table('notification_templates')->insert([
                'name' => 'Order: Confirmed',
                'event_key' => 'order.confirmed',
                'title' => 'Order {order_number} confirmed',
                'body' => 'Dear {customer_name}, your order {order_number} is confirmed and being prepared. - {site_name}',
                'description' => 'Sent to the customer when an order is confirmed.',
                'channels' => json_encode(['sms']),
                'variables' => json_encode(['customer_name', 'order_number', 'site_name']),
                'is_active' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        // Deliberately no-op: removing a channel or a template an admin may have
        // edited (and customers may have received) is worse than leaving it.
    }

    /**
     * Add one channel to a template's JSON list without dropping the others.
     */
    private function addChannel(string $eventKey, string $channel): void
    {
        $row = DB::table('notification_templates')
            ->where('event_key', $eventKey)
            ->first();

        if (! $row) {
            return;
        }

        $channels = json_decode((string) $row->channels, true);
        $channels = is_array($channels) ? $channels : [];

        if (in_array($channel, $channels, true)) {
            return;
        }

        $channels[] = $channel;

        DB::table('notification_templates')
            ->where('id', $row->id)
            ->update([
                'channels' => json_encode(array_values(array_unique($channels))),
                'updated_at' => now(),
            ]);
    }
};

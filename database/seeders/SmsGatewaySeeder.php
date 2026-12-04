<?php

namespace Database\Seeders;

use App\Models\SmsGateway;
use Illuminate\Database\Seeder;

/**
 * The two provider rows the shop runs on (work/Evo Docs/SMS-SERVICE-TWO-PROVIDERS.md).
 *
 *   BulkSMSBD        priority 1  -> https://bulksmsbd.net/api/smsapi
 *   SMS Bangladesh   priority 2  -> URL comes from the provider account
 *
 * Credentials are deliberately LEFT EMPTY. No API key, sender id or SMS
 * Bangladesh endpoint can be derived from the repository, and inventing a
 * placeholder would either look configured while failing every send or leak a
 * fake secret into logs. The admin pastes the real values in Admin -> SMS
 * Gateways; until then the index marks the row "Needs setup" and the service
 * refuses to call it (an empty URL/key is a local failure, not a fake success).
 *
 * Idempotent: keyed by `provider`, so running it twice cannot duplicate a row.
 * A row an admin has already configured is never overwritten - priorities and
 * credentials are only filled while the row is still an untouched scaffold.
 */
class SmsGatewaySeeder extends Seeder
{
    public function run(): void
    {
        $rows = [
            [
                'provider' => 'bulksmsbd',
                'priority' => 1,
                'url' => 'https://bulksmsbd.net/api/smsapi',
            ],
            [
                'provider' => 'smsbangladesh',
                'priority' => 2,
                // The doc says this endpoint comes from the gateway row; there
                // is no safe default to guess.
                'url' => null,
            ],
        ];

        foreach ($rows as $row) {
            $gateway = SmsGateway::firstOrCreate(
                ['provider' => $row['provider']],
                [
                    'priority' => $row['priority'],
                    'url' => $row['url'],
                    'api_key' => '',
                    'serderid' => '',
                    'status' => 1,
                    'order' => 1,
                    'forget_pass' => 1,
                    'password_g' => 0,
                ]
            );

            // A row created by an earlier deploy (or by hand) with no
            // credentials is still a scaffold: fix its fallback position. Once
            // the admin has saved real credentials, only the admin owns it.
            $isUntouched = blank($gateway->api_key) && blank($gateway->serderid);

            if (! $gateway->wasRecentlyCreated && $isUntouched && (int) $gateway->priority !== (int) $row['priority']) {
                $gateway->priority = $row['priority'];
                $gateway->save();
            }
        }
    }
}

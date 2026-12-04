<?php

namespace Tests\Feature;

use App\Models\SmsGateway;
use App\Models\User;
use App\Services\SmsGatewayService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Two-provider SMS (work/Evo Docs/SMS-SERVICE-TWO-PROVIDERS.md).
 *
 * Covers the four things the doc changes that can regress silently:
 *
 *  1. the provider/priority columns exist,
 *  2. BulkSMSBD receives number + message,
 *  3. SMS Bangladesh receives contacts + msg,
 *  4. a refused gateway falls through to the next row in priority order,
 *  5. the admin index/form render with the sidebar link.
 *
 * Gateways are created inside DatabaseTransactions and the shared rows are
 * switched off inside the same transaction, so a live shop never loses its
 * configuration when the suite runs.
 */
class SmsGatewayTwoProvidersTest extends TestCase
{
    use DatabaseTransactions;

    private function deactivateAll(): void
    {
        SmsGateway::query()->update(['status' => 0]);
    }

    private function gateway(array $attributes): SmsGateway
    {
        return SmsGateway::create(array_merge([
            'provider' => 'smsbangladesh',
            'priority' => 1,
            'url' => 'https://bd.test/api',
            'api_key' => 'test-key',
            'serderid' => 'TESTID',
            'status' => 1,
            'order' => 1,
            'forget_pass' => 1,
            'password_g' => 0,
        ], $attributes));
    }

    private function admin(): User
    {
        $admin = User::query()->whereHas('roles', fn ($q) => $q->where('name', 'Admin'))->first()
            ?? User::query()->first();

        $this->assertNotNull($admin, 'No admin user to authenticate as.');

        return $admin;
    }

    public function test_gateway_table_has_provider_and_priority(): void
    {
        $this->assertTrue(Schema::hasColumn('sms_gateways', 'provider'));
        $this->assertTrue(Schema::hasColumn('sms_gateways', 'priority'));
    }

    public function test_bulksmsbd_receives_number_and_message(): void
    {
        $this->deactivateAll();

        Http::fake([
            'https://bulk.test/api' => Http::response('SMS Sent Successfully', 200),
        ]);

        $this->gateway([
            'provider' => 'bulksmsbd',
            'url' => 'https://bulk.test/api',
            'priority' => 1,
        ]);

        $result = app(SmsGatewayService::class)->send('01700000000', 'Hello', 'order');

        $this->assertTrue($result['sent'], 'BulkSMSBD send was not accepted: ' . ($result['reason'] ?? ''));

        Http::assertSent(function ($request) {
            $data = $request->data();

            return $request->url() === 'https://bulk.test/api'
                && ($data['number'] ?? null) === '01700000000'
                && ($data['message'] ?? null) === 'Hello'
                && ($data['senderid'] ?? null) === 'TESTID'
                && ! array_key_exists('contacts', $data)
                && ! array_key_exists('msg', $data);
        });
    }

    public function test_sms_bangladesh_receives_contacts_and_msg(): void
    {
        $this->deactivateAll();

        Http::fake([
            'https://bd.test/api' => Http::response('{"response_code":202,"success_message":"SMS sent"}', 200),
        ]);

        $this->gateway([
            'provider' => 'smsbangladesh',
            'url' => 'https://bd.test/api',
            'priority' => 1,
        ]);

        $result = app(SmsGatewayService::class)->send('01700000000', 'Hello', 'order');

        $this->assertTrue($result['sent'], 'SMS Bangladesh send was not accepted: ' . ($result['reason'] ?? ''));

        Http::assertSent(function ($request) {
            $data = $request->data();

            return $request->url() === 'https://bd.test/api'
                && ($data['contacts'] ?? null) === '01700000000'
                && ($data['msg'] ?? null) === 'Hello'
                && ($data['type'] ?? null) === 'text'
                && ! array_key_exists('number', $data)
                && ! array_key_exists('message', $data);
        });
    }

    public function test_a_refused_gateway_falls_through_to_the_next_priority(): void
    {
        $this->deactivateAll();

        Http::fake([
            'https://bulk.test/api' => Http::response('Invalid api key', 200),
            'https://bd.test/api' => Http::response('SMS sent', 200),
        ]);

        $bulk = $this->gateway([
            'provider' => 'bulksmsbd',
            'url' => 'https://bulk.test/api',
            'priority' => 1,
        ]);

        $bd = $this->gateway([
            'provider' => 'smsbangladesh',
            'url' => 'https://bd.test/api',
            'priority' => 2,
        ]);

        $result = app(SmsGatewayService::class)->send('01700000000', 'Hello', 'order');

        $this->assertTrue($result['sent']);
        $this->assertSame((string) $bd->id, $result['gateway'], 'The fallback gateway was not the one that succeeded.');

        $recorded = Http::recorded();
        $this->assertCount(2, $recorded);
        $this->assertSame('https://bulk.test/api', $recorded[0][0]->url());
        $this->assertSame('https://bd.test/api', $recorded[1][0]->url());
    }

    public function test_seeded_gateways_show_both_providers_in_priority_order(): void
    {
        $this->deactivateAll();

        // Two runs: the seeder is keyed by provider and must not duplicate.
        $this->seed(\Database\Seeders\SmsGatewaySeeder::class);
        $this->seed(\Database\Seeders\SmsGatewaySeeder::class);

        $rows = SmsGateway::query()
            ->whereIn('provider', ['bulksmsbd', 'smsbangladesh'])
            ->orderBy('priority')
            ->get();

        $this->assertCount(2, $rows, 'Seeder created duplicate provider rows.');
        $this->assertSame('bulksmsbd', $rows[0]->provider);
        $this->assertSame(1, (int) $rows[0]->priority);
        $this->assertSame('smsbangladesh', $rows[1]->provider);
        $this->assertSame(2, (int) $rows[1]->priority);

        $index = $this->actingAs($this->admin())->get(route('admin.sms.index'));
        $index->assertOk();
        $index->assertSee('BulkSMSBD');
        $index->assertSee('SMS Bangladesh');
    }

    public function test_admin_index_and_form_render_with_sidebar_link(): void
    {
        $admin = $this->admin();

        $index = $this->actingAs($admin)->get(route('admin.sms.index'));
        $index->assertOk();
        $index->assertSee('SMS Gateways');
        $index->assertSee(route('admin.sms.index'), false);

        $create = $this->actingAs($admin)->get(route('admin.sms.create'));
        $create->assertOk();
        $create->assertSee('Save Gateway');
        $create->assertSee('BulkSMSBD');
        $create->assertSee('form-floating', false);
        $create->assertDontSee('API Credentials');

        $this->deactivateAll();
        $gateway = $this->gateway(['provider' => 'bulksmsbd', 'url' => 'https://bulk.test/api']);

        $edit = $this->actingAs($admin)->get(route('admin.sms.edit', $gateway));
        $edit->assertOk();
        $edit->assertSee('Update Gateway');
        $edit->assertDontSee('Status &amp; Purpose', false);
        $edit->assertDontSee('Status & Purpose');
    }
}

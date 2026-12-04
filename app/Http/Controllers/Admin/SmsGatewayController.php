<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SmsGateway;
use Illuminate\Http\Request;
use Toastr;

/**
 * SMS gateway accounts (work/Evo Docs/SMS-SERVICE-TWO-PROVIDERS.md).
 *
 * The old screen (backEnd/apiintegration/sms_manage.blade.php) edited the first
 * row only, so a second provider could not exist. This controller owns the list:
 * a shop adds one row per provider and the SmsGatewayService tries them in
 * `priority` order until one accepts the message.
 *
 * The form mirrors the product create screen (card header, form-floating
 * fields) because that is the admin's established form shape.
 */
class SmsGatewayController extends Controller
{
    /** The payload families SmsGatewayService can speak. */
    public const PROVIDERS = [
        'bulksmsbd' => 'BulkSMSBD',
        'smsbangladesh' => 'SMS Bangladesh',
    ];

    public function index()
    {
        $gateways = SmsGateway::query()
            ->orderBy('priority')
            ->orderBy('id')
            ->get();

        return view('backEnd.sms.index', compact('gateways'));
    }

    public function create()
    {
        $gateway = new SmsGateway([
            'provider' => 'bulksmsbd',
            'priority' => 1,
            'status' => 1,
        ]);

        return view('backEnd.sms.form', [
            'gateway' => $gateway,
            'providers' => self::PROVIDERS,
        ]);
    }

    public function store(Request $request)
    {
        $validated = $this->validated($request);

        $gateway = new SmsGateway();
        $this->fill($gateway, $validated);
        $gateway->save();

        Toastr::success('SMS gateway added', 'Success');

        return redirect()->route('admin.sms.index');
    }

    public function edit(SmsGateway $sms)
    {
        return view('backEnd.sms.form', [
            'gateway' => $sms,
            'providers' => self::PROVIDERS,
        ]);
    }

    public function update(Request $request, SmsGateway $sms)
    {
        $validated = $this->validated($request);

        $this->fill($sms, $validated);
        $sms->save();

        Toastr::success('SMS gateway updated', 'Success');

        return redirect()->route('admin.sms.index');
    }

    /**
     * Flip one gateway on or off without opening the form.
     */
    public function toggle(SmsGateway $sms)
    {
        $sms->status = ((int) $sms->status) === 1 ? 0 : 1;
        $sms->save();

        Toastr::success(
            $sms->status ? 'SMS gateway enabled' : 'SMS gateway disabled',
            'Success'
        );

        return redirect()->route('admin.sms.index');
    }

    public function destroy(SmsGateway $sms)
    {
        $sms->delete();

        Toastr::success('SMS gateway removed', 'Success');

        return redirect()->route('admin.sms.index');
    }

    /**
     * The fields both actions share.
     *
     * @return array<string, mixed>
     */
    private function validated(Request $request): array
    {
        $validated = $request->validate([
            'provider' => 'required|in:' . implode(',', array_keys(self::PROVIDERS)),
            'priority' => 'required|integer|min:1|max:99',
            'url' => 'required|url|max:255',
            'api_key' => 'required|string|max:255',
            'serderid' => 'required|string|max:155',
        ]);

        $validated['status'] = $request->boolean('status') ? 1 : 0;
        $validated['order'] = $request->boolean('order') ? 1 : 0;
        $validated['forget_pass'] = $request->boolean('forget_pass') ? 1 : 0;
        $validated['password_g'] = $request->boolean('password_g') ? 1 : 0;

        return $validated;
    }

    /**
     * Write the columns explicitly.
     *
     * The model is `$guarded = []`, so passing the request through would also
     * write `_token` and any unexpected key into the row. An explicit list is
     * what the old controller's comment asked for.
     *
     * @param array<string, mixed> $validated
     */
    private function fill(SmsGateway $gateway, array $validated): void
    {
        $gateway->provider = $validated['provider'];
        $gateway->priority = (int) $validated['priority'];
        $gateway->url = $validated['url'];
        $gateway->api_key = $validated['api_key'];
        $gateway->serderid = $validated['serderid'];
        $gateway->status = $validated['status'];
        $gateway->order = $validated['order'];
        $gateway->forget_pass = $validated['forget_pass'];
        $gateway->password_g = $validated['password_g'];
    }
}

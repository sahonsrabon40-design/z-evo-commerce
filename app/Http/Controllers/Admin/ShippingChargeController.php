<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\ShippingCharge;
use Toastr;

class ShippingChargeController extends Controller
{    
    function __construct()
    {
        $this->middleware('permission:shipping-list|shipping-create|shipping-edit|shipping-delete', ['only' => ['index', 'store']]);
        $this->middleware('permission:shipping-create', ['only' => ['create', 'store']]);
        $this->middleware('permission:shipping-edit', ['only' => ['edit', 'update']]);
        $this->middleware('permission:shipping-delete', ['only' => ['destroy']]);
    }

    public function index(Request $request)
    {
        $show_data = ShippingCharge::orderBy('id', 'ASC')->get();
        return view('backEnd.shippingcharge.index', compact('show_data'));
    }
    public function create()
    {
        return view('backEnd.shippingcharge.create');
    }
    public function store(Request $request)
    {
        $this->validate($request, [
            'name' => 'required',
            'status' => 'required',
        ]);        

        // A policy key may own only one row; a spelling variant of the same
        // label must not create a second inside/outside Dhaka rate.
        $zoneKey = ShippingCharge::zoneKeyForName((string) $request->name);

        if ($zoneKey !== null && ShippingCharge::where('zone_key', $zoneKey)->exists()) {
            Toastr::error('This delivery zone already exists. Edit its label or amount instead.', 'Duplicate zone');
            return redirect()->back();
        }

        $input = $request->only(['name', 'amount']);
        $input['status'] = $request->status?1:0;
        $input['zone_key'] = $zoneKey;
        ShippingCharge::create($input);
        Toastr::success('Success', 'Data insert successfully');
        return redirect()->route('shippingcharges.index');
    }

    public function edit($id)
    {
        $edit_data = ShippingCharge::find($id);
        return view('backEnd.shippingcharge.edit', compact('edit_data'));
    }

    public function update(Request $request)
    {
        $this->validate($request, [
            'name' => 'required',
            'status' => 'required',
        ]);

        $update_data = ShippingCharge::find($request->id);

        if (! $update_data) {
            Toastr::error('Shipping charge not found.', 'Failed');
            return redirect()->back();
        }

        // The label and amount are editable; the zone key is never taken from
        // the form. A custom row may only adopt a key that no other row owns.
        $zoneKey = $update_data->zone_key ?: ShippingCharge::zoneKeyForName((string) $request->name);

        if (
            $update_data->zone_key === null
            && $zoneKey !== null
            && ShippingCharge::where('zone_key', $zoneKey)->where('id', '!=', $update_data->id)->exists()
        ) {
            Toastr::error('This delivery zone already exists. Edit its label or amount instead.', 'Duplicate zone');
            return redirect()->back();
        }

        $input = $request->only(['name', 'amount']);
        $input['status'] = $request->status?1:0;
        $input['zone_key'] = $zoneKey;
        $update_data->update($input);

        Toastr::success('Success', 'Data update successfully');
        return redirect()->route('shippingcharges.index');
    }

    public function inactive(Request $request)
    {
        $inactive = ShippingCharge::find($request->hidden_id);

        $inactive->status = 0;
        $inactive->save();
        Toastr::success('Success', 'Data inactive successfully');
        return redirect()->back();
    }

    public function active(Request $request)
    {
        $active = ShippingCharge::find($request->hidden_id);

        $active->status = 1;
        $active->save();
        Toastr::success('Success', 'Data active successfully');
        return redirect()->back();
    }

    public function destroy(Request $request)
    {
        $delete_data = ShippingCharge::find($request->hidden_id);

        if ($delete_data && $delete_data->isPolicyRow()) {
            Toastr::error('A policy delivery zone cannot be deleted; rename or reprice it instead.', 'Zone in use');
            return redirect()->back();
        }

        $delete_data->delete();
        Toastr::success('Success', 'Data delete successfully');
        return redirect()->back();
    }
}

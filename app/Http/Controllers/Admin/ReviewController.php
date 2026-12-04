<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Brian2694\Toastr\Facades\Toastr;
use App\Models\Product;
use App\Models\Review;
use App\Models\Customer;
use App\Models\GeneralSetting;
class ReviewController extends Controller
{
    // function __construct()
    // {
    //      $this->middleware('permission:review-list|review-create|review-edit|review-delete', ['only' => ['index','store']]);
    //      $this->middleware('permission:review-create', ['only' => ['create','store']]);
    //      $this->middleware('permission:review-edit', ['only' => ['edit','update']]);
    //      $this->middleware('permission:review-delete', ['only' => ['destroy']]);
    // }

    public function index(Request $request)
    {
        // The list has to name the product and the moderation state: without
        // them an admin cannot tell which product a row belongs to, or which
        // rows are already live on the storefront.
        //
        // Approved = active. Rejected = a review the moderator took off the
        // storefront (status pending); there is no separate rejected column.
        $filter = $request->route('status') ?: $request->query('status');

        $status = match ($filter) {
            'approved', 'active' => 'active',
            'rejected', 'pending' => 'pending',
            default => null,
        };

        $query = Review::with('product:id,name')->orderByDesc('id');

        if ($status !== null) {
            $query->where('status', $status);
        }

        $show_data = $query->paginate(20);

        $pageTitle = match ($status) {
            'active' => 'Approved Reviews',
            'pending' => 'Rejected / not approved reviews',
            default => null,
        };

        return view('backEnd.review.index', compact('show_data', 'pageTitle'));
    }

    public function settings()
    {
        $settings = GeneralSetting::first();

        return view('backEnd.review.settings', compact('settings'));
    }

    public function updateSettings(Request $request)
    {
        $settings = GeneralSetting::first();

        if (! $settings) {
            Toastr::error('General settings not found.', 'Error');
            return redirect()->back();
        }

        $settings->update([
            'review_auto_approve' => $request->boolean('review_auto_approve') ? 1 : 0,
            'review_require_delivered' => $request->boolean('review_require_delivered') ? 1 : 0,
            'review_show_rating_summary' => $request->boolean('review_show_rating_summary') ? 1 : 0,
        ]);

        Toastr::success('Review settings saved', 'Success');

        return redirect()->route('reviews.settings');
    }
    public function create()
    {
        $products = Product::where(['status'=>1])->select('id','name')->get();
        $customers = Customer::where('status', 'active')->get();
        return view('backEnd.review.create',compact('products', 'customers'));
    }
    public function store(Request $request)
    {
        // customer_id is optional on purpose: the common case is a walk-in
        // buyer with no account, and the admin still has to be able to record
        // their rating. A linked customer still wins over the typed name.
        $this->validate($request, [
            'customer_id' => 'nullable|exists:customers,id',
            'name' => 'required_without:customer_id|nullable|string|max:191',
            'email' => 'nullable|email|max:191',
            'ratting' => 'required|integer|between:1,5',
            'review' => 'required',
            'product_id' => 'required|exists:products,id',
            'status' => 'nullable',
        ]);

        $customer = $request->filled('customer_id')
            ? Customer::find($request->customer_id)
            : null;

        $input = $request->only(['ratting', 'review', 'product_id', 'customer_id', 'name', 'email']);
        $input['name'] = $customer->name ?? ($request->input('name') ?: 'N / A');
        $input['email'] = $customer->email ?? ($request->input('email') ?: 'N / A');
        $input['status'] = $request->status==1?'active':'pending';

        Review::create($input);
        Toastr::success('Success','Data insert successfully');
        return redirect()->route('reviews.index');
    }
    
    public function edit($id)
    {
        $edit_data = Review::find($id);
        $products = Product::where(['status'=>1])->select('id','name')->get();
        return view('backEnd.review.edit',compact('edit_data','products'));
    }
    
    public function update(Request $request)
    {
        
        $this->validate($request, [
            'name' => 'required',
            'email' => 'required|email',
            'ratting' => 'required|integer|between:1,5',
            'review' => 'required',
            'product_id' => 'required|exists:products,id',
            'status' => 'nullable',
        ]);
        $input = $request->except('hidden_id');
        $input['status'] = $request->status==1?'active':'pending';
        $update_data = Review::findOrFail($request->hidden_id);
        $update_data->update($input);

        Toastr::success('Success','Data update successfully');
        return redirect()->route('reviews.index');
    }
 
    public function pending(){
        // The list names the product and the customer, so the moderator can
        // decide without opening each review. Eager-loaded to avoid one query
        // per row.
        $data = Review::with('product:id,name')
            ->where('status', 'pending')
            ->orderByDesc('id')
            ->get();

        return view('backEnd.review.pending', compact('data'));
    }

    /**
     * Full review, with the product and customer context a moderator needs
     * before approving or deleting it. The list only carries truncated text,
     * so a decision made from the list alone cannot see the whole review.
     */
    public function show($id)
    {
        $review = Review::with([
            'product:id,name,product_code,new_price,status',
            'customer:id,name,email,phone,status',
        ])->findOrFail($id);

        $productRating = Review::query()
            ->where('product_id', $review->product_id)
            ->where('status', 'active')
            ->selectRaw('COUNT(*) as total, AVG(ratting) as average')
            ->first();

        return view('backEnd.review.show', compact('review', 'productRating'));
    }

    /**
     * Bulk moderation for the row checkboxes on the list page.
     *
     * The list has carried a "check all" control for a long time but no form
     * ever submitted the selection, so the boxes did nothing. Every id is
     * validated against the table before the update/delete runs.
     */
    public function bulk(Request $request)
    {
        $this->validate($request, [
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer|exists:reviews,id',
            'bulk_action' => 'required|in:active,pending,delete',
        ]);

        $ids = $request->input('ids');

        if ($request->bulk_action === 'delete') {
            $count = Review::whereIn('id', $ids)->delete();
            Toastr::success('Success', $count . ' review(s) deleted successfully');
        } else {
            $count = Review::whereIn('id', $ids)->update(['status' => $request->bulk_action]);
            Toastr::success('Success', $count . ' review(s) marked ' . $request->bulk_action);
        }

        return redirect()->back();
    }

    public function inactive(Request $request){
        $inactive = Review::findOrFail($request->hidden_id);
        $inactive->status = 'pending';
        $inactive->save();
        Toastr::success('Success','Data inactive successfully');
        return redirect()->back();
    }
    public function active(Request $request){
        // This used to increment products.ratting. That column does not exist
        // (Schema::getColumnType('products','ratting') throws), so every
        // approval was a 500. The storefront rating is AVG(reviews.ratting)
        // over active rows, so flipping the status is the whole job.
        $active = Review::findOrFail($request->hidden_id);
        $active->status = 'active';
        $active->save();

        Toastr::success('Success','Data active successfully');
        return redirect()->back();
    }
    public function destroy(Request $request)
    {
        $delete_data = Review::findOrFail($request->hidden_id);
        $delete_data->delete();
        Toastr::success('Success','Data delete successfully');
        return redirect()->back();
    }
}

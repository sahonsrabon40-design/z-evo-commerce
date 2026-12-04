@extends('backEnd.layouts.app')
@section('title', $order_status->name . ' Order Management')

@section('content')
<!-- Order List -->
<div class="card rounded-0">
  <div class="card-header d-flex flex-wrap justify-content-between align-items-center bg-white border-bottom py-3">
    <h5 class="mb-0 text-uppercase fw-bold">{{ $order_status->name }} Orders</h5>
    <div class="d-flex gap-2 align-items-center flex-wrap"> 
      <x-admin.button variant="primary" shape="square" href="{{ route('admin.order.create') }}">
        <i class="icon-base ri ri-add-line me-1"></i>Add order
      </x-admin.button>

      <!-- Modern Bulk Actions Restoration -->
      <div class="dropdown">
        <x-admin.button variant="outline-secondary" shape="square" class="dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">
          Actions
        </x-admin.button>
        <ul class="dropdown-menu">
          <li><a class="dropdown-item" data-bs-toggle="modal" data-bs-target="#asignUser" href="javascript:void(0)"><i class="ri ri-user-add-line me-2"></i>Assign User</a></li>
          <li><a class="dropdown-item" data-bs-toggle="modal" data-bs-target="#changeStatus" href="javascript:void(0)"><i class="ri ri-settings-3-line me-2"></i>Change Status</a></li>
          <li><hr class="dropdown-divider"></li>
          {{-- Bulk delete is a POST: the handler reads data-url and posts the checked
               ids with the CSRF token the layout's ajaxSetup attaches. --}}
          <li><button type="button" class="dropdown-item order_delete text-danger" data-url="{{route('admin.order.bulk_destroy')}}"><i class="ri ri-delete-bin-line me-2"></i>Delete Selected</button></li>
          <li><a class="dropdown-item multi_order_print text-primary" href="{{route('admin.order.order_print')}}"><i class="ri ri-printer-line me-2"></i>Print Selected</a></li>
        </ul>
      </div>

      <x-admin.button variant="outline-secondary" shape="square" type="button" data-bs-toggle="offcanvas" data-bs-target="#orderFilters" aria-controls="orderFilters">
        <i class="icon-base ri ri-filter-3-line me-1"></i>Filters
      </x-admin.button>

      <!-- Courier Actions Re-integration in Modern UI -->
      @if(isset($steadfast) && $steadfast)
      <x-admin.button variant="outline-primary" shape="square" ripple="true" class="multi_order_courier" type="button" href="{{route('admin.bulk_courier', 'steadfast')}}" data-bs-toggle="tooltip" title="Send to SteadFast">
        <i class="ri ri-truck-line me-1"></i> SteadFast
      </x-admin.button>
      @endif

      @if(!empty($pathaoReady))
      <x-admin.button variant="outline-success" shape="square" ripple="true" class="individual-courier-btn" type="button" data-courier="pathao-auto" data-url="{{ route('admin.order.pathao.auto') }}" title="Auto-send to Pathao">
        <i class="ri ri-road-map-line me-1"></i> Pathao
      </x-admin.button>
      @endif

      <form method="get" action="{{ route('admin.orders', ['slug' => request()->route('slug') ?? 'all']) }}" class="d-flex align-items-center gap-2 m-0">
        <input type="text" name="keyword" class="form-control rounded-0" placeholder="Search invoice/phone" value="{{ request('keyword') }}" style="min-width: 220px;">
        <x-admin.button variant="info" shape="square" type="submit">Search</x-admin.button>
      </form>
    </div>
  </div>
  
  <div class="card-body p-0">
    <div class="offcanvas offcanvas-end" tabindex="-1" id="orderFilters" aria-labelledby="orderFiltersLabel">
      <div class="offcanvas-header border-bottom">
        <h5 id="orderFiltersLabel" class="offcanvas-title">Advanced Filters</h5>
        <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="Close"></button>
      </div>
      <div class="offcanvas-body">
        <form method="get" action="{{ route('admin.orders', ['slug' => request()->route('slug') ?? 'all']) }}">
          <div class="form-floating form-floating-outline mb-4">
            <select class="form-select" name="status" id="filterStatus">
              <option value="">All Statuses</option>
              @if(isset($orderstatus))
                @foreach($orderstatus as $st)
                  <option value="{{ $st->id }}" @if((string)request('status') === (string)$st->id) selected @endif>{{ $st->name }}</option>
                @endforeach
              @endif
            </select>
            <label for="filterStatus">Order Status</label>
          </div>

          <div class="mb-3">
            <input type="hidden" name="keyword" value="{{ request('keyword') }}">
          </div>

          <div class="d-flex gap-2">
            <x-admin.button variant="primary" class="w-100" type="submit">Apply Filters</x-admin.button>
            <x-admin.button variant="outline-secondary" class="w-100" type="button" data-bs-dismiss="offcanvas">Close</x-admin.button>
          </div>
        </form>
      </div>
    </div>
    {{--
        The grid itself is the shared partial: columns and endpoint only. Every
        other list screen will use the same one, so a fix to the pager or the
        search box lands everywhere at once.
    --}}
    @include('backEnd.partials.datatable', [
        'id'      => 'orderTable',
        'url'     => route('admin.orders.datatable', ['slug' => request()->route('slug') ?? 'all']),
        'title'   => 'Orders',
        'empty'   => 'No orders yet.',
            'selectable' => true,
        'params'  => ['status' => request('status'), 'keyword' => request('keyword')],
        'order'   => [[2, 'desc']],
        'columns' => [
            ['label' => '', 'orderable' => false, 'searchable' => false, 'class' => 'text-center'],
            ['label' => 'Order ID'],
            ['label' => 'Date'],
            ['label' => 'Customer'],
            ['label' => 'Order Phone'],
            ['label' => 'Customer Phone'],
            ['label' => 'Total'],
            ['label' => 'Status'],
            ['label' => 'Actions', 'orderable' => false],
        ],
    ])
  </div>
</div>

<!-- Restored Real-World Modals for Bulk Actions -->
<!-- Assign User Modal -->
<div class="modal fade" id="asignUser" tabindex="-1">
  <div class="modal-dialog">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title">Assign User</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <form action="{{route('admin.order.assign')}}" method="POST" id="order_assign">
        @csrf
      <div class="modal-body">
        <div class="form-floating form-floating-outline">
            <select name="user_id" id="user_id" class="form-select">
                <option value="">Select User..</option>
                @if(isset($users))
                  @foreach($users as $key=>$value)
                  <option value="{{$value->id}}">{{$value->name}}</option>
                  @endforeach
                @endif
            </select>
            <label for="user_id">Assign To</label>
        </div>
      </div>
      <div class="modal-footer">
        <x-admin.button variant="outline-secondary" type="button" data-bs-dismiss="modal">Close</x-admin.button>
        <x-admin.button variant="primary" type="submit">Submit</x-admin.button>
      </div>
      </form>
    </div>
  </div>
</div>

<!-- Change Status Modal -->
<div class="modal fade" id="changeStatus" tabindex="-1">
  <div class="modal-dialog">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title">Change Order Status</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <form action="{{route('admin.order.status')}}" method="POST" id="order_status_form">
        @csrf
      <div class="modal-body">
        <div class="form-floating form-floating-outline">
            <select name="order_status" id="order_status" class="form-select">
                <option value="">Select Status..</option>
                @if(isset($orderstatus))
                  @foreach($orderstatus as $key=>$value)
                  <option value="{{$value->id}}">{{$value->name}}</option>
                  @endforeach
                @endif
            </select>
            <label for="order_status">Order Status</label>
        </div>
      </div>
      <div class="modal-footer">
        <x-admin.button variant="outline-secondary" type="button" data-bs-dismiss="modal">Close</x-admin.button>
        <x-admin.button variant="primary" type="submit">Submit</x-admin.button>
      </div>
      </form>
    </div>
  </div>
</div>

@push('script')
{{-- Versioned by mtime: a cached copy of the old script would keep the
     per-row dropdown dead after this fix ships. --}}
<script src="{{ asset('admin/assets/js/admin-page-order-index.js') }}?v={{ filemtime(public_path('admin/assets/js/admin-page-order-index.js')) }}"></script>
  @endpush
  @endsection

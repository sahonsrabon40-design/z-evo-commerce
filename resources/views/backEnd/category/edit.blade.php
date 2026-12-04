@extends('backEnd.layouts.app')
@section('title','Category Edit')
@section('content')


<div class="row">
  <div class="col-12">
          <div class="card rounded-0 mb-4">
        <div class="card-header d-flex justify-content-between align-items-center bg-white border-bottom py-3">
          <h5 class="mb-0 text-uppercase fw-bold">Category Edit</h5>
          <div class="d-flex align-items-center gap-2">
            <a href="{{ route('categories.index') }}" class="btn btn-outline-secondary btn-square waves-effect">
              <i class="ri ri-arrow-left-line me-1"></i> Manage
            </a>
            <x-admin.button variant="primary" shape="square" ripple="true" type="submit" form="categoriesForm">
              <i class="ri ri-save-line me-1"></i> Update
            </x-admin.button>
          </div>
        </div>
      </div>

<div class="app-ecommerce">
<div class="card rounded-0">
    <div class="card-header d-flex justify-content-between align-items-center bg-white border-bottom py-3">
        <h5 class="mb-0 text-uppercase fw-bold">Edit Category</h5>
        <div class="d-flex gap-2 align-items-center">
            <a href="{{ route('categories.index') }}" class="btn btn-primary btn-square waves-effect">
                <i class="ri ri-list-check me-1"></i> Manage Categories
            </a>
        </div>
    </div>

    <div class="card-body">
        <form action="{{ route('categories.update') }}" method="POST" class="row g-4" data-parsley-validate="" enctype="multipart/form-data" id="categoriesForm">
            @csrf
            <input type="hidden" value="{{ $edit_data->id ?? '' }}" name="id">

            <div class="col-12 col-md-6">
                <x-admin.input name="name" label="Name" :value="$edit_data->name ?? ''" placeholder="Enter Category Name" required />
            </div>

            <div class="col-12 col-md-6">
                <x-admin.media-picker name="image_media" label="Category Image"
                    :value="\App\Models\MediaItem::idForPath($edit_data->image ?? null)" />
            </div>

            <div class="col-12">
                @include('frontend.layouts.partials.seo-fields', ['edit_data' => $edit_data])
            </div>

            <div class="col-12 col-md-6">
                <x-admin.switch name="status" label="Active" :checked="((old('status', $edit_data->status ?? 0) == 1))" />
            </div>

            <div class="col-12 col-md-6">
                <x-admin.switch name="front_view" label="Front View (Visible)" :checked="((old('front_view', $edit_data->front_view ?? 0) == 1))" />
            </div>

            <div class="col-12 text-end border-top pt-3">
                <x-admin.button variant="success" shape="square" class="px-5" type="submit">
                    <i class="ri ri-refresh-line me-1"></i> Update Category
                </x-admin.button>
            </div>
        </form>
    </div>
</div>

    </div>
  </div>
</div>
@endsection

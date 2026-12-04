@extends('backEnd.layouts.app')
@section('title','Review Settings')

@section('content')
<div class="card rounded-0">
  <div class="card-header d-flex flex-wrap justify-content-between align-items-center bg-white border-bottom py-3">
    <h5 class="mb-0 text-uppercase fw-bold">Review Settings</h5>
    <div class="d-flex gap-2 align-items-center flex-wrap">
      <a href="{{ route('reviews.index') }}" class="btn btn-outline-secondary btn-square waves-effect">Manage</a>
      <button type="submit" form="reviewSettingsForm" class="btn btn-primary btn-square waves-effect">Submit</button>
    </div>
  </div>

  <div class="card-body">
    <form id="reviewSettingsForm" method="POST" action="{{ route('reviews.settings.update') }}" class="row g-4">
      @csrf

      <div class="col-12 col-md-6">
        <x-admin.switch name="review_auto_approve" label="Auto-approve reviews"
                        :checked="(bool) ($settings->review_auto_approve ?? false)"
                        help="New reviews publish without moderation." />
      </div>

      <div class="col-12 col-md-6">
        <x-admin.switch name="review_require_delivered" label="Require a delivered order"
                        :checked="(bool) ($settings->review_require_delivered ?? true)"
                        help="Only customers with a delivered order may review." />
      </div>

      <div class="col-12 col-md-6">
        <x-admin.switch name="review_show_rating_summary" label="Show rating summary on the product page"
                        :checked="(bool) ($settings->review_show_rating_summary ?? true)" />
      </div>
    </form>
  </div>
</div>
@endsection

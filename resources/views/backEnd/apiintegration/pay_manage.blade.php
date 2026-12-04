@extends('backEnd.layouts.app')
@section('title','Payment Gateway')
@section('content')
<div class="card rounded-0 mb-4">
  <div class="card-header d-flex flex-wrap justify-content-between align-items-center bg-white border-bottom py-3">
    <h5 class="mb-0 text-uppercase fw-bold">Bkash Gateway</h5>
    <div class="d-flex gap-2 align-items-center flex-wrap">
      <a href="{{ route('paymentgeteway.methods') }}" class="btn btn-outline-secondary btn-square waves-effect">Methods</a>
      <button type="submit" form="bkashGatewayForm" class="btn btn-primary btn-square waves-effect">Submit</button>
    </div>
  </div>

  <div class="card-body">
    <form id="bkashGatewayForm" action="{{ route('paymentgeteway.update') }}" method="POST" class="row g-4" data-parsley-validate="" enctype="multipart/form-data">
      @csrf
      <input type="hidden" name="id" value="{{ $bkash->id }}">

      <div class="col-12 col-md-6">
        <x-admin.input name="username" label="User Name" :value="$bkash->username" required />
      </div>
      <div class="col-12 col-md-6">
        <x-admin.input name="app_key" label="App Key" :value="$bkash->app_key" required />
      </div>
      <div class="col-12 col-md-6">
        <x-admin.input name="app_secret" label="App Secret" :value="$bkash->app_secret" required />
      </div>
      <div class="col-12 col-md-6">
        <x-admin.input name="base_url" label="Base Url" :value="$bkash->base_url" required />
      </div>
      <div class="col-12 col-md-6">
        <x-admin.input name="password" label="Password" :value="$bkash->password" required />
      </div>
      <div class="col-12 col-md-6 d-flex align-items-end">
        <x-admin.switch name="status" label="Active" :checked="$bkash->status == 1" />
      </div>
    </form>
  </div>
</div>

<div class="card rounded-0">
  <div class="card-header d-flex flex-wrap justify-content-between align-items-center bg-white border-bottom py-3">
    <h5 class="mb-0 text-uppercase fw-bold">Shurjopay Gateway</h5>
    <div class="d-flex gap-2 align-items-center flex-wrap">
      <a href="{{ route('paymentgeteway.methods') }}" class="btn btn-outline-secondary btn-square waves-effect">Methods</a>
      <button type="submit" form="shurjopayGatewayForm" class="btn btn-primary btn-square waves-effect">Submit</button>
    </div>
  </div>

  <div class="card-body">
    <form id="shurjopayGatewayForm" action="{{ route('paymentgeteway.update') }}" method="POST" class="row g-4" data-parsley-validate="" enctype="multipart/form-data">
      @csrf
      <input type="hidden" name="id" value="{{ $shurjopay->id }}">

      <div class="col-12 col-md-6">
        <x-admin.input name="username" label="User Name" :value="$shurjopay->username" required />
      </div>
      <div class="col-12 col-md-6">
        <x-admin.input name="prefix" label="Prefix" :value="$shurjopay->prefix" required />
      </div>
      <div class="col-12 col-md-6">
        <x-admin.input name="success_url" label="Success Url" :value="$shurjopay->success_url" required />
      </div>
      <div class="col-12 col-md-6">
        <x-admin.input name="return_url" label="Return Url" :value="$shurjopay->return_url" required />
      </div>
      <div class="col-12 col-md-6">
        <x-admin.input name="base_url" label="Base Url" :value="$shurjopay->base_url" required />
      </div>
      <div class="col-12 col-md-6">
        <x-admin.input name="password" label="Password" :value="$shurjopay->password" required />
      </div>
      <div class="col-12 col-md-6 d-flex align-items-end">
        <x-admin.switch name="status" label="Active" :checked="$shurjopay->status == 1" />
      </div>
    </form>
  </div>
</div>
@endsection

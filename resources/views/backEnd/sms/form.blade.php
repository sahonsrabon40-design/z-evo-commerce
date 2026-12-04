@extends('backEnd.layouts.app')
@section('title', $gateway->exists ? 'Edit SMS Gateway' : 'Add SMS Gateway')

@section('content')
<div class="row">
    <div class="col-12">

        <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-2">
            <a href="{{ route('admin.sms.index') }}" class="btn btn-outline-secondary btn-square waves-effect">
                <i class="ri ri-arrow-left-line me-1"></i> All Gateways
            </a>
            <x-admin.button variant="primary" shape="square" ripple="true" type="submit" form="smsGatewayForm">
                <i class="ri ri-save-line me-1"></i> {{ $gateway->exists ? 'Update Gateway' : 'Save Gateway' }}
            </x-admin.button>
        </div>

        <form action="{{ $gateway->exists ? route('admin.sms.update', $gateway) : route('admin.sms.store') }}"
              method="POST" class="row" id="smsGatewayForm">
            @csrf

            @if($errors->any())
                <div class="col-12">
                    <div class="alert alert-danger" role="alert" aria-live="polite">
                        <p class="mb-1 fw-semibold">Please fix the highlighted field(s).</p>
                        <ul class="mb-0">
                            @foreach($errors->all() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                    </div>
                </div>
            @endif

            <div class="col-12">
                <div class="card rounded-0 mb-4">
                    <div class="card-body">
                        <div class="row g-4">

                            <div class="col-12 col-sm-6">
                                <div class="form-floating form-floating-outline">
                                    <select class="form-select rounded-0 @error('provider') is-invalid @enderror"
                                            id="provider" name="provider" required>
                                        @foreach($providers as $value => $label)
                                            <option value="{{ $value }}" @selected(old('provider', $gateway->provider) === $value)>{{ $label }}</option>
                                        @endforeach
                                    </select>
                                    <label for="provider">Provider *</label>
                                </div>
                                @error('provider')
                                <span class="invalid-feedback d-block fw-semibold" role="alert"><strong>{{ $message }}</strong></span>
                                @enderror
                            </div>

                            <div class="col-12 col-sm-6">
                                <div class="form-floating form-floating-outline">
                                    <input type="number" min="1" max="99" step="1"
                                           class="form-control rounded-0 @error('priority') is-invalid @enderror"
                                           id="priority" name="priority"
                                           value="{{ old('priority', $gateway->priority ?? 1) }}"
                                           placeholder="1" required>
                                    <label for="priority">Priority *</label>
                                </div>
                                @error('priority')
                                <span class="invalid-feedback d-block fw-semibold" role="alert"><strong>{{ $message }}</strong></span>
                                @enderror
                            </div>

                            <div class="col-12 col-sm-6">
                                <div class="form-floating form-floating-outline">
                                    <input type="url"
                                           class="form-control rounded-0 @error('url') is-invalid @enderror"
                                           id="url" name="url"
                                           value="{{ old('url', $gateway->url) }}"
                                           placeholder="https://bulksmsbd.net/api/smsapi" required>
                                    <label for="url">Gateway URL *</label>
                                </div>
                                @error('url')
                                <span class="invalid-feedback d-block fw-semibold" role="alert"><strong>{{ $message }}</strong></span>
                                @enderror
                            </div>

                            <div class="col-12 col-sm-6">
                                <div class="form-floating form-floating-outline">
                                    <input type="text"
                                           class="form-control rounded-0 @error('serderid') is-invalid @enderror"
                                           id="serderid" name="serderid"
                                           value="{{ old('serderid', $gateway->serderid) }}"
                                           placeholder="Sender ID" required>
                                    <label for="serderid">Sender ID *</label>
                                </div>
                                @error('serderid')
                                <span class="invalid-feedback d-block fw-semibold" role="alert"><strong>{{ $message }}</strong></span>
                                @enderror
                            </div>

                            <div class="col-12">
                                <div class="form-floating form-floating-outline">
                                    <input type="text"
                                           class="form-control rounded-0 @error('api_key') is-invalid @enderror"
                                           id="api_key" name="api_key"
                                           value="{{ old('api_key', $gateway->api_key) }}"
                                           placeholder="API Key" autocomplete="off" required>
                                    <label for="api_key">API Key *</label>
                                </div>
                                @error('api_key')
                                <span class="invalid-feedback d-block fw-semibold" role="alert"><strong>{{ $message }}</strong></span>
                                @enderror
                            </div>

                            <div class="col-12 col-md-3">
                                <div class="form-check form-switch custom-switch-sharp">
                                    <input type="checkbox" class="form-check-input rounded-0" value="1"
                                           id="status" name="status"
                                           {{ old('status', $gateway->status ?? 1) ? 'checked' : '' }}>
                                    <label class="form-check-label" for="status">Enabled</label>
                                </div>
                            </div>

                            <div class="col-12 col-md-3">
                                <div class="form-check form-switch custom-switch-sharp">
                                    <input type="checkbox" class="form-check-input rounded-0" value="1"
                                           id="order" name="order"
                                           {{ old('order', $gateway->order) ? 'checked' : '' }}>
                                    <label class="form-check-label" for="order">Order confirm</label>
                                </div>
                            </div>

                            <div class="col-12 col-md-3">
                                <div class="form-check form-switch custom-switch-sharp">
                                    <input type="checkbox" class="form-check-input rounded-0" value="1"
                                           id="forget_pass" name="forget_pass"
                                           {{ old('forget_pass', $gateway->forget_pass) ? 'checked' : '' }}>
                                    <label class="form-check-label" for="forget_pass">Forgot password</label>
                                </div>
                            </div>

                            <div class="col-12 col-md-3">
                                <div class="form-check form-switch custom-switch-sharp">
                                    <input type="checkbox" class="form-check-input rounded-0" value="1"
                                           id="password_g" name="password_g"
                                           {{ old('password_g', $gateway->password_g) ? 'checked' : '' }}>
                                    <label class="form-check-label" for="password_g">Generated password SMS</label>
                                </div>
                            </div>

                        </div>
                    </div>
                </div>
            </div>

            <div class="d-flex justify-content-end gap-2 mb-4">
                <a href="{{ route('admin.sms.index') }}" class="btn btn-outline-secondary btn-square">Cancel</a>
                <x-admin.button variant="primary" shape="square" ripple="true" type="submit">
                    <i class="ri ri-save-line me-1"></i> {{ $gateway->exists ? 'Update Gateway' : 'Save Gateway' }}
                </x-admin.button>
            </div>
        </form>
    </div>
</div>
@endsection

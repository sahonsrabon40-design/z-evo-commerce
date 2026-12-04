@extends('backEnd.layouts.app')
@section('title', 'SMS Gateways')
@section('content')

@if(session('success'))
    <div class="alert alert-success">{{ session('success') }}</div>
@endif
@if(session('error'))
    <div class="alert alert-danger">{{ session('error') }}</div>
@endif

{{-- Same index shape as Flash Sale Manage: one header row, a plain table, a
     status switch per row and icon-only row actions. --}}
<div class="card rounded-0">
    <div class="card-header d-flex justify-content-between align-items-center bg-white border-bottom py-3">
        <h5 class="mb-0 text-uppercase fw-bold">SMS Gateways</h5>
        <div class="d-flex gap-2 align-items-center">
            <span class="badge bg-label-secondary">{{ $gateways->count() }} configured</span>
            <a href="{{ route('admin.sms.create') }}" class="btn btn-primary btn-square waves-effect">
                <i aria-hidden="true" class="ri ri-add-line me-1"></i> Add Gateway
            </a>
        </div>
    </div>

    <div class="card-body p-0">
        <div class="card-datatable table-responsive">
            <table class="table table-hover align-middle mb-0 w-100">
                <thead class="table-light">
                    <tr>
                        <th style="width:5%">SL</th>
                        <th style="width:25%">Provider</th>
                        <th style="width:25%">Endpoint</th>
                        <th style="width:15%">Sender ID</th>
                        <th style="width:10%">Priority</th>
                        <th style="width:10%">Status</th>
                        <th style="width:10%" class="text-end">Action</th>
                    </tr>
                </thead>

                <tbody>
                    @forelse($gateways as $gateway)
                    @php($providerLabel = \App\Http\Controllers\Admin\SmsGatewayController::PROVIDERS[$gateway->provider] ?? ucfirst((string) $gateway->provider))
                    @php($incomplete = blank($gateway->url) || blank($gateway->api_key) || blank($gateway->serderid))
                    <tr>
                        <td>{{ $loop->iteration }}</td>
                        <td class="fw-medium">
                            {{ $providerLabel }}
                            @if($incomplete)
                                <i role="img" aria-label="Credentials incomplete"
                                   title="Credentials incomplete"
                                   class="icon-base ri ri-error-warning-line text-warning ms-1"></i>
                            @endif
                        </td>
                        <td><code class="small">{{ $gateway->url ?: '—' }}</code></td>
                        <td>
                            @if($gateway->serderid)
                                <span class="badge bg-label-info">{{ $gateway->serderid }}</span>
                            @else
                                <span class="text-body-secondary">—</span>
                            @endif
                        </td>
                        <td>{{ (int) $gateway->priority }}</td>
                        <td>
                            <form method="post" action="{{ route('admin.sms.toggle', $gateway) }}" class="d-inline">
                                @csrf
                                <div class="form-check form-switch custom-switch-sharp m-0">
                                    <input type="checkbox" class="form-check-input rounded-0 cursor-pointer js-auto-submit"
                                           @checked((int) $gateway->status === 1)
                                           title="{{ (int) $gateway->status === 1 ? 'Enabled' : 'Disabled' }}"
                                           aria-label="{{ (int) $gateway->status === 1 ? 'Disable' : 'Enable' }} {{ $providerLabel }}">
                                </div>
                            </form>
                        </td>
                        <td class="text-end">
                            <div class="d-inline-flex justify-content-end align-items-center gap-1">
                                <a href="{{ route('admin.sms.edit', $gateway) }}" class="btn btn-sm btn-icon btn-text-secondary"
                                   title="Edit" aria-label="Edit {{ $providerLabel }}">
                                    <i aria-hidden="true" class="icon-base ri ri-edit-line"></i>
                                </a>

                                <form method="post" action="{{ route('admin.sms.destroy', $gateway) }}" class="d-inline" id="deleteSmsGateway-{{ $gateway->id }}">
                                    @csrf
                                    <x-admin.button variant="text-danger" size="sm" shape="icon" type="button" title="Delete"
                                                    onclick="triggerDeleteModal('deleteSmsGateway-{{ $gateway->id }}')">
                                        <i aria-hidden="true" class="icon-base ri ri-delete-bin-line"></i>
                                    </x-admin.button>
                                </form>
                            </div>
                        </td>
                    </tr>
                    @empty
                    <tr>
                        <td colspan="7" class="text-center py-6">
                            <i aria-hidden="true" class="icon-base ri ri-message-2-line icon-24px text-body-secondary d-block mb-2"></i>
                            <h6 class="mb-1">No SMS gateway yet</h6>
                            <p class="text-body-secondary small mb-3">Add BulkSMSBD or SMS Bangladesh to start sending.</p>
                            <a href="{{ route('admin.sms.create') }}" class="btn btn-sm btn-primary btn-square waves-effect">
                                <i aria-hidden="true" class="ri ri-add-line me-1"></i> Add the first one
                            </a>
                        </td>
                    </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection

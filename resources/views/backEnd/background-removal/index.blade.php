@extends('backEnd.layouts.app')
@section('title', 'Background Removal')

@section('content')
@php
    $providerOn = $settings->hasProvider();
    $providerLabel = $settings->provider === 'none' ? 'No provider' : ucfirst(str_replace('_', ' ', $settings->provider));
@endphp

<div class="card rounded-0" id="bgRemovePage" data-test-url="{{ route('admin.background-removal.test') }}">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2 bg-white border-bottom py-3">
        <div>
            <h5 class="mb-0 text-uppercase fw-bold">Background Removal</h5>
            <div class="text-muted small">PHP first, provider only below {{ $settings->php_threshold }}%; the authentic original stays when every route is weak.</div>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <a href="{{ route('admin.media.create') }}" class="btn btn-outline-secondary btn-square">
                <i class="ri ri-upload-cloud-line me-1"></i> Add media
            </a>
            <a href="{{ route('admin.media.index') }}" class="btn btn-outline-secondary btn-square">
                <i class="ri ri-image-line me-1"></i> Library
            </a>
        </div>
    </div>

    <div class="card-body">
        @if(! $gdReady)
            <div class="alert alert-danger">GD is not loaded on this server, so neither the PHP route nor the previews can run.</div>
        @endif

        <div class="row g-3 mb-4">
            <div class="col-12 col-md-4">
                <div class="card h-100"><div class="card-body">
                    <div class="text-muted small text-uppercase fw-semibold">PHP engine</div>
                    <div class="fs-5 fw-bold">{{ $gdReady ? 'GD ' . $gdVersion : 'Unavailable' }}</div>
                    <div class="small text-muted">Flood fill, tolerance 32, feathered edge.</div>
                </div></div>
            </div>
            <div class="col-12 col-md-4">
                <div class="card h-100"><div class="card-body">
                    <div class="text-muted small text-uppercase fw-semibold">Quality rule</div>
                    <div class="fs-5 fw-bold">{{ $settings->php_threshold }}% removed</div>
                    <div class="small text-muted">Below this, the provider runs; its result must also clear it.</div>
                </div></div>
            </div>
            <div class="col-12 col-md-4">
                <div class="card h-100"><div class="card-body">
                    <div class="text-muted small text-uppercase fw-semibold">Fallback</div>
                    <div class="fs-5 fw-bold">{{ $providerLabel }}</div>
                    <div class="small text-muted">{{ $providerOn ? 'Configured and ready.' : 'Not configured, so PHP-only for now.' }}</div>
                </div></div>
            </div>
        </div>

        <div class="row g-4">
            <div class="col-12 col-xl-5">
                <div class="card h-100">
                    <div class="card-header"><span class="text-uppercase fw-bold">Settings</span></div>
                    <div class="card-body">
                        <form method="POST" action="{{ route('admin.background-removal.update') }}">
                            @csrf
                            <div class="form-check form-switch mb-2">
                                <input class="form-check-input" type="checkbox" id="bgEnabled" name="enabled" value="1" @checked(old('enabled', $settings->enabled))>
                                <label class="form-check-label" for="bgEnabled">Background removal is active</label>
                            </div>
                            <div class="form-check form-switch mb-3">
                                <input class="form-check-input" type="checkbox" id="bgAuto" name="auto_apply" value="1" @checked(old('auto_apply', $settings->auto_apply))>
                                <label class="form-check-label" for="bgAuto">Pre-select removal on upload screens</label>
                            </div>

                            <label for="bgThreshold" class="form-label">PHP threshold (percent removed)</label>
                            <input type="number" class="form-control mb-3" id="bgThreshold" name="php_threshold" min="30" max="95" value="{{ old('php_threshold', $settings->php_threshold) }}" required>

                            <label for="bgProvider" class="form-label">Fallback provider</label>
                            <select class="form-select mb-3" id="bgProvider" name="provider">
                                @foreach(\App\Models\BackgroundRemovalSetting::PROVIDERS as $provider)
                                    <option value="{{ $provider }}" @selected(old('provider', $settings->provider) === $provider)>{{ ucfirst(str_replace('_', ' ', $provider)) }}</option>
                                @endforeach
                            </select>

                            <label for="bgEndpoint" class="form-label">Provider endpoint</label>
                            <input type="url" class="form-control mb-3" id="bgEndpoint" name="provider_endpoint" value="{{ old('provider_endpoint', $settings->provider_endpoint) }}" placeholder="https://provider.example/v1/remove">

                            <label for="bgKey" class="form-label">Provider API key</label>
                            <input type="password" class="form-control mb-1" id="bgKey" name="provider_key" value="" autocomplete="new-password" placeholder="{{ $settings->provider_key ? 'Saved, leave blank to keep it' : 'Not set' }}">
                            <div class="form-text mb-3">Stored encrypted; never written into code.</div>

                            <label for="bgHeader" class="form-label">Auth header</label>
                            <input type="text" class="form-control mb-3" id="bgHeader" name="provider_header" value="{{ old('provider_header', $settings->provider_header) }}" placeholder="x-api-key">

                            <div class="form-check form-switch mb-3">
                                <input class="form-check-input" type="checkbox" id="bgKeep" name="keep_original" value="1" @checked(old('keep_original', $settings->keep_original))>
                                <label class="form-check-label" for="bgKeep">Keep the authentic original</label>
                            </div>

                            <button type="submit" class="btn btn-primary btn-square w-100">Save settings</button>
                        </form>
                    </div>
                </div>
            </div>

            <div class="col-12 col-xl-7">
                <div class="card mb-4">
                    <div class="card-header"><span class="text-uppercase fw-bold">Import and remove</span></div>
                    <div class="card-body">
                        <form method="POST" action="{{ route('admin.background-removal.test') }}" enctype="multipart/form-data" data-bgremove-test-form>
                            @csrf
                            <label for="bgTestImage" class="form-label">Choose one image</label>
                            <input type="file" class="form-control mb-2" id="bgTestImage" name="image" accept="image/*" required>
                            <div class="d-flex flex-wrap gap-2">
                                <button type="submit" class="btn btn-primary btn-square" @disabled(! $gdReady || ! $settings->enabled)>
                                    <i class="ri ri-magic-line me-1"></i> Test removal
                                </button>
                                <span class="text-muted small align-self-center" data-bgremove-status></span>
                            </div>
                        </form>

                        <div class="row g-3 mt-3 d-none" data-bgremove-result>
                            <div class="col-6">
                                <div class="text-muted small text-uppercase fw-semibold mb-1">Before</div>
                                <div class="border rounded bg-dark d-flex align-items-center justify-content-center" style="min-height: 180px;">
                                    <img src="" alt="Before removal" class="img-fluid" data-bgremove-before>
                                </div>
                            </div>
                            <div class="col-6">
                                <div class="text-muted small text-uppercase fw-semibold mb-1">After</div>
                                <div class="border rounded bg-dark d-flex align-items-center justify-content-center" style="min-height: 180px;">
                                    <img src="" alt="After removal" class="img-fluid" data-bgremove-after>
                                </div>
                            </div>
                            <div class="col-12">
                                <div class="alert alert-info mb-0" data-bgremove-message></div>
                            </div>
                        </div>

                        <hr class="my-4">

                        <form method="POST" action="{{ route('admin.background-removal.import') }}" enctype="multipart/form-data">
                            @csrf
                            <label for="bgImportImage" class="form-label">Or upload and store it directly in the library</label>
                            <input type="file" class="form-control mb-2" id="bgImportImage" name="image" accept="image/*" required>
                            <div class="form-check mb-2">
                                <input class="form-check-input" type="checkbox" id="bgImportWatermark" name="watermark" value="1">
                                <label class="form-check-label" for="bgImportWatermark">Also apply the watermark</label>
                            </div>
                            <button type="submit" class="btn btn-outline-primary btn-square" @disabled(! $gdReady || ! $settings->enabled)>
                                <i class="ri ri-save-line me-1"></i> Remove and store
                            </button>
                            <div class="form-text">If the result is too weak, the authentic original is stored instead.</div>
                        </form>
                    </div>
                </div>

                @if($preview)
                    <div class="card mb-4">
                        <div class="card-header"><span class="text-uppercase fw-bold">Last test</span></div>
                        <div class="card-body">
                            <div class="row g-3">
                                <div class="col-6">
                                    <img src="{{ $preview['before_url'] }}" alt="Before removal" class="img-fluid rounded border bg-dark">
                                </div>
                                <div class="col-6">
                                    <img src="{{ $preview['after_url'] }}" alt="After removal" class="img-fluid rounded border bg-dark">
                                </div>
                            </div>
                            <div class="alert alert-info mt-3 mb-0">
                                {{ $preview['message'] ?? '' }}
                                @if(!empty($preview['percent']))
                                    <strong>{{ number_format((float) $preview['percent'], 1) }}%</strong> removed by <strong>{{ $preview['route'] }}</strong>.
                                @endif
                            </div>
                        </div>
                    </div>
                @endif

                <div class="card">
                    <div class="card-header"><span class="text-uppercase fw-bold">Library images</span></div>
                    <div class="card-body">
                        @if($library->isEmpty())
                            <div class="text-muted">No images in the library yet.</div>
                        @else
                            <div class="table-responsive">
                                <table class="table align-middle mb-0">
                                    <thead><tr><th>Image</th><th>Status</th><th class="text-end">Action</th></tr></thead>
                                    <tbody>
                                        @foreach($library as $item)
                                            <tr>
                                                <td>
                                                    <div class="d-flex align-items-center gap-2">
                                                        <img src="{{ $item->url() }}" alt="{{ $item->original_name }}" class="rounded border" style="width: 48px; height: 48px; object-fit: cover;">
                                                        <span class="text-truncate small" style="max-width: 220px;">{{ $item->original_name }}</span>
                                                    </div>
                                                </td>
                                                <td class="small text-muted">
                                                    @if($item->bg_removed)
                                                        Removed {{ number_format((float) $item->bg_removed_percent, 1) }}% ({{ $item->bg_route }})
                                                    @else
                                                        Untouched
                                                    @endif
                                                </td>
                                                <td class="text-end">
                                                    <form method="POST" action="{{ route('admin.background-removal.apply', $item) }}" onsubmit="return confirm('Remove the background of this image?');">
                                                        @csrf
                                                        <button type="submit" class="btn btn-sm btn-outline-primary" @disabled(! $gdReady || ! $settings->enabled)>Remove</button>
                                                    </form>
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif
                    </div>
                </div>
            </div>
        </div>

        @if($recent->isNotEmpty())
            <div class="card mt-4">
                <div class="card-header"><span class="text-uppercase fw-bold">Recent removals</span></div>
                <div class="card-body">
                    <div class="d-flex flex-wrap gap-3">
                        @foreach($recent as $item)
                            <a href="{{ $item->url() }}" target="_blank" class="text-decoration-none">
                                <img src="{{ $item->url() }}" alt="{{ $item->original_name }}" class="rounded border bg-dark" style="width: 88px; height: 88px; object-fit: contain;">
                                <div class="small text-muted text-center mt-1">{{ number_format((float) $item->bg_removed_percent, 1) }}%</div>
                            </a>
                        @endforeach
                    </div>
                </div>
            </div>
        @endif
    </div>
</div>
@endsection

@push('js')
    <script src="{{ asset('admin/assets/js/admin-background-removal.js') }}"></script>
@endpush

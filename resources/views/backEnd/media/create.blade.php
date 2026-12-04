@extends('backEnd.layouts.app')
@section('title', 'Add Media')

@push('styles')
    <link rel="stylesheet" href="{{ asset('admin/assets/css/admin-page-media-library.css') }}" />
@endpush

@section('content')
<div class="card rounded-0">
    <div class="card-header bg-white border-bottom py-3">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
            <h5 class="mb-0 text-uppercase fw-bold">Add Media</h5>
            <a href="{{ route('admin.media.index') }}" class="btn btn-outline-secondary btn-square">
                <i class="ri ri-arrow-left-line me-1"></i> Back to library
            </a>
        </div>
    </div>

    <div class="card-body">
        <form method="POST" action="{{ route('admin.media.store') }}" enctype="multipart/form-data" id="mediaCreateForm" data-busy-form>
            @csrf

            <label for="mediaFiles" class="media-dropzone d-block border rounded p-4 text-center mb-3">
                <i class="ri ri-upload-cloud-2-line fs-2 d-block mb-2"></i>
                <span class="fw-semibold">Choose images to upload</span>
                <input type="file" id="mediaFiles" name="files[]" class="form-control mt-3" accept="image/*" multiple required>
            </label>

            @error('files')
                <span class="invalid-feedback d-block fw-semibold mb-3" role="alert"><strong>{{ $message }}</strong></span>
            @enderror

            @php($mediaCategory = old('category_id'))

            <div class="mb-3">
                <label for="mediaCategory" class="form-label">Category (optional)</label>
                <select class="form-select rounded-0 @error('category_id') is-invalid @enderror" id="mediaCategory" name="category_id">
                    <option value="">Uncategorised</option>
                    @foreach(($categories ?? []) as $category)
                        <option value="{{ $category->id }}" @selected((string) $mediaCategory === (string) $category->id)>{{ $category->name }}</option>
                    @endforeach
                </select>
                @error('category_id')
                    <span class="invalid-feedback d-block fw-semibold" role="alert"><strong>{{ $message }}</strong></span>
                @enderror
                <div class="form-text">Product pickers show this category first, then uncategorised images.</div>
            </div>

            <div class="border rounded p-3 mb-3">
                <div class="form-check form-switch">
                    <input type="checkbox" class="form-check-input" id="mediaWatermark" name="watermark" value="1"
                           @checked(\App\Models\WatermarkSetting::current()->auto_apply)>
                    <label class="form-check-label" for="mediaWatermark">Apply watermark to these uploads</label>
                </div>
                @php($bgSettings = \App\Models\BackgroundRemovalSetting::current())
                <div class="form-check form-switch mt-2">
                    <input type="checkbox" class="form-check-input" id="mediaRemoveBg" name="remove_bg" value="1"
                           @checked($bgSettings->auto_apply) @disabled(! $bgSettings->isActive())>
                    <label class="form-check-label" for="mediaRemoveBg">Remove background from these uploads</label>
                </div>
                <div class="form-text">
                    @if($bgSettings->isActive())
                        PHP removes the background first; below {{ $bgSettings->php_threshold }}% the provider runs, and if that is also weak the authentic original is stored.
                    @else
                        Background removal is switched off on the Background Removal page.
                    @endif
                </div>
            </div>

            <button type="submit" class="btn btn-primary btn-square">
                <i class="ri ri-upload-cloud-line me-1"></i> Upload to library
                <span class="spinner-border spinner-border-sm ms-1 d-none" role="status" aria-hidden="true"></span>
            </button>
        </form>
    </div>
</div>
@endsection

@push('js')
    <script src="{{ asset('admin/assets/js/admin-library.js') }}"></script>
@endpush

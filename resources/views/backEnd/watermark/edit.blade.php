@extends('backEnd.layouts.app')
@section('title', 'Watermark')

@push('styles')
    <link rel="stylesheet" href="{{ asset('admin/assets/css/admin-watermark-preview.css') }}" />
@endpush

@section('content')
@php
    $positionRows = [
        ['top-left' => 'Top left', 'top-center' => 'Top center', 'top-right' => 'Top right'],
        ['middle-left' => 'Middle left', 'middle-center' => 'Center', 'middle-right' => 'Middle right'],
        ['bottom-left' => 'Bottom left', 'bottom-center' => 'Bottom center', 'bottom-right' => 'Bottom right'],
    ];
    $currentType = old('type', $settings->type ?: ($settings->use_image ? 'image' : 'text'));
@endphp

<div class="card rounded-0" id="watermarkPage">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2 bg-white border-bottom py-3">
        <div>
            <h5 class="mb-0 text-uppercase fw-bold">Watermark</h5>
        </div>
        <a href="{{ route('admin.media.index') }}" class="btn btn-outline-secondary btn-square">
            <i class="ri ri-image-line me-1"></i> Media library
        </a>
    </div>

    <div class="card-body">
        @if(! $gdReady)
            <div class="alert alert-warning mb-4">
                GD is not loaded, so the server cannot render a preview or stamp an upload.
            </div>
        @endif

        <form method="POST" action="{{ route('admin.watermark.update') }}" enctype="multipart/form-data" id="watermarkForm">
            @csrf
            <input type="hidden" name="type" id="wmType" value="{{ $currentType }}">

            <div class="row g-4">
                <div class="col-12 col-xl-5">
                    <div class="card h-100">
                        <div class="card-header">
                            <span class="text-uppercase fw-bold">Watermark type</span>
                        </div>
                        <div class="card-body">
                            <div class="btn-group w-100 mb-4" role="group" aria-label="Watermark type" data-wm-type>
                                <button type="button" class="btn btn-outline-primary wm-type-btn {{ $currentType === 'text' ? 'active' : '' }}"
                                        data-wm-type-value="text">
                                    <i class="ri ri-text me-1"></i> Text
                                </button>
                                <button type="button" class="btn btn-outline-primary wm-type-btn {{ $currentType === 'image' ? 'active' : '' }}"
                                        data-wm-type-value="image">
                                    <i class="ri ri-image-line me-1"></i> Image
                                </button>
                            </div>

                            <div id="wmTextPanel" class="{{ $currentType === 'text' ? '' : 'd-none' }}">
                                <label for="watermarkText" class="form-label fw-semibold">Watermark text</label>
                                <input type="text" id="watermarkText" name="text" class="form-control"
                                       value="{{ old('text', $settings->text) }}" placeholder="Z Evo" maxlength="120">
                            </div>

                            <div id="wmImagePanel" class="{{ $currentType === 'image' ? '' : 'd-none' }}">
                                <label for="watermarkImage" class="form-label fw-semibold">Watermark image</label>
                                <input type="file" id="watermarkImage" name="watermark_image" class="form-control"
                                       accept="image/png,image/webp,image/gif">

                                @if($settings->image_path)
                                    <div class="d-flex align-items-center gap-2 mt-3" id="wmCurrentImage">
                                        <img src="{{ \App\Support\MediaPath::url($settings->image_path) }}"
                                             alt="Current watermark image" class="rounded border" style="max-height: 64px;">
                                        <span class="text-muted small text-break">{{ $settings->image_path }}</span>
                                    </div>
                                @endif
                            </div>
                        </div>
                    </div>
                </div>

                <div class="col-12 col-xl-7">
                    <div class="card h-100">
                        <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                            <span class="text-uppercase fw-bold">Preview</span>
                            <select id="wmSampleSelect" class="form-select w-auto" aria-label="Preview background">
                                @foreach($samples as $key => $label)
                                    <option value="{{ $key }}">{{ $label }}</option>
                                @endforeach
                                @if($latest)
                                    <option value="latest">My last uploaded image</option>
                                @endif
                            </select>
                        </div>
                        <div class="card-body">
                            <div class="border rounded bg-dark d-flex align-items-center justify-content-center overflow-hidden wm-stage">
                                <img id="wmPreviewImage" src="{{ $previewUrl ?? '' }}"
                                     class="img-fluid d-block wm-sample {{ $previewUrl ? '' : 'd-none' }}"
                                     alt="Watermark preview">
                                <div id="wmPreviewEmpty" class="text-white-50 small p-5 text-center {{ $previewUrl ? 'd-none' : '' }}">
                                    Add a text or an image above and the preview appears here.
                                </div>
                            </div>
                            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-2">
                                <span class="text-muted small" id="wmPreviewStatus">Waiting for the first poll.</span>
                                <span class="badge bg-label-secondary" id="wmPreviewType">{{ $currentType }}</span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="card mt-4">
                <div class="card-header">
                    <span class="text-uppercase fw-bold">Placement</span>
                </div>
                <div class="card-body">
                    <div class="row g-4">
                        <div class="col-12 col-lg-6">
                            <label class="form-label fw-semibold">Alignment</label>
                            <input type="hidden" name="position" id="position" value="{{ old('position', $settings->position) }}">
                            <div class="wm-position-grid mb-3">
                                @foreach($positionRows as $row)
                                    <div class="btn-group w-100" role="group">
                                        @foreach($row as $position => $label)
                                            <button type="button" class="btn btn-outline-primary wm-position-btn"
                                                    data-position="{{ $position }}" title="{{ $label }}">{{ $label }}</button>
                                        @endforeach
                                    </div>
                                @endforeach
                            </div>
                            <div class="row g-3">
                                <div class="col-6">
                                    <label for="offsetX" class="form-label">Offset X (px)</label>
                                    <input type="number" id="offsetX" name="offset_x" min="0" max="4000"
                                           value="{{ old('offset_x', $settings->offset_x) }}" class="form-control">
                                </div>
                                <div class="col-6">
                                    <label for="offsetY" class="form-label">Offset Y (px)</label>
                                    <input type="number" id="offsetY" name="offset_y" min="0" max="4000"
                                           value="{{ old('offset_y', $settings->offset_y) }}" class="form-control">
                                </div>
                            </div>
                        </div>

                        <div class="col-12 col-lg-6">
                            <label for="wmSizeRange" class="form-label d-flex justify-content-between">
                                <span class="fw-semibold">Size %</span><span id="wmSizeValue">{{ $settings->size_percent }}</span>
                            </label>
                            <input type="range" class="form-range" id="wmSizeRange" min="1" max="100" step="1"
                                   value="{{ $settings->size_percent }}">
                            <input type="number" id="sizePercent" name="size_percent" min="1" max="100"
                                   value="{{ old('size_percent', $settings->size_percent) }}" class="form-control d-none">

                            <label for="wmOpacityRange" class="form-label d-flex justify-content-between mt-3">
                                <span class="fw-semibold">Opacity %</span><span id="wmOpacityValue">{{ $settings->opacity }}</span>
                            </label>
                            <input type="range" class="form-range" id="wmOpacityRange" min="1" max="100" step="1"
                                   value="{{ $settings->opacity }}">
                            <input type="number" id="opacity" name="opacity" min="1" max="100"
                                   value="{{ old('opacity', $settings->opacity) }}" class="form-control d-none">

                            <div class="row g-3 mt-1">
                                <div class="col-6">
                                    <label for="scalingMode" class="form-label">Scaling</label>
                                    <select id="scalingMode" name="scaling_mode" class="form-select">
                                        @foreach(\App\Models\WatermarkSetting::SCALING_MODES as $mode)
                                            <option value="{{ $mode }}" @selected(old('scaling_mode', $settings->scaling_mode) === $mode)>{{ $mode }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="col-6">
                                    <label for="jpegQuality" class="form-label">JPEG quality</label>
                                    <input type="number" id="jpegQuality" name="jpeg_quality" min="10" max="100"
                                           value="{{ old('jpeg_quality', $settings->jpeg_quality) }}" class="form-control">
                                </div>
                            </div>
                        </div>
                    </div>

                    <hr class="my-4">

                    <div class="row g-3">
                        <div class="col-12 col-lg-6">
                            <div class="form-check form-switch">
                                <input type="checkbox" class="form-check-input" id="autoApply" name="auto_apply" value="1"
                                       @checked(old('auto_apply', $settings->auto_apply))>
                                <label class="form-check-label" for="autoApply">Apply automatically on upload</label>
                            </div>
                            <div class="form-check form-switch mt-2">
                                <input type="checkbox" class="form-check-input" id="backupOriginal" name="backup_original" value="1"
                                       @checked(old('backup_original', $settings->backup_original))>
                                <label class="form-check-label" for="backupOriginal">Keep the untouched original (enables restore)</label>
                            </div>
                        </div>
                        <div class="col-12 col-lg-6">
                            <label class="form-label fw-semibold">Apply to file types</label>
                            <div class="d-flex flex-wrap gap-3">
                                @foreach(\App\Models\WatermarkSetting::DEFAULT_APPLY_TYPES as $extension)
                                    <div class="form-check">
                                        <input class="form-check-input" type="checkbox" name="apply_types[]"
                                               id="applyType{{ $extension }}" value="{{ $extension }}"
                                               @checked(in_array($extension, old('apply_types', $settings->apply_types ?: \App\Models\WatermarkSetting::DEFAULT_APPLY_TYPES), true))>
                                        <label class="form-check-label text-uppercase" for="applyType{{ $extension }}">{{ $extension }}</label>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="mt-4">
                <button type="submit" class="btn btn-primary btn-square">
                    <i class="ri ri-save-line me-1"></i> Save settings
                </button>
            </div>
        </form>
    </div>
</div>
@endsection

@push('js')
    <script src="{{ asset('admin/assets/js/admin-watermark-preview.js') }}"></script>
@endpush

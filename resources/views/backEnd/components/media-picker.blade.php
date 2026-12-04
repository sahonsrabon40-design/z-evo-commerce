{{--
    The shared media picker.

    One control, reused by every admin form that stores an image. It posts the
    selected library row id (comma separated when `multiple`), not a raw path:
    the controller resolves the id through MediaStoreService, so a typed or
    forged path can never be stored.

    Usage
        <x-admin.media-picker name="image_media" label="Brand image" />
        <x-admin.media-picker name="media_ids" label="Gallery" :multiple="true" />

    Props
        name      hidden field name
        label     visible label
        multiple  allow more than one selection (comma separated ids)
        value     current value (old() wins after a failed submit)
        help      small text under the control
--}}
@props([
    'name' => 'media_id',
    'label' => 'Image',
    'multiple' => false,
    'value' => null,
    'help' => null,
    'categoryField' => null,
])

@php
    $fieldId = 'media-picker-' . \Illuminate\Support\Str::slug($name, '-');
    $current = old($name, $value);
    $isMultiple = (bool) $multiple;
    $bgRemove = \App\Models\BackgroundRemovalSetting::current();
@endphp

<div
    class="media-picker"
    data-media-picker
    data-mode="{{ $isMultiple ? 'multiple' : 'single' }}"
    data-field="#{{ $fieldId }}"
    data-selected="{{ $current }}"
    data-picker-url="{{ route('admin.media.picker') }}"
    data-upload-url="{{ route('admin.media.store') }}"
    data-media-recent="15"
    data-media-watermark="{{ \App\Models\WatermarkSetting::current()->auto_apply ? '1' : '0' }}"
    data-media-bgremove="{{ $bgRemove->auto_apply ? '1' : '0' }}"
    data-media-bgremove-active="{{ $bgRemove->isActive() ? '1' : '0' }}"
    data-category-field="{{ $categoryField }}"
    data-csrf="{{ csrf_token() }}"
>
    <label class="form-label" for="{{ $fieldId }}">{{ $label }}</label>

    <div class="input-group">
        <input
            type="text"
            id="{{ $fieldId }}"
            name="{{ $name }}"
            value="{{ $current }}"
            class="form-control rounded-0 @error($name) is-invalid @enderror"
            readonly
            placeholder="No library image selected"
        >
        <button type="button" class="btn btn-outline-primary btn-square rounded-0" data-media-picker-open>
            <i class="ri ri-image-line me-1"></i> Select from library
        </button>
        <button type="button" class="btn btn-outline-secondary btn-square rounded-0" data-media-picker-clear title="Clear selection">
            <i class="ri ri-close-line"></i>
        </button>
    </div>

    <div class="media-picker-selected d-flex flex-wrap gap-2 mt-2" data-media-picker-selected></div>

    @error($name)
        <span class="invalid-feedback d-block fw-semibold" role="alert"><strong>{{ $message }}</strong></span>
    @enderror

    @if($help)
        <div class="form-text">{{ $help }}</div>
    @endif
</div>

@once
    @push('styles')
        <link rel="stylesheet" href="{{ asset('admin/assets/css/admin-page-media-library.css') }}" />
    @endpush

    @push('js')
        <script src="{{ asset('admin/assets/js/admin-media-picker.js') }}"></script>
    @endpush
@endonce

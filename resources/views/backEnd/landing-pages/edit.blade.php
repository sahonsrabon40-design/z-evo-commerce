@extends('backEnd.layouts.app')
@section('title')
Edit Landing Page
@endsection

@section('content')

<div class="row">
  <div class="col-12">
          <div class="card rounded-0 mb-4">
        <div class="card-header d-flex justify-content-between align-items-center bg-white border-bottom py-3">
          <h5 class="mb-0 text-uppercase fw-bold">Landing Pages Edit.Blade</h5>
          <div class="d-flex align-items-center gap-2">
            <a href="{{ route('landing-pages.index') }}" class="btn btn-outline-secondary btn-square waves-effect">
              <i class="ri ri-arrow-left-line me-1"></i> Manage
            </a>
            <x-admin.button variant="primary" shape="square" ripple="true" type="submit" form="landing-pages-edit-bladeForm">
              <i class="ri ri-save-line me-1"></i> Update
            </x-admin.button>
          </div>
        </div>
      </div>

<div class="app-ecommerce">
<div class="w-100">
    <div class="row">
        <div class="col-12">
            <div class="d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center mb-3 gap-2">
                <h4 class="mb-0">Edit Landing Page</h4>
                <a href="{{ route('landing-pages.index') }}" class="btn btn-primary">Back to List</a>
            </div>

            <div class="card">
                <div class="card-body">
                    @if($errors->any())
                        <div class="alert alert-danger alert-dismissible fade show" role="alert">
                            <ul class="mb-0">
                                @foreach($errors->all() as $error)
                                    <li>{{ $error }}</li>
                                @endforeach
                            </ul>
                            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                        </div>
                    @endif

                    <form action="{{ route('landing-pages.update', $landingPage->id) }}" method="POST" class="row g-3" enctype="multipart/form-data">
                        @csrf
                        @method('PUT')

                        <div class="col-12 col-lg-8">
                            <label for="title" class="form-label">Page Title *</label>
                            <input type="text" class="form-control @error('title') is-invalid @enderror" id="title" name="title" value="{{ old('title', $landingPage->title) }}">
                            @error('title')
                                <span class="invalid-feedback" role="alert">
                                    <strong>{{ $message }}</strong>
                                </span>
                            @enderror
                        </div>

                        <div class="col-12 col-lg-4">
                            <label for="template_id" class="form-label">Template *</label>
                            <select class="form-select @error('template_id') is-invalid @enderror" id="template_id" name="template_id">
                                <option value="">Select Template</option>
                                @foreach($templates as $template)
                                    <option value="{{ $template->id }}" {{ old('template_id', $landingPage->template_id) == $template->id ? 'selected' : '' }}>
                                        {{ \App\Support\LandingTemplateVars::displayName($template) }}
                                    </option>
                                @endforeach
                            </select>
                            @error('template_id')
                                <span class="invalid-feedback" role="alert">
                                    <strong>{{ $message }}</strong>
                                </span>
                            @enderror
                        </div>

                        <!-- Template Preview Card -->
                        <div class="col-12" id="template-preview-card" style="display:none;">
                            <div class="card bg-light">
                                <div class="card-body">
                                    <h5 class="card-title">Template: <span id="preview-template-name"></span></h5>
                                    <p class="card-text text-muted" id="preview-template-description"></p>
                                    <div class="row">
                                        <div class="col-md-6">
                                            <small class="text-muted">View File:</small>
                                            <code id="preview-view-name" class="d-block mb-2"></code>
                                        </div>
                                        <div class="col-md-6 text-end">
                                            <x-admin.button variant="outline-primary" size="sm" type="button" id="btn-preview-template">
                                                <i class="fas fa-eye"></i> Preview Template
                                            </x-admin.button>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="col-12">
                            <label for="subtitle" class="form-label">Subtitle</label>
                            <input type="text" class="form-control @error('subtitle') is-invalid @enderror" id="subtitle" name="subtitle" value="{{ old('subtitle', $landingPage->subtitle) }}">
                            @error('subtitle')
                                <span class="invalid-feedback" role="alert">
                                    <strong>{{ $message }}</strong>
                                </span>
                            @enderror
                        </div>

                        <div class="col-12">
                            <label for="description" class="form-label">Description</label>
                            <textarea class="form-control @error('description') is-invalid @enderror" id="description" name="description" rows="6">{{ old('description', $landingPage->description) }}</textarea>
                            @error('description')
                                <span class="invalid-feedback" role="alert">
                                    <strong>{{ $message }}</strong>
                                </span>
                            @enderror
                        </div>

                        <div class="col-12 col-md-6">
                            <label for="cta_text" class="form-label">CTA Button Text</label>
                            <input type="text" class="form-control @error('cta_text') is-invalid @enderror" id="cta_text" name="cta_text" value="{{ old('cta_text', $landingPage->cta_text) }}">
                            @error('cta_text')
                                <span class="invalid-feedback" role="alert">
                                    <strong>{{ $message }}</strong>
                                </span>
                            @enderror
                        </div>

                        <div class="col-12 col-md-6">
                            <label for="cta_link" class="form-label">CTA Button Link</label>
                            <input type="url" class="form-control @error('cta_link') is-invalid @enderror" id="cta_link" name="cta_link" value="{{ old('cta_link', $landingPage->cta_link) }}">
                            @error('cta_link')
                                <span class="invalid-feedback" role="alert">
                                    <strong>{{ $message }}</strong>
                                </span>
                            @enderror
                        </div>

                        <div class="col-12 col-md-6">
                            <x-admin.media-picker name="image_media" label="Hero Image"
                                :value="\App\Models\MediaItem::idForPath($landingPage->image_url ?? null)" />
                        </div>

                        <div class="col-12 col-md-6">
                            <label class="form-label d-block fw-semibold">Status</label>
                            <label class="switch">
                                <input type="checkbox" id="status" name="status" {{ $landingPage->status ? 'checked' : '' }}>
                                <span class="switch-toggle-slider">
                                    <span class="switch-on"></span>
                                    <span class="switch-off"></span>
                                </span>
                            </label>
                        </div>

                        <!-- Dynamic Extra Fields Section -->
                        <div class="col-12" id="extra-fields-container">
                            <!-- Extra fields will be dynamically inserted here based on template selection -->
                        </div>

                        @php
                            $model = new App\Models\LandingPage();
                        @endphp
                        @component('backEnd.layouts.partials.collapse-card', ['title' => 'SEO Meta Tags', 'collapseId' => 'seoMetaCollapse', 'toggleText' => 'SEO'])
                            @include('backEnd.layouts.partials.seo-meta-form')
                        @endcomponent

                        <div class="col-12">
                            <div class="d-flex justify-content-end gap-2">
                                <x-admin.button variant="success" type="submit">Update</x-admin.button>
                            </div>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>

    </div>
  </div>
</div>
@endsection

@push('scripts')
<div class="d-none" data-landing-template="{{ json_encode(['configUrlTemplate' => route('landing-pages.template-config', ':id'), 'existing' => ($landingPage->extra_fields ?? [])]) }}"></div>
<script src="{{ asset('admin/assets/js/admin-page-landing-template.js') }}"></script>
@endpush

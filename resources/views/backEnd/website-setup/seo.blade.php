@extends('backEnd.layouts.app')
@section('title','Website SEO')

@section('content')
<div class="card rounded-0">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center bg-white border-bottom py-3">
        <h5 class="mb-0 text-uppercase fw-bold">Website SEO</h5>
        <div class="d-flex gap-2 align-items-center flex-wrap">
            <button type="submit" form="seoForm" class="btn btn-primary btn-square waves-effect">Submit</button>
        </div>
    </div>

    <div class="card-body">
        <form id="seoForm" action="{{ route('admin.website-setup.seo.update') }}" method="POST" enctype="multipart/form-data">
            @csrf

            @php
                $model = $settings;
            @endphp
            @component('backEnd.layouts.partials.collapse-card', ['title' => 'SEO Meta Tags', 'collapseId' => 'seoMetaCollapse', 'toggleText' => 'SEO'])
                @include('backEnd.layouts.partials.seo-meta-form')
            @endcomponent
        </form>
    </div>
</div>
@endsection

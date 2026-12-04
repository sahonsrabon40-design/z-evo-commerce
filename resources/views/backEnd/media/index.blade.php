@extends('backEnd.layouts.app')
@section('title', 'Media Library')

@push('styles')
    <link rel="stylesheet" href="{{ asset('admin/assets/css/admin-page-media-library.css') }}" />
@endpush

@section('content')
<div class="card rounded-0" id="mediaLibrary" data-destroy-base="{{ url('admin/media') }}">
    <div class="card-header bg-white border-bottom py-3">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div>
                <h5 class="mb-0 text-uppercase fw-bold">Media Library</h5>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <a href="{{ route('admin.media.create') }}" class="btn btn-primary btn-square">
                    <i class="ri ri-add-line me-1"></i> Add Media File
                </a>
                <button type="button" class="btn btn-outline-primary btn-square" id="mediaBulkSelect">
                    <i class="ri ri-checkbox-multiple-line me-1"></i> Bulk select
                </button>
                <div class="btn-group" role="group" aria-label="Library view">
                    <a href="{{ route('admin.media.index', array_merge(request()->except('view', 'page'), ['view' => 'grid'])) }}"
                       class="btn btn-outline-primary btn-square {{ $view === 'grid' ? 'active' : '' }}">Grid</a>
                    <a href="{{ route('admin.media.index', array_merge(request()->except('view', 'page'), ['view' => 'list'])) }}"
                       class="btn btn-outline-primary btn-square {{ $view === 'list' ? 'active' : '' }}">List</a>
                </div>
            </div>
        </div>
    </div>

    <div class="card-body">
        <form method="GET" action="{{ route('admin.media.index') }}" class="row g-2 align-items-end mb-4">
            <input type="hidden" name="view" value="{{ $view }}">
            <div class="col-12 col-md-4">
                <label for="mediaSearch" class="form-label">Search media</label>
                <input type="search" id="mediaSearch" name="q" value="{{ request('q') }}" class="form-control" placeholder="Search by name">
            </div>
            <div class="col-6 col-md-2">
                <label for="mediaType" class="form-label">Type</label>
                <select id="mediaType" name="type" class="form-select">
                    <option value="">All media types</option>
                    @foreach(['jpeg' => 'JPEG', 'png' => 'PNG', 'webp' => 'WebP', 'gif' => 'GIF', 'svg' => 'SVG'] as $value => $label)
                        <option value="{{ $value }}" @selected(request('type') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label for="mediaDate" class="form-label">Date</label>
                <select id="mediaDate" name="date" class="form-select">
                    <option value="">All dates</option>
                    <option value="month" @selected(request('date') === 'month')>This month</option>
                    <option value="last-month" @selected(request('date') === 'last-month')>Last month</option>
                    <option value="year" @selected(request('date') === 'year')>This year</option>
                </select>
            </div>
            <div class="col-12 col-md-4 d-flex gap-2">
                <button type="submit" class="btn btn-primary btn-square flex-grow-1">Filter</button>
                <a href="{{ route('admin.media.index', ['view' => $view]) }}" class="btn btn-outline-secondary btn-square">Reset</a>
            </div>
        </form>

        <form method="POST" action="{{ route('admin.media.bulk') }}" id="mediaBulkForm" class="card d-none mb-3 border-primary" data-busy-form>
            @csrf
            <div class="card-body py-2 d-flex flex-wrap align-items-center gap-2">
                <span class="fw-semibold me-auto"><span id="mediaBulkCount">0</span> selected</span>
                <button type="submit" class="btn btn-sm btn-outline-danger"
                        onclick="return confirm('Delete the selected images? Images still used by a form are kept.')">
                    <i class="ri ri-delete-bin-line me-1"></i> Delete selected
                    <span class="spinner-border spinner-border-sm ms-1 d-none" role="status" aria-hidden="true"></span>
                </button>
                <button type="button" class="btn btn-sm btn-outline-secondary" id="mediaBulkClear">Clear</button>
            </div>
        </form>

        @if($items->isEmpty())
            <div class="text-center text-muted py-5">
                <div class="mb-2">No media files yet.</div>
                <a href="{{ route('admin.media.create') }}" class="btn btn-primary btn-square">
                    Add Media File
                </a>
            </div>
        @elseif($view === 'list')
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead>
                        <tr>
                            <th scope="col" style="width: 40px;">
                                <input class="form-check-input" type="checkbox" id="mediaSelectAll" aria-label="Select all media">
                            </th>
                            <th scope="col" style="width: 72px;">File</th>
                            <th scope="col">Name</th>
                            <th scope="col">Size</th>
                            <th scope="col">Dimensions</th>
                            <th scope="col">Source</th>
                            <th scope="col">Uploaded</th>
                            <th scope="col" class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($items as $item)
                            <tr @include('backEnd.media.partials.item-data', ['item' => $item])>
                                <td>
                                    <input class="form-check-input media-select-box" type="checkbox" value="{{ $item->id }}"
                                           data-media-select aria-label="Select {{ $item->original_name }}">
                                </td>
                                <td>
                                    <img src="{{ $item->url() }}" alt="{{ $item->original_name }}" class="rounded border media-thumb"
                                         data-media-open loading="lazy" style="width: 48px; height: 48px; object-fit: cover;">
                                </td>
                                <td class="text-break">
                                    <button type="button" class="btn btn-link p-0 text-start" data-media-open>{{ $item->original_name }}</button>
                                </td>
                                <td>{{ $item->humanSize() }}</td>
                                <td>{{ $item->dimensions() }}</td>
                                <td class="text-muted small">{{ $item->source ?: 'Upload' }}</td>
                                <td>{{ \Illuminate\Support\Carbon::parse($item->created_at)->format('d M Y') }}</td>
                                <td class="text-end">
                                    <button type="button" class="btn btn-sm btn-outline-secondary" data-media-open>View</button>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <div class="media-library-grid">
                @foreach($items as $item)
                    <div class="card media-library-card h-100" @include('backEnd.media.partials.item-data', ['item' => $item])>
                        <div class="position-relative media-tile-wrap">
                            <img src="{{ $item->url() }}" alt="{{ $item->original_name }}" class="card-img-top media-tile-img"
                                 data-media-open loading="lazy">
                            <div class="form-check position-absolute top-0 start-0 m-2 media-select-wrap">
                                <input class="form-check-input media-select-box" type="checkbox" value="{{ $item->id }}"
                                       data-media-select aria-label="Select {{ $item->original_name }}">
                            </div>
                        </div>
                        <div class="card-body p-2">
                            <div class="small fw-semibold text-truncate" title="{{ $item->original_name }}">{{ $item->original_name }}</div>
                            <div class="text-muted small">{{ $item->dimensions() }} &middot; {{ $item->humanSize() }}</div>
                        </div>
                    </div>
                @endforeach
            </div>
        @endif

        @if($items->isNotEmpty())
            <div class="mt-4">{{ $items->links() }}</div>
        @endif
    </div>
</div>

{{-- Attachment details: WordPress-shaped panel with File URL and editable fields. --}}
<div class="offcanvas offcanvas-end" tabindex="-1" id="mediaDetails" aria-labelledby="mediaDetailsLabel" style="width: 460px;">
    <div class="offcanvas-header border-bottom">
        <h5 class="offcanvas-title text-truncate" id="mediaDetailsLabel">Attachment details</h5>
        <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="Close"></button>
    </div>
    <div class="offcanvas-body">
        <img id="mediaDetailsImage" src="" class="img-fluid rounded border mb-3 w-100" alt="Selected media">

        <label for="mediaDetailsFileUrl" class="form-label fw-semibold">File URL</label>
        <div class="input-group mb-3">
            <input type="text" id="mediaDetailsFileUrl" class="form-control" readonly>
            <button type="button" class="btn btn-outline-secondary" id="mediaDetailsCopy">Copy</button>
        </div>

        <dl class="row small mb-3">
            <dt class="col-5">File name</dt>
            <dd class="col-7 text-break" id="mediaDetailsName"></dd>
            <dt class="col-5">File type</dt>
            <dd class="col-7" id="mediaDetailsMime"></dd>
            <dt class="col-5">Dimensions</dt>
            <dd class="col-7" id="mediaDetailsDimensions"></dd>
            <dt class="col-5">File size</dt>
            <dd class="col-7" id="mediaDetailsSize"></dd>
            <dt class="col-5">Uploaded</dt>
            <dd class="col-7" id="mediaDetailsDate"></dd>
            <dt class="col-5">Source</dt>
            <dd class="col-7" id="mediaDetailsSource"></dd>
        </dl>

        <form method="POST" action="" id="mediaDetailsForm">
            @csrf
            <div class="mb-3">
                <label for="mediaDetailsTitle" class="form-label">Title</label>
                <input type="text" class="form-control" id="mediaDetailsTitle" name="title">
            </div>
            <div class="mb-3">
                <label for="mediaDetailsAlt" class="form-label">Alt text</label>
                <input type="text" class="form-control" id="mediaDetailsAlt" name="alt_text">
            </div>
            <div class="mb-3">
                <label for="mediaDetailsCaption" class="form-label">Caption</label>
                <input type="text" class="form-control" id="mediaDetailsCaption" name="caption">
            </div>
            <div class="mb-3">
                <label for="mediaDetailsDescription" class="form-label">Description</label>
                <textarea class="form-control" id="mediaDetailsDescription" name="description" rows="3"></textarea>
            </div>
            <div class="d-flex gap-2 mb-3">
                <button type="submit" class="btn btn-primary btn-square flex-grow-1">Save details</button>
                <button type="button" class="btn btn-outline-secondary btn-square" id="mediaDetailsPreview">View</button>
            </div>
        </form>

        <form method="POST" action="" id="mediaDetailsDeleteForm"
              onsubmit="return confirm('Delete this image? If a form still uses it, it is kept.')">
            @csrf
            <button type="submit" class="btn btn-outline-danger w-100">
                <i class="ri ri-delete-bin-line me-1"></i> Delete permanently
            </button>
        </form>
    </div>
</div>

<div class="modal fade" id="mediaFullModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="mediaFullTitle">Image</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body text-center p-0 bg-dark">
                <img id="mediaFullImage" src="" class="img-fluid" alt="Full image">
            </div>
        </div>
    </div>
</div>
@endsection

@push('js')
    <script src="{{ asset('admin/assets/js/admin-library.js') }}"></script>
@endpush

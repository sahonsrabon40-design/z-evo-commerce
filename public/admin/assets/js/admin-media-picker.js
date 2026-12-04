/*
 * Shared media picker modal: Library tab (searchable grid) and Upload tab.
 * One dialog is built on first open and reused by every picker on the page.
 * It writes the chosen media row ids into the form's hidden input; the
 * controller resolves ids to stored paths, so a forged path cannot be saved.
 */
(function () {
  'use strict';

  var modal = null;
  var modalEl = null;
  var active = null;
  var selected = [];
  var state = { q: '', type: '' };

  function csrf() {
    var meta = document.querySelector('meta[name="csrf-token"]');
    return meta ? meta.getAttribute('content') : '';
  }

  /**
   * The form field named by data-category-field, when it has a value.
   * The product form points this at its #category_id select; other forms
   * leave it empty and keep the global library view.
   */
  function categoryField() {
    if (!active) {
      return null;
    }

    var selector = active.getAttribute('data-category-field');
    if (!selector) {
      return null;
    }

    var field = document.querySelector(selector);
    if (!field || !field.value) {
      return null;
    }

    return field;
  }

  function escapeHtml(value) {
    return String(value == null ? '' : value)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#039;');
  }

  function buildModal() {
    if (modal) {
      return modal;
    }

    var wrapper = document.createElement('div');
    wrapper.className = 'modal fade';
    wrapper.id = 'mediaPickerModal';
    wrapper.tabIndex = -1;
    wrapper.setAttribute('aria-hidden', 'true');
    wrapper.innerHTML =
      '<div class="modal-dialog modal-xl modal-dialog-scrollable">' +
        '<div class="modal-content">' +
          '<div class="modal-header">' +
            '<h5 class="modal-title">Media Library <span class="badge bg-label-secondary ms-1" data-media-limit-label>Last 15</span></h5>' +
            '<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>' +
          '</div>' +
          '<div class="modal-body">' +
            '<ul class="nav nav-tabs mb-3" role="tablist">' +
              '<li class="nav-item" role="presentation">' +
                '<button type="button" class="nav-link active" data-media-tab="library">Library</button>' +
              '</li>' +
              '<li class="nav-item" role="presentation">' +
                '<button type="button" class="nav-link" data-media-tab="upload">Upload new</button>' +
              '</li>' +
            '</ul>' +
            '<div data-media-pane="library">' +
              '<div class="small text-muted mb-2 d-none" data-media-category-hint></div>' +
              '<div class="row g-3 mb-3">' +
                '<div class="col-12 col-md-6">' +
                  '<input type="search" class="form-control" data-media-search placeholder="Search by file name">' +
                '</div>' +
                '<div class="col-6 col-md-3">' +
                  '<select class="form-select" data-media-type>' +
                    '<option value="">All types</option>' +
                    '<option value="jpeg">JPEG</option>' +
                    '<option value="png">PNG</option>' +
                    '<option value="webp">WebP</option>' +
                    '<option value="gif">GIF</option>' +
                    '<option value="svg">SVG</option>' +
                  '</select>' +
                '</div>' +
                '<div class="col-6 col-md-3">' +
                  '<button type="button" class="btn btn-primary w-100" data-media-search-go>Search</button>' +
                '</div>' +
              '</div>' +
              '<div class="media-picker-grid" data-media-grid></div>' +
              '<div class="media-picker-empty text-center text-muted py-4 d-none" data-media-empty>No images match this filter.</div>' +
            '</div>' +
            '<div class="d-none" data-media-pane="upload">' +
              '<div class="border rounded p-3">' +
                '<label class="form-label" for="mediaPickerUpload">Images</label>' +
                '<input type="file" id="mediaPickerUpload" class="form-control" data-media-upload-input accept="image/*" multiple>' +
                '<div class="form-text">JPEG, PNG, GIF, WebP or SVG, up to 8 MB each.</div>' +
                '<div class="form-check form-switch mt-3">' +
                  '<input type="checkbox" class="form-check-input" id="mediaPickerWatermark" data-media-upload-watermark value="1">' +
                  '<label class="form-check-label" for="mediaPickerWatermark">Apply watermark to these uploads</label>' +
                '</div>' +
                '<div class="form-check form-switch mt-2 d-none" data-media-upload-bgremove-wrap>' +
                  '<input type="checkbox" class="form-check-input" id="mediaPickerBgRemove" data-media-upload-bgremove value="1">' +
                  '<label class="form-check-label" for="mediaPickerBgRemove">Remove background from these uploads</label>' +
                '</div>' +
                '<button type="button" class="btn btn-primary mt-3" data-media-upload-go>Upload</button>' +
                '<div class="small text-muted mt-2" data-media-upload-status></div>' +
              '</div>' +
            '</div>' +
          '</div>' +
          '<div class="modal-footer">' +
            '<span class="text-muted small me-auto" data-media-count>0 selected</span>' +
            '<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>' +
            '<button type="button" class="btn btn-primary" data-media-confirm>Use selected</button>' +
          '</div>' +
        '</div>' +
      '</div>';

    document.body.appendChild(wrapper);
    modal = new bootstrap.Modal(wrapper);
    modalEl = wrapper;

    wrapper.querySelectorAll('[data-media-tab]').forEach(function (button) {
      button.addEventListener('click', function () {
        switchTab(button.getAttribute('data-media-tab'));
      });
    });

    wrapper.querySelector('[data-media-search-go]').addEventListener('click', function () {
      state.q = wrapper.querySelector('[data-media-search]').value || '';
      state.type = wrapper.querySelector('[data-media-type]').value || '';
      load();
    });

    wrapper.querySelector('[data-media-search]').addEventListener('keydown', function (event) {
      if (event.key === 'Enter') {
        event.preventDefault();
        wrapper.querySelector('[data-media-search-go]').click();
      }
    });

    wrapper.querySelector('[data-media-upload-go]').addEventListener('click', upload);
    wrapper.querySelector('[data-media-confirm]').addEventListener('click', confirmSelection);

    wrapper.querySelectorAll('[data-bs-dismiss="modal"]').forEach(function (button) {
      button.addEventListener('click', function () { modal.hide(); });
    });

    return modal;
  }

  function switchTab(name) {
    if (!modalEl) {
      return;
    }

    modalEl.querySelectorAll('[data-media-tab]').forEach(function (button) {
      button.classList.toggle('active', button.getAttribute('data-media-tab') === name);
    });

    modalEl.querySelectorAll('[data-media-pane]').forEach(function (pane) {
      pane.classList.toggle('d-none', pane.getAttribute('data-media-pane') !== name);
    });
  }

  function load() {
    if (!active || !modal) {
      return;
    }

    var url = new URL(active.getAttribute('data-picker-url'), window.location.origin);
    url.searchParams.set('q', state.q);
    url.searchParams.set('type', state.type);
    url.searchParams.set('limit', active.getAttribute('data-media-recent') || '15');

    var category = categoryField();
    if (category) {
      url.searchParams.set('category_id', category.value);
    }

    url.searchParams.set('_', Date.now());

    fetch(url.toString(), { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
      .then(function (response) { return response.json(); })
      .then(function (payload) { render(payload.items || []); })
      .catch(function () { render([]); });
  }

  function render(items) {
    var grid = modalEl.querySelector('[data-media-grid]');
    var empty = modalEl.querySelector('[data-media-empty]');
    grid.innerHTML = '';

    items.forEach(function (item) {
      var card = document.createElement('button');
      card.type = 'button';
      card.className = 'media-picker-item';
      card.setAttribute('data-id', item.id);
      card.innerHTML =
        '<img src="' + escapeHtml(item.url) + '" alt="' + escapeHtml(item.name) + '" loading="lazy">' +
        '<span class="media-picker-item-name">' + escapeHtml(item.name) + '</span>' +
        '<span class="media-picker-item-meta">' + escapeHtml(item.width + ' x ' + item.height) + ' - ' + escapeHtml(item.human_size) + '</span>';

      if (selected.indexOf(String(item.id)) !== -1) {
        card.classList.add('is-selected');
      }

      card.addEventListener('click', function () { toggle(item, card); });
      grid.appendChild(card);
    });

    empty.classList.toggle('d-none', items.length > 0);
    updateCount();
  }

  function toggle(item, card) {
    var id = String(item.id);

    if (active.getAttribute('data-mode') === 'single') {
      selected = selected.indexOf(id) === -1 ? [id] : [];
      modalEl.querySelectorAll('.media-picker-item').forEach(function (node) {
        node.classList.remove('is-selected');
      });
    } else {
      var index = selected.indexOf(id);
      if (index === -1) {
        selected.push(id);
      } else {
        selected.splice(index, 1);
      }
    }

    card.classList.toggle('is-selected', selected.indexOf(id) !== -1);
    updateCount();
  }

  function updateCount() {
    if (modalEl) {
      modalEl.querySelector('[data-media-count]').textContent = selected.length + ' selected';
    }
  }

  function upload() {
    var input = modalEl.querySelector('[data-media-upload-input]');
    var status = modalEl.querySelector('[data-media-upload-status]');

    if (!input.files || input.files.length === 0) {
      status.textContent = 'Choose at least one image first.';
      return;
    }

    var form = new FormData();
    Array.prototype.forEach.call(input.files, function (file) {
      form.append('files[]', file);
    });
    form.append('_token', csrf());

    var watermark = modalEl.querySelector('[data-media-upload-watermark]');
    if (watermark && watermark.checked) {
      form.append('watermark', '1');
    }

    var bgRemove = modalEl.querySelector('[data-media-upload-bgremove]');
    if (bgRemove && bgRemove.checked) {
      form.append('remove_bg', '1');
    }

    var category = categoryField();
    if (category) {
      form.append('category_id', category.value);
    }

    status.textContent = 'Uploading ' + input.files.length + ' image(s)...';

    fetch(active.getAttribute('data-upload-url'), {
      method: 'POST',
      body: form,
      headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrf() },
      credentials: 'same-origin'
    })
      .then(function (response) {
        if (!response.ok) {
          throw new Error('Upload failed');
        }
        return response.json();
      })
      .then(function (payload) {
        status.textContent = payload.message || 'Uploaded.';

        var ids = (payload.items || []).map(function (item) { return String(item.id); });

        if (active.getAttribute('data-mode') === 'single') {
          // A single picker stores one id: keep the last uploaded image.
          selected = ids.length ? [ids[ids.length - 1]] : selected;
        } else {
          ids.forEach(function (id) {
            if (selected.indexOf(id) === -1) {
              selected.push(id);
            }
          });
        }

        input.value = '';
        switchTab('library');
        load();
      })
      .catch(function () {
        status.textContent = 'Upload failed. Check file type and size (max 8 MB).';
      });
  }

  function confirmSelection() {
    if (!active) {
      return;
    }

    var field = document.querySelector(active.getAttribute('data-field'));
    if (field) {
      field.value = selected.join(',');
      field.dispatchEvent(new Event('change', { bubbles: true }));
    }

    renderPreview(active, selected);
    modal.hide();
  }

  function renderPreview(container, ids) {
    var target = container.querySelector('[data-media-picker-selected]');
    if (!target) {
      return;
    }

    target.innerHTML = '';

    ids.forEach(function (id) {
      var img = document.createElement('img');
      img.src = '/admin/media/' + encodeURIComponent(id) + '/preview';
      img.alt = 'Selected image ' + id;
      img.className = 'media-picker-thumb';
      target.appendChild(img);
    });
  }

  function open(container) {
    active = container;
    buildModal();

    var field = document.querySelector(container.getAttribute('data-field'));
    var current = field ? String(field.value || '') : (container.getAttribute('data-selected') || '');
    selected = current.split(',').map(function (id) { return id.trim(); }).filter(Boolean);

    state = { q: '', type: '' };
    modalEl.querySelector('[data-media-search]').value = '';
    modalEl.querySelector('[data-media-type]').value = '';
    modalEl.querySelector('[data-media-upload-status]').textContent = '';

    var limit = container.getAttribute('data-media-recent') || '15';
    var limitLabel = modalEl.querySelector('[data-media-limit-label]');
    if (limitLabel) {
      limitLabel.textContent = 'Last ' + limit;
    }

    var watermark = modalEl.querySelector('[data-media-upload-watermark]');
    if (watermark) {
      watermark.checked = container.getAttribute('data-media-watermark') === '1';
    }

    var bgWrap = modalEl.querySelector('[data-media-upload-bgremove-wrap]');
    if (bgWrap) {
      bgWrap.classList.toggle('d-none', container.getAttribute('data-media-bgremove-active') !== '1');
    }

    var bgRemove = modalEl.querySelector('[data-media-upload-bgremove]');
    if (bgRemove) {
      bgRemove.checked = container.getAttribute('data-media-bgremove') === '1';
    }

    var category = categoryField();
    var hint = modalEl.querySelector('[data-media-category-hint]');

    if (hint) {
      if (category) {
        var label = category.options && category.selectedIndex >= 0
          ? category.options[category.selectedIndex].text
          : '';
        hint.textContent = 'Category: ' + label + ' first, then uncategorised images.';
        hint.classList.remove('d-none');
      } else {
        hint.textContent = '';
        hint.classList.add('d-none');
      }
    }

    switchTab('library');
    load();
    modal.show();
  }

  document.addEventListener('click', function (event) {
    var opener = event.target.closest('[data-media-picker-open]');

    if (opener) {
      event.preventDefault();
      open(opener.closest('[data-media-picker]'));
      return;
    }

    var clear = event.target.closest('[data-media-picker-clear]');

    if (clear) {
      event.preventDefault();
      var container = clear.closest('[data-media-picker]');
      var field = document.querySelector(container.getAttribute('data-field'));

      if (field) {
        field.value = '';
        field.dispatchEvent(new Event('change', { bubbles: true }));
      }

      renderPreview(container, []);
    }
  });

  function initPreviews() {
    document.querySelectorAll('[data-media-picker]').forEach(function (container) {
      var field = document.querySelector(container.getAttribute('data-field'));
      var value = field ? String(field.value || '') : (container.getAttribute('data-selected') || '');
      var ids = value.split(',').map(function (id) { return id.trim(); }).filter(Boolean);

      renderPreview(container, ids);
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initPreviews);
  } else {
    initPreviews();
  }
})();

/*
 * Media Library page.
 *
 * Grid/list tiles open the attachment-details offcanvas (File URL plus the
 * WordPress title/alt/caption/description fields), Ctrl/Cmd/Shift selects
 * instead of opening, the Bulk select button reveals the selection boxes, and
 * the Add Media File panel accepts drag and drop. Plain DOM; Bootstrap is
 * already on the page.
 */
(function () {
  'use strict';

  var root = document.getElementById('mediaLibrary');

  if (!root) {
    return;
  }

  var destroyBase = root.getAttribute('data-destroy-base') || '/admin/media';
  var selected = new Set();
  var lastIndex = null;

  function boxes() {
    return Array.prototype.slice.call(root.querySelectorAll('[data-media-select]'));
  }

  function refresh() {
    boxes().forEach(function (box) {
      box.checked = selected.has(box.value);
    });

    var bar = document.getElementById('mediaBulkForm');
    var count = document.getElementById('mediaBulkCount');

    if (count) {
      count.textContent = selected.size;
    }

    if (bar) {
      bar.classList.toggle('d-none', selected.size === 0);
    }
  }

  function toggle(box, event) {
    var all = boxes();
    var index = all.indexOf(box);

    if (event && event.shiftKey && lastIndex !== null && lastIndex >= 0) {
      var start = Math.min(lastIndex, index);
      var end = Math.max(lastIndex, index);

      for (var i = start; i <= end; i++) {
        if (box.checked) {
          selected.add(all[i].value);
        } else {
          selected.delete(all[i].value);
        }
      }
    } else if (box.checked) {
      selected.add(box.value);
    } else {
      selected.delete(box.value);
    }

    lastIndex = index;
    refresh();
  }

  function itemFor(element) {
    return element.closest('[data-media-id]');
  }

  function openDetails(item) {
    if (!item) {
      return;
    }

    var data = item.dataset;
    var panel = document.getElementById('mediaDetails');

    document.getElementById('mediaDetailsImage').src = data.mediaUrl;
    document.getElementById('mediaDetailsName').textContent = data.mediaName;
    document.getElementById('mediaDetailsDimensions').textContent = data.mediaDimensions;
    document.getElementById('mediaDetailsSize').textContent = data.mediaSize;
    document.getElementById('mediaDetailsMime').textContent = data.mediaMime || 'image';
    document.getElementById('mediaDetailsDate').textContent = data.mediaDate;
    document.getElementById('mediaDetailsSource').textContent = data.mediaSource || 'Upload';
    document.getElementById('mediaDetailsFileUrl').value = data.mediaUrl;

    document.getElementById('mediaDetailsTitle').value = data.mediaTitle || '';
    document.getElementById('mediaDetailsAlt').value = data.mediaAlt || '';
    document.getElementById('mediaDetailsCaption').value = data.mediaCaption || '';
    document.getElementById('mediaDetailsDescription').value = data.mediaDescription || '';

    document.getElementById('mediaDetailsForm').action = data.mediaDetailsUrl;
    document.getElementById('mediaDetailsDeleteForm').action = destroyBase + '/' + data.mediaId + '/delete';

    bootstrap.Offcanvas.getOrCreateInstance(panel).show();
  }

  function copyUrl(url) {
    if (!url) {
      return;
    }

    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(url);
      return;
    }

    var helper = document.createElement('textarea');
    helper.value = url;
    document.body.appendChild(helper);
    helper.select();
    document.execCommand('copy');
    helper.remove();
  }

  root.addEventListener('change', function (event) {
    var box = event.target.closest('[data-media-select]');

    if (box) {
      toggle(box, event);
      return;
    }

    if (event.target.id === 'mediaSelectAll') {
      selected.clear();

      if (event.target.checked) {
        boxes().forEach(function (item) {
          selected.add(item.value);
        });
      }

      refresh();
    }
  });

  function selectFromTile(item, event) {
    var box = item ? item.querySelector('[data-media-select]') : null;

    if (!box || box.disabled) {
      return;
    }

    box.checked = !selected.has(box.value);
    toggle(box, event);
  }

  root.addEventListener('click', function (event) {
    var copy = event.target.closest('[data-media-copy]');

    if (copy) {
      copyUrl(itemFor(copy).getAttribute('data-media-url'));
      return;
    }

    var opener = event.target.closest('[data-media-open]');

    if (opener) {
      event.preventDefault();

      // WordPress habit: Ctrl/Cmd or Shift on a tile selects instead of opening.
      if (event.ctrlKey || event.metaKey || event.shiftKey) {
        selectFromTile(itemFor(opener), event);
        return;
      }

      openDetails(itemFor(opener));
    }
  });

  var bulkSelect = document.getElementById('mediaBulkSelect');

  if (bulkSelect) {
    bulkSelect.addEventListener('click', function () {
      var on = root.classList.toggle('is-bulk');
      bulkSelect.classList.toggle('active', on);

      if (on) {
        refresh();
      }
    });
  }

  var bulkForm = document.getElementById('mediaBulkForm');

  if (bulkForm) {
    bulkForm.addEventListener('submit', function () {
      bulkForm.querySelectorAll('input[name="ids[]"]').forEach(function (node) {
        node.remove();
      });

      selected.forEach(function (id) {
        var input = document.createElement('input');
        input.type = 'hidden';
        input.name = 'ids[]';
        input.value = id;
        bulkForm.appendChild(input);
      });
    });
  }

  var clear = document.getElementById('mediaBulkClear');

  if (clear) {
    clear.addEventListener('click', function () {
      selected.clear();
      lastIndex = null;

      var selectAll = document.getElementById('mediaSelectAll');

      if (selectAll) {
        selectAll.checked = false;
      }

      refresh();
    });
  }

  var detailsCopy = document.getElementById('mediaDetailsCopy');

  if (detailsCopy) {
    detailsCopy.addEventListener('click', function () {
      copyUrl(document.getElementById('mediaDetailsFileUrl').value);
    });
  }

  var detailsPreview = document.getElementById('mediaDetailsPreview');

  if (detailsPreview) {
    detailsPreview.addEventListener('click', function () {
      document.getElementById('mediaFullImage').src = document.getElementById('mediaDetailsImage').getAttribute('src');
      document.getElementById('mediaFullTitle').textContent = document.getElementById('mediaDetailsName').textContent;
      bootstrap.Modal.getOrCreateInstance(document.getElementById('mediaFullModal')).show();
    });
  }

  // Add Media File: click the drop zone or drop files on it.
  var dropzone = document.getElementById('mediaDropzone');
  var fileInput = document.getElementById('mediaFiles');
  var fileList = document.getElementById('mediaFileList');

  function describeFiles(files) {
    if (!fileList) {
      return;
    }

    if (!files || files.length === 0) {
      fileList.textContent = 'No files chosen yet.';
      return;
    }

    fileList.textContent = Array.prototype.map.call(files, function (file) {
      return file.name;
    }).join(', ');
  }

  if (dropzone && fileInput) {
    fileInput.addEventListener('change', function () {
      describeFiles(fileInput.files);
    });

    ['dragenter', 'dragover'].forEach(function (name) {
      dropzone.addEventListener(name, function (event) {
        event.preventDefault();
        dropzone.classList.add('border-primary');
      });
    });

    ['dragleave', 'drop'].forEach(function (name) {
      dropzone.addEventListener(name, function (event) {
        event.preventDefault();
        dropzone.classList.remove('border-primary');
      });
    });

    dropzone.addEventListener('drop', function (event) {
      if (!event.dataTransfer || !event.dataTransfer.files.length) {
        return;
      }

      fileInput.files = event.dataTransfer.files;
      describeFiles(fileInput.files);
    });
  }
})();

/*
 * Busy state for long-running forms (bulk delete, upload): lock the submit
 * button, show a spinner and change the label while the request is in flight.
 * The form element carries data-busy-form; the page may provide
 * data-busy-label on the form.
 */
(function () {
  'use strict';

  document.addEventListener('submit', function (event) {
    var form = event.target.closest('[data-busy-form]');

    if (!form || form.getAttribute('data-busy') === '1') {
      return;
    }

    form.setAttribute('data-busy', '1');

    var label = form.getAttribute('data-busy-label') || 'Working...';

    form.querySelectorAll('button[type="submit"]').forEach(function (button) {
      button.disabled = true;
      button.insertAdjacentHTML(
        'afterbegin',
        '<span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span>'
      );

      var text = button.querySelector('[data-busy-text]');
      if (text) {
        text.textContent = label;
      }
    });
  });
})();

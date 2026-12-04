@php
    $template = $template ?? null;
    $channels = old('channels', $template ? $template->channelList() : ['database']);
    $channels = is_array($channels) ? $channels : ['database'];
    $variablesValue = old('variables', $template ? implode(', ', $template->variableList()) : '');
    $suggestedVariables = [
        'site_name', 'support_phone',
        'customer_name', 'customer_phone',
        'order_number', 'order_total', 'order_status',
        'payment_method', 'payment_status',
        'courier', 'tracking_number', 'support_note',
    ];
@endphp

<div class="mb-3">
  <label class="form-label" for="tplType">Template type</label>
  <select id="tplType" class="form-select">
    <option value="notification">Notification</option>
    <option value="sms" @selected(in_array('sms', $channels, true) && ! in_array('database', $channels, true) && ! in_array('mail', $channels, true))>SMS</option>
  </select>
  <div class="form-text">SMS turns on the SMS channel only.</div>
</div>

<div class="mb-3">
  <label class="form-label" for="tplEventKey">Event key</label>
  <input type="text" id="tplEventKey" name="event_key" class="form-control font-monospace"
         list="notification-event-keys"
         value="{{ old('event_key', $template?->event_key ?? '') }}"
         placeholder="e.g. order.shipped">
  <datalist id="notification-event-keys">
    @foreach(\App\Support\NotificationTemplateCatalog::all() as $catalogKey => $definition)
      <option value="{{ $catalogKey }}">{{ $definition['name'] }}</option>
    @endforeach
  </datalist>
</div>

<div class="mb-3">
  <label class="form-label" for="tplDescription">Description</label>
  <input type="text" id="tplDescription" name="description" class="form-control"
         value="{{ old('description', $template?->description ?? '') }}"
         placeholder="When and to whom this notification is sent">
</div>

<div class="row">
  <div class="col-md-6 mb-3">
    <label class="form-label" for="tplName">Name</label>
    <input type="text" id="tplName" name="name" class="form-control"
           value="{{ old('name', $template?->name ?? '') }}">
  </div>
  <div class="col-md-6 mb-3">
    <label class="form-label" for="tplTitle">Title</label>
    <input type="text" id="tplTitle" name="title" class="form-control"
           value="{{ old('title', $template?->title ?? '') }}">
  </div>
</div>

<div class="mb-3">
  <label class="form-label" for="tplBody">Body</label>
  <input type="hidden" id="tplBody" name="body" value="{{ old('body', $template?->body ?? '') }}">
  <div id="tpl-body-editor"
       class="js-quill-editor notification-body-editor"
       data-quill-theme="snow"
       data-quill-toolbar-preset="full"
       data-quill-target="#tplBody"
       data-quill-placeholder="Write the notification body. Variables like {customer_name} are replaced on send."
       data-quill-initial-html="{{ e((string) old('body', $template?->body ?? '')) }}"></div>
</div>

<div class="mb-3">
  <label class="form-label d-block">Channels</label>
  <div class="form-check form-check-inline">
    <input class="form-check-input" type="checkbox" name="channels[]" id="channelDatabase" value="database"
           @checked(in_array('database', $channels, true))>
    <label class="form-check-label" for="channelDatabase">In-app inbox</label>
  </div>
  <div class="form-check form-check-inline">
    <input class="form-check-input" type="checkbox" name="channels[]" id="channelMail" value="mail"
           @checked(in_array('mail', $channels, true))>
    <label class="form-check-label" for="channelMail">Email</label>
  </div>
  <div class="form-check form-check-inline">
    <input class="form-check-input" type="checkbox" name="channels[]" id="channelSms" value="sms"
           @checked(in_array('sms', $channels, true))>
    <label class="form-check-label" for="channelSms">SMS</label>
  </div>
</div>

<div class="mb-3">
  <label class="form-label" for="tplVariables">Variables</label>
  {{-- The admin picks names from the chips; the stored value stays the same
       comma list the controller already parses. --}}
  <input type="hidden" id="tplVariables" name="variables" value="{{ $variablesValue }}">
  <div class="d-flex flex-wrap gap-2" aria-label="Insert a variable into the body">
    @foreach($suggestedVariables as $variable)
      <button type="button" class="btn btn-sm btn-outline-secondary btn-square waves-effect"
              data-insert-variable="{{ $variable }}">{{ '{' . $variable . '}' }}</button>
    @endforeach
  </div>
  <div class="form-text">Click a variable to insert it at the cursor in the body.</div>
</div>

<div class="form-check mb-3">
  <input class="form-check-input" type="checkbox" name="is_active" id="is_active"
         @checked(old('is_active', $template?->is_active ?? true))>
  <label class="form-check-label" for="is_active">Active</label>
</div>

@push('script')
<script>
(function () {
  'use strict';

  var editorEl = document.getElementById('tpl-body-editor');
  var bodyInput = document.getElementById('tplBody');
  var variablesInput = document.getElementById('tplVariables');

  function rememberVariable(name) {
    if (!variablesInput) return;
    var current = variablesInput.value.split(',').map(function (item) {
      return item.trim();
    }).filter(Boolean);
    if (current.indexOf(name) === -1) current.push(name);
    variablesInput.value = current.join(', ');
  }

  function insertToken(token) {
    var quill = editorEl && editorEl.__quill;
    if (!quill) {
      if (bodyInput) bodyInput.value += token;
      return;
    }
    var range = quill.getSelection(true) || { index: quill.getLength() };
    quill.insertText(range.index, token, 'user');
    quill.setSelection(range.index + token.length, 0);
    if (bodyInput) bodyInput.value = quill.root.innerHTML;
  }

  document.querySelectorAll('[data-insert-variable]').forEach(function (chip) {
    chip.addEventListener('click', function () {
      var name = chip.getAttribute('data-insert-variable');
      insertToken('{' + name + '}');
      rememberVariable(name);
    });
  });

  var type = document.getElementById('tplType');
  var sms = document.getElementById('channelSms');
  if (type && sms) {
    type.addEventListener('change', function () {
      if (type.value !== 'sms') return;
      sms.checked = true;
      ['channelDatabase', 'channelMail'].forEach(function (id) {
        var box = document.getElementById(id);
        if (box) box.checked = false;
      });
    });
  }
})();
</script>
@endpush

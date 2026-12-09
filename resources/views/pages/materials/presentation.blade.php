<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="csrf-token" content="{{ csrf_token() }}">
<title>{{ $title }}</title>
<link rel="stylesheet" href="/presentation-edu/deck-viewer/deck.css">
<link rel="stylesheet" href="/presentation-edu/deck-viewer/themes.css">
</head>
<body>
<div id="app" class="app" data-locale="{{ app()->getLocale() }}" @if(!empty($savedUuid)) data-saved="{{ $savedUuid }}" @endif @if(!empty($updatedAt)) data-updated-at="{{ $updatedAt }}" @endif>
  <header class="topbar">
    <div>
      <div class="ttl" id="title">{{ __('materials.presentation_title') }}</div>
      <div class="sub" id="sub"></div>
    </div>
    <div class="sp"></div>
    <button class="btn" id="mode" type="button" hidden><span class="lbl" data-i18n="edit">Tahrirlash</span></button>
  </header>

  <div class="workspace">
    <aside class="filmstrip" id="filmstrip" hidden></aside>
    <main class="viewport" id="viewport">
      <div class="stage th-chalkboard" id="stage"></div>
    </main>
    <label class="edit-row" id="edit-row">
      <span class="edit-label" data-i18n="editField">Matn</span>
      <textarea id="edit-sheet" hidden></textarea>
    </label>
  </div>
  <div class="err app-alert" id="err" role="alert" hidden></div>

  <footer class="bar">
    <div class="progress" id="progress"></div>
    <button class="btn" id="prev" type="button">◀ <span class="lbl" data-i18n="previous">Oldingi</span></button>
    <button class="btn primary" id="next" type="button"><span class="lbl" data-i18n="next">Keyingi</span> ▶</button>
    <div class="count" id="count">0 / 0</div>
    <div class="sp"></div>
    <select id="theme" aria-label="{{ __('materials.choose_template') }}"></select>
    <button class="btn" id="print" type="button">
      <x-menu.icon name="printer" class="ico" aria-hidden="true" />
      <span class="lbl" data-i18n="print">Chop etish</span>
    </button>
    <button class="btn" id="fs" type="button">⛶</button>
  </footer>
</div>
<script type="application/json" id="deck-templates">@json($templates ?? [])</script>
@if(!empty($envelope))
<script type="application/json" id="deck-payload">@json($envelope)</script>
@endif
<script src="/presentation-edu/deck-viewer/deck.js"></script>
</body>
</html>

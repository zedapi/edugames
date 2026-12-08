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
    <button class="btn" id="print" type="button" title="{{ __('materials.presentation_print') }}">
      <svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 9V3h12v6"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><path d="M6 14h12v7H6z"/></svg>
      <span class="lbl" data-i18n="print">Chop etish</span>
    </button>
    <button class="btn" id="fs" type="button" title="Toʻliq ekran (F)">⛶</button>
  </footer>
</div>
<script type="application/json" id="deck-templates">@json($templates ?? [])</script>
@if(!empty($envelope))
<script type="application/json" id="deck-payload">@json($envelope)</script>
@endif
<script src="/presentation-edu/deck-viewer/deck.js"></script>
</body>
</html>

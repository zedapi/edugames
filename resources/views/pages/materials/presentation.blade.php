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
<div id="app" class="app {{ ($mode ?? 'create') === 'show' ? 'is-edit' : '' }}" data-locale="{{ app()->getLocale() }}" @if(!empty($savedUuid)) data-saved="{{ $savedUuid }}" @endif @if(!empty($updatedAt)) data-updated-at="{{ $updatedAt }}" @endif>
  <header class="topbar">
    <div>
      <div class="ttl" id="title">{{ __('materials.presentation_title') }}</div>
      <div class="sub" id="sub"></div>
    </div>
    <div class="sp"></div>
    <button class="btn" id="mode" type="button" hidden><span class="lbl" data-i18n="edit">Tahrirlash</span></button>
    @if(($mode ?? 'create') === 'create')
      <button class="btn" id="new" type="button">＋ <span class="lbl" data-i18n="new">Yangi</span></button>
    @endif
  </header>

  <div class="workspace">
    <aside class="filmstrip" id="filmstrip" hidden></aside>
    <main class="viewport" id="viewport">
      <div class="stage th-chalkboard" id="stage"></div>
      @if(($mode ?? 'create') === 'create')
        <div class="start" id="start">
          <div class="panel">
            <h1 data-i18n="createTitle">Taqdimot yaratish</h1>
            <p data-i18n="intro">Mavzuni kiriting — PHP API slaydlarni tayyorlaydi, bu sahifa ularni chizadi.</p>
            <label><span data-i18n="topic">Mavzu</span>
              <input id="f-topic" type="text" maxlength="200">
            </label>
            <div class="row3">
              <label><span data-i18n="subject">Fan</span> <input id="f-subject" type="text"></label>
              <label><span data-i18n="grade">Sinf</span> <input id="f-grade" type="text"></label>
              <label><span data-i18n="language">Til</span>
                <select id="f-lang">
                  <option value="uz">Oʻzbekcha</option>
                  <option value="ru">Русский</option>
                  <option value="en">English</option>
                  <option value="kg">Кыргызча</option>
                </select>
              </label>
            </div>
            <div class="row">
              <label><span data-i18n="level">Daraja</span>
                <select id="f-level">
                  <option value="school" data-i18n="school">Maktab</option>
                  <option value="college" data-i18n="college">Kollej</option>
                  <option value="university" data-i18n="university">Universitet</option>
                </select>
              </label>
              <label><span data-i18n="theme">Mavzu (dizayn)</span> <select id="start-theme"></select></label>
            </div>
            <label><span data-i18n="brief">Qoʻshimcha talab</span>
              <input id="f-brief" type="text" maxlength="600">
            </label>
            <label><span data-i18n="slides">Slaydlar</span>
              <input id="f-count" type="number" min="8" max="20" value="8">
            </label>
            <div class="err" id="err"></div>
            <div class="actions">
              <button class="btn primary gen" id="gen" type="button"><span class="spin"></span> <span data-i18n="generate">Yaratish</span></button>
              <button class="btn" id="close-start" type="button" data-i18n="close">Yopish</button>
            </div>
          </div>
        </div>
      @endif
    </main>
    <label class="edit-row" id="edit-row">
      <span class="edit-label" data-i18n="editField">Matn</span>
      <textarea id="edit-sheet" hidden></textarea>
    </label>
  </div>
  @if(($mode ?? 'create') !== 'create')
    <div class="err app-alert" id="err" role="alert" hidden></div>
  @endif

  <footer class="bar">
    <div class="progress" id="progress"></div>
    <button class="btn" id="prev" type="button">◀ <span class="lbl" data-i18n="previous">Oldingi</span></button>
    <button class="btn primary" id="next" type="button"><span class="lbl" data-i18n="next">Keyingi</span> ▶</button>
    <div class="count" id="count">0 / 0</div>
    <div class="sp"></div>
    <select id="theme" aria-label="Mavzu"></select>
    <button class="btn" id="fs" type="button" title="Toʻliq ekran (F)">⛶</button>
  </footer>
</div>
@if(!empty($envelope))
<script type="application/json" id="deck-payload">@json($envelope)</script>
@endif
<script src="/presentation-edu/deck-viewer/deck.js"></script>
</body>
</html>

/**
 * Deck viewer. The stage is 1600×900 and scaled to the viewport.
 * Editable text is stored on data-src; rich() is only the painted form.
 */
(() => {
  'use strict';

  const API = '/api/v1/presentation/deck';
  const THEMES = {
    chalkboard: "Bo'r doska", notebook: 'Daftar', kids: 'Boshlangʻich sinf', periodic: 'Mendeleyev jadvali', microscope: 'Mikroskop',
    oscillo: 'Ossillograf', euclid: 'Evklid', herbarium: 'Gerbariy', clinic: 'Tibbiyot', sport: 'Sport', bauhaus: 'Bauhaus', paper: "Qog'oz",
  };
  const I18N = {
    uz: { appTitle: 'Taqdimot', new: 'Yangi', createTitle: 'Taqdimot yaratish', intro: 'Mavzuni kiriting — PHP API slaydlarni tayyorlaydi, bu sahifa ularni chizadi.', topic: 'Mavzu', subject: 'Fan', grade: 'Sinf', language: 'Til', level: 'Daraja', theme: 'Mavzu (dizayn)', brief: "Qo'shimcha talab", slides: 'Slaydlar', generate: 'Yaratish', close: 'Yopish', previous: 'Oldingi', next: 'Keyingi', examples: 'Misollar', reveal: "Javobni ko'rish", answer: 'Javob', homework: 'Uy vazifasi', noTopic: 'Mavzuni kiriting', serverError: 'Server xatosi', school: 'Maktab', college: 'Kollej', university: 'Universitet', edit: 'Tahrirlash', present: "Namoyish", conflict: "Bu taqdimot boshqa joyda saqlandi. Sahifani yangilang.", editField: "Matn" },
    ru: { appTitle: 'Презентация', new: 'Новая', createTitle: 'Создать презентацию', intro: 'Введите тему — PHP API подготовит слайды, а эта страница их покажет.', topic: 'Тема', subject: 'Предмет', grade: 'Класс', language: 'Язык', level: 'Уровень', theme: 'Тема (дизайн)', brief: 'Дополнительные требования', slides: 'Слайды', generate: 'Создать', close: 'Закрыть', previous: 'Назад', next: 'Далее', examples: 'Примеры', reveal: 'Показать ответ', answer: 'Ответ', homework: 'Домашнее задание', noTopic: 'Введите тему', serverError: 'Ошибка сервера', school: 'Школа', college: 'Колледж', university: 'Университет', edit: 'Править', present: 'Показ', conflict: 'Эта презентация уже сохранена в другом месте. Обновите страницу.', editField: 'Текст' },
    en: { appTitle: 'Presentation', new: 'New', createTitle: 'Create a presentation', intro: 'Enter a topic — the PHP API prepares slides and this page renders them.', topic: 'Topic', subject: 'Subject', grade: 'Grade', language: 'Language', level: 'Level', theme: 'Theme (design)', brief: 'Additional brief', slides: 'Slides', generate: 'Generate', close: 'Close', previous: 'Previous', next: 'Next', examples: 'Examples', reveal: 'Show answer', answer: 'Answer', homework: 'Homework', noTopic: 'Enter a topic', serverError: 'Server error', school: 'School', college: 'College', university: 'University', edit: 'Edit', present: 'Present', conflict: 'This presentation was saved somewhere else. Reload it and try again.', editField: 'Text' },
    kg: { appTitle: 'Презентация', new: 'Жаңы', createTitle: 'Презентация түзүү', intro: 'Теманы жазыңыз — PHP API слайддарды даярдайт, бул бет аларды көрсөтөт.', topic: 'Тема', subject: 'Предмет', grade: 'Класс', language: 'Тил', level: 'Деңгээл', theme: 'Тема (дизайн)', brief: 'Кошумча талаптар', slides: 'Слайддар', generate: 'Түзүү', close: 'Жабуу', previous: 'Мурунку', next: 'Кийинки', examples: 'Мисалдар', reveal: 'Жоопту көрсөтүү', answer: 'Жооп', homework: 'Үй тапшырмасы', noTopic: 'Теманы жазыңыз', serverError: 'Сервер катасы', school: 'Мектеп', college: 'Колледж', university: 'Университет', edit: 'Түзөтүү', present: 'Көрсөтүү', conflict: 'Бул презентация башка жерде сакталды. Баракты жаңылаңыз.', editField: 'Текст' },
    de: { appTitle: 'Präsentation', new: 'Neu', createTitle: 'Präsentation erstellen', intro: 'Thema eingeben — die PHP-API bereitet die Folien vor und diese Seite zeichnet sie.', topic: 'Thema', subject: 'Fach', grade: 'Klasse', language: 'Sprache', level: 'Stufe', theme: 'Thema (Design)', brief: 'Zusatz', slides: 'Folien', generate: 'Erstellen', close: 'Schliessen', previous: 'Zurück', next: 'Weiter', examples: 'Beispiele', reveal: 'Antwort zeigen', answer: 'Antwort', homework: 'Hausaufgabe', noTopic: 'Thema eingeben', serverError: 'Serverfehler', school: 'Schule', college: 'Kolleg', university: 'Universität', edit: 'Bearbeiten', present: 'Vorführen', conflict: 'Diese Präsentation wurde woanders gespeichert. Laden Sie die Seite neu.', editField: 'Text' },
    es: { appTitle: 'Presentación', new: 'Nueva', createTitle: 'Crear una presentación', intro: 'Escriba un tema — la API PHP prepara las diapositivas y esta página las dibuja.', topic: 'Tema', subject: 'Asignatura', grade: 'Grado', language: 'Idioma', level: 'Nivel', theme: 'Tema (diseño)', brief: 'Indicación', slides: 'Diapositivas', generate: 'Crear', close: 'Cerrar', previous: 'Anterior', next: 'Siguiente', examples: 'Ejemplos', reveal: 'Ver respuesta', answer: 'Respuesta', homework: 'Tarea', noTopic: 'Escriba un tema', serverError: 'Error del servidor', school: 'Escuela', college: 'Instituto', university: 'Universidad', edit: 'Editar', present: 'Presentar', conflict: 'Esta presentación se guardó en otro lugar. Recargue la página.', editField: 'Texto' },
  };
  const LS = (k, v) => { try { return v === undefined ? localStorage.getItem(k) : localStorage.setItem(k, v); } catch { return null; } };

  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const rich = s => esc(s)
    .replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>')
    .replace(/==(.+?)==/g, '<mark>$1</mark>')
    .replace(/_\{([^}]*)\}/g, '<sub>$1</sub>')
    .replace(/\^\{([^}]*)\}/g, '<sup>$1</sup>');
  const arr = v => (Array.isArray(v) ? v : []);
  const has = v => v !== null && v !== undefined && String(v).trim() !== '';
  const field = (path, value, req = false) => {
    if (!has(value)) return '';
    const src = String(value);
    return `<span class="ed" data-path="${esc(path)}" data-src="${esc(src)}"${req ? ' data-req="1"' : ''}>${rich(src)}</span>`;
  };

  const marks = (cls, items, key) =>
    `<ul class="list ${cls}">${arr(items).map((t, i) =>
      `<li class="item blk"><span class="item-mark">${i + 1}</span><span class="item-text">${field(`${key}.${i}`, t, true)}</span></li>`).join('')}</ul>`;
  const lead = s => (has(s.lead) ? `<p class="lead blk">${field('lead', s.lead)}</p>` : '');

  let uiLang = 'uz';
  const tr = key => (I18N[uiLang] || I18N.uz)[key] || I18N.uz[key] || key;
  function applyUI(lang) {
    uiLang = I18N[lang] ? lang : 'uz';
    document.documentElement.lang = uiLang;
    document.querySelectorAll('[data-i18n]').forEach(el => { el.textContent = tr(el.dataset.i18n); });
    $('fs')?.setAttribute('title', tr('present'));
    if (!slides.length && $('title')) $('title').textContent = tr('appTitle');
    if (slides.length && $('sub')) $('sub').textContent = `${THEMES[theme] || ''} · ${cur + 1} / ${slides.length}`;
    const mode = $('mode');
    if (mode) mode.querySelector('[data-i18n]')?.replaceChildren(document.createTextNode(editing ? tr('present') : tr('edit')));
  }

  const LAYOUTS = {
    title: s => ({ head: false, body: `<div class="t-wrap">
      ${has(s.kicker) ? `<div class="t-kicker blk">${field('kicker', s.kicker)}</div>` : ''}
      <h1 class="t-title blk">${field('title', s.title, true)}</h1>
      ${has(s.subtitle) ? `<p class="t-sub blk">${field('subtitle', s.subtitle)}</p>` : ''}
      ${has(s.note) ? `<p class="note blk">${field('note', s.note)}</p>` : ''}</div>` }),

    goals: s => ({ head: true, body: marks('goals', s.items, 'items') }),
    bullets: s => ({ head: true, body: lead(s) + marks('bullets', s.items, 'items') }),
    summary: s => ({ head: true, body: marks('summary', s.points, 'points') }),

    definition: s => ({ head: true, body: `
      <div class="term blk">${field('term', s.term, true)}</div>
      <p class="def blk">${field('definition', s.definition, true)}</p>
      ${arr(s.examples).length ? `<div class="examples"><div class="examples-h blk">${tr('examples')}</div>
        <ul class="ex-list">${s.examples.map((e, i) => `<li class="example blk">${field(`examples.${i}`, e, true)}</li>`).join('')}</ul></div>` : ''}` }),

    formula: s => ({ head: true, body: `
      <div class="formula blk">${field('formula', s.formula, true)}</div>
      ${has(s.caption) ? `<p class="caption blk">${field('caption', s.caption)}</p>` : ''}
      ${arr(s.legend).length ? `<div class="legend">${s.legend.map((l, i) =>
        `<div class="leg blk"><span class="leg-s">${field(`legend.${i}.symbol`, l.symbol, true)}</span><span class="leg-m">${field(`legend.${i}.meaning`, l.meaning, true)}</span></div>`).join('')}</div>` : ''}` }),

    cards: s => {
      const n = arr(s.cards).length;
      return { head: true, body: `${lead(s)}<div class="cards" style="--cols:${n <= 2 ? Math.max(n, 1) : n === 3 ? 3 : 4}">${arr(s.cards).map((c, i) =>
        `<div class="card blk"><div class="card-icon">${field(`cards.${i}.icon`, c.icon || '•')}</div><h3 class="card-h">${field(`cards.${i}.heading`, c.heading, true)}</h3><p class="card-t">${field(`cards.${i}.text`, c.text, true)}</p></div>`).join('')}</div>` };
    },

    steps: s => ({ head: true, body: `
      ${has(s.task) ? `<div class="task blk">${field('task', s.task)}</div>` : ''}
      <ol class="steps">${arr(s.steps).map((t, i) =>
        `<li class="step blk"><span class="step-n">${i + 1}</span><span class="step-t">${field(`steps.${i}`, t, true)}</span></li>`).join('')}</ol>
      ${has(s.result) ? `<div class="result blk">${field('result', s.result)}</div>` : ''}` }),

    'two-col': s => {
      const col = (c, side) => c ? `<div class="col col-${side} blk"><h3 class="col-h">${field(`${side}.heading`, c.heading, true)}</h3>
        ${arr(c.items).length ? `<ul class="col-list">${c.items.map((item, i) => `<li class="col-item">${field(`${side}.items.${i}`, item, true)}</li>`).join('')}</ul>` : ''}
        ${has(c.text) ? `<p>${field(`${side}.text`, c.text)}</p>` : ''}</div>` : '';
      return { head: true, body: `${lead(s)}<div class="cols">${col(s.left, 'left')}${col(s.right, 'right')}</div>` };
    },

    timeline: s => ({ head: true, body: `<div class="timeline" style="--n:${Math.max(arr(s.events).length, 1)}">${arr(s.events).map((e, i) =>
      `<div class="tl-item blk"><div class="tl-date">${field(`events.${i}.date`, e.date, true)}</div><div class="tl-text">${field(`events.${i}.text`, e.text, true)}</div></div>`).join('')}</div>` }),

    table: s => ({ head: true, body: `${lead(s)}
      <div class="tbl-wrap blk"><table class="tbl"><thead><tr>${arr(s.columns).map((c, i) => `<th>${field(`columns.${i}`, c, true)}</th>`).join('')}</tr></thead>
      <tbody>${arr(s.rows).map((r, ri) => `<tr>${arr(r).map((c, ci) => `<td>${field(`rows.${ri}.${ci}`, c, true)}</td>`).join('')}</tr>`).join('')}</tbody></table></div>
      ${has(s.note) ? `<p class="note blk">${field('note', s.note)}</p>` : ''}` }),

    fact: s => ({ head: true, body: `
      <div class="fact blk"><div class="fact-value">${field('value', s.value, true)}</div>${has(s.label) ? `<div class="fact-label">${field('label', s.label)}</div>` : ''}</div>
      ${has(s.text) ? `<p class="fact-text blk">${field('text', s.text)}</p>` : ''}` }),

    quiz: s => ({ head: true, body: `<div class="quiz">${arr(s.questions).map((q, qi) => {
      const opts = arr(q.options);
      const correct = opts.findIndex(o => o === q.answer);
      const ans = `<div class="q-ans"><span>${tr('answer')}: </span>${field(`questions.${qi}.answer`, q.answer, true)}${has(q.explanation) ? ` <span>— ${field(`questions.${qi}.explanation`, q.explanation)}</span>` : ''}</div>`;
      return `<div class="q blk" data-correct="${correct}">
        <div class="q-top"><span class="q-n">${qi + 1}</span><div class="q-text">${field(`questions.${qi}.question`, q.question, true)}</div></div>
        ${opts.length ? `<ul class="q-opts">${opts.map((o, oi) => `<li class="q-opt" data-i="${oi}">${field(`questions.${qi}.options.${oi}`, o, true)}</li>`).join('')}</ul>` : ''}
        <button class="q-btn" type="button">${tr('reveal')}</button>${ans}</div>`;
    }).join('')}</div>` }),

    closing: s => ({ head: false, body: `<div class="c-wrap">
      <h1 class="c-title blk">${field('title', s.title, true)}</h1>
      ${has(s.subtitle) ? `<p class="c-sub blk">${field('subtitle', s.subtitle)}</p>` : ''}
      ${arr(s.homework).length ? `<div class="c-hw blk"><h3>${tr('homework')}</h3><ul>${s.homework.map((h, i) => `<li>${field(`homework.${i}`, h, true)}</li>`).join('')}</ul></div>` : ''}</div>` }),
  };

  const fallback = s => ({ head: true, body: marks('bullets', arr(s.items || s.points), Array.isArray(s.points) ? 'points' : 'items') });

  const $ = id => document.getElementById(id);
  const app = $('app'), stage = $('stage'), viewport = $('viewport');
  let deck = null, slides = [], cur = 0, theme = 'chalkboard', editing = false, envelope = null;
  let savedUuid = app?.dataset.saved || '';
  let updatedAt = app?.dataset.updatedAt || '';
  let patchChain = Promise.resolve();

  function slideHTML(s, i, total, deckTitle) {
    const r = (LAYOUTS[s.layout] || fallback)(s);
    const head = r.head ? `<header class="s-head">${has(s.kicker) ? `<div class="s-kicker blk">${field('kicker', s.kicker)}</div>` : ''}<h2 class="s-title blk">${field('title', s.title, true)}</h2></header>` : '';
    return `<section class="slide" data-layout="${esc(s.layout)}" data-id="${esc(s.id || 's' + (i + 1))}">
      <div class="s-inner">${head}<div class="s-body">${r.body}</div></div>
      <div class="s-foot"><span>${esc(deckTitle)}</span><span>${i + 1} / ${total}</span></div></section>`;
  }

  function mount(data) {
    const d = data && data.deck ? data.deck : data;
    if (!d || !Array.isArray(d.slides) || !d.slides.length) throw new Error(tr('serverError'));
    deck = d;
    envelope = data && data.deck ? data : envelope;
    const meta = d.meta || {};
    const title = meta.title || data.title || d.slides[0].title || tr('appTitle');
    const th = THEMES[meta.theme] ? meta.theme : theme;
    stage.innerHTML = `
      <div class="geo"><svg viewBox="0 0 190 150" fill="none" stroke="#f4f2ea" stroke-width="3" stroke-linecap="round"><path d="M10 140 L70 10 L130 140 Z"/><path d="M70 10 V140"/><circle cx="148" cy="52" r="34"/><path d="M114 52 H182"/></svg></div>
      <div class="slides">${d.slides.map((s, i) => slideHTML(s, i, d.slides.length, title)).join('')}</div>
      <i class="fr fr-top"></i><i class="fr fr-bottom"></i><i class="fr fr-left"></i><i class="fr fr-right"></i>
      <i class="tray-item chalk c1"></i><i class="tray-item chalk c2"></i><i class="tray-item eraser"></i>`;
    slides = [...stage.querySelectorAll('.slide')];
    slides.forEach(sl => sl.querySelectorAll('.blk').forEach((b, i) => b.style.setProperty('--i', i)));
    if ($('title')) $('title').textContent = title;
    setTheme(th, false);
    const fromHash = parseInt((location.hash.match(/s=(\d+)/) || [])[1], 10);
    show(fromHash > 0 ? fromHash - 1 : 0);
    if ($('start')) $('start').hidden = true;
    const mode = $('mode');
    if (mode) mode.hidden = false;
    renderFilmstrip();
    setMode(false);
  }

  function editingField() {
    const active = document.activeElement;
    return !!(active && (active.isContentEditable || active.id === 'edit-sheet'));
  }

  function fitSlide(sl) {
    if (editingField()) return;
    const body = sl.querySelector('.s-body');
    if (!body) return;
    let k = 1;
    sl.style.setProperty('--k', k);
    const over = () => body.scrollHeight > body.clientHeight + 2 || body.scrollWidth > body.clientWidth + 2;
    while (over() && k > 0.5) { k = Math.round((k - 0.04) * 100) / 100; sl.style.setProperty('--k', k); }
  }
  const fitAll = () => { if (!editingField()) slides.forEach(fitSlide); };

  function resize() {
    if (!viewport || !stage) return;
    const k = Math.min(viewport.clientWidth / 1600, viewport.clientHeight / 900);
    stage.style.transform = `translate(-50%,-50%) scale(${k})`;
  }

  function show(i) {
    if (!slides.length) return;
    cur = Math.max(0, Math.min(slides.length - 1, i));
    const prevEl = slides.find(s => s.classList.contains('is-active'));
    slides.forEach((s, k) => s.classList.toggle('is-active', k === cur));
    if (prevEl && prevEl !== slides[cur]) {
      prevEl.classList.add('is-leaving');
      setTimeout(() => prevEl.classList.remove('is-leaving'), 600);
    }
    if ($('count')) $('count').textContent = `${cur + 1} / ${slides.length}`;
    if ($('sub')) $('sub').textContent = `${THEMES[theme] || ''} · ${cur + 1} / ${slides.length}`;
    if ($('progress')) $('progress').style.width = ((cur + 1) / slides.length * 100) + '%';
    if ($('prev')) $('prev').disabled = cur === 0;
    if ($('next')) $('next').disabled = cur === slides.length - 1;
    document.querySelectorAll('.film').forEach((btn, k) => btn.classList.toggle('is-on', k === cur));
    try { history.replaceState(null, '', '#s=' + (cur + 1)); } catch { /* file:// */ }
  }
  const next = () => show(cur + 1), prev = () => show(cur - 1);

  function setTheme(t, refit = true) {
    if (!THEMES[t]) t = 'chalkboard';
    theme = t;
    if (stage) stage.className = 'stage th-' + t;
    if (app && stage) app.style.setProperty('--letterbox', getComputedStyle(stage).getPropertyValue('--letterbox'));
    if ($('theme')) $('theme').value = t;
    if ($('start-theme')) $('start-theme').value = t;
    LS('deck.theme', t);
    if ($('sub')) $('sub').textContent = `${THEMES[t]} · ${cur + 1} / ${slides.length || 0}`;
    if (refit && slides.length) requestAnimationFrame(fitAll);
  }

  function toggleFs() {
    if (!app) return;
    if (document.fullscreenElement) document.exitFullscreen();
    else app.requestFullscreen?.();
  }

  function renderFilmstrip() {
    const strip = $('filmstrip');
    if (!strip || !deck) return;
    strip.hidden = !editing;
    strip.innerHTML = deck.slides.map((s, i) =>
      `<button type="button" class="film${i === cur ? ' is-on' : ''}" data-i="${i}">${esc(s.title || s.layout || '')}</button>`).join('');
  }

  function setMode(edit) {
    editing = !!edit;
    app?.classList.toggle('is-edit', editing);
    app?.classList.toggle('is-present', !editing);
    const strip = $('filmstrip');
    if (strip) strip.hidden = !editing || !deck;
    const mode = $('mode');
    if (mode) {
      mode.hidden = !deck;
      const label = mode.querySelector('[data-i18n]');
      if (label) label.textContent = editing ? tr('present') : tr('edit');
    }
    if (!editing) closeSheet();
  }

  function setByPath(obj, path, value) {
    const parts = path.split('.');
    let node = obj;
    for (let i = 0; i < parts.length - 1; i++) {
      const key = /^\d+$/.test(parts[i]) ? Number(parts[i]) : parts[i];
      if (node == null) return;
      node = node[key];
    }
    if (node == null) return;
    const last = parts[parts.length - 1];
    node[/^\d+$/.test(last) ? Number(last) : last] = value;
  }

  function paint(el, value) {
    el.dataset.src = value;
    el.dataset.editing = '0';
    el.contentEditable = 'false';
    el.innerHTML = rich(value);
  }

  function commit(el, raw) {
    const previous = el.dataset.src ?? '';
    const text = String(raw ?? '');
    if (text === previous) {
      paint(el, previous);
      return;
    }
    if (text.trim() === '' && previous.trim() !== '' && el.dataset.req === '1') {
      paint(el, previous);
      return;
    }
    const section = el.closest('.slide');
    const index = slides.indexOf(section);
    if (deck && index >= 0) setByPath(deck.slides[index], el.dataset.path, text);
    if (envelope && index === 0 && el.dataset.path === 'title') envelope.title = text;
    paint(el, text);
    if (section) fitSlide(section);
    renderFilmstrip();
    schedulePatch();
  }

  function beginEdit(el) {
    if (!editing || !el) return;
    const src = el.dataset.src ?? '';
    if (window.innerWidth < 800) {
      const sheet = $('edit-sheet');
      const row = $('edit-row');
      if (!sheet || !row) return;
      sheet.hidden = false;
      row.classList.add('is-open');
      sheet.value = src;
      sheet.dataset.path = el.dataset.path || '';
      sheet.dataset.slide = String(slides.indexOf(el.closest('.slide')));
      sheet.focus();
      resize();
      return;
    }
    el.dataset.editing = '1';
    el.textContent = src;
    el.contentEditable = 'true';
    el.focus();
  }

  function closeSheet() {
    const sheet = $('edit-sheet');
    if (!sheet) return;
    $('edit-row')?.classList.remove('is-open');
    sheet.hidden = true;
    sheet.value = '';
    resize();
  }

  async function apiHeaders() {
    const headers = {
      Accept: 'application/json',
      'Content-Type': 'application/json',
      'X-Requested-With': 'XMLHttpRequest',
    };
    const meta = document.querySelector('meta[name="csrf-token"]');
    if (meta?.content) headers['X-CSRF-TOKEN'] = meta.content;
    return headers;
  }

  function schedulePatch() {
    if (!savedUuid || !updatedAt || !envelope) return;
    patchChain = patchChain.then(sendPatch).catch(() => { setErr(tr('serverError')); });
  }

  function takeServerAnswers(data) {
    const remote = data?.deck?.slides;
    if (!Array.isArray(remote) || !deck?.slides) return;
    remote.forEach((slide, i) => {
      if (!slide || slide.layout !== 'quiz' || !Array.isArray(slide.questions)) return;
      slide.questions.forEach((question, j) => {
        const local = deck.slides[i]?.questions?.[j];
        if (!local || !question || local.answer === question.answer) return;
        local.answer = question.answer;
        const el = slides[i]?.querySelector(`.ed[data-path="questions.${j}.answer"]`);
        if (el && el.dataset.editing !== '1' && document.activeElement !== el) paint(el, String(question.answer ?? ''));
      });
    });
  }

  async function sendPatch() {
    const headers = await apiHeaders();
    const res = await fetch(`/api/v1/materials/presentation/${savedUuid}`, {
      method: 'PATCH',
      credentials: 'same-origin',
      headers,
      body: JSON.stringify({ payload: { version: 1, data: envelope }, updated_at: updatedAt }),
    });
    const json = await res.json().catch(() => null);
    if (res.status === 409) {
      setErr(tr('conflict'));
      return;
    }
    if (!res.ok || !json) {
      setErr(tr('serverError'));
      return;
    }
    if (json.updated_at) updatedAt = json.updated_at;
    if (json.data) takeServerAnswers(json.data);
  }

  if (stage) stage.addEventListener('click', e => {
    const ed = e.target.closest?.('.ed');
    if (ed && editing) {
      e.preventDefault();
      beginEdit(ed);
      return;
    }
    const q = e.target.closest('.q');
    if (!q || editing) return;
    const correct = parseInt(q.dataset.correct, 10);
    const opt = e.target.closest('.q-opt');
    if (opt && !q.classList.contains('shown')) {
      const i = parseInt(opt.dataset.i, 10);
      if (i !== correct) opt.classList.add('bad');
      q.classList.add('shown');
    } else if (e.target.closest('.q-btn')) {
      q.classList.add('shown');
    } else return;
    const ok = q.querySelectorAll('.q-opt')[correct];
    if (ok) ok.classList.add('ok');
  });

  if (stage) stage.addEventListener('focusout', e => {
    const el = e.target.closest?.('.ed');
    if (!el || el.dataset.editing !== '1') return;
    commit(el, el.textContent ?? '');
  });

  if (stage) stage.addEventListener('paste', e => {
    if (!e.target.closest?.('.ed')) return;
    e.preventDefault();
    const text = e.clipboardData?.getData('text/plain') || '';
    document.execCommand('insertText', false, text);
  });

  const sheet = $('edit-sheet');
  sheet?.addEventListener('paste', e => {
    e.preventDefault();
    const text = e.clipboardData?.getData('text/plain') || '';
    const start = sheet.selectionStart ?? sheet.value.length;
    const end = sheet.selectionEnd ?? start;
    sheet.value = sheet.value.slice(0, start) + text + sheet.value.slice(end);
  });
  sheet?.addEventListener('focusout', () => {
    const index = Number(sheet.dataset.slide);
    const path = sheet.dataset.path;
    const slide = slides[index];
    const el = slide && path ? slide.querySelector(`.ed[data-path="${CSS.escape(path)}"]`) : null;
    const value = sheet.value;
    closeSheet();
    if (el) commit(el, value);
  });

  document.addEventListener('keydown', e => {
    if (e.target?.isContentEditable || /INPUT|TEXTAREA|SELECT/.test(e.target?.tagName || '')) return;
    if (['ArrowRight', 'PageDown', ' '].includes(e.key)) { e.preventDefault(); next(); }
    else if (['ArrowLeft', 'PageUp'].includes(e.key)) { e.preventDefault(); prev(); }
    else if (e.key === 'Home') show(0);
    else if (e.key === 'End') show(slides.length - 1);
    else if (e.key === 'f' || e.key === 'F') toggleFs();
  });

  let tx = null;
  viewport?.addEventListener('touchstart', e => { tx = e.touches[0].clientX; }, { passive: true });
  viewport?.addEventListener('touchend', e => {
    if (tx === null || editingField()) return;
    const dx = e.changedTouches[0].clientX - tx; tx = null;
    if (Math.abs(dx) > 60) (dx < 0 ? next : prev)();
  });

  $('next') && ($('next').onclick = next);
  $('prev') && ($('prev').onclick = prev);
  $('fs') && ($('fs').onclick = toggleFs);
  $('theme') && ($('theme').onchange = e => setTheme(e.target.value));
  $('new') && ($('new').onclick = () => { if ($('start')) $('start').hidden = false; });
  $('mode') && ($('mode').onclick = () => setMode(!editing));
  $('filmstrip') && ($('filmstrip').onclick = e => {
    const btn = e.target.closest('.film');
    if (!btn) return;
    show(Number(btn.dataset.i));
  });
  document.addEventListener('fullscreenchange', () => { app?.classList.toggle('is-fs', !!document.fullscreenElement); resize(); });
  window.addEventListener('resize', () => {
    if (window.innerWidth >= 800 && $('edit-row')?.classList.contains('is-open')) $('edit-sheet')?.blur();
    resize();
  });
  window.addEventListener('hashchange', () => { const n = parseInt((location.hash.match(/s=(\d+)/) || [])[1], 10); if (n) show(n - 1); });

  function load(data) {
    mount(data);
    resize();
    (document.fonts && document.fonts.ready ? document.fonts.ready : Promise.resolve()).then(() => requestAnimationFrame(fitAll));
    fitAll();
  }

  const setErr = m => {
    const el = $('err');
    if (!el) return;
    const text = m || '';
    el.textContent = text;
    el.hidden = text === '';
  };

  async function poll(url, maxWait) {
    const started = Date.now();
    let wait = 1000;
    while (Date.now() - started < maxWait) {
      const res = await fetch(url, { credentials: 'same-origin', headers: await apiHeaders() });
      const json = await res.json().catch(() => null);
      if (!json) throw new Error(tr('serverError'));
      if (json.status === 'completed') {
        if (!json.data) throw new Error(json.message || tr('serverError'));
        if (json.saved?.uuid) savedUuid = json.saved.uuid;
        if (json.saved?.updated_at) updatedAt = json.saved.updated_at;
        load(json.data);
        return;
      }
      if (json.status === 'failed' || json.status === 'superseded') {
        setErr(json.message || tr('serverError'));
        return;
      }
      wait = json.poll_interval_ms || wait;
      await new Promise(resolve => setTimeout(resolve, wait));
    }
    setErr(tr('serverError'));
  }

  function fieldError(data) {
    const errors = data && data.errors;
    if (!errors || typeof errors !== 'object') return '';
    for (const value of Object.values(errors)) {
      const item = Array.isArray(value) ? value[0] : value;
      if (typeof item === 'string' && item) return item;
      if (item && typeof item.message === 'string' && item.message) return item.message;
    }
    return '';
  }

  function requestedSlideCount() {
    const raw = Number($('f-count')?.value);
    const count = Number.isFinite(raw) ? Math.min(20, Math.max(8, Math.round(raw))) : 8;
    const input = $('f-count');
    if (input) input.value = String(count);
    return count;
  }

  async function generate() {
    setErr('');
    const topic = $('f-topic')?.value.trim() || '';
    if (!topic) return setErr(tr('noTopic'));
    const body = {
      topic,
      subject: $('f-subject')?.value.trim() || '',
      grade: $('f-grade')?.value.trim() || '',
      level: $('f-level')?.value || 'school',
      lang: $('f-lang')?.value || 'uz',
      brief: $('f-brief')?.value.trim() || '',
      theme: $('start-theme')?.value || 'chalkboard',
      images: 0,
      slide_count: requestedSlideCount(),
    };
    const startEl = $('start');
    startEl?.classList.add('busy');
    try {
      const res = await fetch(API, {
        method: 'POST',
        credentials: 'same-origin',
        headers: await apiHeaders(),
        body: JSON.stringify(body),
      });
      const data = await res.json().catch(() => null);
      if (!res.ok || !data || data.success === false) throw new Error(fieldError(data) || (data && data.message) || tr('serverError'));
      if (data.status === 'queued' && data.poll_url) {
        await poll(data.poll_url, data.max_wait_ms || 400000);
        return;
      }
      if (data.data) load(data.data);
    } catch (error) {
      setErr((error && error.message) || tr('serverError'));
    } finally {
      startEl?.classList.remove('busy');
    }
  }

  $('gen') && ($('gen').onclick = generate);
  $('close-start') && ($('close-start').onclick = () => { if (slides.length && $('start')) $('start').hidden = true; });

  if ($('theme')) {
    const options = Object.entries(THEMES).map(([k, v]) => `<option value="${k}">${v}</option>`).join('');
    $('theme').innerHTML = options;
    if ($('start-theme')) $('start-theme').innerHTML = options;
  }
  applyUI(app?.dataset.locale || 'uz');
  setTheme(LS('deck.theme') || 'chalkboard', false);
  resize();

  const boot = $('deck-payload');
  if (boot && boot.textContent.trim()) {
    try { load(JSON.parse(boot.textContent)); } catch { setErr(tr('serverError')); }
  }

  window.DeckViewer = { load, show, next, prev, setTheme, setMode };
})();

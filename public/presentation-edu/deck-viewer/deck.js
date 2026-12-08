/**
 * Deck viewer — generate_deck.php (yoki bilimai.kg) JSON javobini slaydlarga aylantiradi.
 * Kirish: {deck:{meta,slides}} (to'liq javob) yoki {meta,slides} (faqat deck).
 * Tashqi kutubxona yo'q. Sahna 1600×900, ekranga moslab masshtablanadi.
 */
(() => {
  'use strict';

  // ───────── Sozlamalar ─────────
  const DEFAULT_API = '/api/v1/presentation/deck';
  const THEMES = {
    chalkboard: "Bo'r doska", notebook: 'Daftar', kids: 'Boshlangʻich sinf', periodic: 'Mendeleyev jadvali', microscope: 'Mikroskop',
    oscillo: 'Ossillograf', euclid: 'Evklid', herbarium: 'Gerbariy', clinic: 'Tibbiyot', sport: 'Sport', bauhaus: 'Bauhaus', paper: "Qog'oz",
  }; // yangi mavzu: deck.css da .th-<id> + shu yerga
  const I18N = {
    uz: { appTitle: 'Taqdimot', new: 'Yangi', createTitle: 'Taqdimot yaratish', intro: 'Mavzuni kiriting — PHP API slaydlarni tayyorlaydi, bu sahifa ularni chizadi.', apiUrl: 'API manzili', topic: 'Mavzu', subject: 'Fan', grade: 'Sinf', language: 'Til', level: 'Daraja', theme: 'Mavzu (dizayn)', brief: "Qo'shimcha talab (brief)", generate: 'Yaratish', sample: "Namunani ko'rish", close: 'Yopish', pasteJson: 'Tayyor JSON ni joylash', draw: 'Chizish', previous: 'Oldingi', next: 'Keyingi', examples: 'Misollar', reveal: "Javobni ko'rish", answer: 'Javob', homework: 'Uy vazifasi', noTopic: 'Mavzuni kiriting', jsonError: 'JSON xato: ', loadError: 'src yuklanmadi: ', serverError: 'Server xatosi', school: 'Maktab', college: 'Kollej', university: 'Universitet' },
    ru: { appTitle: 'Презентация', new: 'Новая', createTitle: 'Создать презентацию', intro: 'Введите тему — PHP API подготовит слайды, а эта страница их покажет.', apiUrl: 'Адрес API', topic: 'Тема', subject: 'Предмет', grade: 'Класс', language: 'Язык', level: 'Уровень', theme: 'Тема (дизайн)', brief: 'Дополнительные требования', generate: 'Создать', sample: 'Показать пример', close: 'Закрыть', pasteJson: 'Вставить готовый JSON', draw: 'Показать', previous: 'Назад', next: 'Далее', examples: 'Примеры', reveal: 'Показать ответ', answer: 'Ответ', homework: 'Домашнее задание', noTopic: 'Введите тему', jsonError: 'Ошибка JSON: ', loadError: 'Не удалось загрузить src: ', serverError: 'Ошибка сервера', school: 'Школа', college: 'Колледж', university: 'Университет' },
    en: { appTitle: 'Presentation', new: 'New', createTitle: 'Create a presentation', intro: 'Enter a topic — the PHP API prepares slides and this page renders them.', apiUrl: 'API URL', topic: 'Topic', subject: 'Subject', grade: 'Grade', language: 'Language', level: 'Level', theme: 'Theme (design)', brief: 'Additional brief', generate: 'Generate', sample: 'Show sample', close: 'Close', pasteJson: 'Paste ready JSON', draw: 'Render', previous: 'Previous', next: 'Next', examples: 'Examples', reveal: 'Show answer', answer: 'Answer', homework: 'Homework', noTopic: 'Enter a topic', jsonError: 'JSON error: ', loadError: 'Could not load src: ', serverError: 'Server error', school: 'School', college: 'College', university: 'University' },
    kg: { appTitle: 'Презентация', new: 'Жаңы', createTitle: 'Презентация түзүү', intro: 'Теманы жазыңыз — PHP API слайддарды даярдайт, бул бет аларды көрсөтөт.', apiUrl: 'API дареги', topic: 'Тема', subject: 'Предмет', grade: 'Класс', language: 'Тил', level: 'Деңгээл', theme: 'Тема (дизайн)', brief: 'Кошумча талаптар', generate: 'Түзүү', sample: 'Үлгүнү көрүү', close: 'Жабуу', pasteJson: 'Даяр JSON коюу', draw: 'Көрсөтүү', previous: 'Мурунку', next: 'Кийинки', examples: 'Мисалдар', reveal: 'Жоопту көрсөтүү', answer: 'Жооп', homework: 'Үй тапшырмасы', noTopic: 'Теманы жазыңыз', jsonError: 'JSON катасы: ', loadError: 'src жүктөлгөн жок: ', serverError: 'Сервер катасы', school: 'Мектеп', college: 'Колледж', university: 'Университет' },
  };
  const LS = (k, v) => { try { return v === undefined ? localStorage.getItem(k) : localStorage.setItem(k, v); } catch { return null; } };

  // ───────── Matn belgilari ─────────
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  // **qalin**, ==ajratish==, CO_{2} (pastki indeks), x^{2} (yuqori indeks)
  const rich = s => esc(s)
    .replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>')
    .replace(/==(.+?)==/g, '<mark>$1</mark>')
    .replace(/_\{([^}]*)\}/g, '<sub>$1</sub>')
    .replace(/\^\{([^}]*)\}/g, '<sup>$1</sup>');
  const arr = v => (Array.isArray(v) ? v : []);
  const has = v => v !== null && v !== undefined && String(v).trim() !== '';

  // ───────── Layout chizuvchilar ─────────
  // Har biri { head: bool, body: html } qaytaradi. head=true bo'lsa kicker+title sarlavhasi chiziladi.
  const marks = (cls, items) =>
    `<ul class="list ${cls}">${arr(items).map((t, i) =>
      `<li class="item blk"><span class="item-mark">${i + 1}</span><span class="item-text">${rich(t)}</span></li>`).join('')}</ul>`;
  const lead = s => (has(s.lead) ? `<p class="lead blk">${rich(s.lead)}</p>` : '');

  let uiLang = 'uz';
  const tr = key => (I18N[uiLang] || I18N.uz)[key] || I18N.uz[key] || key;
  function applyUI(lang) {
    uiLang = I18N[lang] ? lang : 'uz';
    document.documentElement.lang = uiLang;
    document.querySelectorAll('[data-i18n]').forEach(el => { el.textContent = tr(el.dataset.i18n); });
    $('fs')?.setAttribute('title', uiLang === 'en' ? 'Fullscreen (F)' : uiLang === 'ru' ? 'Полный экран (F)' : uiLang === 'kg' ? 'Толук экран (F)' : "To'liq ekran (F)");
    if (!slides.length) $('title').textContent = tr('appTitle');
    if (slides.length) $('sub').textContent = `${THEMES[theme]} · ${cur + 1} / ${slides.length}`;
  }

  const LAYOUTS = {
    title: s => ({ head: false, body: `<div class="t-wrap">
      ${has(s.kicker) ? `<div class="t-kicker blk">${rich(s.kicker)}</div>` : ''}
      <h1 class="t-title blk">${rich(s.title)}</h1>
      ${has(s.subtitle) ? `<p class="t-sub blk">${rich(s.subtitle)}</p>` : ''}</div>` }),

    goals: s => ({ head: true, body: marks('goals', s.items) }),
    bullets: s => ({ head: true, body: lead(s) + marks('bullets', s.items) }),
    summary: s => ({ head: true, body: marks('summary', s.points) }),

    definition: s => ({ head: true, body: `
      <div class="term blk">${rich(s.term)}</div>
      <p class="def blk">${rich(s.definition)}</p>
      ${arr(s.examples).length ? `<div class="examples"><div class="examples-h blk">${tr('examples')}</div>
        <ul class="ex-list">${s.examples.map(e => `<li class="example blk">${rich(e)}</li>`).join('')}</ul></div>` : ''}` }),

    formula: s => ({ head: true, body: `
      <div class="formula blk">${rich(s.formula)}</div>
      ${has(s.caption) ? `<p class="caption blk">${rich(s.caption)}</p>` : ''}
      ${arr(s.legend).length ? `<div class="legend">${s.legend.map(l =>
        `<div class="leg blk"><span class="leg-s">${rich(l.symbol)}</span><span class="leg-m">${rich(l.meaning)}</span></div>`).join('')}</div>` : ''}` }),

    cards: s => {
      const n = arr(s.cards).length;
      return { head: true, body: `${lead(s)}<div class="cards" style="--cols:${n <= 2 ? Math.max(n, 1) : n === 3 ? 3 : 4}">${arr(s.cards).map(c =>
        `<div class="card blk"><div class="card-icon">${esc(c.icon || '•')}</div><h3 class="card-h">${rich(c.heading)}</h3><p class="card-t">${rich(c.text)}</p></div>`).join('')}</div>` };
    },

    steps: s => ({ head: true, body: `
      ${has(s.task) ? `<div class="task blk">${rich(s.task)}</div>` : ''}
      <ol class="steps">${arr(s.steps).map((t, i) =>
        `<li class="step blk"><span class="step-n">${i + 1}</span><span class="step-t">${rich(t)}</span></li>`).join('')}</ol>
      ${has(s.result) ? `<div class="result blk">${rich(s.result)}</div>` : ''}` }),

    'two-col': s => {
      const col = (c, side) => c ? `<div class="col col-${side} blk"><h3 class="col-h">${rich(c.heading)}</h3>
        ${arr(c.items).length ? `<ul class="col-list">${c.items.map(i => `<li class="col-item">${rich(i)}</li>`).join('')}</ul>` : ''}
        ${has(c.text) ? `<p>${rich(c.text)}</p>` : ''}</div>` : '';
      return { head: true, body: `${lead(s)}<div class="cols">${col(s.left, 'left')}${col(s.right, 'right')}</div>` };
    },

    timeline: s => ({ head: true, body: `<div class="timeline" style="--n:${Math.max(arr(s.events).length, 1)}">${arr(s.events).map(e =>
      `<div class="tl-item blk"><div class="tl-date">${rich(e.date)}</div><div class="tl-text">${rich(e.text)}</div></div>`).join('')}</div>` }),

    table: s => ({ head: true, body: `${lead(s)}
      <div class="tbl-wrap blk"><table class="tbl"><thead><tr>${arr(s.columns).map(c => `<th>${rich(c)}</th>`).join('')}</tr></thead>
      <tbody>${arr(s.rows).map(r => `<tr>${arr(r).map(c => `<td>${rich(c)}</td>`).join('')}</tr>`).join('')}</tbody></table></div>
      ${has(s.note) ? `<p class="note blk">${rich(s.note)}</p>` : ''}` }),

    fact: s => ({ head: true, body: `
      <div class="fact blk"><div class="fact-value">${rich(s.value)}</div>${has(s.label) ? `<div class="fact-label">${rich(s.label)}</div>` : ''}</div>
      ${has(s.text) ? `<p class="fact-text blk">${rich(s.text)}</p>` : ''}` }),

    quiz: s => ({ head: true, body: `<div class="quiz">${arr(s.questions).map((q, qi) => {
      const opts = arr(q.options);
      const correct = opts.findIndex(o => o === q.answer);
      const ans = `<div class="q-ans"><span>${tr('answer')}: </span><span>${rich(q.answer)}</span>${has(q.explanation) ? ` <span>— ${rich(q.explanation)}</span>` : ''}</div>`;
      return `<div class="q blk" data-correct="${correct}">
        <div class="q-top"><span class="q-n">${qi + 1}</span><div class="q-text">${rich(q.question)}</div></div>
        ${opts.length ? `<ul class="q-opts">${opts.map((o, oi) => `<li class="q-opt" data-i="${oi}">${rich(o)}</li>`).join('')}</ul>` : ''}
        <button class="q-btn" type="button">${tr('reveal')}</button>${ans}</div>`;
    }).join('')}</div>` }),

    closing: s => ({ head: false, body: `<div class="c-wrap">
      <h1 class="c-title blk">${rich(s.title)}</h1>
      ${has(s.subtitle) ? `<p class="c-sub blk">${rich(s.subtitle)}</p>` : ''}
      ${arr(s.homework).length ? `<div class="c-hw blk"><h3>${tr('homework')}</h3><ul>${s.homework.map(h => `<li>${rich(h)}</li>`).join('')}</ul></div>` : ''}</div>` }),
  };

  // Noma'lum layout bo'lsa ham slayd tushib qolmasin
  const fallback = s => ({ head: true, body: marks('bullets', arr(s.items || s.points)) });

  // ───────── Holat ─────────
  const $ = id => document.getElementById(id);
  const app = $('app'), stage = $('stage'), viewport = $('viewport');
  let deck = null, slides = [], cur = 0, theme = 'chalkboard';

  // ───────── Chizish ─────────
  function slideHTML(s, i, total, deckTitle) {
    const r = (LAYOUTS[s.layout] || fallback)(s);
    const head = r.head ? `<header class="s-head">${has(s.kicker) ? `<div class="s-kicker blk">${rich(s.kicker)}</div>` : ''}<h2 class="s-title blk">${rich(s.title)}</h2></header>` : '';
    return `<section class="slide" data-layout="${esc(s.layout)}" data-id="${esc(s.id || 's' + (i + 1))}">
      <div class="s-inner">${head}<div class="s-body">${r.body}</div></div>
      <div class="s-foot"><span>${esc(deckTitle)}</span><span>${i + 1} / ${total}</span></div></section>`;
  }

  function mount(data) {
    const d = data && data.deck ? data.deck : data;
    if (!d || !Array.isArray(d.slides) || !d.slides.length) throw new Error("JSON da deck.slides topilmadi");
    deck = d;
    const meta = d.meta || {};
    const title = meta.title || data.title || d.slides[0].title || 'Taqdimot';
    const th = THEMES[meta.theme] ? meta.theme : theme;
    applyUI(meta.lang || uiLang);
    stage.innerHTML = `
      <div class="geo"><svg viewBox="0 0 190 150" fill="none" stroke="#f4f2ea" stroke-width="3" stroke-linecap="round"><path d="M10 140 L70 10 L130 140 Z"/><path d="M70 10 V140"/><circle cx="148" cy="52" r="34"/><path d="M114 52 H182"/></svg></div>
      <div class="slides">${d.slides.map((s, i) => slideHTML(s, i, d.slides.length, title)).join('')}</div>
      <i class="fr fr-top"></i><i class="fr fr-bottom"></i><i class="fr fr-left"></i><i class="fr fr-right"></i>
      <i class="tray-item chalk c1"></i><i class="tray-item chalk c2"></i><i class="tray-item eraser"></i>`;
    slides = [...stage.querySelectorAll('.slide')];
    slides.forEach(sl => sl.querySelectorAll('.blk').forEach((b, i) => b.style.setProperty('--i', i)));
    $('title').textContent = title;
    setTheme(th, false);
    const fromHash = parseInt((location.hash.match(/s=(\d+)/) || [])[1], 10);
    show(fromHash > 0 ? fromHash - 1 : 0);
    $('start').hidden = true;
  }

  // ───────── Moslashtirish (matn sig'masa shriftni kichraytiradi) ─────────
  function fitSlide(sl) {
    const body = sl.querySelector('.s-body');
    if (!body) return;
    let k = 1;
    sl.style.setProperty('--k', k);
    const over = () => body.scrollHeight > body.clientHeight + 2 || body.scrollWidth > body.clientWidth + 2;
    while (over() && k > 0.5) { k = Math.round((k - 0.04) * 100) / 100; sl.style.setProperty('--k', k); }
  }
  const fitAll = () => slides.forEach(fitSlide);

  // ───────── Masshtab ─────────
  function resize() {
    const k = Math.min(viewport.clientWidth / 1600, viewport.clientHeight / 900);
    stage.style.transform = `translate(-50%,-50%) scale(${k})`;
  }

  // ───────── Navigatsiya ─────────
  function show(i) {
    if (!slides.length) return;
    cur = Math.max(0, Math.min(slides.length - 1, i));
    const prevEl = slides.find(s => s.classList.contains('is-active'));
    slides.forEach((s, k) => s.classList.toggle('is-active', k === cur));
    if (prevEl && prevEl !== slides[cur]) { // eski slayd fade-out paytida tagida turadi
      prevEl.classList.add('is-leaving');
      setTimeout(() => prevEl.classList.remove('is-leaving'), 600);
    }
    $('count').textContent = `${cur + 1} / ${slides.length}`;
    $('sub').textContent = `${THEMES[theme]} · ${cur + 1} / ${slides.length}`;
    $('progress').style.width = ((cur + 1) / slides.length * 100) + '%';
    $('prev').disabled = cur === 0;
    $('next').disabled = cur === slides.length - 1;
    try { history.replaceState(null, '', '#s=' + (cur + 1)); } catch { /* file:// */ }
  }
  const next = () => show(cur + 1), prev = () => show(cur - 1);

  function setTheme(t, refit = true) {
    if (!THEMES[t]) t = 'chalkboard';
    theme = t;
    stage.className = 'stage th-' + t;
    app.style.setProperty('--letterbox', getComputedStyle(stage).getPropertyValue('--letterbox'));
    $('theme').value = t;
    $('start-theme').value = t;
    LS('deck.theme', t);
    $('sub').textContent = `${THEMES[t]} · ${cur + 1} / ${slides.length || 0}`;
    if (refit && slides.length) requestAnimationFrame(fitAll);
  }

  function toggleFs() {
    if (document.fullscreenElement) document.exitFullscreen();
    else app.requestFullscreen?.();
  }

  // ───────── Quiz va boshqa hodisalar ─────────
  stage.addEventListener('click', e => {
    const q = e.target.closest('.q');
    if (!q) return;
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

  document.addEventListener('keydown', e => {
    if (/INPUT|TEXTAREA|SELECT/.test(e.target.tagName)) return;
    if (['ArrowRight', 'PageDown', ' '].includes(e.key)) { e.preventDefault(); next(); }
    else if (['ArrowLeft', 'PageUp'].includes(e.key)) { e.preventDefault(); prev(); }
    else if (e.key === 'Home') show(0);
    else if (e.key === 'End') show(slides.length - 1);
    else if (e.key === 'f' || e.key === 'F') toggleFs();
  });

  let tx = null;
  viewport.addEventListener('touchstart', e => { tx = e.touches[0].clientX; }, { passive: true });
  viewport.addEventListener('touchend', e => {
    if (tx === null) return;
    const dx = e.changedTouches[0].clientX - tx; tx = null;
    if (Math.abs(dx) > 60) (dx < 0 ? next : prev)();
  });

  $('next').onclick = next;
  $('prev').onclick = prev;
  $('fs').onclick = toggleFs;
  $('theme').onchange = e => setTheme(e.target.value);
  $('new').onclick = () => { $('start').hidden = false; };
  document.addEventListener('fullscreenchange', () => { app.classList.toggle('is-fs', !!document.fullscreenElement); resize(); });
  window.addEventListener('resize', resize);
  window.addEventListener('hashchange', () => { const n = parseInt((location.hash.match(/s=(\d+)/) || [])[1], 10); if (n) show(n - 1); });

  // ───────── Yuklash (API / namuna / JSON joylash) ─────────
  function load(data) {
    mount(data);
    resize();
    (document.fonts && document.fonts.ready ? document.fonts.ready : Promise.resolve()).then(() => requestAnimationFrame(fitAll));
    fitAll();
  }

  const startEl = $('start'), errEl = $('err');
  const setErr = m => { errEl.textContent = m || ''; };

  async function generate() {
    setErr('');
    const api = $('api').value.trim() || DEFAULT_API;
    const body = {
      topic: $('f-topic').value.trim(), subject: $('f-subject').value.trim(), grade: $('f-grade').value.trim(),
      level: $('f-level').value, lang: $('f-lang').value, brief: $('f-brief').value.trim(),
      theme: $('start-theme').value, images: 0,
    };
    if (!body.topic) return setErr(tr('noTopic'));
    LS('deck.api', api);
    startEl.classList.add('busy');
    try {
      const target = new URL(api, window.location.href);
      const headers = { 'Content-Type': 'application/json', 'Accept': 'application/json' };
      if (target.origin === window.location.origin && target.pathname.startsWith('/api/v1/')) {
        // browser.api rejects the request without this, before the controller runs.
        headers['X-Requested-With'] = 'XMLHttpRequest';
        const tokenResponse = await fetch('/session-token', { credentials: 'same-origin', headers: { 'Accept': 'application/json' } });
        const tokenData = await tokenResponse.json().catch(() => null);
        if (!tokenResponse.ok || !tokenData?.token) throw new Error(tr('serverError'));
        headers['X-CSRF-TOKEN'] = tokenData.token;
      }
      const res = await fetch(target.href, { method: 'POST', credentials: 'same-origin', headers, body: JSON.stringify(body) });
      const data = await res.json().catch(() => null);
      if (!res.ok || !data) throw new Error((data && data.error) || `${tr('serverError')} (${res.status})`);
      if (data.status === 'error') throw new Error(data.error || tr('serverError'));
      load(data);
    } catch (e) {
      setErr(e.message || `${tr('serverError')}`);
    } finally {
      startEl.classList.remove('busy');
    }
  }

  $('gen').onclick = generate;
  $('sample').onclick = () => { setErr(''); try { load(window.SAMPLE_DECK); } catch (e) { setErr(e.message); } };
  $('paste-go').onclick = () => { setErr(''); try { load(JSON.parse($('paste').value)); } catch (e) { setErr(tr('jsonError') + e.message); } };
  $('close-start').onclick = () => { if (slides.length) startEl.hidden = true; };
  $('f-lang').onchange = e => applyUI(e.target.value);

  // Boshlang'ich holat
  $('theme').innerHTML = $('start-theme').innerHTML = Object.entries(THEMES).map(([k, v]) => `<option value="${k}">${v}</option>`).join('');
  const savedApi = LS('deck.api');
  $('api').value = savedApi && !/localhost|127\.0\.0\.1/.test(savedApi) ? savedApi : DEFAULT_API;
  applyUI('uz');
  setTheme(LS('deck.theme') || 'chalkboard', false);
  resize();

  // ?src=URL — tayyor JSON ni GET bilan yuklash (masalan keyinchalik /decks/123)
  const src = new URLSearchParams(location.search).get('src');
  if (src) {
    fetch(src).then(r => r.json()).then(load).catch(e => setErr(tr('loadError') + e.message));
  }

  window.DeckViewer = { load, show, next, prev, setTheme };
})();

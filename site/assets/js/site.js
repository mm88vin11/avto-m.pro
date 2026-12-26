/* AVTO-M · витрина. Без библиотек. Всё работает и без скрипта — здесь улучшения. */
(function () {
  'use strict';
  window.__avtom = true;
  var d = document, html = d.documentElement, body = d.body;
  var B = html.getAttribute('data-base') || ''; // подпапка сайта ('' — корень домена)
  var motion = window.matchMedia('(prefers-reduced-motion: reduce), (update: slow)');
  var reduce = motion.matches;
  if (motion.addEventListener) motion.addEventListener('change', function () { reduce = motion.matches; });
  var $ = function (s, r) { return (r || d).querySelector(s); };
  var $$ = function (s, r) { return Array.prototype.slice.call((r || d).querySelectorAll(s)); };
  function followsLink(e) {
    return !e.defaultPrevented && !e.button && !e.ctrlKey && !e.metaKey && !e.shiftKey && !e.altKey;
  }
  // Возвращаемся по истории только когда предыдущая страница действительно была этим списком.
  // У прямых ссылок, новых вкладок и чужих переходов остаётся обычный адрес из карточки.
  var productBack = $('.product-back');
  if (productBack) productBack.addEventListener('click', function (e) {
    if (!followsLink(e) || history.length < 2 || !productBack.hash.startsWith('#catalog-item-')) return;
    var nav = window.navigation, index = nav && nav.currentEntry && nav.currentEntry.index;
    var previous = typeof index === 'number' ? nav.entries()[index - 1]?.url : d.referrer;
    if (!previous || (typeof index !== 'number' && location.hash)) return;
    var source = new URL(previous), target = new URL(productBack.href);
    if (source.origin !== location.origin || source.pathname !== target.pathname) return;
    // PHP нумерует элементы массивов фильтров при построении обратной ссылки.
    function filtersKey(url) {
      var params = new URLSearchParams();
      url.searchParams.forEach(function (value, key) {
        if (key !== 'focus') params.append(key.replace(/\[\d+\]$/, '[]'), value);
      });
      params.sort();
      return params.toString();
    }
    if (filtersKey(source) !== filtersKey(target)) return;
    e.preventDefault();
    history.back();
  });
  var productEditor = $('[data-product-editor]');
  if (productEditor && productEditor.dataset.productEditor) {
    function openProductEditor() {
      if (!/\/admin\/?$/.test(location.hash)) return false;
      location.replace(productEditor.dataset.productEditor);
      return true;
    }
    if (openProductEditor()) return;
    window.addEventListener('hashchange', openProductEditor);
  }
  var store = {
    get: function (k, def) { try { var v = localStorage.getItem(k); return v ? JSON.parse(v) : def; } catch (e) { return def; } },
    set: function (k, v) { try { localStorage.setItem(k, JSON.stringify(v)); } catch (e) {} }
  };
  var esc = function (s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); };
  var icon = function (n) { return '<svg class="i" aria-hidden="true"><use href="#i-' + n + '"/></svg>'; };
  var plural = function (n, a, b, c) { n = Math.abs(n) % 100; var n1 = n % 10; if (n > 10 && n < 20) return c; if (n1 > 1 && n1 < 5) return b; if (n1 === 1) return a; return c; };
  html.classList.add('ready');

  /* ---------- Метрика (только после согласия) ---------- */
  var mid = body.getAttribute('data-metrika');
  function cookies() { try { return d.cookie; } catch (e) { return ''; } }
  function saveCookie(value) { try { d.cookie = value; } catch (e) {} }
  function readConsent() {
    var saved = cookies();
    if (/(?:^|; *)avtom_consent=necessary(?:;|$)/.test(saved)) return 'necessary';
    if (/(?:^|; *)avtom_consent=all(?:;|$)/.test(saved) && /(?:^|; *)avtom_analytics_v2=1(?:;|$)/.test(saved)) return 'all';
    return null;
  }
  var consent = readConsent(), analyticsStarted = false;
  function metrika() {
    if (analyticsStarted || consent !== 'all') return;
    analyticsStarted = true;
    var gtm = body.getAttribute('data-gtm');
    window.dataLayer = window.dataLayer || [];
    if (gtm && !d.querySelector('script[src*="gtm.js?id='+gtm+'"]')) {
      window.dataLayer.push({'gtm.start':Date.now(), event:'gtm.js'});
      var script = d.createElement('script');
      script.async = true;
      script.src = 'https://www.googletagmanager.com/gtm.js?id='+gtm;
      d.head.appendChild(script);
    }
    if (!mid || window.ym) return;
    d.querySelectorAll('form').forEach(function(form){ form.classList.add('ym-hide-content'); });
    (function (m, e, t, r, i, k, a) { m[i] = m[i] || function () { (m[i].a = m[i].a || []).push(arguments); }; m[i].l = 1 * new Date(); k = e.createElement(t); a = e.getElementsByTagName(t)[0]; k.async = 1; k.src = r; a.parentNode.insertBefore(k, a); })(window, d, 'script', 'https://mc.yandex.ru/metrika/tag.js?id='+mid, 'ym');
    window.ym(+mid, 'init', { clickmap: true, trackLinks: true, accurateTrackBounce: true, webvisor: true, ssr: true, ecommerce:'dataLayer', referrer:d.referrer, url:location.href });
  }
  function goal(name, params) { try { if (consent === 'all' && window.ym && mid) window.ym(+mid, 'reachGoal', name, params || {}); } catch (e) {} }
  window.avtomGoal = goal;
  /* ---------- светлая и тёмная тема ----------
     Выбор: «Авто» (по умолчанию) — тёмная, если так настроено устройство, иначе по времени: с 21:00 до 7:00 тёмная.
     «Светлая» и «Тёмная» запоминаются в cookie avtom_theme на год (это настройка, а не слежка — без согласия на аналитику).
     Смена — плавное перетекание через View Transitions (меняется только прозрачность), при «уменьшении движения» — сразу. */
  var themeMq = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;
  function themeAuto() { var h = new Date().getHours(); return (themeMq && themeMq.matches) || h >= 21 || h < 7 ? 'dark' : 'light'; }
  function themeChoice() { var m = cookies().match(/(?:^|; )avtom_theme=(light|dark|auto)/); return m ? m[1] : 'auto'; }
  var themeTransition;
  function themeApply(choice, animate) {
    if (themeTransition) {
      themeTransition.skipTransition();
      themeTransition = null;
      html.classList.remove('theme-vt');
    }
    var t = choice === 'auto' ? themeAuto() : choice;
    var go = function () {
      html.setAttribute('data-theme', t); html.setAttribute('data-theme-choice', choice);
      var mc = d.querySelector('meta[name="theme-color"]'); if (mc) mc.setAttribute('content', t === 'dark' ? '#0b1220' : '#0a1f4d');
      $$('[data-theme-toggle]').forEach(function (b) { b.setAttribute('aria-pressed', t === 'dark' ? 'true' : 'false'); b.setAttribute('aria-label', t === 'dark' ? 'Светлая тема' : 'Тёмная тема'); });
      $$('[data-theme-set]').forEach(function (b) { b.setAttribute('aria-checked', b.getAttribute('data-theme-set') === choice ? 'true' : 'false'); });
    };
    if (animate && !reduce && d.startViewTransition && html.getAttribute('data-theme') !== t) {
      html.classList.add('theme-vt');
      var vt = themeTransition = d.startViewTransition(function () { if (themeTransition === vt) go(); });
      function finish() {
        if (themeTransition !== vt) return;
        html.classList.remove('theme-vt');
        themeTransition = null;
      }
      vt.finished.then(finish, finish);
    } else go();
  }
  function themeSet(choice) {
    saveCookie('avtom_theme=' + choice + '; path=/; max-age=31536000; SameSite=Lax' + (location.protocol === 'https:' ? '; Secure' : ''));
    themeApply(choice, true);
  }
  themeApply(themeChoice(), false);
  d.addEventListener('click', function (e) {
    var tg = e.target.closest('[data-theme-toggle]');
    if (tg) { themeSet(html.getAttribute('data-theme') === 'dark' ? 'light' : 'dark'); return; }
    var ts = e.target.closest('[data-theme-set]');
    if (ts) themeSet(ts.getAttribute('data-theme-set'));
  });
  if (themeMq && themeMq.addEventListener) themeMq.addEventListener('change', function () { if (themeChoice() === 'auto') themeApply('auto', true); });
  setInterval(function () { if (themeChoice() === 'auto') themeApply('auto', true); }, 60000);
  /* кнопки площадок из данных сервера: [{n — название, u — адрес перехода, c — цвет, i — цвет текста, l — логотип, k — код}] */
  function mpHtml(list, short) {
    return (list || []).map(function (m) {
      var ic = m.l ? '<img class="mp-logo" src="' + esc(m.l) + '" alt="" width="22" height="22" loading="lazy">' : icon('bag');
      var mark = (short || m.k === 'avito') && m.w;
      var word = m.k === 'ymarket' ? 'Яндекс Маркет' : m.k === 'avito' ? 'Avito' : '';
      var text = mark ? '<span class="mp-wordmark"><img src="' + esc(mark) + '" alt="' + (m.k==='wb'?'WB':m.k==='ozon'?'Ozon':'') + '" width="72" height="24" decoding="async">' + (word ? '<span>' + esc(word) + '</span>' : '') + '</span>' : '<span class="mp-l">' + esc(m.n) + '</span><span class="mp-s" aria-hidden="true">' + esc(m.s || m.n) + '</span>';
      return '<a class="btn btn-mp' + (short ? ' btn-mp-sm' : '') + (mark ? ' btn-mp-wordmark' : '') + '" style="--mp:' + esc(m.c) + ';--mp-ink:' + esc(m.i) + '" href="' + esc(m.u) + '" target="_blank" rel="nofollow noopener" data-goal="mp_' + esc(m.k) + '" data-mp="' + esc(m.k) + '" title="Купить на ' + esc(m.n) + '" aria-label="Купить на ' + esc(m.n) + '">' + (mark ? '' : ic) + text + '</a>';
    }).join('');
  }
  window.avtomMp = mpHtml;
  // Плашка сообщает о cookie. Настройки в подвале доступны до и после согласия.
  var cookieBox = $('#cookie'), cookieSettings = $('#cookie-settings'), cookieChoice = $('[data-cookie-analytics]');
  function applyConsent(value) {
    consent = value;
    if (cookieBox) cookieBox.hidden = !!value;
    if (value === 'all') metrika();
    else if (analyticsStarted) location.reload(); // выгружаем уже подключённые счётчики
  }
  function setConsent(value) {
    var attrs = '; path=/; max-age=31536000; SameSite=Lax' + (location.protocol === 'https:' ? '; Secure' : '');
    saveCookie('avtom_consent=' + value + attrs);
    saveCookie('avtom_analytics_v2=1' + attrs);
    applyConsent(value);
  }
  applyConsent(consent);
  // Страница из кэша переходов не должна продолжать аналитику после отзыва.
  window.addEventListener('pageshow', function (e) { if (e.persisted) applyConsent(readConsent()); });
  if (cookieBox) $('[data-cookie="all"]', cookieBox).addEventListener('click', function () { setConsent('all'); });
  if (cookieSettings && cookieChoice) {
    var cookieTrigger = $('[data-cookie-settings]');
    cookieTrigger.addEventListener('click', function () {
      cookieChoice.checked = consent === 'all';
      if (cookieSettings.showModal) cookieSettings.showModal();
      else { cookieSettings.setAttribute('open', ''); cookieChoice.focus(); }
    });
    cookieSettings.addEventListener('click', function (e) {
      var save = e.target.closest('[data-cookie-save]');
      if (!save && e.target !== cookieSettings && !e.target.closest('[data-cookie-close]')) return;
      if (cookieSettings.close) cookieSettings.close();
      else { cookieSettings.removeAttribute('open'); cookieTrigger.focus(); }
      if (save) setConsent(cookieChoice.checked ? 'all' : 'necessary');
    });
  }
  d.addEventListener('click', function (e) {
    var more = e.target.closest('[data-more]');
    if (more) {
      // «Показать ещё»: открываем следующую порцию карточек каталога, фокус — на первую новую
      var grid = more.parentNode.previousElementSibling;
      var rest = grid ? $$('.pc.is-more', grid) : [], step = +more.getAttribute('data-more') || 24;
      rest.slice(0, step).forEach(function (el) { el.classList.remove('is-more'); el.classList.add('is-in'); });
      var first = rest[0] && $('.pc-title a', rest[0]); if (first) first.focus({ preventScroll: true });
      var left = rest.length - step;
      if (left > 0) { $('[data-more-n]', more).textContent = Math.min(step, left); $('small', more).textContent = 'из ' + left; }
      else more.parentNode.hidden = true;
    }
    var g = e.target.closest('[data-goal]');
    if (g) goal(g.getAttribute('data-goal'), g.getAttribute('data-mp') ? { mp: g.getAttribute('data-mp') } : null);
  });

  /* ---------- метки рекламы для заявок ---------- */
  try {
    var sp = new URLSearchParams(location.search), utm = {};
    ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'yclid'].forEach(function (k) { if (sp.get(k)) utm[k] = sp.get(k); });
    if (Object.keys(utm).length) sessionStorage.setItem('avtom-utm', JSON.stringify(utm));
  } catch (e) {}

  /* ---------- тост ---------- */
  var toastEl = $('#toast'), toastT, toastT2;
  function toast(msg, link) {
    if (!toastEl) return;
    clearTimeout(toastT); clearTimeout(toastT2);
    toastEl.innerHTML = icon('check-circle') + '<span>' + esc(msg) + '</span>' + (link ? '<a href="' + link[1] + '">' + esc(link[0]) + '</a>' : '');
    toastEl.classList.remove('is-out'); toastEl.hidden = false; toastEl.style.animation = 'none'; void toastEl.offsetWidth; toastEl.style.animation = '';
    toastT = setTimeout(function () { toastEl.classList.add('is-out'); toastT2 = setTimeout(function () { toastEl.hidden = true; }, 320); }, 3000);
  }

  var head = $('[data-head]'), wide = window.matchMedia('(min-width: 1000px)');
  // Панель браузера может изменить видимую область раньше, чем браузер обновит fixed.
  // Сохраняем штатный bottom, пока границы совпадают. Отступ safe-area уже учтён в CSS.
  var refreshDock = (function () {
    var dock = $('.dock'), viewport = window.visualViewport;
    if (!dock || !viewport) return;
    var bars = [dock, $('[data-buybar]'), $('#toast')].filter(Boolean);
    var frame, settle, width, fullHeight, lastShift = 0, lastKeyboard = false;
    function apply(shift, keyboard) {
      if (lastShift === shift && lastKeyboard === keyboard) return;
      bars.forEach(function (bar) {
        if (shift !== lastShift) {
          if (shift) bar.style.setProperty('--dock-shift', shift + 'px');
          else bar.style.removeProperty('--dock-shift');
        }
        if (keyboard !== lastKeyboard && bar.id !== 'toast') bar.toggleAttribute('data-keyboard', keyboard);
      });
      lastShift = shift;
      lastKeyboard = keyboard;
    }
    function measure() {
      frame = null;
      if (d.hidden) return;
      if (wide.matches || Math.abs(viewport.scale - 1) > .01 || !(viewport.height > 0)) {
        apply(0, false);
        return;
      }
      if (html.classList.contains('filters-on')) return; // Выезд панели временно меняет её координаты.
      var active = d.activeElement;
      var typing = active && !active.readOnly && (active.isContentEditable ||
        /^(?:textarea|text|search|email|tel|url|password|number)$/.test(active.type));
      var height = viewport.height;
      if (!typing || width !== window.innerWidth) fullHeight = Math.max(height, window.innerHeight);
      width = window.innerWidth;
      var keyboard = !!typing && fullHeight - height > Math.max(112, Math.min(180, fullHeight * .2));
      // Прибавляя фактический bottom, исключаем и безопасную зону, и предыдущую поправку.
      var edge = dock.getBoundingClientRect().bottom + parseFloat(getComputedStyle(dock).bottom);
      var distance = edge - height - Math.max(0, viewport.offsetTop || 0);
      apply(Math.abs(distance) > 1 ? Math.round(distance) : 0, keyboard);
    }
    function schedule() {
      if (!frame && (!wide.matches || lastShift || lastKeyboard)) frame = requestAnimationFrame(measure);
    }
    function refresh() {
      schedule();
      clearTimeout(settle);
      // Safari иногда публикует окончательную высоту уже после события.
      settle = setTimeout(schedule, 280);
    }
    ['resize','scroll','scrollend'].forEach(function (name) {
      viewport.addEventListener(name, refresh, { passive: true });
    });
    ['pageshow','resize','orientationchange','scrollend'].forEach(function (name) {
      window.addEventListener(name, refresh, { passive: true });
    });
    ['visibilitychange','focusin','focusout'].forEach(function (name) { d.addEventListener(name, refresh); });
    refresh();
    return refresh;
  })();

  /* ---------- левая колонка главной: закреплена при прокрутке (компьютер) ----------
     Колонка ниже экрана — сверху под синей строкой шапки. Выше экрана — отступ отрицательный: колонка сначала едет со
     страницей, пока не покажется её низ, дальше держится низом у края экрана. Конец — по низу правой колонки (это делает
     сам sticky). Пересчёт — при смене размера окна и высоты колонки, не на прокрутке */
  var side = $('.hm-side');
  if (side) {
    var sideTop = function () {
      if (!wide.matches) { side.style.removeProperty('--side-top'); return; }
      var bar = $('.hbar', head || d), barH = bar ? bar.offsetHeight : 82, gap = 16;
      var h = 0; Array.prototype.forEach.call(side.children, function (c) { h = Math.max(h, c.offsetTop + c.offsetHeight); });
      h -= side.firstElementChild ? side.firstElementChild.offsetTop : 0;
      var vh = window.innerHeight, top = barH + gap;
      side.style.setProperty('--side-top', (h + top + gap <= vh ? top : vh - h - gap) + 'px');
    };
    sideTop();
    window.addEventListener('resize', sideTop, { passive: true });
    if ('ResizeObserver' in window) {
      var sideResize = new ResizeObserver(sideTop);
      Array.prototype.forEach.call(side.children, function (c) { sideResize.observe(c); });
    }
  }

  /* ---------- боковое меню: на компьютере выезжает слева («Каталог продукции»), на телефоне справа (кнопка меню) ---------- */
  var menu = $('#menu'), menuPanel = menu && $('.drawer-panel', menu), menuFrom = null, menuT;
  // На Android системная команда «Назад» закрывает верхнюю панель без добавления фиктивного адреса.
  var layerWatcher;
  function watchLayers() {
    if (!window.CloseWatcher) return;
    var visible = menuOpen() || filters?.classList.contains('is-open') || (lb && !lb.hidden);
    if (visible && !layerWatcher) {
      layerWatcher = new CloseWatcher();
      layerWatcher.onclose = closeLayers;
    } else if (!visible && layerWatcher) {
      layerWatcher.destroy();
      layerWatcher = null;
    }
  }
  function closeLayers() {
    if (menuOpen()) setMenu(false);
    closeFilters();
    closeLightbox();
  }
  function dismissOverlays() {
    closeLayers();
    $$('dialog[open]').forEach(function (dialog) { dialog.close?.(); });
  }
  window.addEventListener('pagehide', dismissOverlays);
  window.addEventListener('popstate', dismissOverlays);
  function menuOpen() { return menu && !menu.hidden && menu.classList.contains('is-open'); }
  function setMenu(open, from) {
    if (!menu || open === menuOpen()) return;
    clearTimeout(menuT);
    if (open) {
      menuFrom = from || null;
      menu.inert = false; menu.hidden = false;
      menu.classList.add('is-open');
      html.classList.add('menu-on');
      var c = $('.drawer-close', menu); if (c) c.focus({ preventScroll: true });
    } else {
      menu.classList.remove('is-open');
      html.classList.remove('menu-on');
      menuT = setTimeout(function () { menu.hidden = true; }, reduce ? 0 : 160);
      if (menuFrom) menuFrom.focus({ preventScroll: true });
      menu.inert = true;
    }
    $$('[data-menu-open]').forEach(function (b) { b.setAttribute('aria-expanded', open ? 'true' : 'false'); });
    watchLayers();
  }
  $$('[data-menu-open]').forEach(function (b) { b.addEventListener('click', function () { setMenu(!menuOpen(), b); }); });
  if (menu) {
    menu.addEventListener('click', function (e) { if (e.target.closest('[data-menu-close]') || e.target.closest('a')) setMenu(false); });
    menu.addEventListener('keydown', function (e) { // фокус остаётся внутри открытого меню
      if (e.key !== 'Tab') return;
      var f = $$('a[href], button', menuPanel), i = f.indexOf(d.activeElement);
      if (e.shiftKey && i <= 0) { e.preventDefault(); f[f.length - 1].focus(); }
      else if (!e.shiftKey && i === f.length - 1) { e.preventDefault(); f[0].focus(); }
    });
  }
  d.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !$('dialog[open]')) closeLayers(); });

  if (head && 'ResizeObserver' in window) new ResizeObserver(function(){
    html.style.setProperty('--sticky-head-height',head.offsetHeight+'px');
  }).observe(head);

  /* ---------- поиск с подсказками ---------- */
  $$('[data-search]').forEach(function (form) {
    var input = $('textarea, input', form), box = $('.suggest', form), timer, ctrl, idx = -1;
    var rendered = '';
    function hide() {
      if (idx >= 0) {
        var selected = $('.is-on', box);
        if (selected) { selected.classList.remove('is-on'); selected.setAttribute('aria-selected', 'false'); }
        input.removeAttribute('aria-activedescendant');
      }
      box.hidden = true; idx = -1; input.setAttribute('aria-expanded', 'false');
    }
    function cancel() { clearTimeout(timer); if (ctrl) ctrl.abort(); hide(); }
    function show() { box.hidden = false; input.setAttribute('aria-expanded', 'true'); }
    function mark(t, q) { var w = q.trim().split(/\s+/)[0]; if (!w || w.length < 2) return esc(t); var i = t.toLowerCase().indexOf(w.toLowerCase()); return i < 0 ? esc(t) : esc(t.slice(0, i)) + '<mark>' + esc(t.slice(i, i + w.length)) + '</mark>' + esc(t.slice(i + w.length)); }
    function render(r, q) {
      idx=-1;
      var h = r.fixed ? '<p class="sg-fix">Искали «' + esc(r.fixed) + '»</p>' : (r.fuzzy && r.items.length ? '<p class="sg-fix">Похожие результаты</p>' : '');
      if (r.models && r.models.length) { h += '<p class="sg-h">Автомобили</p>'; r.models.forEach(function (m) { h += '<a class="sg-item" role="option" href="' + m.url + '"><span class="sg-ph" style="display:grid;place-items:center;color:#0a5cff">' + icon('car') + '</span><span><b>' + mark(m.name, q) + '</b><small>Все детали для модели</small></span></a>'; }); }
      if (r.items.length) { h += '<p class="sg-h">Товары</p>'; r.items.forEach(function (p) { h += '<a class="sg-item" role="option" href="' + esc(p.url+'?from='+encodeURIComponent('/search?q='+encodeURIComponent(q))) + '">' + (p.img ? '<img src="' + p.img + '" alt="" width="48" height="48">' : '<span class="sg-ph"></span>') + '<span><b>' + mark(p.name, q) + '</b><small>' + esc(p.sku) + ' · ' + esc(p.compat) + '</small></span></a>'; }); }
      if (!r.items.length && !(r.models || []).length) h = '<p class="sg-empty">Ничего не нашли. Попробуйте артикул, номер детали или модель автомобиля.</p>';
      else if (r.total > r.items.length) h += '<a class="sg-all" role="option" href="' + B + '/search?q=' + encodeURIComponent(q) + '">Показать все — ' + r.total + icon('arrow') + '</a>';
      box.innerHTML = h; box.scrollTop = 0; rendered = q; show();
    }
    function suggest(e) {
      cancel();
      var q = input.value.trim();
      if (e.isComposing || q.length < 2) return;
      timer = setTimeout(function () {
        ctrl = window.AbortController ? new AbortController() : null;
        var request = ctrl;
        fetch(B + '/api/search?q=' + encodeURIComponent(q), request ? { signal: request.signal } : {})
          .then(function (r) { return r.json(); }).then(function (r) {
            if (!request?.signal.aborted && d.activeElement === input && input.value.trim() === q) render(r, q);
          }).catch(function () {});
      }, 180);
    }
    input.addEventListener('input', suggest);
    input.addEventListener('compositionend', suggest);
    input.addEventListener('keydown', function (e) {
      var items = box.hidden ? [] : $$('.sg-item, .sg-all', box);
      if (e.key==='Enter' && !e.isComposing) {
        e.preventDefault();
        if (items[idx]) location.href=items[idx].href;
        else form.requestSubmit();
        return;
      }
      if (e.key === 'Escape') { cancel(); return; }
      if (!items.length || (e.key !== 'ArrowDown' && e.key !== 'ArrowUp')) return;
      e.preventDefault();
      idx = idx < 0 ? (e.key === 'ArrowDown' ? 0 : items.length - 1) :
        (idx + (e.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length;
      items.forEach(function (item, i) {
        item.classList.toggle('is-on', i === idx);
        item.setAttribute('aria-selected', String(i === idx));
      });
      items[idx].id = box.id + '-item-' + idx;
      input.setAttribute('aria-activedescendant', items[idx].id);
      var itemRect = items[idx].getBoundingClientRect(), boxRect = box.getBoundingClientRect();
      if (itemRect.bottom > boxRect.bottom) box.scrollTop += itemRect.bottom - boxRect.bottom;
      else if (itemRect.top < boxRect.top) box.scrollTop -= boxRect.top - itemRect.top;
    });
    d.addEventListener('click', function (e) { if (!form.contains(e.target)) cancel(); });
    window.addEventListener('pagehide', cancel);
    window.addEventListener('popstate', cancel);
    input.addEventListener('focus', function () { if (rendered && rendered === input.value.trim()) show(); });
    form.addEventListener('focusout', function (e) { if (!form.contains(e.relatedTarget)) cancel(); });

  });

  /* ---------- подбор по автомобилю ---------- */
  var tree = []; try { tree = JSON.parse(($('#car-tree') || {}).textContent || '[]'); } catch (e) {}
  var findMake = function (s) { for (var i = 0; i < tree.length; i++) if (tree[i].s === s) return tree[i]; return null; };
  var findModel = function (mk, s) { if (!mk) return null; for (var i = 0; i < mk.m.length; i++) if (mk.m[i].s === s) return mk.m[i]; return null; };
  function fill(sel, opts, first, keep) {
    var cur = keep ? sel.value : '';
    sel.innerHTML = '<option value="">' + first + '</option>' + opts.map(function (o) { return '<option value="' + esc(o[0]) + '"' + (o[0] === cur ? ' selected' : '') + '>' + esc(o[1]) + '</option>'; }).join('');
    sel.disabled = !opts.length;
  }
  function pickerInit(p) {
    if (p.__fields) return;
    var f = {}; ['make', 'model', 'year', 'body', 'engine'].forEach(function (k) { f[k] = $('[data-pk="' + k + '"]', p); });
    if (!f.make) return;
    function mark() { ['make', 'model', 'year', 'body', 'engine'].forEach(function (k) { if (f[k]) f[k].classList.toggle('has-value', !!f[k].value); }); }
    function onMake() { var mk = findMake(f.make.value); fill(f.model, mk ? mk.m.map(function (m) { return [m.s, m.n]; }) : [], mk ? 'Любая модель' : 'Сначала марка'); onModel(); }
    function onModel() {
      var md = findModel(findMake(f.make.value), f.model.value), years = [];
      if (md && md.yf) for (var y = md.yt || new Date().getFullYear(); y >= md.yf; y--) years.push([String(y), String(y)]);
      fill(f.year, years, 'Любой год');
      fill(f.body, md ? md.b.map(function (b) { return [b, b]; }) : [], 'Любой кузов');
      fill(f.engine, md ? md.e.map(function (e) { return [e, e + ' л']; }) : [], 'Любой');
      mark();
    }
    f.make.addEventListener('change', onMake);
    f.model.addEventListener('change', onModel);
    ['year', 'body', 'engine'].forEach(function (k) { f[k].addEventListener('change', mark); });
    mark();
    // подставляем сохранённый автомобиль, если поле пустое и машины нет в адресе
    var g = store.get('avtom-car', null);
    if (g && !f.make.value && !p.closest('[data-filters]') && findMake(g.make)) {
      f.make.value = g.make; onMake();
      if (g.model && findModel(findMake(g.make), g.model)) { f.model.value = g.model; onModel(); }
      ['year', 'body', 'engine'].forEach(function (k) { if (g[k]) { f[k].value = g[k]; } }); mark();
    }
    var form = p.tagName === 'FORM' ? p : null;
    if (form) form.addEventListener('submit', function () { saveCar(f); });
    p.__fields = f;
  }
  function carFromFields(f) { var o = {}; ['make', 'model', 'year', 'body', 'engine'].forEach(function (k) { o[k] = f[k] && !f[k].disabled ? f[k].value : ''; }); return o; }
  function saveCar(f) {
    var c = carFromFields(f); if (!c.make) return;
    var mk = findMake(c.make), md = findModel(mk, c.model);
    c.label = [mk ? mk.n : '', md ? md.n : '', c.year, c.body ? c.body.toLowerCase() : ''].filter(Boolean).join(' ');
    store.set('avtom-car', c); goal('pick_used');
  }
  $$('[data-picker]').forEach(pickerInit);
  var pf = $('[data-param-form]');
  if (pf) { var cs = $('[data-cat-select]', pf); cs.addEventListener('change', function () { pf.action = cs.value; }); pf.addEventListener('submit', function () { pf.action = cs.value; $$('input', pf).forEach(function (i) { if (!i.value) i.disabled = true; }); var b = $('select[name="brand[]"]', pf); if (b && !b.value) b.disabled = true; goal('pick_used'); }); }
  // «мой автомобиль» в шапке
  function carQuery(c) { return ['make', 'model', 'year', 'body', 'engine'].filter(function (k) { return c[k]; }).map(function (k) { return k + '=' + encodeURIComponent(c[k]); }).join('&'); }
  function renderGarage() {
    var c = store.get('avtom-car', null);
    $$('[data-garage], [data-garage-inline]').forEach(function (g) {
      if (!c || !c.label) { g.hidden = true; return; }
      g.hidden = false;
      g.className = 'garage';
      g.innerHTML = '<a href="' + B + '/catalog?' + carQuery(c) + '" title="Показать детали для моей машины">' + icon('car') + '<span>' + esc(c.label) + '</span></a><button type="button" aria-label="Забыть автомобиль" data-garage-clear>' + icon('close') + '</button>';
    });
  }
  renderGarage();
  window.avtomGarage = renderGarage;
  d.addEventListener('click', function (e) { if (e.target.closest('[data-garage-clear]')) { store.set('avtom-car', null); renderGarage(); toast('Автомобиль забыт'); } });

  /* ---------- список запроса и сравнение ---------- */
  function storedItems(key) {
    var rows = store.get(key, []), items = [], seen = new Set();
    if (!Array.isArray(rows)) return items;
    rows.forEach(function (row) {
      var value = row && typeof row === 'object' ? row.id : row;
      if (!/^\d+$/.test(value) || !Number.isSafeInteger(+value) || +value < 1 || seen.has(+value)) return;
      seen.add(+value);
      var qty = Math.min(99, Math.max(1, Math.floor(Number(row.qty) || 1)));
      items.push(key === 'avtom-cart' ? { id: +value, qty: qty } : +value);
    });
    return items;
  }
  var cart = storedItems('avtom-cart'), cmp = storedItems('avtom-cmp');
  function inCart(id) { return cart.some(function (x) { return x.id === id; }); }
  function counts() {
    $$('[data-count="cart"]').forEach(function (b) { var n = cart.length; b.textContent = n; b.hidden = !n; });
    $$('[data-count-text="cart"]').forEach(function (b) { var n = cart.length; b.textContent = n + ' ' + plural(n, 'товар', 'товара', 'товаров'); });
    $$('[data-count="compare"]').forEach(function (b) { var n = cmp.length; b.textContent = n; b.hidden = !n; });
    $$('[data-cart]').forEach(function (b) { var on = inCart(+b.getAttribute('data-cart')); b.setAttribute('aria-pressed', on ? 'true' : 'false'); var s = $('span', b); if (s) s.textContent = on ? 'В корзине' : 'В корзину'; var u = $('use', b); if (u) u.setAttribute('href', on ? '#i-check' : '#i-plus'); });
    $$('[data-compare]').forEach(function (b) { var on = cmp.indexOf(+b.getAttribute('data-compare')) >= 0; b.setAttribute('aria-pressed', on ? 'true' : 'false'); var s = $('span', b); if (s) s.textContent = on ? 'В сравнении' : 'Сравнить'; });
  }
  counts();
  window.avtomCounts = counts;
  window.avtomToast = toast;
  // Другие вкладки и возврат из кэша браузера меняют не только счётчик, но и состав заявки.
  function refreshLists() {
    var nextCart = storedItems('avtom-cart'), nextCmp = storedItems('avtom-cmp');
    var changedCart = JSON.stringify(cart) !== JSON.stringify(nextCart), changedCmp = cmp.join() !== nextCmp.join();
    if (!changedCart && !changedCmp) return;
    cart = nextCart; cmp = nextCmp; counts();
    if (cartPage && changedCart) renderCart();
    if (cmpBox && changedCmp) renderCompare();
  }
  window.addEventListener('storage', function (e) {
    if (!e.key || e.key === 'avtom-cart' || e.key === 'avtom-cmp') refreshLists();
  });
  window.addEventListener('pageshow', function (e) { if (e.persisted) refreshLists(); });
  d.addEventListener('click', function (e) {
    var b = e.target.closest('[data-cart]');
    if (b) {
      var id = +b.getAttribute('data-cart');
      if (inCart(id)) { cart = cart.filter(function (x) { return x.id !== id; }); toast('Убрали из корзины'); }
      else if (cart.length >= 50) { toast('В одной заявке до 50 разных товаров. Отправьте текущую корзину.', ['Корзина', B + '/cart']); return; }
      else { cart.push({ id: id, qty: 1 }); toast('Добавили в корзину', cartPage ? null : ['Открыть', B + '/cart']); }
      store.set('avtom-cart', cart); counts();
      if (cartPage) renderCart();
      return;
    }
    var c = e.target.closest('[data-compare]');
    if (c) {
      var cid = +c.getAttribute('data-compare'), i = cmp.indexOf(cid);
      if (i >= 0) { cmp.splice(i, 1); toast('Убрали из сравнения'); }
      else { if (cmp.length >= 6) cmp.shift(); cmp.push(cid); toast('Добавили к сравнению', ['Сравнить', B + '/compare']); }
      store.set('avtom-cmp', cmp); counts();
    }
  });

  /* ---------- формы заявок ---------- */
  // 30.11: стирание работает через скобки, пробелы и тире — если стёрли знак маски, уходит цифра перед ним;
  // курсор остаётся на месте правки, а не прыгает в конец
  function maskPhone(inp) {
    var prev = '';
    function fmt(v) {
      var r = '+7';
      if (v.length > 1) r += ' (' + v.slice(1, 4);
      if (v.length > 4) r += ') ' + v.slice(4, 7);
      if (v.length > 7) r += '-' + v.slice(7, 9);
      if (v.length > 9) r += '-' + v.slice(9, 11);
      return v.length > 1 ? r : '';
    }
    function digitsBefore(str, pos) { return str.slice(0, pos).replace(/\D/g, '').length; }
    inp.addEventListener('input', function (e) {
      var raw = inp.value, caret = inp.selectionStart == null ? raw.length : inp.selectionStart;
      var v = raw.replace(/\D/g, ''), del = e.inputType && e.inputType.indexOf('delete') === 0;
      var at = digitsBefore(raw, caret);
      if (del && v === prev.replace(/\D/g, '') && v.length) {
        // стёрли скобку, пробел или тире: убираем цифру слева (Backspace) или справа (Delete)
        var k = e.inputType === 'deleteContentForward' ? at : at - 1;
        if (k >= 1) { v = v.slice(0, k) + v.slice(k + 1); at = e.inputType === 'deleteContentForward' ? at : at - 1; }
      }
      if (v[0] === '8') v = '7' + v.slice(1);
      if (v && v[0] !== '7') { v = '7' + v; at++; }
      v = v.slice(0, 11);
      var out = fmt(v);
      inp.value = out; prev = out;
      // курсор — после той же по счёту цифры
      var pos = out.length;
      if (at < v.length) { var n = 0; for (var i = 0; i < out.length; i++) { if (/\d/.test(out[i])) { n++; if (n === Math.max(1, at)) { pos = i + 1; break; } } } }
      try { if (d.activeElement === inp) inp.setSelectionRange(pos, pos); } catch (er) {}
    });
    inp.addEventListener('focus', function () { if (!inp.value) { inp.value = '+7 ('; prev = inp.value; } });
    inp.addEventListener('blur', function () { if (inp.value.replace(/\D/g, '').length <= 1) { inp.value = ''; prev = ''; } });
  }
  $$('[data-phone]').forEach(maskPhone);
  function setErr(form, name, msg) {
    var inp = form.elements[name]; if (!inp || !inp.closest) return false;
    var fld = inp.closest('.field'); if (!fld) return false;
    fld.classList.toggle('is-err', !!msg);
    var p = $('.field-err', fld); if (p) { p.textContent = msg || ''; p.hidden = !msg; }
    if (msg) inp.setAttribute('aria-invalid', 'true'); else inp.removeAttribute('aria-invalid');
    return true;
  }
  function itemsHtml(items) { return items.map(function (p) { return '<div><b>' + esc(p.sku) + '</b> · ' + esc(p.name) + (p.qty > 1 ? ' <small>× ' + p.qty + '</small>' : '') + '</div>'; }).join(''); }
  function bindLeadForm(form) {
    form.addEventListener('input', function (e) { if (e.target.name) setErr(form, e.target.name, ''); });
    form.addEventListener('change', function (e) { if (e.target.name === 'consent') setErr(form, 'consent', ''); });
    form.addEventListener('submit', function (e) {
      e.preventDefault();
      var btn = $('button[type="submit"]', form), errBox = $('[data-form-error]', form);
      if (btn.disabled) return;
      errBox.hidden = true;
      var ok = true;
      if (!form.elements.name.value.trim()) { setErr(form, 'name', 'Как к вам обращаться?'); ok = false; }
      if (form.elements.phone.value.replace(/\D/g, '').length !== 11) { setErr(form, 'phone', 'Проверьте номер: нужно 10 цифр после +7.'); ok = false; }
      if (!form.elements.privacy.checked) { setErr(form, 'privacy', 'Подтвердите принятие политики конфиденциальности.'); ok = false; }
      if (!form.elements.consent.checked) { setErr(form, 'consent', 'Нужно согласие на обработку персональных данных.'); ok = false; }
      if (form.elements.company && !form.elements.company.value.trim()) { setErr(form, 'company', 'Укажите компанию или сервис.'); ok = false; }
      if (form.elements.kind.value === 'support' && form.elements.comment && !form.elements.comment.value.trim()) { setErr(form, 'comment', 'Опишите, что случилось, — так поможем быстрее.'); ok = false; }
      if (form.elements.vin && ['availability', 'cart', 'pick', 'vin', 'question'].indexOf(form.elements.kind.value) >= 0 && !form.elements.vin.value.trim()) { setErr(form, 'vin', 'Укажите VIN-номер или номер кузова — он есть в свидетельстве о регистрации (СТС).'); ok = false; }
      if (!ok) { var f = $('.is-err input, .is-err textarea', form); if (f) f.focus(); return; }
      var data = {}; new FormData(form).forEach(function (v, k) { data[k] = v; });
      data.consent = form.elements.consent.checked ? 1 : 0;
      try { data.items = JSON.parse(data.items || '[]'); } catch (x) { data.items = []; }
      data.page = location.pathname + location.search;
      var car = store.get('avtom-car', null);
      if (car && car.make) { data.car_make = car.make; data.car_model = car.model; data.car_year = car.year; data.car_body = car.body; data.car_engine = car.engine; }
      try { var u = JSON.parse(sessionStorage.getItem('avtom-utm') || '{}'); for (var k in u) data[k] = u[k]; } catch (x) {}
      btn.classList.add('is-loading'); btn.disabled = true;
      fetch(B + '/api/lead', { method: 'POST', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' }, body: JSON.stringify(data) })
        .then(function (r) { return r.json(); })
        .then(function (r) {
          btn.classList.remove('is-loading'); btn.disabled = false;
          if (!r.ok) {
            var rest = [];
            Object.keys(r.errors || {}).forEach(function (k) { if (!setErr(form, k, r.errors[k])) rest.push(r.errors[k]); });
            if (rest.length) { errBox.textContent = rest.join(' '); errBox.hidden = false; }
            if (data.kind === 'cart' && r.errors && r.errors.items) renderCart(false, true);
            var f = $('.is-err input, .is-err textarea', form); if (f) f.focus();
            return;
          }
          goal('lead_sent', { kind: data.kind }); goal('lead_' + data.kind);
          if (data.kind === 'cart') {
            // Пока сервер принимал заявку, покупатель мог добавить товар в другой вкладке.
            cart = cart.filter(function (x) { return !data.items.some(function (sent) { return sent.id === x.id && sent.qty === x.qty; }); });
            store.set('avtom-cart', cart); counts();
          }
          onLeadDone(form, r.number || r.id);
        })
        .catch(function () { btn.classList.remove('is-loading'); btn.disabled = false; errBox.textContent = 'Нет связи с сервером. Проверьте интернет и попробуйте ещё раз — введённые данные сохранились.'; errBox.hidden = false; });
    });
  }
  $$('[data-lead-form]').forEach(bindLeadForm);
  /* ---------- подбор: вкладки «По марке» / «По VIN» ---------- */
  function pickTab(name, focus) {
    var tabs = $$('[data-pick-tab]'); if (!tabs.length) return false;
    tabs.forEach(function (t) {
      var on = t.getAttribute('data-pick-tab') === name, pane = d.getElementById(t.getAttribute('aria-controls'));
      t.setAttribute('aria-selected', on ? 'true' : 'false'); t.tabIndex = on ? 0 : -1; if (pane) pane.hidden = !on;
    });
    if (focus) { var inp = name === 'vin' ? $('#pick-vin [data-vin]') : $('#pp-car select'); if (inp) inp.focus({ preventScroll: true }); }
    return true;
  }
  d.addEventListener('click', function (e) {
    var t = e.target.closest('[data-pick-tab]');
    if (t) { pickTab(t.getAttribute('data-pick-tab'), false); return; }
    var v = e.target.closest('[data-vin-open]');
    if (v) {
      var box = $('#pick-vin');
      if (box) { e.preventDefault(); pickTab('vin', true); box.closest('section').scrollIntoView({ behavior: reduce ? 'auto' : 'smooth', block: 'center' }); }
    }
  });
  d.addEventListener('keydown', function (e) {
    var t = e.target.closest && e.target.closest('[data-pick-tab]'); if (!t || (e.key !== 'ArrowRight' && e.key !== 'ArrowLeft')) return;
    var all = $$('[data-pick-tab]'), i = all.indexOf(t), n = all[(i + (e.key === 'ArrowRight' ? 1 : all.length - 1)) % all.length];
    pickTab(n.getAttribute('data-pick-tab'), false); n.focus();
  });
  if (location.hash === '#vin' || location.hash === '#pick-vin') pickTab('vin', false);
  // VIN и номер кузова — заглавными латинскими, без пробелов, пока человек печатает
  d.addEventListener('input', function (e) {
    if (!e.target.matches || !e.target.matches('[data-vin]')) return;
    var el = e.target, pos = el.selectionStart, v = el.value, map = { 'А': 'A', 'В': 'B', 'Е': 'E', 'К': 'K', 'М': 'M', 'Н': 'H', 'О': 'O', 'Р': 'P', 'С': 'C', 'Т': 'T', 'Х': 'X', 'У': 'Y' };
    var nv = v.toUpperCase().replace(/[АВЕКМНОРСТХУ]/g, function (c) { return map[c]; }).replace(/\s+/g, '');
    if (nv !== v) { el.value = nv; try { el.setSelectionRange(Math.min(pos, nv.length), Math.min(pos, nv.length)); } catch (x) {} }
  });

  function onLeadDone(form, id) {
    store.set('avtom-lead-sent', Date.now());
    var modal = form.closest('dialog');
    form.reset();
    if (modal) { $('[data-modal-body]', modal).hidden = true; var dn = $('[data-modal-done]', modal); dn.hidden = false; $('[data-done-id]', dn).textContent = id; $('button', dn).focus(); }
    else {
      var box = d.createElement('div'); box.className = 'form-done';
      box.innerHTML = '<div class="done-mark" aria-hidden="true"><svg viewBox="0 0 52 52"><circle cx="26" cy="26" r="24"/><path d="m15 27 7 7 15-16"/></svg></div><h3>Заявка отправлена</h3><p class="muted">Менеджер перезвонит в рабочее время. Номер заявки: <b>' + id + '</b>.</p>';
      if (form.closest('[data-cart-form]')) {
        // Когда корзина опустеет, форма скроется. Подтверждение остаётся в видимой части списка.
        var last = $('.form-done', cartPage);
        if (last) last.remove();
        box.classList.add('panel'); box.setAttribute('role', 'status'); box.tabIndex = -1;
        $('.cart-list', cartPage).prepend(box);
        renderCart(true);
        box.focus({ preventScroll: true }); box.scrollIntoView({ block: 'center' });
      } else form.replaceWith(box);
    }
  }
  // модальное окно
  var modal = $('#lead-modal');
  function openLead(kind, title, ids) {
    if (!modal) return;
    var form = $('form', modal);
    $('[data-modal-body]', modal).hidden = false; $('[data-modal-done]', modal).hidden = true;
    form.elements.kind.value = kind;
    $('[data-modal-title]', modal).textContent = title || 'Заявка';
    var leads = { availability: 'Спросите о наличии, сроках или совместимости. С VIN-номером или номером кузова проверим точно по каталогу.', pick: 'Напишите марку, модель и год или пришлите VIN-номер — подскажем, что подойдёт.', vin: 'Пришлите VIN-номер или номер кузова (FRAME) — подберём детали по каталогу производителя и перезвоним.', support: 'Вопрос по заказу, возврату, качеству или совместимости — опишите, что случилось, и оставьте телефон. Ответим в рабочее время.', question: 'Задайте вопрос — ответим в рабочее время.' };
    $('[data-modal-lead]', modal).textContent = leads[kind] || leads.question;
    var support = kind === 'support', vf = $('[data-vin-field]', form);
    if (vf) vf.hidden = support;
    var cl = $('[data-comment-text]', form), co = $('[data-comment-opt]', form);
    if (cl) cl.textContent = support ? 'Опишите ситуацию' : 'Комментарий';
    if (co) co.hidden = support;
    if (form.elements.comment) { form.elements.comment.required = support; form.elements.comment.placeholder = support ? 'Номер заказа, что купили и что случилось' : 'Что важно знать менеджеру'; }
    var itemsBox = $('[data-items]', form);
    form.elements.items.value = JSON.stringify(ids.map(function (i) { return { id: i, qty: 1 }; }));
    itemsBox.hidden = !ids.length; itemsBox.innerHTML = '';
    if (ids.length) fetch(B + '/api/products?ids=' + ids.join(',')).then(function (r) { return r.json(); }).then(function (r) { itemsBox.innerHTML = itemsHtml(r.items); });
    var car = store.get('avtom-car', null), ct = $('[data-car-text]', form);
    if (ct && car && car.label && !ct.value) ct.value = car.label;
    if (modal.showModal) modal.showModal(); else modal.setAttribute('open', '');
    setTimeout(function () { form.elements.name.focus(); }, 60);
  }
  d.addEventListener('click', function (e) {
    var b = e.target.closest('[data-lead]');
    if (b) { e.preventDefault(); var pid = b.getAttribute('data-product-id'); openLead(b.getAttribute('data-lead'), b.getAttribute('data-title'), pid ? [+pid] : []); }
    if (e.target.closest('[data-modal-close]') && modal) modal.close();
  });
  if (modal) modal.addEventListener('click', function (e) { if (e.target === modal) modal.close(); });

  /* ---------- окно при уходе с сайта (настраивается в админке: Страницы → Окно при уходе) ---------- */
  var xp = $('[data-xpop]');
  if (xp && xp.showModal) {
    var xpForce = xp.hasAttribute('data-force'), xpDays = +xp.getAttribute('data-days') || 3, xpDelay = (+xp.getAttribute('data-delay') || 0) * 1000, xpMob = (+xp.getAttribute('data-mobile') || 0) * 1000, xpT0 = Date.now(), xpDone = false;
    var xpCan = function () {
      if (xpForce) return true;
      if (xpDone || menuOpen() || $('dialog[open]') || (cookieBox && !cookieBox.hidden)) return false;
      if (Date.now() - xpT0 < xpDelay) return false;
      if (Date.now() - (+store.get('avtom-xpop', 0)) < xpDays * 864e5) return false;
      return !store.get('avtom-lead-sent', 0) || Date.now() - store.get('avtom-lead-sent', 0) > 30 * 864e5;
    };
    var xpShow = function () { if (!xpCan()) return; xpDone = true; xpForce = false; store.set('avtom-xpop', Date.now()); xp.showModal(); goal('xpop_show'); };
    if (xpForce) setTimeout(xpShow, 500);
    if (matchMedia('(hover: hover) and (pointer: fine)').matches) {
      d.addEventListener('mouseout', function (e) { if (!e.relatedTarget && e.clientY <= 4) xpShow(); });
    } else if (xpMob) setTimeout(xpShow, xpMob);
    xp.addEventListener('click', function (e) {
      if (e.target === xp || e.target.closest('[data-xpop-close]')) xp.close();
      if (e.target.closest('[data-lead]')) xp.close();
      var cp = e.target.closest('[data-xpop-copy]');
      if (cp) { var code = $('[data-xpop-code]', xp).textContent; try { navigator.clipboard.writeText(code).then(function () { cp.textContent = 'Скопировано'; }); } catch (er) {} }
    });
  }

  /* ---------- каталог: фильтры ---------- */
  var filters = $('#filters'), backdrop = $('.filters-backdrop'), filterFrom;
  function openFilters(focusCar, from) {
    if (!filters) return;
    filterFrom = from || $('.filters-open');
    filters.classList.add('is-open');
    html.classList.add('filters-on');
    if (backdrop) backdrop.hidden = false;
    body.style.overflow = 'hidden';
    var target = (focusCar && $('[data-pk="make"]', filters)) || $('[data-close-filters]', filters);
    if (target) target.focus({ preventScroll: true });
    watchLayers();
  }
  function closeFilters() {
    if (!filters || !filters.classList.contains('is-open')) return;
    filters.classList.remove('is-open');
    html.classList.remove('filters-on');
    if (backdrop) backdrop.hidden = true;
    body.style.overflow = '';
    if (filterFrom && filterFrom.isConnected) filterFrom.focus({ preventScroll: true });
    filterFrom = null;
    watchLayers();
    if (refreshDock) refreshDock();
  }
  if (wide.addEventListener) wide.addEventListener('change', function () { if (wide.matches) closeFilters(); });
  window.closeFilters = closeFilters;
  var isDesktop = function () { return window.matchMedia('(min-width: 1000px)').matches; };
  d.addEventListener('click', function (e) {
    var o = e.target.closest('[data-open-filters]');
    if (o) { if (isDesktop()) { var m = $('#f-car [data-pk="make"]'); if (m) { m.scrollIntoView({ block: 'center', behavior: reduce ? 'auto' : 'smooth' }); m.focus({ preventScroll: true }); } } else openFilters(o.getAttribute('data-open-filters') === 'car', o); }
    if (e.target.closest('[data-close-filters]')) closeFilters();
  });
  function cleanQuery(form) {
    var p = new URLSearchParams(new FormData(form)), out = new URLSearchParams();
    p.forEach(function (v, k) { if (v !== '') out.append(k, v); });
    return out.toString();
  }
  var restoreCatalog, cancelCatalog;
  function catalogPath() { return location.pathname + location.search; }
  function catalogKey() { return window.navigation?.currentEntry?.key || catalogPath(); }
  function rememberCatalog(position, url) {
    history.replaceState(Object.assign({}, history.state, { catalogPos:position }), '', url || location.href);
  }
  function restoreCatalogPosition() {
    var pos = catalogOffsets.get(catalogKey()) || history.state?.catalogPos;
    catalogOffsets.delete(catalogKey());
    if (!pos) return;
    var card = pos.id && d.getElementById('catalog-item-' + pos.id);
    var top = card ? window.scrollY + card.getBoundingClientRect().top - pos.offset : pos.y;
    if (Number.isFinite(top)) window.scrollTo({ top:top, behavior:'instant' });
  }
  function bindCatalog(root) {
    var form = $('[data-filters]', root); if (!form) return;
    var directory = $('[data-category-directory]',root);
    var sectionResize;
    if (directory) {
      var sectionNav = $('nav',directory), sectionButton = $('[data-section-expand]',directory);
      var links = $$('a',sectionNav);
      function fitChips() {
        var columns = Number(getComputedStyle(sectionNav).getPropertyValue('--directory-columns'));
        var visible = columns * 2;
        var overflow = links.length > visible;
        var open = sectionButton.getAttribute('aria-expanded') === 'true';
        directory.classList.toggle('has-more',overflow);
        sectionButton.hidden = !overflow;
        links.forEach(function (link,i) { link.inert = overflow && !open && i >= visible; });
      }
      sectionButton.addEventListener('click',function () {
        var open = sectionButton.getAttribute('aria-expanded') !== 'true';
        sectionButton.setAttribute('aria-expanded',String(open));
        directory.classList.toggle('is-open',open);
        $('span',sectionButton).textContent = open ? 'Свернуть подразделы' : 'Все подразделы';
        fitChips();
      });
      fitChips();
      if ('ResizeObserver' in window) {
        sectionResize = new ResizeObserver(fitChips);
        sectionResize.observe(sectionNav);
      }
    }

    $$('[data-picker]', form).forEach(pickerInit);
    var applyBtn = $('[data-apply] span', form), t, filterRequest, countRequest, nextRequest, typing = false;
    function cancelRequests() {
      clearTimeout(t);
      if (filterRequest) filterRequest.abort();
      if (countRequest) countRequest.abort();
      if (nextRequest) nextRequest.abort();
    }
    cancelCatalog = cancelRequests;
    restoreCatalog = function () {
      cancelRequests();
      typing = false;
      // Дождаться восстановления полей браузером и закрытия старого индикатора.
      t = setTimeout(function () { load(location.href, false); }, 0);
    };
    function liveCount() {
      var q = cleanQuery(form), cat = location.pathname.slice(B.length).split('/')[2] || '';
      if (countRequest) countRequest.abort();
      countRequest = new AbortController();
      fetch(B + '/api/count?' + q + (cat ? '&cat=' + encodeURIComponent(cat) : ''),{signal:countRequest.signal}).then(function (r) { return r.json(); }).then(function (r) { applyBtn.textContent = 'Показать ' + r.n + ' ' + plural(r.n, 'товар', 'товара', 'товаров'); }).catch(function () {});
    }
    function load(url, push, liveName) {
      cancelRequests();
      var destination = new URL(url, location.href);
      var replace = liveName && typing;
      var res = $('[data-results]', root); if (res) res.setAttribute('aria-busy', 'true');
      filterRequest = new AbortController();
      var request = filterRequest;
      window.avProgress?.start('Обновляем каталог…',false);
      fetch(url, { signal:request.signal }).then(function (r) { if (!r.ok) throw Error(); return r.text(); }).then(function (htmlText) {
        if (request.signal.aborted) return;
        var doc = new DOMParser().parseFromString(htmlText, 'text/html'), fresh = doc.querySelector('[data-catalog]');
        if (!fresh) throw Error();
        var swap = function () {
          if (request.signal.aborted) return;
          var name = $('[data-name-filter]', form);
          var changesURL = push && destination.href !== location.href;
          if (changesURL) {
            var entry = { catalog:1, catalogPos:{ y:window.scrollY } };
            // Весь непрерывный ввод запроса — один шаг, даже если покупатель делает паузы.
            if (replace) history.replaceState(entry, '', destination);
            else {
              rememberCatalog(entry.catalogPos);
              history.pushState(entry, '', destination);
            }
          }
          catalogURL = catalogPath();
          displayedEntry = catalogKey();
          if (push) catalogOffsets.delete(displayedEntry);
          if (liveName && name === d.activeElement) {
            typing = typing || changesURL;
            var nextResult = $('[data-results]', fresh);
            if (!res || !nextResult) throw Error();
            var oldFilters = $('.filters-scroll', form);
            var newFilters = $('.filters-scroll', fresh);
            var filterScroll = oldFilters.scrollTop;
            var nameGroup = name.closest('fieldset');
            var nextNameGroup = $('[data-name-filter]', newFilters).closest('fieldset');
            root.style.minHeight = Math.max(0, Math.ceil(window.innerHeight - root.getBoundingClientRect().top)) + 'px';
            while (nameGroup.nextElementSibling) nameGroup.nextElementSibling.remove();
            while (nextNameGroup.nextElementSibling) oldFilters.appendChild(nextNameGroup.nextElementSibling);
            if (applyBtn) applyBtn.textContent = $('[data-apply] span', fresh).textContent;
            $$('[data-picker]', oldFilters).forEach(pickerInit);
            oldFilters.scrollTop = filterScroll;
            var chips = $('.chips-nav', root), nextChips = $('.chips-nav', fresh);
            if (chips && nextChips) chips.replaceWith(nextChips);
            res.replaceWith(nextResult);
          } else {
            var keepOpen = filters && filters.classList.contains('is-open');
            // При замене фрагмента удерживаем фокус на том же поле или переключателе.
            var active = d.activeElement, nextFocus;
            if (push && root.contains(active)) {
              if (active.id) nextFocus = fresh.querySelector('#' + CSS.escape(active.id));
              else if (active.name) nextFocus = $$('[data-filters] [name]', fresh).find(function (el) {
                return el.name === active.name && (active.type !== 'checkbox' || el.value === active.value);
              });
              else {
                var controls = '.viewsw a, [data-sort], [data-open-filters]';
                nextFocus = $$(controls, fresh)[$$(controls, root).indexOf(active)];
              }
            }
            if (sectionResize) sectionResize.disconnect();
            root.replaceWith(fresh); catRoot = root = fresh; filters = $('#filters'); backdrop = $('.filters-backdrop');
            if (keepOpen) openFilters();
            bindCatalog(fresh);
            if (nextFocus) nextFocus.focus({ preventScroll: true });
          }
          counts(); d.title = doc.title;
          d.dispatchEvent(new CustomEvent('avtom:swap', { detail: root }));
          if (!push) restoreCatalogPosition();
        };
        swap();
      }).catch(function (error) {
        if (error.name === 'AbortError' || request.signal.aborted) return;
        if (liveName) { if (res) res.removeAttribute('aria-busy'); return; }
        if (!push || destination.href === location.href) location.reload();
        else location.href = url;
      }).finally(function(){
        if (request !== filterRequest) return;
        if (res) res.removeAttribute('aria-busy');
        window.avProgress?.stop();
      });
    }
    form.addEventListener('change', function (e) {
      if (e.target.matches('[data-name-filter]')) return;
      if (filterRequest) filterRequest.abort();
      if (e.target.name === 'make' || e.target.name === 'model' || e.target.name === 'year' || e.target.name === 'body' || e.target.name === 'engine') { var pk = $('[data-picker]', form); if (pk && pk.__fields) saveCar(pk.__fields); renderGarage(); }
      clearTimeout(t);
      if (isDesktop()) t = setTimeout(function () { load(form.action + (cleanQuery(form) ? '?' + cleanQuery(form) : ''), true); }, 250);
      else t = setTimeout(liveCount, 200);
    });
    // «Название детали»: ищем по мере ввода (на компьютере — сразу в выдаче, на телефоне — в счётчике кнопки)
    var nameIn = $('[data-name-filter]', form);
    if (nameIn) {
      var scheduleName = function (e) {
        clearTimeout(t);
        if (filterRequest) filterRequest.abort();
        if (e.isComposing) return;
        t = setTimeout(function () {
          if (isDesktop()) { var query = cleanQuery(form); load(form.action + (query ? '?' + query : ''), true, true); }
          else liveCount();
        }, 450);
      };
      nameIn.addEventListener('input', scheduleName);
      nameIn.addEventListener('compositionend', scheduleName);
      nameIn.addEventListener('blur', function () { typing = false; root.style.removeProperty('min-height'); });
    }
    function submitSearch(e) {
      e.preventDefault();
      clearTimeout(t);
      closeFilters();
      var query=cleanQuery(e.currentTarget);
      load(e.currentTarget.action+(query?'?'+query:''),true);
    }
    form.addEventListener('submit',submitSearch);
    root.addEventListener('click', function (e) {
      var next = e.target.closest('[data-catalog-next]');
      if (!next || !followsLink(e)) return;
      e.preventDefault();
      if (next.getAttribute('aria-busy') === 'true') return;
      var original = next.textContent;
      next.setAttribute('aria-busy','true');
      next.textContent = 'Загружаем…';
      var url = next.href;
      nextRequest = new AbortController();
      var signal = nextRequest.signal;
      fetch(url,{headers:{'X-Catalog-Cards':'1'},signal:signal}).then(function (response) {
        if (!response.ok) throw Error();
        return response.text();
      }).then(function (markup) {
        if (signal.aborted) throw Error();
        var doc = new DOMParser().parseFromString(markup,'text/html');
        var cards = $$('.grid > .pc',doc);
        var grid = $('[data-results] .grid',root);
        if (!cards.length || !grid) throw Error();
        var known = new Set($$('.pc[data-product]',grid).map(function (card) { return card.dataset.product; }));
        cards = cards.filter(function (card) { return !known.has(card.dataset.product); });
        var chunk=d.createDocumentFragment();
        cards.forEach(function (card) { chunk.appendChild(card); });
        grid.appendChild(chunk);
        var nav = $('.catalog-pages',doc);
        if (nav) next.closest('nav').replaceWith(nav); else next.closest('nav').remove();
        cards.forEach(preWatch); counts();
        var firstLink = cards.length && $('.pc-title a',cards[0]);
        if (firstLink) firstLink.focus({preventScroll:true});
      }).catch(function () {
        next.removeAttribute('aria-busy');
        next.textContent=signal.aborted ? original : 'Повторить загрузку';
      });
    });
    root.addEventListener('click', function (e) {
      if (!followsLink(e)) return;
      var a = e.target.closest('.active-chips a, .viewsw a, .carbar a, .empty a');
      if (a && a.href.indexOf(location.origin + B + '/catalog') === 0) {
        e.preventDefault();
        if (a.closest('.carbar')) { store.set('avtom-car', null); renderGarage(); }
        if (a.href !== location.href) load(a.href, true);
      }
    });
    root.addEventListener('change', function (e) { if (e.target.matches('[data-sort]')) load(e.target.value, true); });
  }
  var catRoot = $('[data-catalog]'), catalogURL = catalogPath();
  if (catRoot) {
    var catalogOffsets = new Map(), displayedEntry = catalogKey();
    bindCatalog(catRoot);
    d.addEventListener('click', function (e) {
      var link = e.target.closest('[data-catalog] .pc a[href]');
      if (!link || !followsLink(e) || link.target || link.origin !== location.origin || !link.pathname.startsWith(B + '/product/')) return;
      var card = link.closest('.pc'), from = new URL(link.href).searchParams.get('from');
      if (!from) return;
      var page = new URL(B + from, location.origin);
      if (page.origin !== location.origin || page.pathname !== location.pathname) return;
      cancelCatalog();
      // «Показать ещё» не создаёт ступеней в истории. При возврате без кэша
      // сервер сразу выдаёт страницу выбранной карточки, без цепочки запросов.
      var here = new URL(location.href);
      here.searchParams.delete('focus');
      if (here.hash.startsWith('#catalog-item-')) here.hash = '';
      if (page.searchParams.has('page')) here.searchParams.set('page', page.searchParams.get('page'));
      else here.searchParams.delete('page');
      rememberCatalog({ y:window.scrollY, id:card.dataset.product, offset:card.getBoundingClientRect().top }, here);
      catalogURL = catalogPath();
      displayedEntry = catalogKey();
    });
    window.addEventListener('popstate', function () {
      if (catalogURL === catalogPath()) return; // Якоря и восстановление из кэша обрабатывает браузер.
      // Пока браузер не переместил прокрутку, запоминаем её для «Вперёд».
      // Повторный переход до ответа сервера не должен затереть исходную позицию.
      if (!catalogOffsets.has(displayedEntry)) catalogOffsets.set(displayedEntry, { y:window.scrollY });
      catalogURL = catalogPath();
      if (restoreCatalog) restoreCatalog();
    });
    window.addEventListener('pagehide', function () { if (cancelCatalog) cancelCatalog(); });
    window.addEventListener('pageshow', function (event) {
      if (!event.persisted && history.state?.catalogPos?.id && performance.getEntriesByType('navigation')[0]?.type === 'back_forward') {
        requestAnimationFrame(restoreCatalogPosition);
      }
    });
  }

  /* ---------- карточка товара ---------- */
  var gal = $('[data-gallery]');
  var lbList = []; try { lbList = JSON.parse(($('[data-lb-list]') || {}).textContent || '[]'); } catch (e) {}
  var galIdx = 0;
  function galGo(i) {
    var slides = $$('.gal-slide', gal); if (!slides.length) return;
    galIdx = (i + slides.length) % slides.length;
    slides.forEach(function (s, k) { s.hidden = k !== galIdx; s.classList.toggle('is-on', k === galIdx); });
    $$('.gal-thumb', gal).forEach(function (t, k) { t.classList.toggle('is-on', k === galIdx); t.setAttribute('aria-selected', k === galIdx ? 'true' : 'false'); });
    var c = $('.gal-count b', gal); if (c) c.textContent = galIdx + 1;
  }
  if (gal) {
    gal.addEventListener('click', function (e) {
      var n = e.target.closest('[data-gal]'); if (n) galGo(galIdx + +n.getAttribute('data-gal'));
      var t = e.target.closest('[data-thumb]'); if (t) galGo(+t.getAttribute('data-thumb'));
      var z = e.target.closest('[data-zoom]'); if (z && lbList.length) openLightbox(+z.getAttribute('data-zoom'));
    });
    swipe($('.gal-main', gal), function (dir) { galGo(galIdx + dir); });
  }
  var lb = $('[data-lightbox]'), lbIdx = 0;
  function openLightbox(i) { if (!lb) return; lbIdx = i; $('[data-lb-img]', lb).src = lbList[i]; lb.hidden = false; body.style.overflow = 'hidden'; $('[data-lb-close]', lb).focus(); watchLayers(); }
  function closeLightbox() { if (!lb || lb.hidden) return; lb.hidden = true; body.style.overflow = ''; watchLayers(); }
  if (lb) {
    lb.addEventListener('click', function (e) {
      if (e.target.closest('[data-lb-close]') || e.target === lb) closeLightbox();
      var n = e.target.closest('[data-lb]'); if (n) { lbIdx = (lbIdx + +n.getAttribute('data-lb') + lbList.length) % lbList.length; $('[data-lb-img]', lb).src = lbList[lbIdx]; }
    });
    swipe(lb, function (dir) { lbIdx = (lbIdx + dir + lbList.length) % lbList.length; $('[data-lb-img]', lb).src = lbList[lbIdx]; });
  }
  function swipe(el, cb) {
    if (!el) return; var x0 = null, y0 = null;
    el.addEventListener('touchstart', function (e) { x0 = e.touches[0].clientX; y0 = e.touches[0].clientY; }, { passive: true });
    el.addEventListener('touchend', function (e) { if (x0 === null) return; var dx = e.changedTouches[0].clientX - x0, dy = e.changedTouches[0].clientY - y0; if (Math.abs(dx) > 40 && Math.abs(dx) > Math.abs(dy)) cb(dx < 0 ? 1 : -1); x0 = null; }, { passive: true });
  }
  // проверка совместимости в карточке
  var fit = $('[data-fitbox]');
  if (fit) {
    var compat = []; try { compat = JSON.parse(($('[data-fit-compat]') || {}).textContent || '[]'); } catch (e) {}
    var fForm = $('[data-fit-form]', fit), fOpen = $('[data-fit-open]', fit), fState = $('[data-fit-state]', fit);
    var bodiesMatter = compat.some(function (c) { return c.b.length; }), enginesMatter = compat.some(function (c) { return c.e.length; });
    function match(car) {
      var best = 'no';
      compat.forEach(function (c) {
        if (best === 'yes' || c.mk !== car.make || (car.model && c.md !== car.model)) return;
        var st = 'yes', y = +car.year;
        if (y) { if (!c.yf && !c.yt) st = 'check'; else if ((c.yf && y < c.yf) || (c.yt && y > c.yt)) return; }
        if (car.body && bodiesMatter) { if (!c.b.length) st = 'check'; else if (c.b.map(function (s) { return s.toLowerCase(); }).indexOf(car.body.toLowerCase()) < 0) return; }
        if (car.engine && enginesMatter) { if (!c.e.length) st = 'check'; else if (c.e.indexOf(car.engine) < 0) return; }
        if (st === 'yes') best = 'yes'; else best = 'check';
      });
      return best;
    }
    function show(car) {
      var r = match(car), label = car.label || '';
      fit.setAttribute('data-state', r);
      var txt = { yes: ['Подходит к вашему автомобилю', label], check: ['Модель подходит — уточните кузов или двигатель', label + '. Напишите менеджеру, проверим по VIN-номеру.'], no: ['Не подходит к вашему автомобилю', label + '. Посмотрите подбор для своей машины.'] }[r];
      fState.innerHTML = '<span class="fitbox-ic">' + icon(r === 'yes' ? 'check-circle' : (r === 'check' ? 'alert' : 'close')) + '</span><div><b>' + esc(txt[0]) + '</b><small>' + esc(txt[1]) + (r === 'no' && car.make ? ' <a href="' + B + '/catalog?' + carQuery(car) + '">Подобрать</a>' : '') + '</small></div>';
      fOpen.innerHTML = icon('car') + 'Другой автомобиль'; fOpen.hidden = false; fForm.hidden = true;
    }
    fOpen.addEventListener('click', function () { fForm.hidden = false; fOpen.hidden = true; var m = $('[data-pk="make"]', fForm); if (m) m.focus(); });
    $('[data-fit-check]', fit).addEventListener('click', function () {
      var pk = $('[data-picker]', fForm); var c = carFromFields(pk.__fields);
      if (!c.make) { $('[data-pk="make"]', fForm).focus(); return; }
      saveCar(pk.__fields); renderGarage(); show(store.get('avtom-car', c));
    });
    var saved = store.get('avtom-car', null); if (saved && saved.make) show(saved);
  }
  var buybar = $('[data-buybar]'), buyBox = $('.pp-buy');
  if (buybar && buyBox) {
    // При переходе сразу в конец страницы блок может проскочить всю видимую область.
    // В таком случае IntersectionObserver не сообщает об изменении пересечения.
    var syncBuybar = function () {
      buybar.classList.toggle('is-on', buyBox.getBoundingClientRect().bottom <= 0);
    };
    if ('IntersectionObserver' in window) {
      new IntersectionObserver(function (entries) {
        var entry = entries[entries.length - 1];
        buybar.classList.toggle('is-on', !entry.isIntersecting && entry.boundingClientRect.bottom <= 0);
      }).observe(buyBox);
    }
    var buybarTimer;
    var queueBuybar = function () {
      clearTimeout(buybarTimer);
      buybarTimer = setTimeout(syncBuybar, 120);
    };
    if ('onscrollend' in d) d.addEventListener('scrollend', syncBuybar);
    else window.addEventListener('scroll', queueBuybar, { passive: true });
    window.addEventListener('pageshow', syncBuybar);
    window.addEventListener('resize', queueBuybar);
  }
  d.addEventListener('click', function (e) {
    var c = e.target.closest('[data-copy]'); if (!c) return;
    var v = c.getAttribute('data-copy');
    function fallbackCopy() {
      var tmp=d.createElement('textarea');tmp.value=v;tmp.style.cssText='position:fixed;opacity:0';
      d.body.appendChild(tmp);tmp.select();
      try {if(!d.execCommand('copy')) throw Error();} finally {tmp.remove();c.focus({preventScroll:true});}
    }
    (navigator.clipboard ? navigator.clipboard.writeText(v).catch(fallbackCopy) : Promise.resolve().then(fallbackCopy)).then(function () { toast('Скопировано: ' + v); c.classList.add('is-copied'); setTimeout(function () { c.classList.remove('is-copied'); }, 1200); }).catch(function () {});
  });

  /* ---------- страница запроса ---------- */
  // API возвращает не больше 50 товаров. Старые длинные списки показываем целиком,
  // чтобы покупатель сам решил, что убрать перед отправкой.
  function listProducts(ids) {
    return fetch(B + '/api/products?ids=' + ids.slice(0, 50).join(',')).then(function (res) {
      if (!res.ok) throw Error('products');
      return res.json();
    }).then(function (r) {
      if (!Array.isArray(r.items)) throw Error('items');
      if (ids.length <= 50) return r;
      return listProducts(ids.slice(50)).then(function (next) { r.items = r.items.concat(next.items); return r; });
    });
  }
  function listUnavailable(box, retry) {
    box.innerHTML = '<div class="form-error" role="alert">Не удалось загрузить товары. Проверьте подключение.</div><button class="btn btn-soft" type="button">Повторить</button>';
    $('button', box).addEventListener('click', retry);
  }
  var cartRequest = 0;
  function renderCart(keepConfirmation, showProblem) {
    var box = $('[data-cart-items]'); if (!box) return;
    var empty = $('[data-cart-empty]'), formBox = $('[data-cart-form]');
    var request = ++cartRequest;
    var done = $('.form-done', cartPage);
    if (done && keepConfirmation !== true) done.remove();
    if (!cart.length) { box.innerHTML = ''; empty.hidden = !!done && keepConfirmation === true; formBox.hidden = true; return; }
    var submit = $('button[type=submit]', formBox);
    empty.hidden = true; submit.disabled = true;
    listProducts(cart.map(function (x) { return x.id; })).then(function (r) {
      if (request !== cartRequest) return;
      var byId = {}; r.items.forEach(function (p) { byId[p.id] = p; });
      box.innerHTML = cart.map(function (x) {
        var p = byId[x.id];
        if (!p) return '<article class="ci" data-ci="' + x.id + '" data-unavailable tabindex="-1"><div class="ci-body"><b>Товар №' + x.id + ' снят с продажи</b><p>Количество — ' + x.qty + ' шт.</p></div>'
          + '<button class="btn btn-soft" type="button" data-del>Убрать из корзины</button></article>';
        var mp = mpHtml(p.mp);
        return '<article class="ci" data-ci="' + p.id + '">'
          + '<a class="ci-img" href="' + p.url + '">' + (p.img ? '<img src="' + p.img + '" alt="" width="96" height="96">' : '') + '</a>'
          + '<div class="ci-body"><small>' + esc(p.brand) + ' · ' + esc(p.sku) + '</small><a class="ci-name" href="' + p.url + '">' + esc(p.name) + '</a>'
          + (p.price ? '<b class="ci-price">от ' + esc(p.price) + '</b>' : '') + '<span class="ci-compat">' + esc(p.compat) + '</span></div>'
          + '<div class="ci-foot">' + (mp ? '<div class="ci-mp">' + mp + '</div>' : '<span class="ci-note">Наличие уточнит менеджер</span>')
          + '<div class="ci-side"><div class="qty" role="group" aria-label="Количество"><button type="button" data-qty="-1" aria-label="Меньше">' + icon('minus') + '</button><output>' + x.qty + '</output><button type="button" data-qty="1" aria-label="Больше">' + icon('plus') + '</button></div>'
          + '<button class="icon-btn ci-del" type="button" data-del aria-label="Убрать из корзины">' + icon('trash') + '</button></div></div></article>';
      }).join('');
      empty.hidden = true; formBox.hidden = false; syncCartForm();
      if (showProblem) {
        var problem = $('[data-unavailable]', box) || $('[data-form-error]', formBox);
        if (problem.hasAttribute('data-unavailable')) {
          $('[data-form-error]', formBox).hidden = true;
          problem.focus({ preventScroll: true });
        }
        problem.scrollIntoView({ block: 'center' });
      }
    }).catch(function () {
      if (request !== cartRequest) return;
      formBox.hidden = true;
      listUnavailable(box, renderCart);
    });
  }
  function syncCartForm() {
    var form = $('[data-cart-form] form'); if (!form) return;
    form.elements.items.value = JSON.stringify(cart);
    var n = cart.reduce(function (s, x) { return s + x.qty; }, 0);
    var sum = $('[data-cart-sum]'), submit = $('button[type=submit]', form);
    var reason = $('[data-ci][data-unavailable]') ? 'Уберите снятые с продажи товары, чтобы отправить заявку.'
      : cart.length > 50 ? 'В одной заявке до 50 разных товаров. Уберите лишние позиции.' : '';
    submit.disabled = !!reason || submit.classList.contains('is-loading');
    sum.classList.toggle('form-error', !!reason);
    sum.textContent = cart.length + ' ' + plural(cart.length, 'позиция', 'позиции', 'позиций') + ', ' + n + ' шт. ' + (reason || 'Менеджер проверит наличие и перезвонит.');
    var car = store.get('avtom-car', null), ct = $('[data-car-text]', form); if (ct && car && car.label && !ct.value) ct.value = car.label;
  }
  var cartPage = $('[data-cart-page]');
  if (cartPage) {
    renderCart();
    cartPage.addEventListener('click', function (e) {
      var ci = e.target.closest('[data-ci]'); if (!ci) return; var id = +ci.getAttribute('data-ci');
      var q = e.target.closest('[data-qty]');
      if (q) {
        var item = cart.find(function (x) { return x.id === id; });
        if (!item) return;
        item.qty = Math.max(1, Math.min(99, item.qty + +q.getAttribute('data-qty')));
        $('output', ci).textContent = item.qty;
        store.set('avtom-cart', cart); syncCartForm();
      }
      if (e.target.closest('[data-del]')) {
        cart = cart.filter(function (x) { return x.id !== id; });
        store.set('avtom-cart', cart); counts();
        ci.classList.add('is-removing'); ci.inert = true; ci.removeAttribute('data-ci');
        setTimeout(function () { ci.remove(); }, reduce ? 0 : 300);
        if (!cart.length) renderCart(); else syncCartForm();
      }
    });
  }

  /* ---------- сравнение ---------- */
  var cmpBox = $('[data-compare-page]'), cmpRequest = 0;
  function resetDiff() {
    $('[data-only-diff]').checked = false;
    cmpBox.classList.remove('cmp-only-diff');
  }
  function renderCompare() {
    var request = ++cmpRequest;
    if (cmp.length < 2) resetDiff();
    if (!cmp.length) { cmpBox.innerHTML = ''; $('[data-compare-empty]').hidden = false; $('[data-diff-toggle]').hidden = true; return; }
    listProducts(cmp).then(function (r) {
      if (request !== cmpRequest) return;
      var items = r.items;
      if (items.length !== cmp.length) {
        cmp = items.map(function (item) { return +item.id; });
        store.set('avtom-cmp', cmp); counts();
        if (!cmp.length) { renderCompare(); return; }
        if (cmp.length < 2) resetDiff();
      }
      var rows = [['Производитель', function (p) { return p.brand; }], ['Категория', function (p) { return p.category; }], ['Артикул', function (p) { return p.sku; }], ['Совместимость', function (p) { return p.compat; }]];
      r.attrs.forEach(function (a) { rows.push([a, function (p) { var v = ''; p.attrs.forEach(function (x) { if (x[0] === a) v = x[1]; }); return v || '—'; }]); });
      rows.push(['В комплекте', function (p) { return p.kit || '—'; }]); rows.push(['Наличие', function (p) { return p.stock; }]);
      var h = '<div class="cmp-wrap"><table class="cmp"><thead><tr class="cmp-keep"><th scope="row"><span class="sr">Товар</span></th>' + items.map(function (p) {
        return '<td><div class="cmp-head">' + (p.img ? '<img src="' + p.img + '" alt="" loading="lazy">' : '<span class="sg-ph"></span>') + '<a href="' + p.url + '">' + esc(p.name) + '</a>'
          + '<div class="mp-row">' + mpHtml(p.mp, true) + '</div>'
          + '<button class="btn btn-soft" type="button" data-cmp-del="' + p.id + '">' + icon('trash') + 'Убрать</button></div></td>';
      }).join('') + '</tr></thead><tbody>';
      rows.forEach(function (row) {
        var vals = items.map(row[1]), diff = vals.some(function (v) { return v !== vals[0]; });
        h += '<tr class="' + (diff && items.length > 1 ? 'is-diff' : '') + '"><th scope="row">' + esc(row[0]) + '</th>' + vals.map(function (v) { return '<td>' + esc(v) + '</td>'; }).join('') + '</tr>';
      });
      cmpBox.innerHTML = h + '</tbody></table></div>';
      $('[data-compare-empty]').hidden = true; $('[data-diff-toggle]').hidden = items.length < 2;
    }).catch(function () {
      if (request !== cmpRequest) return;
      $('[data-compare-empty]').hidden = true; $('[data-diff-toggle]').hidden = true;
      listUnavailable(cmpBox, renderCompare);
    });
  }
  if (cmpBox) {
    renderCompare();
    cmpBox.addEventListener('click', function (e) { var b = e.target.closest('[data-cmp-del]'); if (b) { cmp = cmp.filter(function (x) { return x !== +b.getAttribute('data-cmp-del'); }); store.set('avtom-cmp', cmp); counts(); renderCompare(); } });
    var od = $('[data-only-diff]'); if (od) od.addEventListener('change', function () { cmpBox.classList.toggle('cmp-only-diff', od.checked); });
  }

  /* ---------- картинки заранее ----------
     Браузер (особенно Safari) начинает грузить «ленивые» картинки, только когда они почти в кадре, — при быстрой
     прокрутке на мобильной сети карточки успевали проехать пустыми. Берём картинки за 1,5–2 экрана до появления,
     а после загрузки страницы спокойно догружаем ещё несколько десятков. */
  var preIO = 'IntersectionObserver' in window ? new IntersectionObserver(function (es) {
    es.forEach(function (en) { if (!en.isIntersecting) return; preIO.unobserve(en.target); en.target.loading = 'eager'; });
  }, { rootMargin: '700px 0px' }) : null;
  function preWatch(root) {
    $$('img[loading="lazy"]', root).forEach(function (im) { if (im.complete && im.naturalWidth) im.classList.add('is-loaded'); else if (preIO) preIO.observe(im); });
  }
  preWatch(d);
  d.addEventListener('avtom:swap', function (e) { preWatch(e.detail || d); });


  /* ---------- вопросы и ответы ----------
     Открыт один ответ: открываем новый — предыдущий закрывается. Высота меняется плавно, а вопрос, на который нажали,
     остаётся на месте экрана: пока соседний ответ сворачивается выше, страница докручивается на ту же величину. */
  $$('[data-faq]').forEach(function (faq) {
    var items = $$('details', faq);
    const animations = new WeakMap();
    let active = items.find(item => item.open);
    function toggle(item, open) {
      const body = item.querySelector('.faq-a');
      const height = item.open ? body.getBoundingClientRect().height : 0;
      const previous = animations.get(item);
      if (previous) previous.cancel();
      if (reduce || !body.animate) { item.open = open; return; }
      item.open = true;
      const target = open ? body.scrollHeight : 0;
      const animation = body.animate([{height:height+'px'},{height:target+'px'}],{duration:260,easing:'ease-in-out'});
      animations.set(item, animation);
      animation.onfinish = () => { if (animations.get(item) === animation) { item.open=open; animations.delete(item); } };
    }
    items.forEach(item=>item.querySelector('summary').addEventListener('click',event=>{
      event.preventDefault();
      const last=active;
      active=last===item ? null : item;
      if(last) toggle(last,false);
      if(active) toggle(active,true);
    }));
  });

  /* ---------- карусель баннеров на главной ----------
     Лента слайдов двигается transform'ом. Полоски под баннером показывают, сколько слайдов и сколько осталось до следующего:
     заполнение — CSS-анимация, по её окончании листаем дальше. Наведение, фокус, палец на баннере и скрытая вкладка ставят паузу. */
  var slider = $('[data-slider]');
  if (slider) (function () {
    var track = $('[data-slider-track]', slider), view = track.parentNode;
    var slides = $$('.slide', track), bars = $$('[data-slide]', slider), n = slides.length, cur = 0;
    if (n < 2) return;
    var holds = {};
    function hold(why, on) {
      if (on) holds[why] = 1; else delete holds[why];
      slider.classList.toggle('is-paused', Object.keys(holds).length > 0);
    }
    function show(i, instant) {
      cur = (i + n) % n;
      track.classList.toggle('is-instant', !!instant);
      track.style.transform = 'translate3d(' + (-cur * 100) + '%, 0, 0)';
      slides.forEach(function (s, k) {
        var on = k === cur;
        s.classList.toggle('is-on', on);
        if (on) s.removeAttribute('aria-hidden'); else s.setAttribute('aria-hidden', 'true');
        (s.matches('a') ? [s] : $$('a', s)).forEach(function (a) { if (on) a.removeAttribute('tabindex'); else a.tabIndex = -1; });
      });
      bars.forEach(function (b, k) {
        b.setAttribute('aria-selected', k === cur ? 'true' : 'false');
        b.classList.toggle('is-done', k < cur);
        if (k === cur) { var f = b.firstChild; f.style.animation = 'none'; void f.offsetWidth; f.style.animation = ''; }
      });
    }
    bars.forEach(function (b) { b.addEventListener('click', function () { show(+b.getAttribute('data-slide')); }); });
    $$('[data-slide-step]', slider).forEach(function (b) { b.addEventListener('click', function () { show(cur + +b.getAttribute('data-slide-step')); }); });
    slider.addEventListener('animationend', function (e) { if (e.target.parentNode === bars[cur] && !reduce) show(cur + 1); });
    slider.addEventListener('mouseenter', function () { hold('hover', true); });
    slider.addEventListener('mouseleave', function () { hold('hover', false); });
    slider.addEventListener('focusin', function () { hold('focus', true); });
    slider.addEventListener('focusout', function () { hold('focus', false); });
    d.addEventListener('visibilitychange', function () { hold('tab', d.hidden); });
    // баннер за пределами экрана не листается
    if ('IntersectionObserver' in window) new IntersectionObserver(function (es) { hold('away', !es[0].isIntersecting); }).observe(slider);

    // свайп пальцем и перетаскивание мышью
    var x0 = 0, y0 = 0, dx = 0, t0 = 0, drag = false, axis = '';
    view.addEventListener('pointerdown', function (e) {
      if (e.button !== 0 || e.target.closest('.bnr-arrow')) return;
      x0 = e.clientX; y0 = e.clientY; dx = 0; t0 = Date.now(); drag = true; axis = '';
      hold('drag', true);
    });
    view.addEventListener('pointermove', function (e) {
      if (!drag) return;
      var mx = e.clientX - x0, my = e.clientY - y0;
      if (!axis && Math.abs(mx) + Math.abs(my) > 8) {
        axis = Math.abs(mx) > Math.abs(my) ? 'x' : 'y';
        if (axis === 'x') { try { view.setPointerCapture(e.pointerId); } catch (err) {} track.classList.add('is-instant'); }
      }
      if (axis !== 'x') return;
      dx = mx;
      var edge = (cur === 0 && dx > 0) || (cur === n - 1 && dx < 0);
      track.style.transform = 'translate3d(calc(' + (-cur * 100) + '% + ' + (edge ? dx / 3 : dx) + 'px), 0, 0)';
    });
    function release() {
      if (!drag) return;
      drag = false; hold('drag', false);
      if (axis !== 'x') return;
      var w = view.offsetWidth, fast = Math.abs(dx) / Math.max(1, Date.now() - t0) > 0.45;
      var step = (Math.abs(dx) > w * 0.18 || (fast && Math.abs(dx) > 24)) ? (dx < 0 ? 1 : -1) : 0;
      var to = Math.min(n - 1, Math.max(0, cur + step));
      show(to);
    }
    view.addEventListener('pointerup', release);
    view.addEventListener('pointercancel', release);
    // после перетаскивания баннер не открывается как ссылка
    view.addEventListener('click', function (e) { if (axis === 'x' && Math.abs(dx) > 8) { e.preventDefault(); e.stopPropagation(); } axis = ''; }, true);
    view.addEventListener('dragstart', function (e) { e.preventDefault(); });
    slider.addEventListener('keydown', function (e) {
      if (e.key === 'ArrowRight' || e.key === 'ArrowLeft') { e.preventDefault(); show(cur + (e.key === 'ArrowRight' ? 1 : -1)); var b = bars[cur]; if (b && e.target.closest('[role=tablist]')) b.focus(); }
    });
    show(0, true);
    slider.classList.add('is-ready');
  })();
})();

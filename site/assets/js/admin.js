/* AVTO-M · панель управления */
(function () {
  'use strict';
  var d = document, $ = function (s, r) { return (r || d).querySelector(s); }, $$ = function (s, r) { return Array.prototype.slice.call((r || d).querySelectorAll(s)); };
  var csrf = d.body.getAttribute('data-csrf'), B = d.documentElement.getAttribute('data-base') || '';
  var esc = function (s) { return String(s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); };
  var toastEl = $('#a-toast'), tt;
  function toast(m) { if (!toastEl) return; toastEl.textContent = m; toastEl.hidden = false; clearTimeout(tt); tt = setTimeout(function () { toastEl.hidden = true; }, 2600); }
  function post(url, data) { var fd = data instanceof FormData ? data : new FormData(); if (!(data instanceof FormData)) Object.keys(data || {}).forEach(function (k) { [].concat(data[k]).forEach(function (v) { fd.append(k + (Array.isArray(data[k]) ? '[]' : ''), v); }); }); fd.append('_csrf', csrf); return fetch(url, { method: 'POST', body: fd, headers: { 'X-CSRF': csrf } }).then(function (r) { return r.json(); }); }

  // меню на телефоне
  var side = $('.a-side');
  d.addEventListener('click', function (e) {
    if (e.target.closest('[data-a-menu]')) side.classList.toggle('is-open');
    else if (side && side.classList.contains('is-open') && !e.target.closest('.a-side') && !e.target.closest('.a-tour')) side.classList.remove('is-open');
  });

  /* ---------- обучение (1.12) ----------
     Сквозное обучение: все разделы подряд, шаг — [адрес страницы, цель, заголовок, текст]. Если шаг на другой странице,
     она открывается сама, а место в обучении хранится в localStorage (avm-tour) — на новой странице обучение продолжается.
     Тур одного раздела (кнопка «Показать по шагам»): шаг — [цель, заголовок, текст].
     Цель — адрес раздела в меню ('/admin/products'), 'open-site', css-селектор ('css:#photos') или селектор с текстом
     ('css:a.a-btn|Добавить товар'). Шаги, чьих элементов на странице нет, пропускаются */
  var RUN = 'avm-tour', tourEl = $('#a-tour'), UID = tourEl ? tourEl.getAttribute('data-uid') : '';
  var store = {
    get: function () { try { var v = JSON.parse(localStorage.getItem(RUN) || 'null'); return v && v.uid === UID && Date.now() - v.ts < 3 * 3600e3 ? v : null; } catch (x) { return null; } },
    set: function (v) { try { v.uid = UID; v.ts = Date.now(); localStorage.setItem(RUN, JSON.stringify(v)); } catch (x) {} },
    clear: function () { try { localStorage.removeItem(RUN); } catch (x) {} }
  };
  function tourUrl(path) {
    return B && path.indexOf(B + '/') !== 0 ? B + path : path;
  }
  function runTour(raw, o) {
    o = o || {};
    var steps = raw.map(function (st) { return o.full ? { r: st[0], t: st[1], h: st[2], p: st[3] } : { r: null, t: st[0], h: st[1], p: st[2] }; });
    if (!o.full) steps = steps.filter(function (st) { return !st.t || resolve(st.t); });
    if (!steps.length) return;
    var i = 0, gone = false, wide = function () { return matchMedia('(min-width: 900px)').matches; };
    var wrap = d.createElement('div'); wrap.className = 'a-tour'; wrap.setAttribute('role', 'dialog'); wrap.setAttribute('aria-modal', 'true'); wrap.setAttribute('aria-labelledby', 'a-tour-t');
    wrap.innerHTML = '<div class="a-tour-spot" aria-hidden="true"><i class="a-tour-ping"></i></div><div class="a-tour-card"><i class="a-tour-arrow" aria-hidden="true"></i><div class="a-tour-top"><span class="a-tour-n"></span><button type="button" class="a-tour-skip" data-tour="skip">' + (o.full ? 'Выйти из обучения' : 'Закрыть') + '</button></div><div class="a-tour-bar" aria-hidden="true"><i></i></div><h2 id="a-tour-t"></h2><p></p><div class="a-tour-btns"><button type="button" class="a-btn a-btn-ghost" data-tour="back">Назад</button><button type="button" class="a-btn a-btn-primary" data-tour="next">Дальше</button></div></div>';
    d.body.appendChild(wrap);
    var spot = $('.a-tour-spot', wrap), card = $('.a-tour-card', wrap), arrow = $('.a-tour-arrow', wrap), bar = $('.a-tour-bar i', wrap);
    function place() {
      if (gone) return;
      var st = steps[i], t = resolve(st.t);
      var needSide = !!t && !wide() && !!t.closest('.a-side');
      if (side && needSide !== side.classList.contains('is-open')) { side.classList.toggle('is-open', needSide); if (needSide) { spot.style.opacity = 0; setTimeout(place, 420); return; } }
      wrap.classList.toggle('has-spot', !!t);
      if (!t) { spot.style.opacity = 0; arrow.style.display = 'none'; card.className = 'a-tour-card is-center'; card.style.left = card.style.top = ''; return; }
      var r0 = t.getBoundingClientRect();
      if (r0.top < 70 || r0.bottom > innerHeight - (wide() ? 40 : 260)) { t.scrollIntoView({ block: wide() ? 'center' : 'start', behavior: 'instant' }); if (!wide()) scrollBy(0, -80); }
      var r = t.getBoundingClientRect(), pad = 6;
      spot.style.opacity = 1;
      spot.style.transform = 'translate(' + (r.left - pad) + 'px,' + (r.top - pad) + 'px)';
      spot.style.width = (r.width + pad * 2) + 'px'; spot.style.height = (Math.min(r.height, innerHeight * 0.7) + pad * 2) + 'px';
      if (!wide()) { card.className = 'a-tour-card is-sheet'; card.style.left = card.style.top = ''; arrow.style.display = 'none'; return; }
      card.className = 'a-tour-card is-side'; arrow.style.display = '';
      var cw = card.offsetWidth, ch = card.offsetHeight, gap = 18, left, top, dir;
      if (t.closest('.a-side') || (r.right + gap + cw < innerWidth - 16 && r.width < innerWidth * 0.45)) { dir = 'left'; left = r.right + gap; top = Math.min(Math.max(16, r.top + r.height / 2 - 40), innerHeight - ch - 16); }
      else if (r.bottom + gap + ch < innerHeight - 16) { dir = 'up'; top = r.bottom + gap; left = Math.min(Math.max(16, r.left + Math.min(r.width, 300) / 2 - 60), innerWidth - cw - 16); }
      else if (r.top - gap - ch > 16) { dir = 'down'; top = r.top - gap - ch; left = Math.min(Math.max(16, r.left + Math.min(r.width, 300) / 2 - 60), innerWidth - cw - 16); }
      else { dir = 'none'; top = innerHeight - ch - 16; left = innerWidth - cw - 16; }
      card.style.left = left + 'px'; card.style.top = top + 'px';
      arrow.className = 'a-tour-arrow is-' + dir; if (dir === 'none') { arrow.style.display = 'none'; return; }
      if (dir === 'left') arrow.style.cssText = 'top:' + Math.min(ch - 30, Math.max(18, r.top + r.height / 2 - top - 9)) + 'px;left:-9px';
      else arrow.style.cssText = 'left:' + Math.min(cw - 30, Math.max(18, r.left + Math.min(r.width, 300) / 2 - left - 9)) + 'px;' + (dir === 'up' ? 'top:-9px' : 'bottom:-9px');
    }
    function show(k, dir) {
      dir = dir || 1;
      if (k >= steps.length) return done();
      i = Math.max(0, k);
      var st = steps[i];
      // шаг на другой странице: запоминаем место и открываем её — обучение продолжится там
      if (o.full && tourUrl(st.r) !== location.pathname.replace(/\/+$/, '')) {
        store.set({ i: i, dir: dir }); gone = true;
        card.className = 'a-tour-card is-center is-go'; spot.style.opacity = 0; wrap.classList.remove('has-spot'); arrow.style.display = 'none';
        $('h2', card).textContent = 'Открываем раздел…'; $('p', card).textContent = st.h;
        location.href = tourUrl(st.r); return;
      }
      if (st.t && !resolve(st.t)) { if (dir < 0 && i > 0) return show(i - 1, -1); return show(i + 1, 1); }
      if (o.full) store.set({ i: i, dir: dir });
      $('h2', card).textContent = st.h; $('p', card).textContent = st.p;
      $('.a-tour-n', card).textContent = 'Шаг ' + (i + 1) + ' из ' + steps.length;
      bar.style.transform = 'scaleX(' + ((i + 1) / steps.length) + ')';
      $('[data-tour="back"]', card).hidden = i === 0;
      $('[data-tour="next"]', card).textContent = i === steps.length - 1 ? (o.full ? 'Завершить' : 'Понятно') : 'Дальше';
      card.classList.remove('is-pop'); void card.offsetWidth; card.classList.add('is-pop');
      place();
      $('[data-tour="next"]', card).focus({ preventScroll: true });
    }
    function done() {
      gone = true; wrap.classList.add('is-out'); if (side) side.classList.remove('is-open');
      setTimeout(function () { wrap.remove(); }, 260);
      d.removeEventListener('keydown', keys); window.removeEventListener('resize', place); window.removeEventListener('scroll', onScroll, true);
      if (o.full) { store.clear(); post(B + '/admin/tour', { act: 'done' }); if (i === steps.length - 1) toast('Обучение пройдено. Подсказки остаются в каждом разделе.'); }
      else post(B + '/admin/tour', { sec: o.sec || '' });
    }
    wrap.addEventListener('click', function (e) {
      var b = e.target.closest('[data-tour]'); if (!b || gone) return;
      var a = b.getAttribute('data-tour');
      if (a === 'skip') done(); else if (a === 'back') show(i - 1, -1); else show(i + 1, 1);
    });
    function keys(e) {
      if (gone) return;
      if (e.key === 'Escape') done();
      if (e.key === 'ArrowRight') show(i + 1, 1);
      if (e.key === 'ArrowLeft' && i > 0) show(i - 1, -1);
    }
    var raf = 0; function onScroll() { if (!raf) raf = requestAnimationFrame(function () { raf = 0; place(); }); }
    d.addEventListener('keydown', keys); window.addEventListener('resize', place); window.addEventListener('scroll', onScroll, true);
    requestAnimationFrame(function () { wrap.classList.add('is-on'); show(o.at || 0, o.dir || 1); });
  }
  function resolve(key) {
    if (!key) return null;
    if (key === 'open-site') return $('[data-tour-id="open-site"]');
    if (key.indexOf('css:') === 0) {
      var q = key.slice(4), bar = q.indexOf('|'), txt = bar > 0 ? q.slice(bar + 1) : '';
      if (bar > 0) q = q.slice(0, bar);
      var list = $$(q).filter(function (e) { return e.offsetParent !== null || e.getClientRects().length; });
      if (txt) list = list.filter(function (e) { return e.textContent.indexOf(txt) >= 0; });
      return list[0] || null;
    }
    return $('.a-side a[href="' + tourUrl(key) + '"]');
  }
  var FULL = []; try { FULL = tourEl ? JSON.parse(tourEl.textContent) : []; } catch (x) {}
  var onb = $('#a-onb'), run = store.get();
  if (tourEl && tourEl.hasAttribute('data-start')) { store.clear(); post(B + '/admin/tour', { act: 'start' }); runTour(FULL, { full: true }); }
  else if (run && FULL.length) runTour(FULL, { full: true, at: run.i, dir: run.dir });
  else if (onb) {
    // плашка: новый сотрудник или новое устройство — пройти обучение или пропустить полностью
    onb.hidden = false; requestAnimationFrame(function () { onb.classList.add('is-on'); $('[data-onb="start"]', onb).focus({ preventScroll: true }); });
    var closeOnb = function () { onb.classList.remove('is-on'); setTimeout(function () { onb.remove(); }, 320); d.removeEventListener('keydown', onbKey); };
    var onbKey = function (e) { if (e.key === 'Escape') closeOnb(); if (e.key === 'Tab') { var b = $$('button', onb), a = b[0], z = b[b.length - 1]; if (e.shiftKey && d.activeElement === a) { e.preventDefault(); z.focus(); } else if (!e.shiftKey && d.activeElement === z) { e.preventDefault(); a.focus(); } } };
    d.addEventListener('keydown', onbKey);
    onb.addEventListener('click', function (e) {
      var b = e.target.closest('[data-onb]'); if (!b) return;
      var a = b.getAttribute('data-onb');
      post(B + '/admin/tour', { act: a });
      closeOnb();
      if (a === 'start') setTimeout(function () { runTour(FULL, { full: true }); }, 200);
      else toast('Обучение пропущено. Пройти его можно в разделе «Инструкция».');
    });
  }
  var secData = $('#a-stour');
  d.addEventListener('click', function (e) {
    var b = e.target.closest('[data-stour]'); if (!b || !secData) return;
    e.preventDefault(); var h = b.closest('details'); if (h) h.open = false;
    try { runTour(JSON.parse(secData.textContent), { sec: secData.getAttribute('data-sec') }); } catch (x) {}
  });

  // подтверждение опасных действий
  d.addEventListener('click', function (e) { var b = e.target.closest('[data-confirm]'); if (b && !confirm(b.getAttribute('data-confirm'))) { e.preventDefault(); e.stopImmediatePropagation(); } }, true);

  // копирование
  d.addEventListener('click', async function (e) {
    const button = e.target.closest('[data-copy]');
    if (!button) return;
    try {
      await navigator.clipboard.writeText(button.dataset.copy);
      toast(button.dataset.copyMsg || 'Артикул скопирован');
    } catch (error) {
      const sku = button.closest('[data-id]')?.querySelector('[data-row-sku]');
      if (sku) {
        const range = d.createRange();
        range.selectNodeContents(sku);
        const selection = window.getSelection();
        selection.removeAllRanges();
        selection.addRange(range);
      }
      toast('Выделите значение и скопируйте вручную');
    }
  });

  // автоотправка фильтров
  $$('[data-autosubmit]').forEach(function (f) { var t; f.addEventListener('input', function (e) { clearTimeout(t); t = setTimeout(function () { if (f.closest('.a-main') && f.matches('.a-filters') && location.pathname.endsWith('/admin/products') && $('[data-product-loading]')) $('[data-product-loading]').hidden = false; f.submit(); }, e.target.type === 'search' ? 450 : 0); }); });

  // защита от потери несохранённых правок
  $$('[data-dirty-guard]').forEach(function (f) {
    var dirty = false;
    f.addEventListener('input', function () { dirty = true; });
    f.addEventListener('change', function () { dirty = true; });
    f.addEventListener('submit', function (e) {
      dirty = false;
      var b = e.submitter; if (b && b.getAttribute('formtarget') === '_blank') { setTimeout(function () { location.reload(); }, 400); return; }
      if (b) { b.classList.add('is-loading'); setTimeout(function () { b.classList.remove('is-loading'); }, 6000); }
    });
    window.addEventListener('beforeunload', function (e) { if (dirty) { e.preventDefault(); e.returnValue = ''; } });
    d.addEventListener('keydown', function (e) { if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') { var b = $('[data-hotkey="s"]', f); if (b) { e.preventDefault(); b.click(); } } });
  });

  // счётчик символов для заголовков и описаний
  $$('[data-count]').forEach(function (inp) {
    var lim = +inp.getAttribute('data-count'), p = d.createElement('p'); p.className = 'a-count'; inp.after(p);
    var upd = function () { var n = inp.value.length; p.textContent = n + ' / ' + lim + (n > lim ? ' — поисковик обрежет' : ''); p.classList.toggle('over', n > lim); };
    inp.addEventListener('input', upd); upd();
  });

  // адрес страницы из названия (если пусто)
  var slug = $('[data-slug]'), src = $('[data-slug-src]');
  if (slug && src && !slug.value) slug.placeholder = 'соберётся из названия';

  // проверка ссылок маркетплейсов на лету
  $$('[data-mp-domains]').forEach(function (inp) {
    inp.addEventListener('blur', function () {
      var value = inp.value.trim(), domains = JSON.parse(inp.getAttribute('data-mp-domains')), field = inp.closest('.a-field');
      var ok = !value;
      if (value) try {
        var url = new URL(value);
        ok = url.protocol === 'https:' && (!domains.length || domains.some(function (domain) {
          return url.hostname === domain || url.hostname.endsWith('.' + domain);
        }));
      } catch (_) {}
      field.classList.toggle('is-err', !ok);
      var error = $('.a-err', field);
      if (!error) { error = d.createElement('p'); error.className = 'a-err'; field.appendChild(error); }
      error.textContent = ok ? '' : (domains.length ? 'Нужна ссылка с ' + domains.join(' или ') : 'Нужна ссылка с https://');
      error.hidden = ok;
    });
  });

  // перетаскивание строк (сохранение порядка на сервере) и локальное (внутри формы)
  function sortable(list, onDone) {
    var drag = null;
    list.addEventListener('dragstart', function (e) { drag = e.target.closest('li, [data-rep-row], .a-ph'); if (!drag || drag.parentNode !== list || (list.hasAttribute('data-product-rows') && document.querySelectorAll('[data-product-rows]').length > 1)) { drag = null; return; } drag.classList.add('is-dragging'); e.dataTransfer.effectAllowed = 'move'; try { e.dataTransfer.setData('text/plain', ''); } catch (x) {} });
    list.addEventListener('dragover', function (e) {
      if (!drag) return; e.preventDefault();
      var over = e.target.closest('li, [data-rep-row], .a-ph'); if (!over || over === drag || over.parentNode !== list) return;
      var r = over.getBoundingClientRect(), vertical = list.classList.contains('a-photos') ? (e.clientX - r.left) / r.width < .5 : (e.clientY - r.top) / r.height < .5;
      list.insertBefore(drag, vertical ? over : over.nextSibling);
    });
    list.addEventListener('dragend', function () { if (!drag) return; drag.classList.remove('is-dragging'); drag = null; if (onDone) onDone(); });
    if (list.hasAttribute('data-product-rows')) {
      function clearDragArm() {
        list.querySelector('[data-drag-armed]')?.removeAttribute('draggable');
        list.querySelector('[data-drag-armed]')?.removeAttribute('data-drag-armed');
      }
      list.addEventListener('pointerdown', function (e) {
        clearDragArm();
        if (!list.hasAttribute('data-sortable') || !e.target.closest('.a-drag')) return;
        const row = e.target.closest('li');
        if (row?.parentNode === list) {
          row.draggable = true;
          row.setAttribute('data-drag-armed', '');
        }
      });
      d.addEventListener('pointerup', clearDragArm);
      list.addEventListener('dragend', clearDragArm);
    } else {
      list.addEventListener('mousedown', function (e) {
        const row = e.target.closest('li, [data-rep-row]');
        if (e.target.closest('.a-drag') && row) row.draggable = true;
      });
    }
  }
  $$('[data-sortable]').forEach(function (list) {
    var table = list.getAttribute('data-sortable'), base = { products: B + '/admin/products/order' }[table] || (B + '/admin/' + ({ makes: 'cars', models: 'cars' }[table] || table) + '/order');
    if (table !== 'products') $$('li[data-id]', list).forEach(function (li) { li.draggable = true; });
    sortable(list, function () {
      var ids = $$('li[data-id]', list).map(function (li) { return li.getAttribute('data-id'); });
      post(base, { ids: ids, table: table }).then(function (r) { toast(r.ok ? 'Порядок сохранён' : 'Не удалось сохранить порядок'); });
    });
  });
  $$('[data-sortable-local]').forEach(function (list) { sortable(list, function () { list.dispatchEvent(new Event('change', { bubbles: true })); }); });
  d.addEventListener('click', function (e) {
    var m = e.target.closest('[data-move]'); if (!m) return;
    var li = m.closest('li'), dir = +m.getAttribute('data-move');
    if (dir < 0 && li.previousElementSibling) li.parentNode.insertBefore(li, li.previousElementSibling);
    if (dir > 0 && li.nextElementSibling) li.parentNode.insertBefore(li.nextElementSibling, li);
    li.closest('form').dispatchEvent(new Event('change'));
  });

  // повторяющиеся поля (факты марки, шаги, вопросы)
  d.addEventListener('click', function (e) {
    var add = e.target.closest('[data-rep-add]');
    if (add) {
      var box = add.previousElementSibling.matches('[data-repeat]') ? add.previousElementSibling : $('[data-repeat]', add.parentNode);
      var rows = $$('[data-rep-row]', box), tpl = rows[rows.length - 1].cloneNode(true), idx = Date.now();
      $$('input, textarea, select', tpl).forEach(function (i) { if (i.name) i.name = i.name.replace(/\[\d+\](?=\[[^\]]+\]$)/, '[' + idx + ']'); if (i.tagName !== 'SELECT' && i.type !== 'file') i.value = ''; });
      $$('.a-photo-prev', tpl).forEach(function (p) { p.innerHTML = '<svg class="i"><use href="#i-photo"/></svg>'; });
      $$('[data-photo-clear]', tpl).forEach(function (b) { b.hidden = true; });
      box.appendChild(tpl); var f = $('input, textarea', tpl); if (f) f.focus();
    }
    var del = e.target.closest('[data-rep-del]');
    if (del) { var row = del.closest('[data-rep-row]'), bx = row.parentNode; if ($$('[data-rep-row]', bx).length > 1) row.remove(); else $$('input, textarea', row).forEach(function (i) { i.value = ''; }); bx.dispatchEvent(new Event('change', { bubbles: true })); }
  });

  // совместимость: модели зависят от марки
  var models = []; try { models = JSON.parse(($('[data-models]') || {}).textContent || '[]'); } catch (x) {}
  function bindCrow(row) {
    var mk = $('[data-c-make]', row), md = $('[data-c-model]', row);
    mk.addEventListener('change', function () {
      md.innerHTML = '<option value="">—</option>' + models.filter(function (m) { return String(m.mk) === mk.value; }).map(function (m) { return '<option value="' + m.id + '">' + esc(m.n) + '</option>'; }).join('');
    });
    md.addEventListener('change', function () {
      var m = models.filter(function (x) { return String(x.id) === md.value; })[0]; if (!m) return;
      var yf = $('[name$="[year_from]"]', row), yt = $('[name$="[year_to]"]', row);
      if (!yf.value && m.yf) yf.value = m.yf; if (!yt.value && m.yt) yt.value = m.yt;
      $$('.a-bodies input', row).forEach(function (c) { c.closest('.a-chip').style.opacity = m.b.length && m.b.indexOf(c.value) < 0 ? '.45' : ''; });
    });
  }
  $$('[data-crow]').forEach(bindCrow);
  var cAdd = $('[data-compat-add]');
  if (cAdd) cAdd.addEventListener('click', function () {
    var tpl = $('[data-compat-tpl]').innerHTML.replace(/__i__/g, 'n' + Date.now());
    var box = $('[data-compat]'); box.insertAdjacentHTML('beforeend', tpl);
    var row = box.lastElementChild; bindCrow(row); $('[data-c-make]', row).focus();
  });
  d.addEventListener('click', function (e) { var b = e.target.closest('[data-crow-del]'); if (b) { b.closest('[data-crow]').remove(); d.querySelector('[data-dirty-guard]').dispatchEvent(new Event('change')); } });

  // загрузка фото
  function upload(file) { var fd = new FormData(); fd.append('photo', file); return post(B + '/admin/upload', fd); }
  var phBox = $('[data-photos]'), phInput = $('[data-ph-input]'), phDrop = $('[data-ph-drop]');
  function renum() { $$('.a-ph', phBox).forEach(function (el, i) { $$('input', el).forEach(function (inp) { inp.name = inp.name.replace(/photos\[[^\]]*\]/, 'photos[' + i + ']'); }); }); }
  function addFiles(files) {
    Array.prototype.forEach.call(files, function (file) {
      var el = d.createElement('div'); el.className = 'a-ph is-uploading'; el.draggable = true;
      el.innerHTML = '<img alt="">';
      var rd = new FileReader(); rd.onload = function () { $('img', el).src = rd.result; }; rd.readAsDataURL(file);
      phBox.appendChild(el);
      upload(file).then(function (r) {
        if (!r.ok) { el.remove(); toast(r.error || 'Не получилось загрузить'); return; }
        el.classList.remove('is-uploading');
        el.innerHTML = '<img src="' + r.url + '" alt=""><input type="hidden" name="photos[0][id]" value="' + r.id + '"><input class="a-ph-alt" name="photos[0][alt]" placeholder="Подпись к фото" aria-label="Подпись к фото"><button type="button" class="a-ph-del" data-ph-del aria-label="Убрать фото"><svg class="i"><use href="#i-close"/></svg></button>';
        renum(); phBox.closest('form').dispatchEvent(new Event('change'));
      }).catch(function () { el.remove(); toast('Нет связи с сервером'); });
    });
  }
  if (phBox) {
    phInput.addEventListener('change', function () { addFiles(phInput.files); phInput.value = ''; });
    ['dragenter', 'dragover'].forEach(function (t) { phDrop.addEventListener(t, function (e) { e.preventDefault(); phDrop.classList.add('is-over'); }); });
    ['dragleave', 'drop'].forEach(function (t) { phDrop.addEventListener(t, function (e) { e.preventDefault(); phDrop.classList.remove('is-over'); }); });
    phDrop.addEventListener('drop', function (e) { if (e.dataTransfer.files.length) addFiles(e.dataTransfer.files); });
    sortable(phBox, function () { renum(); phBox.closest('form').dispatchEvent(new Event('change')); });
    phBox.addEventListener('click', function (e) { var b = e.target.closest('[data-ph-del]'); if (b) { b.closest('.a-ph').remove(); renum(); phBox.closest('form').dispatchEvent(new Event('change')); } });
  }
  // одиночное фото (категория, марка, баннер) — через делегирование, работает и в добавленных строках
  d.addEventListener('change', function (e) {
    var file = e.target.closest('[data-photo-file]'); if (!file || !file.files[0]) return;
    var w = file.closest('[data-photo-pick]'), inp = $('input[type=hidden]', w), prev = $('.a-photo-prev', w), clr = $('[data-photo-clear]', w);
    prev.style.opacity = '.4';
    upload(file.files[0]).then(function (r) { prev.style.opacity = ''; if (!r.ok) { toast(r.error); return; } inp.value = r.id; prev.innerHTML = '<img src="' + r.url + '" alt="">'; clr.hidden = false; w.closest('form').dispatchEvent(new Event('change')); });
    file.value = '';
  });
  d.addEventListener('click', function (e) {
    var clr = e.target.closest('[data-photo-clear]'); if (!clr) return;
    var w = clr.closest('[data-photo-pick]');
    $('input[type=hidden]', w).value = ''; $('.a-photo-prev', w).innerHTML = '<svg class="i"><use href="#i-photo"/></svg>'; clr.hidden = true; w.closest('form').dispatchEvent(new Event('change'));
  });

  // ключи (Telegram, Авито) уходят закодированными — фильтр хостинга не принимает их за атаку и не блокирует форму
  d.addEventListener('submit', function (e) {
    var f = e.target.closest && e.target.closest('[data-enc-form]'); if (!f || e.defaultPrevented) return;
    $$('[data-enc]', f).forEach(function (inp) {
      if (!inp.name) return;
      var h = d.createElement('input'); h.type = 'hidden'; h.name = inp.name + '_e';
      h.value = btoa(unescape(encodeURIComponent(inp.value.trim()))).replace(/[+]/g, '-').replace(/[/]/g, '_');
      f.appendChild(h); inp.removeAttribute('name');
    });
  });

  // раздел «Авито»: явное сохранение строки, цена на лету, групповые действия, категории
  (function () {
    var rows = $('[data-avito-results]'), bulk = $('[data-avito-bulk]'), cats = $('[data-avito-cats]'), demo = $('[data-avito-price-demo]');
    if (!rows && !bulk && !cats && !demo) return;
    var money = function (n) { return Math.round(n).toLocaleString('ru-RU').replace(/\s/g, ' ') + ' ₽'; };
    var num = function (v) { return Number(String(v).replace(',', '.').replace(/[^\d.]/g, '')); };
    var price = function (base, disc, rounding) {
      var raw = base * (100 - Math.max(0, Math.min(90, disc || 0))) / 100, p = Math.floor(Math.round(raw * 100) / 100 / rounding) * rounding;
      return Math.max(1, p < 1 ? Math.ceil(raw) : p);
    };
    function step(field, delta) {
      if (!field) return;
      var cur = field.value === '' ? num(field.placeholder) : num(field.value);
      field.value = Math.max(0, Math.min(90, Math.round(((cur || 0) + delta) * 100) / 100));
      field.dispatchEvent(new Event('input', { bubbles: true }));
      field.dispatchEvent(new Event('change', { bubbles: true }));
    }
    d.addEventListener('click', function (e) {
      var b = e.target.closest('[data-discount-step]');
      if (b && b.closest('[data-avito-results],[data-avito-bulk]')) step(b.closest('.discount-step').querySelector('[data-percent-step]'), Number(b.getAttribute('data-discount-step')));
    });
    d.addEventListener('keydown', function (e) {
      var f = e.target;
      if (!f.matches || !f.matches('[data-percent-step]') || !f.closest('[data-avito-results],[data-avito-bulk]') || (e.key !== 'ArrowUp' && e.key !== 'ArrowDown')) return;
      e.preventDefault(); step(f, e.key === 'ArrowUp' ? 1 : -1);
    });

    if (rows && window.fetch) {
      var rounding = Math.max(1, Number(rows.getAttribute('data-rounding')) || 1);
      rows.addEventListener('click', function (event) {
        const opener = event.target.closest('[data-avito-edit]');
        const closer = event.target.closest('[data-avito-close]');
        if (closer) closer.closest('dialog').close();
        if (!opener || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        const dialog = opener.closest('.av-row').querySelector('dialog');
        if (typeof dialog.showModal === 'function') {
          event.preventDefault();
          dialog.showModal();
        }
      });
      var recalc = function (form) {
        var li = form.closest('.av-row'), out = form.querySelector('[data-avito-total]');
        var fixedText = String(form.elements.price_fixed.value).trim().replace(/\s/g, '');
        var fixed = /^\d+$/.test(fixedText) ? Number(fixedText) : 0;
        if (fixed > 0 && fixed <= 10000000) { out.textContent = money(fixed); return; }
        var base = Number(li.getAttribute('data-base'));
        if (!base) { out.textContent = '—'; return; }
        var dField = form.elements.discount;
        out.textContent = money(price(base, dField.value === '' ? num(dField.placeholder) : num(dField.value), rounding));
      };
      var say = function (form, text, cls) { var m = form.querySelector('[data-avito-msg]'); m.textContent = text; m.className = 'av-row-msg' + (cls ? ' is-' + cls : ''); };
      var save = function (form, flag) {
        if (form._busy) { form._again = true; form._againFlag = flag || form._againFlag; return; }
        clearTimeout(form._t);
        form._busy = true; form._changedWhileBusy = false; form.setAttribute('aria-busy', 'true');
        form.querySelector('[data-avito-save]').disabled = true;
        say(form, 'Сохраняем…');
        fetch(form.action, { method: 'POST', body: new FormData(form), headers: { 'X-Avito': '1', 'X-CSRF': csrf }, credentials: 'same-origin' })
          .then(function (r) { return r.json().catch(function () { throw new Error(''); }); })
          .then(function (j) {
            if (!j.ok || !j.html) throw new Error(j.msg || '');
            var li = form.closest('.av-row'), tpl = d.createElement('template');
            tpl.innerHTML = j.html.trim();
            var fresh = tpl.content.firstElementChild;
            ['[data-avito-st]', '[data-avito-tags]'].forEach(function (s) {
              var current = li.querySelector(s), next = fresh.querySelector(s);
              if (current && next) current.replaceChildren(...next.childNodes);
            });
            var title = li.querySelector('.av-name'), newTitle = fresh.querySelector('.av-name');
            if (title && newTitle) title.textContent = newTitle.textContent;
            li.setAttribute('data-base', fresh.getAttribute('data-base'));
            li.dispatchEvent(new CustomEvent('avito-saved',{bubbles:true,detail:j.ready}));
            var wb = form.querySelector('[data-avito-wb]'), newWb = fresh.querySelector('[data-avito-wb]'); if(wb && newWb) wb.textContent = newWb.textContent;
            var newDisc = fresh.querySelector('input[name=discount]'); if(newDisc) { form.elements.discount.placeholder = newDisc.placeholder; form.elements.discount.title = newDisc.title; }
            if (!form._again && !form._changedWhileBusy) { var o = form.querySelector('[data-avito-total]'), n = fresh.querySelector('[data-avito-total]'); if (o && n) o.textContent = n.textContent; }
            form._dirty = !!form._again || !!form._changedWhileBusy; say(form, form._dirty ? 'Есть несохранённые изменения' : j.msg, form._dirty ? 'dirty' : 'ok');
            if (flag) toast(j.msg);
          })
          .catch(function (err) {
            say(form, err && err.message ? err.message : 'Не удалось сохранить. Обновите страницу и повторите.', 'err');
            if (flag) { flag.checked = !flag.checked; toast(err && err.message ? err.message : 'Не удалось сохранить'); }
          })
          .finally(function () {
            form._busy = false; form.removeAttribute('aria-busy'); form.querySelector('[data-avito-save]').disabled = false;
            if (form._again) { var f2 = form._againFlag; form._again = false; form._againFlag = null; save(form, f2); }
          });
      };
      rows.addEventListener('input', function (e) {
        var form = e.target.closest('[data-avito-row]');
        if (!form || e.target.type === 'checkbox') return;
        if (e.target.name === 'discount' || e.target.name === 'price_fixed') recalc(form);
        form._dirty = true; if(form._busy) form._changedWhileBusy = true;
        say(form, 'Есть несохранённые изменения', 'dirty');
      });
      rows.addEventListener('change', function (e) {
        var form = e.target.closest('[data-avito-row]');
        if (!form) return;
        form._dirty = true; if(form._busy) form._changedWhileBusy = true;
        say(form, 'Есть несохранённые изменения', 'dirty');
      });
      rows.addEventListener('submit', function (e) {
        var form = e.target.closest('[data-avito-row]');
        if (form) { e.preventDefault(); save(form); }
      });
      window.addEventListener('beforeunload', function(e){if($$('[data-avito-row]',rows).some(function(f){return f._dirty||f._busy;})){e.preventDefault();e.returnValue='';}});
      rows.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' && e.target.matches('[data-avito-row] input:not([type=checkbox])')) { e.preventDefault(); if (!e.target.form._busy) e.target.form.requestSubmit(e.target.form.querySelector('[data-avito-save]')); }
      });
    }

    if (bulk) {
      var all = $('[data-avito-all]', bulk), count = $('[data-avito-count]', bulk), hint = $('[data-avito-scope-hint]', bulk);
      const bulkDialog = $('[data-avito-bulk-dialog]', bulk);
      const openBulk = $('[data-avito-bulk-open]', bulk);
      if (bulkDialog?.showModal && openBulk) {
        openBulk.hidden = false;
        const closeBulk = $('[data-avito-bulk-close]', bulkDialog);
        openBulk.addEventListener('click', () => {
          const left = window.scrollX, top = window.scrollY;
          bulkDialog.showModal();
          bulkDialog.scrollTop=0;
          closeBulk.focus({ preventScroll: true });
          if (window.scrollX !== left || window.scrollY !== top) window.scrollTo({ left, top, behavior: 'instant' });
        });
        closeBulk.addEventListener('click', () => bulkDialog.close());
        bulkDialog.addEventListener('close', () => openBulk.focus({ preventScroll: true }));
      }
      const boxes = () => $$('input[name="ids[]"][form="av-bulk"]');
      const selectFilter = $('[data-select-filter]',bulk);
      const clearSelection = $('[data-clear-selection]',bulk);
      const publish = $('[name="publish_selected"]',bulk);
      const docCheck = bulk.elements.document_attestation;
      const docButton = $('button[value="document_confirm"]',bulk);
      const field = bulk.elements.selection;
      let index = JSON.parse($('[data-avito-index]',bulk).textContent);
      const selected = new Set(field.value.split(',').filter(id=>index[id]));
      const keyOf = url => JSON.stringify(['st','cat','q'].map(key=>url.searchParams.get(key)||''));
      let selectionKey = keyOf(new URL(location.href));
      const dock=d.createElement('div');
      dock.className='av-selection-dock';
      dock.hidden=true;
      dock.innerHTML='<strong></strong><button type="button" class="a-btn a-btn-soft">Действия</button><button type="button" class="a-btn a-btn-primary"></button>';
      d.body.append(dock);
      const dockButtons=$$('button',dock);
      dockButtons[0].onclick=()=>openBulk.click();
      dockButtons[1].onclick=()=>publish.click();
      let below=false;
      if ('IntersectionObserver' in window) new IntersectionObserver(([entry])=>{
        below=entry.boundingClientRect.bottom<0;
        dock.hidden=!below || !selected.size;
      }).observe(bulk);
      function sync() {
        const list=boxes();
        let visible=0, ready=0, active=0, confirmed=0;
        const snapshot={};
        for (const id of selected) {
          const item=index[id];
          if (!item) { selected.delete(id); continue; }
          if (item[2]) ready++;
          if (item[3]) active++;
          if (item[1]==='ok') confirmed++;
          else if (item[1]) snapshot[id]=item[1];
        }
        for (const box of list) {
          box.checked=selected.has(box.value);
          box.closest('.av-row').classList.toggle('is-selected',box.checked);
          if (box.checked) visible++;
        }
        const n=selected.size, total=Object.keys(index).length;
        field.value=Array.from(selected).join(',');
        all.checked=visible>0 && visible===list.length;
        all.indeterminate=visible>0 && visible<list.length;
        all.disabled=!list.length;
        selectFilter.checked=n>0 && n===total;
        selectFilter.indeterminate=n>0 && n<total;
        selectFilter.disabled=!total;
        count.textContent=n;
        $('[data-page-size]',bulk).textContent=list.length;
        $('[data-avito-filter-count]',bulk).textContent=total;
        $('[data-dialog-count]',bulk).textContent=n;
        openBulk.disabled=clearSelection.disabled=publish.disabled=!n;
        publish.textContent=n && active===n ? 'Обновить на Авито' : 'Отправить на Авито';
        dock.hidden=!n || !below;
        $('strong',dock).textContent='Выбрано '+n;
        dockButtons[1].textContent=n && active===n?'Обновить':'Отправить';
        hint.textContent=n ? 'На странице '+visible+' · Готовы '+ready+' · Нужна проверка '+(n-ready) : 'Отметьте товары на странице или во всех результатах фильтра.';
        if (!docCheck) return;
        const pending=Object.keys(snapshot);
        const unsupported=n-confirmed-pending.length;
        bulk.elements.doc_snapshot.value=JSON.stringify(snapshot);
        docCheck.checked=false;
        docCheck.disabled=docButton.disabled=!pending.length;
        $('[data-doc-review]',bulk).hidden=!pending.length;
        $('[data-doc-summary]',bulk).textContent='Можно подтвердить '+pending.length+' из '+n+'. Уже подтверждено '+confirmed+'. '+
          (unsupported?'В схеме Авито нет поля подтверждения у '+unsupported+'. ':'')+
          'Подтверждение не заменяет обязательные документы. Сохранение не запускает отправку.';
        docButton.textContent='Подтвердить для '+pending.length;
      }
      openBulk.addEventListener('click',()=>{
        if (!docCheck) return;
        docCheck.checked=false;
        $('[data-doc-review]',bulk).open=false;
        $('[data-doc-skus]',bulk).textContent=Object.keys(JSON.parse(bulk.elements.doc_snapshot.value)).map(id=>index[id][0]||'№ '+id).join(' · ');
      });
      rows.addEventListener('avito-saved',event=>{
        const id=event.target.dataset.id;
        if (index[id]) { index[id][2]=event.detail; sync(); }
      });
      all.addEventListener('change',()=>{
        for (const box of boxes()) all.checked ? selected.add(box.value) : selected.delete(box.value);
        sync();
      });
      selectFilter.addEventListener('change',()=>{
        selected.clear();
        if (selectFilter.checked) for(const id of Object.keys(index)) selected.add(id);
        sync();
      });
      clearSelection.addEventListener('click',()=>{selected.clear();sync();});
      d.addEventListener('change',e=>{
        if (!e.target.matches('input[name="ids[]"][form="av-bulk"]')) return;
        e.target.checked ? selected.add(e.target.value) : selected.delete(e.target.value);
        sync();
      });
      bulk.addEventListener('keydown',e=>{
        if(e.key==='Enter' && e.target.name==='discount'){e.preventDefault();bulk.requestSubmit($('button[value="discount"]',bulk));}
      });
      bulk.addEventListener('submit',e=>{
        const catalog=e.submitter?.name==='publish_catalog';
        const publishing=catalog || e.submitter?.name==='publish_selected';
        const op=e.submitter?.name==='op' ? e.submitter.value : '';
        const n=selected.size;
        const stop=msg=>{e.preventDefault(); if(msg) toast(msg);};
        if (rows.getAttribute('aria-busy')==='true' || bulk.dataset.sending) return stop('Дождитесь завершения операции.');
        if ($$('[data-avito-row]',rows).some(f=>f._dirty||f._busy)) return stop('Сначала сохраните изменения.');
        if (!catalog && !n) return stop('Выберите товары.');
        let question;
        if (publishing) {
          const ready=Array.from(selected).filter(id=>index[id][2]).length;
          if(!catalog && !ready) return stop('Нет готовых объявлений. Откройте причины в карточках или проверьте документы в «Действиях».');
          question=(catalog?'Отправить весь каталог без учёта фильтров?':'Отправить готовые объявления ('+ready+' из '+n+')?')+
            ' Готовые объявления обновятся с прежними ID. Авито обработает весь XML. Возможны расходы.';
        } else if (op==='document_confirm') {
          if (!docCheck?.checked) {
            docCheck?.setCustomValidity('Подтвердите сведения о документах.');
            docCheck?.reportValidity();
            docCheck?.setCustomValidity('');
            return stop();
          }
          question='Сохранить подтверждение о документах для '+Object.keys(JSON.parse(bulk.elements.doc_snapshot.value)).length+' товаров?';
        } else if (op==='exclude') question='Исключить из выгрузки '+n+' товаров? Авито может снять их с публикации.';
        else if (op==='discount' && bulk.elements.discount.value==='') {bulk.elements.discount.focus();return stop('Укажите скидку');}
        else if (op) question=e.submitter.textContent.trim()+' для выбранных товаров ('+n+')?';
        else return stop('Выберите действие.');
        if (!confirm(question)) return stop();
        bulk.elements.doc_snapshot.disabled=op!=='document_confirm';
        bulk.dataset.sending='1';
        bulkDialog.close();
      });
      window.addEventListener('pageshow',()=>{delete bulk.dataset.sending;sync();});
      sync();
      const filters = $('[data-avito-filters]');
      if (filters && rows && window.fetch && window.AbortController) {
        const feedback = $('[data-avito-filter-feedback]');
        const statuses = $$('[data-avito-status]');
        let request;
        let timer;
        const fields = Array.from(filters.elements).filter(field => field.name);
        const hasDraft = () => $$('[data-avito-row]', rows).some(form => form._dirty || form._busy);
        function updateFields(url) {
          for (const field of fields) field.value = url.searchParams.get(field.name) || '';
        }
        function formUrl() {
          const url = new URL(filters.action);
          for (const field of fields) if (field.value) url.searchParams.set(field.name, field.value);
          return url;
        }
        function filter(url, historyMode, delay = 0) {
          clearTimeout(timer);
          request?.abort();
          window.avProgress?.stop();
          if (hasDraft()) {
            rows.removeAttribute('aria-busy');
            feedback.textContent = 'Сохраните изменения в объявлении, затем повторите поиск.';
            if (historyMode === 'pop') history.replaceState(null, '', formUrl());
            return;
          }
          const current = new AbortController();
          request = current;
          rows.setAttribute('aria-busy', 'true');
          feedback.textContent = 'Обновляем список…';
          window.avProgress?.start('Обновляем список объявлений');
          timer = setTimeout(async () => {
            try {
              const response = await fetch(url, { signal: current.signal, credentials: 'same-origin', headers:{'X-Avito-Filter':'1'} });
              if (response.redirected) { location.assign(response.url); return; }
              if (!response.ok) throw new Error();
              const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
              const next = $('[data-avito-results]', doc);
              if (!next) throw new Error();
              if (request !== current || current.signal.aborted) return;
              if (hasDraft()) {
                feedback.textContent = 'Сохраните изменения в объявлении, затем повторите поиск.';
                return;
              }

              const oldPager = d.activeElement?.closest('.av-pages');
              rows.replaceChildren(...next.childNodes);
              for (const status of statuses) {
                const replacement = $('[data-avito-status="' + status.dataset.avitoStatus + '"]', doc);
                status.href = replacement.getAttribute('href');
                status.replaceChildren(...replacement.childNodes);
                if (replacement.hasAttribute('aria-current')) status.setAttribute('aria-current', 'true');
                else status.removeAttribute('aria-current');
              }
              index = JSON.parse($('[data-avito-index]',doc).textContent);
              const reset = selected.size && selectionKey!==keyOf(url);
              if (reset) selected.clear();
              selectionKey=keyOf(url);
              bulk.elements.back.value = $('#av-bulk [name="back"]', doc).value;
              sync();
              updateFields(url);
              if (historyMode === 'push' && url.href !== location.href) history.pushState(null, '', url);
              if (historyMode === 'replace') history.replaceState(null, '', url);
              if (oldPager) (rows.querySelector('.av-pages [aria-current]') || filters.elements.q).focus({ preventScroll: true });
              feedback.textContent = rows.querySelector('.av-count').textContent.trim().split(' · ')[0] + (reset ? ' · Фильтр изменён, выбор снят' : '');
            } catch (error) {
              if (!current.signal.aborted) {
                updateFields(new URL(location.href));
                feedback.textContent = 'Не удалось обновить список. Показаны прежние результаты.';
              }
            } finally {
              if (request === current) { rows.removeAttribute('aria-busy'); window.avProgress?.stop(); }
            }
          }, delay);
        }
        filters.elements.q.addEventListener('input', event => {
          if (!event.isComposing) filter(formUrl(), 'replace', 300);
        });
        filters.elements.q.addEventListener('compositionend', () => filter(formUrl(), 'replace', 300));
        filters.addEventListener('change', event => {
          if (event.target.matches('select')) filter(formUrl(), 'push');
        });
        filters.addEventListener('submit', event => {
          event.preventDefault();
          filter(formUrl(), 'push');
        });
        d.addEventListener('click', event => {
          const link = event.target.closest('a[data-avito-filter-link], a[data-avito-status]');
          if (!link || event.button || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
          event.preventDefault();
          filter(new URL(link.href), 'push');
        });
        window.addEventListener('popstate', () => filter(new URL(location.href), 'pop'));
      }
    }

    if (cats) {
      var q = $('[data-avito-cat-q]', cats), empty = $('[data-avito-cat-empty]', cats), sum = $('[data-avito-cat-sum]', cats), nothing = $('[data-avito-cat-nothing]', cats);
      var items = $$('[data-avito-cat]', cats);
      var plural = function (n, a, b, c) { var m = n % 10, h = n % 100; return m === 1 && h !== 11 ? a : (m >= 2 && m <= 4 && (h < 10 || h >= 20) ? b : c); };
      var filter = function () {
        var s = (q.value || '').trim().toLowerCase().replace(/ё/g, 'е'), shown = 0;
        items.forEach(function (li) {
          var ok = (empty.checked || Number(li.getAttribute('data-n')) > 0) && (!s || li.getAttribute('data-name').replace(/ё/g, 'е').indexOf(s) !== -1);
          li.hidden = !ok; if (ok) shown++;
        });
        nothing.hidden = shown > 0;
      };
      var total = function () {
        var c = 0, g = 0;
        items.forEach(function (li) { var on = li.querySelector('[data-avito-on]').checked && li.querySelector('[data-avito-leaf]').value !== ''; li.classList.toggle('is-off', !on); if (on) { c++; g += Number(li.getAttribute('data-n')); } });
        sum.textContent = 'Выгружаются ' + c + ' ' + plural(c, 'категория', 'категории', 'категорий') + ' · ' + g + ' ' + plural(g, 'товар', 'товара', 'товаров');
      };
      q.addEventListener('input', filter);
      empty.addEventListener('change', filter);
      cats.addEventListener('change', function (e) {
        var sel = e.target.closest('[data-avito-leaf]');
        if (sel) {
          var li = sel.closest('[data-avito-cat]'), any = false;
          $$('[data-avito-for]', li).forEach(function (l) { var on = l.getAttribute('data-avito-for') === sel.value; l.hidden = !on; if (on) any = true; $$('select', l).forEach(function (s) { s.disabled = !on; }); });
          li.querySelector('[data-avito-none]').hidden = any;
          li.querySelector('[data-avito-on]').checked = sel.value !== '';
        }
        total();
      });
      cats.addEventListener('submit', function () { $$('[data-avito-cat][hidden]', cats).forEach(function (li) { li.hidden = false; }); });
      filter(); total();
    }

    if (demo) {
      var out = $('[data-avito-demo-out]', demo), dF = demo.querySelector('[name="discount"]'), rF = demo.querySelector('[name="rounding"]');
      var show = function () {
        var dv = num(dF.value), r = Math.max(1, Number(rF.value) || 1), base = 1000;
        out.innerHTML = 'Например: товар за ' + money(base) + ' на WB будет стоить на Авито <b>' + money(price(base, dv, r)) + '</b>' + (dv ? ' (скидка ' + String(dv).replace('.', ',') + ' %)' : ' — без скидки') + '.';
      };
      dF.addEventListener('input', show); rF.addEventListener('change', show); show();
    }
  })();

})();

/* светлая и тёмная тема в админке: тот же выбор, что и на сайте (cookie avtom_theme) */
document.addEventListener('click', function (e) {
  var b = e.target.closest('[data-a-theme]'); if (!b) return;
  var h = document.documentElement, t = h.getAttribute('data-theme') === 'dark' ? 'light' : 'dark';
  document.cookie = 'avtom_theme=' + t + '; path=/; max-age=31536000; SameSite=Lax' + (location.protocol === 'https:' ? '; Secure' : '');
  var go = function () { h.setAttribute('data-theme', t); h.setAttribute('data-theme-choice', t); };
  if (document.startViewTransition && !matchMedia('(prefers-reduced-motion: reduce)').matches) document.startViewTransition(go); else go();
});

(() => {
  const box = document.querySelector('[data-setting-search]');
  if (!box) return;
  const results = box.nextElementSibling;
  const links = Array.from(results.querySelectorAll('a'));
  const words = s => s.toLowerCase().replace(/ё/g,'е').match(/[а-яa-z0-9]+/g) || [];
  const ignore = new Set('как где мне на для хочу можно это его ее и в с к по у из ли чтобы сайте админке пожалуйста нужно надо сделать изменить поменять'.split(' '));
  const synonyms = {
    скидка: ['процент','дешевле','уценка','акция'], цена: ['стоимость','ценник','прайс'],
    фото: ['фотография','снимок','изображение','картинка','галерея'],
    почта: ['email','емейл','мейл','письма'], заявка: ['запрос','обращение','лид'],
    вайлдберриз: ['wildberries','wb','вб','валберес','вайлдберис'], маркетплейсы: ['площадки','магазины'],
    удалить: ['убрать','очистить'], excel: ['эксель','xlsx','таблица'],
    артикул: ['sku','код'], импорт: ['загрузить','подтянуть','подгрузить']
  };
  const root = w => w.length>4 ? w.replace(/(?:иями|ами|ями|ого|ому|ыми|ими|ов|ей|ом|ем|ий|ый|ая|ое|ую|ые|ие|а|я|у|ю|ы|и|е)$/,'') : w;
  const near = (a,b) => {
    if (a===b) return true;
    if (Math.min(a.length,b.length)<4) return false;
    if (root(a)===root(b) || (Math.min(a.length,b.length)>=5 && (a.startsWith(b) || b.startsWith(a)))) return true;
    if (a.length<5 || Math.abs(a.length-b.length)>1) return false;
    let i=0,j=0,errors=0;
    while(i<a.length && j<b.length) {
      if(a[i]===b[j]){i++;j++;continue;}
      if(++errors>1)return false;
      if(a.length>=b.length)i++;
      if(b.length>=a.length)j++;
    }
    return errors+a.length-i+b.length-j<=1;
  };
  const index = links.map(a=>({a,title:words(a.textContent), text:words(a.dataset.terms)}));
  const en = "qwertyuiop[]asdfghjkl;'zxcvbnm,.";
  const ru = "йцукенгшщзхъфывапролджэячсмитьбю";
  function show() {
    const raw = box.value.toLowerCase();
    const tokens = words(raw).filter(w=>!ignore.has(w)).slice(0,12);
    const alternate = words(Array.from(raw,c=>en.includes(c) ? ru[en.indexOf(c)] : c).join(''));
    const matches = index.map(({a,title,text})=>{
      const intent = Object.entries(synonyms).reduce((total,[main,aliases]) => {
        if (!title.includes(main) && !aliases.some(alias=>title.includes(alias))) return total;
        return total + (tokens.some(t=>[main,...aliases].some(alias=>near(t,alias))) ? 8 : 0);
      },0);
      const score=tokens.reduce((sum,t,i)=>{
        const options=[t,alternate[i]].filter(Boolean);
        for (const [main,aliases] of Object.entries(synonyms)) {
          if ([main,...aliases].some(w=>near(w,t))) options.push(main,...aliases);
        }
        if (title.includes(t)) return sum+10;
        if (title.some(w=>options.slice(1).includes(w))) return sum+9;
        if (title.some(w=>options.some(x=>near(x,w)))) return sum+7;
        return sum+(text.some(w=>options.some(x=>near(x,w)))?2:0);
      },0);
      return {a,score:score+intent};
    }).filter(x=>x.score).sort((a,b)=>b.score-a.score).slice(0,7);
    links.forEach(a=>a.hidden=true);
    matches.forEach(({a})=>{a.hidden=false;results.insertBefore(a,results.lastElementChild);});
    results.lastElementChild.hidden=matches.length>0;
    results.hidden=!tokens.length;
  }
  box.addEventListener('input',show);box.addEventListener('focus',show);
  box.addEventListener('keydown',e=>{if(e.key==='Escape')results.hidden=true;
    if(e.key==='Enter' && !results.hidden){const a=results.querySelector('a:not([hidden])');if(a)a.click();}});
  document.addEventListener('click',e=>{if(!box.parentElement.contains(e.target))results.hidden=true;});
})();

(() => {
  const indicator = document.querySelector('[data-product-loading]');
  if (!indicator) return;
  document.addEventListener('click',event => {
    const link = event.target.closest('a[href]');
    const productsPath = (document.documentElement.dataset.base || '') + '/admin/products';
    if (link && (link.matches('[data-product-nav]') || (link.origin === location.origin && link.pathname === productsPath)) && !event.defaultPrevented && !event.metaKey && !event.ctrlKey && !event.shiftKey && !event.altKey) indicator.hidden=false;
  });
  document.addEventListener('submit',event => {
    if (!event.defaultPrevented && location.pathname.endsWith('/admin/products') && event.target.matches('.a-filters, .bulk-product-tools')) indicator.hidden=false;
  });
  window.addEventListener('pageshow',() => {indicator.hidden=true;});
})();

function bindProductList(signal) {
  const selectPage = document.querySelector('[data-select-page]');
  if (selectPage) {
    const rowBox = 'input[form="bulk-remove"][name="ids[]"]';
    const list = document.querySelector('[data-product-rows]');
    const count = document.querySelector('[data-selected-count]');
    const syncSelection = () => {
      const loaded = list.querySelectorAll(rowBox).length;
      const selected = list.querySelectorAll(rowBox + ':checked').length;
      selectPage.checked = loaded > 0 && selected === loaded;
      selectPage.indeterminate = selected > 0 && selected < loaded;
      count.textContent = 'Выбрано ' + selected + ' из ' + loaded;
    };
    selectPage.addEventListener('change',() => {
      list.querySelectorAll(rowBox).forEach(input => {input.checked=selectPage.checked;});
      syncSelection();
    });
    list.addEventListener('change',event => { if (event.target.matches(rowBox)) syncSelection(); });
    list.addEventListener('productsappended',syncSelection);
    window.addEventListener('pageshow',syncSelection,{signal});
    syncSelection();
  }
  const list = document.querySelector('[data-product-rows]');
  const continuation = document.querySelector('[data-product-continuation]');
  if (!list || !continuation) return;
  const next = () => continuation.querySelector('[data-product-next]');
  const status = continuation.querySelector('[data-product-load-status]');
  const progress = continuation.querySelector('progress');
  const label = continuation.querySelector('[data-product-progress]');
  const spinner = continuation.querySelector('.product-list-spinner');
  const total = Number(continuation.dataset.total);
  const loadedIds = new Set(Array.from(list.children, row => row.dataset.id));
  const bulk = document.getElementById('bulk-remove');
  const bulkButtons = Array.from(bulk.querySelectorAll('button[name]')).filter(button => button.name !== 'discount_all');
  const selectAll = bulk.querySelector('[data-select-page]');
  let loading = false;
  list.before(continuation);
  let restore=location.hash.slice(1);
  function restoreProduct() {
    if (!/^product-row-\d+$/.test(restore)) return;
    const row=document.getElementById(restore);
    if (!row) return;
    restore='';
    requestAnimationFrame(()=>{row.scrollIntoView({block:'start'});row.classList.add('is-restored');});
  }
  restoreProduct();
  list.addEventListener('productsappended',restoreProduct);

  function showProgress() {
    const loaded=loadedIds.size;
    progress.value=loaded;
    label.textContent=loaded+' из '+total+' товаров · '+Math.min(100,Math.floor(loaded*100/total))+'%';
    list.setAttribute('aria-busy',String(loading));
    spinner.hidden=!loading;
    bulkButtons.forEach(button => {button.disabled=loaded<total && selectAll.checked && !continuation.querySelector('[data-product-first]');});
    list.classList.toggle('is-loading-rows',loading);

    if (next()) next().hidden=loading;
  }
  selectAll.addEventListener('change', () => {
    showProgress();
    if (selectAll.checked && next() && !continuation.querySelector('[data-product-first]')) load();
  });

  document.addEventListener('keydown', event => {
    const field = event.target;
    if (!field.matches('[data-percent-step]') || !['ArrowUp','ArrowDown'].includes(event.key)) return;
    event.preventDefault();
    changePercent(field,event.key === 'ArrowUp' ? 1 : -1);
  },{signal});
  document.addEventListener('click', event => {
    const button = event.target.closest('[data-discount-step]');
    if (button) changePercent(button.closest('.discount-step').querySelector('[data-percent-step]'),Number(button.dataset.discountStep));
  },{signal});
  function changePercent(field, delta) {
    field.value = Math.max(0, Math.min(99, Math.round(((field.valueAsNumber || 0) + delta) * 100) / 100));
    field.dispatchEvent(new Event('input',{bubbles:true}));
  }

  const queuedEditors=new Set();
  let editorTimer=0, editorBusy=false;
  const editorObserver='IntersectionObserver' in window ? new IntersectionObserver(entries=>{
    for (const entry of entries) {
      if (!entry.isIntersecting) continue;
      editorObserver.unobserve(entry.target);
      queueEditor(entry.target);
    }
  },{rootMargin:'1100px 0px'}) : null;
  signal.addEventListener('abort',()=>{clearTimeout(editorTimer);queuedEditors.clear();editorObserver?.disconnect();},{once:true});
  function queueEditor(row) {
    if (!row.querySelector('[data-editor-pending]')) return;
    queuedEditors.add(row);
    if (!editorTimer && !editorBusy) editorTimer=setTimeout(loadEditors,25);
  }
  function trackEditors(scope) {
    for (const row of scope) {
      if (!row.querySelector('[data-editor-pending]')) continue;
      if (editorObserver) editorObserver.observe(row);
      else queueEditor(row);
    }
  }
  async function fetchMarkup(url,header) {
    for (let attempt=0;attempt<3 && !signal.aborted;attempt++) {
      const response=await fetch(url,{credentials:'same-origin',signal,headers:{[header]:'1'}}).catch(()=>null);
      if (response?.ok) return response.text();
      if (response && response.status<500 && response.status!==429) break;
      if (attempt<2) await new Promise(resolve=>setTimeout(resolve,250*(attempt+1)));
    }
    throw Error('Запрос не выполнен');
  }
  async function loadEditors() {
    editorTimer=0;
    if (editorBusy || !queuedEditors.size) return;
    editorBusy=true;
    const pending=Array.from(queuedEditors).slice(0,12);
    pending.forEach(row=>queuedEditors.delete(row));
    try {
      const url=new URL(location.href);
      url.hash='';
      url.searchParams.set('editor_ids',pending.map(row=>row.dataset.id).join(','));
      const temp=document.createElement('template');
      temp.innerHTML=await fetchMarkup(url,'X-Product-Editors');
      const editors=new Map(Array.from(temp.content.children,part=>[part.dataset.editorFor,part.firstElementChild]));
      for (const row of pending) {
        const editor=editors.get(row.dataset.id);
        const placeholder=row.querySelector('[data-editor-pending]');
        if (editor) {
          if (row.dataset.updatedAt) editor.querySelectorAll('[name="stamp"]').forEach(input=>{input.value=row.dataset.updatedAt;});
          placeholder?.replaceWith(editor);
        } else if (placeholder) placeholder.textContent='Товар изменился. Обновите список.';
      }
    } catch {
      for (const row of pending) {
        const placeholder=row.querySelector('[data-editor-pending]');
        if (!placeholder) continue;
        const retry=document.createElement('button');
        retry.className='a-btn a-btn-soft';retry.type='button';retry.textContent='Повторить загрузку полей';
        retry.addEventListener('click',()=>{placeholder.textContent='Загружаем параметры товара…';queueEditor(row);},{once:true});
        placeholder.replaceChildren(retry);
      }
    } finally {
      editorBusy=false;
      if (queuedEditors.size) editorTimer=setTimeout(loadEditors,25);
    }
  }
  trackEditors(list.children);
  let remaining;
  async function load(onePage=false) {
    const link=next();
    if (!link || loading) return;
    loading=true;
    status.textContent='';
    showProgress();
    try {
      const temp=document.createElement('template');
      temp.innerHTML=await fetchMarkup(link.href,onePage?'X-Product-Page':'X-Product-Index');
      const index=temp.content.querySelector('[data-product-rows]');
      const state=temp.content.querySelector('[data-product-continuation]');
      if (!index || !state || Number(state.dataset.total)!==total) throw Error();
      const rows=Array.from(index.children).filter(row=>!loadedIds.has(row.dataset.id));
      const more=onePage && state.querySelector('[data-product-next]');
      if (onePage && (!rows.length || rows.length!==index.children.length)) throw Error();
      if (more ? rows.length+loadedIds.size>=total : rows.length+loadedIds.size!==total) throw Error();
      for (let i=0;i<rows.length;i+=120) {
        const portion=rows.slice(i,i+120);
        const chunk=document.createDocumentFragment();
        for (const row of portion) {
          loadedIds.add(row.dataset.id);
          row.querySelector('input[form="bulk-remove"]').checked=selectAll.checked;
          chunk.appendChild(row);
        }
        list.appendChild(chunk);
        trackEditors(portion);
        list.dispatchEvent(new Event('productsappended'));
        if (i+120<rows.length) {
          showProgress();
          await new Promise(resolve=>setTimeout(resolve,0));
        }
      }
      if (more) {
        link.href=more.href;
        if (selectAll.checked) queueMicrotask(()=>load());
        else remaining?.observe(list.lastElementChild);
      } else link.remove();
    } catch {
      status.textContent='Список изменился или загрузка прервалась. Продолжите загрузку либо обновите страницу.';
      link.textContent='Продолжить загрузку';
    } finally { loading=false;showProgress(); }
  }
  continuation.addEventListener('click',event=>{
    if (!event.target.closest('[data-product-next]') || event.metaKey || event.ctrlKey) return;
    event.preventDefault();
    load();
  });
  if (!continuation.querySelector('[data-product-first]') && next()) {
    if (/^product-row-\d+$/.test(restore)) load();
    else if ('IntersectionObserver' in window) {
      remaining = new IntersectionObserver(entries => {
        if (!entries.some(entry => entry.isIntersecting)) return;
        remaining.disconnect();
        load(true);
      }, {rootMargin:'240px 0px'});
      remaining.observe(list.lastElementChild);
      signal.addEventListener('abort', () => remaining.disconnect(), {once:true});
    }
  }

  const categoryOptions=document.querySelector('[data-product-category-options]');
  if (categoryOptions) list.addEventListener('focusin',event=>{
    const select=event.target.closest('[data-product-category]');
    if (!select || select.dataset.optionsLoaded) return;
    const value=select.value;
    const template=categoryOptions.content.querySelector('select');
    select.replaceChildren(...Array.from(template.children,option=>option.cloneNode(true)));
    select.value=value;
    select.dataset.optionsLoaded='1';
  });

  if (list.hasAttribute('data-product-order')) {
    let drag=null, saving=false, target=null;
    function clearTarget() {
      if (target) target.classList.remove('drop-before','drop-after');
      target=null;
    }
    function updatePositions() {
      Array.from(list.children).forEach((row,index)=>{row.querySelector('[data-product-position]').value=index+1;});
    }
    async function move(row,anchor,side) {
      if (saving || loading || !anchor || row===anchor) return;
      const originalNext=row.nextElementSibling;
      saving=true;
      list.insertBefore(row,side==='before' ? anchor : anchor.nextElementSibling);
      try {
        const body=new FormData();
        body.set('_csrf',document.body.dataset.csrf);
        body.set('product',row.dataset.id);
        body.set('anchor',anchor.dataset.id);
        body.set('side',side);
        const reply=await fetch(list.dataset.productOrder,{method:'POST',body});
        if (!reply.ok || !(await reply.json()).ok) throw Error();
        status.textContent='Порядок сохранён.';
      } catch {
        list.insertBefore(row,originalNext);
        status.textContent='Не удалось сохранить порядок. Повторите перемещение.';
      } finally { saving=false; updatePositions(); }
    }
    list.addEventListener('change', async event => {
      const field = event.target;
      if (!field.matches('[data-product-position]')) return;
      const row = field.closest('.a-prow');
      const position = field.valueAsNumber - 1;
      const current = Array.from(list.children).indexOf(row);
      if (loading || saving || !Number.isInteger(position) || position < 0 || position >= total) {
        field.value = current + 1;
        return;
      }
      if (position >= list.children.length && next()) await load();
      if (position >= list.children.length || signal.aborted) { field.value = current + 1; return; }
      if (position !== current) move(row,list.children[position],position<current?'before':'after');
    });
    list.addEventListener('keydown',event=>{
      if (event.key==='Enter' && event.target.matches('[data-product-position]')) {
        event.preventDefault();
        event.target.blur();
      }
    });
    function sideOf(event,row) {
      const rect=row.getBoundingClientRect();
      return event.clientY<rect.top+rect.height/2?'before':'after';
    }
    list.addEventListener('dragstart',event=>{
      const handle=event.target.closest('.a-drag');
      if (!handle || loading || saving) {event.preventDefault();return;}
      drag=handle.closest('.a-prow');
      drag.classList.add('is-dragging');
      event.dataTransfer.setData('text/plain',drag.dataset.id);
      event.dataTransfer.effectAllowed='move';
    });
    list.addEventListener('dragover',event=>{
      if (!drag) return;
      const row=event.target.closest('.a-prow');
      if (!row || row===drag) return;
      event.preventDefault();
      clearTarget();
      target=row;
      target.classList.add('drop-'+sideOf(event,row));
    });
    list.addEventListener('drop',event=>{
      if (!drag) return;
      event.preventDefault();
      const row=event.target.closest('.a-prow');
      if (row) move(drag,row,sideOf(event,row));
      clearTarget();
    });
    list.addEventListener('dragend',()=>{
      drag?.classList.remove('is-dragging');
      drag=null;
      clearTarget();
    });
    async function moveOne(control,direction) {
      const row = control.closest('.a-prow');
      if (loading || saving) return;
      if (direction > 0 && !row.nextElementSibling && next()) await load();
      if (signal.aborted) return;
      const other = direction < 0 ? row.previousElementSibling : row.nextElementSibling;
      if (!other) return;
      move(row, other, direction < 0 ? 'before' : 'after');
      control.focus({preventScroll:true});
    }
    list.addEventListener('click',event=>{
      const button=event.target.closest('[data-product-move]');
      if (button) moveOne(button,Number(button.dataset.productMove));
    });
    list.addEventListener('keydown',event=>{
      if (!event.target.matches('.a-drag') || !['ArrowUp','ArrowDown'].includes(event.key)) return;
      event.preventDefault();
      moveOne(event.target,event.key==='ArrowUp'?-1:1);
    });
  }

  bulk?.addEventListener('formdata',event => {
    const ids=event.formData.getAll('ids[]');
    event.formData.delete('ids[]');
    event.formData.set('selected_ids',ids.join(','));
  });

  list.addEventListener('change',event=>{
    if(event.target.matches('[data-publication-toggle]')) event.target.form.requestSubmit();
  });
  function refreshPrice(form) {
    const prices = JSON.parse(form.dataset.priceInputs);
    const source = form.elements.price_source.value;
    const discount = form.elements.discount;
    const selected = [];
    form.querySelectorAll('[data-market-cell]').forEach(cell => {
      const code = cell.dataset.marketCell;
      const field = cell.querySelector('input[inputmode]');
      const entered = field.value.replace(/[\s\u00a0]/g, '').replace(',', '.');
      const value = entered ? (/^\d{1,9}(?:\.\d{1,2})?$/.test(entered) && Number(entered) > 0 ? Number(entered) : null) : prices.automatic[code];
      prices[code] = value;
      cell.classList.toggle('has-price',value !== null);
      if (value !== null && cell.querySelector('input[type=checkbox]').checked) selected.push(value);
    });
    selected.sort((a,b)=>a-b);
    const n = selected.length;
    const median = n ? (selected[Math.floor((n-1)/2)] + selected[Math.floor(n/2)]) / 2 : null;
    const base = source === 'median' ? median : prices[source] ?? null;
    const percent = discount.validity.valid ? discount.valueAsNumber || 0 : 0;
    const halfKopecks = base === null ? null : Math.round(base * 200);
    const basisPoints = Math.round(percent * 100);
    const current = halfKopecks === null ? null : Math.max(1, Math.ceil(halfKopecks * (10000 - basisPoints) / 2000000));
    const fmt = amount => Math.ceil(amount).toLocaleString('ru-RU') + ' ₽';
    const before = form.querySelector('[data-base-price]');
    before.textContent = base === null ? '—' : fmt(base);
    before.classList.toggle('price-before', base !== null && current < Math.ceil(base));
    form.querySelector('[data-price-preview]').textContent = current === null ? 'По запросу' : fmt(current);
    form.closest('.row-pricing').querySelector('[data-price-stats]').textContent = n
      ? 'Медиана '+fmt(median)+' · Средняя '+fmt(selected.reduce((sum,v)=>sum+v,0)/n)+' · Площадок '+n
      : 'Нет подтверждённых цен для медианы';
  }
  list.addEventListener('input', event => {
    const form = event.target.closest('.median-row');
    if (form && (['discount','price_source'].includes(event.target.name) || event.target.closest('[data-market-cell]'))) refreshPrice(form);
  });
  list.addEventListener('submit',async event => {
    const form=event.target.closest('[data-product-editor]');
    if (!form) return;
    event.preventDefault();
    if (form.getAttribute('aria-busy')==='true') return;
    const row=form.closest('.a-prow'), feedback=row.querySelector('[data-row-edit-status]');
    const body=new FormData(form);
    const button=event.submitter;
    if (button?.name) body.set(button.name,button.value);
    form.setAttribute('aria-busy','true');
    const toggle=form.elements.published;
    if(toggle) toggle.disabled=true;
    if (button) button.disabled=true;
    feedback.textContent = 'Сохраняем…';
    feedback.classList.remove('a-err');
    try {
      const response=await fetch(form.action,{method:'POST',body,headers:{'X-Product-Edit':'1'}});
      const result=await response.json();
      feedback.textContent=result.message;
      if (!result.ok) {if(toggle) toggle.checked=!toggle.checked;feedback.classList.add('a-err');return;}
      if (new URLSearchParams(location.search).get('st')==='attention') {
        location.reload();
        return;
      }
      if (result.links) {
        const links=row.querySelector('[data-row-market-links]');
        links.replaceChildren(...result.links.map(item=>{
          const link=document.createElement('a');
          link.className='a-btn a-btn-tone a-tone-violet';
          link.href=item.url;
          link.target='_blank';
          link.rel='noopener';
          link.textContent=item.label;
          return link;
        }));
      }
      if (result.product) {
        row.querySelectorAll('input[name=stamp]').forEach(s=>s.value=result.product.updated_at);
        row.querySelectorAll('input[name=sku]').forEach(s=>s.value=result.product.sku);
        row.querySelector('[data-public-link]').hidden=!Number(result.product.published);
        row.querySelector('[data-row-name]').textContent=result.product.name;
        row.querySelector('[data-row-sku]').textContent=result.product.sku;
        row.querySelector('[data-copy]').dataset.copy=result.product.sku;
        row.querySelector('[data-row-category]').textContent = result.category;
        row.dataset.updatedAt=result.product.updated_at;
        const priceTotal=row.querySelector('[data-row-total]');
        if (priceTotal) priceTotal.textContent=result.price;
        const priceForm = row.querySelector('.median-row');
        if (priceForm) {
          const category=priceForm.elements.category_id;
          if (!category.dataset.optionsLoaded) {
            category.options[0].value=result.product.category_id || '0';
            category.options[0].textContent=result.category;
          }
          category.value = result.product.category_id || '0';
          priceForm.dataset.priceInputs = JSON.stringify(result.inputs);
          priceForm.elements.price_source.value = result.source;
          priceForm.elements.discount.value = result.discount;
          refreshPrice(priceForm);
        }
      }
    } catch (error) {
      if(toggle) toggle.checked=!toggle.checked;
      feedback.textContent='Не удалось сохранить. Обновите страницу и повторите.';
      feedback.classList.add('a-err');
    } finally {form.removeAttribute('aria-busy');if(toggle)toggle.disabled=false;if(button)button.disabled=false;}
  });
}

(() => {
  const form=document.querySelector('[data-product-filters]');
  if (!form) return;
  const results=document.querySelector('[data-product-results]');
  const text=form.elements.q, category=form.elements.cat;
  const indicator=document.querySelector('[data-product-loading]');
  let bindings=new AbortController(), request, timer, revision=0;
  bindProductList(bindings.signal);
  const categorySearch=document.createElement('input');
  categorySearch.type='search';categorySearch.placeholder='Найти категорию';
  categorySearch.setAttribute('aria-label','Найти категорию');
  category.before(categorySearch);
  const options=Array.from(category.options,option=>option.cloneNode(true));
  function showCategoryOptions() {
    const selected=category.value, normalize=value=>value.toLocaleLowerCase('ru').replaceAll('ё','е');
    const query=normalize(categorySearch.value.trim());
    category.replaceChildren(...options.filter(option=>option.value==='' || option.value===selected || normalize(option.textContent).includes(query)).map(option=>option.cloneNode(true)));
    category.value=selected;
  }
  categorySearch.addEventListener('input',showCategoryOptions);
  categorySearch.addEventListener('keydown',event=>{
    if (event.key!=='Enter') return;
    event.preventDefault();
    const choices=Array.from(category.options).filter(option=>option.value && option.textContent.toLocaleLowerCase('ru').replaceAll('ё','е').includes(categorySearch.value.trim().toLocaleLowerCase('ru').replaceAll('ё','е')));
    if (choices.length===1) {
      category.value=choices[0].value;
      category.dispatchEvent(new Event('change',{bubbles:true}));
    } else category.focus({preventScroll:true});
  });
  async function update(expected,push=false) {
    request?.abort();
    const current=new AbortController();
    request=current;
    const url=new URL(form.action);
    for (const [key,value] of new FormData(form)) if (value!=='') url.searchParams.set(key,value);
    window.avProgress?.start('Обновляем товары…',false);
    results.setAttribute('aria-busy','true');
    try {
      const response=await fetch(url,{signal:current.signal,headers:{'X-Product-Filter':'1'}});
      if (!response.ok || response.redirected) throw Error();
      const doc=new DOMParser().parseFromString(await response.text(),'text/html');
      const next=doc.querySelector('[data-product-results]');
      if (!next || revision!==expected) return;
      bindings.abort();
      const heading=doc.querySelector('[data-product-heading]');
      if (heading) document.querySelector('[data-product-heading]')?.replaceWith(heading);
      results.replaceChildren(...next.childNodes);
      if (push) history.pushState(null,'',url);
      else history.replaceState(null,'',url);
      bindings=new AbortController();
      bindProductList(bindings.signal);
    } catch (error) {
      if (!current.signal.aborted && revision===expected) {
        let notice=results.querySelector('[data-search-error]');
        if (!notice) {
          notice=document.createElement('p');notice.dataset.searchError='';notice.className='a-err';
          results.prepend(notice);
        }
        notice.textContent='Не удалось обновить список. Нажмите «Найти», чтобы повторить.';
      }
    } finally {
      if (request===current) { results.removeAttribute('aria-busy'); window.avProgress?.stop(); }
      if (indicator) indicator.hidden=true;
    }
  }
  function schedule(delay,push=false) {
    clearTimeout(timer);
    request?.abort();
    const expected=++revision;
    timer=setTimeout(()=>update(expected,push),delay);
  }
  text.addEventListener('input',event=>{if (!event.isComposing) schedule(320);});
  text.addEventListener('compositionend',()=>schedule(320));
  form.addEventListener('change',event=>{if (event.target.matches('select')) schedule(0,true);});
  form.addEventListener('submit',event=>{event.preventDefault();schedule(0,true);});
  window.addEventListener('popstate',()=>{
    const params=new URL(location.href).searchParams;
    categorySearch.value='';
    showCategoryOptions();
    for (const field of form.elements) if (field.name) field.value=params.get(field.name)??'';
    schedule(0);
  });
})();

(() => {
  const enable=document.querySelector('[data-enable-push]');
  if (!enable) return;
  const test=document.querySelector('[data-test-push]');
  const disable=document.querySelector('[data-disable-push]');
  const status=document.querySelector('[data-push-status]');
  const base=document.documentElement.dataset.base;
  const usable='serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;
  const key=Uint8Array.from(atob(enable.dataset.enablePush.replace(/-/g,'+').replace(/_/g,'/')),c=>c.charCodeAt(0));
  let registration, subscription, reconnect=false;
  const describe=(text,connected=false)=>{
    status.textContent=text;
    test.disabled=!connected;
    disable.hidden=!connected;
    enable.textContent=connected?'Переподключить':'Подключить это устройство';
  };
  const endpoint=base+'/admin/notifications';
  async function post(name,value) {
    const body=new FormData();
    body.set(name,value);
    body.set('_csrf',document.body.dataset.csrf);
    const response=await fetch(endpoint,{method:'POST',body,headers:{Accept:'application/json'}});
    if (response.redirected) throw Error('Войдите в админку и повторите.');
    const result=await response.json();
    if (!result.ok && !result.message) throw Error('Сервер не сохранил подписку.');
    return result;
  }
  if (!usable) {
    describe('Для уведомлений на iPhone добавьте админку на экран «Домой» и откройте её оттуда.');
    enable.disabled=true;
    return;
  }
  async function ready() {
    registration=await navigator.serviceWorker.register(base+'/assets/admin-worker.php',{scope:base+'/',updateViaCache:'none'});
    await registration.update().catch(()=>{});
    return navigator.serviceWorker.ready;
  }
  const worker=ready();
  function sameKey(sub) {
    const old=sub.options?.applicationServerKey;
    return !old || (old.byteLength===key.length && new Uint8Array(old).every((value,i)=>value===key[i]));
  }
  async function save(sub) {
    const result=await post('subscription',JSON.stringify(sub));
    if (!result.ok) throw Error(result.message);
    subscription=sub;
    describe(result.last_failed ? 'Устройство подключено. Последняя отправка завершилась ошибкой. Проверьте звук тестом.'
      : result.last_ok ? 'Устройство подключено. Последняя отправка принята '+result.last_ok+'.' : 'Устройство подключено. Можно проверить звук.',true);
  }
  worker.then(async reg=>{
    if (Notification.permission==='denied') return describe('Уведомления заблокированы в настройках устройства.');
    const current=await reg.pushManager.getSubscription();
    if (Notification.permission==='granted' && current && sameKey(current)) await save(current);
    else describe('Подключите устройство для получения уведомлений.');
  }).catch(()=>describe('Не удалось проверить подключение. Попробуйте ещё раз.'));
  enable.addEventListener('click',async()=>{
    enable.disabled=true;
    try {
      if (await Notification.requestPermission()!=='granted') throw Error('Разрешите уведомления в настройках устройства.');
      const reg=await worker;
      let current=await reg.pushManager.getSubscription();
      if (current && (reconnect || subscription || !sameKey(current))) {
        await post('device_off',current.endpoint);
        await current.unsubscribe();
        subscription=null;
        current=null;
      }
      current ||= await reg.pushManager.subscribe({userVisibleOnly:true,applicationServerKey:key});
      await save(current);
      reconnect=false;
    } catch(error) { describe(error.message,Boolean(subscription)); }
    finally { enable.disabled=false; }
  });
  test.addEventListener('click',async()=>{
    if (!subscription) return;
    test.disabled=true;
    try {
      const result=await post('test_endpoint',subscription.endpoint);
      reconnect=Boolean(result.reconnect);
      if (reconnect) subscription=null;
      describe(result.message,Boolean(subscription));
    } catch(error) { describe(error.message,Boolean(subscription)); }
  });
  disable.addEventListener('click',async()=>{
    if (!subscription) return;
    try {
      await post('device_off',subscription.endpoint);
      await subscription.unsubscribe();
      subscription=null;
      describe('Уведомления на этом устройстве отключены.');
    } catch(error) { describe(error.message,Boolean(subscription)); }
  });
})();

if ((window.matchMedia('(display-mode: standalone)').matches || navigator.standalone) && window.Notification?.permission === 'default') document.querySelector('[data-installed-prompt]')?.removeAttribute('hidden');

(() => {
  const data=document.querySelector('[data-spec-catalog]');
  if (!data) return;
  const {fields,sets}=JSON.parse(data.textContent);
  const drafts=new WeakMap();
  const controls=container=>Array.from(container.querySelectorAll('[data-spec-key] input'));
  document.addEventListener('change',event=>{
    const category=event.target;
    if (!category.matches('select[name="category_id"]')) return;
    const group=category.form.querySelector('[data-product-spec-group]');
    if (!group) return;
    const grid=group.querySelector('[data-spec-fields]');
    const values=drafts.get(group) || {};
    controls(grid).forEach(input=>{values[input.parentElement.dataset.specKey]=input.value;});
    drafts.set(group,values);
    const keys=(sets[category.value] || []).filter(key=>key!==group.dataset.fixedSpec);
    grid.replaceChildren(...keys.filter(key=>fields[key]).map(key=>{
      const label=document.createElement('label');
      label.dataset.specKey=key;
      const title=document.createElement('span');
      title.textContent=fields[key].label;
      const input=document.createElement('input');
      input.name='attrs['+key+']';
      input.value=values[key] ?? '';
      if (fields[key].number) input.inputMode='decimal';
      else input.maxLength=300;
      label.append(title,input);
      return label;
    }));
    group.querySelector('[data-spec-empty]').hidden=keys.length>0;
    group.querySelector('[data-spec-empty]').textContent=Number(category.value)
      ? 'Для этой категории набор параметров пока не задан.' : 'Выберите категорию, чтобы увидеть её параметры.';
    const suggestions=JSON.parse(group.dataset.specSuggest);
    group.querySelector('[data-fill-specs]').hidden=!keys.some(key=>suggestions[key]&&!values[key]);
    group.querySelector('[data-spec-feedback]').textContent='';
    const link=category.form.querySelector('[data-spec-config]');
    if (link) {
      const path=(document.documentElement.dataset.base || '')+'/admin/categories';
      const params=new URLSearchParams({product:link.dataset.product,list:link.dataset.productList});
      link.href=Number(category.value) ? path+'/'+category.value+'?'+params+'#category-specs' : path;
    }
  });
  document.addEventListener('click',event=>{
    const button=event.target.closest('[data-fill-specs]');
    if (!button) return;
    const group=button.closest('[data-product-spec-group]');
    const suggestions=JSON.parse(group.dataset.specSuggest);
    let added=0;
    for (const input of controls(group)) {
      const suggestion=suggestions[input.parentElement.dataset.specKey];
      if (input.value.trim() || !suggestion) continue;
      input.value=suggestion;
      input.dispatchEvent(new Event('input',{bubbles:true}));
      added++;
    }
    group.querySelector('[data-spec-feedback]').textContent=added?'Заполнено полей: '+added:'Свободных полей с данными в описании нет.';
  });
})();

(() => {
  const link=document.querySelector('[data-spec-config]');
  if (!link || !Number(link.dataset.product)) return;
  const form=link.closest('form');
  const key='avtom.spec-return.'+link.dataset.product;
  const fields=()=>Array.from(form.querySelectorAll('input[name],textarea[name],select[name]')).filter(field=>
    field.name!=='_csrf' && field.type!=='hidden' && field.type!=='file' && field.type!=='button');
  link.addEventListener('click',()=>{
    const values=fields().map(field=>[field.name,field.value,field.checked]);
    try {sessionStorage.setItem(key,JSON.stringify(values));} catch {}
  });
  if (location.hash!=='#specs') return;
  try {
    const saved=JSON.parse(sessionStorage.getItem(key)||'null');
    sessionStorage.removeItem(key);
    if (!saved) return;
    const category=form.elements.category_id, selected=saved.find(([name])=>name==='category_id');
    if (selected && category.value!==selected[1]) {
      category.value=selected[1];category.dispatchEvent(new Event('change',{bubbles:true}));
    }
    const remaining=fields();
    for (const [name,value,checked] of saved) {
      const i=remaining.findIndex(field=>field.name===name);
      if (i<0) continue;
      const [field]=remaining.splice(i,1);
      if (field.type==='checkbox') field.checked=checked;
      else field.value=value;
    }
  } catch {}
})();

document.querySelectorAll('[data-spec-order]').forEach(list => {
  const rows = () => Array.from(list.children);
  const refresh = () => {
    const ordered = rows();
    ordered.forEach((row, index) => {
      row.querySelector('[data-spec-move="-1"]').disabled = index === 0;
      row.querySelector('[data-spec-move="1"]').disabled = index === ordered.length - 1;
    });
  };
  refresh();
  list.addEventListener('click', event => {
    const button = event.target.closest('[data-spec-move]');
    if (!button) return;
    const row = button.closest('li');
    const direction = Number(button.dataset.specMove);
    const adjacent = direction < 0 ? row.previousElementSibling : row.nextElementSibling;
    if (!adjacent) return;
    list.insertBefore(row, direction < 0 ? adjacent : adjacent.nextElementSibling);
    rows().forEach((item, index) => {
      item.querySelector('[data-spec-rank]').value = index + 1;
      const number = item.querySelector('[data-spec-number]');
      if (number) number.textContent = index + 1;
    });
    refresh();
    const focus = button.disabled ? row.querySelector('[data-spec-move="' + (-direction) + '"]') : button;
    focus.focus();
    row.querySelector('[data-spec-rank]').dispatchEvent(new Event('change', { bubbles: true }));
  });
});

(() => {
  const form = document.querySelector('[data-avito-audit-filters]');
  if (!form || !window.fetch || !window.AbortController) return;
  const results = document.querySelector('[data-avito-audit-results]');
  const statuses = document.querySelector('[data-avito-audit-statuses]');
  const feedback = document.querySelector('[data-avito-audit-feedback]');
  const csv = form.querySelector('[data-avito-audit-csv]');
  let request;

  async function update(url, push) {
    request?.abort();
    const current = new AbortController();
    request = current;
    window.avProgress?.start('Проверяем каталог…');
    results.setAttribute('aria-busy', 'true');
    feedback.textContent = 'Обновляем проверку…';
    try {
      const response = await fetch(url, { signal: current.signal, credentials: 'same-origin' });
      if (response.redirected) { location.assign(response.url); return; }
      if (!response.ok) throw new Error();
      const page = new DOMParser().parseFromString(await response.text(), 'text/html');
      const next = page.querySelector('[data-avito-audit-results]');
      if (!next) throw new Error();
      if (request !== current || current.signal.aborted) return;

      const active = document.activeElement;
      const focusResult = results.contains(active);
      for (const [index, link] of Array.from(statuses.querySelectorAll('a')).entries()) {
        const updated = page.querySelectorAll('[data-avito-audit-statuses] a')[index];
        link.href = updated.getAttribute('href');
        link.replaceChildren(...updated.childNodes);
        if (updated.hasAttribute('aria-current')) link.setAttribute('aria-current', 'true');
        else link.removeAttribute('aria-current');
      }
      results.replaceChildren(...next.childNodes);
      for (const input of form.elements) if (input.name) input.value = url.searchParams.get(input.name) || (input.name === 'filter' ? 'all' : input.name === 'cat' ? '0' : '');
      csv.href = page.querySelector('[data-avito-audit-csv]').getAttribute('href');
      if (push && url.href !== location.href) history.pushState(null, '', url.href);
      if (focusResult) (results.querySelector('[data-avito-audit-link]') || form.elements.q).focus({ preventScroll: true });
      feedback.textContent = '';
    } catch (error) {
      if (!current.signal.aborted) feedback.textContent = 'Список пока не обновился. Нажмите «Показать», чтобы повторить.';
    } finally {
      if (request === current) { results.removeAttribute('aria-busy'); window.avProgress?.stop(); }
    }
  }

  form.addEventListener('submit', event => {
    event.preventDefault();
    const url = new URL(form.action);
    url.search = new URLSearchParams(new FormData(form)).toString();
    update(url, true);
  });
  document.addEventListener('click', event => {
    const link = event.target.closest('[data-avito-audit-link]');
    if (!link || event.button || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
    event.preventDefault();
    update(new URL(link.href), true);
  });
  window.addEventListener('popstate', () => update(new URL(location.href), false));
})();

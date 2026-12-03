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
  d.addEventListener('click', function (e) { var c = e.target.closest('[data-copy]'); if (c && navigator.clipboard) navigator.clipboard.writeText(c.getAttribute('data-copy')).then(function () { toast('Скопировано'); }); });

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
  $$('[data-mp-url]').forEach(function (inp) {
    inp.addEventListener('blur', function () {
      var v = inp.value.trim(), mp = inp.getAttribute('data-mp-url'), fld = inp.closest('.a-field');
      var ok = !v || (mp === 'wb' ? /^https:\/\/([a-z0-9-]+\.)?(wildberries\.ru|wb\.ru)\//i : /^https:\/\/([a-z0-9-]+\.)?ozon\.ru\//i).test(v);
      fld.classList.toggle('is-err', !ok);
      var e = $('.a-err', fld); if (!e) { e = d.createElement('p'); e.className = 'a-err'; fld.appendChild(e); }
      e.textContent = ok ? '' : (mp === 'wb' ? 'Нужна ссылка с wildberries.ru' : 'Нужна ссылка с ozon.ru'); e.hidden = ok;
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
    list.addEventListener('mousedown', function (e) { var h = e.target.closest('.a-drag'); var row = e.target.closest('li, [data-rep-row]'); if (h && row) row.setAttribute('draggable', 'true'); });
  }
  $$('[data-sortable]').forEach(function (list) {
    var table = list.getAttribute('data-sortable'), base = { products: B + '/admin/products/order' }[table] || (B + '/admin/' + ({ makes: 'cars', models: 'cars' }[table] || table) + '/order');
    $$('li[data-id]', list).forEach(function (li) { li.setAttribute('draggable', 'true'); });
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
    if (location.pathname.endsWith('/admin/products') && event.target.matches('.a-filters, .bulk-product-tools')) indicator.hidden=false;
  });
  const selectPage = document.querySelector('[data-select-page]');
  if (selectPage) selectPage.addEventListener('change',() => {
    document.querySelectorAll('input[form="bulk-remove"]').forEach(input => {input.checked=selectPage.checked;});
  });
  window.addEventListener('pageshow',() => {indicator.hidden=true;});
})();

(() => {
  const list = document.querySelector('[data-product-rows]');
  const continuation = document.querySelector('[data-product-continuation]');
  if (!list || !continuation) return;
  const next = () => continuation.querySelector('[data-product-next]');
  const status = continuation.querySelector('[data-product-load-status]');
  let loading = false;
  const observer = 'IntersectionObserver' in window ? new IntersectionObserver(entries => {
    if (entries.some(entry => entry.isIntersecting)) load();
  }, {rootMargin:'320px'}) : null;
  if (next()) observer?.observe(continuation);

  async function load() {
    const link = next();
    if (!link || loading) return;
    loading = true;
    link.setAttribute('aria-busy','true');
    status.textContent = 'Загружаем следующие товары…';
    try {
      const response = await fetch(link.href, {credentials:'same-origin'});
      if (!response.ok) throw Error();
      const page = new DOMParser().parseFromString(await response.text(),'text/html');
      const rows = page.querySelector('[data-product-rows]');
      if (!rows) throw Error();
      for (const row of Array.from(rows.children)) {
        if (list.querySelector('[data-id="'+row.dataset.id+'"]')) continue;
        const checkbox = row.querySelector('input[form="bulk-remove"]');
        if (checkbox) checkbox.checked = Boolean(document.querySelector('[data-select-page]')?.checked);
        list.append(row);
      }
      list.querySelectorAll('.a-drag').forEach(handle => { handle.hidden=true; });
      list.querySelectorAll('[draggable]').forEach(row => row.removeAttribute('draggable'));
      continuation.querySelector('[data-product-progress]').textContent = page.querySelector('[data-product-progress]').textContent;
      const more = page.querySelector('[data-product-next]');
      if (more) link.setAttribute('href',more.getAttribute('href')); else {link.remove(); observer?.disconnect();}
      status.textContent = '';
    } catch (error) {
      observer?.disconnect();
      status.textContent = 'Не удалось загрузить. Нажмите «Загрузить ещё», чтобы повторить.';
    } finally { loading=false; link.removeAttribute('aria-busy'); }
  }
  continuation.addEventListener('click',event => {
    if (!event.target.closest('[data-product-next]') || event.metaKey || event.ctrlKey) return;
    event.preventDefault();
    load();
  });

  const bulk=document.getElementById('bulk-remove');
  bulk?.addEventListener('formdata',event => {
    const ids=event.formData.getAll('ids[]');
    event.formData.delete('ids[]');
    event.formData.set('selected_ids',ids.join(','));
  });

  list.addEventListener('change',event=>{
    if(event.target.matches('[data-publication-toggle]')) event.target.form.requestSubmit();
  });
  list.addEventListener('input',event=>{
    const form=event.target.closest('.median-row');
    if (!form || event.target.name!=='discount' || !form.dataset.median || !event.target.validity.valid) return;
    const price=Math.ceil(Number((Number(form.dataset.median)*(1-event.target.valueAsNumber/100)).toFixed(8)));
    form.querySelector('[data-price-preview]').textContent=price.toLocaleString('ru-RU')+' ₽';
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
      if (result.product) {
        const stamp=row.querySelector('input[name=stamp]');
        row.querySelectorAll('input[name=stamp]').forEach(s=>s.value=result.product.updated_at);
        row.querySelectorAll('input[name=sku]').forEach(s=>s.value=result.product.sku);
        row.querySelector('[data-public-link]').hidden=!Number(result.product.published);
        row.querySelector('[data-base-price]').textContent=result.base;
        row.querySelector('[data-price-preview]').textContent=result.preview;
      }
    } catch (error) {
      if(toggle) toggle.checked=!toggle.checked;
      feedback.textContent='Не удалось сохранить. Обновите страницу и повторите.';
      feedback.classList.add('a-err');
    } finally {form.removeAttribute('aria-busy');if(toggle)toggle.disabled=false;if(button)button.disabled=false;}
  });
})();

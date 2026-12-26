/* AVTO-M · панель управления */
// Первый живой поиск оставляет в истории исходный список. Остальные символы
// одного запроса меняют только эту запись до потери фокуса или отправки формы.
function adminFilterHistory(field) {
  let typing = false, rendered = location.search;
  field.addEventListener('blur', () => { typing = false; });
  return {
    changed: () => location.search !== rendered,
    record(url, mode) {
      if (mode !== 'pop' && url.href !== location.href) {
        if (mode === 'typing' && typing) history.replaceState(history.state, '', url);
        else history.pushState(null, '', url);
      }
      typing = mode === 'typing' && document.activeElement === field;
      rendered = url.search;
    }
  };
}

(function () {
  'use strict';
  var d = document, $ = function (s, r) { return (r || d).querySelector(s); }, $$ = function (s, r) { return Array.prototype.slice.call((r || d).querySelectorAll(s)); };
  var csrf = d.body.getAttribute('data-csrf'), B = d.documentElement.getAttribute('data-base') || '';
  var esc = function (s) { return String(s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); };
  var toastEl = $('#a-toast'), tt;
  function toast(m) { if (!toastEl) return; toastEl.textContent = m; toastEl.hidden = false; clearTimeout(tt); tt = setTimeout(function () { toastEl.hidden = true; }, 2600); }
  function post(url, data) { var fd = data instanceof FormData ? data : new FormData(); if (!(data instanceof FormData)) Object.keys(data || {}).forEach(function (k) { [].concat(data[k]).forEach(function (v) { fd.append(k + (Array.isArray(data[k]) ? '[]' : ''), v); }); }); fd.append('_csrf', csrf); return fetch(url, { method: 'POST', body: fd, headers: { 'X-CSRF': csrf } }).then(function (r) { return r.json(); }); }

  const picker=$('[data-av-edit]');
  if (picker) {
    const boxes=$$('input[name="fields[]"]',picker), all=$('[data-pick-all]',picker);
    const mode=$('[name=edit_mode]',picker), price=$('[name=price_source]',picker);
    const note=$('[data-pick-note]',picker), next=$('button[value=verify_selection]');
    const active=Number(picker.dataset.active), total=Number(picker.dataset.total);
    function updateFields(){
      const custom=mode?.value==='fields', count=boxes.filter(b=>b.checked).length;
      const prices=boxes.some(b=>b.checked && b.value==='price');
      const direct=custom && prices && count===1 && active===total;
      if(all){
        all.disabled=!custom;
        all.checked=count===boxes.length;
        all.indeterminate=count>0 && count<boxes.length;
        $('[data-pick-count]',picker).textContent=custom ? 'Выбрано '+count+' из '+boxes.length : '';
        boxes.forEach(b=>{ b.disabled=!custom; });
        $('.av-patch-fields',picker).hidden=!custom;
        $('.av-pick-tools',picker).hidden=!custom;
        note.textContent=!custom ? (mode.value==='retry'?'Авито повторно прочитает прежний файл.':'Заменим все поля карточки данными сайта. Ручные изменения на Авито могут пропасть.')
          : !count?'Отметьте хотя бы одно поле.'
          : direct?'Цена обновится по ID объявления. Общий файл, описание и фотографии не изменятся.'
          : 'Остальные поля сохраним из файла. Текущие цены и названия сверим с Авито. Правки описаний только в кабинете Авито нужно сохранить отдельно.';
      }
      price.disabled=!!active && !(custom && prices);
      price.closest('label').hidden=price.disabled;
      next.disabled=!!active && custom && !count;
      next.textContent=(direct?'Проверить цены':'Перейти к отправке')+' · '+total;
    }
    picker.addEventListener('change',e=>{
      if(e.target===all) boxes.forEach(b=>{ b.checked=all.checked; });
      updateFields();
    });
    window.addEventListener('pageshow',updateFields);
    updateFields();
  }

  const transfer=$('[data-price-transfer]');
  if(transfer){
    const status=$('[role=status]',transfer),bar=$('progress',transfer),stop=$('[data-price-stop]',transfer);
    let stopped=false;
    stop.onclick=()=>{stopped=true;stop.disabled=true;};
    async function sendPrices(token){
      try {
        while(token && !stopped) {
          const body=new FormData();
          body.set('_csrf',csrf);body.set('act','price_step');body.set('token',token);
          const response=await fetch(transfer.dataset.endpoint,{method:'POST',headers:{'X-Avito':'1','X-CSRF':csrf},body});
          const result=await response.json();
          if(!result.ok)throw new Error(result.msg||'Проверьте журнал Авито.');
          bar.value=result.done;
          status.textContent='Обработано '+result.done+' из '+bar.max+'.';
          token=result.next;
        }
        status.textContent+=(token?' Остановлено.':' Готово.')+' Обновите статусы Авито для сверки.';
      } catch(error) {
        status.textContent='Передача прервана. '+(error instanceof SyntaxError?'Проверьте подключение и обновите статусы.':error.message);
      } finally {stop.hidden=true;}
    }
    sendPrices(transfer.dataset.token);
  }

  // Меню и обучение используют одну границу ширины и одно состояние панели.
  var side = $('.a-side'), burger = $('[data-a-menu]'), main = $('.a-main');
  var compactMenu = matchMedia('(max-width: 980px)');
  function setMenu(open, tour) {
    if (!side || !burger) return;
    open = open && compactMenu.matches;
    side.classList.toggle('is-open', open);
    side.inert = !open && compactMenu.matches;
    burger.setAttribute('aria-expanded', String(open));
    burger.setAttribute('aria-label', open ? 'Закрыть меню' : 'Открыть меню');
    d.documentElement.classList.toggle('has-admin-menu', open && !tour);
    main.inert = open && !tour;
  }
  if (side && burger) {
    setMenu(false);
    compactMenu.addEventListener('change', function () {
      var hadFocus = side.contains(d.activeElement);
      setMenu(false);
      if (hadFocus && compactMenu.matches) burger.focus({ preventScroll: true });
    });
    window.addEventListener('pagehide', function () { setMenu(false); });
    burger.addEventListener('click', function () {
      var open = !side.classList.contains('is-open');
      setMenu(open);
      if (open) ($('[aria-current]', side) || $('a', side)).focus();
    });
    $('.a-menu-shade').addEventListener('click', function () {
      setMenu(false);
      burger.focus({ preventScroll: true });
    });
    d.addEventListener('focusin', function (e) {
      if (d.documentElement.classList.contains('has-admin-menu') && !side.contains(e.target) && e.target !== burger) setMenu(false);
    });
    d.addEventListener('keydown', function (e) {
      if (e.key === 'Escape' && d.documentElement.classList.contains('has-admin-menu')) {
        e.preventDefault();
        setMenu(false);
        burger.focus({ preventScroll: true });
      }
    });
  }

  // Шаг передаётся только в этой вкладке и только на следующую страницу.
  // Старая версия, другой сотрудник или другой адрес не возобновляют обучение.
  var tourEl = $('#a-tour');
  var RUN = tourEl && 'avm-tour-v' + tourEl.dataset.revision + '-' + tourEl.dataset.uid;
  function tourAction(action) {
    return post(B + '/admin/tour', { act: action }).catch(function () {
      toast('Не удалось запомнить выбор. Проверьте подключение к сети.');
    });
  }
  function tourFocus(e, panel) {
    if (e.key !== 'Tab') return;
    var buttons = $$('button:not([hidden])', panel), first = buttons[0], last = buttons[buttons.length - 1];
    if (e.shiftKey && d.activeElement === first) { e.preventDefault(); last.focus(); }
    else if (!e.shiftKey && d.activeElement === last) { e.preventDefault(); first.focus(); }
  }
  function tourUrl(path) {
    return B && path.indexOf(B + '/') !== 0 ? B + path : path;
  }
  // Анимация может быть отключена. Не держим невидимый слой над работающими кнопками.
  function finishOverlay(el) {
    el.inert = true;
    return Promise.allSettled(el.getAnimations().map(function (a) { return a.finished; })).then(function () { el.remove(); });
  }
  function runTour(raw, o) {
    o = o || {};
    var steps = raw.map(function (st) { return o.full ? { r: st[0], t: st[1], h: st[2], p: st[3] } : { r: null, t: st[0], h: st[1], p: st[2] }; });
    if (!o.full) steps = steps.filter(function (st) { return !st.t || resolve(st.t); });
    if (!steps.length) return;
    var returnFocus = d.activeElement;
    var i = 0, gone = false, wide = function () { return !compactMenu.matches; };
    var wrap = d.createElement('div'); wrap.className = 'a-tour'; wrap.setAttribute('role', 'dialog'); wrap.setAttribute('aria-modal', 'true'); wrap.setAttribute('aria-labelledby', 'a-tour-t');
    wrap.innerHTML = '<div class="a-tour-spot" aria-hidden="true"></div><div class="a-tour-card"><i class="a-tour-arrow" aria-hidden="true"></i><div class="a-tour-top"><span class="a-tour-n"></span><button type="button" class="a-tour-skip" data-tour="skip">' + (o.full ? 'Выйти из обучения' : 'Закрыть') + '</button></div><div class="a-tour-bar" aria-hidden="true"><i></i></div><h2 id="a-tour-t"></h2><p></p><div class="a-tour-btns"><button type="button" class="a-btn a-btn-ghost" data-tour="back">Назад</button><button type="button" class="a-btn a-btn-primary" data-tour="next">Дальше</button></div></div>';
    wrap.setAttribute('aria-describedby', 'a-tour-text');
    $('p', wrap).id = 'a-tour-text';
    $('.a-tour-card', wrap).setAttribute('aria-live', 'polite');
    d.body.appendChild(wrap);
    var spot = $('.a-tour-spot', wrap), card = $('.a-tour-card', wrap), arrow = $('.a-tour-arrow', wrap), bar = $('.a-tour-bar i', wrap);
    function place() {
      if (gone) return;
      var st = steps[i], t = resolve(st.t);
      var needSide = !!t && !wide() && !!t.closest('.a-side');
      if (side && needSide !== side.classList.contains('is-open')) {
        setMenu(needSide, true);
        if (needSide) {
          spot.style.opacity = 0;
          Promise.allSettled(side.getAnimations().map(function (a) { return a.finished; })).then(place);
          return;
        }
      }
      wrap.classList.toggle('has-spot', !!t);
      if (!t) { spot.style.opacity = 0; arrow.style.display = 'none'; card.className = 'a-tour-card is-center'; card.style.left = card.style.top = ''; return; }
      var sheet = !wide(), r = t.getBoundingClientRect(), pad = 6;
      card.className = sheet ? 'a-tour-card is-sheet' : 'a-tour-card is-side';
      var header = $('.a-top').offsetHeight;
      var nav = $('.a-steps-nav');
      if (nav && !t.closest('.a-steps-nav')) header += nav.offsetHeight;
      var bottom = innerHeight - (sheet ? card.offsetHeight + 32 : 32);
      if (!t.closest('.a-top, .a-side, .a-steps-nav') && (r.top < header + 10 || r.bottom > bottom)) {
        // Отводим место под фактическую высоту шапки и подсказки, включая переносы текста.
        var y = Math.max(header + 16, (bottom + header - r.height) / 2);
        scrollBy({ top: r.top - y, behavior: 'instant' });
        r = t.getBoundingClientRect();
      }
      spot.style.opacity = 1;
      spot.style.transform = 'translate(' + (r.left - pad) + 'px,' + (r.top - pad) + 'px)';
      spot.style.width = (r.width + pad * 2) + 'px'; spot.style.height = (Math.min(r.height, innerHeight * 0.7) + pad * 2) + 'px';
      if (sheet) {
        card.style.left = card.style.top = ''; arrow.style.display = 'none';
        // На телефоне действия карточки закреплены снизу. Показываем пояснение над ними.
        card.classList.toggle('is-above', r.top > bottom && r.top > card.offsetHeight + 24);
        return;
      }
      arrow.style.display = '';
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
        try { sessionStorage.setItem(RUN, JSON.stringify({i:i, dir:dir, ts:Date.now()})); }
        catch (error) { done(); toast('Для перехода между разделами разрешите хранение данных сайта.'); return; }
        gone = true;
        card.className = 'a-tour-card is-center is-go'; spot.style.opacity = 0; wrap.classList.remove('has-spot'); arrow.style.display = 'none';
        $('h2', card).textContent = 'Открываем раздел…'; $('p', card).textContent = st.h;
        location.replace(tourUrl(st.r)); return;
      }
      if (st.t && !resolve(st.t)) { if (dir < 0 && i > 0) return show(i - 1, -1); return show(i + 1, 1); }
      card.scrollTop = 0;
      $('h2', card).textContent = st.h; $('p', card).textContent = st.p;
      $('.a-tour-n', card).textContent = 'Шаг ' + (i + 1) + ' из ' + steps.length;
      bar.style.transform = 'scaleX(' + ((i + 1) / steps.length) + ')';
      $('[data-tour="back"]', card).hidden = i === 0;
      $('[data-tour="next"]', card).textContent = i === steps.length - 1 ? (o.full ? 'Завершить' : 'Понятно') : 'Дальше';
      place();
      $('[data-tour="next"]', card).focus({ preventScroll: true });
    }
    function done() {
      gone = true; wrap.classList.add('is-out'); setMenu(false);
      finishOverlay(wrap).then(function () {
        var target = returnFocus.closest('.a-help') || returnFocus.closest('dialog') || returnFocus === d.body ? main : returnFocus;
        if (target) target.focus({preventScroll:true});
      });
      d.removeEventListener('keydown', keys, true); window.removeEventListener('resize', place); window.removeEventListener('scroll', onScroll, true);
      if (o.full) {
        tourAction(i === steps.length - 1 ? 'done' : 'skip');
        if (i === steps.length - 1) toast('Обучение пройдено. Подсказки остаются в каждом разделе.');
      }
    }
    wrap.addEventListener('click', function (e) {
      var b = e.target.closest('[data-tour]'); if (!b || gone) return;
      var a = b.getAttribute('data-tour');
      if (a === 'skip') done(); else if (a === 'back') show(i - 1, -1); else show(i + 1, 1);
    });
    function keys(e) {
      if (gone) return;
      tourFocus(e, wrap);
      if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') { e.preventDefault(); e.stopImmediatePropagation(); }
      if (e.key === 'Escape') done();
      if (e.key === 'ArrowRight') show(i + 1, 1);
      if (e.key === 'ArrowLeft' && i > 0) show(i - 1, -1);
    }
    var raf = 0; function onScroll() { if (!raf) raf = requestAnimationFrame(function () { raf = 0; place(); }); }
    d.addEventListener('keydown', keys, true); window.addEventListener('resize', place); window.addEventListener('scroll', onScroll, true);
    requestAnimationFrame(function () { wrap.classList.add('is-on'); show(o.at || 0, o.dir || 1); });
  }
  function resolve(key) {
    if (!key) return null;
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
  var onb = $('#a-onb'), run;
  if (tourEl) {
    try {
      run = JSON.parse(sessionStorage.getItem(RUN));
      sessionStorage.removeItem(RUN);
    } catch (error) {}
  }
  if (tourEl && tourEl.hasAttribute('data-start')) {
    var replayUrl = new URL(location.href);
    replayUrl.searchParams.delete('tour');
    history.replaceState(history.state, '', replayUrl);
    tourAction('start');
    runTour(FULL, { full: true });
  } else if (run && Date.now() - run.ts < 120000 && FULL[run.i] && tourUrl(FULL[run.i][0]) === location.pathname) {
    runTour(FULL, { full: true, at: run.i, dir: run.dir });
  } else if (onb) {
    onb.hidden = false;
    requestAnimationFrame(function () {
      onb.classList.add('is-on');
      $('[data-onb="start"]', onb).focus({preventScroll:true});
      tourAction('seen');
    });
    var onbKey = function (e) {
      tourFocus(e, onb);
      if (e.key === 'Escape') $('[data-onb="skip"]', onb).click();
      if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') { e.preventDefault(); e.stopImmediatePropagation(); }
    };
    d.addEventListener('keydown', onbKey, true);
    onb.addEventListener('click', function (e) {
      var b = e.target.closest('[data-onb]'); if (!b || onb.inert) return;
      d.removeEventListener('keydown', onbKey, true);
      onb.classList.remove('is-on');
      var action = b.getAttribute('data-onb');
      tourAction(action);
      finishOverlay(onb).then(function () {
        main.focus({preventScroll:true});
        if (action === 'start') runTour(FULL, { full: true });
        else toast('Обучение можно пройти в разделе «Инструкция».');
      });
    });
  }
  var listGuide = $('.a-list-guide');
  if (listGuide && listGuide.showModal) {
    d.addEventListener('click', function (e) {
      if (!e.target.closest('[data-list-guide]') || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return;
      e.preventDefault();
      listGuide.showModal();
      listGuide.scrollTop = 0;
    });
    listGuide.addEventListener('click', function (e) {
      if (e.target !== listGuide) return;
      var r = listGuide.getBoundingClientRect();
      if (e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom) listGuide.close();
    });
  }
  var secData = $('#a-stour');
  d.addEventListener('click', function (e) {
    var b = e.target.closest('[data-stour]'); if (!b || !secData) return;
    e.preventDefault(); var h = b.closest('details'); if (h) h.open = false;
    if (listGuide && listGuide.open) listGuide.close();
    try { runTour(JSON.parse(secData.textContent)); } catch (x) {}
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
      const sku = button.closest('.av-single-field')?.querySelector('div') || button.closest('[data-id]')?.querySelector('[data-row-sku]');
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
  $$('[data-autosubmit]').forEach(function (f) { var t; f.addEventListener('input', function (e) { clearTimeout(t); t = setTimeout(function () { f.submit(); }, e.target.type === 'search' ? 450 : 0); }); });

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
    window.addEventListener('beforeunload', function (e) { if (dirty) { window.avProgress?.stop(); e.preventDefault(); e.returnValue = ''; } });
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

  const consent = $('[name="confirm_auto_catalog"]');
  if (consent) {
    const mode = consent.form.elements.mode;
    const updateConsent = () => {
      consent.closest('label').hidden = consent.disabled = mode.value !== 'all';
      consent.required = !consent.disabled;
      if (consent.disabled) consent.checked = false;
    };
    mode.addEventListener('change', updateConsent);
    updateConsent();
  }

  // Подтверждение требуется только при изменении состава источников.
  $$('[data-shop-sources]').forEach(group => {
    const baseline = JSON.parse(group.dataset.saved)?.map(String) ?? null;
    const options = $('[data-source-list]', group);
    const notice = $('[data-source-confirm]', group);
    const confirm = notice?.querySelector('input');
    function refresh() {
      const all = $('[name="source_mode"]:checked', group).value === 'all';
      options.hidden = options.disabled = all;
      if (!confirm) return;
      const checks = $$('input', options);
      const selected = checks.filter(input => input.checked).map(input => input.value);
      checks[0].required = !all && !selected.length;
      const changed = JSON.stringify(baseline) !== JSON.stringify(all ? null : selected);
      notice.hidden = confirm.disabled = !changed;
      confirm.required = changed;
      confirm.checked = false;
    }
    group.addEventListener('change', event => { if (event.target !== confirm) refresh(); });
    refresh();
  });

  // раздел «Авито»: явное сохранение строки, цена на лету, групповые действия, категории
  (function () {
    // На узком экране показываем текущий кабинет, раздел и фильтр в кнопке раскрытия.
    // Если скрипты отключены, исходные ссылки и поля остаются прямо на странице.
    // Keep a single canonical value in URLs, history and the bulk form.
    // The modal edits a draft. Only Apply (or the explicit reset) filters.
    const brandSelect = $('#av-brand-select');
    const brandOpen = $('#av-brand-open');
    const brandDialog = $('#av-brand-dialog');
    const brandReady = brandSelect && brandOpen && typeof brandDialog?.showModal === 'function' && typeof brandSelect.form.requestSubmit === 'function';
    function brandCaption() {
      if (!brandReady) return;
      const label = brandSelect.selectedOptions[0]?.textContent || 'Все бренды';
      const count = brandSelect.value.split(',').length;
      $('span', brandOpen).textContent = count > 1 ? 'Выбрано — ' + count : label;
      brandOpen.title = label;
      brandOpen.setAttribute('aria-label', 'Бренды. ' + label);
    }
    if (brandReady) {
      const search = $('input[type=search]',brandDialog);
      const allBrands = $('[data-brands-all]',brandDialog);
      const reset = $('[data-clear]',brandDialog);
      const brandTotals = $('[data-brand-totals]',brandDialog);
      const productTotals = $('[data-product-totals]',brandDialog);
      const list = $('.av-brand-choices',brandDialog);
      const apply = $('[data-apply]',brandDialog);
      const choices = () => $$('input:checked',list);
      function total() {
        const ids = choices();
        const n = ids.reduce((sum,item) => sum + Number(item.dataset.count),0);
        const size = list.childElementCount;
        allBrands.disabled = !size;
        allBrands.checked = size>0 && ids.length===size;
        allBrands.indeterminate = ids.length>0 && ids.length<size;
        brandTotals.textContent = ids.length ? 'Выбрано брендов — '+ids.length+' из '+size : 'Выберите бренды';
        productTotals.textContent = ids.length ? 'Товаров — '+n : '';
        apply.disabled = !ids.length || !n;
      }
      function find() {
        const needle=search.value.toLocaleLowerCase().trim();
        for (const row of list.children) row.hidden = !row.textContent.toLocaleLowerCase().includes(needle);
        $('[data-empty]',brandDialog).hidden = !!$('label:not([hidden])',list);
      }
      function commit(value) {
        brandDialog.close();
        // Keep the last combination available while the request is pending.
        // On failure the committed filter must still match the old selection.
        if (value.includes(',') && !Array.from(brandSelect.options).some(opt=>opt.value===value)) {
          const names = value.split(',').map(id=>Array.from(brandSelect.options).find(opt=>opt.value===id).textContent);
          const option = new Option(names.join(', '),value);
          option.dataset.combination = '';
          brandSelect.add(option);
        }
        brandSelect.value = value;
        brandCaption();
        brandSelect.form.requestSubmit();
      }
      brandOpen.addEventListener('click', () => {
        if (rows?.getAttribute('aria-busy')==='true') return;
        const active = new Set(brandSelect.value.split(','));
        list.replaceChildren();
        for (const opt of brandSelect.options) {
          if (!opt.value || !opt.hasAttribute('data-count') || (!Number(opt.dataset.count) && !active.has(opt.value))) continue;
          const row = d.createElement('label');
          const box = d.createElement('input');
          box.type='checkbox';
          box.value=opt.value;
          box.checked=active.has(opt.value);
          box.dataset.count=opt.dataset.count;
          const count = d.createElement('small');
          count.textContent=opt.dataset.count;
          row.append(box,d.createTextNode(opt.textContent),count);
          list.append(row);
        }
        search.value='';
        search.hidden=list.childElementCount<=8;
        reset.hidden=!brandSelect.value;
        list.scrollTop=0;
        find();
        total();
        brandDialog.showModal();
        (search.hidden ? (allBrands.disabled ? $('[data-cancel]',brandDialog) : allBrands) : search).focus();
      });
      allBrands.addEventListener('change',()=>{
        search.value='';
        find();
        for(const box of $$('input',list)) box.checked=allBrands.checked;
        total();
      });
      list.addEventListener('change',total);
      search.addEventListener('input',find);
      $('[data-cancel]',brandDialog).onclick=()=>brandDialog.close();
      reset.onclick=()=>commit('');
      apply.onclick=()=>{
        const values=choices().map(input=>Number(input.value)).sort((a,b)=>a-b);
        if (values.length) commit(values.join(','));
      };
      brandSelect.hidden=true;
      brandOpen.hidden=false;
      brandSelect.labels[0].htmlFor=brandOpen.id;
      brandCaption();
    }
    const filterSummary = $('.av-tools .av-compact-toggle b');
    function showFilterSummary() {
      if (!filterSummary) return;
      const values = $$('[data-avito-filters] select').filter(el => el.value).map(el => el.selectedOptions[0].textContent);
      filterSummary.textContent = values.join(' · ') || 'Все товары';
    }
    $$('.av-compact-toggle').forEach(toggle => {
      if (!toggle.contains(filterSummary)) {
        const selected = $('[aria-current]', d.getElementById(toggle.getAttribute('aria-controls')));
        if (!selected) return;
        $('b',toggle).textContent = selected.textContent;
      }
      toggle.addEventListener('click', () => toggle.setAttribute('aria-expanded', String(toggle.getAttribute('aria-expanded') !== 'true')));
      toggle.hidden = false;
    });
    showFilterSummary();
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
      function closeEditor(dialog) {
        const form = dialog.querySelector('[data-avito-row]');
        if (form._busy) return;
        if (form._dirty) {
          if (!confirm('Закрыть объявление и отменить несохранённые изменения?')) return;
          form.reset();
          form._dirty = false;
          recalc(form);
          say(form, '');
        }
        dialog.close();
      }
      rows.addEventListener('cancel', event => {
        if (event.target.matches('dialog.av-dialog')) {
          event.preventDefault();
          closeEditor(event.target);
        }
      }, true);
      rows.addEventListener('click', function (event) {
        const opener = event.target.closest('[data-avito-edit]');
        const closer = event.target.closest('[data-avito-close]');
        if (closer) closeEditor(closer.closest('dialog'));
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
            ['[data-avito-st]', '[data-avito-tags]', '[data-avito-basis]'].forEach(function (s) {
              var current = li.querySelector(s), next = fresh.querySelector(s);
              if (current && next) current.replaceChildren(...next.childNodes);
            });
            var title = li.querySelector('.av-name'), newTitle = fresh.querySelector('.av-name');
            if (title && newTitle) title.textContent = newTitle.textContent;
            li.setAttribute('data-base', fresh.getAttribute('data-base'));
            li.dispatchEvent(new CustomEvent('avito-saved',{bubbles:true,detail:j.ready}));
            var wb = form.querySelector('[data-avito-wb]'), newWb = fresh.querySelector('[data-avito-wb]'); if(wb && newWb) wb.textContent = newWb.textContent;
            var newDisc = fresh.querySelector('input[name=discount]'); if(newDisc) { form.elements.discount.placeholder = newDisc.placeholder; form.elements.discount.title = newDisc.title; }
            for (const name of ['price_fixed', 'discount', 'title']) {
              const input = form.elements[name];
              input.defaultValue = fresh.querySelector('[name="' + name + '"]').value;
              if (!form._again && !form._changedWhileBusy) input.value = input.defaultValue;
            }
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
      window.addEventListener('beforeunload', function(e){if($$('[data-avito-row]',rows).some(function(f){return f._dirty||f._busy;})){window.avProgress?.stop();e.preventDefault();e.returnValue='';}});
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
      const keyOf = url => JSON.stringify(['st','cat','brand','history','multiple','q'].map(key=>url.searchParams.get(key)||''));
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
        let visible=0, ready=0, confirmed=0;
        const snapshot={};
        for (const id of selected) {
          const item=index[id];
          if (!item) { selected.delete(id); continue; }
          if (item[2]) ready++;
          if (item[1]==='ok') confirmed++;
          else if (item[1]) snapshot[id]=item[1];
        }
        for (const box of list) {
          box.checked=selected.has(box.value);
          box.closest('.av-row').classList.toggle('is-selected',box.checked);
          if (box.checked) visible++;
        }
        const n=selected.size, total=Object.keys(index).length;
        // The filter reset notice stops applying as soon as another selection is made.
        const resetNotice=n && $('[data-avito-filter-feedback][data-selection-reset]');
        if (resetNotice) {
          resetNotice.textContent='';
          resetNotice.removeAttribute('data-selection-reset');
        }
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
        openBulk.disabled=clearSelection.disabled=!n;
        publish.disabled=!n || bulk.hasAttribute('data-avito-hold');
        dockButtons[1].disabled=publish.disabled;
        dock.hidden=!n || !below;
        $('strong',dock).textContent='Выбрано '+n;
        dockButtons[1].textContent=publish.textContent;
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
        if (rows.getAttribute('aria-busy')==='true' || bulk.dataset.sending || bulk.dataset.stockBusy) return stop('Дождитесь завершения операции.');
        if ($$('[data-avito-row]',rows).some(f=>f._dirty||f._busy)) return stop('Сначала сохраните изменения.');
        if (!catalog && !n) return stop('Выберите товары.');
        let question;
        if (publishing) {
          // Even an entirely blocked batch has a useful report with per-item reasons.
          if (!catalog && selectionKey!==keyOf(new URL(bulk.elements.back.value,location.href)))
            return stop('Фильтр изменился. Обновите список и выберите товары заново.');
        } else if (op==='document_confirm') {
          if (!docCheck?.checked) {
            docCheck?.setCustomValidity('Подтвердите сведения о документах.');
            docCheck?.reportValidity();
            docCheck?.setCustomValidity('');
            return stop();
          }
          question='Сохранить подтверждение о документах для '+Object.keys(JSON.parse(bulk.elements.doc_snapshot.value)).length+' товаров?';
        } else if (op==='exclude') question='Исключить из выгрузки '+n+' товаров? Авито может снять их с публикации.';
        else if (op==='include') question='Вернуть выбранные товары в следующую сборку XML с прежними ID? При обработке по расписанию Авито может начислить плату.';
        else if (op==='discount' && bulk.elements.discount.value==='') {bulk.elements.discount.focus();return stop('Укажите скидку');}
        else if (op) question=e.submitter.textContent.trim()+' для выбранных товаров ('+n+')?';
        else return stop('Выберите действие.');
        if (!publishing && op!=='wb_price' && !confirm(question)) return stop();
        bulk.elements.doc_snapshot.disabled=op!=='document_confirm';
        bulk.dataset.sending='1';
        bulkDialog.close();
      });
      window.addEventListener('pageshow',()=>{delete bulk.dataset.sending;sync();});
      sync();
      const stockCheck = $('[data-multiple-check]',bulk);
      if (stockCheck && window.fetch && window.AbortController) {
        const message = $('[data-multiple-message]',bulk);
        const refresh = $('[data-multiple-refresh]',bulk);
        const cancel = $('[data-multiple-stop]',bulk);
        let job;
        const stop = () => job?.abort();
        cancel.addEventListener('click',stop);
        bulkDialog.addEventListener('close',stop);
        stockCheck.addEventListener('click',async()=>{
          if (job || bulk.dataset.stockBusy || rows.getAttribute('aria-busy')==='true' || bulk.dataset.sending) return;
          const ids = Array.from(selected).filter(id=>index[id]?.[3]);
          if (!ids.length) {message.textContent='Выберите действующие объявления.';return;}
          if ($$('[data-avito-row]',rows).some(form=>form._dirty || form._busy)) {
            message.textContent='Сохраните изменения в карточках перед проверкой.';return;
          }
          const control = new AbortController();
          job=control;
          const actions=$$('button[type="submit"]',bulk).filter(el=>!el.disabled);
          actions.forEach(el=>el.disabled=true);
          stockCheck.disabled=true;
          cancel.hidden=false;
          refresh.hidden=true;
          let n=0,on=0,off=0,missing=0,skipped=selected.size-ids.length;
          try {
            while (n<ids.length) {
              message.textContent='Проверяем отметки · '+n+' из '+ids.length;
              const batch=ids.slice(n,n+10);
              const form=new URLSearchParams();
              form.set('act','multiple_check');
              form.set('_csrf',bulk.elements._csrf.value);
              batch.forEach(id=>form.append('ids[]',id));
              const res=await fetch(bulk.action,{method:'POST',body:form,signal:control.signal,credentials:'same-origin',headers:{'X-Avito':'1'}});
              if(res.redirected) throw new Error();
              const data=await res.json();
              if(!data.ok) {
                message.textContent=data.msg||'Проверка прервана. Повторите позже.';
                return;
              }
              if (![data.on,data.off,data.missing,data.skipped].every(Number.isInteger) ||
                data.on+data.off+data.missing+data.skipped!==batch.length) throw new Error();
              on+=data.on;off+=data.off;missing+=data.missing;skipped+=data.skipped;n+=batch.length;
              if (n<ids.length) await new Promise(done=>setTimeout(done,800));
            }
            message.textContent='Включено '+on+' · выключено '+off+' · нет данных '+missing+(skipped?' · пропущено '+skipped:'')+'.';
          } catch(e) {
            message.textContent=(control.signal.aborted?'Остановлено.':'Связь прервалась. Повторите проверку позже.')+' Проверено '+n+' из '+ids.length+'.';
          } finally {
            actions.forEach(el=>el.disabled=false);
            stockCheck.disabled=false;
            cancel.hidden=true;
            refresh.hidden=!n;
            job=null;
            sync();
          }
        });
        openBulk.addEventListener('click',()=>{
          if(!job){message.textContent='';refresh.hidden=true;}
        });
        refresh.addEventListener('click',()=>{
          const next=new URL(location.href);
          next.search=new URL(bulk.elements.back.value,location.href).search;
          next.hash='av-find';
          history.replaceState(history.state,'',next.href);
          location.reload();
        });
      }
      const group = $('[data-stock-group]',bulk);
      if (group && window.fetch && window.AbortController) {
        const get = name=>$('[data-stock-'+name+']',group);
        const qty=$('#av-group-qty',group), msg=get('message'), review=get('review'), entry=get('entry');
        const order=$('input',get('order')), zero=$('input',get('zero')), send=get('send'), stopButton=get('stop'), last=get('last');
        const report=get('report'), meter=$('progress',group), plan=get('plan'), back=get('back');
        const refresh=get('refresh'), close=$('[data-avito-bulk-close]',bulkDialog);
        let busy=false, state=null, stopped=false, origin='', pausedControls=[], run=false;
        const chosen=()=>JSON.stringify(Array.from(selected,id=>[Number(id),index[id]?.[0],index[id]?.[4]]));
        const stamp=()=>selectionKey+'|'+chosen();
        const blocked=()=>bulk.dataset.sending || rows.getAttribute('aria-busy')==='true' ||
          selectionKey!==keyOf(new URL(bulk.elements.back.value,location.href)) ||
          $$('[data-avito-row]',rows).some(form=>form._dirty || form._busy);
        function pending(on) {
          busy=on;
          last.disabled=qty.disabled=plan.disabled=send.disabled=close.disabled=on;
          if(on) {
            bulk.dataset.stockBusy='1';
            pausedControls=$$('button,input',bulkDialog).filter(el=>!group.contains(el) && !el.disabled);
            pausedControls.forEach(el=>el.disabled=true);
          } else {
            delete bulk.dataset.stockBusy;
            pausedControls.forEach(el=>el.disabled=false);
            pausedControls=[];
          }
        }
        async function api(action,fields={}) {
          const form=new URLSearchParams({act:'stock_group',action,_csrf:bulk.elements._csrf.value,...fields});
          const timer=new AbortController(), timeout=setTimeout(()=>timer.abort(),50000);
          try {
            const response=await fetch(bulk.action,{method:'POST',body:form,signal:timer.signal,credentials:'same-origin',headers:{'X-Avito':'1'}});
            if(response.redirected) throw new Error('Войдите в админку снова.');
            const data=await response.json();
            if(!data.ok || !response.ok) throw new Error(data.msg||'Авито не ответил.');
            return data;
          } catch(e) {
            if(e instanceof TypeError || e instanceof SyntaxError || timer.signal.aborted) throw new Error('Связь с сайтом прервалась.');
            throw e;
          } finally {clearTimeout(timeout);}
        }
        function reset() {
          state=null;run=false;
          msg.textContent='';qty.value='';zero.checked=order.checked=false;
          entry.hidden=false;review.hidden=true;report.open=false;
          last.hidden=false;
        }
        function details(s) {
          const labels=Object.entries(s.items||{}), special=new Set(s.order);
          report.hidden=!labels.length;
          $('summary',report).textContent=(s.phase==='ready'?'Проверить список':'Результат по артикулам')+' · '+labels.length;
          const list=$('ul',report);
          list.replaceChildren();
          const priority=id=>s.reasons[id]?1:s.results[id]?.state==='confirmed'?2:0;
          labels.sort((a,b)=>priority(a[0])-priority(b[0]));
          for(const [id,sku] of labels) {
            const r=s.results[id], stock=r?.actual;
            const li=d.createElement('li'), info=d.createElement('small');
            li.append(sku,info);
            let line=s.reasons[id] ? 'Пропущено · '+s.reasons[id] : s.phase==='ready'?'Установить '+s.quantity+' шт.':'Не отправлено';
            if (special.has(Number(id))) line=order.checked?'Под заказ · установить '+s.quantity+' шт.':'Под заказ · без изменений';
            if(r) {
              const available=stock?(stock.out?'нет в наличии':stock.unlimited?'без ограничения':stock.quantity+' шт.'):'нет данных';
              line=(r.state==='confirmed'?'Подтверждено':r.note)+' · доступно '+available;
              if(stock) line+=' · «Несколько штук» '+(stock.multiple?'включено':'выключено');
            }
            info.textContent=line;
            list.append(li);
          }
        }
        function render(s) {
          state=s;
          const ready=s.phase==='ready', working=s.phase==='running', other=s.order?.length||0, n=s.total+(order.checked?other:0);
          get('order').hidden=!ready || !other;
          $('span',get('order')).textContent='Включить товары под заказ ('+other+'). Подтверждаю, что по '+s.quantity+' шт. уже есть на складе. На сайте статус останется прежним.';
          const verified=s.counts.confirmed||0, rejected=s.counts.rejected||0;
          const sent=Object.keys(s.results||{}).length;
          entry.hidden=true;review.hidden=false;last.hidden=working && run;
          get('heading').textContent=ready?(n?'Объявлений к отправке — '+n+' · по '+s.quantity+' шт.':other?'Выбраны товары под заказ':'Нет объявлений для отправки'):
            working?'Обработано '+s.done+' из '+n+' · по '+s.quantity+' шт.':
            (s.phase==='stopped'?'Остановлено':'Проверка завершена')+' · по '+s.quantity+' шт.';
          get('info').textContent=ready?(n?'Изменится только количество на Авито. Цены и описания сохранятся. ':'')+
            (s.skipped?'Пропущено '+s.skipped+'. Причины в списке.':''):
            (working?(s.checking?'Сверяем доступное количество с Авито. ':'Проверяем активные объявления на Авито'+(s.page?' · страница '+s.page:'')+'. '):'')+
            'Принято '+s.accepted+' · количество совпало '+verified+' · отказов '+rejected+
            (s.skipped?' · пропущено '+s.skipped:'')+
            (working?' Не закрывайте страницу.':(sent>verified+rejected?' · требуют сверки '+(sent-verified-rejected):'')+
            (s.done<n?' · не отправлено '+(n-s.done-s.checking):'')+
            (s.counts.different?'. Доступное количество может отличаться из-за брони.':''));
          meter.hidden=!working;meter.max=n||1;meter.value=s.done;
          back.hidden=working;refresh.hidden=ready||working;
          get('zero').hidden=!ready || s.quantity!==0 || !n;
          send.hidden=!(ready&&n || working&&!run);
          send.textContent=ready?'Отправить на Авито · '+n:'Продолжить отправку';
          stopButton.hidden=!working;stopButton.disabled=stopped;
          if (s.items) details(s); else report.hidden=true;
          if (s.halt) msg.textContent=s.halt;
          if (!working && !ready) get('heading').textContent+=' · '+new Date(s.created*1000).toLocaleString('ru-RU',{day:'numeric',month:'short',hour:'2-digit',minute:'2-digit'});
        }
        function failure(error,afterSend=false) {
          msg.textContent=error.message+(afterSend?' Откройте «Последняя операция» и сверьте результат перед повтором.':'');
          last.hidden=false;
          if(afterSend) {send.hidden=stopButton.hidden=true;back.hidden=false;meter.hidden=true;}
        }
        async function prepare(readOnly) {
          if(busy || stockCheck?.disabled) return;
          if(!readOnly && (!selected.size || blocked())) {msg.textContent='Сохраните правки и проверьте выбор товаров.';return;}
          if(!readOnly && !/^(?:0|[1-9][0-9]{0,5})$/.test(qty.value.trim())) {
            msg.textContent='Укажите целое число от 0 до 999 999.';qty.focus();return;
          }
          stopped=run=false;zero.checked=order.checked=false;origin=stamp();report.open=false;pending(true);
          msg.textContent=readOnly?'Открываем результат…':'Проверяем список…';
          try {
            const s=await api(readOnly?'status':'plan',readOnly?{}:{quantity:qty.value.trim(),picked:chosen(),back:bulk.elements.back.value});
            msg.textContent='';
            if(s.phase==='empty' || readOnly && s.phase==='ready') {
              reset();msg.textContent='Сохранённых отправок пока нет.';return;
            }
            render(s);
            if(s.phase==='running') {
              const same=s.pending.every(id=>selected.has(String(id)) && index[id]?.[0]===s.items[id]);
              if(!same && !s.halt) send.hidden=true;
              msg.textContent=same||s.halt?'Осталась незавершённая отправка. Проверьте прежний список перед продолжением.':
                'В предыдущей отправке другие товары. Выберите их для продолжения или остановите отправку.';
              if(!s.pending.length || s.halt) send.textContent='Завершить сверку';
              report.open=true;
            }
          } catch(e) {failure(e);}
          finally {pending(false);}
        }
        async function advance(cancel=false) {
          if(busy || !state) return;
          if(!cancel && (blocked() || origin!==stamp())) {msg.textContent='Выбор изменился. Вернитесь к списку и проверьте товары.';return;}
          if(!cancel && state.phase==='ready' && !state.quantity && !zero.checked) {
            msg.textContent='Подтвердите нулевой остаток.';zero.focus();return;
          }
          pending(true);run=true;stopped=cancel;msg.textContent='';report.open=false;
          send.hidden=back.hidden=last.hidden=true;get('zero').hidden=get('order').hidden=true;
          try {
            let action=state.phase==='ready'?'send':'step';
            let stopSent=false;
            get('info').textContent='Проверяем активные объявления на Авито…';
            do {
              const cancelNow=stopped && !stopSent;
              const s=await api(cancelNow?'stop':action,{token:state.token,quantity:String(state.quantity),
                total:String(state.total+(order.checked?(state.order?.length||0):0)),order:order.checked?'yes':'',zero:zero.checked?'yes':''});
              if(cancelNow) stopSent=true;
              render(s);
              if(s.phase!=='running') break;
              action='step';
              if((!stopped||stopSent) && s.wait>0) await new Promise(resolve=>setTimeout(resolve,s.wait+20));
            } while(true);
          } catch(e) {failure(e,true);}
          finally {run=false;pending(false);}
        }
        group.hidden=false;
        openBulk.addEventListener('click',()=>{if(!busy) reset();});
        bulkDialog.addEventListener('cancel',e=>{if(busy)e.preventDefault();});
        bulk.addEventListener('submit',e=>{if(busy)e.preventDefault();},true);
        qty.addEventListener('keydown',e=>{if(e.key==='Enter'){e.preventDefault();prepare(false);}});
        order.onchange=()=>{if(state?.phase==='ready')render(state);};
        plan.onclick=()=>prepare(false);
        last.onclick=()=>prepare(true);
        send.onclick=()=>advance(false);
        back.onclick=()=>{reset();qty.focus();};
        stopButton.onclick=()=>{
          if(!busy) return advance(true);
          stopped=true;stopButton.disabled=true;msg.textContent='Завершаем текущий запрос. Остальные товары не отправим.';
        };
        refresh.onclick=()=>{
          const next=new URL(location.href);
          next.search=new URL(bulk.elements.back.value,location.href).search;
          next.hash='av-find';
          history.replaceState(history.state,'',next.href);
          location.reload();
        };
      }
      const filters = $('[data-avito-filters]');
      if (filters && rows && window.fetch && window.AbortController) {
        const feedback = $('[data-avito-filter-feedback]');
        const statuses = $$('[data-avito-status]');
        const navigation = adminFilterHistory(filters.elements.q);
        let request;
        let timer;
        const fields = Array.from(filters.elements).filter(field => field.name);
        const hasDraft = () => $$('[data-avito-row]', rows).some(form => form._dirty || form._busy);
        function updateFields(url) {
          for (const field of fields) {
            const value = url.searchParams.get(field.name) || '';
            if (field===brandSelect && !Array.from(field.options).some(opt=>opt.value===value)) continue;
            field.value = value;
          }
          brandCaption();
          showFilterSummary();
        }
        function formUrl() {
          const url = new URL(filters.action);
          for (const field of fields) if (field.value) url.searchParams.set(field.name, field.value);
          return url;
        }
        // При переходе в истории редактор остаётся открыт. Загружаем нужную
        // страницу после сохранения или отмены, сохранив обе записи истории.
        function resumeHistory() {
          if (navigation.changed()) filter(new URL(location.href), 'pop');
        }
        function deferFilter(mode) {
          updateFields(new URL(bulk.elements.back.value,location.href));
          feedback.textContent = 'Сохраните изменения в объявлении, затем повторите поиск.';
          if (mode === 'pop') {
            const editor = $('dialog.av-dialog[open]', rows);
            editor?.addEventListener('close', resumeHistory, { once:true });
          }
        }
        function filter(url, historyMode, delay = 0) {
          clearTimeout(timer);
          request?.abort();
          feedback.classList.remove('a-sr-m');
          if (hasDraft()) {
            rows.removeAttribute('aria-busy');
            deferFilter(historyMode);
            return;
          }
          const current = new AbortController();
          request = current;
          rows.setAttribute('aria-busy', 'true');
          feedback.textContent = 'Обновляем список…';
          timer = setTimeout(async () => {
            const finish = window.avProgress?.start('Обновляем объявления…', false);
            try {
              const response = await fetch(url, { signal: current.signal, credentials: 'same-origin', headers:{'X-Avito-Filter':'1'} });
              if (response.redirected) { location.assign(response.url); return; }
              if (!response.ok) throw new Error();
              const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
              const next = $('[data-avito-results]', doc);
              if (!next) throw new Error();
              if (request !== current || current.signal.aborted) return;
              if (hasDraft()) {
                deferFilter(historyMode);
                return;
              }

              const options = $('#av-brand-select',doc);
              if (brandSelect && !options) throw new Error();
              if (brandDialog?.open) brandDialog.close();
              if (brandSelect) brandSelect.replaceChildren(...options.childNodes);
              const oldPager = d.activeElement?.closest('.av-pages');
              rows.replaceChildren(...next.childNodes);
              const readyLink=$('[data-av-ready-link]');
              if (readyLink && next.dataset.readyHref) readyLink.href=next.dataset.readyHref;
              for (const status of statuses) {
                const replacement = $('[data-avito-status="' + status.dataset.avitoStatus + '"]', doc);
                status.href = replacement.getAttribute('href');
                status.replaceChildren(...replacement.childNodes);
                if (replacement.hasAttribute('aria-current')) status.setAttribute('aria-current', 'true');
                else status.removeAttribute('aria-current');
              }
              for (const value of ['fitment', 'codeconflict', 'former', 'unknown', 'hidden', 'archived', 'removed']) {
                const option = 'option[value="' + value + '"]';
                filters.elements.st.querySelector(option).textContent = $('[data-avito-filters] ' + option, doc).textContent;
              }
              index = JSON.parse($('[data-avito-index]',doc).textContent);
              const reset = selected.size && selectionKey!==keyOf(url);
              if (reset) selected.clear();
              selectionKey=keyOf(url);
              bulk.elements.back.value = $('#av-bulk [name="back"]', doc).value;
              for (const back of $$('.av-heading [name="back"], .av-overview .av-btns [name="back"]'))
                back.value = bulk.elements.back.value;
              sync();
              updateFields(url);
              navigation.record(url, historyMode);
              if (oldPager) (rows.querySelector('.av-pages [aria-current]') || filters.elements.q).focus({ preventScroll: true });
              feedback.toggleAttribute('data-selection-reset', !!reset);
              feedback.classList.toggle('a-sr-m', !reset);
              feedback.textContent = (rows.querySelector('[data-av-result-total]') || rows.querySelector('.av-count')).textContent.trim().split(' · ')[0] + (reset ? ' · Фильтр изменён, выбор снят' : '');
            } catch (error) {
              if (!current.signal.aborted) {
                updateFields(new URL(bulk.elements.back.value,location.href));
                feedback.removeAttribute('data-selection-reset');
                feedback.textContent = 'Список не обновился. Показаны прежние товары. Проверьте фильтры и нажмите «Найти».';
              }
            } finally {
              finish?.();
              if (request === current) rows.removeAttribute('aria-busy');
            }
          }, delay);
        }
        filters.elements.q.addEventListener('input', event => {
          if (!event.isComposing) filter(formUrl(), 'typing', 300);
        });
        filters.elements.q.addEventListener('compositionend', () => filter(formUrl(), 'typing', 300));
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
        window.addEventListener('popstate', () => {
          if (navigation.changed() || rows.hasAttribute('aria-busy')) filter(new URL(location.href), 'pop');
        });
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

/* Первый кадр задаёт JS_THEME_BOOT. При возврате из витрины или истории выбор мог измениться.
   Применяем сразу, без снимка всей страницы и очереди переключений на больших списках. */
(() => {
  const html = document.documentElement;
  const button = document.querySelector('[data-a-theme]');
  const scheme = matchMedia('(prefers-color-scheme: dark)');
  function apply(choice) {
    const hour = new Date().getHours();
    const dark = choice === 'auto' ? scheme.matches || hour >= 21 || hour < 7 : choice === 'dark';
    const theme = dark ? 'dark' : 'light';
    if (html.dataset.theme !== theme) html.dataset.theme = theme;
    if (html.dataset.themeChoice !== choice) html.dataset.themeChoice = choice;
    if (button) {
      button.title = dark ? 'Включить светлую тему' : 'Включить тёмную тему';
      button.setAttribute('aria-label', button.title);
    }
  }
  function refresh() {
    if (document.hidden) return;
    let saved;
    try { saved = document.cookie.match(/(?:^|;\s*)avtom_theme=(light|dark|auto)(?:;|$)/); }
    catch { return; }
    apply(saved ? saved[1] : 'auto');
  }
  button?.addEventListener('click', () => {
    const choice = html.dataset.theme === 'dark' ? 'light' : 'dark';
    apply(choice);
    try {
      document.cookie = 'avtom_theme=' + choice + '; path=/; max-age=31536000; SameSite=Lax' + (location.protocol === 'https:' ? '; Secure' : '');
    } catch { /* Браузер запретил запись, выбранная тема действует в этой вкладке. */ }
  });
  apply(html.dataset.themeChoice || 'auto');
  scheme.addEventListener('change', refresh);
  document.addEventListener('visibilitychange', refresh);
  window.addEventListener('pageshow', refresh);
})();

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
  const groups = Object.entries(synonyms).map(([main,aliases])=>[main,...aliases]);
  let index, lastQuery, visible = [];
  const en = "qwertyuiop[]asdfghjkl;'zxcvbnm,.";
  const ru = "йцукенгшщзхъфывапролджэячсмитьбю";
  function show() {
    const raw = box.value.toLowerCase();
    const tokens = words(raw).filter(w=>!ignore.has(w)).slice(0,12);
    if (!tokens.length) { results.hidden=true; return; }
    if (lastQuery===raw) { results.hidden=false; return; }
    // На страницах, где поиск не открывают, не разбираем весь текст инструкции.
    index ??= links.map(a=>({a,title:words(a.textContent),text:[...new Set(words(a.dataset.terms))]}));
    const alternate = words(Array.from(raw,c=>en.includes(c) ? ru[en.indexOf(c)] : c).join(''));
    const queries = tokens.map((token,i)=>{
      const expanded = groups.filter(g=>g.some(w=>near(w,token)));
      return {token,expanded,options:[token,alternate[i],...expanded.flat()].filter(Boolean)};
    });
    const intents = [...new Set(queries.flatMap(q=>q.expanded))];
    const matches = index.map(({a,title,text})=>{
      const intent = intents.reduce((sum,g)=>sum+(g.some(alias=>title.includes(alias))?8:0),0);
      const score=queries.reduce((sum,{token,options})=>{
        if (title.includes(token)) return sum+10;
        if (options.some((w,i)=>i>0 && title.includes(w))) return sum+9;
        if (title.some(w=>options.some(x=>near(x,w)))) return sum+7;
        return sum+(text.some(w=>options.some(x=>near(x,w)))?2:0);
      },0);
      return {a,score:score+intent};
    }).filter(x=>x.score).sort((a,b)=>b.score-a.score).slice(0,7).map(x=>x.a);
    lastQuery=raw;
    if (matches.length!==visible.length || matches.some((a,i)=>a!==visible[i])) {
      visible.forEach(a=>{ if (!matches.includes(a)) a.hidden=true; });
      matches.forEach(a=>{a.hidden=false;results.insertBefore(a,results.lastElementChild);});
      visible=matches;
    }
    results.lastElementChild.hidden=matches.length>0;
    results.hidden=false;
  }
  box.addEventListener('input',show);box.addEventListener('focus',show);
  box.parentElement.addEventListener('keydown',e=>{
    if(results.hidden) return;
    if(e.key==='Escape') {
      e.preventDefault();
      box.focus();
      results.hidden=true;
      return;
    }
    const items = [...results.querySelectorAll('a:not([hidden])')];
    if(e.key==='Enter' && e.target===box) items[0]?.click();
    if((e.key==='ArrowDown' || e.key==='ArrowUp') && items.length) {
      e.preventDefault();
      const next = items.indexOf(e.target) + (e.key==='ArrowDown' ? 1 : -1);
      (items[next] || box).focus();
    }
  });
  box.parentElement.addEventListener('focusout', e=>{
    if(e.relatedTarget && !box.parentElement.contains(e.relatedTarget)) results.hidden = true;
  });
  document.addEventListener('click',e=>{if(!box.parentElement.contains(e.target))results.hidden=true;});
})();

// Пока открыта вкладка списка, фильтры не сбрасывают незаписанные поля.
const pendingProductChanges = new Map();
function bindProductList(signal) {
  const selectPage = document.querySelector('[data-select-page]');
  let selectedIds=null, selectionPending=false;
  if (selectPage) {
    const rowBox = 'input[form="bulk-remove"][name="ids[]"]';
    const list = document.querySelector('[data-product-rows]');
    const count = document.querySelector('[data-selected-count]');
    const scope = document.querySelector('[data-product-continuation]')?.dataset.total;
    const panel = document.querySelector('.product-batch');
    const toggle = panel.querySelector('[data-batch-toggle]');
    if (toggle) {
      panel.classList.add('batch-compact');
      toggle.addEventListener('click',()=>{
        toggle.setAttribute('aria-expanded',String(!panel.classList.toggle('batch-compact')));
      });
    }
    let previousSelection=0;
    const syncSelection = () => {
      const loaded = list.querySelectorAll(rowBox).length;
      const selected = selectedIds?.size ?? list.querySelectorAll(rowBox + ':checked').length;
      const size=Number(scope) || loaded;
      selectPage.checked = selectionPending || selected > 0 && selected === size;
      selectPage.indeterminate = !selectionPending && selected > 0 && selected < size;
      count.textContent = selectionPending ? 'Выбираем товары…' : 'Выбрано ' + selected + ' из ' + size;
      if (toggle && selected && !previousSelection && matchMedia('(max-width:700px)').matches) {
        panel.classList.remove('batch-compact');
        toggle.setAttribute('aria-expanded','true');
      }
      previousSelection=selected;
    };
    selectPage.addEventListener('change',async () => {
      selectedIds=null;
      list.querySelectorAll(rowBox).forEach(input => {input.checked=selectPage.checked;});
      // При массовом выборе достаточно ID. Разметка и фотографии остальных
      // товаров появятся только при прокрутке или по явной команде.
      if (selectPage.checked && loadedIds.size<total) {
        selectionPending=true;
        selectPage.disabled=true;
        syncSelection();
        showProgress();
        status.textContent='';
        try {
          if (total>10000) throw Error();
          const result=JSON.parse(await fetchMarkup(location.href,'X-Product-Selection'));
          if (signal.aborted) return;
          const ids=new Set(result.ids.map(String));
          if (ids.size!==total || Array.from(loadedIds).some(id=>!ids.has(id))) throw Error();
          list.querySelectorAll(rowBox+':not(:checked)').forEach(input=>ids.delete(input.value));
          selectedIds=ids;
        } catch {
          list.querySelectorAll(rowBox).forEach(input=>{input.checked=false;});
          status.textContent=total>10000 ? 'Выберите до 10 000 товаров с помощью фильтров.' : 'Не удалось выбрать все товары. Обновите список и повторите.';
        } finally {
          selectionPending=false;
          selectPage.disabled=false;
          showProgress();
        }
      }
      syncSelection();
    });
    list.addEventListener('change',event => {
      const input=event.target;
      if (!input.matches(rowBox)) return;
      if (selectedIds) {
        if (input.checked) selectedIds.add(input.value);
        else selectedIds.delete(input.value);
      }
      syncSelection();
    });
    list.addEventListener('productsappended',syncSelection);
    window.addEventListener('pageshow',syncSelection,{signal});
    syncSelection();
  }
  const list = document.querySelector('[data-product-rows]');
  const continuation = document.querySelector('[data-product-continuation]');
  if (!list || !continuation) return;
  function displayAvitoStatus(row,label) {
    const status=row.querySelector('[data-product-avito-status]');
    status.hidden=!label;
    status.textContent=label ? 'Авито · '+label : '';
  }
  function marketLink(row,item) {
    const link=document.createElement('a');
    link.className='a-btn a-btn-ghost';
    link.dataset.marketLink=item.code;
    link.href=item.url;
    link.target='_blank';
    link.rel='noopener';
    link.textContent=item.label;
    const external=row.querySelector('[data-public-link] .i');
    if (external) link.append(external.cloneNode(true));
    return link;
  }
  // Returning from another tab or the history cache must not reset filters, scroll or edits.
  let statusRead=false;
  async function refreshAvitoLinks() {
    if (document.hidden || statusRead || signal.aborted) return;
    statusRead=true;
    try {
      const reply=await fetch(location.href,{signal,cache:'no-store',headers:{'X-Product-Avito':'1'}});
      if (!reply.ok || reply.redirected) return;
      const {avito,emptyStamp}=await reply.json();
      if (!avito || signal.aborted) return;
      const ids=new Set(Object.keys(avito));
      for (const label of list.querySelectorAll('[data-product-avito-status]:not([hidden])')) ids.add(label.closest('.catalog-row').dataset.id);
      for (const id of ids) {
        const row=document.getElementById('product-row-'+id);
        if (!row || row.querySelector('form[aria-busy=true]')) continue;
        const [label,url,stamp]=avito[id] || ['','',emptyStamp];
        displayAvitoStatus(row,label);
        const links=row.querySelector('[data-row-market-links]');
        const old=links.querySelector('[data-market-link=avito]');
        if (!url) old?.remove();
        else if (old) old.href=url;
        else links.append(marketLink(row,{code:'avito',url,label:'Авито'}));
        const fields=row.querySelector('.row-catalog-edit')?.elements;
        const field=fields?.namedItem('links[avito]');
        if (!field || field.value!==field.defaultValue) continue;
        field.value=field.defaultValue=url;
        fields.avito_url_stamp.value=stamp;
        const pending=pendingProductChanges.get(id);
        pending?.data.set('links[avito]',url);
        pending?.data.set('avito_url_stamp',stamp);
      }
    } catch { /* Keep the last view on a transient error. */ }
    finally { statusRead=false; }
  }
  window.addEventListener('pageshow',event=>{if (event.persisted) refreshAvitoLinks();},{signal});
  document.addEventListener('visibilitychange',refreshAvitoLinks,{signal});
  const next = () => continuation.querySelector('[data-product-next]');
  const status = continuation.querySelector('[data-product-load-status]');
  const progress = continuation.querySelector('progress');
  const label = continuation.querySelector('[data-product-progress]');
  const spinner = continuation.querySelector('.product-list-spinner');
  const total = Number(continuation.dataset.total);
  const loadedIds = new Set(Array.from(list.children, row => row.dataset.id));
  const bulk = document.getElementById('bulk-remove');
  const bulkButtons = Array.from(bulk.querySelectorAll('button[name]')).filter(button => button.name !== 'discount_all');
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
    bulkButtons.forEach(button => {button.disabled=selectionPending;});
    list.classList.toggle('is-loading-rows',loading);

    if (next()) next().hidden=loading;
  }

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
  signal.addEventListener('abort',()=>{clearTimeout(editorTimer);queuedEditors.clear();},{once:true});
  function queueEditor(row) {
    const pending=row.querySelector('[data-editor-pending]');
    if (!pending || pending.hasAttribute('aria-busy')) return;
    pending.setAttribute('aria-busy','true');
    queuedEditors.add(row);
    if (!editorTimer && !editorBusy) editorTimer=setTimeout(loadEditors,25);
  }
  // После «Загрузить остальные» держим за пределами экрана только краткий список.
  // Поля появляются без нажатия, в том числе при навигации с клавиатуры.
  const nearby = 'IntersectionObserver' in window ? new IntersectionObserver(entries=>{
    for (const entry of entries) {
      if (entry.isIntersecting) queueEditor(entry.target);
      else if (queuedEditors.delete(entry.target)) entry.target.querySelector('[data-editor-pending]')?.removeAttribute('aria-busy');
    }
  }, {rootMargin:'1000px 0px'}) : null;
  signal.addEventListener('abort',()=>nearby?.disconnect(),{once:true});
  list.addEventListener('focusin',event=>{
    const row=event.target.closest('.catalog-row');
    if (row?.querySelector('[data-editor-pending]')) queueEditor(row);
  });
  // Ввод номера документа по Enter не должен запускать первую кнопку скидки в форме.
  bulk.addEventListener('keydown',event=>{
    if (event.key!=='Enter' || event.isComposing || !event.target.matches('input')) return;
    event.preventDefault();
    const submit=event.target.closest('details[open]')?.querySelector('button[name]');
    if (submit && !submit.disabled) bulk.requestSubmit(submit);
  });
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
          nearby?.unobserve(row);
          placeholder?.replaceWith(editor);
          restoreFields(editor);
        } else if (placeholder) {
          placeholder.removeAttribute('aria-busy');
          placeholder.textContent='Товар изменился. Обновите список.';
        }
      }
    } catch {
      for (const row of pending) {
        const placeholder=row.querySelector('[data-editor-pending]');
        if (!placeholder) continue;
        nearby?.unobserve(row);
        placeholder.removeAttribute('aria-busy');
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
  function prepareFields(row) {
    if (!row.querySelector('[data-editor-pending]')) {
      if (pendingProductChanges.has(row.dataset.id)) restoreFields(row.querySelector('.row-catalog-edit'));
      return;
    }
    if (nearby) nearby.observe(row);
    else queueEditor(row);
  }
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
          row.querySelector('input[form="bulk-remove"]').checked=selectionPending || !!selectedIds?.has(row.dataset.id);
          chunk.appendChild(row);
        }
        if (signal.aborted) return;
        list.appendChild(chunk);
        portion.forEach(prepareFields);
        list.dispatchEvent(new Event('productsappended'));
        if (i+120<rows.length) {
          showProgress();
          await new Promise(resolve=>setTimeout(resolve,0));
        }
      }
      if (more) {
        link.href=more.href;
        remaining?.observe(list.lastElementChild);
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
  function expandCategory(select) {
    if (!select || !categoryOptions || select.dataset.optionsLoaded) return;
    const value=select.value;
    const template=categoryOptions.content.querySelector('select');
    select.replaceChildren(...Array.from(template.children,option=>option.cloneNode(true)));
    select.value=value;
    select.dataset.optionsLoaded='1';
  }
  list.addEventListener('focusin',event=>expandCategory(event.target.closest('[data-product-category]')));
  list.addEventListener('pointerdown',event=>expandCategory(event.target.closest('[data-product-category]')));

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
    const ids=selectedIds ? Array.from(selectedIds) : event.formData.getAll('ids[]');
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
    const manual = Number(form.elements.price.value.replace(/[\s\u00a0]/g,'').replace(',','.'));
    prices.manual = manual > 0 && Number.isFinite(manual) ? manual : null;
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
    form.querySelector('[data-price-stats]').textContent = n
      ? 'Медиана '+fmt(median)+' · Средняя '+fmt(selected.reduce((sum,v)=>sum+v,0)/n)+' · Площадок '+n
      : 'Нет цен маркетплейсов для сравнения';
  }
  function restoreFields(form) {
    const row=form.closest('.catalog-row');
    const pending=pendingProductChanges.get(row.dataset.id);
    if (!pending) return;
    const note=row.querySelector('[data-row-edit-status]');
    if (pending.stamp!==form.elements.stamp.value) {
      note.textContent='Товар изменился. Проверьте новые данные перед правкой.';
      pendingProductChanges.delete(row.dataset.id);
      return;
    }
    expandCategory(form.elements.category_id);
    for (const field of form.elements) {
      if (!field.name || field.type==='hidden') continue;
      if (field.name==='links[avito]' && pending.data.get('avito_url_stamp')!==form.elements.avito_url_stamp.value) continue;
      if (field.type==='checkbox') field.checked=pending.data.getAll(field.name).includes(field.value);
      else if (pending.data.has(field.name)) field.value=pending.data.get(field.name);
    }
    refreshPrice(form);
    note.textContent='Есть несохранённые изменения';
  }
  Array.from(list.children).forEach(prepareFields);
  list.addEventListener('input', event => {
    const field=event.target;
    const form=field.closest('.row-catalog-edit');
    if (!form) return;
    if (field.name==='price') {
      if (field.value.trim()) form.elements.price_source.value='manual';
      else if (form.elements.price_source.value==='manual') form.elements.price_source.value='median';
    }
    if (['discount','price_source','price','markets[]'].includes(field.name) || field.name.startsWith('manual_market[')) refreshPrice(form);
    const row=form.closest('.catalog-row');
    pendingProductChanges.set(row.dataset.id,{stamp:form.elements.stamp.value,data:new FormData(form)});
    const note=row.querySelector('[data-row-edit-status]');
    note.classList.remove('a-err');
    note.textContent='Есть несохранённые изменения';
  });
  list.addEventListener('submit',async event => {
    const form=event.target.closest('[data-product-editor]');
    if (!form) return;
    event.preventDefault();
    const row=form.closest('.catalog-row');
    const toggle=form.elements.published;
    const feedback=row.querySelector(toggle?'[data-visibility-status]':'[data-row-edit-status]');
    if (row.querySelector('[data-product-editor][aria-busy=true]')) return;
    const body=new FormData(form);
    const button=event.submitter;
    if (button?.name) body.set(button.name,button.value);
    const changes=pendingProductChanges.get(row.dataset.id);
    const visibility=row.querySelector('[data-publication-toggle]');
    const save=row.querySelector('[data-row-save]');
    visibility.disabled=true;
    if (save) save.disabled=true;
    form.setAttribute('aria-busy','true');
    feedback.textContent = 'Сохраняем…';
    feedback.classList.remove('a-err');
    try {
      const response=await fetch(form.action,{method:'POST',body,headers:{'X-Product-Edit':'1'}});
      const result=await response.json();
      feedback.textContent=result.message;
      if (!result.ok) {if(toggle) toggle.checked=!toggle.checked;feedback.classList.add('a-err');return;}
      if (!toggle && changes===pendingProductChanges.get(row.dataset.id)) pendingProductChanges.delete(row.dataset.id);
      if (signal.aborted) return;
      if (new URLSearchParams(location.search).get('st')==='attention' && !pendingProductChanges.size) {
        location.reload();
        return;
      }
      if (result.links) {
        const links=row.querySelector('[data-row-market-links]');
        links.replaceChildren(...result.links.map(item=>marketLink(row,item)));
        displayAvitoStatus(row,result.avitoLabel);
      }
      if (result.product) {
        row.querySelectorAll('input[name=stamp]').forEach(s=>s.value=result.product.updated_at);
        row.querySelector('[data-public-link]').hidden=!Number(result.product.published);
        row.querySelector('[data-row-name]').textContent=result.product.name;
        row.querySelector('[data-row-sku]').textContent=result.product.sku;
        row.querySelector('[name="ids[]"]').setAttribute('aria-label','Выбрать '+result.product.sku);
        row.querySelector('.a-prow-img').setAttribute('aria-label','Открыть карточку '+result.product.sku);
        row.querySelector('[data-copy]').dataset.copy=result.product.sku;
        row.querySelector('[data-row-category]').textContent = result.category;
        const wbInfo=row.querySelector('.row-orders-count');
        wbInfo.hidden=!result.wbNm;
        wbInfo.textContent=result.wbNm ? 'Артикул WB: '+result.wbNm+(result.wbOrders===null?'':' · Заказы WB за 30 дней: '+result.wbOrders) : '';
        row.dataset.updatedAt=result.product.updated_at;
        const priceForm=row.querySelector('.row-catalog-edit');
        priceForm?.setAttribute('aria-label','Изменить товар '+result.product.sku);
        const pending=pendingProductChanges.get(row.dataset.id);
        if (pending) {
          pending.stamp=result.product.updated_at;
          if (!toggle) feedback.textContent+=' Есть несохранённые изменения.';
        }
        if (priceForm && !pending) {
          const fields=priceForm.elements;
          fields.product_name.value=result.product.name;
          fields.sku.value=result.product.sku;
          fields.price.value=result.product.price_from ?? '';
          fields.rating_override.value=result.product.rating_override ?? '';
          fields.quantity.value=result.quantity ?? '';
          const category=fields.category_id;
          if (!category.dataset.optionsLoaded) {
            category.options[0].value=result.product.category_id || '0';
            category.options[0].textContent=result.category;
          }
          category.value = result.product.category_id || '0';
          priceForm.dataset.priceInputs = JSON.stringify(result.inputs);
          fields.price_source.value = result.source;
          fields.discount.value = result.discount;
          if (result.links) fields.avito_url_stamp.value=result.avitoStamp;
          for (const cell of priceForm.querySelectorAll('[data-market-cell]')) {
            const code=cell.dataset.marketCell;
            if (result.links) {
              const link=cell.querySelector('[type=url]');
              link.value=link.defaultValue=result.links.find(item=>item.code===code)?.url ?? '';
            }
            const manual=cell.querySelector('input[inputmode]');
            manual.value=result.manual[code]?.current ?? '';
            const price=result.inputs[code];
            manual.placeholder=price===null ? 'Нет цены' : Math.ceil(price).toLocaleString('ru-RU')+' ₽';
            const basis=cell.querySelector('[data-market-basis]');
            basis.hidden=price===null;
            basis.textContent=result.inputs.basis[code];
          }
          refreshPrice(priceForm);
        }
      }
    } catch (error) {
      if(toggle) toggle.checked=!toggle.checked;
      feedback.textContent='Не удалось сохранить. Обновите страницу и повторите.';
      feedback.classList.add('a-err');
    } finally {
      form.removeAttribute('aria-busy');
      visibility.disabled=false;
      if (save) save.disabled=false;
    }
  });
}

(() => {
  const form=document.querySelector('[data-product-filters]');
  if (!form) return;
  const results=document.querySelector('[data-product-results]');
  const text=form.elements.q, category=form.elements.cat;
  const navigation=adminFilterHistory(text);
  let bindings=new AbortController(), request, timer, revision=0;
  bindProductList(bindings.signal);
  const categorySearch=document.createElement('input');
  categorySearch.type='search';categorySearch.placeholder='Найти категорию';
  categorySearch.setAttribute('aria-label','Найти категорию');
  const categoryButton=form.querySelector('[data-search-category]');
  categorySearch.hidden=true;
  categorySearch.id='product-category-search';
  categoryButton.setAttribute('aria-controls',categorySearch.id);
  categoryButton.hidden=false;
  category.before(categorySearch);
  const filtersButton=form.querySelector('.product-filter-toggle');
  const compact=matchMedia('(max-width: 700px)');
  const countFilters=()=>Array.from(form.querySelectorAll('select')).filter(select=>select.value).length;
  let expanded=!!countFilters();
  function syncFilters() {
    const active=countFilters();
    filtersButton.hidden=!compact.matches;
    form.classList.toggle('filters-compact',compact.matches && !expanded);
    filtersButton.setAttribute('aria-expanded',String(expanded || !compact.matches));
    filtersButton.lastChild.nodeValue=active?'Фильтры ('+active+')':'Фильтры';
    document.querySelectorAll('[data-product-status]').forEach(link=>{
      if (link.dataset.productStatus===form.elements.st.value) link.setAttribute('aria-current','true');
      else link.removeAttribute('aria-current');
    });
  }
  syncFilters();
  compact.addEventListener('change',syncFilters);
  filtersButton.addEventListener('click',()=>{expanded=!expanded;syncFilters();});
  function toggleCategorySearch(open) {
    categoryButton.setAttribute('aria-expanded',String(open));
    categorySearch.hidden=!open;
    if (open) categorySearch.focus();
    else {
      categorySearch.value='';
      showCategoryOptions();
      if (document.activeElement===categorySearch) categoryButton.focus();
    }
  }
  categoryButton.addEventListener('click',()=>toggleCategorySearch(categorySearch.hidden));
  category.addEventListener('change',()=>toggleCategorySearch(false));
  const options=Array.from(category.options,option=>option.cloneNode(true));
  function showCategoryOptions() {
    const selected=category.value, normalize=value=>value.toLocaleLowerCase('ru').replaceAll('ё','е');
    const query=normalize(categorySearch.value.trim());
    category.replaceChildren(...options.filter(option=>option.value==='' || option.value===selected || normalize(option.textContent).includes(query)).map(option=>option.cloneNode(true)));
    category.value=selected;
  }
  categorySearch.addEventListener('input',showCategoryOptions);
  categorySearch.addEventListener('keydown',event=>{
    if (event.key==='Escape') {
      event.preventDefault();
      toggleCategorySearch(false);
      categoryButton.focus();
      return;
    }
    if (event.key!=='Enter') return;
    event.preventDefault();
    const choices=Array.from(category.options).filter(option=>option.value && option.textContent.toLocaleLowerCase('ru').replaceAll('ё','е').includes(categorySearch.value.trim().toLocaleLowerCase('ru').replaceAll('ё','е')));
    if (choices.length===1) {
      category.value=choices[0].value;
      category.focus({preventScroll:true});
      category.dispatchEvent(new Event('change',{bubbles:true}));
    } else category.focus({preventScroll:true});
  });
  async function update(expected,mode) {
    request?.abort();
    const current=new AbortController();
    request=current;
    const url=new URL(mode==='pop'?location.href:form.action);
    if (mode!=='pop') for (const [key,value] of new FormData(form)) if (value!=='') url.searchParams.set(key,value);
    const finish=window.avProgress?.start('Обновляем товары…',false);
    results.setAttribute('aria-busy','true');
    try {
      const response=await fetch(url,{signal:current.signal,headers:{'X-Product-Filter':'1'}});
      if (!response.ok || response.redirected) throw Error();
      const doc=new DOMParser().parseFromString(await response.text(),'text/html');
      const next=doc.querySelector('[data-product-results]');
      if (revision!==expected || current.signal.aborted) return;
      if (!next) throw Error();
      bindings.abort();
      const heading=doc.querySelector('[data-product-heading]');
      if (heading) document.querySelector('[data-product-heading]')?.replaceWith(heading);
      results.replaceChildren(...next.childNodes);
      syncFilters();
      navigation.record(url,mode);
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
      finish?.();
      if (request===current) results.removeAttribute('aria-busy');
    }
  }
  function schedule(delay,mode='typing') {
    clearTimeout(timer);
    request?.abort();
    const expected=++revision;
    timer=setTimeout(()=>update(expected,mode),delay);
  }
  text.addEventListener('input',event=>{if (!event.isComposing) schedule(320);});
  text.addEventListener('compositionend',()=>schedule(320));
  // Ссылки по-прежнему работают без скриптов и в новой вкладке. Здесь сохраняем текущий поиск.
  document.querySelector('.a-product-statuses')?.addEventListener('click',event=>{
    const link=event.target.closest('[data-product-status]');
    if (!link || event.defaultPrevented || event.button || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
    event.preventDefault();
    const state=link.dataset.productStatus;
    form.elements.st.value=state;
    if (!state) {
      toggleCategorySearch(false);
      text.value='';
      for (const select of form.querySelectorAll('select')) select.value='';
    }
    schedule(0,'push');
  });
  form.addEventListener('change',event=>{if (event.target.matches('select')) schedule(0,'push');});
  form.addEventListener('submit',event=>{event.preventDefault();schedule(0,'push');});
  window.addEventListener('popstate',()=>{
    if (!navigation.changed() && !results.hasAttribute('aria-busy')) return;
    const params=new URL(location.href).searchParams;
    toggleCategorySearch(false);
    for (const field of form.elements) if (field.name) field.value=params.get(field.name)??'';
    schedule(0,'pop');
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

// Быстрый отбор в проверке каталога. Без JS работают те же GET-ссылки и форма.
(() => {
  const tab = document.querySelector('.av-tabs [aria-current]');
  if (tab && document.querySelector('.av-codes') && innerWidth <= 760) tab.parentElement.scrollLeft = tab.offsetLeft - tab.parentElement.offsetLeft - 16;
  const root = document.querySelector('[data-avito-audit]');
  if (!root || !window.fetch || !window.AbortController) return;
  const form = root.querySelector('[data-avito-audit-filters]');
  const results = root.querySelector('[data-avito-audit-results]');
  const choices = root.querySelector('[data-audit-choices]');
  const feedback = root.querySelector('[data-avito-audit-feedback]');
  const disclosure = root.querySelector('[data-audit-disclosure]');
  const collapse = root.querySelector('[data-audit-collapse]');
  const narrow = matchMedia('(max-width: 760px)');
  const size = () => {
    disclosure.open = !narrow.matches;
    collapse.hidden = !narrow.matches;
    if (tab && narrow.matches) tab.parentElement.scrollLeft = tab.offsetLeft - tab.parentElement.offsetLeft - 16;
  };
  size();
  narrow.addEventListener?.('change', size);
  const hideFilters = () => {
    disclosure.open = false;
    results.querySelector('[data-audit-total]').focus({ preventScroll: true });
    root.scrollIntoView({ block: 'start' });
  };
  collapse.addEventListener('click', hideFilters);
  const navigation = adminFilterHistory(form.elements.q);
  let request;

  async function update(url, push, link = null) {
    request?.abort();
    const current = new AbortController();
    request = current;
    results.setAttribute('aria-busy', 'true');
    feedback.className = 'a-sr-m';
    feedback.textContent = 'Обновляем проверку…';
    const finish = window.avProgress?.start('Обновляем проверку…', false);
    const pendingSearch = form.elements.q.value;
    try {
      const response = await fetch(url, { signal: current.signal, credentials: 'same-origin', headers: { 'X-Avito-Filter': '1' } });
      if (request !== current) return;
      if (response.redirected) { location.assign(response.url); return; }
      if (!response.ok) throw new Error();
      const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
      const next = doc.querySelector('[data-avito-audit-results]');
      const controls = doc.querySelector('[data-audit-choices]');
      const fields = doc.querySelector('[data-avito-audit-filters]');
      if (!next || !controls || !fields) throw new Error();
      if (request !== current || current.signal.aborted) return;
      const active = document.activeElement;
      const focusChoice = choices.contains(active);
      const focusResults = results.contains(active);
      choices.replaceChildren(...controls.childNodes);
      results.replaceChildren(...next.childNodes);
      // При переносе option браузер может менять выбор в исходном select.
      const filterValue = fields.elements.filter.value;
      form.elements.filter.replaceChildren(...fields.elements.filter.childNodes);
      form.elements.filter.value = filterValue;
      for (const name of ['reason', 'cat', 'q']) {
        if (name === 'q' && form.elements.q.value !== pendingSearch) continue;
        form.elements[name].value = fields.elements[name].value;
      }
      navigation.record(url, push ? 'push' : 'pop');
      const summary = results.querySelector('[data-audit-total]');
      if (focusChoice) {
        const same = [...choices.querySelectorAll('[data-avito-audit-link]')].find(el =>
          (active.dataset.reason && el.dataset.reason === active.dataset.reason)
          || (active.dataset.auditFilter && el.dataset.auditFilter === active.dataset.auditFilter));
        (same || summary).focus({ preventScroll: true });
      } else if (focusResults) summary.focus({ preventScroll: true });
      if (link?.hasAttribute('data-audit-page') || link?.hasAttribute('data-audit-clear')) {
        (link.hasAttribute('data-audit-page') ? summary : root).scrollIntoView({ block: 'start' });
      }
      feedback.textContent = summary.textContent;
      collapse.textContent = 'Показать результаты · ' + summary.textContent;
      if (narrow.matches && push && !link) hideFilters();
    } catch (error) {
      if (!current.signal.aborted) {
        feedback.className = 'a-flash a-flash-err';
        feedback.textContent = 'Проверка не обновилась. Нажмите «Показать», чтобы повторить.';
      }
    } finally {
      finish?.();
      if (request === current) results.removeAttribute('aria-busy');
    }
  }
  form.addEventListener('submit', event => {
    event.preventDefault();
    const url = new URL(form.action);
    url.search = new URLSearchParams(new FormData(form)).toString();
    update(url, true);
  });
  root.addEventListener('click', event => {
    const link = event.target.closest('[data-avito-audit-link]');
    if (!link || event.button || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
    event.preventDefault();
    const url = new URL(link.href);
    if (choices.contains(link)) {
      for (const key of ['q','cat','filter']) {
        if (key === 'filter' && link.hasAttribute('data-audit-filter')) continue;
        const value = form.elements[key].value;
        if (value && value !== 'all' && !(key === 'cat' && value === '0')) url.searchParams.set(key, value);
        else url.searchParams.delete(key);
      }
    }
    update(url, true, link);
  });
  window.addEventListener('popstate', () => {
    if (navigation.changed() || results.hasAttribute('aria-busy')) update(new URL(location.href), false);
  });
})();

// Ввод нового пароля. Сгенерированный пароль существует только в полях этой формы.
document.querySelectorAll('[data-password-pair]').forEach(pair => {
  const password = pair.querySelector('[name=password]');
  const repeat = pair.querySelector('[name=password2]');
  const show = pair.querySelector('[data-password-show]');
  const generate = pair.querySelector('[data-password-generate]');
  const visible = on => {
    password.type = on ? 'text' : 'password';
    show.textContent = on ? 'Скрыть пароль' : 'Показать пароль';
  };
  const validate = () => {
    repeat.setCustomValidity(repeat.value && password.value !== repeat.value ? 'Пароли не совпадают.' : '');
    if (window.TextEncoder) {
      password.setCustomValidity(new TextEncoder().encode(password.value).length > 72 ? 'Пароль длиннее 72 байт. Сократите его.' : '');
    }
  };
  pair.addEventListener('input', validate);
  show.hidden = false;
  show.addEventListener('click', () => visible(password.type === 'password'));
  if (generate && window.crypto?.getRandomValues) {
    generate.hidden = false;
    generate.addEventListener('click', () => {
      if ((password.value || repeat.value) && !confirm('Заменить введённый пароль сгенерированным?')) return;
      const bytes = crypto.getRandomValues(new Uint8Array(18));
      password.value = repeat.value = btoa(String.fromCharCode(...bytes));
      password.dispatchEvent(new Event('input', { bubbles: true }));
      visible(true);
      password.focus();
      password.select();
    });
  }
});

// Уточняем границы массового действия до отправки формы кодов.
(() => {
  const form = document.querySelector('[data-code-form]');
  const actions = form?.querySelector('#code-actions');
  if (!actions) return;
  const count = actions.querySelector('[data-code-count]');
  const apply = actions.querySelector('[value=set]');
  const clear = actions.querySelector('[value=clear]');
  const all = actions.querySelector('[name=all_filtered]');
  const jump = form.querySelector('[data-show-code-actions]');
  const update = () => {
    const checked = form.querySelectorAll('input[name="ids[]"]:checked').length;
    const total = all?.checked ? Number(all.dataset.total) : checked;
    count.textContent = 'Выбрано ' + total;
    apply.disabled = !total;
    apply.textContent = all?.checked ? 'Применить ко всем по фильтру · ' + total : 'Применить пару';
    clear.disabled = !checked || !!all?.checked;
    jump.hidden = !checked;
    jump.textContent = 'К выбранным товарам · ' + checked;
  };
  jump.addEventListener('click', () => {
    actions.open = true;
    actions.querySelector('summary').focus({ preventScroll: true });
    actions.scrollIntoView({ block: 'start' });
  });
  form.addEventListener('invalid', () => { actions.open = true; }, true);
  form.addEventListener('change', update);
  window.addEventListener('pageshow', update);
  update();
})();

// The optional extension sends a public ID first. Text is accepted only after
// the active owner session has confirmed the binding in the selected shop.
(() => {
  const marker = document.querySelector('[data-avito-bridge]');
  if (!marker) return;
  const form = marker.querySelector('[data-import-form]');
  const auto = marker.querySelector('[data-bridge-auto]');
  const status = marker.querySelector('[data-bridge-status]');
  const idle = status.textContent;
  auto.checked = false;
  auto.addEventListener('change', () => {
    marker.dataset.auto = auto.checked ? '1' : '0';
    status.textContent = auto.checked ? 'Ожидаем открытие опубликованного объявления в этом браузере.' : idle;
  });
  if (location.hash === '#av-inbound') marker.open = true;
  window.addEventListener('message', async event => {
    const m = event.data;
    if (event.origin !== location.origin || event.source !== window ||
        !['avtom-avito-check','avtom-avito-description'].includes(m?.type) ||
        !/^[1-9]\d{0,19}$/.test(m.id) || typeof m.requestId !== 'string') return;
    const check = m.type === 'avtom-avito-check';
    const reply = (ok,message) => window.postMessage({type:'avtom-avito-result',requestId:m.requestId,ok,message},location.origin);
    if (m.manual !== true && marker.dataset.auto !== '1') return reply(false,'Автоприём выключен.');
    const data = new FormData();
    data.set('_csrf',form.elements._csrf.value);
    data.set('act',check ? 'bridge_check' : 'bridge_import');
    data.set('avito_id',m.id);
    if (!check) { data.set('url',m.url); data.set('description',m.description); }
    try {
      const res = await fetch(form.action,{method:'POST',headers:{'X-Avito':'1'},body:data,redirect:'error'});
      const result = await res.json();
      reply(result.ok === true,result.msg);
      if (check || !result.ok) return;
      status.textContent = result.msg+' ';
      const link = document.createElement('a');
      link.href = form.action.replace(/\/act$/, '/preview/'+Number(result.pid)+'#av-description');
      link.textContent = 'Открыть карточку';
      status.append(link);
    } catch { reply(false,'Не удалось подтвердить приём. Проверьте вход в админку.'); }
  });
})();

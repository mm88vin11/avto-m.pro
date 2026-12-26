(() => {
  if (window.avProgress) return;
  const initial = document.currentScript.hasAttribute('data-initial');
  const base = document.documentElement.dataset.base || '';
  const admin = document.body.classList.contains('adm');
  const route = /\/admin\/(?:shop\/(\d+)\/)?avito(?:\/|$)/;
  const listRoute = /\/admin\/(?:shop\/\d+\/)?avito\/?$/;
  const entryLabel = 'Загружаем объявления Авито';
  const number = new Intl.NumberFormat('ru-RU');
  const bar = document.createElement('aside');
  bar.className = 'av-progress';
  bar.hidden = true;
  bar.setAttribute('role', 'status');
  bar.innerHTML = '<div><strong></strong><span></span></div><progress aria-label="Выполнение операции"></progress>';
  document.body.append(bar);
  // Только полноценный переход в Авито или длительное действие получают диалог.
  // На витрине и в других разделах сохраняем компактный индикатор.
  const panel = document.createElement('dialog');
  if (admin && panel.showModal) {
    panel.className = 'av-progress-panel';
    panel.setAttribute('aria-labelledby', 'av-progress-label');
    panel.innerHTML = '<div class="av-progress-head"><h2 id="av-progress-label" aria-live="polite" tabindex="-1" autofocus></h2><b aria-hidden="true"></b></div>' +
      '<div class="av-progress-track"><progress aria-labelledby="av-progress-label"></progress><i aria-hidden="true"></i></div>' +
      '<div class="av-progress-foot"><span></span><button type="button" class="a-btn a-btn-soft" aria-label="Скрыть индикатор без отмены операции">Скрыть</button></div>';
    panel.addEventListener('cancel', event => { event.preventDefault(); stop(); });
    panel.querySelector('button').addEventListener('click', () => stop());
    document.body.append(panel);
  }
  let task;
  function stop() {
    if (!task) return;
    clearTimeout(task.reveal);
    clearTimeout(task.poll);
    clearInterval(task.ticker);
    task.controller.abort();
    task = null;
    bar.hidden = true;
    if (panel.open) panel.close();
  }
  function render(job, state) {
    const stage = typeof state?.stage === 'string' && state.stage.trim() ? state.stage.trim() : job.label;
    const done = state?.done, total = state?.total;
    const exact = Number.isSafeInteger(total) && total > 0 && Number.isSafeInteger(done) && done >= 0 && done <= total;
    if (job.title.textContent !== stage) job.title.textContent = stage;
    if (exact) {
      const percent = Math.floor(100 * done / total) + '%';
      job.meter.max = total;
      job.meter.value = done;
      // The worker checks existing ads for duplicates as well. Its loop size is
      // not the number of ads the seller selected.
      const count = job.selection ? 'Выбрано товаров — ' + number.format(job.selection)
        : number.format(done) + ' из ' + number.format(total);
      job.count.textContent = count + (job.percent ? '' : ' · ' + percent);
      if (job.percent) {
        job.percent.textContent = percent;
        panel.style.setProperty('--av-complete', String(done / total));
      }
    } else {
      job.meter.removeAttribute('value');
      job.meter.removeAttribute('max');
      if (job.percent) job.percent.textContent = '';
      job.count.textContent = job.elapsed();
    }
  }
  // При потоковой выдаче не запрашиваем те же данные вторым PHP-процессом.
  function update(state) {
    if (!task?.tracked) return;
    clearTimeout(task.poll);
    task.controller.abort();
    render(task, state);
  }
  function start(label, tracked = true, pathname = location.pathname, { immediate = false, stream = false, selection = 0 } = {}) {
    // Отложенный поиск по старому списку может запуститься уже после перехода.
    if (!tracked && !immediate && task?.immediate) return;
    stop();
    const began = stream ? performance.timeOrigin || Date.now() : Date.now();
    const target = tracked && panel.isConnected ? panel : bar;
    const job = task = {
      tracked, label, immediate, stream, selection, controller: new AbortController(),
      title: target.querySelector('h2, strong'), count: target.querySelector('span'),
      meter: target.querySelector('progress'), percent: target.querySelector('b'),
      elapsed: () => {
        const seconds = Math.floor((Date.now() - began) / 1000);
        const elapsed = seconds > 0 ? 'Прошло ' + seconds + ' с' : 'Ожидаем ответ';
        return selection ? 'Выбрано товаров — ' + number.format(selection) + ' · ' + elapsed : elapsed;
      }
    };
    // Завершение старого запроса не должно скрывать загрузку следующей страницы.
    const finish = () => { if (task === job) stop(); };
    render(job);
    function reveal() {
      if (task !== job) return;
      if (target === panel) {
        panel.toggleAttribute('data-immediate', immediate);
        panel.showModal();
      }
      else bar.hidden = false;
    }
    if (immediate) reveal();
    else job.reveal = setTimeout(reveal, 350);
    job.ticker = setInterval(() => {
      if (!job.meter.hasAttribute('value')) job.count.textContent = job.elapsed();
      if (!tracked && Date.now() - began >= 90000) stop();
    }, 1000);
    if (!tracked || stream || (immediate && listRoute.test(pathname))) return finish;
    const shop = pathname.match(route)?.[1];
    const endpoint = base + '/admin/avito/progress' + (shop ? '?shop=' + shop : '');
    const { signal } = job.controller;
    async function poll() {
      if (signal.aborted) return;
      if (!document.hidden) {
        try {
          const response = await fetch(endpoint, { cache:'no-store', signal, redirect:'error' });
          if (!response.ok) throw new Error();
          const state = await response.json();
          if (!signal.aborted) render(job, state);
        } catch {
          if (!signal.aborted) render(job);
        }
      }
      if (!signal.aborted) job.poll = setTimeout(poll, 1500);
    }
    job.poll = setTimeout(poll, 850);
    return finish;
  }
  window.avProgress = { start, stop, update };
  // При полном переходе назад или вперёд браузер может заново запросить страницу.
  // При восстановлении готового документа из bfcache скрипт повторно не выполняется.
  if (initial && document.readyState === 'loading') {
    const finish = start(entryLabel, true, location.pathname, { immediate:true, stream:true });
    document.addEventListener('DOMContentLoaded', () => {
      finish();
      // PHP or the connection can stop after the first chunk. In that case
      // DOMContentLoaded still fires, but an empty list is not a valid result.
      if (document.querySelector('[data-avito-loaded]')) return;
      const warning = document.createElement('div');
      warning.className = 'a-card';
      warning.setAttribute('role', 'alert');
      const title = document.createElement('h2');
      title.textContent = 'Загрузка объявлений прервалась';
      const retry = document.createElement('a');
      retry.href = location.origin + location.pathname + location.search;
      retry.className = 'a-btn a-btn-primary';
      retry.textContent = 'Загрузить заново';
      warning.append(title, retry);
      const main = document.querySelector('main');
      // Do not expose a partially parsed selection or submission form.
      if (main) main.replaceChildren(warning);
      else document.body.prepend(warning);
    }, { once:true });
  }
  function navigate(event, url, posting) {
    if (url.origin !== location.origin || url.searchParams.has('download') || url.searchParams.has('export') ||
        /\.(?:pdf|xlsx?|csv|zip|xml|json|jpe?g|webp|png)$/i.test(url.pathname) ||
        /\/(?:source-data|download|export|backup-download|feed|progress)(?:\/|$)/.test(url.pathname)) return;
    const tracked = admin && route.test(url.pathname);
    const products = admin && url.pathname === base + '/admin/products';
    let label = tracked ? (posting ? 'Выполняем действие в Авито' : listRoute.test(url.pathname) ? entryLabel : 'Открываем раздел Авито')
      : (posting ? 'Обрабатываем изменения…' : products ? 'Загружаем товары…' : 'Идёт загрузка…');
    let selection = 0;
    if (tracked && posting) {
      const button = event.submitter;
      const count = button?.name === 'publish_selected' ? '[data-avito-count]'
        : button?.hasAttribute('data-send-selection') ? '[data-selection-only] [data-feed-total]' : null;
      if (count) selection = Number(document.querySelector(count)?.textContent.replace(/\s/g, '')) || 0;
      if (button?.name === 'publish_selected') label = 'Проверяем выбранные товары';
      if (button?.name === 'commit' && ['verify_selection', 'send_verified'].includes(button.value)) {
        selection = Number(button.dataset.avCount) || 0;
        label = button.value === 'verify_selection' ? 'Сверяем выбор с Авито' : 'Передаём изменения в Авито';
      }
    }
    const finish = start(label, tracked, url.pathname, { immediate:(tracked || products) && !posting, selection });
    // Обработчик, зарегистрированный позже, также может перехватить событие.
    setTimeout(() => { if (event.defaultPrevented) finish?.(); }, 0);
  }
  window.addEventListener('click', event => {
    const a = event.target.closest?.('a[href]');
    if (!a || event.defaultPrevented || event.button || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey ||
        (a.target && a.target !== '_self') || a.hasAttribute('download') || !a.href || a.origin !== location.origin ||
        (a.pathname === location.pathname && a.search === location.search && a.getAttribute('href').includes('#'))) return;
    navigate(event, new URL(a.href), false);
  });
  window.addEventListener('submit', event => {
    const form = event.target, submitter = event.submitter;
    const target = submitter?.formTarget || form.target;
    const method = submitter?.getAttribute('formmethod') || form.method;
    if (event.defaultPrevented || (target && target !== '_self') || method === 'dialog' ||
        ['download','export'].includes(submitter?.name) || form.querySelector('input[name="download"],input[name="export"]')) return;
    const action = submitter?.getAttribute('formaction') || form.getAttribute('action') || location.href;
    navigate(event, new URL(action, location.href), method === 'post');
  });
  window.addEventListener('keydown', event => { if (event.key === 'Escape' && !panel.open) stop(); });
  window.addEventListener('pageshow', event => { if (event.persisted) stop(); });
  window.addEventListener('pagehide', stop);
  window.addEventListener('popstate', () => { if (!task?.stream) stop(); });
})();

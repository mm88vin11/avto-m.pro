(() => {
  'use strict';
  const read = () => {
    try {
      const rows = JSON.parse(localStorage.getItem('avtom-cart') || '[]');
      const ids = new Set();
      return Array.isArray(rows) ? rows.filter(Boolean).map(r => ({
        id: Number(r.id || r), qty: Math.min(99, Math.max(1, Math.floor(Number(r.qty) || 1)))
      })).filter(r => Number.isSafeInteger(r.id) && r.id > 0 && !ids.has(r.id) && ids.add(r.id)) : [];
    } catch { return []; }
  };
  // site.js owns the cart and the separate availability enquiry. Only select rows for checkout here.
  const checkout = document.querySelector('[data-checkout]');
  if (checkout) {
    const base = checkout.getAttribute('href');
    const offers = JSON.parse(checkout.dataset.checkout);
    const list = document.querySelector('[data-cart-items]');
    const summary = document.querySelector('[data-cart-selected]');
    const excluded = new Set();
    try { JSON.parse(sessionStorage.getItem('avtom-skip') || '[]').forEach(id => excluded.add(id)); } catch {}
    function updateSelection() {
      const ids = [];
      let total = 0, units = 0;
      list.querySelectorAll('[data-ci]:not([data-unavailable])').forEach(row => {
        const id = row.dataset.ci;
        const offer = offers[id];
        const qty = Number(row.querySelector('output').textContent);
        const body = row.querySelector('.ci-body');
        let check = body.querySelector('[data-to-order]');
        if (!check) {
          const label = document.createElement('label');
          label.className = 'cm cm-check';
          check = document.createElement('input');
          check.type = 'checkbox';
          check.dataset.toOrder = id;
          check.setAttribute('aria-label', 'В заказ · ' + body.querySelector('.ci-name').textContent);
          label.append(check, document.createElement('span'));
          body.append(label);
        }
        check.disabled = !offer || qty > offer[0];
        check.hidden = !offer;
        check.checked = !check.disabled && !excluded.has(id);
        check.nextElementSibling.textContent = !offer ? 'Доступно по запросу' : check.disabled
          ? 'Для заказа уменьшите количество до ' + offer[0] : 'Включить в заказ';
        if (check.checked) {
          ids.push(id);
          total += offer[1] * qty;
          units += qty;
        }
      });
      summary.textContent = ids.length ? 'Выбрано ' + units + ' шт. на ' + (total / 100).toLocaleString('ru-RU') + ' ₽' :
        'Выберите доступные товары или отправьте запрос на уточнение наличия.';
      checkout.hidden = !ids.length;
      if (ids.length) checkout.href = base + '?items=' + ids.join(',');
      else checkout.removeAttribute('href');
    }
    list.addEventListener('change', event => {
      const check = event.target;
      if (!check.matches('[data-to-order]')) return;
      if (check.checked) excluded.delete(check.dataset.toOrder);
      else excluded.add(check.dataset.toOrder);
      try { sessionStorage.setItem('avtom-skip', JSON.stringify([...excluded])); } catch {}
      updateSelection();
    });
    new MutationObserver(changes => {
      if (changes.some(v => v.target === list || v.target.nodeName === 'OUTPUT' || v.attributeName === 'data-ci')) updateSelection();
    }).observe(list, {childList: true, subtree: true, attributeFilter: ['data-ci']});
    addEventListener('pageshow', updateSelection);
    updateSelection();
  }
  const selected = document.querySelector('input[data-selection]');
  if (selected) {
    const ids = selected.dataset.selection.split(',').filter(Boolean).map(Number);
    const refresh = () => {
      const rows = read().filter(r => !ids.length || ids.includes(r.id));
      selected.value = JSON.stringify(rows);
      const count = rows.reduce((sum, row) => sum + row.qty, 0);
      document.querySelector('[data-selected-summary]').textContent = rows.length && (!ids.length || rows.length === ids.length)
        ? 'В заказе ' + count + ' шт. · позиций ' + rows.length : 'Проверьте состав корзины';
    };
    addEventListener('pageshow', refresh);
    addEventListener('storage', refresh);
    refresh();
  }
  const refreshOffers = document.querySelector('[data-lookup-refresh]');
  if (refreshOffers) {
    let polls = 0;
    const poll = async () => {
      if (document.hidden || ++polls > 8) return;
      try {
        const response = await fetch(refreshOffers.href, {headers: {'X-Supplier-Status': '1'}, cache: 'no-store'});
        if (!response.ok) return;
        const result = await response.json();
        if (result.pending === false) {
          refreshOffers.textContent = 'Показать результат';
          if (!document.querySelector('input:focus,textarea:focus,dialog[open]')) location.reload();
          return;
        }
      } catch { return; }
      setTimeout(poll, 10000);
    };
    setTimeout(poll, 8000);
  }
  const saved = document.querySelector('[data-ordered]');
  if (saved) {
    const ordered = JSON.parse(saved.dataset.ordered);
    const remaining = read().filter(r => !ordered.some(v => +v.id === r.id && +v.qty === r.qty));
    try { localStorage.setItem('avtom-cart', JSON.stringify(remaining)); } catch {}
  }
  document.querySelectorAll('.cm form').forEach(form => {
    const delivery = form.elements.delivery;
    const address = form.elements.address;
    if (delivery?.dataset?.points && address) {
      const toggle = () => {
        const fixed = JSON.parse(delivery.dataset.points || '["pickup"]').includes(delivery.value);
        address.closest('label').hidden = fixed;
        address.required = !fixed;
        address.disabled = fixed;
        const postcode = form.elements.shipping_postcode;
        if (postcode) {
          const needed = JSON.parse(delivery.dataset.postcodes || '[]').includes(delivery.value);
          postcode.closest('label').hidden = !needed;
          postcode.disabled = !needed;
          postcode.required = needed;
        }
        const search = form.querySelector('[data-search-points]');
        if (search) {
          const enabled = JSON.parse(search.dataset.searchPoints).includes(delivery.value);
          const check = enabled && JSON.parse(search.dataset.checkOzon).includes(delivery.value);
          search.hidden = !enabled;
          search.querySelectorAll('input,select,button').forEach(el => { el.disabled = !enabled; });
          const ozon = form.elements.ozon_check;
          if (ozon) {
            ozon.closest('label').hidden = !check;
            ozon.required = check;
            ozon.disabled = !check;
          }
          const result = search.querySelector('[data-points-for]');
          if (result) {
            const choice = form.elements.point_choice;
            const visible = enabled && result.dataset.pointsFor === delivery.value;
            result.hidden = !visible;
            choice.required = visible;
            choice.disabled = !visible;
            const display = () => {
              result.querySelector('[data-selected-point]').textContent = choice.value ? choice.selectedOptions[0].textContent : '';
            };
            choice.onchange = display;
            display();
          }
        }
        const pickup = form.querySelector('[data-pickup]');
        if (pickup) pickup.hidden = delivery.value !== 'pickup';
        const method = form.elements.namedItem('method');
        const cash = method?.querySelector('option[value="offline"]');
        if (cash) {
          cash.disabled = delivery.value !== 'pickup';
          if (cash.disabled && cash.selected) method.selectedIndex = 1;
        }
      };
      delivery.addEventListener('change', toggle);
      toggle();
    }
    form.addEventListener('submit', e => {
      // admin.js confirms all admin clicks, including submitters outside their forms.
      if (e.defaultPrevented) return;
      if (form.closest('.cm-public') && e.submitter?.dataset.confirm && !confirm(e.submitter.dataset.confirm)) { e.preventDefault(); return; }
      if (form.dataset.sending === '1') { e.preventDefault(); return; }
      if (form.getAttribute('method') === 'post' && form.target !== '_blank') {
        form.dataset.sending = '1';
        form.setAttribute('aria-busy','true');
      }
    });
  });
  addEventListener('pageshow', () => document.querySelectorAll('form[data-sending]').forEach(f => {
    delete f.dataset.sending;
    f.removeAttribute('aria-busy');
  }));
  document.querySelectorAll('[data-template]').forEach(select => select.addEventListener('change', () => {
    const field = select.form.elements.answer;
    if (select.value && (!field.value || confirm('Заменить набранный текст шаблоном?'))) {
      field.value = select.value;
      field.focus();
    }
  }));
  document.querySelectorAll('[data-print]').forEach(btn => btn.addEventListener('click', () => window.print()));
  document.querySelectorAll('.cm [data-copy=""]').forEach(btn => btn.addEventListener('click', async event => {
    const field = btn.closest('section')?.querySelector('textarea');
    if (!field) return;
    event.stopPropagation();
    try { await navigator.clipboard.writeText(field.value); btn.textContent='Скопировано'; }
    catch { field.select(); }
  }));
})();

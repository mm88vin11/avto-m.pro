(() => {
  'use strict';
  const read = () => {
    try {
      const rows = JSON.parse(localStorage.getItem('avtom-cart') || '[]');
      return Array.isArray(rows) ? rows.map(r => ({id: Number(r.id || r), qty: Number(r.qty || 1)})) : [];
    } catch { return []; }
  };
  const saved = document.querySelector('[data-ordered]');
  if (saved) {
    const ordered = JSON.parse(saved.dataset.ordered);
    const remaining = read().filter(r => !ordered.some(v => +v.id === r.id && +v.qty === r.qty));
    try { localStorage.setItem('avtom-cart', JSON.stringify(remaining)); } catch {}
  }
  document.querySelectorAll('.cm form').forEach(form => {
    const delivery = form.elements.delivery;
    const address = form.elements.address;
    if (delivery && address) {
      const toggle = () => {
        const fixed = JSON.parse(delivery.dataset.points || '["pickup"]').includes(delivery.value);
        address.closest('label').hidden = fixed;
        address.required = !fixed;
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
      if (e.submitter?.dataset.confirm && !confirm(e.submitter.dataset.confirm)) { e.preventDefault(); return; }
      if (form.elements.cart && !form.elements.cart.value) form.elements.cart.value = JSON.stringify(read());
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
  document.querySelectorAll('[data-copy]').forEach(btn => btn.addEventListener('click', async () => {
    const field = btn.closest('section').querySelector('textarea');
    try { await navigator.clipboard.writeText(field.value); btn.textContent='Скопировано'; }
    catch { field.select(); }
  }));
})();

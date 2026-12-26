(() => {
  'use strict';
  const form = document.querySelector('#wh-selection');
  if (!form) return;
  const toggle = form.querySelector('[data-wh-toggle]');
  const page = toggle.querySelector('input');
  const all = form.querySelector('[name="all"]');
  const label = form.querySelector('[data-wh-count]');
  const rows = Array.from(document.querySelectorAll('.wh-pick input[form="wh-selection"]'));
  toggle.hidden = false;
  function refresh() {
    const n = rows.filter(r => r.checked).length;
    page.checked = n === rows.length;
    page.indeterminate = n > 0 && n < rows.length;
    label.textContent = 'Выбрано · ' + (all.checked ? label.dataset.whCount : n);
  }
  page.addEventListener('change', () => {
    all.checked = false;
    rows.forEach(r => { r.checked = page.checked; });
    refresh();
  });
  all.addEventListener('change', () => {
    rows.forEach(r => { r.checked = all.checked; });
    refresh();
  });
  rows.forEach(row => row.addEventListener('change', () => {
    all.checked = false;
    refresh();
  }));
  window.addEventListener('pageshow', refresh);
  refresh();
})();

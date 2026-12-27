(() => {
  'use strict';
  const field = document.getElementById('cm-access-token');
  if (!field) return;
  const fragment = location.hash.slice(1);
  if (/^[a-f0-9]{64}$/.test(fragment)) field.value = fragment;
  if (location.hash || location.search) history.replaceState(null, '', location.pathname);
  if (field.value) {
    field.type = 'hidden';
    field.closest('[data-access-field]').replaceWith(field);
  }
})();

(() => {
  'use strict';
  document.querySelectorAll('.cn-form').forEach(form => {
    const notice = form.querySelector('.cn-confirm');
    if (!notice) return;
    const fields = form.elements;
    const needsConfirmation = () => {
      switch (fields.task.value) {
        case 'conn_general':
          return ['network', 'mail', 'storefront'].some(k => fields[k]?.checked && !fields[k].defaultChecked) ||
            (Number(fields.hold_minutes.value) > 0 && fields.hold_minutes.value !== fields.hold_minutes.defaultValue);
        case 'conn_channel':
          return Boolean(form.querySelector('.cn-options input:checked'));
        case 'conn_category':
          return true;
        default:
          return fields.enabled.checked;
      }
    };
    const update = () => {
      const required = needsConfirmation();
      notice.hidden = !required;
      fields.confirm.required = required;
      if (!required) fields.confirm.checked = false;
    };
    form.addEventListener('input', update);
    window.addEventListener('pageshow', update);
    update();
  });
  document.querySelectorAll('.cn-form input[list="cn-time"]').forEach(input => {
    const hint = document.createElement('small');
    input.after(hint);
    const refresh = () => {
      const seconds = Number(input.value);
      const [factor, unit] = seconds % 86400 === 0 ? [86400, 'дн.'] : seconds % 3600 === 0 ? [3600, 'ч'] : [60, 'мин'];
      hint.textContent = seconds ? (seconds / factor).toLocaleString('ru-RU', {maximumFractionDigits: 1}) + ' ' + unit : '';
    };
    input.addEventListener('input', refresh);
    refresh();
  });
})();

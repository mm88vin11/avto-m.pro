(() => {
  const fmt = (n) => (n / 100).toLocaleString('ru-RU', {maximumFractionDigits:2}) + ' ₽';
  function cents(s) {
    const str = String(s).trim().replace(',', '.');
    if (!/^\d+(?:\.\d{1,2})?$/.test(str)) return NaN;
    const n = Math.round(Number(str) * 100);
    return n <= 1e9 ? n : NaN;
  }
  document.querySelectorAll('[data-expand]').forEach(a => a.addEventListener('click', () => {
    const d = document.getElementById(a.dataset.expand);
    if (d) d.open = true;
  }));
  const menu=document.querySelector('.biz-nav');
  if(menu){
    const toggle=document.createElement('button');
    toggle.type='button';
    toggle.className='cm-button biz-open';
    toggle.setAttribute('aria-expanded','false');
    toggle.setAttribute('aria-controls',menu.id);
    toggle.textContent='Разделы продаж';
    menu.before(toggle);
    const setOpen=open=>toggle.setAttribute('aria-expanded',String(open));
    toggle.onclick=()=>setOpen(toggle.getAttribute('aria-expanded')!=='true');
    menu.addEventListener('keydown',ev=>{
      if(ev.key==='Escape'&&toggle.offsetWidth){setOpen(false);toggle.focus();}
    });
  }
  const all = document.querySelector('[data-price-all]');
  if (all) {
    const list = [...document.querySelectorAll('[data-price-row]')];
    const full = all.form.elements.entire;
    const label = all.form.querySelector('[data-preview]');
    const tariff = all.form.querySelector('[data-rate-review]');
    function update() {
      const n = list.filter(el => el.checked).length;
      all.indeterminate = !!n && n < list.length;
      all.checked = !!n && n === list.length;
      if(tariff) tariff.textContent='Проверить выбор'+(full.checked?' по фильтру':n?' · '+n:'');
      if (label) label.textContent = 'Проверить новые цены' + (full.checked ? ' по фильтру' : n ? ' · ' + n : '');
    }
    all.onchange = () => {list.forEach(el => el.checked = all.checked);if (full) full.checked=false;update();};
    list.forEach(el => el.onchange = () => {if (full) full.checked=false;update();});
    if (full) full.onchange = () => {list.forEach(el => el.checked = full.checked);update();};
    update();
  }
  const verify = document.querySelector('.biz-verify');
  if (verify) verify.addEventListener('input', () => {
    const out=verify.querySelector('output');
    const result = [...verify.querySelectorAll('[inputmode=decimal]')].reduce((n,i) => n-cents(i.value), Number(out.dataset.sales));
    out.textContent = Number.isFinite(result) ? fmt(result) : '—';
    out.classList.toggle('cm-negative', result<0);
  });
  const form = document.querySelector('.biz-calc');
  if (!form) return;
  const val = name => cents(form.elements[name].value);
  const sum = a => a.reduce((n,k) => n + val(k), 0);
  const ceil = Math.ceil;
  const charge = (n, bp) => ceil(n*bp/10000);
  const help = form.querySelector('[data-calc-help]');
  function show(data, note) {
    form.querySelectorAll('[data-sum]').forEach(el => {
      const k=el.dataset.sum, n=data[k];
      el.textContent = n==null || !Number.isFinite(n) ? '—' :
        ['margin','roi'].includes(k) ? n.toLocaleString('ru-RU',{maximumFractionDigits:2})+'%' : fmt(n);
      el.classList.toggle('cm-negative',n<0);
    });
    help.textContent=note;
  }
  function recalc() {
    const cost=val('cost'), rate=sum(['commission','acquiring','tax','ads','other']);
    const target=val('target'), ret=val('return_rate'), step=Number(form.elements.step.value);
    const reserve=ceil(ret*val('reverse')/(10000-ret));
    const fixed=sum(['logistics','packing','storage','surcharge'])+reserve;
    const markupPrice=cost+charge(cost,val('markup'));
    if (!cost) return show({},'Введите закупочную цену.');
    if (rate+target>=10000 || ret>=10000) return show({},'Доля возвратов и сумма процентных расходов с маржой должны быть меньше 100%.');
    if (!Number.isFinite(rate+target+fixed+markupPrice) || val('markup')>1000000) return show({},'Используйте положительные суммы с точностью до копейки.');
    const floor = need => {
      let n=ceil((cost+fixed)*10000/(10000-rate-need));
      if (n>1e9) return n;
      while(n-cost-fixed-charge(n,rate)<charge(n,need)) n++;
      return n;
    };
    const prices=[...form.querySelectorAll('[data-quote]:checked')].map(e=>Number(e.dataset.quote)).filter(Boolean).sort((a,b)=>a-b);
    const i=prices.length>>1;
    const median=prices.length ? ceil((prices[i]+prices[(prices.length-1)>>1])/2) : null;
    const minPrice=floor(target), breakEven=floor(0);
    let recommended=ceil(Math.max(minPrice,markupPrice,median||0)/step)*step;
    while(recommended<=1e9 && recommended-cost-fixed-charge(recommended,rate)<charge(recommended,target)) recommended+=step;
    if (recommended>1e9) return show({},'При заданных расходах цена выше лимита 10 млн ₽.');
    const inp=form.elements.price;
    const price=(inp.value===''?Number(inp.dataset.current):val('price'));
    if (Number.isNaN(price)) return show({},'Проверьте пробную цену.');
    const p=price||recommended;
    let safeFloor=minPrice;
    if(rate && target){
      const guaranteed=ceil((cost+fixed+1)*10000/(10000-rate-target));
      for(let test=Math.min(p,guaranteed)-1;test>minPrice;test--){
        if(test-cost-fixed-charge(test,rate)<charge(test,target)){safeFloor=test+1;break;}
      }
    }
    const expenses=fixed+charge(p,rate), profit=p-cost-expenses, discount=profit>=charge(p,target)?Math.max(0,p-safeFloor):0;
    const quoted = form.querySelector('[data-tariff-basis]');
    const automatic = !form.elements.manual_rates?.checked;
    const fixedQuote = quoted && automatic;
    const stale = automatic && help.hasAttribute('data-expired');
    const provider = form.elements.channel?.value.startsWith('ozon.') ? 'Ozon' : 'Маркета';
    show({price:p,cost,expenses,reserve,profit,margin:100*profit/p,roi:100*profit/cost,median,recommended,markupPrice,minPrice,breakEven,discount:fixedQuote||stale?null:discount},
      fixedQuote && +quoted.dataset.tariffBasis!==p ? 'Изменилась цена. Запросите тариф '+provider+' ещё раз. Пока расчёт предварительный.' :
      stale ? 'Перед скидкой обновите данные. Пока расчёт предварительный.' :
      fixedQuote ? (profit<charge(p,target)?'Цена ниже цели. ':'')+'Перед скидкой проверьте тариф '+provider+' для новой цены.' :
      profit<charge(p,target) ? 'Цена ниже целевой маржи. Проверьте рекомендацию и округление.' :
      'Целевая маржа достигнута. Скидка до '+fmt(discount)+' сохранит её.');
  }
  form.addEventListener('input',recalc);
  recalc();
})();

(() => {
  const form=document.querySelector('.cm-placement');
  if (!form) return;
  const placement=form.closest('#placement');
  const warning=placement.querySelector('[data-placement-warning]');
  const destination=warning || placement.querySelector('[data-results] [role="status"]') || document.querySelector('#listing-preview');
  if (destination) {
    const show=()=>{
      destination.focus({preventScroll:true});
      destination.scrollIntoView({block:warning?'center':'start',behavior:'instant'});
    };
    if (document.readyState==='complete')show();
    else window.addEventListener('load',show,{once:true});
  }
  form.querySelectorAll('.cm-param-filter').forEach(label=>{
    const input=label.querySelector('input'),group=label.nextElementSibling;
    const fields=[...group.children].map(node=>[node,node.querySelector('.cm-field span').textContent.toLocaleLowerCase('ru')]);
    label.hidden=false;
    const apply=()=>{
      const terms=input.value.trim().toLocaleLowerCase('ru').split(/\s+/);
      let count=0;
      for (const [node,text] of fields){
        node.hidden=!terms.every(term=>text.includes(term));
        if (!node.hidden)count++;
      }
      label.querySelector('[role=status]').textContent=input.value ? 'Найдено '+count+' из '+fields.length : '';
    };
    input.addEventListener('input',apply);
    input.addEventListener('keydown',event=>{
      if(event.key==='Enter'){event.preventDefault();group.querySelector('.cm-param:not([hidden]) :is(input,select,textarea)')?.focus();}
    });
    apply();
  });
  form.addEventListener('invalid',event=>{
    const node=event.target.closest('.cm-param');
    if (!node)return;
    const group=node.parentNode;
    const search=group.previousElementSibling?.querySelector('input[type=search]');
    if (node.hidden&&search){
      search.value='';
      search.dispatchEvent(new Event('input'));
    }
    const details=group.closest('details');
    if(details)details.open=true;
  },true);
  form.addEventListener('click',event=>{
    const button=event.target.closest('[data-add-param]');
    if(!button)return;
    const field=button.closest('.cm-param').querySelector('input,textarea');
    const value=button.dataset.addParam;
    if(field.tagName==='TEXTAREA'){
      const lines=field.value.split(/\r?\n/).map(t=>t.trim()).filter(Boolean);
      if(lines.length&&!/^\d+ — .+/.test(lines.at(-1)))lines.pop();
      if(!lines.includes(value))lines.push(value);
      field.value=lines.join('\n');
    }else field.value=value;
    field.dispatchEvent(new Event('input',{bubbles:true}));
    field.focus();
  });
  form.addEventListener('keydown',event=>{
    if(event.key!=='Enter'||event.target.tagName!=='INPUT'||event.isComposing)return;
    const search=event.target.closest('.cm-param')?.querySelector('[name=search_option]');
    if(search){event.preventDefault();search.click();}
  });
  const reviewed=document.getElementById('listing-preview');
  if (reviewed){
    const stale=()=>{
      const submit=reviewed.querySelector('form button');
      if(!submit)return;
      submit.disabled=true;
      submit.textContent='Вы изменили данные. Проверьте карточку ещё раз';
    };
    form.addEventListener('input',event=>{if(!event.target.closest('.cm-param-filter'))stale();});
    form.addEventListener('change',event=>{if(!event.target.closest('.cm-param-filter'))stale();});
  }
})();

(() => {
  const group = document.querySelector('#cm-poll-jobs');
  if (!group) return;
  const all = group.querySelector('#cm-poll-all');
  const list = Array.from(document.querySelectorAll('input[type="checkbox"][form="cm-poll-jobs"]'));
  if (!all || !list.length) return;
  const button = group.querySelector('button[type=submit]');
  const caption = button.textContent;
  const update = () => {
    const count = list.filter(c => c.checked).length;
    all.checked = count === list.length;
    all.indeterminate = count > 0 && !all.checked;
    button.disabled = !count;
    button.textContent = count ? caption + ' · ' + count : caption;
  };
  group.querySelector('[data-job-master]').hidden = false;
  all.addEventListener('change', () => {
    list.forEach(item => { item.checked = all.checked; });
    update();
  });
  list.forEach(item => item.addEventListener('change', update));
  window.addEventListener('pageshow', update);
  update();
})();

document.querySelectorAll('[data-cash-chart]').forEach(root=>{
  const range=root.querySelector('[data-cash-marker]');
  const rule=root.querySelector('[data-cash-rule]');
  if(!range || !rule) return;
  const days=JSON.parse(range.dataset.cashMarker);
  function showDay(){
    const day=days[Number(range.value)];
    if(!day) return;
    rule.setAttribute('x1',day.x);
    rule.setAttribute('x2',day.x);
    range.setAttribute('aria-valuetext',day.label);
    for(const key of ['label','in','out','min','end'])root.querySelector('[data-cash-'+key+']').textContent=day[key];
  }
  range.addEventListener('input',showDay);
  window.addEventListener('pageshow',showDay);
  showDay();
});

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
    function update() {
      const n = list.filter(el => el.checked).length;
      all.indeterminate = !!n && n < list.length;
      all.checked = !!n && n === list.length;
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
      for(let test=guaranteed-1;test>minPrice;test--){
        if(test-cost-fixed-charge(test,rate)<charge(test,target)){safeFloor=test+1;break;}
      }
    }
    const expenses=fixed+charge(p,rate), profit=p-cost-expenses, discount=profit>=charge(p,target)?Math.max(0,p-safeFloor):0;
    show({price:p,cost,expenses,reserve,profit,margin:100*profit/p,roi:100*profit/cost,median,recommended,markupPrice,minPrice,breakEven,discount},
      profit<charge(p,target) ? 'Цена ниже целевой маржи. Проверьте рекомендацию и округление.' :
      'Целевая маржа достигнута. Скидка до '+fmt(discount)+' сохранит её.');
  }
  form.addEventListener('input',recalc);
  recalc();
})();

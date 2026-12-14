(() => {
  if(window.avProgress) return;
  const initial=document.currentScript.hasAttribute('data-initial');
  const base=document.documentElement.dataset.base||'';
  const bar=document.createElement('aside');
  bar.className='av-progress';
  bar.hidden=true;
  bar.setAttribute('role','status');
  bar.innerHTML='<div><strong></strong><span></span></div><progress aria-label="Выполнение операции"></progress>';
  document.body.append(bar);
  const title=bar.querySelector('strong'), count=bar.querySelector('span'), meter=bar.querySelector('progress');
  let task, timer, ticker;
  function stop(){
    clearTimeout(timer);
    clearInterval(ticker);
    task?.abort();
    task=null;
    bar.hidden=true;
  }
  function start(label,tracked=true){
    stop();
    const current=task=new AbortController();
    const began=Date.now();
    title.textContent=label;
    count.textContent='В процессе';
    meter.removeAttribute('value');
    bar.hidden=false;
    ticker=setInterval(()=>{
      const seconds=Math.floor((Date.now()-began)/1000);
      if(!meter.hasAttribute('value')) count.textContent=(seconds>=8?'Ждём ответ · ':'')+seconds+' с';
      if(seconds>=90) stop();
    },1000);
    if(!tracked) return;
    async function poll(){
      try {
        const response=await fetch(base+'/admin/avito/progress',{cache:'no-store',signal:current.signal});
        const state=await response.json();
        if (task!==current) return;
        if (state.stage) {
          title.textContent=state.stage;
          if (state.total>0) {
            meter.max=state.total;
            meter.value=state.done;
            count.textContent=state.done+' из '+state.total+' · '+Math.floor(100*state.done/state.total)+'%';
          } else {
            meter.removeAttribute('value');
            count.textContent='В процессе';
          }
        } else if (Date.now()-began>3000) {
          title.textContent=label;
          count.textContent='Ждём ответ сервера';
          meter.removeAttribute('value');
        }
      } catch {}
      if (task===current) timer=setTimeout(poll,700);
    }
    timer=setTimeout(poll,420);
  }
  window.avProgress={start,stop};
  if (initial) {
    start('Загружаем объявления');
    document.addEventListener('DOMContentLoaded',stop,{once:true});
  }
  function navigate(url,label){
    if(url.origin!==location.origin || url.searchParams.has('download') || url.searchParams.has('export') ||
       /\.(?:pdf|xlsx?|csv|zip|xml|json|jpe?g|webp|png)$/i.test(url.pathname) ||
       /\/(?:source-data|download|export|backup-download)(?:\/|$)/.test(url.pathname)) return;
    const tracked=/\/admin\/(?:shop\/\d+\/)?avito(?:\/|$)/.test(url.pathname);
    start(label,tracked);
  }
  window.addEventListener('click',event=>{
    const a=event.target.closest?.('a[href]');
    if(!a || event.defaultPrevented || event.button || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey ||
       (a.target && a.target!=='_self') || a.hasAttribute('download') || !a.href || a.origin!==location.origin ||
       (a.pathname===location.pathname && a.search===location.search && a.getAttribute('href').includes('#'))) return;
    navigate(new URL(a.href),'Идёт загрузка…');
  });
  window.addEventListener('submit',event=>{
    const form=event.target;
    if(event.defaultPrevented || form.getAttribute('target')==='_blank' || event.submitter?.formTarget==='_blank' ||
      form.method==='dialog' || event.submitter?.name==='download')return;
    const action=event.submitter?.getAttribute('formaction')||form.getAttribute('action')||location.href;
    navigate(new URL(action,location.href),form.method==='post'?'Обрабатываем изменения…':'Идёт загрузка…');
  });
  window.addEventListener('keydown',e=>{if(e.key==='Escape') stop()});
  window.addEventListener('pageshow',stop);
  window.addEventListener('pagehide',stop);
})();

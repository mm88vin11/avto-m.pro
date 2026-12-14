(() => {
  const initial=document.currentScript.hasAttribute('data-initial');
  const base=document.documentElement.dataset.base||'';
  const bar=document.createElement('aside');
  bar.className='av-progress';
  bar.hidden=true;
  bar.setAttribute('role','status');
  bar.innerHTML='<div><strong></strong><span></span></div><progress aria-label="Выполнение операции"></progress>';
  document.body.append(bar);
  const title=bar.querySelector('strong'), count=bar.querySelector('span'), meter=bar.querySelector('progress');
  let task, timer, show;
  function stop(){
    clearTimeout(timer);
    clearTimeout(show);
    task?.abort();
    task=null;
    bar.hidden=true;
  }
  function start(label){
    stop();
    const current=task=new AbortController();
    const began=Date.now();
    title.textContent=label;
    count.textContent='В процессе';
    meter.removeAttribute('value');
    show=setTimeout(()=>{bar.hidden=false;},160);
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
            count.textContent=state.done+' из '+state.total;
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
  document.addEventListener('click',event=>{
    const a=event.target.closest('a[href]');
    if(!a || event.defaultPrevented || event.button || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey ||
       a.target || a.download || a.origin!==location.origin || a.hasAttribute('data-avito-status') ||
       a.hasAttribute('data-avito-filter-link') || a.hasAttribute('data-avito-edit') || a.hash ||
       new URL(a.href).searchParams.has('download')) return;
    if (/\/admin\/(?:shop\/\d+\/)?avito$/.test(a.pathname)) start('Загружаем объявления');
  });
  document.addEventListener('submit',event=>{
    if (event.defaultPrevented || !/\/admin\/(?:shop\/\d+\/)?avito\/act$/.test(new URL(event.target.getAttribute("action")||location.href,location.href).pathname) || event.target.target==='_blank') return;
    start(event.submitter?.name?.startsWith('publish')?'Проверяем товары перед отправкой':'Обрабатываем изменения');
  });
  window.addEventListener('pageshow',stop);
  window.addEventListener('pagehide',stop);
})();

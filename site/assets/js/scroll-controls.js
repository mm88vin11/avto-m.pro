document.querySelectorAll('.recent').forEach(function (rail) {
  var nav = document.createElement('div');
  nav.className = 'rail-controls';
  rail.before(nav);
  function button(label, glyph, direction) {
    var btn = document.createElement('button');
    btn.type = 'button';
    btn.setAttribute('aria-label', label);
    btn.textContent = glyph;
    btn.onclick = function () {
      var distance = rail.clientWidth * .8 * direction;
      rail.scrollBy({left:distance,behavior:matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth'});
    };
    nav.appendChild(btn);
    return btn;
  }
  var prev = button('Прокрутить влево', '←', -1);
  var next = button('Прокрутить вправо', '→', 1);
  var frame = 0;
  function schedule() { if (!frame) frame = requestAnimationFrame(update); }
  function update() {
    frame = 0;
    var size = rail.clientWidth;
    var limit = rail.scrollWidth - size;
    var pos = rail.scrollLeft;
    var hide = !size || limit < 2, first = pos < 1, last = pos >= limit - 1;
    if (nav.hidden !== hide) nav.hidden = hide;
    if (prev.disabled !== first) prev.disabled = first;
    if (next.disabled !== last) next.disabled = last;
    rail.classList.toggle('rail-fade', !next.disabled && !nav.hidden);
  }
  rail.addEventListener('scroll',schedule,{passive:true});
  if (window.ResizeObserver) new ResizeObserver(schedule).observe(rail);
  update();
});

/* 30.11: своя полоса прокрутки на компьютере — тонкая синяя, видна при прокрутке и наведении, ползунок тянется мышью,
   щелчок по дорожке прокручивает к этому месту. Телефоны и «меньше движения» — обычная прокрутка браузера */
(function () {
  var mq = window.matchMedia('(hover: hover) and (pointer: fine)');
  if (!mq.matches || window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
  var d = document, html = d.documentElement, bar = d.createElement('div'), th = d.createElement('i'), t = 0, raf = 0, drag = null;
  bar.className = 'sbar'; bar.setAttribute('aria-hidden', 'true'); bar.appendChild(th); d.body.appendChild(bar); html.classList.add('sb-on');
  function max() { return Math.max(0, html.scrollHeight - innerHeight); }
  function paint() {
    raf = 0;
    var m = max();
    if (!m) { bar.style.display = 'none'; return; }
    if (bar.style.display === 'none') bar.style.display = '';
    var H = bar.clientHeight;
    var h = Math.max(40, H * innerHeight / html.scrollHeight), y = (H - h) * (scrollY / m);
    if (th.style.height !== h + 'px') th.style.height = h + 'px';
    th.style.transform = 'translate3d(0,' + y.toFixed(1) + 'px,0)';
  }
  function show() {
    if (!t) bar.classList.add('on');
    clearTimeout(t);
    t = setTimeout(function () { t = 0; if (!drag) bar.classList.remove('on'); }, 1100);
  }
  addEventListener('scroll', function () { if (!raf) raf = requestAnimationFrame(paint); show(); }, { passive: true });
  addEventListener('resize', function () { if (!raf) raf = requestAnimationFrame(paint); }, { passive: true });
  if ('ResizeObserver' in window) new ResizeObserver(function () { if (!raf) raf = requestAnimationFrame(paint); }).observe(d.body);
  th.addEventListener('pointerdown', function (e) { e.preventDefault(); drag = { y: e.clientY, s: scrollY }; th.setPointerCapture(e.pointerId); bar.classList.add('drag'); });
  th.addEventListener('pointermove', function (e) { if (!drag) return; var H = bar.clientHeight - th.offsetHeight; scrollTo(0, drag.s + (e.clientY - drag.y) / Math.max(1, H) * max()); });
  function up() { drag = null; bar.classList.remove('drag'); show(); }
  th.addEventListener('pointerup', up); th.addEventListener('pointercancel', up);
  bar.addEventListener('pointerdown', function (e) { if (e.target === th) return; var r = bar.getBoundingClientRect(); scrollTo({ top: (e.clientY - r.top) / r.height * max() - innerHeight / 2, behavior: 'smooth' }); });
  paint();
})();

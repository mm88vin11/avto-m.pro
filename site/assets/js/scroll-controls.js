document.querySelectorAll('.recent,.chips-nav,.drawer-body,.suggest,.a-side').forEach(function (rail) {
  var vertical = rail.matches('.drawer-body,.suggest,.a-side');
  var nav = document.createElement('div');
  nav.className = 'rail-controls';
  var inside = rail.matches('.suggest,.a-side');
  if (inside) rail.prepend(nav);
  else rail.before(nav);
  function button(label, glyph, direction) {
    var btn = document.createElement('button');
    btn.type = 'button';
    btn.setAttribute('aria-label', label);
    btn.textContent = glyph;
    btn.onclick = function () {
      var distance = (vertical ? rail.clientHeight : rail.clientWidth) * .8 * direction;
      rail.scrollBy({top:vertical ? distance : 0,left:vertical ? 0 : distance,behavior:matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth'});
    };
    nav.appendChild(btn);
    return btn;
  }
  var prev = button(vertical ? 'Прокрутить вверх' : 'Прокрутить влево', vertical ? '↑' : '←', -1);
  var next = button(vertical ? 'Прокрутить вниз' : 'Прокрутить вправо', vertical ? '↓' : '→', 1);
  function update() {
    if (inside && nav.parentNode !== rail) rail.prepend(nav);
    var size = vertical ? rail.clientHeight : rail.clientWidth;
    var limit = (vertical ? rail.scrollHeight : rail.scrollWidth) - size;
    var pos = vertical ? rail.scrollTop : rail.scrollLeft;
    var overflow = limit - (inside && !nav.hidden ? nav.offsetHeight : 0);
    nav.hidden = !size || overflow < 2;
    prev.disabled = pos < 1;
    next.disabled = pos >= limit - 1;
    rail.classList.toggle('rail-fade', !vertical && !next.disabled && !nav.hidden);
  }
  rail.addEventListener('scroll',update,{passive:true});
  if (window.ResizeObserver) new ResizeObserver(update).observe(rail);
  if (inside) new MutationObserver(update).observe(rail,{childList:true});
  update();
});

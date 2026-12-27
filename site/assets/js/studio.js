(() => {
  'use strict';
  const studio = document.querySelector('.cm-studio');
  if (!studio) return;
  const ai = studio.querySelector('[name="ai"]');
  if (ai) {
    const extras = studio.querySelectorAll('[name="vision"], [name="ai_text"]');
    const sync = () => extras.forEach(input => {
      if (!ai.checked) input.checked = false;
      input.disabled = !ai.checked;
    });
    ai.addEventListener('change', sync);
    sync();
  }
  const grid = studio.querySelector('[data-studio-facts]');
  if (!grid) return;
  const facts = JSON.parse(grid.dataset.studioFacts);
  grid.querySelectorAll('.studio-slide').forEach(slide => {
    const fact = slide.querySelector('select[name^="fact"]');
    const title = slide.querySelector('input[name^="heading"]');
    const text = slide.querySelector('textarea[name^="point"]');
    fact.addEventListener('change', () => {
      if (fact.value === '') return;
      const item = facts[Number(fact.value)];
      if (item) {
        title.value = item.title;
        text.value = item.value;
      }
    });
    [title,text].forEach(field => field.addEventListener('input', () => { fact.value = ''; }));
    const position = slide.querySelector('select[name^="pos"]');
    position.addEventListener('change', () => {
      const others = Array.from(grid.querySelectorAll('select[name^="pos"]'))
        .filter(other => other !== position)
        .sort((a,b) => Number(a.value)-Number(b.value));
      others.splice(Number(position.value)-1,0,position);
      others.forEach((other,index) => { other.value = String(index+1); });
    });
  });
})();

(() => {
  const pack = document.querySelector('.pack-picker');
  if (pack) {
    const status = pack.querySelector('[data-pack-count]');
    const count = () => {
      status.textContent = 'Выбрано слайдов · ' + pack.querySelectorAll('.pack-choice input:checked').length;
    };
    pack.addEventListener('change', count);
    count();
  }
  const source = document.querySelector('.cm-media-options [name="slides_version"]');
  if (!source) return;
  const groups = document.querySelectorAll('[data-pack-picks]');
  const selectGroup = () => groups.forEach(group => {
    group.hidden = group.dataset.packPicks !== source.value;
    group.querySelectorAll('input').forEach(item => { item.disabled = group.hidden; });
  });
  source.addEventListener('change', selectGroup);
  selectGroup();
})();

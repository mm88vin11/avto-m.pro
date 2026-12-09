if (window.ymaps) ymaps.ready(() => {
  const panel = document.getElementById('map');
  try {
    const center = JSON.parse(panel.dataset.center);
    panel.replaceChildren();
    const map = new ymaps.Map(panel, {center, zoom: 18, controls: ['zoomControl']}, {
      suppressMapOpenBlock: true,
      suppressObsoleteBrowserNotifier: true,
      yandexMapDisablePoiInteractivity: true
    });
    const address = document.createElement('span');
    address.textContent = panel.dataset.address;
    map.geoObjects.add(new ymaps.Placemark(center, {hintContent: 'AVTO-M', balloonContent: address.innerHTML}));
    map.behaviors.disable('scrollZoom');
  } catch { panel.textContent = panel.dataset.address; }
});

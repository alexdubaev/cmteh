import { bindQuantities } from './shift-quantity.mjs?v=1';

const item = document.querySelector('.item');
if (item) {
  const path = item.querySelector('.item-path');
  if (path && path.querySelectorAll('a').length > 1) {
    const toggle = document.createElement('button');
    toggle.type = 'button';
    toggle.textContent = '•••';
    toggle.setAttribute('aria-label', 'Полный путь к товару');
    toggle.setAttribute('aria-expanded', 'false');
    toggle.addEventListener('click', () => {
      const open = path.classList.toggle('show-path');
      toggle.setAttribute('aria-expanded', String(open));
      toggle.textContent = open ? '×' : '•••';
    });
    path.prepend(toggle);
  }
  const text = item.querySelector('#part-description');
  if (text && !text.querySelector('a,button,input,video,iframe')) {
    const more = text.nextElementSibling;
    function fitDescription() {
      if (more.getAttribute('aria-expanded') === 'true') return;
      text.classList.add('brief');
      more.hidden = text.scrollHeight <= text.clientHeight + 1;
      if (more.hidden) text.classList.remove('brief');
    }
    more.addEventListener('click', () => {
      const expand = more.getAttribute('aria-expanded') !== 'true';
      more.setAttribute('aria-expanded', String(expand));
      more.textContent = expand ? 'Свернуть' : 'Читать полностью';
      text.classList.toggle('brief', !expand);
      if (!expand) text.scrollIntoView({block:'nearest'});
    });
    fitDescription();
    document.fonts.ready.then(fitDescription);
    window.addEventListener('resize', fitDescription);
  }
  const order = item.querySelector('[data-order]');
  const add = order.querySelector('[data-add-article]');

  function updateOrder() {
    const store = order.querySelector('[name=store]:checked');
    if (add && store?.dataset.offerId) Object.assign(add.dataset, store.dataset);
  }

  bindQuantities(item, (input) => { if (order.contains(input)) updateOrder(); });
  order.addEventListener('change', updateOrder);
  order.addEventListener('submit', (event) => event.preventDefault());

  // Questions about the part use the existing short request form.
  function ask(text) {
    const dialog = document.querySelector('[data-quick-dialog]');
    const message = dialog.querySelector('[name=message]');
    message.value = 'Артикул ' + item.querySelector('.item-sku').textContent + '. ' + text;
    message.dispatchEvent(new Event('input', { bubbles: true }));
    dialog.showModal();
    dialog.querySelector('[name=name]').focus({ preventScroll: true });
  }
  order.querySelector('[data-ask]')?.addEventListener('click', (event) => ask(event.currentTarget.dataset.ask + ' Количество: ' + order.querySelector('.item-qty input').value + '.'));
  item.querySelector('[data-fit]').addEventListener('submit', (event) => {
    event.preventDefault();
    ask('Проверьте совместимость. Техника: ' + event.currentTarget.elements.machine.value.trim());
  });

  const zoom = item.querySelector('.item-zoom');
  if (zoom) {
    const views = [...item.querySelectorAll('[data-view]')];
    let current = 0;
    const show = (index) => {
      current = (index + views.length) % views.length;
      const source = views[current].querySelector('img');
      // The page shows a light copy, the original loads only in the enlarged view.
      item.querySelector('.item-shot img').src = source.dataset.page;
      zoom.querySelector('img').src = source.dataset.full;
      for (const image of item.querySelectorAll('.item-shot img, .item-zoom img')) image.alt = source.alt;
      views.forEach((view, position) => view.setAttribute('aria-pressed', String(position === current)));
      zoom.querySelector('[data-of]').textContent = (current + 1) + ' из ' + views.length;
    };
    if (views.length) show(0);
    if (views.length > 1) {
      for (const surface of item.querySelectorAll('[data-zoom], .item-zoom img')) {
        let start;
        surface.addEventListener('touchstart', event => {
          start = event.touches.length === 1 ? event.touches[0] : null;
        }, {passive:true});
        surface.addEventListener('touchend', event => {
          if (!start || event.touches.length) return;
          const end = event.changedTouches[0];
          const dx = end.clientX - start.clientX;
          const dy = end.clientY - start.clientY;
          start = null;
          if (Math.abs(dx) < Math.max(48, Math.abs(dy) * 1.6)) return;
          event.preventDefault();
          show(current + (dx < 0 ? 1 : -1));
          if (!zoom.open) views[current].scrollIntoView({block:'nearest', inline:'nearest'});
        }, {passive:false});
      }
    }
    views.forEach((view, index) => view.addEventListener('click', () => show(index)));
    for (const turn of zoom.querySelectorAll('[data-turn]')) turn.addEventListener('click', () => show(current + Number(turn.dataset.turn)));
    zoom.addEventListener('keydown', (event) => {
      const step = { ArrowLeft: -1, ArrowRight: 1 }[event.key];
      if (step && views.length) show(current + step);
    });
    item.querySelector('[data-zoom]').addEventListener('click', () => zoom.showModal());
    zoom.querySelector('[data-close-zoom]').addEventListener('click', () => zoom.close());
    zoom.addEventListener('click', (event) => { if (event.target === zoom) zoom.close(); });
  }
}

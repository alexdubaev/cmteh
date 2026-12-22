import { normalizeQuantity } from '../cart.mjs?v=20261117-2';
import { bindQuantities } from './shift-quantity.mjs?v=1';

const item = document.querySelector('.item');
if (item) {
  const order = item.querySelector('[data-order]');
  const add = order.querySelector('[data-add-article]');
  const sum = order.querySelector('[data-sum]');

  function updateOrder() {
    const store = order.querySelector('[name=store]:checked');
    const quantity = normalizeQuantity(order.querySelector('.item-qty input').value);
    if (add && store.dataset.offerId) Object.assign(add.dataset, store.dataset);
    const total = Number(store.dataset.price) * quantity;
    sum.textContent = store.dataset.price
      ? total.toLocaleString('ru-RU', { minimumFractionDigits: Number.isInteger(total) ? 0 : 2, maximumFractionDigits: 2 }) + ' ' + (store.dataset.symbol || '₽')
      : 'По запросу';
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

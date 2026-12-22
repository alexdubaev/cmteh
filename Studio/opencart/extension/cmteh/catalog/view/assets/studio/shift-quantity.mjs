import { normalizeQuantity } from '../cart.mjs?v=20261117-2';

// Quantity fields with − and + on V5 pages. The «В корзину» button of the same row takes the value from its data.
export function bindQuantities(root, changed = () => {}) {
  function setQuantity(input, value) {
    input.value = normalizeQuantity(value);
    const button = input.closest('tr, form').querySelector('[data-add-article]');
    if (button) button.dataset.quantity = input.value;
    changed(input);
  }
  for (const input of root.querySelectorAll('.item-qty input')) {
    // The browser may restore a typed quantity after going back.
    setQuantity(input, input.value);
    input.addEventListener('input', () => { if (Number(input.value) >= 1) setQuantity(input, input.value); });
    input.addEventListener('change', () => setQuantity(input, input.value));
    input.addEventListener('keydown', (event) => {
      if (event.key !== 'Enter') return;
      event.preventDefault();
      setQuantity(input, input.value);
      input.closest('tr, form').querySelector('[data-add-article]')?.click();
    });
    for (const button of input.parentElement.querySelectorAll('[data-step]')) {
      button.addEventListener('click', () => setQuantity(input, Number(input.value) + Number(button.dataset.step)));
    }
  }
}

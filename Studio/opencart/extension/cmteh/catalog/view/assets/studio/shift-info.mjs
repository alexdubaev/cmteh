import { bindQuantities } from './shift-quantity.mjs?v=1';

const info = document.querySelector('.info');
if (info) {
  bindQuantities(info);

  const toast = document.createElement('div');
  toast.className = 'info-toast';
  toast.setAttribute('role', 'status');
  document.body.append(toast);
  let timer;
  for (const button of info.querySelectorAll('[data-take]')) {
    button.addEventListener('click', async () => {
      try {
        await navigator.clipboard.writeText(button.dataset.take);
        toast.textContent = 'Скопировано';
      } catch {
        toast.textContent = 'Не удалось скопировать. Выделите текст вручную';
      }
      clearTimeout(timer);
      timer = setTimeout(() => { toast.textContent = ''; }, 3200);
    });
  }
}

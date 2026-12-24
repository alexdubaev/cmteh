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

const split = document.querySelector('.brand-split');
if (split) {
  for (const img of document.querySelectorAll('.unit-strip img')) {
    if (img.complete && !img.naturalWidth && img.currentSrc) img.hidden = true;
    img.addEventListener('error', () => { img.hidden = true; });
  }
  const sort = split.querySelector('.brand-sort');
  sort.querySelector('button').hidden = true;
  sort.addEventListener('change', () => sort.requestSubmit());
  const dialog = document.createElement('dialog');
  dialog.className = 'brand-sheet';
  const close = document.createElement('button');
  close.type = 'button';
  close.textContent = 'Закрыть ×';
  close.addEventListener('click', () => dialog.close());
  dialog.append(close);
  split.append(dialog);
  for (const link of split.querySelectorAll('.open-panel')) {
    link.addEventListener('click', event => {
      event.preventDefault();
      const panel = split.querySelector(link.hash);
      const marker = document.createComment('panel');
      panel.replaceWith(marker);
      dialog.append(panel);
      dialog.setAttribute('aria-label', link.textContent);
      dialog.addEventListener('close', () => marker.replaceWith(panel), {once:true});
      dialog.showModal();
      dialog.scrollTop = 0;
    });
  }
  dialog.addEventListener('click', event => {
    if (event.target === dialog && event.clientY < dialog.getBoundingClientRect().top) dialog.close();
  });
  matchMedia('(min-width: 901px)').addEventListener('change', () => dialog.close());
}

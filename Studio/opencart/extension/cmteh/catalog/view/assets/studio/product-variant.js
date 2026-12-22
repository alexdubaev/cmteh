// The V5 layout is served by default. The axis and desk concepts swap in their own markup before modules start.
(() => {
  const source = document.querySelector('template[data-studio-product]');
  if (!document.body.classList.contains('shift')) source.previousElementSibling.replaceWith(source.content);
  source.remove();
})();

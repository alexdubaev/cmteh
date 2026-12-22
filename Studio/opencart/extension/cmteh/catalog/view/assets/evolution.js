(() => {
  const header = document.querySelector('.site-header');
  let frame = 0;
  function paint() {
    frame = 0;
    const compact = scrollY > 220 && innerWidth > 1024;
    if (header) header.classList.toggle('compact', compact);

  }
  const schedule = () => { if (!frame) frame = requestAnimationFrame(paint); };
  addEventListener('scroll', schedule, {passive:true});
  addEventListener('resize', schedule);
  paint();
})();

export function setupCatalogView(root) {
  const shift = document.body.classList.contains('shift-inner');
  const viewKey = shift ? 'cmteh.shift.view' : 'v3.catalog.view';
  for (const grid of root.querySelectorAll('.catalog-grid, .collection-page > .product-grid')) {
    if (!grid.querySelector('.product-card')) continue;
    const tools = document.createElement('div');
    tools.className = 'v-mode';
    tools.setAttribute('role','group');
    tools.setAttribute('aria-label','Вид каталога');
    function display(mode) {
      grid.classList.toggle('v-list', mode === 'list');
      for (const b of tools.children) b.setAttribute('aria-pressed',String(mode === b.dataset.mode));
    }
    for (const [mode, label] of [['list', 'Список'],['tiles','Плитка']]) {
      const b = document.createElement('button');
      b.type = 'button'; b.textContent = label; b.dataset.mode = mode;
      b.onclick = () => {
        display(mode);
        try { sessionStorage.setItem(viewKey, mode); } catch {}
      };
      tools.append(b);
    }
    grid.before(tools);
    let initial = shift || grid.querySelector('.product-art:not(.product-art-empty)') ? 'tiles' : 'list';
    try { initial = sessionStorage.getItem(viewKey) || initial; } catch {}
    display(initial);
  }
}
setupCatalogView(document);

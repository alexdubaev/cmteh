// The three local concepts share URLs. Keep the choice per tab, as on return to the home page.
(() => {
  try {
    if (['axis', 'desk'].includes(sessionStorage.getItem('cmteh-studio'))) return;
  } catch {}
  document.body.classList.add('studio', 'shift', 'shift-inner');
  document.body.dataset.studioName = document.currentScript.dataset.shiftName;
  document.title = document.body.dataset.studioName + ' · ' + document.title;

  const header = document.querySelector('.site-header');
  const nav = header.querySelector('.main-nav');
  const search = header.querySelector('.header-search');
  search.querySelector('input').placeholder = 'Артикул, OEM или название';
  search.replaceWith(nav);
  const strip = document.createElement('div');
  strip.className = 'shell shift-search';
  strip.append(search);
  const upload = nav.querySelector('a[href="/parts-list"]');
  const path = location.pathname;
  if (upload) {
    const link = upload.cloneNode(true);
    // The list page itself offers the way back to a single part.
    if (path === '/parts-list') { link.href = '/catalog'; link.textContent = 'Найти одну деталь'; }
    strip.append(link);
  }
  header.after(strip);
  const section = path.startsWith('/brand/') ? '/brands' : path.startsWith('/articles/') ? '/articles' : path;
  for (const link of nav.querySelectorAll('a')) {
    if (link.pathname === section) link.setAttribute('aria-current', path === section ? 'page' : 'true');
  }
})();

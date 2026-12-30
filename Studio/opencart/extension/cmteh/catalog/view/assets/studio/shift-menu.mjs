// Catalogue menu of V5: a dark sheet under the header, the photo of the unit follows the pointer.
// The links come from header.twig. Without this file they stay a plain list in the same sheet.
// Only transform and opacity move, so the browser animates without recalculating the page.
const menu = document.querySelector('.studio.shift .catalog-menu');
if (menu) {
  const nav = document.querySelector('.main-nav-inner');
  const phone = matchMedia('(max-width:820px), (max-width:1024px) and (pointer:coarse)');
  // The hosted header can omit the upload link that appears in the desktop catalogue.
  if (!nav.querySelector('a[href^="/parts-list"]')) {
    const upload = make('a', '', 'Проценить список или файл');
    upload.href = '/parts-list';
    const catalog = nav.querySelector('a[href="/catalog"]');
    if (catalog) catalog.after(upload);
    else nav.prepend(upload);
  }
  let ready = false;
  function sync() {
    if (phone.matches) {
      menu.open = false;
    } else {
      if (!ready) { setup(menu); ready = true; }
      const toggle = document.querySelector('.menu-toggle');
      if (toggle.getAttribute('aria-expanded') === 'true') toggle.click();
    }
  }
  sync();
  phone.addEventListener('change', sync);
}

function make(tag, name, ...children) {
  const node = document.createElement(tag);
  if (name) node.className = name;
  node.append(...children);
  return node;
}

function categorySlug(link) {
  const url = new URL(link.href);
  return url.searchParams.get('category') ?? decodeURIComponent(url.pathname.split('/')[2] ?? '');
}

function setup(menu) {
  const header = menu.closest('.site-header');
  const summary = menu.querySelector('summary');
  const panel = menu.querySelector('.catalog-menu-panel');
  const [units, brands] = panel.querySelectorAll('section');
  const wide = matchMedia('(min-width:1000px)');

  // Keep the full category tree in the catalogue filters, not the header.
  const all = units.querySelector('a[href="/catalog"]');
  all.textContent = 'Весь каталог';
  const roots = [...units.querySelectorAll('a')].filter(link => link !== all && !link.querySelector('span[aria-hidden]'));
  const bySlug = new Map(roots.map(link => [categorySlug(link), link]));
  const main = ['engine', 'hydraulics', 'transmission', 'fuel', 'cooling', 'filters',
    'undercarriage', 'attachments', 'electrical', 'bearings', 'seals', 'belts']
    .map(slug => bySlug.get(slug)).filter(Boolean);
  const links = [...(roots.length <= 12 ? roots : main.length ? main : roots.slice(0, 12)), all];
  units.replaceChildren(units.querySelector('strong'), ...links);
  const columns = 2;
  units.style.setProperty('--columns', columns);
  units.style.setProperty('--rows', Math.ceil(links.length / columns));
  links.forEach((link, i) => link.style.setProperty('--i', i % Math.ceil(links.length / columns)));
  // On a brand page some units are empty: start from one that has parts.
  const first = links.find((link) => Number(link.dataset.count)) ?? links[0];
  const mark = make('span', 'menu-mark');
  units.prepend(mark);

  const names = new Map();
  for (const link of brands.querySelectorAll('[data-brand]')) {
    const name = link.textContent.trim();
    names.set(link.dataset.brand, name);
    if (!link.dataset.mark) { link.replaceChildren(make('span', 'menu-word', name)); continue; }
    const logo = make('img');
    logo.alt = name;
    logo.loading = 'lazy';
    logo.src = link.dataset.mark;
    link.replaceChildren(logo);
  }
  const row = make('div', 'menu-brands', ...brands.querySelectorAll('[data-brand]'));
  brands.querySelector('strong').after(row);
  const list = make('a', 'menu-list', make('i'), 'Проценить список');
  list.href = '/parts-list';

  const text = make('p');
  const chips = make('div', 'menu-chips');
  const say = make('div', 'menu-say', text, chips);
  const stage = make('div', 'menu-stage', say);
  const sheet = make('div', 'menu-sheet', make('div', 'shell menu-top', units, stage), make('div', 'shell menu-foot', brands, list));
  panel.replaceChildren(sheet);
  panel.classList.add('is-ready');
  summary.querySelector('svg')?.replaceWith(make('span', 'menu-lines', make('s'), make('s'), make('s')));
  const shade = make('div', 'menu-shade');
  document.body.append(shade);

  // Photos: the first one is fetched when the pointer reaches the button, the rest once the menu is open.
  const photos = new Map();
  function photo(link) {
    const src = link.dataset.photo;
    if (!photos.has(src)) {
      const img = new Image();
      img.alt = '';
      img.src = src;
      photos.set(src, img.decode().then(() => img));
    }
    return photos.get(src);
  }
  let chosen = null;
  let pending = 0;
  const prepare = () => { if (wide.matches) photo(chosen ?? first).catch(() => {}); };
  summary.addEventListener('pointerenter', prepare);
  summary.addEventListener('focus', prepare);

  function move(link) {
    mark.style.width = link.offsetWidth + 'px';
    mark.style.height = link.offsetHeight + 'px';
    mark.style.transform = `translate(${link.offsetLeft}px,${link.offsetTop}px)`;
  }

  async function show(link, instant) {
    let img;
    try { img = await photo(link); } catch { return; }
    if (chosen !== link) return;
    const shot = make('div', 'menu-shot', make('div', '', img.cloneNode()));
    const old = [...stage.querySelectorAll('.menu-shot')];
    say.before(shot);
    if (instant || matchMedia('(prefers-reduced-motion: reduce)').matches) {
      old.forEach((node) => node.remove());
      return;
    }
    shot.classList.add('is-new');
    const settle = () => { old.forEach((node) => node.remove()); shot.classList.remove('is-new'); };
    shot.addEventListener('animationend', (event) => { if (event.target === shot) settle(); });
  }

  function describe(link) {
    text.textContent = link.dataset.text || '';
    let amounts = {};
    try { amounts = JSON.parse(link.dataset.by || '{}'); } catch {}
    const slug = categorySlug(link);
    chips.replaceChildren(...Object.entries(amounts)
      .filter(([brand, count]) => count && names.has(brand))
      .sort((a, b) => b[1] - a[1]).slice(0, 5)
      .map(([brand, count]) => {
        const chip = make('a', '', `${names.get(brand)} ${count}`);
        chip.href = `/catalog?${new URLSearchParams({ brand, category: slug })}`;
        return chip;
      }));
  }

  function choose(link, instant) {
    if (link === chosen) return;
    chosen?.classList.remove('is-on');
    chosen = link;
    link.classList.add('is-on');
    move(link);
    if (!wide.matches) return;
    clearTimeout(pending);
    if (instant) { describe(link); show(link, true); return; }
    // A pointer that only passes over a row does not start a photo.
    pending = setTimeout(() => { describe(link); show(link); }, 70);
  }

  units.addEventListener('pointerover', (event) => {
    const link = event.target.closest('a');
    if (link && event.pointerType === 'mouse') choose(link);
  });
  units.addEventListener('focusin', (event) => { if (event.target.matches('a:focus-visible')) choose(event.target); });

  const measure = () => header.style.setProperty('--menu-top', Math.max(0, Math.round(header.getBoundingClientRect().bottom)) + 'px');
  summary.addEventListener('click', measure);
  menu.addEventListener('toggle', () => {
    document.documentElement.classList.toggle('menu-open', menu.open);
    if (!menu.open) return;
    measure();
    if (chosen) move(chosen);
    else {
      mark.style.transition = 'none';
      choose(first, true);
      mark.getBoundingClientRect();
      mark.style.transition = '';
    }
    if (!wide.matches) return;
    const rest = () => links.forEach((link) => photo(link).catch(() => {}));
    setTimeout(() => (window.requestIdleCallback ?? setTimeout)(rest), 700);
  });
  addEventListener('resize', () => {
    if (!menu.open) return;
    measure();
    mark.style.transition = 'none';
    move(chosen);
    mark.getBoundingClientRect();
    mark.style.transition = '';
    if (wide.matches && !stage.querySelector('.menu-shot')) { describe(chosen); show(chosen, true); }
  });
  menu.addEventListener('focusout', (event) => {
    // Safari does not focus a tapped link: focus goes to the header around the menu, and the menu must stay.
    const next = event.relatedTarget;
    if (next && !menu.contains(next) && !next.contains(menu)) menu.open = false;
  });
  // Going back in the browser shows the page, not the menu left open.
  addEventListener('pagehide', () => { menu.open = false; });
}

import { bindProductActions } from '../storefront.mjs?v=20261224-1';
import { setupCatalogView } from '../evolution.js?v=12';

const units = new Set(['engine','hydraulics','transmission','filters','fuel','cooling','attachments','electrical','bearings','seals','belts']);
const main = document.querySelector('main');
let pending;

function prepareCards(root) {
  for (const grid of root.querySelectorAll('.catalog-grid, .collection-page > .product-grid')) {
    grid.classList.add('shift-grid');
    for (const fallback of grid.querySelectorAll('.brand-fallback')) {
      const art = fallback.parentElement;
      art.classList.add('brand-picture');
      art.replaceChildren(fallback.content);
    }
    for (const art of grid.querySelectorAll('.product-art-empty[data-unit]')) {
      if (!units.has(art.dataset.unit)) continue;
      const illustration = document.createElement('span');
      illustration.className = 'pic part-' + art.dataset.unit;
      const caption = document.createElement('small');
      caption.textContent = 'Иллюстрация узла';
      art.title = art.dataset.unitTitle + ' · ' + caption.textContent;
      art.replaceChildren(illustration, caption);
    }
    const labels = document.createElement('div');
    labels.className = 'shift-columns';
    labels.setAttribute('aria-hidden', 'true');
    for (const text of ['Наименование', 'Бренд', 'Артикул', 'Цена']) {
      const label = document.createElement('span');
      label.textContent = text;
      labels.append(label);
    }
    grid.before(labels);
  }
  const collectionMode = root.querySelector('.collection-page .v-mode');
  if (collectionMode) root.querySelector('.collection-page .v-toolbar').append(collectionMode);
}

function prepareFilters(root, open) {
  const filters = root.querySelector('.filter-disclosure');
  filters.open = open;
  const form = filters.querySelector('.facet-form');
  form.querySelectorAll('input[name=category],input[name=brand],input[name=sort],button').forEach(el => el.remove());
  form.prepend(filters.querySelector('#shift-facets').content);
  filters.querySelectorAll('.filters > details').forEach(group => group.remove());
  for (const group of form.querySelectorAll('.facet-group')) {
    const previous = main.querySelector('[data-group="' + group.dataset.group + '"]');
    if (previous) group.open = previous.open;
    const more = group.querySelector('.facet-more');
    if (!more) continue;
    const extra = group.querySelectorAll('label:nth-child(n+7):not(:has(:checked))');
    const expand = expanded => {
      more.setAttribute('aria-expanded', String(expanded));
      more.textContent = expanded ? 'Свернуть' : 'Ещё ' + extra.length;
    };
    const previousMore = previous?.querySelector('.facet-more');
    expand(previousMore && previousMore !== more
      ? previousMore.getAttribute('aria-expanded') === 'true'
      : !!group.querySelector('label:nth-child(n+7) input:checked'));
    more.addEventListener('click', () => expand(more.getAttribute('aria-expanded') !== 'true'));
  }
  const content = root.querySelector('.catalog-content');
  const related = root.querySelector('.v-toolbar');
  if (related) root.querySelector('.catalog-heading-row').append(related);
  const chips = filters.querySelector('.active-filters');
  if (chips) {
    content.prepend(chips);
    form.querySelector('.reset-filters')?.remove();
    chips.addEventListener('click', event => {
      const link = event.target.closest('a');
      if (!link || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
      event.preventDefault();
      updateResults(new URL(link.href), true);
    });
  }
  const toolbar = root.querySelector('.catalog-toolbar');
  const mode = root.querySelector('.catalog-content .v-mode');
  if (mode) toolbar.append(mode);
  content.prepend(toolbar);
  root.querySelector('.catalog-controls').remove();
  toolbar.querySelector('.sort-apply').remove();
  toolbar.querySelector('span').setAttribute('role','status');
  const jump = document.createElement('button');
  jump.type = 'button';
  jump.className = 'button results-jump';
  jump.textContent = 'К результатам · ' + toolbar.querySelector('strong').textContent;
  jump.addEventListener('click', () => {
    filters.open = false;
    toolbar.tabIndex = -1;
    toolbar.focus({preventScroll:true});
    filters.scrollIntoView({block:'start'});
  });
  form.append(jump);
  form.addEventListener('change', filterResults);
  toolbar.querySelectorAll('select').forEach(el => el.addEventListener('change', filterResults));
}

function filterResults() {
  const params = new URLSearchParams(new FormData(main.querySelector('.facet-form')));
  const sort = main.querySelector('.catalog-toolbar select').value;
  const take = main.querySelector('.catalog-toolbar select[name=take]')?.value;
  if (take && take !== '12') params.set('take', take);
  if (sort !== 'popular') params.set('sort', sort);
  for (const [key, value] of [...params]) if (!value) params.delete(key);
  const url = new URL('/catalog', location.origin);
  url.search = params;
  updateResults(url, true);
}

// Use the server's own catalogue rendering, including empty states and pagination.
// A later selection supersedes an unfinished request, even when filters are combined quickly.
async function updateResults(url, push) {
  pending?.abort();
  const controller = new AbortController();
  pending = controller;
  main.setAttribute('aria-busy', 'true');
  try {
    const response = await fetch(url, { signal: controller.signal });
    if (!response.ok) throw new Error('Catalog response ' + response.status);
    const html = await response.text();
    if (controller.signal.aborted) return;
    const doc = new DOMParser().parseFromString(html, 'text/html');
    const page = doc.querySelector('main .page-shell');
    const active = document.activeElement;
    const field = active.matches('.facet-form input, .facet-form select, .catalog-toolbar select') ? active.name : null;
    setupCatalogView(page);
    bindProductActions(page);
    prepareCards(page);
    prepareFilters(page, main.querySelector('.filter-disclosure').open);
    const previousQuery = new URL(location.href).searchParams.get('q');
    if (push && url.href !== location.href) history.pushState(null, '', url);
    document.title = doc.title;
    main.querySelector('.page-shell').replaceWith(page);
    if (field) main.querySelector(':is(.facet-form,.catalog-toolbar) :is(select,input:checked)[name="' + field + '"]')?.focus({preventScroll:true});
    if (previousQuery !== url.searchParams.get('q')) document.querySelector('#header-article-search').value = url.searchParams.get('q') || '';
  } catch (error) {
    if (!controller.signal.aborted) location.assign(url);
  } finally {
    if (pending === controller) main.removeAttribute('aria-busy');
  }
}

if (document.body.classList.contains('shift-inner')) {
  prepareCards(main);
  // Preserve the row the buyer opened even after the filters replaced the grid.
  main.addEventListener('click', event => {
    if (event.target.closest('a[href^="/product/"]') && !event.ctrlKey && !event.metaKey) {
      history.replaceState({...history.state, productScroll:window.scrollY}, '');
    }
  });
  window.addEventListener('pageshow', event => {
    if (event.persisted || performance.getEntriesByType('navigation')[0]?.type !== 'back_forward') return;
    const top = history.state?.productScroll;
    if (Number.isFinite(top)) requestAnimationFrame(() => window.scrollTo({top,behavior:'instant'}));
  });
  const filters = main.querySelector('.filter-disclosure');
  if (filters) {
    prepareFilters(main, filters.open);
    window.addEventListener('popstate', () => updateResults(new URL(location.href), false));
  }
}

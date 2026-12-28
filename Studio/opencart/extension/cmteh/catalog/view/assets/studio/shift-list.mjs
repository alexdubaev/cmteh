import { articleKey, mergeCart, selectedLine, withCartWrite } from '../cart.mjs?v=20261117-2';
import { withAttempts } from '../submission.mjs?v=20261228-1';
import { fileRows, labels, textRows } from '../request-import.mjs?v=20261222-1';
import { pageUrl, reportSent } from '../tracking.mjs?v=20261211-1';
import { guessColumns, readTable } from './shift-columns.mjs?v=1';
import { bindQuantities } from './shift-quantity.mjs?v=1';

const root = document.querySelector('[data-list]');
if (root) start(root);

function start(root) {
  const $ = (selector) => root.querySelector(selector);
  const MAX_ROWS = 1000, STEP = 50, DRAFT = 'smtechno-quote-draft', PENDING = 'smtechno-quote-pending';
  const FIELDS = ['company', 'name', 'phone', 'city', 'email', 'message'];
  const form = $('[data-quote]'), entry = $('[data-entry]'), box = $('#list-text'), picker = $('#list-file'), body = $('tbody');
  const submit = form.querySelector('[type=submit]'), all = $('[data-all]'), work = $('.list-work');
  // state.source: { label, file, table, map }. A file goes to the manager as it is until its rows are changed here.
  // state.raw: why the file is not shown as a table (PDF, photo, too many rows).
  let state = { rows: [], source: null, raw: '', notes: [], edited: false };
  let filter = 'all', shown = STEP, busy = false, inCart = false, serial = 0;

  // ——— Helpers ———
  const esc = (value) => String(value ?? '').replace(/[&<>"]/g, (sign) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[sign]);
  const icon = (name) => `<i class="item-i ${name}" aria-hidden="true"></i>`;
  const count = (n, one, few, many) => n.toLocaleString('ru-RU') + ' ' + (n % 100 > 10 && n % 100 < 15 ? many : n % 10 === 1 ? one : n % 10 > 1 && n % 10 < 5 ? few : many);
  const positions = (n) => count(n, 'позиция', 'позиции', 'позиций');
  const lines = (n) => count(n, 'строка', 'строки', 'строк');
  const memory = new Map();
  const recall = (key) => { try { return JSON.parse(memory.get(key) ?? sessionStorage.getItem(key) ?? '{}') || {}; } catch { return {}; } };
  const remember = (key, value) => { const raw = JSON.stringify(value); memory.set(key, raw); try { sessionStorage.setItem(key, raw); } catch { /* This tab keeps its own copy. */ } };
  const field = (name) => form.elements.namedItem(name);

  const toast = document.createElement('div');
  toast.className = 'info-toast list-toast';
  toast.setAttribute('role', 'status');
  document.body.append(toast);
  let timer;
  function tell(text, action) {
    clearTimeout(timer);
    toast.replaceChildren(text);
    if (action) {
      const control = document.createElement(action.href ? 'a' : 'button');
      control.textContent = action.label;
      if (action.href) control.href = action.href;
      else { control.type = 'button'; control.onclick = () => { toast.replaceChildren(); action.run(); }; }
      toast.append(control);
    }
    timer = setTimeout(() => toast.replaceChildren(), action ? 8000 : 3500);
  }
  function alertAt(node, text) {
    node.textContent = text;
    node.hidden = !text;
    if (text) node.focus({ preventScroll: true });
    if (text) node.scrollIntoView({ block: 'nearest' });
  }
  const fail = (text) => alertAt($('[data-alert]'), text);

  // ——— Rows ———
  const makeRow = ({ article, quantity, note = '', chosen = '' }) => ({ id: ++serial, article, quantity, note, chosen, products: null, more: false, failed: false });
  function choices(row) {
    return (row.products || []).flatMap((product) => product.inventory_managed
      ? product.offers.map((offer) => ({ key: product.id + '|' + offer.offer_id, product, offer, off: offer.availability_status !== 'in_stock' }))
      : [{ key: product.id, product, offer: null, off: false }]);
  }
  const choice = (row) => choices(row).find((one) => one.key === row.chosen && !one.off);
  function firstOf(row) { return row.article && state.rows.find((other) => articleKey(other.article) === articleKey(row.article)); }
  // Kinds of all rows at once: a list may hold 1000 rows.
  function kinds() {
    const seen = new Set();
    return new Map(state.rows.map((row) => {
      const key = articleKey(row.article);
      const kind = !row.article ? 'new' : seen.has(key) ? 'dup' : row.failed ? 'failed' : !row.products ? 'wait'
        : choice(row) ? 'ok' : choices(row).some((one) => !one.off) ? 'pick' : 'ask';
      if (key) seen.add(key);
      return [row, kind];
    }));
  }
  function money(value, currency = 'RUB') {
    const number = Number(value);
    try { return new Intl.NumberFormat('ru-RU', { style: 'currency', currency, minimumFractionDigits: Number.isInteger(number) ? 0 : 2 }).format(number); } catch { return number + ' ' + currency; }
  }
  const priceOf = ({ product, offer }) => offer ? (offer.price === null ? 'Цена по запросу' : money(offer.price)) : product.price_status === 'fixed' && product.price !== null ? money(product.price, product.currency) : 'Цена по запросу';
  const placeOf = ({ offer }) => offer ? [offer.warehouse.name, offer.delivery_term].filter(Boolean).join(', ') : '';
  const stockOf = ({ product, offer }) => offer ? placeOf({ offer }) : { in_stock: 'В наличии', on_request: 'Под заказ', out_of_stock: 'Нет в наличии' }[product.availability_status] || '';

  function result(row, kind) {
    if (kind === 'new') return '<span class="list-state">Введите артикул</span>';
    if (kind === 'wait') return '<span class="list-state">Проверяем…</span>';
    if (kind === 'failed') return '<button class="item-btn small" type="button" data-retry>Проверить ещё раз</button>';
    if (kind === 'dup') return `<button class="item-btn small" type="button" data-merge>Объединить со строкой ${firstOf(row).id}</button>`;
    const list = choices(row), one = choice(row);
    if (list.length > 1 && kind !== 'ask') {
      const many = new Set(list.map((item) => item.product.id)).size > 1;
      return `<select data-choose aria-label="Вариант для ${esc(row.article)}"><option value="">${many ? 'Выберите деталь' : 'Выберите склад'}</option>${list.map((item) => `<option value="${esc(item.key)}"${item.key === row.chosen ? ' selected' : ''}${item.off ? ' disabled' : ''}>${esc([many && item.product.brand, many && item.product.title, placeOf(item), item.off ? 'нет в наличии' : priceOf(item)].filter(Boolean).join(' · '))}</option>`).join('')}</select>`;
    }
    if (one) return `<span class="list-state">${icon('check')}${esc(priceOf(one))}</span>${stockOf(one) ? `<small>${esc(stockOf(one))}</small>` : ''}`;
    return '<span class="list-state">Подберёт менеджер</span>';
  }
  function rowHtml(row, kind) {
    const product = (choice(row) ?? choices(row)[0])?.product ?? row.products?.[0];
    const single = product && (kind !== 'pick' || new Set(row.products.map((one) => one.id)).size === 1);
    const detail = kind === 'new' ? '' : single
      ? `<a href="/product/${encodeURIComponent(product.slug)}" target="_blank" rel="noopener">${esc(product.title)}</a><small>${esc(product.brand)}</small>`
      : kind === 'pick' ? `<b>Подходит ${count(row.products.length, 'деталь', 'детали', 'деталей')}</b>${row.note ? `<small>${esc(row.note)}</small>` : ''}`
        : row.products ? `<b>Нет в каталоге</b>${row.note ? `<small>${esc(row.note)}, из вашего списка</small>` : ''}` : row.note ? `<b>${esc(row.note)}</b>` : '';
    const name = esc(row.article || 'новая строка');
    return `<tr class="${kind}" data-id="${row.id}"><td>${row.id}</td><td><span class="list-sku"><img src="${esc(single && product.main_image_card || '/extension/cmteh/catalog/view/assets/studio/part-placeholder.svg')}" alt="" width="56" height="56" loading="lazy">${kind === 'new' ? '<input data-article maxlength="128" autocomplete="off" autocapitalize="off" spellcheck="false" enterkeyhint="done" placeholder="Артикул" aria-label="Артикул">' : `<b>${name}</b>`}</span></td>
      <td>${detail}</td><td>${result(row, kind)}</td>
      <td><span class="item-qty"><button type="button" data-step="-1" aria-label="Меньше: ${name}">−</button><input inputmode="numeric" maxlength="6" value="${row.quantity}" autocomplete="off" aria-label="Количество: ${name}"><button type="button" data-step="1" aria-label="Больше: ${name}">+</button></span></td>
      <td><button class="list-del" type="button" data-del aria-label="Удалить: ${name}">${icon('trash')}</button></td></tr>`;
  }

  // ——— Drawing ———
  function summary(kind = kinds()) {
    const of = (...names) => [...kind.values()].filter((value) => names.includes(value)).length;
    const total = state.rows.reduce((sum, row) => sum + (row.article ? row.quantity : 0), 0);
    const sum = $('[data-sum]');
    sum.hidden = !state.rows.length;
    sum.innerHTML = [['Найдено в каталоге', of('ok')], ['Выберите вариант', of('pick')], ['Подберёт менеджер', of('ask')]]
      .filter(([, n], index) => n || index !== 1).map(([title, n]) => [title, positions(n)]).concat([['Всего деталей', total.toLocaleString('ru-RU') + ' шт.']])
      .map(([title, value]) => `<div><dt>${title}</dt><dd>${value}</dd></div>`).join('');
    all.hidden = !of('ok');
    all.textContent = inCart ? 'Открыть корзину' : `Добавить найденные в корзину (${of('ok')})`;
    const named = state.rows.filter((row) => row.article).length;
    $('[data-sends]').textContent = original() ? `Отправим файл ${state.source.file.name}` : named ? `Отправим список: ${lines(named)}` : 'Сначала добавьте список или файл';
  }
  const original = () => Boolean(state.source?.file && !state.edited);
  function drawBar() {
    const bar = $('[data-file-bar]'), { source } = state;
    bar.hidden = !source;
    if (!source) return;
    const options = (current, none) => (none ? `<option value="-1">${none}</option>` : '') + [...Array(source.map.width).keys()].map((i) => `<option value="${i}"${i === current ? ' selected' : ''}>Колонка ${String.fromCharCode(65 + i)}</option>`).join('');
    const columns = source.table && source.map.width > 1 && !state.raw && (source.file || source.map.width > 2);
    bar.innerHTML = `<b>${icon('table')}<span>${esc(source.label)}</span></b>`
      + (columns ? `<label>Артикул<select data-map="article">${options(source.map.article)}</select></label><label>Количество<select data-map="quantity">${options(source.map.quantity, 'Нет, по 1 шт.')}</select></label>` : '')
      + `<span class="list-bar-acts"><button class="info-link" type="button" data-pick-file>${source.file ? 'Заменить файл' : 'Загрузить файл'}</button><button class="info-link" type="button" data-clear>Очистить</button></span>`;
  }
  function drawRows() {
    const kind = kinds();
    const amount = (name) => name === 'all' ? state.rows.length : [...kind.values()].filter((value) => value === name).length;
    if (filter === 'failed' && !amount('failed')) filter = 'all';
    $('[data-tabs]').innerHTML = [['all', 'Все строки'], ['ok', 'Найдены'], ['pick', 'Выбрать вариант'], ['dup', 'Повторы'], ['ask', 'На подбор'], ['failed', 'Не проверены']]
      .filter(([name]) => !['pick','dup','failed'].includes(name) || amount(name) || filter === name)
      .map(([name, title]) => `<button type="button" data-tab="${name}" aria-pressed="${name === filter}">${title}<b>${amount(name)}</b></button>`).join('');
    const list = state.rows.filter((row) => filter === 'all' || kind.get(row) === filter);
    body.innerHTML = list.slice(0, shown).map((row) => rowHtml(row, kind.get(row))).join('') || '<tr class="none"><td colspan="6">Таких строк нет</td></tr>';
    bindQuantities(body, (input) => {
      const row = rowAt(input);
      if (!row || row.quantity === Number(input.value)) return;
      row.quantity = Number(input.value);
      touched();
    });
    const more = $('[data-more]');
    more.hidden = list.length <= shown;
    more.textContent = `Показать ещё ${Math.min(STEP, list.length - shown)}`;
    summary(kind);
  }
  function draw() {
    const filled = state.rows.length > 0;
    $('[data-ready]').hidden = !filled;
    entry.hidden = filled || Boolean(state.raw);
    $('[data-close-entry]').hidden = !(filled || state.raw);
    const raw = $('[data-raw]');
    raw.hidden = !state.raw;
    raw.textContent = state.raw;
    const notes = $('[data-notes]');
    notes.hidden = !state.notes.length;
    notes.querySelector('summary').textContent = `Замечания к списку: ${state.notes.total}`;
    notes.querySelector('ul').innerHTML = state.notes.map((note) => `<li>${esc(note)}</li>`).join('');
    drawBar();
    drawRows();
  }
  const rowAt = (node) => { const id = Number(node.closest('tr')?.dataset.id); return state.rows.find((row) => row.id === id); };

  function save() {
    const named = state.rows.filter((row) => row.article);
    const plain = named.map((row) => row.article + ';' + row.quantity).join('\n');
    remember(DRAFT, {
      ...Object.fromEntries(FIELDS.map((name) => [name, field(name).value])), input_kind: 'text', text: box.value || plain, pending: box.value,
      list: named.map(({ article, quantity, note, chosen }) => ({ article, quantity, note, chosen })), label: state.source?.label || '', raw: state.raw ? state.source?.file?.name : '',
    });
  }
  // The rows no longer match the uploaded file.
  function touched() { state.edited = true; inCart = false; summary(); save(); }
  function change(next, message) {
    const before = state;
    state = { ...state, ...next };
    inCart = false;
    draw();
    save();
    if (message) tell(message, { label: 'Вернуть', run: () => { state = before; inCart = false; draw(); save(); } });
  }

  // ——— Checking against the catalogue ———
  async function verify(rows) {
    const asked = rows.filter((row) => row.article);
    if (!asked.length) return;
    for (const row of asked) { row.failed = false; row.products = null; }
    let problem = '';
    try {
      const response = await fetch('/api/list-check', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ rows: asked.map(({ article, quantity }) => ({ article, quantity })) }) });
      const data = await response.json().catch(() => null);
      if (!response.ok) problem = data?.error || 'Не удалось проверить наличие.';
      else if (data?.rows?.length !== asked.length) problem = 'Получен неполный ответ.';
      else asked.forEach((row, index) => {
        row.products = data.rows[index].products;
        row.more = data.rows[index].more_matches;
        const list = choices(row);
        if (!list.some((one) => one.key === row.chosen && !one.off)) row.chosen = list.length === 1 && !list[0].off ? list[0].key : '';
      });
    } catch { problem = 'Нет связи с сайтом.'; }
    if (problem) for (const row of asked) row.failed = true;
    // Rows may have been replaced while the answer was on its way.
    if (asked.some((row) => state.rows.includes(row))) {
      drawRows();
      save();
      if (problem) fail(problem + ' Список сохранён: нажмите «Проверить ещё раз» или отправьте его на расценку.');
    }
  }
  function describe(parsed) {
    const notes = parsed.problems.map(({ row, reasons }) => `Строка ${row}: ${reasons.map((reason) => labels[reason]).join(' ')}`);
    if (parsed.count > notes.length) notes.push(`Ещё замечаний: ${parsed.count - notes.length}`);
    return Object.assign(notes, { total: parsed.count });
  }
  const tooMany = `В одной проверке до ${MAX_ROWS} строк.`;
  function reveal() { work.scrollIntoView({ block: 'start' }); $('[data-tabs] button')?.focus({ preventScroll: true }); }

  // Pasted text joins the current list. A file replaces it.
  async function addText(value) {
    fail('');
    let table, map, parsed;
    try {
      table = textRows(value);
      map = guessColumns(table);
      parsed = readTable(table, map);
      if (!parsed.items.length) throw new Error('Не нашли ни одного артикула. Напишите артикул и количество, каждую деталь с новой строки.');
      if (parsed.truncated || state.rows.length + parsed.items.length > MAX_ROWS) throw new Error(tooMany + ' Большой список загрузите файлом, менеджер разберёт его целиком.');
    } catch (error) { box.value = value; entry.hidden = false; fail(error.message); return; }
    box.value = '';
    filter = 'all';
    const joined = state.rows.length > 0;
    if (!joined) serial = 0;
    const rows = parsed.items.map(makeRow);
    change(joined ? { rows: [...state.rows, ...rows], notes: describe(parsed), edited: true, source: { ...state.source, table: null } }
      : { rows, notes: describe(parsed), raw: '', edited: false, source: { label: 'Вставленный список', file: null, table, map } }, joined ? `Добавлено: ${lines(rows.length)}` : '');
    reveal();
    await verify(rows);
  }
  async function addFile(file) {
    if (!file) return;
    fail('');
    if (file.size > 5 * 1024 * 1024) return fail('Выберите файл до 5 МБ.');
    if (!/\.(xlsx|csv|txt|pdf|jpe?g|png|webp|heic|heif)$/i.test(file.name)) return fail('Подходят XLSX, CSV, TXT, PDF и фотографии JPG, PNG, WebP, HEIC.');
    const had = state.rows.length > 0 || Boolean(state.raw);
    const source = { label: file.name, file, table: null, map: { width: 0 } };
    let raw = '', rows = [], notes = [];
    if (!/\.(xlsx|csv|txt)$/i.test(file.name)) raw = 'Этот файл разберёт менеджер. Заполните контакты, и файл уйдёт вместе с заявкой.';
    else {
      try {
        source.table = await fileRows(file);
        source.map = guessColumns(source.table);
        const parsed = readTable(source.table, source.map);
        if (parsed.truncated) raw = tooMany + ' Весь файл уйдёт менеджеру вместе с заявкой.';
        else if (!parsed.items.length) raw = 'Не нашли артикулы в файле. Менеджер разберёт его сам, файл уйдёт вместе с заявкой.';
        else { serial = 0; rows = parsed.items.map(makeRow); notes = describe(parsed); }
      } catch { return fail('Не удалось прочитать файл. Сохраните его как XLSX или CSV и загрузите ещё раз.'); }
    }
    filter = 'all'; shown = STEP;
    change({ rows, notes, raw, source, edited: false }, had ? 'Список заменён' : '');
    reveal();
    await verify(rows);
  }
  async function remap(name, value) {
    const map = { ...state.source.map, [name]: value };
    const other = name === 'article' ? 'quantity' : 'article';
    if (value >= 0 && map[other] === value) map[other] = state.source.map[name];
    if (map.article < 0) map.article = 0;
    if (map.name === map.article || map.name === map.quantity) map.name = -1;
    const parsed = readTable(state.source.table, map);
    if (!parsed.items.length) { drawBar(); return fail('В этой колонке нет артикулов.'); }
    fail('');
    serial = 0;
    const rows = parsed.items.map(makeRow);
    change({ rows, notes: describe(parsed), source: { ...state.source, map }, edited: false }, state.edited ? 'Список прочитан заново' : '');
    $(`[data-map="${name}"]`)?.focus();
    await verify(rows);
  }

  // ——— Actions ———
  const openEntry = () => { entry.hidden = false; box.focus({ preventScroll: true }); entry.scrollIntoView({ block: 'center' }); };
  const checkBox = () => box.value.trim() ? addText(box.value) : (fail('Вставьте артикулы в поле.'), box.focus());
  root.addEventListener('click', async (event) => {
    const hit = (selector) => event.target.closest(selector);
    if (busy) return;
    if (hit('[data-open-entry]')) openEntry();
    else if (hit('[data-pick-file]')) picker.click();
    else if (hit('[data-check]')) checkBox();
    else if (hit('[data-close-entry]')) { entry.hidden = true; $('[data-open-entry]').focus({ preventScroll: true }); }
    else if (hit('[data-clear]')) { filter = 'all'; change({ rows: [], notes: [], raw: '', source: null, edited: false }, 'Список очищен'); box.focus(); }
    else if (hit('[data-tab]')) { filter = hit('[data-tab]').dataset.tab; shown = STEP; drawRows(); $(`[data-tab="${filter}"]`).focus(); }
    else if (hit('[data-more]')) { const from = shown; shown += STEP; drawRows(); body.rows[from]?.querySelector('button, a, input')?.focus(); }
    else if (hit('[data-del]')) {
      const row = rowAt(event.target), place = hit('tr').rowIndex - 1, rest = state.rows.filter((one) => one !== row);
      change({ rows: rest, edited: true, ...(rest.length ? {} : { source: null, notes: [] }) }, row.article ? `Удалено: ${row.article}` : '');
      if (rest.length) body.rows[Math.min(place, body.rows.length - 1)]?.querySelector('[data-del]')?.focus(); else box.focus();
    } else if (hit('[data-merge]')) {
      const row = rowAt(event.target), first = firstOf(row), quantity = Math.min(100000, first.quantity + row.quantity);
      const merged = { ...first, quantity };
      change({ rows: state.rows.filter((one) => one !== row).map((one) => one === first ? merged : one), edited: true }, `Строки объединены: ${first.article}, ${quantity.toLocaleString('ru-RU')} шт.`);
      if (filter === 'dup' && !body.querySelector('[data-merge]')) { filter = 'all'; drawRows(); }
      (body.querySelector('[data-merge]') ?? $('[data-tabs] [aria-pressed=true]')).focus();
    } else if (hit('[data-retry]')) { fail(''); const rows = state.rows.filter((row) => row.failed); const done = verify(rows); drawRows(); await done; }
    else if (hit('[data-new]')) {
      if (state.rows.length >= MAX_ROWS) return fail(tooMany);
      if (!state.rows.some((row) => !row.article)) { state.rows = [...state.rows, makeRow({ article: '', quantity: 1 })]; }
      filter = 'all'; shown = Math.max(shown, state.rows.length);
      drawRows();
      body.querySelector('[data-article]').focus();
    } else if (hit('[data-save]')) download();
    else if (hit('[data-all]')) addFound();
    else if (hit('[data-again]')) location.assign('/parts-list');
  });
  root.addEventListener('change', async (event) => {
    const { target } = event;
    if (target === picker) { const file = picker.files[0]; picker.value = ''; addFile(file); }
    else if (target.dataset.map) remap(target.dataset.map, Number(target.value));
    else if (target.matches('[data-choose]')) {
      const row = rowAt(target);
      row.chosen = target.value;
      touched();
      drawRows();
      body.querySelector(`[data-id="${row.id}"] [data-choose]`)?.focus();
    } else if (target.matches('[data-article]')) {
      const row = rowAt(target), article = target.value.trim().replace(/[\x00-\x1f\x7f]+/g, ' ');
      if (!articleKey(article)) return;
      row.article = article;
      touched();
      const done = verify([row]);
      drawRows();
      body.querySelector(`[data-id="${row.id}"] .item-qty input`)?.focus();
      await done;
    }
  });
  root.addEventListener('keydown', (event) => {
    if (event.target === box && event.key === 'Enter' && (event.ctrlKey || event.metaKey)) { event.preventDefault(); checkBox(); }
    if (event.target.matches('[data-article]') && event.key === 'Enter') { event.preventDefault(); event.target.blur(); }
  });
  box.addEventListener('input', save);
  document.addEventListener('paste', (event) => {
    if (busy || (event.target !== box && event.target.closest?.('input, textarea, select, dialog'))) return;
    const file = event.clipboardData?.files?.[0], value = event.clipboardData?.getData('text/plain')?.trim();
    // Excel puts a picture of the cells next to their text. The text wins.
    if (value ? !/[\t\n\r]/.test(value) || (event.target === box && box.value.trim()) : !file) return;
    event.preventDefault();
    if (value) addText(value); else addFile(file);
  });
  for (const name of ['dragover', 'dragleave', 'drop']) work.addEventListener(name, (event) => {
    if (busy || !event.dataTransfer?.types.includes('Files')) return;
    event.preventDefault();
    work.classList.toggle('drop', name === 'dragover');
    if (name === 'drop') addFile(event.dataTransfer.files[0]);
  });

  const chosenText = (row) => { const one = choice(row); return one ? [one.product.brand, one.product.title, placeOf(one)].filter(Boolean).join(', ') : row.note; };
  async function download() {
    const { makeXlsx } = await import('./shift-xlsx.mjs?v=1');
    const link = document.createElement('a');
    link.href = URL.createObjectURL(makeXlsx([['Артикул', 'Количество', 'Деталь', 'Результат'], ...state.rows.filter((row) => row.article).map((row) => { const one = choice(row); return [row.article, row.quantity, chosenText(row), one ? priceOf(one) : row.products ? 'Подберёт менеджер' : '']; })], [22, 13, 60, 22]));
    link.download = 'spisok-sm-tehno.xlsx';
    link.click();
    setTimeout(() => URL.revokeObjectURL(link.href), 10000);
  }
  async function addFound() {
    if (inCart) return location.assign('/request');
    // Repeated rows take the choice of the first row, so no quantity is lost.
    const picked = state.rows.map((row) => [row, choice(firstOf(row) || row)]).filter(([row, one]) => row.article && one)
      .map(([{ quantity }, { product, offer }]) => offer ? selectedLine(product, offer, quantity) : { article: product.sku, productId: product.id, brand: product.brand, title: product.title, quantity });
    const outcome = await withCartWrite(() => mergeCart(picked));
    if (!outcome.requiresReview && !outcome.overflow) window.cmtehGoal?.('add_to_cart');
    inCart = true;
    summary();
    tell(outcome.overflow ? 'В корзину помещается 100 позиций. Остальные отправьте на расценку списком.' : outcome.requiresReview ? 'Условия по складу изменились. Проверьте строки в корзине.'
      : outcome.persisted ? `В корзине ${positions(outcome.total)}` : 'Корзина сохранена только в этой вкладке.', { label: 'Открыть корзину', href: '/request' });
  }

  // ——— Quote ———
  const errorAt = (name, text) => { const node = $(`#list-${name}-error`); node.textContent = text; node.hidden = !text; field(name).setAttribute('aria-invalid', String(Boolean(text))); };
  function valid() {
    const name = field('name').value.trim(), phone = field('phone').value.trim(), email = field('email').value.trim(), digits = phone.replace(/\D/g, '');
    const problems = {
      name: !name ? 'Заполните это поле.' : [...name].length < 2 ? 'Введите не менее двух символов.' : '',
      phone: !phone ? 'Заполните это поле.' : digits.length < 7 || digits.length > 15 || !/^\+?[0-9() .-]+$/.test(phone) ? 'Укажите корректный телефон.' : '',
      email: email && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email) ? 'Укажите корректный email.' : '',
      consent: field('consent').checked ? '' : 'Отметьте согласие на обработку персональных данных.',
    };
    for (const [key, text] of Object.entries(problems)) errorAt(key, text);
    const first = Object.keys(problems).find((key) => problems[key]);
    if (first) field(first).focus();
    return !first;
  }
  form.addEventListener('input', ({ target }) => { if (['name', 'phone', 'email', 'consent'].includes(target.name)) errorAt(target.name, ''); save(); });
  async function payload() {
    const value = (name) => field(name).value.trim();
    const data = { name: value('name'), phone: value('phone'), email: value('email'), page_url: pageUrl(), consent: true,
      message: [value('company') && 'Компания или ИНН: ' + value('company'), value('city') && 'Город: ' + value('city'), value('message')].filter(Boolean).join('\n') };
    if (original() && !box.value.trim()) {
      const bytes = new Uint8Array(await state.source.file.arrayBuffer());
      let binary = '';
      for (let offset = 0; offset < bytes.length; offset += 32768) binary += String.fromCharCode(...bytes.subarray(offset, offset + 32768));
      return { ...data, input_kind: 'file', file: { filename: state.source.file.name, data_base64: btoa(binary) } };
    }
    const clean = (text) => String(text).replace(/[;\s]+/g, ' ').trim();
    const rows = state.rows.filter((row) => row.article).map((row) => [clean(row.article), row.quantity, clean(chosenText(row))].join(';'));
    const list = [state.source?.file && rows.length ? `Из файла ${state.source.file.name}, исправлено на сайте` : '', rows.length ? 'Артикул;Количество;Деталь' : '', ...rows, box.value.trim()].filter(Boolean).join('\n');
    return { ...data, input_kind: 'text', list_text: list };
  }
  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    if (busy) return;
    const alertNode = $('[data-quote-alert]');
    alertAt(alertNode, '');
    if (!state.raw && !box.value.trim() && !state.rows.some((row) => row.article)) { openEntry(); return fail('Добавьте список: вставьте артикулы или загрузите файл.'); }
    if (state.raw && box.value.trim()) { openEntry(); return fail('Нажмите «Проверить список» или очистите поле: сейчас к заявке приложен файл.'); }
    if (!valid()) return;
    const started = Date.now();
    busy = true; work.inert = true; submit.textContent = 'Отправляем…';
    let problem = '';
    try {
      const data = await payload();
      if (data.list_text && new TextEncoder().encode(data.list_text).byteLength > 1048576) throw new Error('Список слишком большой. Загрузите его файлом.');
      const hash = [...new Uint8Array(await crypto.subtle.digest('SHA-256', new TextEncoder().encode(JSON.stringify(data))))].map((byte) => byte.toString(16).padStart(2, '0')).join('');
      // Another tab can receive its receipt while this one is still reading a file.
      // An explicit new submission started after confirmation gets its own key.
      const last = recall(PENDING);
      const key = await withAttempts('quote', (attempts) => {
        for (const [digest, record] of attempts) {
          if (record.completed && record.completed < started - 60000) attempts.delete(digest);
        }
        const record = attempts.get(hash);
        if (last.fingerprint === hash && last.key) {
          if (!record) attempts.set(hash, { key: last.key });
          return last.key;
        }
        if (record && (!record.completed || started <= record.completed)) return record.key;
        const key = crypto.randomUUID();
        attempts.set(hash, { key });
        return key;
      });
      remember(PENDING, { fingerprint: hash, key });
      const response = await fetch('/api/quote', { method: 'POST', signal: AbortSignal.timeout(30000), headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ request_key: key, ...data }) });
      const answer = await response.json().catch(() => null);
      if (!response.ok) throw new Error(answer?.message || answer?.error || 'Не удалось отправить заявку. Повторите попытку.');
      if (!/^СМТ-[1-9][0-9]*$/.test(answer?.number) || typeof answer?.id !== 'string' || !/^[a-f0-9-]{36}$/i.test(answer.id)) throw new Error('Подтверждение не получено. Отправьте ещё раз: дубль не создастся.');
      await withAttempts('quote', (attempts) => {
        const record = attempts.get(hash);
        if (record?.key === key) record.completed = Date.now();
      });
      reportSent('quote', data.input_kind === 'file' ? ['quote_sent', 'file_sent'] : ['quote_sent'], { form: 'quote', input: data.input_kind });
      done(answer.number, Boolean(data.email));
    } catch (error) {
      problem = ['TimeoutError', 'AbortError'].includes(error?.name) ? 'Сайт отвечает слишком долго. Отправьте ещё раз: дубль не создастся.'
        : error instanceof TypeError ? 'Нет связи с сайтом. Проверьте соединение и отправьте ещё раз: дубль не создастся.' : error.message;
    }
    busy = false; work.inert = false; submit.textContent = 'Получить расценку';
    if (problem) alertAt(alertNode, problem);
  });
  function done(id, email) {
    // Drop references before a late list-check can save the submitted draft again.
    state.rows = [];
    state.source = null;
    form.reset();
    for (const key of [DRAFT, PENDING]) {
      memory.delete(key);
      try { sessionStorage.removeItem(key); } catch { /* Storage may be disabled. */ }
    }
    form.innerHTML = `<h2 tabindex="-1">Заявка принята</h2><p>Номер: <b>${esc(id)}</b></p><ul><li>Менеджер проверит наличие, цены и сроки поставки.</li><li>В рабочее время мы свяжемся с вами по телефону${email ? ' или электронной почте' : ''}.</li></ul><button class="item-btn" type="button" data-again>Отправить другой список</button>`;
    $('.list-main').inert = true;
    setTimeout(() => { form.querySelector('h2').focus({ preventScroll: true }); form.scrollIntoView({ block: 'nearest' }); });
  }

  // ——— Start: the draft of this tab, then the article from the address ———
  const draft = recall(DRAFT);
  for (const name of FIELDS) if (typeof draft[name] === 'string') field(name).value = draft[name];
  const kept = (Array.isArray(draft.list) ? draft.list : []).filter((row) => typeof row?.article === 'string' && articleKey(row.article)).slice(0, MAX_ROWS)
    .map((row) => makeRow({ article: row.article, quantity: Number(row.quantity) || 1, note: String(row.note || ''), chosen: String(row.chosen || '') }));
  box.value = typeof draft.pending === 'string' ? draft.pending : typeof draft.text === 'string' ? draft.text : '';
  const url = new URL(location.href), article = url.searchParams.get('article')?.trim().slice(0, 128);
  if (article && articleKey(article)) {
    if (!kept.some((row) => articleKey(row.article) === articleKey(article)) && kept.length < MAX_ROWS) kept.push(makeRow({ article, quantity: 1 }));
    url.searchParams.delete('article');
    history.replaceState(history.state, '', url);
  }
  if (kept.length) state = { ...state, rows: kept, source: { label: draft.label || 'Ваш список', file: null, table: null, map: { width: 0 } } };
  $('[data-list-loading]')?.remove();
  for (const control of root.querySelectorAll('[disabled]')) control.disabled = false;
  draw();
  if (box.value && kept.length) entry.hidden = false;
  if (draft.raw && !kept.length) fail(`Выберите файл «${draft.raw}» заново: после обновления страницы браузер его не хранит.`);
  verify(kept);
}

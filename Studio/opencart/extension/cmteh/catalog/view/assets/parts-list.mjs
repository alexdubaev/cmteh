import { mergeCart, selectedLine, withCartWrite } from "./cart.mjs?v=20261117-2";
import { inspectText, inspectFile, labels } from "./request-import.mjs?v=20261211-1";
import { pageUrl, reportSent } from "./tracking.mjs?v=20261211-1";

const initialized = new WeakMap();
export function setupPartsList(root, { prefill = new URLSearchParams(location.search).get('article') } = {}) {
  if (initialized.has(root)) return initialized.get(root);
  const text = root.querySelector('#parts-list-text');
  const upload = root.querySelector('#parts-list-file');
  const modes = [...root.querySelectorAll('[name=list-source]')];
  const form = root.querySelector('[data-quote-form]');
  const check = root.querySelector('[data-check-list]');
  const submit = form.querySelector('[type=submit]');
  const results = root.querySelector('[data-list-results]');
  const diagnostics = root.querySelector('[data-list-diagnostics]');
  const draftKey = 'smtechno-quote-draft';
  const pendingKey = 'smtechno-quote-pending';
  const fields = ['name', 'phone', 'email', 'message'];
  const consent = form.elements.namedItem('consent');
  const consentError = form.querySelector('#quote-consent-error');
  const consentMessage = 'Отметьте согласие на обработку персональных данных.';
  function showConsentError(value) {
    if (!consent || !consentError) return;
    consentError.textContent = value; consentError.hidden = !value; consent.setAttribute('aria-invalid', String(Boolean(value)));
  }
  consent?.addEventListener('change', () => showConsentError(''));
  // Own messages (the form has novalidate): the same rules and wording as the cart form.
  function fieldMessage(name, value) {
    const input = form.elements.namedItem(name);
    const error = form.querySelector('#quote-' + name + '-error');
    input.setAttribute('aria-invalid', String(Boolean(value)));
    if (error) { error.textContent = value; error.hidden = !value; }
  }
  function validate() {
    const contact = readFields();
    const problems = [];
    const name = contact.name.trim();
    const digits = contact.phone.replace(/\D/g, '');
    if (!name) problems.push(['name', 'Заполните это поле.']);
    else if ([...name].length < 2) problems.push(['name', 'Введите не менее двух символов.']);
    if (!contact.phone.trim()) problems.push(['phone', 'Заполните это поле.']);
    else if (digits.length < 7 || digits.length > 15 || !/^[+\d().\s-]+$/.test(contact.phone)) problems.push(['phone', 'Укажите корректный телефон.']);
    if (contact.email.trim() && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(contact.email.trim())) problems.push(['email', 'Укажите корректный email.']);
    for (const field of fields) fieldMessage(field, problems.find(([key]) => key === field)?.[1] || '');
    showConsentError(consent && !consent.checked ? consentMessage : '');
    const first = problems.length ? form.elements.namedItem(problems[0][0]) : consent && !consent.checked ? consent : null;
    first?.focus();
    return !first;
  }
  let busy = false;
  let checking;
  let rows = [];
  let page = 0;
  const fallback = new Map();
  const get = (key) => { try { return JSON.parse((fallback.has(key) ? fallback.get(key) : sessionStorage.getItem(key)) || '{}'); } catch { return {}; } };
  const put = (key, value) => {
    const serialized = JSON.stringify(value);
    fallback.set(key, serialized);
    try { sessionStorage.setItem(key, serialized); } catch { /* This tab's copy remains authoritative. */ }
  };
  const mode = () => modes.find((radio) => radio.checked).value;
  const readFields = () => Object.fromEntries(fields.map((name) => [name, form.elements.namedItem(name).value]));
  function message(selector, value, error = false) {
    const node = root.querySelector(selector);
    node.hidden = !value;
    node.textContent = value;
    node.setAttribute('role', error ? 'alert' : 'status');
    node.classList.toggle('error', error);
    node.classList.remove('form-success');
  }
  function saveDraft() {
    put(draftKey, { ...readFields(), text: text.value, input_kind: mode(), filename: upload.files?.[0]?.name || '' });
  }
  function syncMode() {
    root.querySelector('[data-source-text]').hidden = mode() !== 'text';
    root.querySelector('[data-source-file]').hidden = mode() !== 'file';
  }
  const draft = get(draftKey);
  let suggestedText = prefill || '';
  text.value = typeof draft.text === 'string' ? draft.text : suggestedText;
  for (const field of fields) if (typeof draft[field] === 'string') form.elements.namedItem(field).value = draft[field];
  if (draft.input_kind === 'file') {
    modes[1].checked = true;
    if (draft.filename) root.querySelector('[data-file-note]').textContent = 'Выберите файл «' + draft.filename + '» заново: файлы не сохраняются в браузере.';
  }
  syncMode();
  const quoteDetails = root.querySelector('#quote-details');
  if (fields.some((field) => form.elements.namedItem(field).value)) quoteDetails.open = true;
  for (const link of root.querySelectorAll('[data-open-quote]')) link.addEventListener('click', (event) => {
    event.preventDefault();
    quoteDetails.open = true;
    form.elements.namedItem('name').focus();
  });
  root.querySelector('[data-edit-list]').addEventListener('click', (event) => {
    event.preventDefault();
    const input = mode() === 'file' ? upload : text;
    input.focus({ preventScroll: true });
    // Center the whole control, rather than WebKit's last-line caret scroll.
    input.scrollIntoView({ block: 'center', behavior: 'instant' });
  });
  function revealResults() {
    if (!results.getClientRects().length) return;
    root.querySelector('#list-results-title').focus({ preventScroll: true });
    results.scrollIntoView({ block: 'start', behavior: 'instant' });
  }
  function syncCheck() {
    check.disabled = busy || Boolean(checking);
    check.textContent = checking ? 'Проверяем…' : 'Проверить наличие';
    results.setAttribute('aria-busy', String(Boolean(checking)));
  }
  function clearCheck() {
    checking?.abort();
    checking = undefined;
    syncCheck();
    results.hidden = true;
    diagnostics.hidden = true;
    diagnostics.replaceChildren();
    message('[data-list-message]', '');
  }
  function changed() {
    clearCheck();
    saveDraft();
  }
  function updatePrefill(value) {
    const next = value || '';
    if (next === suggestedText || busy || checking || mode() !== 'text'
        || text.value !== suggestedText || typeof get(draftKey).text === 'string') return;
    suggestedText = next;
    text.value = next;
    clearCheck();
  }
  text.addEventListener('input', changed);
  for (const radio of modes) radio.addEventListener('change', () => { syncMode(); changed(); });
  upload.addEventListener('change', () => {
    modes[1].checked = true; syncMode();
    const note = root.querySelector('[data-file-note]');
    let rejected = '';
    if (upload.files?.[0]) { try { sourceFile(); } catch (error) { rejected = error.message; upload.value = ''; } }
    changed();
    note.classList.toggle('error', Boolean(rejected));
    note.setAttribute('role', rejected ? 'alert' : 'status');
    note.textContent = rejected || (upload.files?.[0] ? 'Выбран оригинал: ' + upload.files[0].name + '. При расценке отправится этот файл.' : 'После обновления страницы файл нужно выбрать заново.');
  });
  form.addEventListener('input', (event) => { if (fields.includes(event.target.name)) fieldMessage(event.target.name, ''); saveDraft(); });
  function sourceFile() {
    const file = upload.files?.[0];
    if (!file) throw new Error('Выберите файл списка. После обновления страницы его нужно выбрать заново.');
    if (file.size > 5 * 1024 * 1024) throw new Error('Выберите файл до 5 МБ.');
    if (!/\.(xlsx|csv|txt|pdf|jpe?g|png|webp|heic|heif)$/i.test(file.name)) throw new Error('Поддерживаются XLSX, CSV, TXT, PDF и фотографии JPG, PNG, WebP, HEIC/HEIF.');
    return file;
  }
  check.addEventListener('click', async () => {
    if (checking || busy) return;
    const request = new AbortController();
    checking = request;
    syncCheck();
    diagnostics.hidden = true;
    message('[data-list-message]', 'Проверяем список…');
    try {
      const parsed = mode() === 'file' ? await inspectFile(sourceFile()) : inspectText(text.value);
      if (checking !== request) return;
      if (parsed.truncated || parsed.items.length > 1000) throw new Error('Для одной проверки нужно не более 1000 позиций. Исходный файл можно отправить на расценку.');
      diagnostics.replaceChildren(...parsed.problems.map((problem) => node('li', 'Строка ' + problem.row + ': ' + problem.reasons.map((reason) => labels[reason]).join(' '))));
      if (parsed.count > parsed.problems.length) diagnostics.append(node('li', 'Всего строк с замечаниями: ' + parsed.count + '. Проверьте исходный список.'));
      diagnostics.hidden = !parsed.count;
      if (!parsed.items.length) throw new Error('Введите хотя бы один артикул или выберите таблицу.');
      const response = await fetch('/api/list-check', { method: 'POST', signal: request.signal, headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ rows: parsed.items.map(({ article, quantity }) => ({ article, quantity })) }) });
      const data = await response.json().catch(() => null);
      if (checking !== request) return;
      if (!response.ok) throw new Error(data?.error || 'Не удалось проверить наличие. Повторите проверку.');
      if (!Array.isArray(data?.rows) || data.rows.length !== parsed.items.length) throw new Error('Получен неполный ответ. Повторите проверку.');
      rows = data.rows; page = 0; render(); results.hidden = false;
      root.querySelector('[data-result-count]').textContent = 'Проверено строк: ' + rows.length;
      const found = rows.filter((row) => row.products.length).length;
      root.querySelector('[data-result-summary]').textContent = 'С предложениями: ' + found + ' · Без предложений: ' + (rows.length - found) + (data.partial ? '. Показана часть предложений. Для полного расчёта отправьте список.' : '');
      message('[data-list-message]', '');
    } catch (error) {
      if (checking === request) message('[data-list-message]', error.message || 'Не удалось проверить список. Повторите попытку.', true);
      return;
    } finally {
      if (checking === request) {
        checking = undefined;
        syncCheck();
      }
    }
    revealResults();
  });
  function render() {
    root.querySelector('[data-result-rows]').replaceChildren(...rows.slice(page * 50, (page + 1) * 50).map((row) => {
      const card = node('article', '', 'list-result panel'); card.dataset.resultRow = '';
      const heading = node('div', '', 'list-result-heading');
      heading.append(node('h3', (row.index + 1) + '. ' + row.article), node('span', row.quantity + ' шт.')); card.append(heading);
      if (!row.products.length) card.append(node('p', row.more_matches ? 'Для ручной проверки оставьте эту строку в заявке.' : 'В каталоге не найдено'));
      else {
        if (row.status === 'ambiguous') card.append(node('p', 'Найдено несколько предложений. Выберите нужный товар.'));
        for (const product of row.products) {
          const offer = node('div', '', 'list-offer');
          const info = node('div');
          const link = node('a', product.title); link.href = '/product/' + encodeURIComponent(product.slug);
          info.append(node('strong', product.brand || 'Бренд не указан'), link, node('span', product.sku), node('small', { in_stock: 'В наличии', on_request: 'Под заказ', out_of_stock: 'Нет в наличии' }[product.availability_status] || 'Наличие по запросу'));
          const action = node('div', '', 'list-offer-action');
          const choices = product.inventory_managed ? product.offers : [null];
          for (const choice of choices) {
            const group = node('div', '', 'list-warehouse-choice');
            if (choice) group.append(node('strong', choice.warehouse.name + (choice.warehouse.city ? ', ' + choice.warehouse.city : '')),
              node('span', (choice.price === null ? 'Цена по запросу' : choice.price.replace('.', ',') + ' ₽') + ' · ' + (choice.delivery_term || 'Срок по запросу')));
            const button = node('button', 'В корзину', 'button secondary'); button.type = 'button';
            if (choice && choice.availability_status !== 'in_stock') { button.disabled = true; button.textContent = 'Нет в наличии'; }
            const feedback = node('span', '', 'list-add-feedback'); feedback.setAttribute('role', 'status');
            button.addEventListener('click', async () => {
              const line = choice ? selectedLine(product, choice, row.quantity) : { article: product.sku, productId: product.id, brand: product.brand, title: product.title, quantity: row.quantity };
              const result = await withCartWrite(() => mergeCart([line]));
              if (!result.requiresReview && !result.overflow) window.cmtehGoal?.('add_to_cart');
              feedback.textContent = result.requiresReview ? 'Условия изменились. Проверьте выбранную строку в корзине.' : result.overflow ? 'Корзина заполнена: максимум 100 позиций.' : !result.persisted ? 'Сохранено в этой вкладке. Не закрывайте её до отправки.' : 'Добавлено: ' + row.quantity + ' шт.';
            });
            group.append(button, feedback); action.append(group);
          }
          if (product.inventory_managed && !choices.length) action.append(node('span', 'Отправьте заявку для расчёта'));
          offer.append(info, action); card.append(offer);
        }
      }
      if (row.more_matches) card.append(node('p', 'Чтобы получить все предложения, отправьте список.'));
      return card;
    }));
    root.querySelector('[data-results-page]').textContent = (page + 1) + ' / ' + Math.ceil(rows.length / 50);
    root.querySelector('[data-results-prev]').disabled = page === 0;
    root.querySelector('[data-results-next]').disabled = (page + 1) * 50 >= rows.length;
  }
  for (const [selector, delta] of [['[data-results-prev]', -1], ['[data-results-next]', 1]]) root.querySelector(selector).addEventListener('click', () => { page += delta; render(); revealResults(); });
  function showQuoteSuccess(id, withEmail) {
    const box = root.querySelector('[data-quote-message]');
    const steps = node('ol', '', 'form-success-steps');
    for (const text of ['Менеджер проверит список и подготовит ответ с ценой, наличием и сроком.',
      'Ответ придёт по телефону или email, которые вы указали. Менеджер свяжется с вами в рабочее время.',
      ...(withEmail ? ['Подтверждение отправляем на указанный email.'] : [])]) steps.append(node('li', text));
    const title = node('p', '', 'form-success-title'); title.append(node('strong', 'Расценка принята'));
    box.replaceChildren(title, node('p', 'Номер: ' + id, 'form-success-number'), steps);
    box.hidden = false; box.setAttribute('role', 'status'); box.classList.remove('error'); box.classList.add('form-success');
  }
  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    if (busy) return;
    const contact = readFields();
    if (!validate()) return;
    const sending = new AbortController();
    busy = true; submit.disabled = true; check.disabled = true; submit.textContent = 'Отправляем…';
    for (const input of [text, upload, ...modes, ...fields.map((field) => form.elements.namedItem(field))]) input.disabled = true;
    message('[data-quote-message]', '');
    try {
      const payload = { ...contact, page_url: pageUrl(), input_kind: mode(), consent: Boolean(consent?.checked) };
      if (payload.input_kind === 'text') {
        if (!text.value.trim()) throw new Error('Введите исходный список.');
        if (new TextEncoder().encode(text.value).byteLength > 1048576) throw new Error('Текст для расценки должен быть до 1 МБ.');
        payload.list_text = text.value;
      } else {
        const file = sourceFile();
        const bytes = new Uint8Array(await file.arrayBuffer());
        let binary = '';
        for (let offset = 0; offset < bytes.length; offset += 32768) binary += String.fromCharCode(...bytes.subarray(offset, offset + 32768));
        payload.file = { filename: file.name, data_base64: btoa(binary) };
      }
      const hash = [...new Uint8Array(await crypto.subtle.digest('SHA-256', new TextEncoder().encode(JSON.stringify(payload))))].map((value) => value.toString(16).padStart(2, '0')).join('');
      const previous = get(pendingKey);
      const key = previous.fingerprint === hash && /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i.test(previous.key) ? previous.key : crypto.randomUUID();
      put(pendingKey, { fingerprint: hash, key });
      // EN-14: a stuck request must end with a message; a repeated click reuses the same key, so no duplicate is created.
      const timer = setTimeout(() => sending.abort(), 30000);
      let response;
      try { response = await fetch('/api/quote', { method: 'POST', signal: sending.signal, headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ request_key: key, ...payload }) }); }
      finally { clearTimeout(timer); }
      const data = await response.json().catch(() => null);
      if (!response.ok) {
        if (data?.error === 'consent_required') showConsentError(data.message || consentMessage);
        throw new Error(data?.message || data?.error || 'Не удалось отправить расценку. Повторите попытку.');
      }
      if (!/^СМТ-[1-9][0-9]*$/.test(data?.number) || typeof data?.id !== 'string' || !/^[a-f0-9-]{36}$/i.test(data.id) || typeof data.replayed !== 'boolean') throw new Error('Подтверждение не получено. Повторите отправку с тем же списком.');
      // Keep the accepted immutable key: another click of the same content is a replay.
      reportSent('quote', payload.input_kind === 'file' ? ['quote_sent', 'file_sent'] : ['quote_sent'], { form: 'quote', input: payload.input_kind });
      showQuoteSuccess(data.number, Boolean(contact.email.trim()));
    } catch (error) {
      const text = error?.name === 'AbortError' ? 'Сайт отвечает слишком долго. Нажмите «Отправить на расценку» ещё раз: повторная отправка того же списка не создаст дубль.'
        : error instanceof TypeError ? 'Нет связи с сайтом. Проверьте соединение и отправьте ещё раз: дубль не создастся.'
        : error.message || 'Подтверждение не получено. Повторите отправку с тем же списком.';
      message('[data-quote-message]', text, true);
    }
    finally {
      busy = false; submit.disabled = false; syncCheck(); submit.textContent = 'Отправить на расценку';
      for (const input of [text, upload, ...modes, ...fields.map((field) => form.elements.namedItem(field))]) input.disabled = false;
    }
  });
  check.disabled = false; submit.disabled = false; root.querySelector('[data-list-preparing]').hidden = true;
  initialized.set(root, updatePrefill);
  return updatePrefill;
}
const root = document.querySelector('[data-parts-list]');
if (root) setupPartsList(root);
function node(tag, text = '', className = '') { const element = document.createElement(tag); element.textContent = text; element.className = className; return element; }

import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { resolve } from 'node:path';

const base = new URL(process.env.CMTEH_BROWSER_BASE);
assert.equal(base.protocol, 'http:');
assert.ok(['127.0.0.1', 'localhost', '[::1]'].includes(base.hostname) && !base.username && !base.password);
const tooling = process.env.CMTEH_BROWSER_TOOLING;
const require = createRequire(tooling ? resolve(tooling, 'package.json') : import.meta.url);
const { chromium, expect } = require('@playwright/test');
const browser = await chromium.launch();
const context = await browser.newContext({ baseURL: base.href });
const read = page => page.evaluate(() => JSON.parse(localStorage.getItem('smtechno-request') || '[]')
  .map(({ article, quantity }) => ({ article, quantity })));

async function holdCart(page) {
  await page.evaluate(() => new Promise(acquired => {
    navigator.locks.request('smtechno-cart-write', () => new Promise(release => {
      window.releaseCart = release;
      acquired();
    }));
  }));
  return () => page.evaluate(() => window.releaseCart());
}

try {
  const first = await context.newPage();
  const second = await context.newPage();
  const product = '/product/jd-re568158';
  await Promise.all([first.goto(product), second.goto(product)]);

  const releaseAdditions = await holdCart(first);
  try {
    await Promise.all([first, second].map(async page => {
      await page.locator('[data-add-article="RE568158"]').first().click();
    }));
    assert.deepEqual(await read(first), [], 'Each tab must queue its action behind the open cart write.');
  } finally {
    await releaseAdditions();
  }
  await expect.poll(() => read(first)).toEqual([{ article: 'RE568158', quantity: 2 }]);
  console.log('PASS simultaneous additions from two tabs preserve both quantities');

  await first.evaluate(() => localStorage.setItem('smtechno-warehouse-request-v1', '{unreadable'));
  await first.reload();
  await first.locator('[data-add-article="RE568158"]').first().click();
  await expect.poll(() => read(second)).toEqual([{ article: 'RE568158', quantity: 3 }]);
  console.log('PASS an unreadable warehouse cart does not discard or disable persistence for the valid cart');

  await first.goto('/request');
  const form = first.locator('form[data-lead="request"]');
  await form.getByLabel('Контактное лицо').fill('Проверка количества');
  await form.getByLabel('Телефон').fill('+70000000000');
  await form.locator('[name=consent]').check();
  await second.goto('/request');
  const other = second.locator('form[data-lead="request"]');
  await other.getByLabel('Контактное лицо').fill('Проверка количества');
  await other.getByLabel('Телефон').fill('+70000000000');
  await other.locator('[name=consent]').check();
  const submissions = [];
  let releasePost;
  const pending = new Promise(resolve => { releasePost = resolve; });
  await context.route('**/api/lead', async route => {
    submissions.push(route.request().postDataJSON());
    if (submissions.length === 1) {
      await pending;
      return route.abort('failed');
    }
    if (submissions.length === 2 || submissions.length > 3) return route.abort('failed');
    return route.fulfill({ json: { id: 'synthetic-cart', replayed: true, number: 'СМТ-123', terms_changed: true } });
  });
  const sent = first.waitForRequest(request => new URL(request.url()).pathname === '/api/lead' && request.method() === 'POST');
  const releaseQuantity = await holdCart(second);
  try {
    await first.getByRole('button', { name: 'Увеличить количество RE568158' }).click();
    await form.getByRole('button', { name: 'Отправить заявку' }).click();
  } finally {
    await releaseQuantity();
  }
  assert.equal((await sent).postDataJSON().request_items[0].quantity, 4,
    'A submission after a queued increment must send the new quantity.');
  console.log('PASS RFQ sends the cart after its queued quantity update');
  const submitOther = other.getByRole('button', { name: 'Отправить заявку' });
  try {
    await submitOther.click();
    await other.getByText(/уже отправляется в другой вкладке/).waitFor();
    assert.equal(submissions.length, 1, 'Only one tab can submit a cart at a time.');
  } finally {
    releasePost();
  }
  await form.locator('[data-lead-result][role="alert"]').waitFor();
  await other.getByLabel('Телефон').fill('+70000000001');
  await submitOther.click();
  await other.locator('[data-lead-result][role="alert"]').waitFor();
  assert.notEqual(submissions[0].request_key, submissions[1].request_key);
  await other.getByLabel('Телефон').fill('+70000000000');
  await submitOther.click();
  await other.getByText(/Цена или наличие изменились/).waitFor();
  assert.equal(submissions.length, 3);
  assert.equal(submissions[0].request_key, submissions[2].request_key);
  assert.deepEqual(await read(first), []);
  console.log('PASS lost receipts retain independent keys across contact changes and tabs');

  await first.goto(product);
  await first.locator('[data-add-article="RE568158"]').first().click();
  await expect.poll(() => read(first)).toEqual([{ article: 'RE568158', quantity: 1 }]);
  await Promise.all([first, second].map(async (page) => {
    await page.goto('/request');
    await page.evaluate(() => Object.defineProperty(navigator, 'locks', { value: undefined }));
    const request = page.locator('form[data-lead="request"]');
    await request.getByLabel('Контактное лицо').fill('Без Web Locks');
    await request.getByLabel('Телефон').fill('+70000000000');
    await request.locator('[name=consent]').check();
  }));
  await Promise.all([form, other].map(async request => {
    await request.getByRole('button', { name: 'Отправить заявку' }).click();
    await request.locator('[data-lead-result][role="alert"]').waitFor();
  }));
  assert.equal(submissions.length, 5);
  assert.equal(submissions[3].request_key, submissions[4].request_key);
  console.log('PASS two tabs without Web Locks allocate the same key atomically');

  const quotes = [];
  let loseReceipt = true;
  await context.route('**/api/quote', route => {
    quotes.push(route.request().postDataJSON());
    if (loseReceipt) return route.abort('failed');
    return route.fulfill({ json: { id: '659ac372-ee39-4eb6-abfc-43de44925a01', number: 'СМТ-124', replayed: true } });
  });
  const sendQuote = async page => {
    await page.locator('[data-quote] button[type=submit]').click();
    await page.locator(loseReceipt ? '[data-quote-alert]:visible' : '[data-again]').waitFor();
  };
  for (const kind of ['text', 'file']) {
    const fillQuote = async page => {
      await page.goto('/parts-list');
      await page.locator('#list-text:enabled').waitFor();
      await page.evaluate(() => Object.defineProperty(navigator, 'locks', { value: undefined }));
      if (kind === 'file') {
        await page.locator('#list-file').setInputFiles({ name: 'parts.csv', mimeType: 'text/csv', buffer: Buffer.from('RE568158;2\n') });
        await page.locator('.list-table tbody tr').first().waitFor();
      } else await page.locator('#list-text').fill('RE568158;2');
      const quote = page.locator('[data-quote]');
      await quote.locator('[name=name]').fill('Проверка расценки');
      await quote.locator('[name=phone]').fill('+70000000000');
      await quote.locator('[name=consent]').check();
    };
    const start = quotes.length;
    loseReceipt = true;
    await Promise.all([first, second].map(fillQuote));
    await Promise.all([first, second].map(sendQuote));
    loseReceipt = false;
    await sendQuote(first);
    await sendQuote(second);
    assert.equal(quotes.length, start + 4);
    assert.equal(quotes[start].input_kind, kind);
    assert.equal(new Set(quotes.slice(start).map(x => x.request_key)).size, 1);
    await first.reload();
    await first.locator('#list-text:enabled').waitFor();
    assert.equal(await first.locator('[data-quote] [name=name]').inputValue(), '');
    await fillQuote(first);
    await sendQuote(first);
    assert.notEqual(quotes.at(-1).request_key, quotes[start].request_key);
    console.log('PASS two-tab quote, retry, draft cleanup and new submission:', kind);
  }
} finally {
  await browser.close();
}

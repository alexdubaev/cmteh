import { inspectRows } from '../request-import.mjs?v=20261222-1';

// Finds the article, quantity and name columns of a pasted or uploaded table.
const NAMES = {
  article: /^(артикул|арт\b|арт\.|sku|article|part|oem|катал|номер|код)/i,
  quantity: /^(кол|qty|quantity|шт|потребн)/i,
  name: /^(наимен|назван|описан|детал|запчаст|товар|name|title|descr)/i,
};
const text = (cell) => String(cell ?? '').trim();
const isCount = (value) => /^\d{1,6}$/.test(value) && Number(value) > 0;
const quantityOf = (cell) => text(cell).replace(/\s*(?:шт|штук[аи]?|pcs?|ед|компл)\.?$/iu, '').replace(/(\d)[\s\u00a0](?=\d{3}(?:\D|$))/gu, '$1');

function articleWeight(value) {
  if (!/\d/.test(value) || value.length > 40 || /[а-яё]{3,}/i.test(value) || value.split(/\s+/).length > 3) return 0;
  const size = value.replace(/[^\p{L}\d]/gu, '').length;
  if (/\p{L}|-/u.test(value)) return size >= 3 ? 1 : 0;
  return size >= 5 ? 0.8 : size === 4 ? 0.2 : 0;
}

export function guessColumns(rows) {
  const width = Math.min(26, rows.reduce((most, { cells }) => Math.max(most, cells?.length ?? 0), 0));
  const columns = [...Array(width).keys()];
  const found = { article: -1, quantity: -1, name: -1 };
  let skip = 0;
  for (const [index, { cells }] of rows.slice(0, 15).entries()) {
    const match = (kind) => columns.find((column) => { const value = text(cells?.[column]); return value.length < 40 && !/\d/.test(value) && NAMES[kind].test(value); }) ?? -1;
    const article = match('article'), quantity = match('quantity');
    if (article < 0 && quantity < 0) continue;
    Object.assign(found, { article, quantity, name: match('name') });
    skip = index + 1;
    break;
  }
  const sample = rows.slice(skip, skip + 200);
  const values = columns.map((column) => sample.map(({ cells }) => text(cells?.[column])).filter(Boolean));
  if (found.article < 0) {
    const weights = values.map((list) => list.reduce((sum, value) => sum + articleWeight(value), 0));
    found.article = Math.max(0, weights.indexOf(Math.max(...weights)));
  }
  if (found.quantity < 0) {
    const middle = (list) => list.map((value) => Number(quantityOf(value))).sort((a, b) => a - b)[list.length >> 1];
    const numbered = (list) => list.length > 2 && list.every((value, index) => Number(value) === Number(list[0]) + index);
    found.quantity = columns.filter((column) => column !== found.article && values[column].length * 2 >= values[found.article].length
      && values[column].every((value) => isCount(quantityOf(value)) || /^\d+[.,]0+$/.test(value))
      && !(column < found.article && numbered(values[column])))
      .sort((a, b) => middle(values[a]) - middle(values[b]))[0] ?? -1;
  }
  if (found.name < 0) {
    const words = values.map((list, column) => column === found.article ? 0 : list.filter((value) => /\p{L}{3,}/u.test(value)).length);
    const best = Math.max(0, ...words);
    if (best * 2 > sample.length) found.name = words.indexOf(best);
  }
  return { ...found, skip, width };
}

// The same checks as for a plain two-column list, plus the name from the source.
export function readTable(rows, map) {
  const source = rows.slice(map.skip);
  const names = new Map();
  const parsed = inspectRows(source.map(({ row, cells, invalid }) => {
    if (invalid) return { row, invalid };
    const article = text(cells[map.article]).replace(/[\x00-\x1f\x7f]+/g, ' ');
    if (map.name >= 0 && map.name !== map.article) names.set(row, text(cells[map.name]).replace(/\s+/g, ' ').slice(0, 160));
    if (!article) return { row, cells: ['', cells.some(text) ? 'x' : ''] };
    return { row, cells: map.quantity < 0 ? [article] : [article, quantityOf(cells[map.quantity])] };
  }));
  return { ...parsed, items: parsed.items.map(({ article, quantity, row }) => ({ article, quantity, note: names.get(row) || '' })) };
}

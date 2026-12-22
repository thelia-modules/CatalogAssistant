import { createHash } from 'node:crypto';
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import * as path from 'node:path';
import { expect, test, type Page } from '@playwright/test';
import { loginAdmin, quote, sql } from './helpers';

/**
 * Prepares the human check of imported product sheets, without writing anything in the shop.
 *
 *   SHEET_CHECK_FILE=/path/sheets.json SHEET_CHECK_OUTPUT=/path/output npx playwright test sheet-check.spec.ts
 *
 * The input is a list of {supplier, reference, source: {column: value}, expected: {price, reference, category?}}.
 * The price is compared with the price excluding tax shown by the back office. Each product is opened by its
 * reference; reference and price are compared here, the category and the features are left to the person who reads
 * the page written in the output folder (index.html by default next to the input file, in "sheet-check").
 *
 * The sheets are read in the default language of the shop, or in the one named by SHEET_CHECK_LOCALE (e.g. fr_FR).
 * The database of the shop is read (MYSQL_COMMAND, DDEV by default) to find that language, the features (the back
 * office only shows those of a template) and the names of categories that are not translated into the language of the
 * administrator.
 */
type Sheet = {
  supplier: string;
  reference: string;
  source: Record<string, unknown>;
  expected: { price: number | string; reference: string; category?: string };
};

type Found = {
  title: string;
  reference: string;
  price: string;
  category: string;
  chapo: string;
  description: string;
  features: { name: string; value: string }[];
  captures: string[];
};

type Result = { sheet: Sheet; found: Found | null; referenceOk: boolean; priceOk: boolean; error: string | null };

const INPUT = process.env.SHEET_CHECK_FILE ?? '';

test.describe('sheet check', () => {
  test.skip('' === INPUT, 'SHEET_CHECK_FILE names no list of sheets');

  test('prepares the page a person reads to check the imported sheets', async ({ page }) => {
    const input = readFileSync(INPUT, 'utf8');
    const sheets = JSON.parse(input) as Sheet[];
    expect(Array.isArray(sheets) && sheets.length > 0, 'the input is a non empty list of sheets').toBe(true);
    test.setTimeout(60_000 + sheets.length * 60_000);

    const output = path.resolve(process.env.SHEET_CHECK_OUTPUT ?? path.join(path.dirname(INPUT), 'sheet-check'));
    mkdirSync(output, { recursive: true });

    await loginAdmin(page);
    // Nothing is written in the shop: once signed in, only reads go through.
    await page.route('**/*', (route) => (['GET', 'HEAD'].includes(route.request().method()) ? route.continue() : route.abort()));

    const results: Result[] = [];
    const language = await languageOfTheSheets();

    for (const sheet of sheets) {
      results.push(await check(page, sheet, language));
    }

    const report = path.join(output, 'index.html');
    writeFileSync(report, render(results, createHash('sha256').update(input).digest('hex').slice(0, 16)), 'utf8');
    console.log(`Sheet check page: ${report}`);

    const failures = results.flatMap((result) => {
      const name = `${result.sheet.supplier} ${result.sheet.reference}`;

      if (null !== result.error) return [`${name}: ${result.error}`];

      return [
        ...(result.referenceOk ? [] : [`${name}: wrong reference`]),
        ...(result.priceOk ? [] : [`${name}: wrong price, expected ${result.sheet.expected.price}, read ${result.found?.price}`]),
      ];
    });

    expect(failures, `see ${report}`).toEqual([]);
  });
});

type Language = { id: string; locale: string };

async function languageOfTheSheets(): Promise<Language> {
  const locale = process.env.SHEET_CHECK_LOCALE;
  const condition = locale ? `locale = ${quote(locale)}` : 'by_default = 1';
  const [id, found] = (await sql(`SELECT id, locale FROM lang WHERE ${condition} LIMIT 1;`)).split('\t');
  expect(found, `the shop has no language ${locale}`).toBeTruthy();

  return { id, locale: found };
}

/** Every feature stored on the product: the back office only shows those of its template. */
async function storedFeatures(productId: string, locale: string): Promise<Found['features']> {
  const rows = await sql(`SELECT COALESCE(f.title, CONCAT('#', p.feature_id)),
      REPLACE(REPLACE(COALESCE(v.title, p.free_text_value, CONCAT('#', p.feature_av_id), ''), '\\n', ' '), '\\t', ' ')
    FROM feature_product p
    LEFT JOIN feature_i18n f ON f.id = p.feature_id AND f.locale = ${quote(locale)}
    LEFT JOIN feature_av_i18n v ON v.id = p.feature_av_id AND v.locale = ${quote(locale)}
    WHERE p.product_id = ${Number(productId)}
    ORDER BY p.feature_id, p.position;`);

  return rows
    .split('\n')
    .filter((row) => '' !== row)
    .map((row) => {
      const [name, value] = row.split('\t');

      return { name, value: value ?? '' };
    });
}

/** The names from the top category down: the back office names categories in the language of the administrator only. */
async function storedCategory(categoryId: string, locale: string): Promise<string> {
  const names = await sql(`WITH RECURSIVE path (id, parent, depth) AS (
      SELECT id, parent, 0 FROM category WHERE id = ${Number(categoryId)}
      UNION ALL SELECT c.id, c.parent, path.depth + 1 FROM category c JOIN path ON c.id = path.parent WHERE path.depth < 20
    )
    SELECT COALESCE(i.title, CONCAT('#', path.id)) FROM path
    LEFT JOIN category_i18n i ON i.id = path.id AND i.locale = ${quote(locale)}
    ORDER BY path.depth DESC;`);

  return names.split('\n').join(' > ');
}

async function check(page: Page, sheet: Sheet, language: Language): Promise<Result> {
  const result: Result = { sheet, found: null, referenceOk: false, priceOk: false, error: null };

  try {
    const productId = await productOf(page, sheet.reference);

    if (null === productId) {
      result.error = 'Fiche absente de la boutique';

      return result;
    }

    result.found = await read(page, productId, sheet, language);
    result.referenceOk = result.found.reference === String(sheet.expected.reference);
    result.priceOk = samePrice(result.found.price, sheet.expected.price);
  } catch (error) {
    result.error = `Contrôle impossible : ${(error as Error).message.split('\n')[0]}`;
  }

  return result;
}

/** The product whose reference, or one of whose combination references, is exactly the one asked. */
async function productOf(page: Page, reference: string): Promise<string | null> {
  for (const group of ['products', 'combinations']) {
    const url = `/admin/search?search_term=${encodeURIComponent(reference)}&group=${group}`;
    await page.goto(url);

    if (await page.getByTestId('search-rate-limited').count()) {
      await page.waitForTimeout(61_000);
      await page.goto(url);
    }

    await expect(page.getByTestId('search-page')).toBeVisible();

    const href = await page.getByTestId(`search-group-${group}`).locator('li').evaluateAll((rows, wanted) => {
      const row = rows.find((item) => {
        const texts = Array.from(item.querySelectorAll(':scope > span, :scope > span span')).map((node) => (node.childNodes[0]?.textContent ?? '').trim());

        return texts.includes(wanted) || texts.some((text) => text.endsWith(` ${wanted}`));
      });

      return row?.querySelector('a')?.getAttribute('href') ?? null;
    }, reference);

    if (null !== href) return new URL(href, page.url()).searchParams.get('product_id');
  }

  return null;
}

async function read(page: Page, productId: string, sheet: Sheet, language: Language): Promise<Found> {
  await page.goto(`/admin/products/update?product_id=${productId}&edit_language_id=${language.id}`);
  const form = page.getByTestId('product-edit-form');
  await expect(form).toBeVisible();

  const text = async (field: string): Promise<string> =>
    await form.locator(`[name$="[${field}]"]`).first().evaluate((element) => {
      const value = (element as HTMLInputElement).value;

      return (new DOMParser().parseFromString(value.replace(/<\/(p|li|h\d|div)>|<br\s*\/?>/gi, '$&\n'), 'text/html').body.textContent ?? '').trim();
    });

  let category = await page.getByTestId('product-edit-category').evaluate((element) => {
    const options = Array.from((element as HTMLSelectElement).options);
    const depth = (option: HTMLOptionElement): number => (option.text.match(/^\u00a0*/)?.[0].length ?? 0) / 3;
    let index = (element as HTMLSelectElement).selectedIndex;
    const names = [options[index]?.text.trim() ?? ''];

    for (let level = options[index] ? depth(options[index]) : 0; level > 0 && index > 0; ) {
      index -= 1;

      if (depth(options[index]) < level) {
        level = depth(options[index]);
        names.unshift(options[index].text.trim());
      }
    }

    return names.every((name) => '' !== name) ? names.join(' > ') : '';
  });

  if ('' === category) {
    category = await storedCategory(await page.getByTestId('product-edit-category').inputValue(), language.locale);
  }

  const found: Found = {
    title: await text('title'),
    reference: await text('ref'),
    price: '',
    category,
    chapo: await text('chapo'),
    description: await text('description'),
    features: [],
    captures: [await capture(page)],
  };

  await page.getByTestId('product-tab-pse').click();
  const combinations = page.getByTestId('combinations-form');
  await expect(combinations).toBeVisible();
  const lines = await combinations.locator('tbody[data-row-id]').evaluateAll((rows) =>
    rows.map((row) => ({
      reference: row.querySelector<HTMLInputElement>('input[name^="reference["]')?.value ?? '',
      price: row.querySelector<HTMLInputElement>('input[name^="price["]')?.value ?? '',
      isDefault: null !== row.querySelector('[data-testid^="combinations-default-badge-"]:not([hidden])'),
    })),
  );
  // A sheet that names a combination is checked on that combination, another one on the product and its default price.
  const named = lines.find((line) => line.reference === String(sheet.expected.reference));
  const shown = named ?? lines.find((line) => line.isDefault) ?? lines[0];
  found.price = shown?.price ?? '';
  found.reference = named?.reference ?? found.reference;

  await page.getByTestId('product-tab-attributes').click();
  await expect(page.getByTestId('product-attributes-tab')).toBeVisible();
  found.features = await storedFeatures(productId, language.locale);
  found.captures.push(await capture(page));

  return found;
}

async function capture(page: Page): Promise<string> {
  const image = await page.screenshot({ type: 'jpeg', quality: 60, fullPage: true });

  return `data:image/jpeg;base64,${image.toString('base64')}`;
}

function samePrice(read: string, expected: number | string): boolean {
  const number = (value: number | string): number => Number(String(value).replace(/\s/g, '').replace(',', '.') || Number.NaN);

  return Math.abs(number(read) - number(expected)) < 0.005;
}

function escape(value: unknown): string {
  return String(value ?? '').replace(/[&<>"']/g, (character) => `&#${character.charCodeAt(0)};`);
}

function table(rows: [string, unknown][]): string {
  return `<table>${rows.map(([name, value]) => `<tr><th>${escape(name)}</th><td>${escape(value)}</td></tr>`).join('')}</table>`;
}

function verdict(label: string, ok: boolean): string {
  return `<span class="${ok ? 'ok' : 'ko'}">${label} : ${ok ? 'juste' : 'faux'}</span>`;
}

function section(result: Result, index: number): string {
  const { sheet, found } = result;
  const source = table(Object.entries(sheet.source ?? {}));
  const expected = table([
    ['Référence attendue', sheet.expected.reference],
    ['Prix HT attendu', sheet.expected.price],
    ...(undefined === sheet.expected.category ? [] : ([['Catégorie attendue', sheet.expected.category]] as [string, unknown][])),
  ]);
  const created =
    null === found
      ? `<p class="ko">${escape(result.error)}</p>`
      : `<p>${verdict('Référence', result.referenceOk)} ${verdict('Prix', result.priceOk)}</p>
${table([
  ['Titre', found.title],
  ['Référence', found.reference],
  ['Prix HT', found.price],
  ['Catégorie', found.category],
  ['Chapô', found.chapo],
  ['Description', found.description],
])}
<h3>Caractéristiques</h3>
${found.features.length ? table(found.features.map((feature) => [feature.name, feature.value])) : '<p>Aucune</p>'}
<div class="captures">${found.captures.map((image) => `<img src="${image}" alt="Capture de la fiche">`).join('')}</div>`;
  const boxes =
    null === found
      ? ''
      : `<p class="boxes">
<label><input type="checkbox" data-sheet="${index}" data-box="category"> catégorie juste</label>
<label><input type="checkbox" data-sheet="${index}" data-box="features"> aucune caractéristique inventée</label>
<label><input type="checkbox" data-sheet="${index}" data-box="read"> fiche relue</label></p>`;

  return `<section><h2>${escape(sheet.supplier)} : ${escape(sheet.reference)}</h2>
<div class="columns"><div><h3>Ligne du fichier</h3>${source}<h3>Attendu</h3>${expected}</div>
<div><h3>Fiche créée</h3>${created}${boxes}</div></div></section>`;
}

function render(results: Result[], key: string): string {
  const rows = results.map((result) => ({
    supplier: result.sheet.supplier,
    reference: result.sheet.reference,
    expectedReference: String(result.sheet.expected.reference),
    foundReference: result.found?.reference ?? '',
    referenceOk: result.referenceOk,
    expectedPrice: String(result.sheet.expected.price),
    foundPrice: result.found?.price ?? '',
    priceOk: result.priceOk,
    expectedCategory: result.sheet.expected.category ?? '',
    foundCategory: result.found?.category ?? '',
    found: null !== result.found,
    error: result.error ?? '',
  }));
  const data = JSON.stringify(rows).replace(/</g, '\\u003c');

  return `<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<title>Contrôle des fiches importées</title>
<style>
body { font: 14px/1.4 system-ui, sans-serif; margin: 2rem; color: #1a1a1a; }
table { border-collapse: collapse; margin-bottom: 1rem; }
th, td { border: 1px solid #ccc; padding: .25rem .5rem; text-align: left; vertical-align: top; white-space: pre-line; }
section { border-top: 2px solid #666; padding-top: .5rem; margin-top: 2rem; }
.columns { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 2fr); gap: 2rem; }
.captures { display: flex; gap: 1rem; align-items: flex-start; }
.captures img { width: 48%; border: 1px solid #ccc; cursor: zoom-in; }
.captures img.large { position: fixed; inset: 0 auto auto 50%; transform: translateX(-50%); width: auto; max-width: 95vw; max-height: 100vh; cursor: zoom-out; background: #fff; }
.ok { color: #0a6b2d; font-weight: 600; margin-right: 1rem; }
.ko { color: #a30000; font-weight: 600; margin-right: 1rem; }
.boxes label { margin-right: 1.5rem; font-size: 1.1rem; }
</style>
</head>
<body>
<h1>Contrôle des fiches importées</h1>
<p>Cochez « catégorie juste » et « aucune caractéristique inventée » quand c'est le cas. « Fiche relue » se coche seule avec l'une des deux : cochez-la vous-même si les deux sont fausses. Les totaux de catégorie et de caractéristiques ne comptent que les fiches relues. Vos cases sont gardées dans ce navigateur.</p>
<table id="totals"></table>
<p><button type="button" id="download">Télécharger le résultat (CSV)</button></p>
${results.map(section).join('\n')}
<script>
const rows = ${data};
const storageKey = 'sheet-check-${key}';
let state = {};
try { state = JSON.parse(localStorage.getItem(storageKey) || '{}'); } catch (error) { state = {}; }
const ticked = (index, box) => true === (state[index] || {})[box];
const boxes = document.querySelectorAll('input[data-sheet]');

function totals() {
  const table = document.getElementById('totals');
  table.textContent = '';
  const line = (cells, tag) => {
    const row = table.insertRow();
    cells.forEach((text) => { const cell = document.createElement(tag); cell.textContent = text; row.appendChild(cell); });
  };
  line(['Fournisseur', 'Fiches', 'Absentes', 'Références justes', 'Prix justes', 'Relues', 'Catégorie juste', 'Avec caractéristique inventée'], 'th');
  const suppliers = new Map();
  rows.forEach((row, index) => suppliers.set(row.supplier, [...(suppliers.get(row.supplier) || []), index]));
  suppliers.forEach((indexes, supplier) => {
    const read = indexes.filter((index) => ticked(index, 'read'));
    const right = read.filter((index) => ticked(index, 'category')).length;
    line([
      supplier,
      indexes.length,
      indexes.filter((index) => !rows[index].found).length,
      indexes.filter((index) => rows[index].referenceOk).length + ' / ' + indexes.length,
      indexes.filter((index) => rows[index].priceOk).length + ' / ' + indexes.length,
      read.length,
      read.length ? Math.round((100 * right) / read.length) + ' %' : '-',
      read.length ? read.filter((index) => !ticked(index, 'features')).length : '-',
    ], 'td');
  });
}

boxes.forEach((input) => {
  input.checked = ticked(input.dataset.sheet, input.dataset.box);
  input.addEventListener('change', () => {
    const sheet = state[input.dataset.sheet] || (state[input.dataset.sheet] = {});
    sheet[input.dataset.box] = input.checked;
    if (input.checked && 'read' !== input.dataset.box) {
      sheet.read = true;
      document.querySelector('input[data-sheet="' + input.dataset.sheet + '"][data-box="read"]').checked = true;
    }
    try { localStorage.setItem(storageKey, JSON.stringify(state)); } catch (error) { /* the boxes still count on this page */ }
    totals();
  });
});

document.querySelectorAll('.captures img').forEach((image) => image.addEventListener('click', () => image.classList.toggle('large')));

document.getElementById('download').addEventListener('click', () => {
  // A value a spreadsheet would read as a formula is kept as text.
  const cell = (value) => '"' + String(value).replace(/^([=+\\-@\\t\\r])/, "'$1").replace(/"/g, '""') + '"';
  const yes = (value) => (value ? 'oui' : 'non');
  const lines = [['Fournisseur', 'Référence', 'Référence attendue', 'Référence lue', 'Référence juste', 'Prix attendu', 'Prix lu', 'Prix juste', 'Catégorie attendue', 'Catégorie lue', 'Relue', 'Catégorie juste', 'Aucune caractéristique inventée', 'Erreur']];
  rows.forEach((row, index) => {
    const read = ticked(index, 'read');
    lines.push([row.supplier, row.reference, row.expectedReference, row.foundReference, yes(row.referenceOk), row.expectedPrice, row.foundPrice, yes(row.priceOk), row.expectedCategory, row.foundCategory, yes(read), read ? yes(ticked(index, 'category')) : '', read ? yes(ticked(index, 'features')) : '', row.error]);
  });
  const link = document.createElement('a');
  link.href = URL.createObjectURL(new Blob(['\\ufeff' + lines.map((line) => line.map(cell).join(';')).join('\\r\\n')], { type: 'text/csv;charset=utf-8' }));
  link.download = 'controle-fiches.csv';
  link.click();
});

totals();
</script>
</body>
</html>
`;
}

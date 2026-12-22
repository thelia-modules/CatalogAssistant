import * as path from 'node:path';
import { expect, test, type BrowserContext, type Page } from '@playwright/test';
import { PREFIX, count, expectNothingRemains, insertSupplierModel, loginAdmin, modelId, purge, sql } from './helpers';

/**
 * The products a later file of a supplier no longer holds, from the deposit to the deletion, on invented data:
 *
 *  1. a first file is imported, its products are put online
 *  2. a second file holds only two of the four: the box comes unticked with its figures, is ticked, the import runs
 *  3. one withdrawn product is put online again, the other is deleted after the confirmation
 *
 * The import runs as in the shop: by the worker of async_heavy when there is a queue, by the console command without
 * one. No AI provider is called.
 */
/** Screenshots are taken only when a directory is given. */
const CAPTURES = process.env.CAPTURES_DIR;
const SUPPLIER = `${PREFIX}acme`;

type Upload = { name: string; mimeType: string; buffer: Buffer };

const upload = (name: string, content: string): Upload => ({ name, mimeType: 'text/csv', buffer: Buffer.from(content) });

const reference = (number: number): string => `${PREFIX}w${number}`;

/** The two files of the supplier holding these products, each with one variant. */
function files(numbers: number[], price = '40,00'): Upload[] {
  const lines = ['Référence;Désignation;Famille;Marque;Prix achat HT;Stock;Poids (g);EAN;Taille;Descriptif'];

  for (const number of numbers) {
    lines.push(`${reference(number)}-M;CASQUE ${number};CASQUES JET;${PREFIX}Acme;${price};5;1250;;M;Helmet ${number}`);
  }

  return [
    upload('acme_tarif_e2e.csv', `${lines.join('\n')}\n`),
    upload('acme_caracteristiques_e2e.csv', `Référence;Caractéristique;Valeur\n${reference(1)}-M;Couleur;NR\n${reference(1)}-M;Matière;ABS\n`),
  ];
}

async function capture(page: Page, name: string): Promise<void> {
  if (!CAPTURES) {
    return;
  }

  await page.addStyleTag({ content: '.sf-toolbar, #sfwdt, .sf-toolbarreset { display: none !important; }' });
  await page.locator('[data-testid^="catalog-assistant-"][data-testid$="-page"]').first().screenshot({ path: path.join(CAPTURES, `${name}.png`) });
}

async function simulate(page: Page, deposited: Upload[]): Promise<void> {
  await page.goto('/admin/catalog-assistant/deposit');
  await page.getByTestId('catalog-assistant-deposit-supplier').selectOption({ label: SUPPLIER });
  await page.getByTestId('catalog-assistant-deposit-files').setInputFiles(deposited);
  await Promise.all([page.waitForURL(/\/deposit\/\d+$/), page.getByTestId('catalog-assistant-deposit-submit').click()]);
  await page.getByTestId('catalog-assistant-deposit-simulate').click();
  await expect(page.getByTestId('catalog-assistant-deposit-simulation-status')).toHaveAttribute('data-status', 'done', { timeout: 120_000 });
}

async function runImport(page: Page): Promise<void> {
  await page.getByTestId('catalog-assistant-deposit-confirm').check();
  await page.getByTestId('catalog-assistant-deposit-import').click();
  await expect(page.getByTestId('catalog-assistant-deposit-import-status')).toHaveAttribute('data-status', 'done', { timeout: 120_000 });
}

const online = async (number: number): Promise<number> => await count(`SELECT visible FROM product WHERE ref = '${reference(number)}'`);

/** The addresses the shop gave to what the spec created, which the purge of the rows does not reach. */
async function purgeAddresses(): Promise<void> {
  await sql(`
    DELETE FROM rewriting_url WHERE view = 'product' AND view_id IN (SELECT CAST(id AS CHAR) FROM product WHERE ref LIKE '${PREFIX}%');
    DELETE FROM rewriting_url WHERE view = 'category' AND view_id IN (SELECT CAST(id AS CHAR) FROM category_i18n WHERE title LIKE '${PREFIX}%');
    DELETE FROM rewriting_url WHERE view = 'brand' AND view_id IN (SELECT CAST(id AS CHAR) FROM brand_i18n WHERE title LIKE '${PREFIX}%');`);
}

test.describe('products absent from the last file of a supplier', () => {
  test.describe.configure({ mode: 'serial' });

  let context: BrowserContext;
  let page: Page;
  let model: number;

  test.beforeAll(async ({ browser }) => {
    await purgeAddresses();
    await purge();
    await insertSupplierModel(SUPPLIER);
    model = await modelId(SUPPLIER);
    context = await browser.newContext({ ignoreHTTPSErrors: true, locale: 'en-US', viewport: { width: 1440, height: 900 } });
    page = await context.newPage();
    await loginAdmin(page);
  });

  test.afterAll(async () => {
    await context?.close();
    await purgeAddresses();
    await purge();
    await expectNothingRemains();
  });

  test('1. a first file has nothing to take offline', async () => {
    test.setTimeout(240_000);
    await simulate(page, files([1, 2, 3, 4]));
    await expect(page.getByTestId('catalog-assistant-deposit-import-form')).toBeVisible();
    await expect(page.getByTestId('catalog-assistant-deposit-withdraw-absent')).toHaveCount(0);
    await runImport(page);
    expect(await count(`SELECT COUNT(*) FROM product WHERE ref LIKE '${PREFIX}w%'`)).toBe(4);
    await sql(`UPDATE product SET visible = 1 WHERE ref LIKE '${PREFIX}w%';`);
  });

  test('2. the box takes the absent products offline', async () => {
    test.setTimeout(240_000);
    await simulate(page, files([1, 2], '41,00'));

    const box = page.getByTestId('catalog-assistant-deposit-withdraw-absent');
    await expect(box).not.toBeChecked();
    await expect(page.getByTestId('catalog-assistant-deposit-withdraw-count')).toContainText(/2 (of the|des) 4 /);
    await expect(page.getByTestId('catalog-assistant-deposit-withdraw-count')).toContainText(`${reference(3)}, ${reference(4)}`);
    await box.check();
    await capture(page, 'withdrawn-1-box');
    await runImport(page);

    // What follows the import may end a moment after the job is said done
    await expect(async () => {
      await page.reload();
      await expect(page.getByTestId('catalog-assistant-deposit-withdrawal-outcome')).toContainText(': 2.', { timeout: 1_000 });
    }).toPass({ timeout: 60_000 });
    await capture(page, 'withdrawn-2-outcome');
    expect([await online(1), await online(2), await online(3), await online(4)]).toEqual([1, 1, 0, 0]);
  });

  test('3. a withdrawn product is put online again, the other is deleted after the confirmation', async () => {
    await page.getByTestId('catalog-assistant-deposit-withdrawn-link').click();
    await page.waitForURL(new RegExp(`/model/${model}/withdrawn$`));
    const rows = page.getByTestId('catalog-assistant-withdrawn-row');
    await expect(rows).toHaveCount(2);
    await capture(page, 'withdrawn-3-list');

    await rows.filter({ hasText: reference(3) }).getByTestId('catalog-assistant-withdrawn-select').check();
    await page.getByTestId('catalog-assistant-withdrawn-restore').click();
    await expect(page.getByTestId('bo-flash-success')).toBeVisible();
    await expect(rows).toHaveCount(1);
    expect(await online(3)).toBe(1);

    await rows.filter({ hasText: reference(4) }).getByTestId('catalog-assistant-withdrawn-select').check();
    await page.getByTestId('catalog-assistant-withdrawn-delete').click();
    await expect(page.getByTestId('catalog-assistant-withdrawn-confirm-count')).toHaveAttribute('data-count', '1');
    expect(await count(`SELECT COUNT(*) FROM product WHERE ref = '${reference(4)}'`), 'nothing is deleted before the confirmation').toBe(1);
    await capture(page, 'withdrawn-4-confirm');
    await page.getByTestId('catalog-assistant-withdrawn-confirm-submit').click();

    await expect(page.getByTestId('catalog-assistant-withdrawn-empty')).toBeVisible();
    expect(await count(`SELECT COUNT(*) FROM product WHERE ref = '${reference(4)}'`)).toBe(0);
    await capture(page, 'withdrawn-5-empty');
  });
});

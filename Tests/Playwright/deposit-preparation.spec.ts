import { readFileSync } from 'node:fs';
import * as path from 'node:path';
import { expect, test, type BrowserContext, type Page } from '@playwright/test';
import { PREFIX, count, expectNothingRemains, fixture, insertSupplierModel, loginAdmin, purge, scalar, sql } from './helpers';

/**
 * The preparation of a simulation and of an import, run by the worker of the shop: the request answers at once, the
 * page follows the preparation, a preparation no worker took yet is cancelled.
 *
 *  1. a file the model does not know is named, the page lists what the import will create
 *  2. on a product the module never wrote, the title of the shop is kept and the report says so
 *  3. while a large deposit keeps the worker busy, the simulation of another one waits, is cancelled and asked again
 *
 * The shop needs a queue (MESSENGER_TRANSPORT_DSN) and one worker on async_heavy, started after the last change of the
 * code: without a queue, nothing ever waits and the third test cannot pass. No AI provider is called.
 */
const CAPTURES = process.env.CAPTURES_DIR ?? path.resolve(__dirname, '../../../../../var/t550/captures');
const TARIFF = 'acme_tarif_e2e.csv';
const FEATURES = 'acme_caracteristiques_e2e.csv';
const TITLE_OF_THE_SHOP = `${PREFIX}Title written by the merchant`;

type Upload = { name: string; mimeType: string; buffer: Buffer };

const upload = (name: string, content: string | Buffer): Upload => ({ name, mimeType: 'text/csv', buffer: Buffer.from(content) });

/** The two files of the supplier; another price gives an import of known products something to write. */
const smallDeposit = (price = '80,00'): Upload[] => [upload(TARIFF, readFileSync(fixture(TARIFF), 'utf8').replaceAll('80,00', price)), upload(FEATURES, readFileSync(fixture(FEATURES)))];

/** A price list large enough to keep a worker busy while another deposit is asked. Only ever simulated. */
function largeDeposit(products: number): Upload[] {
  const lines = ['Référence;Désignation;Famille;Marque;Prix achat HT;Stock;Poids (g);EAN;Taille;Descriptif'];

  for (let index = 1; index <= products; ++index) {
    lines.push(`${PREFIX}big${index}-M;CASQUE ${index};CASQUES JET;${PREFIX}Acme;40,00;5;1250;;M;Helmet ${index}`);
  }

  return [upload(TARIFF, `${lines.join('\n')}\n`), upload(FEATURES, `Référence;Caractéristique;Valeur\n${PREFIX}big1-M;Couleur;NR\n${PREFIX}big1-M;Matière;ABS\n`)];
}

async function capture(page: Page, name: string): Promise<void> {
  await page.addStyleTag({ content: '.sf-toolbar, #sfwdt, .sf-toolbarreset { display: none !important; }' });
  await page.locator('[data-testid^="catalog-assistant-"][data-testid$="-page"]').first().screenshot({ path: path.join(CAPTURES, `${name}.png`) });
}

async function deposit(page: Page, files: Upload[]): Promise<string> {
  await page.goto('/admin/catalog-assistant/deposit');
  await page.getByTestId('catalog-assistant-deposit-supplier').selectOption({ label: `${PREFIX}acme` });
  await page.getByTestId('catalog-assistant-deposit-files').setInputFiles(files);
  await Promise.all([page.waitForURL(/\/deposit\/\d+$/), page.getByTestId('catalog-assistant-deposit-submit').click()]);

  return page.url();
}

const lastRun = async (url: string): Promise<string> => await scalar(`SELECT status FROM catalog_assistant_import_run WHERE deposit_id = ${Number(url.split('/').pop())} ORDER BY id DESC LIMIT 1`);

const titleInTheShop = async (): Promise<string> => await scalar(`SELECT i.title FROM product_i18n i JOIN product p ON p.id = i.id WHERE p.ref = '${PREFIX}200' AND i.locale = 'en_US'`);

test.describe('preparation of a deposit by the worker', () => {
  test.describe.configure({ mode: 'serial' });

  let context: BrowserContext;
  let page: Page;
  let aiUsageBefore: number;

  test.beforeAll(async ({ browser }) => {
    await purge();
    aiUsageBefore = await count('SELECT COUNT(*) FROM ai_usage_log');
    await insertSupplierModel(`${PREFIX}acme`);
    context = await browser.newContext({ ignoreHTTPSErrors: true, locale: 'en-US', viewport: { width: 1440, height: 900 } });
    page = await context.newPage();
    await loginAdmin(page);
  });

  test.afterAll(async () => {
    await context?.close();
    const aiUsageAfter = await count('SELECT COUNT(*) FROM ai_usage_log');
    await purge();
    await expectNothingRemains();
    expect(aiUsageAfter, 'no call reached an AI provider').toBe(aiUsageBefore);
  });

  test('1. a file the model does not know is named, the page lists what the import will create', async () => {
    test.setTimeout(240_000);
    const url = await deposit(page, [...smallDeposit(), upload('unknown_notice.csv', 'Note;Text\n1;Hello\n')]);

    await page.getByTestId('catalog-assistant-deposit-simulate').click();
    await expect(page.getByTestId('catalog-assistant-deposit-simulation-status')).toHaveAttribute('data-status', 'done', { timeout: 120_000 });
    await expect(page.getByTestId('catalog-assistant-deposit-unmatched-file')).toHaveText(['unknown_notice.csv']);
    const creations = page.getByTestId('catalog-assistant-simulation-creation');
    await expect(creations.filter({ hasText: `${PREFIX}Acme` })).toHaveCount(1);
    await expect(creations.filter({ hasText: `${PREFIX}Jet` })).toHaveCount(1);
    await capture(page, '8a-simulation-creations');

    await page.getByTestId('catalog-assistant-deposit-confirm').check();
    await page.getByTestId('catalog-assistant-deposit-import').click();
    await expect(page.getByTestId('catalog-assistant-deposit-import-status')).toHaveAttribute('data-status', 'done', { timeout: 120_000 });
    await expect(page.getByTestId('catalog-assistant-simulation-creations')).toHaveCount(0);

    expect(await lastRun(url)).toBe('done');
    expect(await titleInTheShop()).not.toBe('');
    expect(await count(`SELECT COUNT(*) FROM csv_importer_job_row r JOIN catalog_assistant_deposit d ON d.import_job_id = r.job_id WHERE d.id = ${Number(url.split('/').pop())} AND r.outcome = 'failed'`)).toBe(0);
  });

  test('2. on a product the module never wrote, the title of the shop is kept and the report says so', async () => {
    test.setTimeout(240_000);
    // The product of the first import becomes one the merchant would have entered by hand.
    await sql(`
      DELETE f FROM catalog_assistant_fingerprint f JOIN product p ON p.id = f.product_id WHERE p.ref LIKE '${PREFIX}%';
      DELETE s FROM catalog_assistant_sheet_state s JOIN product p ON p.id = s.product_id WHERE p.ref LIKE '${PREFIX}%';
      UPDATE product_i18n i JOIN product p ON p.id = i.id SET i.title = '${TITLE_OF_THE_SHOP}' WHERE p.ref = '${PREFIX}200';`);
    const url = await deposit(page, smallDeposit('85,00'));
    await page.getByTestId('catalog-assistant-deposit-simulate').click();
    await expect(page.getByTestId('catalog-assistant-deposit-simulation-status')).toHaveAttribute('data-status', 'done', { timeout: 120_000 });

    const report = await sql(`SELECT r.outcome, r.reference, r.message FROM csv_importer_job_row r JOIN catalog_assistant_deposit d ON d.simulation_job_id = r.job_id WHERE d.id = ${Number(url.split('/').pop())}`);
    expect(report, 'the report says which text was kept').toContain('already filled in the shop');
    expect(report).not.toContain('failed\t');

    await page.getByTestId('catalog-assistant-deposit-confirm').check();
    await page.getByTestId('catalog-assistant-deposit-import').click();
    await expect(page.getByTestId('catalog-assistant-deposit-import-status')).toHaveAttribute('data-status', 'done', { timeout: 120_000 });
    expect(await titleInTheShop()).toBe(TITLE_OF_THE_SHOP);
  });

  test('3. while the worker is busy, a simulation waits, is cancelled, then is asked again', async () => {
    test.setTimeout(600_000);
    const large = await deposit(page, largeDeposit(30_000));
    const asked = Date.now();
    await page.getByTestId('catalog-assistant-deposit-simulate').click();
    await expect(page.getByTestId('catalog-assistant-deposit-preparing').or(page.getByTestId('catalog-assistant-deposit-simulation-status'))).toBeVisible();
    expect(Date.now() - asked, 'the request does not wait for the files to be merged').toBeLessThan(10_000);

    // Once the simulation itself runs, the only worker takes nothing else before it ends.
    const statusOfTheLargeOne = `SELECT j.status FROM csv_importer_job j JOIN catalog_assistant_deposit d ON d.simulation_job_id = j.id WHERE d.id = ${Number(large.split('/').pop())}`;
    await expect.poll(async () => await scalar(statusOfTheLargeOne), { timeout: 60_000 }).toBe('running');

    const small = await deposit(page, smallDeposit());
    await page.getByTestId('catalog-assistant-deposit-simulate').click();
    await expect(page.getByTestId('catalog-assistant-deposit-preparing')).toBeVisible();
    await capture(page, '8b-preparation-waits');
    await page.getByTestId('catalog-assistant-deposit-preparation-cancel').click();
    await expect(page.getByTestId('bo-flash-success')).toBeVisible();
    await expect(page.getByTestId('catalog-assistant-deposit-preparing')).toHaveCount(0);
    expect(await lastRun(small)).toBe('cancelled');
    await capture(page, '8c-preparation-cancelled');

    await page.getByTestId('catalog-assistant-deposit-simulate').click();
    await expect(page.getByTestId('catalog-assistant-deposit-simulation-status')).toHaveAttribute('data-status', 'done', { timeout: 500_000 });

    await page.goto(large);
    await expect(page.getByTestId('catalog-assistant-deposit-simulation-status')).toHaveAttribute('data-status', 'done', { timeout: 60_000 });
    expect(await count(`SELECT COUNT(*) FROM product WHERE ref LIKE '${PREFIX}big%'`), 'a simulation writes nothing').toBe(0);
  });
});

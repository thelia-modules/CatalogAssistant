import { expect, test, type BrowserContext, type Page, type Request } from '@playwright/test';
import * as path from 'node:path';
import { MERCHANT, PREFIX, count, expectNothingRemains, loginAdmin, purge, quote } from './helpers';

/**
 * The drop zone of the deposit forms, driven in a browser on the shop of development.
 *
 *  1. 25 files and a PDF are chosen at once on the new deposit page: one card each, the PDF refused before any send,
 *     the 25 files leave in two packets (20 and 5), the deposit page lists the 25 files and says it once
 *  2. the page of the deposit adds files the same way: a twin in the selection and the files that no longer fit in the
 *     deposit are refused on their card, nothing leaves for them
 *  3. a packet that fails stops the rest, says what was kept and what was not, and the files not sent are sent again
 *     from the same page to the same deposit
 *  4. the sizes on the cards and the ceilings announced are written in the language of the interface, with the units
 *     of its translations and the decimal mark of its language; the ceiling of a file is the one the server takes
 *  5. the form without script, sent twice by a double click, makes one deposit
 *
 * The files are made by the specs (a few bytes each); the deposits are named with the E2E prefix, so the purge removes
 * them and their files. No supplier model is read: the supplier is new.
 */
const CAPTURES = process.env.CAPTURES_DIR ?? path.resolve(__dirname, '../../../../../var/t550/v5f');

type Upload = { name: string; mimeType: string; buffer: Buffer };

const csv = (name: string, line: number): Upload => ({ name, mimeType: 'text/csv', buffer: Buffer.from(`Reference;Name\n${name};Product ${line}\n`) });
const csvFiles = (prefix: string, total: number): Upload[] => Array.from({ length: total }, (_, index) => csv(`${prefix}-${String(index + 1).padStart(2, '0')}.csv`, index + 1));

async function capture(page: Page, name: string): Promise<void> {
  await page.addStyleTag({ content: '.sf-toolbar, #sfwdt, .sf-toolbarreset { display: none !important; }' });
  await page.locator('[data-testid="catalog-assistant-deposit-page"]').screenshot({ path: path.join(CAPTURES, `${name}.png`) });
}

/** A click that leaves the page: a marker set on the page that is left disappears with it, even when the address is the same. */
async function leaveThePage(page: Page, click: () => Promise<void>): Promise<void> {
  await page.evaluate(() => ((window as unknown as { __left?: boolean }).__left = true));
  await click();
  await page.waitForFunction(() => undefined === (window as unknown as { __left?: boolean }).__left, null, { timeout: 60_000 });
  await page.waitForLoadState('domcontentloaded');
}

const depositWrites = (requests: Request[]): Request[] => requests.filter((request) => 'POST' === request.method() && /\/admin\/catalog-assistant\/deposit(\/\d+\/files)?$/.test(new URL(request.url()).pathname));

test.describe('drop zone of the deposits', () => {
  test.describe.configure({ mode: 'serial' });

  let context: BrowserContext;
  let page: Page;
  let depositUrl: string;

  test.beforeAll(async ({ browser }) => {
    await purge();
    context = await browser.newContext({ ignoreHTTPSErrors: true, locale: 'en-US', viewport: { width: 1440, height: 900 } });
    page = await context.newPage();
    await loginAdmin(page, MERCHANT);
  });

  test.afterAll(async () => {
    await context?.close();
    await purge();
    await expectNothingRemains();
  });

  test('1. 25 files and a PDF dropped at once leave in two packets and open the deposit', async () => {
    const errors: string[] = [];
    page.on('pageerror', (error) => errors.push(error.message));
    const writes: Request[] = [];
    page.on('request', (request) => writes.push(request));

    await page.goto('/admin/catalog-assistant/deposit');
    await expect(page.locator('form[data-drop-zone-ready="1"]')).toHaveCount(1);
    await expect(page.getByTestId('catalog-assistant-deposit-drop-zone')).toBeVisible();
    await expect(page.getByTestId('catalog-assistant-deposit-send-help')).toBeHidden();
    await capture(page, 'zone-empty');

    await page.getByTestId('catalog-assistant-deposit-files').setInputFiles([...csvFiles('lot', 25), { name: 'notes.pdf', mimeType: 'application/pdf', buffer: Buffer.from('%PDF-1.4') }]);
    await expect(page.getByTestId('catalog-assistant-drop-card')).toHaveCount(26);
    await expect(page.locator('[data-testid="catalog-assistant-drop-card"][data-status="refused"]')).toHaveCount(1);
    await expect(page.locator('[data-testid="catalog-assistant-drop-card"][data-status="refused"] [data-testid="catalog-assistant-drop-card-name"]')).toHaveText('notes.pdf');
    await expect(page.locator('[data-testid="catalog-assistant-drop-card"][data-status="refused"] [data-testid="catalog-assistant-drop-card-reason"]')).not.toBeEmpty();
    await expect(page.getByTestId('catalog-assistant-drop-summary')).toContainText('25');

    await page.getByTestId('catalog-assistant-deposit-supplier').selectOption('new');
    await page.getByTestId('catalog-assistant-deposit-name').fill(`${PREFIX}dropzone-one`);
    await capture(page, 'zone-25-files-one-refused');

    // The second packet is held back, so that the page can be seen while it is on its way.
    await page.route('**/admin/catalog-assistant/deposit/*/files', async (route) => {
      await new Promise((resolve) => setTimeout(resolve, 2500));
      await route.continue();
    });

    await page.getByTestId('catalog-assistant-deposit-submit').click();
    await expect(page.getByTestId('catalog-assistant-drop-packet')).toHaveCount(2);
    await expect(page.getByTestId('catalog-assistant-deposit-submit')).toBeDisabled();
    await expect(page.getByTestId('catalog-assistant-deposit-drop-zone')).toBeDisabled();
    await expect(page.locator('[data-testid="catalog-assistant-drop-packet"]').first()).toHaveAttribute('data-percent', '100');
    await capture(page, 'zone-sending');

    await page.waitForURL(/\/deposit\/\d+$/);
    depositUrl = page.url();

    await expect(page.getByTestId('catalog-assistant-deposit-files-count')).toHaveAttribute('data-count', '25');
    await expect(page.getByTestId('bo-flash-success')).toHaveCount(1);
    expect(depositWrites(writes).map((request) => new URL(request.url()).pathname.replace(/\d+/, 'N'))).toEqual(['/admin/catalog-assistant/deposit', '/admin/catalog-assistant/deposit/N/files']);
    expect(await count(`SELECT COUNT(*) FROM catalog_assistant_deposit WHERE model_name = ${quote(`${PREFIX}dropzone-one`)}`), 'one deposit, not one per packet').toBe(1);
    expect(errors).toEqual([]);
    await page.unroute('**/admin/catalog-assistant/deposit/*/files');
  });

  test('2. files added on the page of the deposit: a twin and the files that no longer fit are refused on their card', async () => {
    await page.goto(depositUrl);
    await expect(page.locator('form[data-drop-zone-ready="1"]')).toHaveCount(1);
    await expect(page.getByTestId('catalog-assistant-deposit-add-help')).toBeHidden();

    await page.getByTestId('catalog-assistant-deposit-add-input').setInputFiles([...csvFiles('more', 76)]);
    await expect(page.getByTestId('catalog-assistant-drop-card')).toHaveCount(76);
    // 25 files are in the deposit: 75 more fit, the last one does not
    await expect(page.locator('[data-testid="catalog-assistant-drop-card"][data-status="refused"]')).toHaveCount(1);
    await expect(page.locator('[data-testid="catalog-assistant-drop-card"][data-status="refused"] [data-testid="catalog-assistant-drop-card-name"]')).toHaveText('more-76.csv');
    await capture(page, 'zone-deposit-full');

    // Back to three files: two new ones and a twin (same name, same size) of the first
    for (let index = 0; index < 73; index += 1) {
      await page.getByTestId('catalog-assistant-drop-card-remove').last().click();
    }

    await expect(page.getByTestId('catalog-assistant-drop-card')).toHaveCount(3);
    await page.getByTestId('catalog-assistant-deposit-add-input').setInputFiles([csv('more-01.csv', 1)]);
    await expect(page.locator('[data-testid="catalog-assistant-drop-card"][data-status="refused"]')).toHaveCount(1);
    await expect(page.locator('[data-testid="catalog-assistant-drop-card"][data-status="refused"] [data-testid="catalog-assistant-drop-card-name"]')).toHaveText('more-01.csv');

    const writes: Request[] = [];
    page.on('request', (request) => writes.push(request));
    await leaveThePage(page, () => page.getByTestId('catalog-assistant-deposit-add-submit').click());

    await expect(page.getByTestId('catalog-assistant-deposit-files-count')).toHaveAttribute('data-count', '28');
    await expect(page.getByTestId('bo-flash-success')).toHaveCount(1);
    expect(depositWrites(writes)).toHaveLength(1);
  });

  test('3. a packet that fails stops the rest, says what was kept, and the others are sent again to the same deposit', async () => {
    await page.goto('/admin/catalog-assistant/deposit');
    await expect(page.locator('form[data-drop-zone-ready="1"]')).toHaveCount(1);
    await page.getByTestId('catalog-assistant-deposit-files').setInputFiles(csvFiles('retry', 25));
    await page.getByTestId('catalog-assistant-deposit-supplier').selectOption('new');
    await page.getByTestId('catalog-assistant-deposit-name').fill(`${PREFIX}dropzone-two`);

    await page.route('**/admin/catalog-assistant/deposit/*/files', (route) => route.abort('connectionreset'));
    await page.getByTestId('catalog-assistant-deposit-submit').click();

    const failure = page.getByTestId('catalog-assistant-drop-failure');
    await expect(failure).toBeVisible();
    await expect(page.getByTestId('catalog-assistant-drop-failure-sent')).toContainText('retry-01.csv');
    await expect(page.getByTestId('catalog-assistant-drop-failure-unsent')).toContainText('retry-21.csv');
    await expect(page.getByTestId('catalog-assistant-drop-failure-unsent')).not.toContainText('retry-01.csv');
    await expect(page.getByTestId('catalog-assistant-drop-failure-open')).toBeVisible();
    await expect(page.getByTestId('catalog-assistant-drop-card')).toHaveCount(5);
    expect(await count(`SELECT JSON_LENGTH(files) FROM catalog_assistant_deposit WHERE model_name = ${quote(`${PREFIX}dropzone-two`)}`), 'the first packet is kept').toBe(20);
    await capture(page, 'zone-failed-packet');

    await page.unroute('**/admin/catalog-assistant/deposit/*/files');
    await leaveThePage(page, () => page.getByTestId('catalog-assistant-deposit-submit').click());

    await expect(page.getByTestId('catalog-assistant-deposit-files-count')).toHaveAttribute('data-count', '25');
    expect(await count(`SELECT COUNT(*) FROM catalog_assistant_deposit WHERE model_name = ${quote(`${PREFIX}dropzone-two`)}`), 'the second try joined the deposit').toBe(1);
  });

  test('4. the sizes and the announced ceilings are written in the language of the interface', async () => {
    const french = 'fr' === (await (async () => { await page.goto('/admin/catalog-assistant/deposit'); return page.evaluate(() => document.documentElement.lang.slice(0, 2)); })());
    await expect(page.locator('form[data-drop-zone-ready="1"]')).toHaveCount(1);

    const sizes = [
      { name: 'small.csv', buffer: Buffer.from(`Reference;Name\n${'a'.repeat(20)}\n`) },
      { name: 'medium.csv', buffer: Buffer.from(`Reference;Name\n${'b'.repeat(900)}\n`) },
      { name: 'large.csv', buffer: Buffer.from(`Reference;Name\n${'c'.repeat(67_700 - 15)}\n`) },
    ].map((file) => ({ ...file, mimeType: 'text/csv' }));
    await page.getByTestId('catalog-assistant-deposit-files').setInputFiles(sizes);
    await expect(page.getByTestId('catalog-assistant-drop-card')).toHaveCount(3);

    const cards = await page.getByTestId('catalog-assistant-drop-card').allInnerTexts();
    const [small, medium, large] = cards.map((text) => text.replace(/\s+/g, ' '));
    expect(small).toContain(french ? '36 o' : '36 B');
    expect(medium).toContain(french ? '916 o' : '916 B');
    expect(large).toContain(french ? '66,1 Ko' : '66.1 KB');
    expect(cards.join(' ')).not.toMatch(french ? /\d (B|KB|MB|GB)\b/ : /\d (o|Ko|Mo|Go)\b/);

    const ceilings = await page.getByTestId('catalog-assistant-deposit-form').innerText();
    expect(ceilings).not.toContain('128');
    expect(ceilings).toContain(french ? 'de 99,75 Mo au plus chacun' : '99.75 MB each');
    await page.getByTestId('catalog-assistant-deposit-supplier').selectOption('new');
    await page.getByTestId('catalog-assistant-deposit-name').fill(`${PREFIX}dropzone-sizes`);
    await capture(page, 'zone-3-files-units');
  });

  test('5. the form without script sent twice by a double click makes one deposit', async ({ browser }) => {
    const plain = await browser.newContext({ ignoreHTTPSErrors: true, locale: 'en-US', javaScriptEnabled: false, viewport: { width: 1440, height: 900 } });
    const tab = await plain.newPage();
    await loginAdmin(tab, MERCHANT);
    await tab.goto('/admin/catalog-assistant/deposit');
    const fields = {
      _token: await tab.locator('form[data-testid="catalog-assistant-deposit-form"] input[name="_token"]').inputValue(),
      submission: await tab.locator('form[data-testid="catalog-assistant-deposit-form"] input[name="submission"]').inputValue(),
      supplier: 'new',
      model_name: `${PREFIX}dropzone-twice`,
    };
    const send = () => plain.request.post('/admin/catalog-assistant/deposit', { multipart: { ...fields, 'files[]': csv('twice.csv', 1) }, maxRedirects: 0 });
    // The browser kit of a double click leaves the first request in flight: the two sends are made together
    const answers = await Promise.all([send(), send()]);
    const locations = answers.map((answer) => answer.headers()['location']);
    expect(answers.map((answer) => answer.status())).toEqual([302, 302]);
    expect(locations[0]).toMatch(/\/deposit\/\d+$/);
    expect(locations[1], 'the second send leads to the deposit of the first').toBe(locations[0]);
    await plain.close();

    expect(await count(`SELECT COUNT(*) FROM catalog_assistant_deposit WHERE model_name = ${quote(`${PREFIX}dropzone-twice`)}`), 'one deposit for a double click').toBe(1);
  });
});

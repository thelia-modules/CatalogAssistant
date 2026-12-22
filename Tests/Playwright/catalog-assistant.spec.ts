import { expect, test, type BrowserContext, type Locator, type Page } from '@playwright/test';
import * as path from 'node:path';
import {
  MERCHANT,
  PREFIX,
  count,
  expectNothingRemains,
  fixture,
  insertAdminWithoutPublish,
  insertSupplierModel,
  loginAdmin,
  modelId,
  purge,
  scalar,
  seedReviewShop,
  seedSeries,
  sql,
  type ReviewShop,
} from './helpers';

/**
 * The screens of the catalog assistant, driven in a browser on the shop of development.
 *
 *  1. the Tools menu leads to the list of the supplier models
 *  2. two files are deposited on a known model: recognised, analysed in the background, no question and no AI call
 *  3. simulation (preview of the catalog import), real import refused without the box and accepted with it
 *  4. review of 120 sheets: tabs, pages, texts, reasons, bulk validation, corrections, change of template, going online
 *  5. an administrator without the publication right reads the sheets and can change nothing
 *  6. the series of questions of an analysis (rows posted in the base): one at a time, certainty, columns and examples, one answer
 *  7. the writing estimate and the feature reference, read without launching anything
 *
 * Data: models, products, categories, brands, features, attributes, templates and one administrator, all prefixed
 * with "e2e-ca-"; the purge removes them (and the files of the deposits) before and after the run. No AI provider is
 * called: the models are known, the files bring no new value, and the specs check the usage log stays empty.
 */
const CAPTURES = process.env.CAPTURES_DIR ?? path.resolve(__dirname, '../../../../../var/t550/captures');
const READER = { username: `${PREFIX}reader`, password: 'e2e-ca-Reader-4242' };

/** The screen alone, without the debug toolbar of the dev kernel, at the size the merchant sees it. */
async function capture(page: Page, name: string, tall = false): Promise<void> {
  await page.addStyleTag({ content: '.sf-toolbar, #sfwdt, .sf-toolbarreset { display: none !important; }' });

  // A long table is captured as the merchant first sees it: the top of the content area, 1200 px by 820.
  if (tall) {
    await page.evaluate(() => window.scrollTo(0, 0));
    await page.screenshot({ path: path.join(CAPTURES, `${name}.png`), clip: { x: 240, y: 60, width: 1200, height: 820 } });

    return;
  }

  const target = page.locator('[data-testid^="catalog-assistant-"][data-testid$="-page"]').first();
  await target.screenshot({ path: path.join(CAPTURES, `${name}.png`) });
}


/**
 * Runs an action that submits a form and waits for the page the server redirects to: a marker set on the page
 * that is left disappears with it, so what the test reads next (a flash, a row) belongs to the new page.
 */
async function submitPage(page: Page, action: () => Promise<void>): Promise<void> {
  await page.evaluate(() => ((window as unknown as { __left?: boolean }).__left = true));
  await action();
  await page.waitForFunction(() => undefined === (window as unknown as { __left?: boolean }).__left, null, { timeout: 60_000 });
  await page.waitForLoadState('domcontentloaded');
}

/** Deposits the two files of the supplier on the model of the specs and returns the address of the deposit page. */
async function depositTheTwoFiles(page: Page): Promise<string> {
  await page.goto('/admin/catalog-assistant/deposit');
  await page.getByTestId('catalog-assistant-deposit-supplier').selectOption({ label: `${PREFIX}acme` });
  await page.getByTestId('catalog-assistant-deposit-files').setInputFiles([fixture('acme_tarif_e2e.csv'), fixture('acme_caracteristiques_e2e.csv')]);
  await Promise.all([page.waitForURL(/\/deposit\/\d+$/), page.getByTestId('catalog-assistant-deposit-submit').click()]);

  return page.url();
}

const REVIEW = (shop: ReviewShop, query = ''): string => `/admin/catalog-assistant/model/${shop.model}/review?template=${shop.templateHelmets}${query}`;

async function dialogSubmit(page: Page, testid: string): Promise<void> {
  await page.getByTestId(`catalog-assistant-review-${testid}`).click();
  const submit = page.getByTestId(`catalog-assistant-review-${testid}-dialog-submit`);
  await expect(submit).toBeVisible();
  await submitPage(page, () => submit.click());
}

test.describe('Catalog assistant: screens', () => {
  test.describe.configure({ mode: 'serial' });

  let context: BrowserContext;
  let page: Page;
  let shop: ReviewShop;
  let acmeId: number;
  let aiUsageBefore: number;

  test.beforeAll(async ({ browser }) => {
    test.setTimeout(240_000);
    await purge();
    aiUsageBefore = await count('SELECT COUNT(*) FROM ai_usage_log');
    shop = await seedReviewShop(`${PREFIX}review`);
    acmeId = await insertSupplierModel(`${PREFIX}acme`);
    await insertAdminWithoutPublish(READER.username, READER.password);
    context = await browser.newContext({ ignoreHTTPSErrors: true, locale: 'en-US', viewport: { width: 1440, height: 900 } });
    page = await context.newPage();
    await loginAdmin(page, MERCHANT);
  });

  test.afterAll(async () => {
    await context?.close();
    const aiUsageAfter = await count('SELECT COUNT(*) FROM ai_usage_log');
    await purge();
    await expectNothingRemains();
    expect(aiUsageAfter, 'no call reached an AI provider').toBe(aiUsageBefore);
  });

  test('1. the Tools menu leads to the list of the supplier models', async () => {
    await page.goto('/admin');
    await page.getByTestId('bo-nav-tools').click();
    const entry = page.locator('nav a[href$="/admin/catalog-assistant"]');
    await expect(entry).toBeVisible();
    await Promise.all([page.waitForURL(/\/admin\/catalog-assistant$/), entry.click()]);

    await expect(page.getByTestId('catalog-assistant-models-table')).toBeVisible();
    // The shop may hold models of its own.
    const rows = page.getByTestId('catalog-assistant-models-row').filter({ hasText: PREFIX });
    await expect(rows).toHaveCount(2);

    const review = rows.filter({ hasText: `${PREFIX}review` });
    await expect(review.getByTestId('catalog-assistant-models-sheets')).toHaveText('127');
    await expect(review.getByTestId('catalog-assistant-models-to-review')).toHaveText('12');
    await expect(review.getByTestId('catalog-assistant-models-review')).toHaveAttribute('href', new RegExp(`/model/${shop.model}/review$`));
    await expect(review.getByTestId('catalog-assistant-models-writing')).toHaveAttribute('href', new RegExp(`/model/${shop.model}/writing$`));
    await expect(review.getByTestId('catalog-assistant-models-features')).toHaveAttribute('href', new RegExp(`/model/${shop.model}/features$`));

    const acme = rows.filter({ hasText: `${PREFIX}acme` });
    await expect(acme.getByTestId('catalog-assistant-models-sheets')).toHaveText('0');
    await expect(acme.getByTestId('catalog-assistant-models-last-deposit')).not.toHaveText(/\d{4}-/);

    await expect(page.getByTestId('catalog-assistant-models-new-deposit')).toHaveAttribute('href', /\/admin\/catalog-assistant\/deposit$/);
    await capture(page, '1-liste-des-modeles');
  });

  test('2. two files deposited on a known model are recognised, analysed in the background and raise no question', async () => {
    await page.goto('/admin/catalog-assistant');
    await Promise.all([page.waitForURL(/\/deposit$/), page.getByTestId('catalog-assistant-models-new-deposit').click()]);

    await expect(page.getByTestId('catalog-assistant-deposit-form')).toBeVisible();
    await page.getByTestId('catalog-assistant-deposit-supplier').selectOption({ label: `${PREFIX}acme` });
    await page.getByTestId('catalog-assistant-deposit-files').setInputFiles([fixture('acme_tarif_e2e.csv'), fixture('acme_caracteristiques_e2e.csv')]);
    await capture(page, '2a-depot-formulaire');
    await Promise.all([page.waitForURL(/\/deposit\/\d+$/), page.getByTestId('catalog-assistant-deposit-submit').click()]);

    await expect(page.getByTestId('bo-flash-success')).toBeVisible();
    await expect(page.getByTestId('catalog-assistant-deposit-file-name')).toHaveText(['acme_tarif_e2e.csv', 'acme_caracteristiques_e2e.csv']);
    await expect(page.getByTestId('catalog-assistant-deposit-supplier')).toContainText(`${PREFIX}acme`);
    await expect(page.getByTestId('catalog-assistant-deposit-recognized')).toContainText(`${PREFIX}acme`);
    await expect(page.getByTestId('catalog-assistant-deposit-analysis-none')).toBeVisible();

    // The files sit in a folder of the project that the web server does not serve, readable by their owner only.
    expect(await count(`SELECT COUNT(*) FROM catalog_assistant_deposit WHERE supplier_model_id = ${acmeId} AND files LIKE '%/var/catalog-assistant/deposits/%'`)).toBe(1);

    await page.getByTestId('catalog-assistant-deposit-analyse').click();
    // Handed to the queue of the heavy jobs: when a worker takes it the page refreshes by itself until it is done.
    await expect(page.getByTestId('catalog-assistant-deposit-analysis-status')).toHaveAttribute('data-status', 'done', { timeout: 90_000 });
    await expect(page.getByTestId('catalog-assistant-deposit-model-ready')).toBeVisible();
    await expect(page.getByTestId('catalog-assistant-deposit-requests-value')).toHaveText('0');
    await expect(page.getByTestId('catalog-assistant-deposit-cost-value')).toHaveText(/^\D*0([.,]0+)?\D*$/);
    await expect(page.getByTestId('catalog-assistant-deposit-series-link')).toHaveCount(0);
    expect(await scalar(`SELECT CONCAT(status, ':', JSON_VALUE(outcome, '$.requests')) FROM catalog_assistant_analysis_run ORDER BY id DESC LIMIT 1`)).toBe('done:0');
    expect(await count('SELECT COUNT(*) FROM ai_usage_log')).toBe(aiUsageBefore);
    await capture(page, '2b-depot-analyse');
  });

  test('3. the simulation opens the preview, the real import is refused without the box and creates the products with it', async () => {
    test.setTimeout(240_000);
    const depositUrl = await depositTheTwoFiles(page);
    expect(await count(`SELECT COUNT(*) FROM product WHERE ref LIKE '${PREFIX}%' AND ref NOT LIKE '${PREFIX}r%'`)).toBe(0);

    await expect(page.getByTestId('catalog-assistant-deposit-import-wait')).toBeVisible();
    await expect(page.getByTestId('catalog-assistant-deposit-import-form')).toHaveCount(0);
    await page.getByTestId('catalog-assistant-deposit-simulate').click();
    await expect(page.getByTestId('catalog-assistant-deposit-simulation-status')).toHaveAttribute('data-status', 'done', { timeout: 120_000 });
    const preview = page.getByTestId('catalog-assistant-deposit-simulation-link');
    await expect(preview).toBeVisible();
    await expect(page.getByTestId('catalog-assistant-deposit-simulation-right')).toBeVisible();

    // The preview is the screen of the catalog import: five lines to create, the spare part left out, nothing written.
    await Promise.all([page.waitForURL(/\/admin\/csv-importer\/job\/\d+/), preview.click()]);
    await expect(page.getByTestId('csv-importer-simulation-notice')).toBeVisible();
    await expect(page.getByTestId('csv-importer-count-created')).toHaveText('5');
    await expect(page.getByTestId('csv-importer-count-skipped')).toHaveText('1');
    await expect(page.getByTestId('csv-importer-count-failed')).toHaveText('0');
    expect(await count(`SELECT COUNT(*) FROM product WHERE ref LIKE '${PREFIX}100%' OR ref LIKE '${PREFIX}200%'`), 'a simulation writes nothing').toBe(0);

    await page.goto(depositUrl);
    await expect(page.getByTestId('catalog-assistant-deposit-import-form')).toBeVisible();

    // Without the box: refused by the server, nothing created.
    await page.evaluate(() => document.querySelector('[data-testid="catalog-assistant-deposit-confirm"]')?.removeAttribute('required'));
    await page.getByTestId('catalog-assistant-deposit-import').click();
    await expect(page.getByTestId('bo-flash-danger').or(page.getByTestId('bo-flash-error')).or(page.getByTestId('bo-flash-warning'))).toBeVisible();
    expect(await count(`SELECT COUNT(*) FROM product WHERE ref LIKE '${PREFIX}100%' OR ref LIKE '${PREFIX}200%'`), 'no box, no import').toBe(0);
    expect(await count(`SELECT COUNT(*) FROM catalog_assistant_deposit WHERE supplier_model_id = ${acmeId} AND import_job_id IS NOT NULL`)).toBe(0);

    await page.getByTestId('catalog-assistant-deposit-confirm').check();
    await capture(page, '3a-depot-simulation-et-import');
    await page.getByTestId('catalog-assistant-deposit-import').click();
    await expect(page.getByTestId('catalog-assistant-deposit-import-status')).toHaveAttribute('data-status', 'done', { timeout: 120_000 });
    await expect(page.getByTestId('catalog-assistant-deposit-writing-link')).toBeVisible();
    await expect(page.getByTestId('catalog-assistant-deposit-review-link')).toBeVisible();

    expect(await count(`SELECT COUNT(*) FROM product WHERE ref IN ('${PREFIX}100', '${PREFIX}200')`)).toBe(2);
    expect(await count(`SELECT COUNT(*) FROM product_sale_elements WHERE ref LIKE '${PREFIX}100-%' OR ref LIKE '${PREFIX}200-%'`)).toBe(5);
    expect(await count(`SELECT COUNT(*) FROM product WHERE ref LIKE '${PREFIX}900%'`), 'the family that is not sold is left out').toBe(0);
    expect(await count(`SELECT COUNT(*) FROM catalog_assistant_sheet_state WHERE supplier_model_id = ${acmeId} AND state = 'imported'`)).toBe(2);
    expect(await count('SELECT COUNT(*) FROM ai_usage_log')).toBe(aiUsageBefore);
    await capture(page, '3b-depot-importe');

    await page.goto('/admin/catalog-assistant');
    await expect(page.getByTestId('catalog-assistant-models-row').filter({ hasText: `${PREFIX}acme` }).getByTestId('catalog-assistant-models-sheets')).toHaveText('2');
  });

  test('4. 120 sheets are reviewed page by page, validated, corrected, moved to another template and put online', async () => {
    test.setTimeout(240_000);
    const rows = page.getByTestId('catalog-assistant-review-row');
    // The dialogs of "validate all" and "put online" send the merchant back to the tab and the page he left.
    const expectBackOnPage = async (own: Locator, action: string, pageNumber: number): Promise<void> => {
      await expect(own, `${action}: back on the tab the merchant was on`).toHaveClass(/active/);
      await expect(page, `${action}: back on the page the merchant was on`).toHaveURL(new RegExp(`page=${pageNumber}(&|$)`));
    };
    const statesOf = async (state: string, template = shop.templateHelmets): Promise<number> =>
      await count(`SELECT COUNT(*) FROM catalog_assistant_sheet_state s JOIN product p ON p.id = s.product_id WHERE s.supplier_model_id = ${shop.model} AND s.state = '${state}' AND p.template_id = ${template}`);

    // Tabs: the sheets of each template, and the number of those to review.
    await page.goto(REVIEW(shop));
    const tabs = page.getByTestId('catalog-assistant-review-tab');
    await expect(tabs).toHaveCount(3);
    const tab = (template: number): Locator => page.locator(`[data-testid="catalog-assistant-review-tab"][data-template-id="${template}"]`);
    await expect(tab(shop.templateHelmets)).toHaveClass(/active/);
    await expect(tab(shop.templateHelmets).getByTestId('catalog-assistant-review-tab-count')).toHaveText('120');
    await expect(tab(shop.templateHelmets).getByTestId('catalog-assistant-review-tab-to-review')).toHaveText('10');
    await expect(tab(shop.templateGloves).getByTestId('catalog-assistant-review-tab-count')).toHaveText('5');
    await expect(tab(0).getByTestId('catalog-assistant-review-tab-count')).toHaveText('2');
    await expect(page.getByTestId('catalog-assistant-review-total')).toContainText('120');

    // First page: 50 rows; an extract unfolds into the whole text; the features are pills.
    await expect(rows).toHaveCount(50);
    await expect(page.getByTestId('catalog-assistant-review-reference').first()).toHaveText(`${PREFIX}rv-001`);
    const folded = rows.filter({ has: page.locator('details[data-testid="catalog-assistant-review-text"]') }).filter({ hasText: '…' }).first();
    await expect(folded.getByTestId('catalog-assistant-review-description')).toBeHidden();
    const excerptLength = (await folded.getByTestId('catalog-assistant-review-excerpt').innerText()).length;
    await folded.getByTestId('catalog-assistant-review-excerpt').click();
    await expect(folded.getByTestId('catalog-assistant-review-description')).toBeVisible();
    expect((await folded.getByTestId('catalog-assistant-review-description').innerText()).length).toBeGreaterThan(excerptLength);
    const pills = rows.first().getByTestId('catalog-assistant-review-feature');
    await expect(pills).toHaveCount(2);
    await expect(pills.first()).toContainText('ABS');
    await expect(rows.first().getByTestId('catalog-assistant-review-variants')).toHaveText('2');
    await expect(rows.first().getByTestId('catalog-assistant-review-category')).toContainText('Jet');
    await expect(rows.first().getByTestId('catalog-assistant-review-brand')).toContainText('Acme');
    // At 1440 px every column is on screen: the table does not scroll sideways, the state of the last column is in view.
    const scroller = page.locator('.table-responsive').first();
    expect(await scroller.evaluate((node) => node.scrollWidth - node.clientWidth)).toBeLessThanOrEqual(0);
    await expect(rows.first().getByTestId('catalog-assistant-review-status')).toBeInViewport();
    await capture(page, '4a-relecture-page-1-f16', true);

    // Page 3: the last 20 sheets, the ten to review stand out with their reasons.
    await page.getByTestId('catalog-assistant-review-pagination').locator('a.page-link[href*="page=3"]').first().click();
    await expect(page).toHaveURL(/page=3/);
    await expect(rows).toHaveCount(20);
    await expect(page.getByTestId('catalog-assistant-review-reference').first()).toHaveText(`${PREFIX}rv-101`);
    const toReview = page.locator('[data-testid="catalog-assistant-review-row"][data-status="to_review"]');
    await expect(toReview).toHaveCount(10);
    await expect(toReview.first()).toHaveClass(/table-warning/);
    await expect(toReview.first().getByTestId('catalog-assistant-review-reason')).toHaveCount(2);
    // The reasons are keys of the catalogue of the module, shown in the language of the administrator.
    await expect(toReview.first().getByTestId('catalog-assistant-review-reasons')).toContainText('sans catégorie');
    await expect(toReview.first().getByTestId('catalog-assistant-review-reasons')).toContainText('modifié à la main');
    await expect(rows.filter({ hasNot: page.locator('[data-status="to_review"]') }).last()).not.toHaveClass(/table-warning/);
    await capture(page, '4b-relecture-page-3-a-verifier-f16', true);

    // Three sheets ticked on the first page, then validated: only those three.
    await page.goto(REVIEW(shop));
    const selected = page.locator('[data-bo-bulk-select-target="count"]');
    await expect(selected).toHaveText('0');
    await expect(page.getByTestId('catalog-assistant-review-selection')).toBeHidden();
    for (const index of [0, 1, 2]) await rows.nth(index).getByTestId('catalog-assistant-review-select').check();
    await expect(selected).toHaveText('3');
    await expect(page.getByTestId('catalog-assistant-review-selection')).toBeVisible();
    await submitPage(page, () => page.getByTestId('catalog-assistant-review-validate').click());
    await expect(page.getByTestId('bo-flash-success')).toBeVisible();
    expect(await statesOf('validated')).toBe(3);
    await expect(rows.first().getByTestId('catalog-assistant-review-status')).toHaveAttribute('class', /text-bg-success/);

    // "Validate all": every imported sheet of the tab, the ten sheets to review stay to review; the merchant comes back
    // to the second page of the tab, not to the first one.
    await page.goto(REVIEW(shop, '&page=2'));
    await dialogSubmit(page, 'validate-all');
    await expect(page.getByTestId('bo-flash-success')).toBeVisible();
    await expectBackOnPage(tab(shop.templateHelmets), 'validate-all', 2);
    expect(await statesOf('validated')).toBe(110);
    expect(await statesOf('to_review')).toBe(10);
    expect(await statesOf('imported')).toBe(0);
    await page.goto(REVIEW(shop, '&status=to_review'));
    await expect(rows).toHaveCount(10);

    // Correction in place: the category of a sheet, then the value of one of its features.
    await page.goto(REVIEW(shop));
    const sheet = rows.filter({ hasText: `${PREFIX}rv-005` });
    const productId = Number(await sheet.getAttribute('data-product-id'));
    await sheet.locator('summary', { hasText: /Corriger|Correct/ }).click();
    const categoryForm = page.getByTestId(`catalog-assistant-review-correct-category-${productId}`);
    await categoryForm.locator('input[name="value"]').fill(String(shop.categoryFull));
    await submitPage(page, () => categoryForm.locator('button[type="submit"]').click());
    await expect(page.getByTestId('bo-flash-success')).toBeVisible();
    expect(await count(`SELECT category_id FROM product_category WHERE product_id = ${productId} AND default_category = 1`)).toBe(shop.categoryFull);
    await expect(rows.filter({ hasText: `${PREFIX}rv-005` }).getByTestId('catalog-assistant-review-category')).toContainText(/Full face|Integral/);

    const featureForm = page.locator(`[data-testid^="catalog-assistant-review-correct-feature-${productId}-"]`).first();
    await rows.filter({ hasText: `${PREFIX}rv-005` }).locator('summary', { hasText: /Corriger|Correct/ }).click();
    await featureForm.locator('input[name="value"]').fill('Carbon');
    await submitPage(page, () => featureForm.locator('button[type="submit"]').click());
    await expect(page.getByTestId('bo-flash-success')).toBeVisible();
    await expect(rows.filter({ hasText: `${PREFIX}rv-005` }).getByTestId('catalog-assistant-review-feature').first()).toContainText('Carbon');
    expect(await count(`SELECT COUNT(*) FROM feature_product fp JOIN feature_av_i18n a ON a.id = fp.feature_av_id AND a.locale = 'en_US' WHERE fp.product_id = ${productId} AND a.title = 'Carbon'`)).toBe(1);

    // Change of template: a page shows what it removes, cancelling changes nothing, confirming does.
    const moved = rows.filter({ hasText: `${PREFIX}rv-006` });
    const movedId = Number(await moved.getAttribute('data-product-id'));
    await moved.locator('summary', { hasText: /Corriger|Correct/ }).click();
    const templateForm = page.getByTestId(`catalog-assistant-review-correct-template-${movedId}`);
    await templateForm.locator('input[name="value"]').fill(String(shop.templateGloves));
    await submitPage(page, () => templateForm.locator('button[type="submit"]').click());
    const impact = page.getByTestId('catalog-assistant-review-impact');
    await expect(impact).toBeVisible();
    await expect(impact).toHaveAttribute('data-feature-values', '1');
    await expect(impact).toHaveAttribute('data-variants', '0');
    await capture(page, '4c-relecture-confirmation-gabarit');
    expect(await count(`SELECT template_id FROM product WHERE id = ${movedId}`), 'nothing is written before the confirmation').toBe(shop.templateHelmets);
    await submitPage(page, () => page.getByTestId('catalog-assistant-review-confirm-template-cancel').click());
    expect(await count(`SELECT template_id FROM product WHERE id = ${movedId}`)).toBe(shop.templateHelmets);

    await rows.filter({ hasText: `${PREFIX}rv-006` }).locator('summary', { hasText: /Corriger|Correct/ }).click();
    await templateForm.locator('input[name="value"]').fill(String(shop.templateGloves));
    await submitPage(page, () => templateForm.locator('button[type="submit"]').click());
    await submitPage(page, () => page.getByTestId('catalog-assistant-review-confirm-template-submit').click());
    await expect(page.getByTestId('bo-flash-success')).toBeVisible();
    expect(await count(`SELECT template_id FROM product WHERE id = ${movedId}`)).toBe(shop.templateGloves);
    expect(await count(`SELECT COUNT(*) FROM feature_product WHERE product_id = ${movedId}`), 'only the value the new template holds is kept').toBe(1);
    await expect(rows.filter({ hasText: `${PREFIX}rv-006` })).toHaveCount(0);
    await expect(tab(shop.templateHelmets).getByTestId('catalog-assistant-review-tab-count')).toHaveText('119');

    // Going online: the validated sheets of the tab become visible, the ten to review do not.
    const validated = await statesOf('validated');
    expect(validated).toBe(109);
    await capture(page, '4d-relecture-avant-mise-en-ligne-f16', true);
    await page.goto(REVIEW(shop, '&page=2'));
    await dialogSubmit(page, 'publish-tab');
    await expect(page.getByTestId('bo-flash-success')).toBeVisible();
    await expectBackOnPage(tab(shop.templateHelmets), 'publish-tab', 2);
    expect(await count(`SELECT COUNT(*) FROM product WHERE template_id = ${shop.templateHelmets} AND visible = 1`)).toBe(validated);
    expect(await statesOf('online')).toBe(validated);
    expect(await statesOf('to_review')).toBe(10);
    expect(await count(`SELECT COUNT(*) FROM product p JOIN catalog_assistant_sheet_state s ON s.product_id = p.id WHERE s.state = 'to_review' AND p.visible = 1`)).toBe(0);
    expect(await count(`SELECT visible FROM product WHERE id = ${movedId}`), 'a sheet of another tab stays offline').toBe(0);
    await page.goto(REVIEW(shop));
    await expect(rows).toHaveCount(10);
    await expect(page.locator('[data-testid="catalog-assistant-review-row"][data-status="to_review"]')).toHaveCount(10);
  });

  test('5. an administrator without the publication right reads the sheets and cannot act on them', async ({ browser }) => {
    const readerContext = await browser.newContext({ ignoreHTTPSErrors: true, locale: 'en-US', viewport: { width: 1440, height: 900 } });
    const reader = await readerContext.newPage();
    const stateBefore = await sql(`SELECT state, COUNT(*) FROM catalog_assistant_sheet_state WHERE supplier_model_id = ${shop.model} GROUP BY state ORDER BY state`);

    try {
      await loginAdmin(reader, READER);
      await reader.goto(REVIEW(shop, '&status=to_review'));
      await expect(reader.getByTestId('catalog-assistant-review-page')).toBeVisible();
      await expect(reader.getByTestId('catalog-assistant-review-row')).toHaveCount(10);
      await expect(reader.getByTestId('catalog-assistant-review-reason').first()).toBeVisible();
      for (const absent of ['actions', 'validate', 'validate-all', 'publish-tab', 'publish-all', 'select', 'select-all']) {
        await expect(reader.getByTestId(`catalog-assistant-review-${absent}`), absent).toHaveCount(0);
      }
      await expect(reader.locator('summary', { hasText: /Corriger|Correct/ })).toHaveCount(0);
      await expect(reader.locator('form[action*="/review/"]')).toHaveCount(0);
      await capture(reader, '5-relecture-lecture-seule', true);

      // The server refuses the write too, whatever the page offers: the token is the one of the session.
      const token = await reader.locator('meta[name="bo-token"]').getAttribute('content');
      const status = await reader.evaluate(
        async ({ url, token }) => (await fetch(url, { method: 'POST', body: new URLSearchParams({ _token: token ?? '', template: 'all', confirm: '1' }), redirect: 'manual' })).status,
        { url: `/admin/catalog-assistant/model/${shop.model}/review/publish`, token },
      );
      expect(status).toBe(403);
      expect(await sql(`SELECT state, COUNT(*) FROM catalog_assistant_sheet_state WHERE supplier_model_id = ${shop.model} GROUP BY state ORDER BY state`)).toBe(stateBefore);

      // The module right still reads the other screens: the list and the writing estimate.
      await reader.goto('/admin/catalog-assistant');
      await expect(reader.getByTestId('catalog-assistant-models-row').filter({ hasText: PREFIX })).toHaveCount(2);
    } finally {
      await readerContext.close();
    }
  });

  test('6. the questions of an analysis are asked one at a time with their certainty, above the table of the columns', async () => {
    const depositUrl = await depositTheTwoFiles(page);
    const series = await seedSeries(acmeId, Number(depositUrl.split('/').pop()));

    await page.goto(`/admin/catalog-assistant/series/${series}`);
    await expect(page.getByTestId('catalog-assistant-series-status')).toHaveAttribute('data-status', 'open');
    const columns = page.getByTestId('catalog-assistant-series-column');
    expect(await columns.count()).toBeGreaterThanOrEqual(10);
    // The table of the columns is folded under the thread of the questions.
    await page.getByTestId('catalog-assistant-series-columns').locator('> summary').click();
    const description = columns.filter({ has: page.getByTestId('catalog-assistant-series-column-header').getByText('Descriptif', { exact: true }) });
    await expect(description.getByTestId('catalog-assistant-series-column-proposed')).toBeVisible();
    await expect(description.getByTestId('catalog-assistant-series-column-examples')).toContainText('Jet helmet in ABS');
    const questions = page.getByTestId('catalog-assistant-series-question');
    await expect(questions).toHaveCount(3);
    // The thread asks one question at a time: only the current one carries its certainty.
    const current = page.locator('[data-testid="catalog-assistant-series-question"][data-state="current"]');
    await expect(current.getByTestId('catalog-assistant-series-certainty')).toContainText('97');
    await expect(page.getByTestId('catalog-assistant-series-deposit-link')).toHaveAttribute('href', new RegExp(`/deposit/${depositUrl.split('/').pop()}$`));
    await capture(page, '2c-serie-questions');

    // One answer is written in the model, the other questions stay open.
    await current.locator('[data-testid="catalog-assistant-series-choice"][data-proposed="1"]').click();
    await expect(page.getByTestId('catalog-assistant-series-given')).toHaveCount(1);
    await expect(questions).toHaveCount(2);
    await expect(current.getByTestId('catalog-assistant-series-certainty')).toContainText('92');
  });

  test('7. the writing estimate states what a run would cost before it is launched, nothing is launched', async () => {
    await page.goto(`/admin/catalog-assistant/model/${shop.model}/writing`);
    await expect(page.getByTestId('catalog-assistant-writing-page')).toBeVisible();
    await expect(page.getByTestId('catalog-assistant-writing-estimate')).toBeVisible();
    await expect(page.getByTestId('catalog-assistant-writing-estimate-sheets')).toHaveText(/^\d+$/);
    await expect(page.getByTestId('catalog-assistant-writing-confirm')).not.toBeChecked();
    await expect(page.getByTestId('catalog-assistant-writing-no-run')).toBeVisible();
    await capture(page, '6-redaction');
    expect(await count(`SELECT COUNT(*) FROM catalog_assistant_writing_run WHERE supplier_model_id = ${shop.model}`)).toBe(0);

    await page.goto(`/admin/catalog-assistant/model/${shop.model}/features`);
    await expect(page.getByTestId('catalog-assistant-features-page')).toBeVisible();
    await capture(page, '7-referentiel-caracteristiques');
    expect(await count('SELECT COUNT(*) FROM ai_usage_log')).toBe(aiUsageBefore);
  });
});

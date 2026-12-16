import { expect, test, type BrowserContext, type Page } from '@playwright/test';
import * as path from 'node:path';
import { MERCHANT, PREFIX, count, expectNothingRemains, loginAdmin, purge, quote } from './helpers';
import { seedSeries } from './series-fixtures';

/**
 * The questions of an analysis as a thread, driven in a browser on the shop of development.
 *
 *  1. two questions are answered, the first by "Other..." with a free category, the second by the proposed button: the
 *     thread moves on to the next question each time, keeps what was answered in clear, and the progress follows
 *  2. an answer is changed with the "change" link: the question is reopened in the thread, the new answer replaces the old one in the
 *     thread and in the model, and the column that goes to the price, left out, then put back, leaves the model as it was
 *  3. the series is finished with the proposed answers of what is left: the thread stays, without a button
 *
 * The series and its model are made in the database (no AI is called) and named with the E2E prefix, so the purge removes them.
 */
const CAPTURES = process.env.CAPTURES_DIR ?? path.resolve(__dirname, '../../../../../var/t550/v5g');

async function capture(page: Page, name: string): Promise<void> {
  await page.addStyleTag({ content: '.sf-toolbar, #sfwdt, .sf-toolbarreset { display: none !important; }' });
  await page.screenshot({ path: path.join(CAPTURES, `${name}.png`), fullPage: true });
}

test.describe('thread of the questions of a series', () => {
  test.describe.configure({ mode: 'serial' });

  let context: BrowserContext;
  let page: Page;
  let seriesUrl: string;
  let seriesId: number;

  test.beforeAll(async ({ browser }) => {
    await purge();
    seriesId = await seedSeries(`${PREFIX}thread`);
    seriesUrl = `/admin/catalog-assistant/series/${seriesId}`;
    context = await browser.newContext({ ignoreHTTPSErrors: true, locale: 'en-US', viewport: { width: 1440, height: 900 } });
    page = await context.newPage();
    await loginAdmin(page, MERCHANT);
  });

  test.afterAll(async () => {
    await context?.close();
    await purge();
    await expectNothingRemains();
  });

  test('1. two questions answered, one by "Other...", the thread moves on and the progress follows', async () => {
    const errors: string[] = [];
    page.on('pageerror', (error) => errors.push(error.message));

    await page.goto(seriesUrl);
    await expect(page.locator('[data-thread-ready="1"]')).toHaveCount(1);
    await expect(page.getByTestId('catalog-assistant-series-opening')).toContainText('6 question');
    await expect(page.locator('[data-state="current"] [data-testid="catalog-assistant-series-number"]')).toHaveText('Question 1/6');
    await expect(page.getByTestId('catalog-assistant-series-progress-text')).toHaveAttribute('data-answered', '0');
    await capture(page, 'apres-debut');

    // Answer 1: "Other..." opens the free field of a category, which takes the focus.
    const current = page.locator('[data-state="current"]');
    await current.getByTestId('catalog-assistant-series-other-open').click();
    await expect(current.getByTestId('catalog-assistant-series-category')).toBeFocused();
    await current.getByTestId('catalog-assistant-series-category').fill(`${PREFIX}Visors > ${PREFIX}Pivot`);
    await current.getByTestId('catalog-assistant-series-answer').click();
    await page.waitForURL(/#series-current-question$/);

    await expect(page.locator('[data-state="current"] [data-testid="catalog-assistant-series-number"]')).toHaveText('Question 2/6');
    await expect(page.locator('#series-current-question')).toBeFocused();
    await expect(page.getByTestId('catalog-assistant-series-given')).toHaveCount(1);
    await expect(page.getByTestId('catalog-assistant-series-given').first()).toHaveAttribute('data-other', '1');
    await expect(page.getByTestId('catalog-assistant-series-given').first()).toContainText(`${PREFIX}Visors > ${PREFIX}Pivot`);
    await expect(page.getByTestId('catalog-assistant-series-progress-text')).toHaveAttribute('data-answered', '1');

    // Answer 2: the proposed button.
    const proposed = page.locator('[data-state="current"] [data-testid="catalog-assistant-series-choice"][data-proposed="1"]');
    await expect(proposed).toHaveCount(1);
    await proposed.click();
    await expect(page.locator('[data-state="current"] [data-testid="catalog-assistant-series-number"]')).toHaveText('Question 3/6');
    await expect(page.getByTestId('catalog-assistant-series-given')).toHaveCount(2);
    await expect(page.getByTestId('catalog-assistant-series-progress-text')).toHaveAttribute('data-answered', '2');
    await expect(page.locator('#series-current-question')).toBeFocused();
    await capture(page, 'apres-deux-reponses');

    await page.locator('[data-state="current"]').getByTestId('catalog-assistant-series-other-open').click();
    await expect(page.locator('[data-state="current"] details[open]')).toHaveCount(1);
    await capture(page, 'apres-autre-ouvert');

    expect(errors).toEqual([]);
    expect(await count(`SELECT COUNT(*) FROM catalog_assistant_analysis_question WHERE series_id = ${seriesId} AND status = 'answered'`)).toBe(2);
    expect(await count(`SELECT COUNT(*) FROM catalog_assistant_analysis_question WHERE series_id = ${seriesId} AND status = 'answered' AND given_answer LIKE ${quote(`%${PREFIX}Visors%`)}`)).toBe(1);
  });

  test('2. an answer is changed: the question reopens in the thread, the new answer takes its place', async () => {
    const errors: string[] = [];
    page.on('pageerror', (error) => errors.push(error.message));
    const given = (id: string) => page.locator(`[data-testid="catalog-assistant-series-given"][data-question="${id}"]`);
    const modelHas = async (column: string, text: string) =>
      await count(`SELECT COUNT(*) FROM catalog_assistant_supplier_model m INNER JOIN catalog_assistant_analysis_series s ON s.supplier_model_id = m.id WHERE s.id = ${seriesId} AND m.${column} LIKE ${quote(`%${text}%`)}`);

    await page.goto(seriesUrl);
    await expect(page.locator('[data-thread-ready="1"]')).toHaveCount(1);

    // Two answers are in the thread; only the family can be changed, the grouping stays in the model.
    await expect(page.getByTestId('catalog-assistant-series-given')).toHaveCount(2);
    await expect(page.getByTestId('catalog-assistant-series-revise')).toHaveCount(1);
    await expect(page.getByTestId('catalog-assistant-series-status')).not.toHaveText(/^(Open|Ouvrir)$/);

    const family = (await page.getByTestId('catalog-assistant-series-answered-question').first().getAttribute('data-question')) ?? '';
    await page.getByTestId('catalog-assistant-series-revise').click();
    await expect(page).toHaveURL(new RegExp(`\\?revise=${family}#series-revising-question$`));
    const revising = page.locator('[data-state="revising"]');
    await expect(revising).toHaveCount(1);
    await expect(page.locator('#series-revising-question')).toBeFocused();
    await expect(page.getByTestId('catalog-assistant-series-revise')).toHaveCount(0);
    await expect(given(family)).toHaveCount(0);
    await expect(page.locator('[data-state="current"] [data-testid="catalog-assistant-series-number"]')).toHaveText('Question 3/6');

    // One frame only around the question: a 1px border, and no outline added by the focus.
    for (const bubble of [page.locator('#series-revising-question'), page.locator('#series-current-question')]) {
      const style = await bubble.evaluate((element) => {
        const computed = getComputedStyle(element);
        return { outline: computed.outlineStyle, border: computed.borderTopWidth };
      });
      expect(style).toEqual({ outline: 'none', border: '1px' });
    }
    await capture(page, 'question-rouverte-par-modifier');

    // "Other..." holds the answer given, then a new category replaces it.
    await revising.getByTestId('catalog-assistant-series-other-open').click();
    await expect(revising.getByTestId('catalog-assistant-series-category')).toHaveValue(`${PREFIX}Visors > ${PREFIX}Pivot`);
    await revising.getByTestId('catalog-assistant-series-category').fill(`${PREFIX}Helmets > ${PREFIX}Full face`);
    await revising.getByTestId('catalog-assistant-series-answer').click();
    await page.waitForURL(new RegExp(`#series-question-${family}$`));

    await expect(page.locator('[data-state="revising"]')).toHaveCount(0);
    await expect(given(family)).toContainText(`${PREFIX}Helmets > ${PREFIX}Full face`);
    await expect(given(family)).not.toContainText('Visors');
    await expect(page.getByTestId('catalog-assistant-series-given')).toHaveCount(2);
    await expect(page.getByTestId('catalog-assistant-series-progress-text')).toHaveAttribute('data-answered', '2');
    expect(await modelHas('dictionaries', `"JET HELMETS":"${PREFIX}Helmets > ${PREFIX}Full face"`)).toBe(1);
    expect(await modelHas('dictionaries', 'Visors')).toBe(0);
    await capture(page, 'fil-apres-revision');

    // The column that goes to the price: answered, left out by a change, put back by another: the model is the one of the first answer.
    const price = (await page.locator('[data-state="current"]').getAttribute('data-question')) ?? '';
    await page.locator('[data-state="current"] [data-testid="catalog-assistant-series-choice"][data-proposed="1"]').click();
    await expect(page.getByTestId('catalog-assistant-series-given')).toHaveCount(3);
    const mapped = '"PVC":{"field":"price"}';
    expect(await modelHas('profile', mapped)).toBe(1);

    await given(price).getByTestId('catalog-assistant-series-revise').click();
    await page.locator('[data-state="revising"] [data-testid="catalog-assistant-series-choice"][data-choice="ignore"]').click();
    await page.waitForURL(new RegExp(`#series-question-${price}$`));
    await expect(given(price).getByTestId('catalog-assistant-series-given-text')).not.toHaveText(/price|prix/i);
    expect(await modelHas('profile', mapped)).toBe(0);
    expect(await modelHas('profile', '"PVC"')).toBe(0);

    await given(price).getByTestId('catalog-assistant-series-revise').click();
    await page.locator('[data-state="revising"] [data-testid="catalog-assistant-series-choice"][data-choice="proposed"]').click();
    await page.waitForURL(new RegExp(`#series-question-${price}$`));
    expect(await modelHas('profile', mapped)).toBe(1);
    await expect(page.getByTestId('catalog-assistant-series-given')).toHaveCount(3);

    expect(errors).toEqual([]);
    expect(await count(`SELECT COUNT(*) FROM catalog_assistant_analysis_question WHERE series_id = ${seriesId} AND status = 'answered'`)).toBe(3);
  });

  test('3. the series is finished: the thread stays, with no button', async () => {
    await page.goto(seriesUrl);
    await page.getByTestId('catalog-assistant-series-accept-unanswered').check();
    await page.getByTestId('catalog-assistant-series-finish').click();
    await page.waitForURL((url) => !url.pathname.endsWith(`/series/${seriesId}`));

    await page.goto(seriesUrl);
    await expect(page.getByTestId('catalog-assistant-series-status')).toHaveAttribute('data-status', 'closed');
    await expect(page.getByTestId('catalog-assistant-series-choice')).toHaveCount(0);
    await expect(page.getByTestId('catalog-assistant-series-finish')).toHaveCount(0);
    await expect(page.getByTestId('catalog-assistant-series-revise')).toHaveCount(0);
    await expect(page.getByTestId('catalog-assistant-series-given')).toHaveCount(6);
    await expect(page.getByTestId('catalog-assistant-series-progress-text')).toHaveAttribute('data-answered', '6');
    await capture(page, 'apres-serie-terminee');
  });
});

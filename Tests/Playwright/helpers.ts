import { spawn } from 'node:child_process';
import { existsSync, readFileSync, rmdirSync, rmSync } from 'node:fs';
import * as path from 'node:path';
import { expect, type Page } from '@playwright/test';

/**
 * Small helpers of the specs of the catalog assistant: the sign-in of an administrator, the SQL access to the
 * shop, and the data the screens are driven on. Every row the specs create is named with the E2E prefix, so the
 * purge removes what a failed run left behind.
 */
export const PREFIX = 'e2e-ca-';

const PROJECT_ROOT = process.env.PROJECT_ROOT ?? path.resolve(__dirname, '../../../../..');

// A shop served outside DDEV names its own client, e.g. MYSQL_COMMAND="mysql -h127.0.0.1 -uroot -proot thelia".
const MYSQL_COMMAND = process.env.MYSQL_COMMAND?.split(' ') ?? ['ddev', 'exec', 'mysql', '-udb', '-pdb', 'db'];

export async function run(command: string[], stdin?: string): Promise<string> {
  return await new Promise((resolve, reject) => {
    const [program, ...args] = command;
    const child = spawn(program, args, { cwd: PROJECT_ROOT });
    let stdout = '';
    let stderr = '';
    child.stdout.on('data', (chunk) => (stdout += chunk.toString()));
    child.stderr.on('data', (chunk) => (stderr += chunk.toString()));
    child.on('error', reject);
    child.on('close', (code) => {
      if (code === 0) resolve(stdout.trim());
      else reject(new Error(`${program} exited ${code}: ${stderr.trim() || stdout.trim()}`));
    });
    child.stdin.write(stdin ?? '');
    child.stdin.end();
  });
}

/** Runs SQL through the client of the shop, over stdin so no shell re-reads the quotes. */
export async function sql(statements: string): Promise<string> {
  return await run([...MYSQL_COMMAND, '-N', '-B'], `SET NAMES utf8mb4;\n${statements}`);
}

export function quote(value: string): string {
  return `'${value.replace(/\\/g, '\\\\').replace(/'/g, "''")}'`;
}

export async function scalar(query: string): Promise<string> {
  return (await sql(query)).split('\n').pop() ?? '';
}

export async function count(query: string): Promise<number> {
  return Number(await scalar(query));
}

export type Credentials = { username: string; password: string };

export const MERCHANT: Credentials = {
  username: process.env.ADMIN_USER ?? 'thelia',
  password: process.env.ADMIN_PASSWORD ?? 'thelia',
};

export async function loginAdmin(page: Page, credentials: Credentials = MERCHANT): Promise<void> {
  await page.goto('/admin/login', { waitUntil: 'domcontentloaded' });
  await page.fill('input[name="thelia_admin_login[username]"]', credentials.username);
  await page.fill('input[name="thelia_admin_login[password]"]', credentials.password);
  await Promise.all([
    page.waitForURL((url) => !url.pathname.includes('/admin/login'), { timeout: 15_000 }),
    page.locator('form[action$="/admin/checklogin"] button[type="submit"]').click(),
  ]);
}

export const fixture = (name: string): string => path.resolve(__dirname, 'fixtures', name);

/** The example model of the module, made to read CSV files and to write in the default language of the shop. */
function exampleModel(name: string, locale: string): Record<string, any> {
  const model = JSON.parse(readFileSync(path.resolve(__dirname, '../../Resources/example/supplier-model.json'), 'utf8'));
  model.name = name;
  model.files[0].pattern = 'acme_tarif_*.csv';
  model.files[0].sheet = null;
  // Every name the import would create in the shop carries the prefix, so the purge finds it again.
  const families = { 'CASQUES JET': `${PREFIX}Helmets > ${PREFIX}Jet`, 'CASQUES INTEGRAUX': `${PREFIX}Helmets > ${PREFIX}Full face`, 'GANTS ETE': `${PREFIX}Gloves > ${PREFIX}Summer` };
  model.dictionaries.families = families;
  model.dictionaries.attributeValues = { Taille: { S: 'S', M: 'M', L: 'L', XXL: '2XL', TU: 'Taille unique' } };
  model.dictionaries.features = {};
  model.defaultCategory = `${PREFIX}Helmets`;
  model.categoryExclusions = [];
  const profile = JSON.parse(JSON.stringify(model.profile).replaceAll('fr_FR', locale));
  profile.columns.Descriptif = { field: 'description', locale };
  profile.columns.Marque = { field: 'brand' };
  profile.columns.Taille = { field: 'attribute', name: `${PREFIX}Size` };
  profile.columns['Couleur'] = { field: 'feature', name: `${PREFIX}Color`, locale };
  profile.columns['Matière'] = { field: 'feature', name: `${PREFIX}Material`, locale };
  profile.rules = profile.rules.map((rule: Record<string, any>) => ('map' === rule.type && 'Famille' === rule.column ? { ...rule, values: families } : rule));
  profile.defaultCombination = { attribute: `${PREFIX}Size`, preferred: ['M'] };
  model.profile = profile;

  return model;
}

/** Inserts a supplier model the way the repository of the module stores it, and returns its id. */
export async function insertSupplierModel(name: string, locale = 'en_US', headers: string[] | null = null): Promise<number> {
  const model = exampleModel(name, locale);

  if (null !== headers) model.recognition.headers = headers;

  const json = (value: unknown): string => quote(JSON.stringify(value));
  const files = model.files.map((file: Record<string, unknown>) => file);
  await sql(`INSERT INTO catalog_assistant_supplier_model
    (name, version, headers, file_patterns, files, join_key, decimal_separator, profile_id, profile, dictionaries, instruction, settings, created_at, updated_at)
    VALUES (${quote(name)}, 1, ${json(model.recognition.headers)}, ${json(files.map((file: { pattern: string }) => file.pattern))}, ${json(files)},
      ${quote(model.joinKey)}, ${quote(model.decimalSeparator)}, NULL, ${json(model.profile)}, ${json(model.dictionaries)}, ${quote(model.instruction)},
      ${json({ certaintyThreshold: model.certaintyThreshold, defaultCategory: model.defaultCategory, categoryExclusions: model.categoryExclusions, writing: model.writing })}, NOW(), NOW());`);

  return await modelId(name);
}

export async function modelId(name: string): Promise<number> {
  return await count(`SELECT id FROM catalog_assistant_supplier_model WHERE name = ${quote(name)}`);
}

export type ReviewShop = { model: number; templateHelmets: number; templateGloves: number; categoryJet: number; categoryFull: number; brand: number };

/**
 * A model with 120 sheets of a template (110 imported, 10 to review, each with two feature values and two variants),
 * 5 sheets of a second template and 2 sheets without template, plus the categories, the brand and the features they use.
 */
export async function seedReviewShop(name: string): Promise<ReviewShop> {
  // Headers of its own: the files deposited on the other model must not look like this one too.
  const model = await insertSupplierModel(name, 'en_US', ['sku', 'libelle', 'rayon', 'prix_public']);
  const longText = `<p>${'Full text of the helmet, written for the review of the sheets. '.repeat(8)}</p>`;
  const reason = quote(JSON.stringify({ category: 'no category', '*': 'manually edited' }));
  const now = 'NOW()';
  await sql(`
    INSERT INTO template (created_at, updated_at) VALUES (${now}, ${now}); SET @tplHelmets = LAST_INSERT_ID();
    INSERT INTO template_i18n (id, locale, name) VALUES (@tplHelmets, 'en_US', '${PREFIX}Helmets'), (@tplHelmets, 'fr_FR', '${PREFIX}Casques');
    INSERT INTO template (created_at, updated_at) VALUES (${now}, ${now}); SET @tplGloves = LAST_INSERT_ID();
    INSERT INTO template_i18n (id, locale, name) VALUES (@tplGloves, 'en_US', '${PREFIX}Gloves'), (@tplGloves, 'fr_FR', '${PREFIX}Gants');

    INSERT INTO category (parent, visible, position, created_at, updated_at) VALUES (0, 1, 1, ${now}, ${now}); SET @catRoot = LAST_INSERT_ID();
    INSERT INTO category_i18n (id, locale, title) VALUES (@catRoot, 'en_US', '${PREFIX}Helmets'), (@catRoot, 'fr_FR', '${PREFIX}Casques');
    INSERT INTO category (parent, visible, position, created_at, updated_at) VALUES (@catRoot, 1, 1, ${now}, ${now}); SET @catJet = LAST_INSERT_ID();
    INSERT INTO category_i18n (id, locale, title) VALUES (@catJet, 'en_US', '${PREFIX}Jet'), (@catJet, 'fr_FR', '${PREFIX}Jet');
    INSERT INTO category (parent, visible, position, created_at, updated_at) VALUES (@catRoot, 1, 2, ${now}, ${now}); SET @catFull = LAST_INSERT_ID();
    INSERT INTO category_i18n (id, locale, title) VALUES (@catFull, 'en_US', '${PREFIX}Full face'), (@catFull, 'fr_FR', '${PREFIX}Integral');

    INSERT INTO brand (visible, position, created_at, updated_at) VALUES (1, 1, ${now}, ${now}); SET @brand = LAST_INSERT_ID();
    INSERT INTO brand_i18n (id, locale, title) VALUES (@brand, 'en_US', '${PREFIX}Acme'), (@brand, 'fr_FR', '${PREFIX}Acme');

    INSERT INTO feature (position, created_at, updated_at) VALUES (1, ${now}, ${now}); SET @featMaterial = LAST_INSERT_ID();
    INSERT INTO feature_i18n (id, locale, title) VALUES (@featMaterial, 'en_US', '${PREFIX}Material'), (@featMaterial, 'fr_FR', '${PREFIX}Matiere');
    INSERT INTO feature_av (feature_id, position, created_at, updated_at) VALUES (@featMaterial, 1, ${now}, ${now}); SET @avAbs = LAST_INSERT_ID();
    INSERT INTO feature_av_i18n (id, locale, title) VALUES (@avAbs, 'en_US', 'ABS'), (@avAbs, 'fr_FR', 'ABS');
    INSERT INTO feature (position, created_at, updated_at) VALUES (2, ${now}, ${now}); SET @featColor = LAST_INSERT_ID();
    INSERT INTO feature_i18n (id, locale, title) VALUES (@featColor, 'en_US', '${PREFIX}Color'), (@featColor, 'fr_FR', '${PREFIX}Couleur');
    INSERT INTO feature_av (feature_id, position, created_at, updated_at) VALUES (@featColor, 1, ${now}, ${now}); SET @avBlack = LAST_INSERT_ID();
    INSERT INTO feature_av_i18n (id, locale, title) VALUES (@avBlack, 'en_US', 'Black'), (@avBlack, 'fr_FR', 'Noir');
    INSERT INTO feature_template (feature_id, template_id, position, created_at, updated_at) VALUES
      (@featMaterial, @tplHelmets, 1, ${now}, ${now}), (@featColor, @tplHelmets, 2, ${now}, ${now}),
      (@featMaterial, @tplGloves, 1, ${now}, ${now});

    INSERT INTO product (ref, visible, position, template_id, brand_id, created_at, updated_at)
      SELECT CONCAT('${PREFIX}rv-', LPAD(seq, 3, '0')), 0, seq, @tplHelmets, @brand, ${now}, ${now} FROM seq_1_to_120;
    INSERT INTO product (ref, visible, position, template_id, brand_id, created_at, updated_at)
      SELECT CONCAT('${PREFIX}rg-', LPAD(seq, 3, '0')), 0, 200 + seq, @tplGloves, @brand, ${now}, ${now} FROM seq_1_to_5;
    INSERT INTO product (ref, visible, position, template_id, brand_id, created_at, updated_at)
      SELECT CONCAT('${PREFIX}rn-', LPAD(seq, 3, '0')), 0, 300 + seq, NULL, NULL, ${now}, ${now} FROM seq_1_to_2;

    INSERT INTO product_i18n (id, locale, title, chapo, description)
      SELECT p.id, l.locale, CONCAT('E2E ', IF(p.ref LIKE '${PREFIX}rg-%', 'gloves ', IF(p.ref LIKE '${PREFIX}rn-%', 'accessory ', 'helmet ')), RIGHT(p.ref, 3)), '',
             IF(MOD(p.id, 2) = 0, ${quote(longText)}, '<p>Short text of the sheet.</p>')
      FROM product p CROSS JOIN (SELECT 'en_US' AS locale UNION SELECT 'fr_FR') l WHERE p.ref LIKE '${PREFIX}r%';
    INSERT INTO product_category (product_id, category_id, default_category, position, created_at, updated_at)
      SELECT id, @catJet, 1, 1, ${now}, ${now} FROM product WHERE ref LIKE '${PREFIX}rv-%' OR ref LIKE '${PREFIX}rg-%';
    INSERT INTO product_sale_elements (product_id, ref, quantity, position, created_at, updated_at)
      SELECT p.id, CONCAT(p.ref, '-', v.n), 5, v.n, ${now}, ${now} FROM product p CROSS JOIN (SELECT 1 AS n UNION SELECT 2) v WHERE p.ref LIKE '${PREFIX}r%';
    INSERT INTO feature_product (product_id, feature_id, feature_av_id, is_free_text, position, created_at, updated_at)
      SELECT id, @featMaterial, @avAbs, 0, 1, ${now}, ${now} FROM product WHERE ref LIKE '${PREFIX}rv-%' OR ref LIKE '${PREFIX}rg-%';
    INSERT INTO feature_product (product_id, feature_id, feature_av_id, is_free_text, position, created_at, updated_at)
      SELECT id, @featColor, @avBlack, 0, 2, ${now}, ${now} FROM product WHERE ref LIKE '${PREFIX}rv-%';

    INSERT INTO catalog_assistant_sheet_state (product_id, state, reasons, supplier_model_id, created_at, updated_at)
      SELECT id, IF(ref LIKE '${PREFIX}rn-%' OR (ref LIKE '${PREFIX}rv-%' AND CAST(RIGHT(ref, 3) AS UNSIGNED) > 100 AND CAST(RIGHT(ref, 3) AS UNSIGNED) <= 110), 'to_review', 'imported'),
             IF(ref LIKE '${PREFIX}rn-%' OR (ref LIKE '${PREFIX}rv-%' AND CAST(RIGHT(ref, 3) AS UNSIGNED) > 100 AND CAST(RIGHT(ref, 3) AS UNSIGNED) <= 110), ${reason}, NULL),
             ${model}, ${now}, ${now}
      FROM product WHERE ref LIKE '${PREFIX}r%';`);

  const ids = await sql(`SELECT t.id FROM template t JOIN template_i18n i ON i.id = t.id AND i.locale = 'en_US' WHERE i.name IN ('${PREFIX}Helmets', '${PREFIX}Gloves') ORDER BY i.name`);
  const [templateGloves, templateHelmets] = ids.split('\n').map(Number);
  const categoryJet = await count(`SELECT c.id FROM category c JOIN category_i18n i ON i.id = c.id AND i.locale = 'en_US' WHERE i.title = '${PREFIX}Jet'`);
  const categoryFull = await count(`SELECT c.id FROM category c JOIN category_i18n i ON i.id = c.id AND i.locale = 'en_US' WHERE i.title = '${PREFIX}Full face'`);
  const brand = await count(`SELECT b.id FROM brand b JOIN brand_i18n i ON i.id = b.id AND i.locale = 'en_US' WHERE i.title = '${PREFIX}Acme'`);

  return { model, templateHelmets, templateGloves, categoryJet, categoryFull, brand };
}

/**
 * A series of questions the analysis of a deposit would have raised for a model, with the run that links it to the
 * deposit: one column, one family and one value of an attribute, the last one below the certainty threshold.
 */
export async function seedSeries(modelId: number, depositId: number, locale = 'en_US'): Promise<number> {
  const proposal = (kind: string, subject: string, column: string | null, parameters: Record<string, string>, answer: Record<string, unknown>, certainty: number, rows: number, reason: string): string =>
    quote(JSON.stringify({ kind, subject, column, parameters, answer, choices: [], certainty, reason, rows, creates: false, details: {} }));
  const family = `${PREFIX}Helmets > ${PREFIX}Jet`;
  await sql(`
    INSERT INTO catalog_assistant_analysis_series (supplier_model_id, name, locale, status, created_at, updated_at) VALUES (${modelId}, ${quote(`${PREFIX}acme`)}, ${quote(locale)}, 'open', NOW(), NOW());
    SET @series = LAST_INSERT_ID();
    INSERT INTO catalog_assistant_analysis_question (series_id, position, kind, rows_concerned, certainty, status, proposal) VALUES
      (@series, 1, 'column', 6, 0.97, 'open', ${proposal('column', 'Descriptif', 'Descriptif', { '%column%': 'Descriptif', '%target%': 'description' }, { field: 'description', locale }, 0.97, 6, 'The column holds a sentence per product')}),
      (@series, 2, 'family', 3, 0.92, 'open', ${proposal('family', 'CASQUES JET', null, { '%value%': 'CASQUES JET', '%category%': family }, { category: family }, 0.92, 3, 'The family names jet helmets')}),
      (@series, 3, 'attribute_value', 1, 0.55, 'open', ${proposal('attribute_value', 'XXL', null, { '%value%': 'XXL', '%attribute%': `${PREFIX}Size`, '%target%': '2XL' }, { value: '2XL' }, 0.55, 1, 'Sizes are written in two ways')});
    INSERT INTO catalog_assistant_analysis_run (deposit_id, status, locale, series_id, outcome, retry_later, created_at, updated_at)
      VALUES (${depositId}, 'done', ${quote(locale)}, @series, CONCAT('{"status":"analysed","modelId":${modelId},"seriesId":', @series, ',"candidates":[],"cost":"0.042000","requests":2,"appliedWithoutQuestion":9,"deferredReferences":0,"deferredValues":1}'), 0, NOW(), NOW());`);

  return await count(`SELECT MAX(id) FROM catalog_assistant_analysis_series WHERE supplier_model_id = ${modelId}`);
}

/** An administrator whose profile may use the whole module but holds no right on the publication resource. */
export async function insertAdminWithoutPublish(login: string, password: string): Promise<void> {
  const hash = await run(['ddev', 'exec', 'php', '-r', 'echo password_hash(trim(fgets(STDIN)), PASSWORD_BCRYPT);'], password);
  const module = await count(`SELECT id FROM module WHERE code = 'CatalogAssistant'`);
  await sql(`
    INSERT INTO profile (code, created_at, updated_at) VALUES (${quote(`${PREFIX}reader`)}, NOW(), NOW()); SET @profile = LAST_INSERT_ID();
    INSERT INTO profile_i18n (id, locale, title) VALUES (@profile, 'en_US', ${quote(`${PREFIX}reader`)}), (@profile, 'fr_FR', ${quote(`${PREFIX}reader`)});
    INSERT INTO profile_module (profile_id, module_id, access, created_at, updated_at) VALUES (@profile, ${module}, 14, NOW(), NOW());
    INSERT INTO admin (profile_id, firstname, lastname, login, password, locale, algo, email, created_at, updated_at)
      VALUES (@profile, 'E2E', 'Reader', ${quote(login)}, ${quote(hash)}, 'en_US', 'PASSWORD_BCRYPT', ${quote(`${login}@example.test`)}, NOW(), NOW());`);
}

/** The files a deposit or a job left on the disk of the project, read before their rows go. */
async function leftoverFiles(): Promise<string[]> {
  const deposits = await sql(`SELECT files FROM catalog_assistant_deposit WHERE model_name LIKE '${PREFIX}%' OR supplier_model_id IN (SELECT id FROM catalog_assistant_supplier_model WHERE name LIKE '${PREFIX}%')`);
  const paths: string[] = [];

  for (const line of deposits.split('\n').filter(Boolean)) {
    for (const file of JSON.parse(line) as { path: string }[]) paths.push(file.path);
  }

  const jobs = await sql(`SELECT source_path FROM csv_importer_job WHERE profile_id IN (SELECT id FROM csv_importer_profile WHERE name LIKE '%${PREFIX}%') OR source_path LIKE '%${PREFIX}%'`);
  paths.push(...jobs.split('\n').filter(Boolean));

  return paths;
}

/** The container sees the project at /var/www/html. */
function onHost(file: string): string {
  return file.startsWith('/var/www/html/') ? path.join(PROJECT_ROOT, file.slice('/var/www/html/'.length)) : file;
}

/** Removes everything the specs create, the rows by their E2E prefix and the files by the paths the rows hold. */
export async function purge(): Promise<void> {
  const files = (await leftoverFiles()).map(onHost);
  await sql(`
    DELETE FROM catalog_assistant_deposit WHERE model_name LIKE '${PREFIX}%' OR supplier_model_id IN (SELECT id FROM catalog_assistant_supplier_model WHERE name LIKE '${PREFIX}%');
    DELETE FROM csv_importer_job WHERE profile_id IN (SELECT id FROM csv_importer_profile WHERE name LIKE '%${PREFIX}%') OR source_path LIKE '%${PREFIX}%';
    DELETE FROM product WHERE ref LIKE '${PREFIX}%';
    DELETE FROM catalog_assistant_supplier_model WHERE name LIKE '${PREFIX}%';
    DELETE FROM csv_importer_profile WHERE name LIKE '%${PREFIX}%';
    DELETE FROM category WHERE id IN (SELECT id FROM category_i18n WHERE title LIKE '${PREFIX}%');
    DELETE FROM brand WHERE id IN (SELECT id FROM brand_i18n WHERE title LIKE '${PREFIX}%');
    DELETE FROM feature WHERE id IN (SELECT id FROM feature_i18n WHERE title LIKE '${PREFIX}%');
    DELETE FROM attribute WHERE id IN (SELECT id FROM attribute_i18n WHERE title LIKE '${PREFIX}%');
    DELETE FROM template WHERE id IN (SELECT id FROM template_i18n WHERE name LIKE '${PREFIX}%');
    DELETE FROM admin WHERE login LIKE '${PREFIX}%';
    DELETE FROM profile WHERE code LIKE '${PREFIX}%';`);

  for (const file of files) {
    if (existsSync(file)) {
      rmSync(file);
      try {
        rmdirSync(path.dirname(file));
      } catch {
        // the folder still holds other files: not ours to remove
      }
    }
  }
}

/** What the purge must leave at zero: any non-zero entry is a row or a file the specs forgot to clean. */
export async function remaining(): Promise<Record<string, number>> {
  const tables: Record<string, string> = {
    products: `SELECT COUNT(*) FROM product WHERE ref LIKE '${PREFIX}%'`,
    orphanVariants: `SELECT COUNT(*) FROM product_sale_elements WHERE product_id NOT IN (SELECT id FROM product)`,
    orphanProductTexts: `SELECT COUNT(*) FROM product_i18n WHERE id NOT IN (SELECT id FROM product)`,
    orphanFeatureValues: `SELECT COUNT(*) FROM feature_product WHERE product_id NOT IN (SELECT id FROM product)`,
    sheetStates: `SELECT COUNT(*) FROM catalog_assistant_sheet_state WHERE product_id NOT IN (SELECT id FROM product)`,
    models: `SELECT COUNT(*) FROM catalog_assistant_supplier_model WHERE name LIKE '${PREFIX}%'`,
    deposits: `SELECT COUNT(*) FROM catalog_assistant_deposit WHERE model_name LIKE '${PREFIX}%'`,
    profiles: `SELECT COUNT(*) FROM csv_importer_profile WHERE name LIKE '%${PREFIX}%'`,
    categories: `SELECT COUNT(*) FROM category_i18n WHERE title LIKE '${PREFIX}%'`,
    brands: `SELECT COUNT(*) FROM brand_i18n WHERE title LIKE '${PREFIX}%'`,
    features: `SELECT COUNT(*) FROM feature_i18n WHERE title LIKE '${PREFIX}%'`,
    attributes: `SELECT COUNT(*) FROM attribute_i18n WHERE title LIKE '${PREFIX}%'`,
    templates: `SELECT COUNT(*) FROM template_i18n WHERE name LIKE '${PREFIX}%'`,
    admins: `SELECT COUNT(*) FROM admin WHERE login LIKE '${PREFIX}%'`,
    profilesOfAdmins: `SELECT COUNT(*) FROM profile WHERE code LIKE '${PREFIX}%'`,
    workRows: `SELECT COUNT(*) FROM catalog_assistant_work_row`,
  };
  const found: Record<string, number> = {};

  for (const [label, query] of Object.entries(tables)) found[label] = await count(query);

  return found;
}

export async function expectNothingRemains(): Promise<void> {
  expect(await remaining()).toEqual(Object.fromEntries(Object.keys(await remaining()).map((label) => [label, 0])));
}

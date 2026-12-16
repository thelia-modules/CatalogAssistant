import { PREFIX, insertSupplierModel, quote, scalar, sql } from './helpers';

type Proposal = {
  kind: string;
  subject: string;
  column: string | null;
  parameters: Record<string, string>;
  answer: Record<string, unknown>;
  choices: string[];
  certainty: number;
  reason: string;
  rows: number;
  creates: boolean;
  details: Record<string, unknown>;
};

const proposal = (values: Partial<Proposal> & Pick<Proposal, 'kind' | 'subject' | 'answer' | 'certainty' | 'rows'>): Proposal => ({
  column: null,
  parameters: {},
  choices: [],
  reason: '',
  creates: false,
  details: {},
  ...values,
});

/** The proposals of a series, in the order they are asked: what creates something first. No AI is called to make them. */
export function seriesProposals(): Proposal[] {
  const jet = `${PREFIX}Helmets > ${PREFIX}Jet`;

  return [
    proposal({
      kind: 'family',
      subject: 'JET HELMETS',
      column: 'Famille',
      parameters: { '%value%': 'JET HELMETS', '%category%': jet },
      answer: { category: jet },
      choices: [`${PREFIX}Helmets`, `${PREFIX}Helmets > ${PREFIX}Open face`],
      certainty: 0.62,
      reason: 'No category of the shop looks like this family.',
      rows: 214,
      creates: true,
    }),
    proposal({
      kind: 'grouping',
      subject: 'grouping',
      parameters: { '%description%': 'Model and Color' },
      answer: { accept: true },
      certainty: 0.7,
      reason: 'The file has no parent product column. These lines differ only by the size.',
      rows: 214,
      details: { grouping: { parentColumn: 'Product reference' }, groups: [{ parent: 'CAS100700', members: ['CAS100700-M', 'CAS100700-L', 'CAS100700-2XL'] }] },
    }),
    proposal({
      kind: 'column',
      subject: 'PVC',
      column: 'PVC',
      parameters: { '%column%': 'PVC', '%target%': 'price' },
      answer: { field: 'price' },
      certainty: 0.55,
      reason: 'The values look like prices with taxes.',
      rows: 510,
    }),
    proposal({
      kind: 'column',
      subject: 'Matière',
      column: 'Matière',
      parameters: { '%column%': 'Matière', '%target%': 'feature "Material"' },
      answer: { field: 'feature', name: `${PREFIX}Material`, locale: 'en_US' },
      certainty: 0.91,
      reason: 'Words like plastic and fibre.',
      rows: 510,
    }),
    proposal({
      kind: 'attribute_value',
      subject: 'XXL',
      column: 'Taille',
      parameters: { '%value%': 'XXL', '%attribute%': 'Size', '%target%': '2XL' },
      answer: { value: '2XL' },
      choices: ['XL', '3XL'],
      certainty: 0.95,
      reason: 'The shop knows 2XL.',
      rows: 12,
      details: { attribute: `${PREFIX}Size`, isNew: false },
    }),
    proposal({
      kind: 'default_category',
      subject: 'default',
      parameters: { '%category%': `${PREFIX}Helmets` },
      answer: { category: `${PREFIX}Helmets` },
      choices: [`${PREFIX}Accessories`],
      certainty: 0.85,
      reason: 'Most of the lines are helmets.',
      rows: 510,
    }),
  ];
}

/** A supplier model and an open series of questions on it; returns the series id. The purge of the specs removes both. */
export async function seedSeries(name: string): Promise<number> {
  const model = await insertSupplierModel(name);
  await sql(`INSERT INTO catalog_assistant_analysis_series (supplier_model_id, name, locale, status, created_at, updated_at) VALUES (${model}, ${quote(name)}, 'en_US', 'open', NOW(), NOW());`);
  const series = Number(await scalar(`SELECT id FROM catalog_assistant_analysis_series WHERE name = ${quote(name)} ORDER BY id DESC LIMIT 1`));
  const rows = seriesProposals()
    .map((item, index) => `(${series}, ${index + 1}, ${quote(item.kind)}, ${item.rows}, ${item.certainty}, 'open', ${quote(JSON.stringify(item))})`)
    .join(',');
  await sql(`INSERT INTO catalog_assistant_analysis_question (series_id, position, kind, rows_concerned, certainty, status, proposal) VALUES ${rows};`);

  return series;
}

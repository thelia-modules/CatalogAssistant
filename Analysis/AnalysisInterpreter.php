<?php

declare(strict_types=1);

/*
 * This file is part of the Thelia package.
 * http://www.thelia.net
 *
 * (c) OpenStudio <info@thelia.net>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace CatalogAssistant\Analysis;

use CatalogAssistant\Profile\ProfileGenerator;
use CatalogAssistant\Profile\ProfileProblem;
use CatalogAssistant\Profile\PurchasePrice;
use CatalogAssistant\Profile\WeightUnit;
use CatalogAssistant\Recognition\HeaderNormalizer;
use CatalogAssistant\Supplier\FileDefinition;
use CatalogAssistant\Supplier\FileLayout;
use CatalogAssistant\Supplier\InvalidSupplierModel;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CsvImporter\Mapping\CatalogField;
use CsvImporter\Mapping\Grouping;
use CsvImporter\Rule\RuleDefinitionException;
use CsvImporter\Rule\RuleSetFactory;

/**
 * Checks what the AI answered about an unknown file, and turns it into a model and proposals. The answer is data:
 * a column must exist, a field must be known, a rule must be one CsvImporter accepts and runs on the sample, an
 * excluded category is never kept. Errors name a position, never a text of the file (a cell, a header): they go back to the AI.
 */
final readonly class AnalysisInterpreter
{
    private const PARENT_COLUMN = 'Product reference';
    private const MAXIMUM_REASON = 500;
    private const UNREADABLE_MODEL = 'the model built from these answers is refused';

    public function __construct(
        private RuleSetFactory $rules,
        private ProfileGenerator $profiles,
        private AnswerApplier $applier,
        private WeightUnit $weightUnit = new WeightUnit(),
        private PurchasePrice $purchasePrice = new PurchasePrice(),
    ) {
    }

    /**
     * @param array<string, mixed> $data
     * @param list<FileSample>     $samples the files of the deposit, in the order they were numbered
     */
    public function interpret(array $data, array $samples, ShopIndex $shop, string $modelName, float $threshold): Interpretation
    {
        $errors = [];

        $files = $this->files($data['files'] ?? null, $samples, $errors);

        if ([] !== $errors || [] === $files) {
            return new Interpretation([] === $errors ? ['files: the answer describes no file'] : $errors);
        }

        $definitions = array_map(static fn (array $file): FileDefinition => $file['definition'], $files);
        $orderedSamples = array_map(static fn (array $file): FileSample => $file['sample'], $files);
        $main = $orderedSamples[0];
        $joinKey = $definitions[0]->key;
        $work = WorkColumns::of($definitions, $orderedSamples, $joinKey);

        $decimal = $data['decimalSeparator'] ?? null;

        if (null !== $decimal && !\in_array($decimal, ['.', ','], true)) {
            $errors[] = 'decimalSeparator: a dot, a comma or null';
            $decimal = null;
        }

        $proposals = [];
        $rowsOfMain = $main->rowCount;

        foreach ($this->columns($data['columns'] ?? null, $work, $rowsOfMain, $errors) as $proposal) {
            $proposals[] = $proposal;
        }

        [$ruleProposals, $acceptedRules, $produced] = $this->ruleProposals($data['rules'] ?? null, $work, $main, $rowsOfMain, $errors);
        array_push($proposals, ...$ruleProposals);

        $sampleRows = $this->sampleRows($main, $definitions[0], $joinKey);

        $proposals = $this->withWeightUnits($proposals, $acceptedRules, $sampleRows, $decimal);
        $proposals = $this->withPurchasePrices($proposals, $acceptedRules);

        $this->checkRulesOnSample($acceptedRules, $sampleRows, $decimal, $errors);

        $grouping = $this->grouping($data['grouping'] ?? null, $work, $produced, $acceptedRules, $sampleRows, $decimal, $rowsOfMain, $errors);

        if (null !== $grouping) {
            $proposals[] = $grouping;
        }

        $default = $this->defaultCategory($data['defaultCategory'] ?? null, $shop, $rowsOfMain, $errors);

        if (null !== $default) {
            $proposals[] = $default;
        }

        foreach ($this->strayLines($main, $joinKey, $acceptedRules) as $stray) {
            $proposals[] = $stray;
        }

        if ([] !== $errors) {
            return new Interpretation($errors);
        }

        $skeleton = $this->skeleton($modelName, $main, $definitions, $joinKey, $decimal, $threshold, $shop->exclusions);
        try {
            $candidate = $this->applier->applyAll($skeleton, $proposals);
            $this->profiles->generate($candidate, $work->columns);
        } catch (InvalidAnswer $invalid) {
            return new Interpretation(['profile: '.$invalid->getMessage()]);
        } catch (InvalidSupplierModel $invalid) {
            $problem = $invalid->getPrevious();

            return new Interpretation(['profile: '.($problem instanceof ProfileProblem ? $problem->getMessage() : self::UNREADABLE_MODEL)]);
        }

        return new Interpretation([], $skeleton, $candidate, $proposals);
    }

    /**
     * @param list<string> $errors
     *
     * @return list<array{definition: FileDefinition, sample: FileSample}>
     */
    private function files(mixed $files, array $samples, array &$errors): array
    {
        if (!\is_array($files) || !array_is_list($files) || \count($files) !== \count($samples)) {
            $errors[] = \sprintf('files: describe each of the %d files of the deposit once', \count($samples));

            return [];
        }

        $seen = [];
        $built = [];
        $names = [];

        foreach ($files as $position => $file) {
            $at = \sprintf('files[%d]', $position);

            if (!\is_array($file) || !isset($file['file']) || !\is_int($file['file']) || !isset($samples[$file['file']]) || isset($seen[$file['file']])) {
                $errors[] = $at.': "file" is the number of a file of the deposit, used once';

                continue;
            }

            $seen[$file['file']] = true;
            $headerLines = $file['headerLines'] ?? 1;
            $sample = \is_int($headerLines) ? $samples[$file['file']]->readingFor($headerLines) : null;

            if (null === $sample) {
                $errors[] = $at.': "headerLines" is the number of header lines the file was offered with: 1, or 2 when the headers of the documents are given for a header of two lines';

                continue;
            }

            $layout = FileLayout::tryFrom((string) ($file['layout'] ?? ''));
            $key = (string) ($file['key'] ?? '');
            $role = trim((string) ($file['role'] ?? ''));

            if (null === $layout || '' === $role || mb_strlen($role) > 50) {
                $errors[] = $at.': a layout "wide" or "long" and a role of 1 to 50 characters are needed';

                continue;
            }

            if (!\in_array($key, $sample->commonHeaders(), true)) {
                $errors[] = $at.($sample->fileNames ? ': "key" is not a header every file of the group holds' : ': "key" is not a header of the file');

                continue;
            }

            $nameColumn = $file['nameColumn'] ?? null;
            $valueColumn = $file['valueColumn'] ?? null;
            $keep = $file['keep'] ?? null;

            if (FileLayout::Long === $layout) {
                if (!\is_string($nameColumn) || !\in_array($nameColumn, $sample->commonHeaders(), true) || !\is_string($valueColumn) || !\in_array($valueColumn, $sample->commonHeaders(), true)) {
                    $errors[] = $at.': a file in long layout needs "nameColumn" and "valueColumn" that are headers of the file';

                    continue;
                }

                if (null !== $keep) {
                    $known = $sample->distinct[$nameColumn] ?? ['values' => [], 'complete' => false];

                    if (!\is_array($keep) || !array_is_list($keep)) {
                        $errors[] = $at.'.keep: a list of names, or null';

                        continue;
                    }

                    foreach ($keep as $index => $name) {
                        if (!\is_string($name) || ($known['complete'] && !isset($known['values'][$name]))) {
                            $errors[] = \sprintf('%s.keep[%d]: not a name held by the name column', $at, $index);
                        }
                    }
                }
            } else {
                $nameColumn = $valueColumn = $keep = null;
            }

            $names[] = $sample->names();
            $built[] = [
                'sample' => $sample,
                'role' => $role,
                'layout' => $layout,
                'key' => $key,
                'headerLines' => $headerLines,
                'nameColumn' => $nameColumn,
                'valueColumn' => $valueColumn,
                'keep' => $keep,
            ];
        }

        if ([] !== $errors) {
            return [];
        }

        $grouped = [] !== array_filter($names, static fn (array $files): bool => \count($files) > 1);
        $patterns = match (true) {
            $grouped => DepositFiles::patternsForGroups($names),
            \count($built) > 1 => DepositFiles::patternsFor(array_column($names, 0)),
            default => [null],
        };
        $result = [];

        foreach ($built as $position => $file) {
            try {
                $seenColumns = \count($names[$position]) > 1 ? (new HeaderNormalizer())->normalizeAll($file['sample']->headers) : null;
                $definition = new FileDefinition($file['role'], $file['layout'], $file['key'], $patterns[$position], null, $file['nameColumn'], $file['valueColumn'], $file['keep'], $file['headerLines'], $seenColumns);
            } catch (InvalidSupplierModel $invalid) {
                $errors[] = \sprintf('files[%d]: %s', $position, $invalid->getMessage());

                continue;
            }

            $result[] = ['definition' => $definition, 'sample' => $file['sample']];
        }

        return $result;
    }

    /**
     * @param list<string> $errors
     *
     * @return list<Proposal>
     */
    private function columns(mixed $columns, WorkColumns $work, int $rows, array &$errors): array
    {
        if (!\is_array($columns) || !array_is_list($columns)) {
            $errors[] = 'columns: a list';

            return [];
        }

        $proposals = [];
        $seen = [];

        foreach ($columns as $position => $item) {
            $at = \sprintf('columns[%d]', $position);

            if (!\is_array($item)) {
                $errors[] = $at.': an object';

                continue;
            }

            $column = \is_string($item['column'] ?? null) ? $work->resolve($item['column']) : null;

            if (null === $column) {
                $errors[] = $at.': "column" is not a column of the files';

                continue;
            }

            if (isset($seen[$column])) {
                $errors[] = $at.': this column is already mapped';

                continue;
            }

            $seen[$column] = true;
            $field = (string) ($item['field'] ?? '');

            if ('ignore' === $field) {
                continue;
            }

            $catalogField = CatalogField::tryFrom($field);

            if (null === $catalogField) {
                $errors[] = $at.': "field" is not a field of the catalogue';

                continue;
            }

            $name = $item['name'] ?? null;
            $locale = $item['locale'] ?? null;

            if ((null !== $name && !\is_string($name)) || (null !== $locale && !\is_string($locale))) {
                $errors[] = $at.': "name" and "locale" are texts or null';

                continue;
            }

            if (null !== $locale && (!$catalogField->isLocalized() || 1 !== preg_match('/^[a-z]{2}_[A-Z]{2}$/', $locale))) {
                $errors[] = $at.': a language is only for a text field and looks like "fr_FR"';

                continue;
            }

            $certaintyError = $this->certaintyError($item, $at);

            if (null !== $certaintyError) {
                $errors[] = $certaintyError;

                continue;
            }

            $isNamed = \in_array($catalogField, [CatalogField::Feature, CatalogField::Attribute], true);
            $name = $isNamed ? (null === $name || '' === trim($name) ? $column : trim($name)) : null;
            $target = $catalogField->value.(null === $name ? '' : ' "'.$name.'"').(null === $locale ? '' : ' ('.$locale.')');

            $proposals[] = new Proposal(
                ProposalKind::Column,
                $column,
                $column,
                ['%column%' => $column, '%target%' => $target],
                ['field' => $catalogField->value, 'name' => $name, 'locale' => $locale],
                [],
                (float) $item['certainty'],
                trim((string) $item['reason']),
                $rows,
            );
        }

        return $proposals;
    }

    /**
     * @param list<string> $errors
     *
     * @return array{0: list<Proposal>, 1: list<array<string, mixed>>, 2: list<string>} the proposals, the rules that were accepted in order, the columns they produce
     */
    private function ruleProposals(mixed $items, WorkColumns $work, FileSample $main, int $rows, array &$errors): array
    {
        if (!\is_array($items) || !array_is_list($items)) {
            $errors[] = 'rules: a list';

            return [[], [], []];
        }

        $proposals = [];
        $accepted = [];
        $produced = [];

        foreach ($items as $position => $item) {
            $at = \sprintf('rules[%d]', $position);

            if (\is_array($item) && \is_string($item['rule'] ?? null)) {
                $item['rule'] = self::decodedRule($item['rule']);
            }

            if (!\is_array($item) || !\is_array($item['rule'] ?? null)) {
                $errors[] = $at.': an object with a "rule", a JSON object written as text';

                continue;
            }

            $certaintyError = $this->certaintyError($item, $at);

            if (null !== $certaintyError) {
                $errors[] = $certaintyError;

                continue;
            }

            $rule = $item['rule'];
            $column = \is_string($rule['column'] ?? null) ? ($work->resolve($rule['column']) ?? (\in_array($rule['column'], $produced, true) ? $rule['column'] : null)) : null;

            if (null === $column) {
                $errors[] = $at.': the rule names a column that is not in the files';

                continue;
            }

            $rule['column'] = $column;

            try {
                $this->rules->fromArray([$rule]);
            } catch (RuleDefinitionException $invalid) {
                $errors[] = $at.': '.$invalid->getMessage();

                continue;
            }

            $accepted[] = $rule;

            if (\is_string($rule['target'] ?? null)) {
                $produced[] = $rule['target'];
            }

            if ('fixed' === ($rule['type'] ?? null)) {
                $produced[] = $column;
            }

            $proposals[] = new Proposal(
                ProposalKind::Rule,
                (string) $position,
                $column,
                ['%column%' => $column, '%description%' => $this->describe($rule)],
                ['accept' => true],
                [],
                (float) $item['certainty'],
                trim((string) $item['reason']),
                $this->rowsOfRule($rule, $main, $rows),
                false,
                ['rule' => $rule],
            );
        }

        return [$proposals, $accepted, $produced];
    }

    /**
     * Marks the column proposed as the weight whose header gives another unit than the kilogram, and that no rule converts yet:
     * the answer "weight" to that question carries the conversion, and only that answer (see AnswerApplier). A conversion
     * that fails on the sample is not offered.
     *
     * @param list<Proposal>              $proposals
     * @param list<array<string, mixed>>  $rules
     * @param list<array<string, string>> $sampleRows
     *
     * @return list<Proposal>
     */
    private function withWeightUnits(array $proposals, array $rules, array $sampleRows, ?string $decimal): array
    {
        return array_map(function (Proposal $proposal) use ($rules, $sampleRows, $decimal): Proposal {
            if (ProposalKind::Column !== $proposal->kind || 'weight' !== ($proposal->answer['field'] ?? null) || null === $proposal->column) {
                return $proposal;
            }

            $unit = $this->weightUnit->of($proposal->column);
            $rule = null === $unit ? null : $this->weightUnit->ruleFor($proposal->column, $unit);

            if (null === $unit || null === $rule || $this->weightUnit->isConverted($proposal->column, $rules)) {
                return $proposal;
            }

            if ([] !== $sampleRows && [] !== $this->rules->fromArray([...$rules, $rule])->trySample($sampleRows, $decimal)) {
                return $proposal;
            }

            return new Proposal($proposal->kind, $proposal->subject, $proposal->column, $proposal->parameters, $proposal->answer, $proposal->choices, $proposal->certainty, $proposal->reason, $proposal->rows, $proposal->creates, [...$proposal->details, 'weightUnit' => $unit]);
        }, $proposals);
    }

    /**
     * Marks the column proposed as a price whose header says it is a purchase price. Its question is asked and never accepted
     * in a block (see Proposal) unless a coefficient proposed for the column covers it; the coefficient is a question of its
     * own, that the merchant can refuse, and the question of the column is then asked again (see SeriesService).
     *
     * @param list<Proposal>             $proposals
     * @param list<array<string, mixed>> $rules
     *
     * @return list<Proposal>
     */
    private function withPurchasePrices(array $proposals, array $rules): array
    {
        return array_map(function (Proposal $proposal) use ($rules): Proposal {
            if (ProposalKind::Column !== $proposal->kind || !$this->purchasePrice->isPriceField($proposal->answer['field'] ?? null) || null === $proposal->column) {
                return $proposal;
            }

            if (!$this->purchasePrice->looksLikeOne($proposal->column)) {
                return $proposal;
            }

            $details = [...$proposal->details, Proposal::PURCHASE_PRICE => true];

            if ($this->purchasePrice->isPriced($proposal->column, $rules)) {
                $details[Proposal::PRICED_BY_RULE] = true;
            }

            return new Proposal($proposal->kind, $proposal->subject, $proposal->column, $proposal->parameters, $proposal->answer, $proposal->choices, $proposal->certainty, $proposal->reason, $proposal->rows, $proposal->creates, $details);
        }, $proposals);
    }

    /**
     * @param list<array<string, mixed>>  $rules
     * @param list<array<string, string>> $sampleRows
     * @param list<string>                $errors
     */
    private function checkRulesOnSample(array $rules, array $sampleRows, ?string $decimal, array &$errors): void
    {
        if ([] === $rules || [] === $sampleRows) {
            return;
        }

        try {
            $problems = $this->rules->fromArray($rules)->trySample($sampleRows, $decimal);
        } catch (RuleDefinitionException $invalid) {
            $errors[] = 'rules: '.$invalid->getMessage();

            return;
        }

        if ([] !== $problems) {
            $errors[] = \sprintf('rules: they fail on %d lines of the sample', \count($problems));
        }
    }

    /**
     * @param list<array<string, mixed>>  $rules
     * @param list<array<string, string>> $sampleRows
     * @param list<string>                $produced
     * @param list<string>                $errors
     */
    private function grouping(mixed $item, WorkColumns $work, array $produced, array $rules, array $sampleRows, ?string $decimal, int $rows, array &$errors): ?Proposal
    {
        if (null === $item) {
            return null;
        }

        if (!\is_array($item)) {
            $errors[] = 'grouping: an object or null';

            return null;
        }

        $certaintyError = $this->certaintyError($item, 'grouping');

        if (null !== $certaintyError) {
            $errors[] = $certaintyError;

            return null;
        }

        $resolve = static fn (mixed $name): ?string => \is_string($name) ? ($work->resolve($name) ?? (\in_array($name, $produced, true) ? $name : null)) : null;
        $parentColumn = $item['parentColumn'] ?? null;
        $keyColumns = $item['keyColumns'] ?? null;
        $regexColumn = $item['regexColumn'] ?? null;
        $chosen = \count(array_filter([null !== $parentColumn, null !== $keyColumns && [] !== $keyColumns, null !== $regexColumn]));

        if (1 !== $chosen) {
            $errors[] = 'grouping: give exactly one of parentColumn, keyColumns, or a regex on a column';

            return null;
        }

        $details = [];
        $grouping = null;
        $description = '';
        $groupingRules = $rules;

        if (null !== $parentColumn) {
            $column = $resolve($parentColumn);

            if (null === $column) {
                $errors[] = 'grouping.parentColumn: not a column of the files';

                return null;
            }

            $details['grouping'] = ['parentColumn' => $column];
            $grouping = new Grouping($column);
            $description = \sprintf('the column "%s"', $column);
        } elseif (null !== $keyColumns) {
            $columns = [];

            foreach ((array) $keyColumns as $position => $name) {
                $column = $resolve($name);

                if (null === $column) {
                    $errors[] = \sprintf('grouping.keyColumns[%d]: not a column of the files', $position);

                    return null;
                }

                $columns[] = $column;
            }

            $prefix = \is_string($item['prefix'] ?? null) ? $item['prefix'] : '';
            $details['grouping'] = ['keyColumns' => $columns, 'prefix' => $prefix];
            $grouping = new Grouping(null, $columns, $prefix);
            $description = \sprintf('the columns "%s"', implode('", "', $columns));
        } else {
            $column = $resolve($regexColumn);
            $pattern = $item['regexPattern'] ?? null;

            if (null === $column || !\is_string($pattern)) {
                $errors[] = 'grouping: a regex needs a column of the files and a pattern';

                return null;
            }

            $target = self::PARENT_COLUMN;

            while (\in_array($target, $work->columns, true) || \in_array($target, $produced, true)) {
                $target .= ' 2';
            }

            $rule = ['type' => 'regex', 'column' => $column, 'target' => $target, 'pattern' => $pattern, 'replacement' => \is_string($item['regexReplacement'] ?? null) ? $item['regexReplacement'] : '$1'];

            try {
                $this->rules->fromArray([$rule]);
            } catch (RuleDefinitionException $invalid) {
                $errors[] = 'grouping: '.$invalid->getMessage();

                return null;
            }

            $details['rule'] = $rule;
            $details['grouping'] = ['parentColumn' => $target];
            $grouping = new Grouping($target);
            $groupingRules[] = $rule;
            $description = \sprintf('a pattern applied to the column "%s"', $column);
        }

        $groups = $this->groups($groupingRules, $grouping, $sampleRows, $decimal, $work->joinKey);

        if ([] === $groups) {
            $errors[] = 'grouping: no line of the sample gets a parent reference with it';

            return null;
        }

        $details['groups'] = $groups;

        return new Proposal(
            ProposalKind::Grouping,
            'grouping',
            null,
            ['%description%' => $description],
            ['accept' => true],
            [],
            (float) $item['certainty'],
            trim((string) $item['reason']),
            $rows,
            false,
            $details,
        );
    }

    /**
     * Three groups of the sample, formed the way the import will form them: groups of several lines first.
     *
     * @param list<array<string, mixed>>  $rules
     * @param list<array<string, string>> $sampleRows
     *
     * @return list<array{parent: string, members: list<string>}>
     */
    private function groups(array $rules, Grouping $grouping, array $sampleRows, ?string $decimal, string $joinKey): array
    {
        $ruleSet = $this->rules->fromArray($rules);
        $groups = [];

        foreach ($sampleRows as $row) {
            $outcome = $ruleSet->apply($row, $decimal);

            if (null === $outcome->cells) {
                continue;
            }

            $parent = $grouping->parentReferenceOf($outcome->cells);

            if (null !== $parent) {
                $groups[$parent][] = $outcome->cells[$joinKey] ?? '';
            }
        }

        $several = array_filter($groups, static fn (array $members): bool => \count($members) > 1);
        $single = array_filter($groups, static fn (array $members): bool => 1 === \count($members));
        $chosen = \array_slice($several + $single, 0, 3, true);

        $result = [];

        foreach ($chosen as $parent => $members) {
            $result[] = ['parent' => (string) $parent, 'members' => \array_slice($members, 0, 4)];
        }

        return $result;
    }

    /**
     * @param list<string> $errors
     */
    private function defaultCategory(mixed $item, ShopIndex $shop, int $rows, array &$errors): ?Proposal
    {
        if (null === $item) {
            return null;
        }

        if (!\is_array($item)) {
            $errors[] = 'defaultCategory: an object or null';

            return null;
        }

        $certaintyError = $this->certaintyError($item, 'defaultCategory');

        if (null !== $certaintyError) {
            $errors[] = $certaintyError;

            return null;
        }

        $path = \is_string($item['path'] ?? null) ? CategoryPaths::normalise($item['path']) : null;

        if (null === $path) {
            $errors[] = 'defaultCategory.path: a category path of 1 to '.CategoryPaths::MAXIMUM_DEPTH.' levels';

            return null;
        }

        if (CategoryPaths::isExcluded($path, $shop->exclusions)) {
            $errors[] = 'defaultCategory.path: this category, or one above it, is excluded by the merchant';

            return null;
        }

        $existing = $shop->category($path);

        return new Proposal(
            ProposalKind::DefaultCategory,
            'default',
            null,
            ['%category%' => $existing ?? $path],
            ['category' => $existing ?? $path],
            [],
            (float) $item['certainty'],
            trim((string) $item['reason']),
            $rows,
            null === $existing,
        );
    }

    /**
     * @param list<array<string, mixed>> $rules
     *
     * @return list<Proposal>
     */
    private function strayLines(FileSample $main, string $joinKey, array $rules): array
    {
        $covered = [];

        foreach ($rules as $rule) {
            if ('filter' === ($rule['type'] ?? null) && $joinKey === ($rule['column'] ?? null)) {
                foreach ((array) ($rule['notIn'] ?? []) as $value) {
                    $covered[mb_strtolower(trim((string) $value))] = true;
                }
            }
        }

        $proposals = [];

        foreach (StrayLines::detect($main, $joinKey) as $stray) {
            if (isset($covered[mb_strtolower($stray['value'])])) {
                continue;
            }

            $proposals[] = new Proposal(
                ProposalKind::SkippedLine,
                $stray['value'],
                $joinKey,
                ['%value%' => $stray['value'], '%column%' => $joinKey, '%description%' => $stray['reason']],
                ['accept' => true],
                [],
                str_contains($stray['reason'], 'total') ? 0.9 : 0.6,
                $stray['reason'],
                $stray['rows'],
                false,
                ['rule' => ['type' => 'filter', 'column' => $joinKey, 'notIn' => [$stray['value']], 'reason' => 'Line that is not an article']],
            );
        }

        return $proposals;
    }

    /**
     * @param list<FileDefinition> $definitions
     * @param list<string>         $exclusions
     */
    private function skeleton(string $name, FileSample $main, array $definitions, string $joinKey, ?string $decimal, float $threshold, array $exclusions): SupplierModelDefinition
    {
        return SupplierModelDefinition::fromArray([
            'name' => $name,
            'version' => 1,
            // A group is recognised by what all of its files hold: which of them come next time is not known.
            'recognition' => ['headers' => $main->commonHeaders()],
            'joinKey' => $joinKey,
            'decimalSeparator' => $decimal,
            'files' => array_map(static fn (FileDefinition $definition): array => $definition->toArray(), $definitions),
            'certaintyThreshold' => $threshold,
            'defaultCategory' => null,
            'categoryExclusions' => $exclusions,
            'dictionaries' => ['families' => [], 'attributeValues' => [], 'units' => [], 'references' => [], 'features' => []],
            'instruction' => '',
            'profile' => ['version' => 2, 'sheet' => null, 'columns' => [], 'rules' => [], 'grouping' => null, 'defaultCombination' => null],
        ]);
    }

    /**
     * The sample of the main file as the rules see it: the key column carries the name of the join key.
     *
     * @return list<array<string, string>>
     */
    private function sampleRows(FileSample $main, FileDefinition $definition, string $joinKey): array
    {
        if (FileLayout::Wide !== $definition->layout) {
            return [];
        }

        $rows = [];

        foreach ($main->rows as $row) {
            $cells = [];

            foreach ($row['cells'] as $header => $value) {
                $cells[(string) $header === $definition->key ? $joinKey : (string) $header] = $value;
            }

            $rows[] = $cells;
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $rule
     */
    private function rowsOfRule(array $rule, FileSample $main, int $rows): int
    {
        if ('filter' !== ($rule['type'] ?? null)) {
            return $rows;
        }

        $known = $main->distinct[(string) ($rule['column'] ?? '')] ?? null;

        if (null === $known || !$known['complete']) {
            return $rows;
        }

        $listed = array_map(static fn (mixed $value): string => mb_strtolower(trim((string) $value)), (array) ($rule['in'] ?? $rule['notIn'] ?? []));
        $keepListed = isset($rule['in']);
        $count = 0;

        foreach ($known['values'] as $value => $number) {
            if (\in_array(mb_strtolower((string) $value), $listed, true) !== $keepListed) {
                $count += $number;
            }
        }

        return max(1, $count);
    }

    /**
     * @param array<string, mixed> $rule
     */
    private function describe(array $rule): string
    {
        $parts = [(string) ($rule['type'] ?? '')];

        foreach ($rule as $key => $value) {
            if (!\in_array($key, ['type', 'column'], true)) {
                $parts[] = $key.'='.(\is_scalar($value) ? (string) $value : json_encode($value, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES));
            }
        }

        return mb_strimwidth(implode(', ', $parts), 0, 200, '...', 'UTF-8');
    }

    /**
     * @param array<mixed> $item
     */
    private function certaintyError(array $item, string $at): ?string
    {
        $certainty = $item['certainty'] ?? null;

        if ((!\is_int($certainty) && !\is_float($certainty)) || $certainty < 0 || $certainty > 1) {
            return $at.': "certainty" is a number between 0 and 1';
        }

        $reason = $item['reason'] ?? null;

        if (!\is_string($reason) || '' === trim($reason) || mb_strlen($reason) > self::MAXIMUM_REASON) {
            return \sprintf('%s: "reason" is a sentence of 1 to %d characters', $at, self::MAXIMUM_REASON);
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function decodedRule(string $text): ?array
    {
        try {
            $rule = json_decode($text, true, 8, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return \is_array($rule) && !array_is_list($rule) ? $rule : null;
    }
}

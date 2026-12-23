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

namespace CatalogAssistant\Admin\Presenter;

use CatalogAssistant\Analysis\Proposal;
use CatalogAssistant\Analysis\ProposalKind;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The sentence a merchant reads for a rule, a grouping or a line to leave out, written from what the proposal holds (the
 * rule, the grouping) and not from the technical description of the analysis. A proposal that holds nothing to build a
 * sentence from keeps the sentence of its kind.
 */
final readonly class ProposalSentence
{
    private const DOMAIN = 'catalogassistant.bo.default-twig';
    private const LISTED_VALUES = 5;

    /** The longest value a sentence quotes, in characters: a longer one is clipped */
    private const MAXIMUM_VALUE_WIDTH = 80;

    /** Patterns that only take the spaces out when nothing replaces them */
    private const SPACES = ['/\\s+/', '/\\s/', '/ /', '/ +/', '/\\s+/u', '/\\s/u', '/[\\s]+/'];

    /** The units whose name has a key (unit.<unit>) in the translation catalog */
    private const UNITS = ['mg', 'g', 'kg', 'mm', 'cm', 'm', 'ml', 'cl', 'l'];

    public function __construct(private TranslatorInterface $translator)
    {
    }

    /**
     * @return array{label: string, parameters: array<string, string>}
     */
    public function of(Proposal $proposal): array
    {
        $sentence = match ($proposal->kind) {
            ProposalKind::Rule => $this->rule($proposal),
            ProposalKind::Grouping => $this->grouping($proposal),
            ProposalKind::SkippedLine => $this->skippedLine($proposal),
            default => null,
        };

        return $sentence ?? ['label' => $proposal->label(), 'parameters' => $this->plain($proposal->parameters)];
    }

    /**
     * @return array{label: string, parameters: array<string, string>}|null
     */
    private function rule(Proposal $proposal): ?array
    {
        $rule = $proposal->details['rule'] ?? null;

        if (!\is_array($rule) || !\is_string($rule['column'] ?? null)) {
            return null;
        }

        $column = $this->clip($rule['column']);
        $parameters = ['%column%' => $column];
        $more = [];

        if (\is_string($rule['target'] ?? null) && '' !== $rule['target'] && $rule['target'] !== $rule['column'] && 'filter' !== ($rule['type'] ?? null)) {
            $more[] = $this->translator->trans('the result is written in the column "%target%"', ['%target%' => $this->clip($rule['target'])], self::DOMAIN);
        }

        switch ($rule['type'] ?? null) {
            case 'unit':
                if (!\is_string($rule['from'] ?? null) || !\is_string($rule['to'] ?? null)) {
                    return null;
                }

                return ['label' => 'Convert the values of the column "%column%" from %from% to %to%%more%', 'parameters' => $parameters + ['%from%' => $this->unit($rule['from']), '%to%' => $this->unit($rule['to']), '%more%' => $this->more($more)]];
            case 'map':
                $values = $rule['values'] ?? null;

                if (!\is_array($values) || [] === $values) {
                    return null;
                }

                return [
                    'label' => 1 === \count($values) ? 'Replace a value of the column "%column%": %values%%more%' : 'Replace %count% values of the column "%column%": %values%%more%',
                    'parameters' => $parameters + ['%count%' => (string) \count($values), '%values%' => $this->pairs($values), '%more%' => $this->more($more)],
                ];
            case 'coefficient':
                if (!isset($rule['factor']) || !\is_scalar($rule['factor'])) {
                    return null;
                }

                $parameters['%factor%'] = $this->clip((string) $rule['factor']);

                if (isset($rule['decimals']) && \is_scalar($rule['decimals'])) {
                    $more[] = $this->translator->trans('rounded to %decimals% decimals', ['%decimals%' => $this->clip((string) $rule['decimals'])], self::DOMAIN);
                }

                return isset($rule['ending']) && \is_scalar($rule['ending'])
                    ? ['label' => 'Multiply the values of the column "%column%" by %factor% and end them with %ending%%more%', 'parameters' => $parameters + ['%ending%' => $this->clip((string) $rule['ending']), '%more%' => $this->more($more)]]
                    : ['label' => 'Multiply the values of the column "%column%" by %factor%%more%', 'parameters' => $parameters + ['%more%' => $this->more($more)]];
            case 'fixed':
                return \is_scalar($rule['value'] ?? null) ? ['label' => 'Fill the column "%column%" with "%value%"%more%', 'parameters' => $parameters + ['%value%' => $this->clip((string) $rule['value']), '%more%' => $this->more($more)]] : null;
            case 'regex':
                return $this->regex($rule, $parameters, $more);
            case 'case':
                $keep = $rule['keep'] ?? null;

                if (\is_array($keep) && [] !== $keep) {
                    $more[] = $this->translator->trans('left as they are: %values%', ['%values%' => $this->listed(array_map('strval', array_values($keep)))], self::DOMAIN);
                }

                return ['label' => 'Write the values of the column "%column%" in lower case, with a capital on the first word%more%', 'parameters' => $parameters + ['%more%' => $this->more($more)]];
            case 'filter':
                $listed = $rule['in'] ?? $rule['notIn'] ?? null;

                if (!\is_array($listed) || [] === $listed) {
                    return null;
                }

                return [
                    'label' => isset($rule['in']) ? 'Keep only the lines whose column "%column%" holds: %values%' : 'Leave out the lines whose column "%column%" holds: %values%',
                    'parameters' => $parameters + ['%values%' => $this->listed(array_map('strval', array_values($listed)))],
                ];
            default:
                return null;
        }
    }

    /**
     * @param array<string, mixed>  $rule
     * @param array<string, string> $parameters
     * @param list<string>          $more
     *
     * @return array{label: string, parameters: array<string, string>}|null
     */
    private function regex(array $rule, array $parameters, array $more): ?array
    {
        if (!\is_string($rule['pattern'] ?? null)) {
            return null;
        }

        $replacement = \is_scalar($rule['replacement'] ?? null) ? (string) $rule['replacement'] : '';
        $parameters['%more%'] = $this->more($more);

        if ('' === $replacement && \in_array($rule['pattern'], self::SPACES, true)) {
            return ['label' => 'Remove the spaces from the values of the column "%column%"%more%', 'parameters' => $parameters];
        }

        $parameters['%pattern%'] = $this->clip($rule['pattern']);

        if ('' === $replacement) {
            return ['label' => 'Remove from the values of the column "%column%" what matches the regular expression %pattern%%more%', 'parameters' => $parameters];
        }

        return ['label' => 'Replace in the values of the column "%column%" what matches the regular expression %pattern% by "%replacement%"%more%', 'parameters' => $parameters + ['%replacement%' => $this->clip($replacement)]];
    }

    /**
     * @return array{label: string, parameters: array<string, string>}|null
     */
    private function grouping(Proposal $proposal): ?array
    {
        $grouping = $proposal->details['grouping'] ?? null;
        $rule = $proposal->details['rule'] ?? null;

        if (!\is_array($grouping)) {
            return null;
        }

        if (\is_array($rule) && 'regex' === ($rule['type'] ?? null) && \is_string($rule['column'] ?? null) && \is_string($rule['pattern'] ?? null)) {
            return ['label' => 'Gather the lines into products: the product is read in the column "%column%" (regular expression %pattern%)', 'parameters' => ['%column%' => $this->clip($rule['column']), '%pattern%' => $this->clip($rule['pattern'])]];
        }

        if (\is_string($grouping['parentColumn'] ?? null)) {
            return ['label' => 'Gather the lines into products by the column "%column%"', 'parameters' => ['%column%' => $this->clip($grouping['parentColumn'])]];
        }

        $columns = $grouping['keyColumns'] ?? null;

        if (!\is_array($columns) || [] === $columns) {
            return null;
        }

        return 1 === \count($columns)
            ? ['label' => 'Gather the lines into products by the column "%column%"', 'parameters' => ['%column%' => $this->clip((string) $columns[0])]]
            : ['label' => 'Gather the lines into products by the columns %columns%', 'parameters' => ['%columns%' => $this->listed(array_map('strval', array_values($columns)))]];
    }

    /**
     * The explanation of a line to leave out is an English sentence of the code: it is told in the language of the page.
     *
     * @return array{label: string, parameters: array<string, string>}
     */
    private function skippedLine(Proposal $proposal): array
    {
        $parameters = $this->plain($proposal->parameters);

        if (isset($parameters['%description%'])) {
            $parameters['%description%'] = $this->translator->trans($parameters['%description%'], [], self::DOMAIN);
        }

        return ['label' => $proposal->label(), 'parameters' => $parameters];
    }

    /**
     * What the analysis wrote to justify the proposal, told in the language of the page when it is a sentence of the code.
     */
    public function reason(Proposal $proposal): string
    {
        return ProposalKind::SkippedLine === $proposal->kind || $proposal->isUnanswered() ? $this->translator->trans($proposal->reason, [], self::DOMAIN) : $proposal->reason;
    }

    /**
     * @param array<string, mixed> $parameters
     *
     * @return array<string, string>
     */
    private function plain(array $parameters): array
    {
        return array_map(static fn (mixed $value): string => \is_scalar($value) ? (string) $value : '', $parameters);
    }

    /**
     * A value the AI wrote, cut so that one long value does not swell the card of a question.
     */
    private function clip(string $value): string
    {
        return mb_strimwidth($value, 0, self::MAXIMUM_VALUE_WIDTH, '…');
    }

    /**
     * @param list<string> $fragments
     */
    private function more(array $fragments): string
    {
        return [] === $fragments ? '' : ' ('.implode('; ', $fragments).')';
    }

    private function unit(string $unit): string
    {
        return \in_array($unit, self::UNITS, true) ? $this->translator->trans('unit.'.$unit, [], self::DOMAIN) : $unit;
    }

    /**
     * @param array<array-key, mixed> $values
     */
    private function pairs(array $values): string
    {
        $pairs = [];

        foreach ($values as $from => $to) {
            $pairs[] = $this->translator->trans('"%from%" by "%to%"', ['%from%' => $this->clip((string) $from), '%to%' => $this->clip(\is_scalar($to) ? (string) $to : '')], self::DOMAIN);
        }

        return $this->shortened($pairs);
    }

    /**
     * @param list<string> $values
     */
    private function listed(array $values): string
    {
        return $this->shortened(array_map(fn (string $value): string => '"'.$this->clip($value).'"', $values));
    }

    /**
     * @param list<string> $items
     */
    private function shortened(array $items): string
    {
        $shown = \array_slice($items, 0, self::LISTED_VALUES);
        $text = implode(', ', $shown);

        return \count($items) > self::LISTED_VALUES
            ? $text.' '.$this->translator->trans('and %count% more', ['%count%' => (string) (\count($items) - self::LISTED_VALUES)], self::DOMAIN)
            : $text;
    }
}

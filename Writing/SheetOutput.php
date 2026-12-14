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

namespace CatalogAssistant\Writing;

use CatalogAssistant\Ai\AiCallFailed;
use CatalogAssistant\Ai\AiFailureReason;
use CatalogAssistant\Ai\StructuredCall;
use CatalogAssistant\Ai\StructuredCaller;
use CatalogAssistant\Ai\StructuredResult;
use CatalogAssistant\Ai\UntrustedText;
use CsvImporter\Import\HtmlCleaner;
use Thelia\Domain\Ai\AiOutputSchema;

/**
 * What the AI returns for sheets: the schema asked for, the checks the code does on the answer, and the cleaning
 * of each text before it is written. The errors it reports name a sheet and a field, never a text of the answer.
 */
final readonly class SheetOutput
{
    public function __construct(private HtmlCleaner $cleaner)
    {
    }

    public function schema(string $name): AiOutputSchema
    {
        $text = ['type' => 'string'];

        return new AiOutputSchema($name, [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['sheets'],
            'properties' => [
                'sheets' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['id', ...SheetTexts::FIELDS],
                        'properties' => [
                            'id' => ['type' => 'integer'],
                            SheetTexts::TITLE => $text,
                            SheetTexts::CHAPO => $text,
                            SheetTexts::DESCRIPTION => $text,
                            SheetTexts::META_TITLE => $text,
                            SheetTexts::META_DESCRIPTION => $text,
                        ],
                    ],
                ],
            ],
        ]);
    }

    /**
     * A text as it is stored: plain on one line for the title, the short description and the search engine texts,
     * limited HTML for the description.
     */
    public function normalise(string $field, string $raw): string
    {
        if (SheetTexts::DESCRIPTION === $field) {
            $cleaned = trim($this->cleaner->clean(mb_scrub($raw, 'UTF-8')));

            return '' === UntrustedText::plain($cleaned) ? '' : $cleaned;
        }

        return trim((string) preg_replace('/(*UCP)\s+/u', ' ', UntrustedText::plain($raw)));
    }

    /**
     * The texts of a supplier file kept as they are, once cleaned, for the modes that call no AI.
     *
     * @param array<string, string> $raw
     *
     * @return array<string, string>
     */
    public function verbatim(array $raw): array
    {
        $texts = [];

        foreach (SheetTexts::FIELDS as $field) {
            $text = isset($raw[$field]) ? $this->normaliseSource($field, $raw[$field]) : '';

            if ('' !== $text) {
                $texts[$field] = $text;
            }
        }

        return $texts;
    }

    /**
     * Calls the AI and has the answer checked. When the answer is refused twice and the call held several sheets, the
     * exception tells which sheets were right and which were not.
     *
     * @param array<int, list<string>> $required the fields each sheet must come back with, by product
     *
     * @throws AiCallFailed
     * @throws SheetsRefused
     */
    public function call(StructuredCaller $caller, StructuredCall $call, array $required): StructuredResult
    {
        $last = null;

        try {
            return $caller->call($call, function (array $data) use (&$last, $required): array {
                $last = $data;

                return $this->errors($data, $required);
            });
        } catch (AiCallFailed $failure) {
            if (AiFailureReason::InvalidOutput !== $failure->reason || \count($required) < 2) {
                throw $failure;
            }

            $faulty = null === $last ? array_keys($required) : $this->faultySheets($last, $required);
            $right = null === $last ? [] : $this->texts($last, array_diff_key($required, array_flip($faulty)));

            throw new SheetsRefused($failure, new AuthoredTexts($right, '0'), $faulty);
        }
    }

    /**
     * The sheets an answer got wrong: an empty or too long text, a sheet missing or returned twice.
     *
     * @param array<int, list<string>> $required
     * @param array<string, mixed>     $data
     *
     * @return list<int>
     */
    public function faultySheets(array $data, array $required): array
    {
        $entries = $data['sheets'] ?? null;

        if (!\is_array($entries) || !array_is_list($entries)) {
            return array_keys($required);
        }

        $faulty = [];
        $seen = [];

        foreach ($entries as $entry) {
            $id = \is_array($entry) && \is_int($entry['id'] ?? null) ? $entry['id'] : null;

            if (null === $id || !isset($required[$id])) {
                continue;
            }

            if (isset($seen[$id]) || [] !== $this->errorsOfSheet($id, $entry, $required[$id])) {
                $faulty[$id] = true;
            }

            $seen[$id] = true;
        }

        foreach (array_keys($required) as $id) {
            if (!isset($seen[$id])) {
                $faulty[$id] = true;
            }
        }

        return array_keys($faulty);
    }

    /**
     * @param array<int, list<string>> $required the fields each sheet must come back with, by product
     * @param array<string, mixed>     $data
     *
     * @return list<string>
     */
    public function errors(array $data, array $required): array
    {
        $entries = $data['sheets'] ?? null;

        if (!\is_array($entries) || !array_is_list($entries)) {
            return ['the answer has no list "sheets"'];
        }

        $errors = [];
        $seen = [];

        foreach ($entries as $position => $entry) {
            $id = \is_array($entry) && \is_int($entry['id'] ?? null) ? $entry['id'] : null;

            if (null === $id || !isset($required[$id])) {
                $errors[] = \sprintf('entry %d of "sheets" has no id of a requested sheet', $position + 1);

                continue;
            }

            if (isset($seen[$id])) {
                $errors[] = \sprintf('sheet %d is returned more than once', $id);

                continue;
            }

            $seen[$id] = true;
            array_push($errors, ...$this->errorsOfSheet($id, $entry, $required[$id]));
        }

        foreach (array_keys($required) as $id) {
            if (!isset($seen[$id])) {
                $errors[] = \sprintf('sheet %d is missing', $id);
            }
        }

        return $errors;
    }

    /**
     * @param array<int, list<string>> $required
     * @param array<string, mixed>     $data
     *
     * @return array<int, SheetTexts>
     */
    public function texts(array $data, array $required): array
    {
        $texts = [];

        foreach ($data['sheets'] ?? [] as $entry) {
            $id = $entry['id'] ?? null;

            if (!\is_int($id) || !isset($required[$id])) {
                continue;
            }

            $values = [];

            foreach ($required[$id] as $field) {
                $value = \is_string($entry[$field] ?? null) ? $this->normalise($field, $entry[$field]) : '';

                if ('' !== $value) {
                    $values[$field] = $value;
                }
            }

            $texts[$id] = new SheetTexts($values);
        }

        return $texts;
    }

    /**
     * @param array<string, mixed> $entry
     * @param list<string>         $required
     *
     * @return list<string>
     */
    private function errorsOfSheet(int $id, array $entry, array $required): array
    {
        $errors = [];

        foreach ($required as $field) {
            $raw = $entry[$field] ?? null;

            if (!\is_string($raw) || '' === ($text = $this->normalise($field, $raw))) {
                $errors[] = \sprintf('sheet %d: %s is empty', $id, $field);

                continue;
            }

            $limit = match ($field) {
                SheetTexts::TITLE => SheetTexts::MAXIMUM_TITLE_LENGTH,
                SheetTexts::META_TITLE => SheetTexts::MAXIMUM_META_TITLE_LENGTH,
                SheetTexts::META_DESCRIPTION => SheetTexts::MAXIMUM_META_DESCRIPTION_LENGTH,
                default => null,
            };

            if (null !== $limit && mb_strlen($text) > $limit) {
                $errors[] = \sprintf('sheet %d: %s has %d characters, %d at most', $id, $field, mb_strlen($text), $limit);
            }
        }

        return $errors;
    }

    private function normaliseSource(string $field, string $raw): string
    {
        return SheetTexts::CHAPO === $field
            ? $this->normalise(SheetTexts::DESCRIPTION, $raw)
            : $this->normalise($field, $raw);
    }
}

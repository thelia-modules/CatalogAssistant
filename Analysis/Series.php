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

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The questions the analysis of one deposit asks, in the order SeriesArranger lists them.
 */
#[Exclude]
final readonly class Series
{
    public const OPEN = 'open';
    public const CLOSED = 'closed';

    /**
     * @param array<string, mixed>|null                                   $proposedModel the model of an unknown supplier, kept until every question is answered
     * @param list<array{column: string, value: ?string, reason: string}> $pendingMarks  reviews to record when the proposed model is saved
     * @param list<Question>                                              $questions
     */
    public function __construct(
        public int $id,
        public ?int $supplierModelId,
        public string $name,
        public string $locale,
        public string $status,
        public ?array $proposedModel,
        public array $pendingMarks,
        public array $questions,
    ) {
    }

    public function isOpen(): bool
    {
        return self::OPEN === $this->status;
    }

    /**
     * @return list<Question>
     */
    public function openQuestions(): array
    {
        return array_values(array_filter($this->questions, static fn (Question $question): bool => $question->isOpen()));
    }

    /**
     * The columns whose question waits for an answer: the model of the series does not hold them yet.
     *
     * @return list<string>
     */
    public function openColumns(): array
    {
        return self::openColumnsOf($this->questions);
    }

    /**
     * @param list<Question> $questions
     *
     * @return list<string>
     */
    public static function openColumnsOf(array $questions): array
    {
        $columns = [];

        foreach ($questions as $question) {
            if ($question->isOpen() && ProposalKind::Column === $question->proposal->kind && null !== $question->proposal->column) {
                $columns[] = $question->proposal->column;
            }
        }

        return $columns;
    }

    /**
     * The columns the merchant gave an answer for: one the model does not hold was ignored.
     *
     * @param list<Question> $questions
     *
     * @return list<string>
     */
    public static function answeredColumnsOf(array $questions): array
    {
        $columns = [];

        foreach ($questions as $question) {
            if (!$question->isOpen() && ProposalKind::Column === $question->proposal->kind && null !== $question->proposal->column) {
                $columns[] = $question->proposal->column;
            }
        }

        return $columns;
    }
}

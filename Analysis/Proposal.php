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

use CatalogAssistant\Supplier\SupplierModelDefinition;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * One thing the AI proposes, with the answer it proposes, how sure it is and why. It becomes a question of
 * the series, or is applied as it stands when the series is already full, never a category or a value that creates
 * something or that the AI is not sure of.
 */
#[Exclude]
final readonly class Proposal
{
    /** Key of the details of a value the AI gave no usable answer for: nothing is proposed for it */
    public const UNANSWERED = 'unanswered';

    /** The reason of such a proposal, a key of the translation catalog */
    public const UNANSWERED_REASON = 'The AI gave no usable answer for this value.';

    /** Key of the details of a column proposed as a price that looks like the purchase price of the supplier */
    public const PURCHASE_PRICE = 'purchasePrice';

    /** Key of the details of such a column when a coefficient that the analysis proposed (a question of its own) turns it into a selling price */
    public const PRICED_BY_RULE = 'pricedByRule';

    /**
     * @param array<string, string> $parameters the values of the placeholders of the sentence of its kind
     * @param array<string, mixed>  $answer     the proposed answer; its shape depends on the kind (see AnswerApplier)
     * @param list<string>          $choices    other answers worth offering
     * @param array<string, mixed>  $details    what the kind needs to apply the answer: the rule, the grouping, the groups shown as an example
     */
    public function __construct(
        public ProposalKind $kind,
        public string $subject,
        public ?string $column,
        public array $parameters,
        public array $answer,
        public array $choices,
        public float $certainty,
        public string $reason,
        public int $rows,
        public bool $creates = false,
        public array $details = [],
    ) {
        if ($certainty < 0.0 || $certainty > 1.0 || is_nan($certainty)) {
            throw new \InvalidArgumentException('The certainty of a proposal is between 0 and 1.');
        }
    }

    /**
     * True when the answer makes something new in the shop: a category to create, a value of an attribute that does not exist.
     */
    public function createsSomething(): bool
    {
        return $this->creates || true === ($this->details['isNew'] ?? false);
    }

    /**
     * True for a column proposed as a price that looks like the purchase price of the supplier, covered or not.
     */
    public function isPurchasePrice(): bool
    {
        return true === ($this->details[self::PURCHASE_PRICE] ?? false);
    }

    /**
     * True for a value the AI gave no usable answer for.
     */
    public function isUnanswered(): bool
    {
        return true === ($this->details[self::UNANSWERED] ?? false);
    }

    /**
     * True for a category or a value of an attribute the AI is less sure of than the model asks: it is never written
     * without the answer of the merchant, unless he takes it himself when he finishes the series.
     */
    public function isDoubtful(float $certaintyThreshold): bool
    {
        return $this->kind->choosesInTheShop() && $this->certainty < $certaintyThreshold;
    }

    /**
     * True for a question that takes none of the places of a series: a value without an answer, a category or a value
     * that creates something or that the AI is not sure of. It is asked whatever the number of questions.
     */
    public function isAlwaysAsked(float $certaintyThreshold): bool
    {
        return $this->isUnanswered() || $this->createsSomething() || $this->isDoubtful($certaintyThreshold);
    }

    /**
     * True when the proposal, taken without an answer of its own, puts the sheets it touches in review: the AI is not sure
     * of it, or it creates something in the shop.
     */
    public function needsReview(float $certaintyThreshold): bool
    {
        return $this->certainty < $certaintyThreshold || $this->createsSomething();
    }

    /**
     * True for a proposal about a value that the model leaves with nothing to ask: its column is read as another field, or,
     * for a reference, a column is now read as the category.
     */
    public function isOvertakenBy(SupplierModelDefinition $model): bool
    {
        return ProposalKind::Reference === $this->kind
            ? $model->readsACategoryColumn()
            : $model->readsAsAnotherField($this->kind->value, $this->column, $this->details['attribute'] ?? null);
    }

    /**
     * True when the merchant must answer the question himself: it is never accepted in a block, never applied with its
     * proposed answer, whatever its certainty. A purchase price imported as the selling price sells at a loss. A column
     * that a proposed coefficient covers is asked like the others, until the merchant refuses that coefficient: the
     * question is then marked again (see SeriesService).
     */
    public function mustBeAnswered(): bool
    {
        return $this->isUnanswered() || ($this->isPurchasePrice() && true !== ($this->details[self::PRICED_BY_RULE] ?? false));
    }

    /**
     * The same proposal, with no coefficient left to cover the column.
     */
    public function withoutCoefficient(): self
    {
        return new self($this->kind, $this->subject, $this->column, $this->parameters, $this->answer, $this->choices, $this->certainty, $this->reason, $this->rows, $this->creates, [...$this->details, self::PRICED_BY_RULE => false]);
    }

    public function label(): string
    {
        return $this->isUnanswered() ? $this->kind->unansweredTemplate() : $this->kind->template($this->creates);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind->value,
            'subject' => $this->subject,
            'column' => $this->column,
            'parameters' => $this->parameters,
            'answer' => $this->answer,
            'choices' => $this->choices,
            'certainty' => $this->certainty,
            'reason' => $this->reason,
            'rows' => $this->rows,
            'creates' => $this->creates,
            'details' => $this->details,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            ProposalKind::from((string) $data['kind']),
            (string) $data['subject'],
            null === $data['column'] ? null : (string) $data['column'],
            $data['parameters'],
            $data['answer'],
            $data['choices'],
            (float) $data['certainty'],
            (string) $data['reason'],
            (int) $data['rows'],
            (bool) $data['creates'],
            $data['details'],
        );
    }
}

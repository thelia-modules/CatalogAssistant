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
 * One thing the AI proposes, with the answer it proposes, how sure it is and why. It becomes a question of
 * the series, or is applied as it stands when the series is already full.
 */
#[Exclude]
final readonly class Proposal
{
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

    public function label(): string
    {
        return $this->kind->template($this->creates);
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

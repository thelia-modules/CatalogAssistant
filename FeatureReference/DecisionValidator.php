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

namespace CatalogAssistant\FeatureReference;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Checks the answer of the call that keeps or drops features. It refers to a feature by its place in the call and never
 * repeats a name of the supplier file.
 */
#[Exclude]
final readonly class DecisionValidator
{
    /**
     * @param list<SourceFeature> $batch           the features of the call, in the order of their index
     * @param list<string>        $locales         the default language first
     * @param array<int, string>  $shopTitles      the features of the shop, id => title in the default language
     * @param list<int>           $shopTemplateIds
     * @param array<string, int>  $shopByTitle     lower-case title => id
     * @param list<?int>          $groups          the unit group of each feature of the batch, null when it is alone
     * @param array<string, true> $takenNames      lower-case names of the features already kept
     * @param array<int, true>    $takenIds        ids of the shop features already used
     */
    public function __construct(
        private array $batch,
        private array $locales,
        private array $shopTitles,
        private array $shopTemplateIds,
        private array $shopByTitle,
        private array $groups,
        private array $takenNames,
        private array $takenIds,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return list<string>
     */
    public function __invoke(array $data): array
    {
        $errors = [];
        $answers = $data['features'] ?? null;

        if (!\is_array($answers) || !array_is_list($answers)) {
            return ['"features" is a list'];
        }

        $seen = [];
        $keptInGroup = [];
        $names = $this->takenNames;
        $ids = $this->takenIds;

        foreach ($answers as $answer) {
            $index = \is_array($answer) ? ($answer['index'] ?? null) : null;

            if (!\is_int($index) || !isset($this->batch[$index])) {
                $errors[] = 'an answer has an index that is not one of the features sent';

                continue;
            }

            if (isset($seen[$index])) {
                $errors[] = 'feature '.$index.' is answered twice';

                continue;
            }

            $seen[$index] = true;
            $where = 'feature '.$index;

            if (!\is_bool($answer['keep'] ?? null)) {
                $errors[] = $where.': "keep" is true or false';

                continue;
            }

            $certainty = $answer['certainty'] ?? null;

            if ((!\is_int($certainty) && !\is_float($certainty)) || $certainty < 0 || $certainty > 1) {
                $errors[] = $where.': the certainty is a number from 0 to 1';
            }

            if (!\is_string($answer['reason'] ?? null)) {
                $errors[] = $where.': the reason is a sentence';
            }

            if (!$answer['keep']) {
                continue;
            }

            $matched = $answer['matchedFeatureId'] ?? null;

            if (!\is_int($matched) || (0 !== $matched && !isset($this->shopTitles[$matched]))) {
                $errors[] = $where.': matchedFeatureId is 0 or the id of a feature of the shop';
                $matched = 0;
            }

            $translated = AnswerText::byLocale($answer['names'] ?? null, $this->locales, false, $where.' names', $errors);

            foreach ($this->locales as $locale) {
                if (!isset($translated[$locale])) {
                    $errors[] = $where.': the name in '.$locale.' is missing';
                }
            }

            $templates = $answer['templateIds'] ?? null;

            if (!\is_array($templates) || array_filter($templates, fn (mixed $id): bool => !\is_int($id) || !\in_array($id, $this->shopTemplateIds, true)) !== []) {
                $errors[] = $where.': templateIds are ids of templates of the shop';
            }

            $name = 0 !== $matched ? $this->shopTitles[$matched] : ($translated[$this->locales[0]] ?? null);

            if (null !== $name) {
                $lowered = mb_strtolower($name);

                if (0 === $matched && isset($this->shopByTitle[$lowered])) {
                    $errors[] = $where.': its name is the name of the feature '.$this->shopByTitle[$lowered].' of the shop, which must be matched, not created again';
                } elseif (isset($names[$lowered])) {
                    $errors[] = $where.': its name is already the name of another kept feature';
                }

                $names[$lowered] = true;
            }

            if (0 !== $matched) {
                if (isset($ids[$matched])) {
                    $errors[] = $where.': the feature '.$matched.' of the shop is already matched by another feature';
                }

                $ids[$matched] = true;
            }

            if (null !== ($this->groups[$index] ?? null)) {
                $keptInGroup[$this->groups[$index]][] = $index;
            }
        }

        foreach (array_keys($this->batch) as $index) {
            if (!isset($seen[$index])) {
                $errors[] = 'feature '.$index.' is not answered';
            }
        }

        foreach ($keptInGroup as $indexes) {
            if (\count($indexes) > 1) {
                $errors[] = 'features '.implode(', ', $indexes).' hold the same measure in different units: keep one of them';
            }
        }

        return $errors;
    }
}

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
 * Checks the answer of the call that translates names and values. The default language of a value is required, the
 * other languages are completed by a later call when they are missing.
 */
#[Exclude]
final readonly class TranslationValidator
{
    /**
     * @param list<array{names: list<string>, values: list<list<string>>}> $asked   by index of the call: the locales asked for the name, and by index of value the locales asked
     * @param list<string>                                                 $locales the default language first
     */
    public function __construct(private array $asked, private array $locales)
    {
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

        foreach ($answers as $answer) {
            $index = \is_array($answer) ? ($answer['index'] ?? null) : null;

            if (!\is_int($index) || !isset($this->asked[$index])) {
                $errors[] = 'an answer has an index that is not one of the features sent';

                continue;
            }

            if (isset($seen[$index])) {
                $errors[] = 'feature '.$index.' is answered twice';

                continue;
            }

            $seen[$index] = true;
            $where = 'feature '.$index;
            $asked = $this->asked[$index];

            $names = AnswerText::byLocale($answer['names'] ?? null, $asked['names'], false, $where.' names', $errors);

            foreach ($asked['names'] as $locale) {
                if (!isset($names[$locale])) {
                    $errors[] = $where.': the name in '.$locale.' is missing';
                }
            }

            $values = $answer['values'] ?? null;

            if (!\is_array($values) || !array_is_list($values)) {
                $errors[] = $where.': the values are a list';

                continue;
            }

            $valuesSeen = [];

            foreach ($values as $value) {
                $valueIndex = \is_array($value) ? ($value['index'] ?? null) : null;

                if (!\is_int($valueIndex) || !isset($asked['values'][$valueIndex])) {
                    $errors[] = $where.': a value has an index that was not asked for';

                    continue;
                }

                if (isset($valuesSeen[$valueIndex])) {
                    $errors[] = $where.' value '.$valueIndex.' is answered twice';

                    continue;
                }

                $valuesSeen[$valueIndex] = true;
                $texts = AnswerText::byLocale($value['translations'] ?? null, $asked['values'][$valueIndex], true, $where.' value '.$valueIndex, $errors);

                if (\in_array($this->locales[0], $asked['values'][$valueIndex], true) && !isset($texts[$this->locales[0]])) {
                    $errors[] = $where.' value '.$valueIndex.': the text in '.$this->locales[0].' is missing';
                }
            }

            foreach (array_keys($asked['values']) as $valueIndex) {
                if (!isset($valuesSeen[$valueIndex])) {
                    $errors[] = $where.' value '.$valueIndex.' is not answered';
                }
            }
        }

        foreach (array_keys($this->asked) as $index) {
            if (!isset($seen[$index])) {
                $errors[] = 'feature '.$index.' is not answered';
            }
        }

        return $errors;
    }
}

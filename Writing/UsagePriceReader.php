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

use Thelia\Domain\Ai\AsAiUsage;
use Thelia\Model\AiModelQuery;
use Thelia\Model\AiTierAssignmentQuery;
use Thelia\Model\AiUsageSettingQuery;

/**
 * The price of the model that answers an AI usage, read in the settings of the AI layer of the core without any call:
 * the model the merchant pinned to the usage, else the one assigned to its range (the one the merchant chose for the
 * usage, else the one the usage declared). Prices are per million tokens, in the currency of the model.
 */
final readonly class UsagePriceReader
{
    /**
     * @param class-string $serviceClass a class that carries the #[AsAiUsage] declaration of the usage
     *
     * @return array{input: string, output: string}|null null when the usage has no model yet
     */
    public function of(string $serviceClass): ?array
    {
        $attributes = (new \ReflectionClass($serviceClass))->getAttributes(AsAiUsage::class);

        if ([] === $attributes) {
            return null;
        }

        $usage = $attributes[0]->newInstance();
        $setting = AiUsageSettingQuery::create()->findOneByUsageId($usage->id);
        $modelId = $setting?->getPinnedModelId();

        if (null === $modelId) {
            $tier = $setting?->effectiveTier($usage->tier) ?? $usage->tier;
            $modelId = AiTierAssignmentQuery::create()->findOneByTier($tier->value)?->getModelId();
        }

        $model = null === $modelId ? null : AiModelQuery::create()->findPk($modelId);

        if (null === $model || !$model->getActive()) {
            return null;
        }

        return ['input' => (string) $model->getInputPrice(), 'output' => (string) $model->getOutputPrice()];
    }
}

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
 * An answer already given cannot be changed: the question is not answered yet, the series is finished, or the answer
 * wrote something in the model that changing it would not take back. The message is a key of the translation domain
 * "catalogassistant.bo.default-twig".
 */
#[Exclude]
final class RevisionRefused extends \LogicException
{
    public static function notAnswered(): self
    {
        return new self('This question is not answered yet: answer it first.');
    }

    public static function seriesFinished(): self
    {
        return new self('The series is finished: the answers can no longer be changed.');
    }

    public static function leavesATrace(): self
    {
        return new self('This answer cannot be changed: a rule, a grouping or a line left out is already in the model.');
    }

    public static function valuesDependOnIt(): self
    {
        return new self('This column cannot change what it holds: values were already settled for it by other answers.');
    }
}

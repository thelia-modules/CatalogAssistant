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

enum OutcomeStatus: string
{
    /** The deposit is a known supplier's: its model is used, new values were matched. */
    case Recognized = 'recognized';

    /** Two models fit about as well: the merchant chooses, nothing was asked of the AI. */
    case Ambiguous = 'ambiguous';

    /** The deposit was unknown: a model is proposed with a series of questions. */
    case Analysed = 'analysed';
}

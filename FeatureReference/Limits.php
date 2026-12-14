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

/**
 * The sizes the feature reference keeps to, so that a supplier with hundreds of features stays a few calls.
 */
final readonly class Limits
{
    /** Features the module looks at in one run; the less frequent ones wait for a next run. */
    public const FEATURES_PER_RUN = 600;

    /** Features judged by one call: keep or drop, match, names. Only a short sample of values is sent. */
    public const DECISIONS_PER_CALL = 40;

    /** Values sent with a feature to judge it. */
    public const SAMPLE_VALUES = 15;

    /** Features translated by one call. */
    public const TRANSLATED_FEATURES_PER_CALL = 40;

    /** Values translated by one call, whatever the number of languages. */
    public const TRANSLATED_VALUES_PER_CALL = 300;

    /** A feature with more distinct values than this holds free text (a measure, a model number): its values are not translated. */
    public const TRANSLATED_VALUES_PER_FEATURE = 60;

    /** A value longer than this is free text too. */
    public const VALUE_LENGTH = 120;

    /** Distinct cells followed by feature in a file; the others are counted and not kept. */
    public const TRACKED_CELLS_PER_FEATURE = 2000;

    /** Existing values of a matched feature sent as the vocabulary to reuse. */
    public const SHOP_VALUES_PER_FEATURE = 100;

    /** Existing features of the shop sent for matching. */
    public const SHOP_FEATURES = 400;

    /** Entries of the table of values of one feature column in the profile. */
    public const MAP_ENTRIES_PER_COLUMN = 2000;

    /** Rows read from a merchant mapping table. */
    public const MAPPING_ROWS = 5000;

    /** Characters of a name or a value as the shop stores it. */
    public const TEXT_LENGTH = 255;
}

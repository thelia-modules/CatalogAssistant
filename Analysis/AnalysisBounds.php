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

/**
 * What is sent to the AI and what is read of a file, in numbers. Every bound is a ceiling, never a target.
 */
final class AnalysisBounds
{
    /** Rows of the sample taken at the start, spread over the file, and at the end of it. */
    public const SAMPLE_HEAD_ROWS = 10;
    public const SAMPLE_SPREAD_ROWS = 10;
    public const SAMPLE_TAIL_ROWS = 10;

    /** Characters of one cell in the sample, and of the whole sample of one file. */
    public const CELL_CHARACTERS = 120;
    public const SAMPLE_CHARACTERS_PER_FILE = 24000;

    /** Distinct values a column is tracked for while the file is read, and the ones sent. */
    public const DISTINCT_TRACKED = 500;
    public const DISTINCT_SENT = 200;
    public const DISTINCT_VALUE_CHARACTERS = 80;
    public const DISTINCT_CHARACTERS_PER_FILE = 40000;

    /** Files described to the AI, or groups of files of the same nature when the deposit holds more files. */
    public const MAXIMUM_FILES = 8;

    /** Characters of the headers, and of the file names, sent for a group of files. */
    public const HEADER_CHARACTERS_PER_GROUP = 24000;
    public const FILE_NAME_CHARACTERS_PER_GROUP = 2000;

    /** Entries of the shop sent as the referential. */
    public const REFERENTIAL_CATEGORIES = 400;
    public const REFERENTIAL_ATTRIBUTES = 40;
    public const REFERENTIAL_ATTRIBUTE_VALUES = 80;
    public const REFERENTIAL_FEATURES = 80;
    public const REFERENTIAL_BRANDS = 200;

    /** Values and characters of one request that matches new values, titles of one request that matches products. */
    public const MATCHING_VALUES_PER_CALL = 100;
    public const MATCHING_CHARACTERS_PER_CALL = 16000;
    public const MATCHING_TITLES_PER_CALL = 50;
    public const MATCHING_TITLE_CHARACTERS = 120;

    /** Matching requests of one analysis, each asked twice at most, and matching requests in a row without one right answer before the analysis stops. */
    public const MATCHING_REQUESTS_PER_ANALYSIS = 80;
    public const MATCHING_REQUESTS_WITHOUT_ANSWER = 2;

    /** Times a request whose answer was cut at the output limit is halved. */
    public const MATCHING_HALVINGS = 2;

    /** New values collected in one column of a known file before the rest is left out. */
    public const NEW_VALUES_PER_COLUMN = 2000;

    /** Places of one series: a category or a value that creates something, or the AI is not sure of, is asked beyond them (see SeriesArranger). */
    public const MAXIMUM_QUESTIONS = 20;

    public const ANALYSIS_OUTPUT_TOKENS = 12000;
    public const MATCHING_OUTPUT_TOKENS = 8000;
}

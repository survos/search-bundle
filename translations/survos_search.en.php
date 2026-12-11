<?php

/*
 * This file is part of the UxSearch project.
 *
 * (c) Mezcalito (https://www.mezcalito.fr)
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

return [
    'mode.label' => 'Search mode',
    'mode.instant' => 'Lexical',
    'mode.smart' => 'Semantic',
    'mode.hybrid' => 'Hybrid',
    'mode.describe' => 'Describe what you are looking for',
    'mode.placeholder' => 'Describe the subjects, themes, or kinds of records you want to find',
    'mode.submit_hint' => 'Press Search when ready. Your selected filters still apply.',
    'mode.settings' => 'Search settings',
    'mode.similarity' => 'Minimum similarity',
    'mode.error' => 'Search could not be completed. Please try again.',
    'mode.search' => 'Search',
    'mode.active' => 'Searching for: %query%',
    'go' => 'Go',
    'show_more' => 'Show more',
    'show_less' => 'Show less',
    'remove' => 'Remove',
    'reset_filters' => 'Reset filters',
    'results' => '{0} 0 result|{1} 1 result|]1,Inf] %count% results',
    'no_result' => 'No result',
    'range' => [
        'min' => 'Min',
        'max' => 'Max',
    ],
    'facet' => [
        'search' => 'Search %facet%',
        'search_placeholder' => 'Search',
        'search_relation_placeholder' => 'Find a %facet%…',
        'searching' => 'Searching…',
        'no_search_results' => 'No search results',
        'expand' => 'Expand %facet%',
        'collapse' => 'Collapse %facet%',
        'sort' => 'Sort %facet%',
        'sort_options' => [
            'count_desc' => 'Most Results',
            'count_asc' => 'Fewest Results',
            'string_asc' => 'A → Z',
            'string_desc' => 'Z → A',
            'number_asc' => 'Lowest First',
            'number_desc' => 'Highest First',
            'date_desc' => 'Newest First',
            'date_asc' => 'Oldest First',
        ],
    ],
    'pagination' => [
        'previous_page' => 'Previous page',
        'next_page' => 'Next page',
    ],
    'search' => [
        'placeholder' => 'Search here...',
    ],
];

<?php

declare(strict_types=1);

namespace Survos\SearchBundle\Adapter\Elasticsearch;

/**
 * How a search retrieves hits by default. The UI's search-mode tabs can still ask for semantic
 * or hybrid retrieval per query; this is what an untouched query uses.
 */
enum RetrievalMode: string
{
    /** Text matching (BM25), with fuzziness and prefix matching. */
    case Lexical = 'lexical';
    /** k-nearest-neighbour search on the vector field alone. */
    case Vector = 'vector';
    /** Lexical and kNN results merged with reciprocal rank fusion. */
    case Hybrid = 'hybrid';
}

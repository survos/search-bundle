<?php

declare(strict_types=1);

namespace Survos\SearchBundle\Adapter\Elasticsearch;

/** The dense_vector `similarity` written into the mapping. Semantic search needs cosine. */
enum VectorSimilarity: string
{
    case Cosine = 'cosine';
    case DotProduct = 'dot_product';
    case L2Norm = 'l2_norm';
    case MaxInnerProduct = 'max_inner_product';
}

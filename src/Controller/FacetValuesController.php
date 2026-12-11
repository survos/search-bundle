<?php

declare(strict_types=1);

namespace Survos\SearchBundle\Controller;

use Survos\SearchBundle\Search\Query;
use Survos\SearchBundle\Search\ResultSet\FacetValue;
use Survos\SearchBundle\Search\Searcher;
use Survos\SearchBundle\Search\SearchProvider;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Server-side search within one facet's values (InstantSearch's searchForFacetValues), called by the
 * RefinementList search box when the rendered list is not the whole facet.
 *
 * The search name, build options and fixed filters travel in the URL's `ctx` parameter, signed by
 * the server when it rendered the facet: the browser can change the text query and the public
 * filters, which it can change on the page anyway, but not the scope.
 *
 * POST body: {"property": "jurisdiction", "q": "virg", "limit": 20,
 *             "query": "", "searchMode": "lexical", "minimumSimilarity": null, "filters": {...}}
 * Response:  {"values": [{"value": "Virginia", "label": "Virginia", "count": 35407, "checked": false, "details": {}}]}
 */
final readonly class FacetValuesController
{
    public const string ROUTE = 'survos_search_facet_values';

    public function __construct(
        private SearchProvider $searchProvider,
        private Searcher $searcher,
        private UriSigner $uriSigner,
    ) {
    }

    /**
     * The signed URL a rendered facet posts its searches to.
     *
     * @param array{name: string, options: array<string, mixed>, fixedFilters: array<string, mixed>} $context
     */
    public static function signedUrl(UrlGeneratorInterface $urlGenerator, UriSigner $uriSigner, array $context): string
    {
        $ctx = rtrim(strtr(base64_encode(json_encode($context, \JSON_THROW_ON_ERROR)), '+/', '-_'), '=');

        return $uriSigner->sign($urlGenerator->generate(self::ROUTE, ['ctx' => $ctx], UrlGeneratorInterface::ABSOLUTE_URL));
    }

    #[Route('/search/facet-values', name: self::ROUTE, methods: ['POST'])]
    public function __invoke(Request $request): JsonResponse
    {
        if (!$this->uriSigner->checkRequest($request)) {
            return new JsonResponse(['message' => 'Invalid or missing facet search signature.'], 403);
        }

        try {
            if (strlen($request->getContent()) > 65536) {
                throw new \InvalidArgumentException('Request is too large.');
            }
            $context = json_decode(base64_decode(strtr((string) $request->query->get('ctx'), '-_', '+/')), true, 32, \JSON_THROW_ON_ERROR);
            if (!is_array($context) || !is_string($context['name'] ?? null)) {
                throw new \InvalidArgumentException('Invalid facet search context.');
            }
            $data = $request->toArray();
            $property = $data['property'] ?? null;
            if (!is_string($property) || '' === $property) {
                throw new \InvalidArgumentException('A facet property is required.');
            }
            $text = is_scalar($data['q'] ?? null) ? mb_substr((string) $data['q'], 0, 200) : '';
            $limit = is_numeric($data['limit'] ?? null) ? max(1, min(100, (int) $data['limit'])) : 20;

            $search = $this->searchProvider->getSearch($context['name'])->create(is_array($context['options'] ?? null) ? $context['options'] : []);
            $query = $search->createQuery();
            if (is_scalar($data['query'] ?? null)) {
                $query->setQueryString(mb_substr((string) $data['query'], 0, 2000));
            }
            if (is_string($data['searchMode'] ?? null)) {
                $query->setSearchMode($data['searchMode']);
            }
            if (is_numeric($data['minimumSimilarity'] ?? null)) {
                $query->setMinimumSimilarity((float) $data['minimumSimilarity']);
            }
            // Public filters first, then the signed fixed ones, which win on a shared property.
            foreach ([is_array($data['filters'] ?? null) ? $data['filters'] : [], is_array($context['fixedFilters'] ?? null) ? $context['fixedFilters'] : []] as $filters) {
                foreach (Query::filtersFromArray($filters) as $filter) {
                    $query->addActiveFilter($filter);
                }
            }

            $values = $this->searcher->searchFacetValues($query, $search, $property, $text, $limit);

            return new JsonResponse(['values' => array_map(static fn (FacetValue $value): array => $value->jsonSerialize(), $values)]);
        } catch (\InvalidArgumentException|\LogicException|\Survos\SearchBundle\Exception\SearchException|JsonException|\JsonException $error) {
            return new JsonResponse(['message' => $error->getMessage()], 400);
        }
    }
}

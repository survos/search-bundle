# InstantSearch with named searches

The optional `instantsearch` Stimulus controller uses actual InstantSearch.js widgets with
SearchBundle's named-query layer. Elasticsearch is the first evaluated backend (SearchBench),
not a mandatory engine. Search/index lifecycle remains in each engine's own bundle.

Enable the controller in `assets/controllers.json`. Install the InstantSearch and twig-browser
imports declared in this bundle's assets/package.json. `path()` comes from symfony/ux-router: the
controller imports the app's `router` module, mapped as `'router' => ['path' => './assets/router.js']` in
`importmap.php`. Neither FOSJsRoutingBundle nor FOSElasticaBundle is required. Expose result detail
routes with `options: ['expose' => true]` or `ux_router.routes`.

```yaml
survos_search:
    default_adapter: es
    entity_adapters:
        app_tenant: meili
    public_searches: [app_movie]
```

Both adapter names must be configured. `entity_adapters` keys are auto-entity search codes;
explicit search classes can continue to declare their adapter through `#[AsSearch]`.
The default is a fallback. Multiple engines over different entities are supported; deliberate
comparison searches over the same entity are also allowed.

The controller receives endpoint, name, template, sorts, and context values. Its targets are
query, hits, stats, pagination, current, clear, sort, facet, range, and error. Each facet/range
container declares `data-field`; a range can supply `data-label` for accessible input names. A refinement list can supply `data-value-labels` (JSON, raw value → display name) for values like `true`/`false`, and `data-searchable="true"` for a search box that finds any value server-side (InstantSearch's searchForFacetValues), not only the 100 most frequent. Use it on facets with many values, such as vendors or authors.
The template URL must return **plain Twig source**, not server-rendered hits. Browser Twig
renders each hit with `{hit, ...context}`. Escape source values; only use raw highlight fragments
when the selected adapter guarantees HTML encoding. Elasticsearch highlights use HTML encoding.
See SearchBench's `templates/search/browse.html.twig` and `card.browser.twig` for a complete app.

## HTTP contract

`POST /instant-search` (route `survos_search_instant`; respects the bundle route configuration)
accepts `{requests: [{indexName: "app_movie", params: {...}}]}` and returns `{results: [...]}`.
Nothing is exposed by default. Only names in `public_searches` are accepted. Do not allowlist
searches containing private documents without application authorization and tenant filtering.

Supported parameters: query, zero-based page, hitsPerPage (0–100), facetFilters (OR groups
within one facet, AND across facets), and numericFilters (`>=`, `<=`, `=`). A virtual index name
such as `app_movie::year:desc` selects an already-declared sort. Arbitrary index names, raw DSL,
cross-field OR groups and negative facet selections are rejected. Requests are bounded to ten
searches, 64 KiB body, 300 query characters, and the first 10,000 results. Facet-only requests
with zero hits are supported because InstantSearch sends them for disjunctive refinements.

Responses include hits/objectID, totals, paging, facets, numeric bounds, and safe ES highlights.
`Query::hydrateEntities=false` keeps the index projection intact and avoids loading Doctrine
entities for every browser request. Adapters must return document arrays for this endpoint;
object-returning Doctrine searches need an explicit projection before using it.

This implements the lexical widgets used by Bench, not every Algolia API feature. There is no
analytics/Insights, arbitrary filter language, geo search, or semantic parity promise.
Search-for-facet-values is supported: the helper sends `{type: "facet", facet, params: {facetQuery,
maxFacetHits, ...}}` through `search()`, and the endpoint answers `facetHits` from the adapter's
server-side value search (see [large and relation facets](large-and-relation-facets.md)). Adapters
without one filter the facet's returned values instead. Other Elasticsearch UI clients can use the existing Query/Searcher layer;
indexing and event synchronization are independent of the browser library.

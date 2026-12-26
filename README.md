# Survos Search Bundle

Reusable field-driven search for Symfony applications. SearchBundle owns the complete query/result kernel, faceted Live Component UI, AssetMapper-ready JavaScript and CSS, field-driven configuration, and portable search adapters.

Applications install one package and can choose Doctrine, Meilisearch, Algolia, SQLite FTS5, PostgreSQL BM25, or Elasticsearch without duplicating UI infrastructure.

## Search From Fields

Create a search class and point it at an entity or DTO class with `#[Field]` metadata:

```php
use Survos\FolioBundle\Entity\Row;
use Survos\SearchBundle\Search\AbstractFieldSearch;
use Survos\SearchBundle\Attribute\AsSearch;

#[AsSearch(index: Row::class, adapter: 'folio_fts')]
final class FolioRowSearch extends AbstractFieldSearch
{
    protected function getFieldClass(array $options = []): string
    {
        return Row::class;
    }

    public function build(array $options = []): void
    {
        parent::build($options);

        $this->setAdapterParameters([
            'table' => 'item',
            'ftsTable' => 'item_fts',
            'idColumn' => 'id',
            'labelColumn' => 'label',
            'contentColumns' => ['label', 'dto_data', 'extras'],
            'where' => 'core_id = :core',
            'params' => ['core' => $options['coreId']],
        ]);
    }
}
```

Render the first-party component:

```twig
<twig:Survos:Search:Layout name="folio_row" :options="{ coreId: core.id }"/>
```

## SQLite FTS5

Configure the SearchBundle adapter:

```yaml
survos_search:
    default_adapter: folio_fts
    adapters:
        folio_fts: 'sqlite-fts5://folio'
```

The DSN host is the Doctrine connection name. The adapter uses DBAL and SQLite FTS5:

- `MATCH` for full-text filtering
- `bm25(fts_table)` for score
- optional facet counts through normal SQL aggregation

Applications remain responsible for creating and maintaining the FTS5 virtual table. That is deliberate: folios, entities, and denormalized JSON payloads need different indexing strategies.

## PostgreSQL BM25

Configure:

```yaml
survos_search:
    adapters:
        pg_bm25: 'postgres-bm25://default'
```

The first target is `pg_textsearch`, which provides PostgreSQL BM25 indexes. This bundle keeps the SQL configurable because `pg_textsearch` and ParadeDB `pg_search` expose different operators.

## Elasticsearch 9

Installations can add Elasticsearch as another UX Search adapter without
coupling application code to the official client:

```yaml
# config/packages/survos_search.yaml
survos_search:
    default_adapter: elastic
    adapters:
        elastic: '%env(ELASTICSEARCH_DSN)%'
```

```dotenv
ELASTICSEARCH_DSN=elasticsearch://127.0.0.1:9200
```

Supported DSNs are:

- `elasticsearch://host:port` for HTTP
- `elasticsearch+https://host:port` for HTTPS
- basic authentication in the URL
- `?api_key=...` for API-key authentication

The adapter uses `elasticsearch/elasticsearch:^9.0`, Elastic's official PHP
client. Connections are created lazily by the adapter factory. The indexing
command pings the backend and reports a useful failure before attempting index
work.

An explicit search can control document shape and retrieval:

```php
public function build(array $options = []): void
{
    $this->setAdapterParameters([
        'index' => 'packages',
        'idField' => 'id',
        'searchFields' => ['name^3', 'description', 'searchText'],
        'sourceFields' => ['id', 'name', 'description', 'keywords'],
        'facetFields' => ['vendor' => 'vendor', 'keywords' => 'keywords'],
        'sortFields' => ['name' => 'name.keyword'],
        'mappings' => [
            'id' => ['type' => 'keyword'],
            'name' => [
                'type' => 'text',
                'fields' => ['keyword' => ['type' => 'keyword']],
            ],
            'description' => ['type' => 'text'],
            'keywords' => ['type' => 'keyword'],
            'searchText' => ['type' => 'text'],
            'vendor' => ['type' => 'keyword'],
            'embedding' => ['type' => 'dense_vector', 'dims' => 1536, 'index' => true, 'similarity' => 'cosine'],
        ],
        'retrievalMode' => $options['retrievalMode'] ?? 'lexical',
        'vectorField' => 'embedding',
        'vectorDimensions' => 1536,
        'embeddingProvider' => $this->embeddingProvider,
        // Application service: project catalog fields plus a valid persisted vector.
        'documentMapper' => $this->documentMapper,
    ]);
}
```

Every key above is a typed, documented argument of `ElasticsearchParameters`. An unknown key
or an out-of-range value fails before the search runs, with every problem listed and a
suggestion for a misspelling. List the options, or what one search resolves to:

```bash
bin/console survos:search:params es
bin/console survos:search:params --search packages
```

The array may also be written as `new ElasticsearchParameters(index: 'packages', …)` for
autocompletion; see [docs/elasticsearch.md](docs/elasticsearch.md#adapter-parameters-are-typed).

`embeddingProvider` implements `Contract\EmbeddingProviderInterface::embed(string): array`
or is a callable returning a list of floats. It embeds **queries**. The application
chooses the model and must generate and persist document embeddings separately.
`queryVector` can instead supply a vector or callable for tests or another query bridge.
Setting `vectorDimensions` does not create the dense-vector mapping; declare it as above.
`embeddingText` alone does not generate or cache document vectors.

Install `survos/elastic-bundle` for index lifecycle commands. After generating document
embeddings, rebuild a registered search into a new generation and swap its alias:

```bash
bin/console elastic:index:rebuild <search-code> --keep-old --batch-size=250
```

`survos:search:index` now handles database-native indexes and **skips Elasticsearch**.
ElasticBundle uses `documentProvider`/`documentMapper` when configured; otherwise it streams
Doctrine records. A vector-aware mapper must include the stored vector explicitly, exclude
stale vectors, and return `null` for a stale vector during incremental updates so an old
index value is cleared. Rebuilding an index should reuse persisted embeddings.

### Retrieval modes

- `lexical`: Elasticsearch multi-match/BM25
- `vector`: indexed `dense_vector` kNN retrieval
- `hybrid`: lexical plus vector retrieval fused with reciprocal rank fusion

The adapter first tries Elasticsearch's native RRF retriever. Native RRF is a
paid Elastic feature and returns HTTP 403 on the free self-managed license. In
that specific case the adapter automatically performs the two searches and
applies the same RRF formula client-side. Result-set metadata reports
`hybridImplementation` as `native_rrf` or `client_rrf`.

Every result set exposes backend-neutral diagnostic metadata including engine,
mode, elapsed Elasticsearch time, shard status, and hybrid implementation.
Each hit preserves its score plus optional highlight, explanation, index, and
per-retriever RRF rank details.

## Semantic search: consumer contract

Use the [Elasticsearch integration guide](docs/elasticsearch.md) for mapping, provider,
indexing, and UI examples; see [database adapters](docs/adapters.md#backend-independent-smart-search)
for PostgreSQL/pgvector and DuckDB configuration. This documents current source behavior;
consumers need a package revision containing the semantic/hybrid interfaces and UI.

| Backend | Semantic configuration | Hybrid tab |
|---|---|---|
| Elasticsearch | `embeddingProvider` (or `queryVector`), cosine `dense_vector` mapping | Yes |
| PostgreSQL vector/BM25 | `vectorColumn`, `vectorDimensions`, `queryEmbedder` | No |
| DuckDB | `vectorColumn`, `vectorDimensions`, `queryEmbedder` | No |
| Doctrine ORM | Application semantic hook; not enabled by a vector column alone | No |

For Elasticsearch's tabbed UI, keep adapter `retrievalMode: lexical`. The submitted
`Query::searchMode` selects `lexical`, `semantic`, or `hybrid`. Semantic is an exact
cosine cutoff search; it is **not** the existing `retrievalMode: vector` top-k search.
A non-lexical adapter default also changes what the Lexical tab executes.

| Tab | Controls and behavior | Score |
|---|---|---|
| Lexical | Live keyword input, field sorting, shared facets | Elasticsearch lexical relevance; not a probability |
| Semantic | Submitted description, cosine cutoff; full matching set before pagination | Cosine similarity + 1 (subtract 1 to display similarity) |
| Hybrid | Submitted text, cosine cutoff, semantic candidates (1–1000); shared facets | Reciprocal rank fusion; a different scale |

The Semantic cutoff defaults to **0.35 for Elasticsearch**, versus **0.3 for the SQL
vector adapters**. Tune it for the model and corpus. The hybrid cutoff applies only to
the vector branch; keyword matches can still qualify. An empty query browses without
calling the embedding provider. Selected facets survive tab switches and submissions.

```twig
<twig:Survos:Search:Layout
    name="catalog_search"
    :options="{hitTemplate: 'catalog/search_hit.html.twig'}"
    :urlRewriting="true"
/>
```

The search must be registered under that name. The component provides the tabs when
its adapter advertises the relevant capability; adding `#[Field]` alone does not enable
semantic search. Custom hit templates receive `hit`, `score`, and `hitMetadata`.
URL rewriting persists query, mode, cutoff, hybrid candidate count, pagination, and facets.
These tabs belong to the server-rendered LiveComponent UI; the separate InstantSearch
transport does not gain them automatically.

Consumers own document text preparation, model/revision selection, vector generation,
persistence, and stale-vector invalidation. `Search\EmbeddingProfile` fingerprints the
text plus model, dimensions, revision, and preprocessing version. Query and document
vectors must use compatible profiles, including any model-specific query/document prefixes.
Do not infer compatibility from equal dimensions or regenerate the corpus during reindexing.

JSONB is suitable for a durable vector cache projected into Elasticsearch. Direct SQL
semantic queries require the adapter's native vector representation (for example pgvector
in PostgreSQL). A Doctrine field type does not determine Elasticsearch's mapping. Keep
embedding payloads/fingerprints out of public fields, admin inference, and hit `sourceFields`.

Semantic Elasticsearch search scans eligible vectors; benchmark large datasets. Its facet
counts retain self-excluding filters and use the same similarity predicate as results.
Hybrid is a bounded ranking operation: Basic-license fallback totals/facets cover the
fused candidate union, not every corpus match. See the guide for limits and verification.

## Folio Direction

Do not add the search code to `folio-bundle`. Folio should consume this bundle by:

1. Creating/maintaining FTS5 tables next to folio SQLite tables.
2. Marking searchable/filterable folio row fields with `#[Field]` on DTOs or search-facing row models.
3. Creating small search classes that bind folio context (`core_id`, `dto_type`) into adapter parameters.

## Credits

The UX layer is derived from and inspired by [Mezcalito UX Search](https://github.com/Mezcalito/ux-search), released under the MIT license. SearchBundle retains attribution in the imported source and now maintains the integrated implementation under the `Survos\SearchBundle` namespace.

## Client-rendered InstantSearch

See [InstantSearch with named searches](docs/instantsearch.md) for the optional browser UI,
public HTTP allowlist, supported lexical features, and twig-browser/FOS route integration.

### Multi-valued Doctrine facets

For bounded catalogs with tags stored in JSON metadata, configure
`DoctrineAdapter::MULTI_VALUE_FACETS` as a map from facet property to a closure.
The closure receives a query builder and returns `entity identifier => list<string>`.
It must preserve the query's restrictions and return each root entity only once;
select scalar IDs and metadata rather than hydrating entities or opening files.

The adapter applies selected values with OR semantics before pagination, counts each
value once per root entity, and excludes a facet's own selection from its counts.
Other facets and text search still constrain those counts. This reads metadata into
PHP for portability across Doctrine databases; large catalogs should use a search
index or a normalized tag relation instead.


## edge-search over HTTP

`edge-search://[token@]host[:port]` (or `edge-search+https://`) queries an
`edge-search-server` collection: a small file index whose text stays in DuckDB. It suits
text-heavy data that rarely changes, such as historic newspapers.

```yaml
survos_search:
    adapters:
        edge: '%env(EDGE_SEARCH_DSN)%'
```

```php
$this->setAdapterParameters(['collection' => 'rappnews5254', 'rangeFacets' => ['year']])
    ->addFacet('kind', 'Kind')
    ->addFacet('year', 'Year', RangeSlider::class)
    ->addAvailableSort('date:desc', 'Newest first');
```

Searchable, facet and sort fields are defined in the server's collection config, which also owns
index building. `survos:search:params edge` lists the adapter's parameters. Selections within a
facet are ORed and its counts ignore its own selection. Lexical search only: there are no
vectors, relation facets or facet value search. When the result set's `totalExact` metadata is
false (phrases with 1,000 matches or more), the total can be far too high.

## DuckDB dataset search

The `duckdb://<provider>` adapter queries native PDO DuckDB connections. Implement
`DuckDbConnectionProviderInterface` in the consuming app; `name()` matches the DSN
suffix and `connect(array $options)` returns a read-only PDO connection. The bundle
autoconfigures the provider tag. DuckDB is optional for apps using other engines.

Register the adapter under `survos_search.adapters`, then use its name in `AsSearch`.
Required adapter parameter: `table` (a trusted table name or SQL subquery).
Additional parameters:

- `connectionOptions`: application-owned selection, such as `datasetCode`.
- `idColumn` (default `d.id`) and `selectColumns` (default `d.*`).
- `facetColumns`: facet property to trusted SQL expression, qualified with `d`.
- `listFacets`: native LIST columns, expanded with `unnest`; duplicate members count once per record.
- `rangeFacets`: numeric min/max statistics; all-null ranges are omitted from the UI.
- `sortColumns`: allowed sort keys to trusted SQL expressions.
- `where` and positional `params`: permanent scope predicates.
- `textColumns`: literal substring matching when no FTS function is configured.
- `ftsFunction`: a prebuilt `fts_<schema>_<table>.match_bm25` function. The connection
  must load `fts`; build the index before opening or publishing a read-only dataset.
- `ftsConjunctive` (default false): require all query terms when using FTS.
- `maxFacetValues` (default 100): maximum returned terms per facet.

Text and filter values use bound parameters. SQL identifiers and expressions are
trusted application configuration, never request parameters. Values are ORed within
a term facet and ANDed across facets. Each facet excludes its own filter while
retaining text and other filters. Counts cover the full matching dataset, not the
current page. Default FTS ranking is BM25 descending with a stable ID tie-breaker;
DuckDB's default FTS term matching is disjunctive, not exact-phrase matching.

For dynamic files, carry a validated `datasetCode` in Layout's read-only `options`
LiveProp. The search is recreated from these options on every component request.
A route listener may select the initial context but cannot alone select it for the
generic Live Component endpoint. Resolve keys through an application registry; do
not accept arbitrary local paths or remote URIs from the browser. Clear request
context and cached connections with `ResetInterface` in long-running workers.

Local and S3 connections use the same adapter. Remote providers attach an immutable
DuckDB file to an in-memory connection with `READ_ONLY` and load `httpfs` and `fts`.
Keep credentials in connection-scoped secrets, outside the published file.

In debug mode the DuckDB profiler panel records search SQL, bindings, dataset code,
execution time and failures. It does not record credential setup or connection/
extension loading. These native PDO calls do not appear in the Doctrine panel.

`Adapter\DuckDb\DuckDbFtsIndexer::build($pdo, $table, $id, $columns)` builds or
replaces a persisted FTS index on a local writable connection. Install the DuckDB
`fts` extension beforehand. The caller owns staging, transactions, checkpointing
and publication. Folio-specific DTO projection stays in folio-bundle; this service
has no folio dependency.

### Doctrine field predicates

`DoctrineAdapter::SEARCH_FIELD_PREDICATE` is an optional closure receiving the
Doctrine query builder, configured field path and keyword parameter name. Return
DQL for that field, or `null` to retain ordinary `LIKE` matching. It applies to
hits, totals and facet counts before pagination. Empty execution queries skip the
hook, allowing semantic adapters to apply their own candidate predicates.
BabelBundle installs its locale-aware implementation automatically when present.

## Facets: plain, large, or relation?

- **Plain** (`addFacet()`): the value is its own label (state, type, year, vendor, tag). With
  Elasticsearch this holds for thousands of values too: the facet's search box finds any value
  server-side, and selected values always show. Don't raise `limit`/`maxFacetValues` to make one findable.
- **Relation** (`addRelationFacet()`): the value is an entity with an identity of its own (author,
  sponsor, artist, organization). Documents store its ids, and a separate index holds names,
  display fields and the autocomplete. Choose it when names collide or vary, when the value needs
  more than a name to show, or when the entity lives apart from the documents. Elasticsearch only.

The decision guide and details are in [large and relation facets](docs/large-and-relation-facets.md).

## Facet value labels

The default templates display facet values unchanged. For app-specific labels,
override only `item_label` in `Facet/RefinementList.html.twig` (context: `property`,
`key`) and `term_label` in `CurrentRefinements.html.twig` (context:
`active_filter`, `value`). Extend the original template with `@!SurvosSearch/...`
and use `parent()` for fields that need no customization. These blocks change
only visible labels; SearchBundle retains the original filter values, counts,
checkboxes, removal buttons and range-filter rendering.

### Explicit query submission

The `instantsearch` Stimulus controller accepts `searchAsYouType` (Boolean,
default `true`). Set it to `false` to search on Enter or the visible Search
button. This uses the InstantSearch search box's native submit behavior;
filters, pagination, URL state and the reset control remain available.
Applications with crop previews or other expensive result enrichment should
consider explicit submission to avoid launching work for intermediate queries.

An explicit `#[AsSearch(name: ...)]` takes precedence over an automatic entity search
with the same name. RSun uses this to test its read-only bills snapshot through the
existing `app_bill` InstantSearch endpoint in dev/test, retaining Elasticsearch in prod.

## API Platform search envelopes (optional)

Install `api-platform/core:^5.0` in the application. SearchBundle registers its
state provider only when API Platform is available; other consumers do not need it.
The application owns resource discovery, routes and authentication.

```php
use ApiPlatform\Metadata\ApiResource;
use Survos\SearchBundle\ApiPlatform\SearchOperation;

#[ApiResource(operations: [
    new SearchOperation('/search/books', 'books', security: "is_granted('ROLE_USER')"),
])]
final class BookSearchResult {}
```

The fixed search name must also be in `survos_search.public_searches`. Despite that
configuration name, operation-level security can further restrict access. No backend
name, SQL expression, database path or arbitrary search name is accepted from clients.
This is a GET search envelope, not a Doctrine entity collection or a GraphQL provider.

Inputs: `q`, one-based `page` (default 1), `limit` (default 24, maximum 100), a declared
`sort` key, `filter[field]=value` or `filter[field][]=value`, and inclusive
`min[field]` / `max[field]`. Multiple values within a facet use OR; fields use AND.
The shared gateway enforces the 10,000-result pagination window and query/filter
validation. Invalid requests return 400 or API Platform's schema-validation 422.

The response contains `search`, `query`, `hits`, `total`, `page`, `limit`, `pages`,
`facets`, `facetStats` and `processingTimeMs`. Facets cover all matches and exclude
their own active filter. Empty facet maps serialize as empty arrays. OpenAPI lists
all inputs and the response DTO. API Platform is an HTTP layer over the existing
search adapters; it does not add another index or a second engine query.

Searches can implement `HighlightSearchInterface` to opt into safe literal-term
highlighting on specified result fields when native highlights are absent. Source
HTML is stripped, entities decoded, and text escaped before inserting `<mark>`.
This does not emulate engine stemming or fuzzy highlighting. An app with HTML in
ES source fields can set `highlight: false` to use this consistent fallback.

InstantSearch debounces typed queries by 300 ms (`debounceMs` controller value;
0 disables it). Initial URL searches, facets and pagination are not delayed.
Provide a `loading` target with `role="status"` for a visible pending indicator;
the hits container also receives `aria-busy`.

DuckDB FTS materializes only IDs and scores into a connection-local temporary table
once per search, reusing them for hits/count/facets and dropping the table in `finally`.
The published snapshot remains read-only. This avoids repeating BM25 work for every
facet; it does not introduce a persistent cache or change matching semantics.

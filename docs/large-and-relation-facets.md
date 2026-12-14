# Large facets and relation facets

## Choosing: plain facet, large facet, or relation?

Decide per facet, from what a value *is*:

| The value is… | Examples | Declare | Index |
|---|---|---|---|
| Its own label, few distinct values (under ~100) | state, chamber, type, year, PHP version | `addFacet()` | keyword |
| Its own label, many distinct values | vendor, tag, subject, city, publisher name | `addFacet()`. The search box finds any value server-side automatically (ES) | keyword (or `.keyword` of a text field), no extra mapping |
| An entity with an identity of its own | sponsor or legislator, author, artist, organization, person | `addRelationFacet()` | the document stores **ids** (keyword array); a separate index holds one doc per entity |

Make it a **relation** when any of these hold:
- Two entities can share a name ("John Smith"), or one entity appears under several names ("Tim Kaine" / "Timothy Kaine"). Filtering by name would merge or split them.
- The value needs more than its name to show: party, jurisdiction, dates, an image.
- The entity has its own page, its own search, or its own data that changes apart from the documents (a renamed author must not need a reindex of every book).

Otherwise use a plain facet, even with thousands of values. Do **not**:
- raise `limit` or `maxFacetValues` so a value becomes findable. The search box already asks the server;
- store `"name|id"` strings, or denormalized names as the facet value of something that has an id;
- build a relation index for values that are just strings (vendor slugs, tags).

Only the Elasticsearch adapter supports server-side value search and relation facets. Other
adapters' search boxes filter the values they returned.

A facet list carries only the top values for the current query: `maxFacetValues` (default 100)
from the engine, of which `limit` (default 10) show before "Show more". That is fine for
"Chamber" and wrong for "Sponsor" (tens of thousands of people) or "Vendor" (thousands of
Packagist vendors): a value outside the top N could not be found or kept on screen.

Three pieces fix that. They follow InstantSearch's refinementList (`searchable`,
`searchForFacetValues`, refined values first). The Elasticsearch adapter implements them.

## 1. The search box asks the server

When the engine holds more values than it returned, the facet's search box queries the server
instead of filtering the rendered list. Any value can be found, with its count under the current
query and filters (the facet's own filter excluded, as for the list itself).

- `FacetTermDistribution::isComplete()` says whether the rendered list is the whole facet. ES sets
  it from the terms agg's `sum_other_doc_count`. A complete facet (55 jurisdictions with
  `maxFacetValues: 100`) keeps the instant local filter, which needs no request.
- `limit` and "Show more" are display controls only. Raising `limit` to make a value findable is
  no longer needed.
- Endpoint: `POST /search/facet-values` (route `survos_search_facet_values`), signed by the server
  when it rendered the facet. The search name, its build options and its **fixed filters** are
  in the signed `ctx` parameter. The browser sends the text, the query string and the public filters,
  and cannot widen the scope by dropping a fixed filter. A tampered URL gets a 403.
- Adapters opt in with `Adapter\FacetValueSearchAdapterInterface`; `Searcher::searchFacetValues()`
  is the PHP entry point (PreSearchEvent listeners apply, so tenancy filters hold).

**How ES matches.** A `terms` aggregation on the facet's own keyword field with an `include` pattern,
`.*[vV][iI][rR][gG].*` for "virg". Lucene regular expressions in a terms include have no case-insensitive
flag, so each letter becomes a class. Buckets carry the stored value, original case and exactly
what the filter accepts back. **No mapping change or reindex is needed** for existing indexes.
Text fields facet on their `.keyword` sub-field as usual (`facetFields: {vendor: vendor.keyword}`).

Why not a lowercased (`normalizer`) sub-field? Its buckets are the normalized form ("virginia"),
which is neither the display value nor what the filter on the original field matches. Getting
the original back needs a second lookup, which is ambiguous for array fields. The pattern
approach scans the terms dictionary the same way a regex on a sub-field would. Not handled: accent folding
("jose" does not find "José"). If that matters, map a `normalizer: [lowercase, asciifolding]`
sub-field and facet on it, accepting folded display values.

Numeric, date and boolean facets do not support value search (a terms include applies only to
strings). They are short enough to list in full.

## 2. Selected values always show

A selected value is reported with its count even when it falls outside the top N for the current
query. In ES that is a second terms agg inside the facet's filter agg, `include: [selected values]`.
Selected values come first in the list (the server orders them first, and the Stimulus controller
keeps them first and exempt from the `limit` cut), with a count of 0 when nothing matches any more.

## 3. Relation facets

The searched documents store ids, and labels live in another index: bills and sponsors, books and
authors, packages and vendors.

```php
public function build(array $options = []): void
{
    $this->addFacet('jurisdiction', 'Jurisdiction')
        ->addRelationFacet('sponsorIds', 'Sponsor',
            relationIndex: 'sponsors',            // civicdata_sponsors: prefixed like the app's other indexes
            labelField: 'name',
            searchFields: ['name', 'name._2gram', 'name._3gram'],
            displayFields: ['party', 'jurisdiction'],
        );
    $this->setAdapterParameters([
        'facetFields' => ['jurisdiction' => 'jurisdiction', 'sponsorIds' => 'sponsorIds'],
        // ...
    ]);
}
```

| Argument | Default | Meaning |
|---|---|---|
| `relationIndex` | | Logical name of the related entity's index (the `index_prefix` is applied once; a full name works too) |
| `labelField` | `name` | Field shown as the value's label |
| `searchFields` | `[labelField]` | Fields the search box matches with a `bool_prefix` multi_match |
| `displayFields` | `[]` | Extra fields shown beside the label (`Tim Kaine · Democratic · United States`) |
| `relationIdField` | `id` | Field of the relation index holding the id the documents store (`_id` for the document id) |
| `candidates` | 100 | Relation matches counted per keystroke (see below) |
| `props`, `group` | | As for `addFacet()` |

What happens:

- **The list** is the top ids by document count under the current query, labelled with one `terms`
  query on the relation index (an id missing there shows as the raw id). Selected ids are always
  included, so the CurrentRefinements chip and the list show "Tim Kaine", not `ocd-person/4d53…`.
- **The search box** is an autocomplete. First the relation index returns up to `candidates`
  entities matching the text, by relevance. Then a terms agg on the id field
  (`include: [candidate ids]`) counts each one under the current query. Candidates with no
  document drop out, and the rest are ordered by count. Typing "kaine" on civicdata gives
  Tim Kaine (2,185) in about 100 ms over 1.58M bills.
- **Selecting** filters by id like any term facet (`?sponsorIds=ocd-person/…` in the URL).

`candidates` bounds recall: for a very short or common text ("a"), only the most relevant
`candidates` entities are counted. Typing more narrows it.

### Mappings the relation needs

Searched index: the id field as `keyword` (an array is fine), e.g. `sponsorIds: {type: keyword}`.

Relation index: one document per entity.

```php
'mappings' => [
    'id' => ['type' => 'keyword'],
    'name' => ['type' => 'search_as_you_type', 'max_shingle_size' => 3],
    'party' => ['type' => 'keyword'],
    'jurisdiction' => ['type' => 'keyword'],
],
```

A `search_as_you_type` field (with `searchFields: ['name', 'name._2gram', 'name._3gram']`) gives
prefix matching on every word, so "kai" finds "Tim Kaine". Plain `text` fields work too, matching
whole words plus a prefix on the last one. The relation index is the consumer's to build and keep
in sync. A separate `AbstractSearch` registered for it is one easy way (civicdata's
`SponsorElasticSearch`, built by `elastic:index:rebuild`).

## Templates

`RefinementList` exposes `distribution.label(value)` and `distribution.details(value)`. The
default `item_label` block renders both. CurrentRefinements labels relation values the same way.
Override `item_label`/`term_label` as before. Server-found values are rendered by the Stimulus
controller into a separate list (`ux-search-refinement-list__remote`) with the same markup and the
same `toggleFacetTerm` LiveComponent action.

Props: `searchable` (default true) turns the search box off entirely; `searchLimit` (default 20)
caps server matches.

## InstantSearch.js pages

The `/instant-search` endpoint answers InstantSearch's searchForFacetValues with the same
server-side search. Mark a facet container `data-searchable="true"` to give its refinementList a
search box (see [InstantSearch](instantsearch.md)). Values come back as `facetHits` with InstantSearch's
highlight markers. Relation facets are not labelled there yet: values are ids.

## Other adapters

Only Elasticsearch implements `FacetValueSearchAdapterInterface` so far. With other adapters the
search box keeps filtering the rendered list (`maxFacetValues` values), as before. Meilisearch has a
native facet search API and would be the next adapter to add.

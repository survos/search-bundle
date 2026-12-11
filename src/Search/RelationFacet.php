<?php

declare(strict_types=1);

namespace Survos\SearchBundle\Search;

/**
 * A facet whose values are ids of another entity, labelled from that entity's own index.
 *
 * The searched document stores only ids (a keyword array such as `sponsorIds` on a bill, `authorIds`
 * on a book). Labels, extra display fields and the autocomplete live in a second index, one
 * document per related entity. Counts always come from the searched index, so they follow the
 * current query and filters; the relation index only answers "which ids match this text" and
 * "what is this id called".
 *
 * Declared with {@see AbstractSearch::addRelationFacet()}.
 */
final readonly class RelationFacet
{
    /**
     * @param string       $index         logical name of the relation index (prefixed like every other index of this app), or its full name
     * @param string       $labelField    field holding the display label
     * @param list<string> $searchFields  fields matched by the facet's search box, as a bool_prefix multi_match
     *                                    (a search_as_you_type field and its `._2gram`/`._3gram` subfields, or text fields)
     * @param list<string> $displayFields extra fields returned with each value, e.g. party and jurisdiction
     * @param string       $idField       field of the relation index holding the id the searched documents store
     * @param int          $candidates    how many relation matches are counted per keystroke; values with no
     *                                    document under the current query are dropped, so this bounds recall
     */
    public function __construct(
        public string $index,
        public string $labelField = 'name',
        public array $searchFields = [],
        public array $displayFields = [],
        public string $idField = 'id',
        public int $candidates = 100,
    ) {
        if ($candidates < 1 || $candidates > 10000) {
            throw new \InvalidArgumentException('Relation facet candidates must be between 1 and 10000.');
        }
    }

    /** @return list<string> */
    public function getSearchFields(): array
    {
        return [] === $this->searchFields ? [$this->labelField] : $this->searchFields;
    }

    /** @return list<string> */
    public function getSourceFields(): array
    {
        return array_values(array_unique([$this->idField, $this->labelField, ...$this->displayFields]));
    }
}

# Advanced search proposal

Bard uses [Open Source Shakespeare’s advanced search](https://www.opensourceshakespeare.org/search/search-advanced.php) as a reference for a future shared component. This is a proposal only.

Reuse SearchBundle’s existing term and relation facets, ranges, ordering, page sizes and hit rendering. Keep dataset fields and labels in each consumer. In Bard, work, character, genre and date belong to the passage index.

Consider an opt-in query editor with up to six include/exclude phrase clauses, plus explicit partial, whole-word, regular-expression and phonetic matching. Advertise only capabilities supported by the selected adapter and index. Bound expensive requests, validate expressions before dispatch and test interaction with facet counts and URL state.

Offer switches for showing result text and highlighting matches. Preserve the existing search box and behavior for consumers that do not opt in.

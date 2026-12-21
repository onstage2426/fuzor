# Performance

What requests cost, what makes them expensive, and the settings that trade speed for exactness.

## Orders of magnitude

On a catalog of tens of thousands of products with HTML descriptions, default settings, one PHP
process:

| Request | Takes |
|---|---|
| Browse, sorted listing or category page with facets | a few ms or less |
| Search of two or three words, with or without a typo | tens of ms |
| Search with filters, sort and facets | tens of ms |
| `distinct` | tens of ms, growing with the matches |
| `update()` or `delete()` of a few hundred documents | tens to hundreds of ms |
| `insert()` or `rebuild()` of the whole catalog | under a minute, about 200 MB of memory |
| `snapshotTo()` | seconds |

The index file of that catalog (44k products) is about 360 MB, some 8 KB per document; short
documents, or `searchableAttributes` that leave long fields out, give much smaller files. On over a
million products, searches and filtered category pages with facets stay within tens of
milliseconds.

Your data and server decide what your requests cost: time the ones that matter to you. The
repository has a benchmark suite with a generated shop to compare versions or settings
(`composer bench -- --group=shop`, see `CONTRIBUTING.md`).

## What costs what

**Browsing** is the cheapest request. A sorted page walks the sort field's index and stops when the
page is full, so a deep page or a price range sorted by price takes about a millisecond. Facet counts
without a filter come from counts kept up to date on every write; with a filter, their cost follows
the number of matching documents, not the number of facet fields.

**A search** reads each word's best candidates, ranks the page, then counts the total and the facets
over every match. A word that matches a third of the catalog costs more than a rare one, and typos
and the as-you-type prefix add the documents of every word they expand to.

**Some requests grow with the matches, not the page.** Keep them off hot paths on large indexes, or
cache their results:

- `distinct`, which looks at every match to count the groups;
- facet counts of a filtered request with many matches (up to `facetCountDocs`);
- facet counts of a browse whose only filters are exclusions, which follow the number of excluded
  documents;
- `facetSearch()` with a filter and no query.

**Writes.** Insert in bulk: one `insert()` of many documents is far faster than many of one. An
`update()` that changes no searchable field rewrites only the stored document and its facet values,
and a `delete()` defers the costly part ([Indexing](indexing.md#deleting)).

## Returning less per hit

Every hit is read from the document store and decoded from JSON. An endpoint that needs only IDs
skips that with `attributesToRetrieve: []`:

```php
$ids = $index->search($query, new SearchOptions(attributesToRetrieve: []))->getIds();

// Only the fields the page shows; the response is smaller, the work the same
$index->search($query, new SearchOptions(attributesToRetrieve: ['title', 'price']));
```

Formatting uses the full document either way, so a field can be highlighted without being
returned (`attributesToHighlight: ['body'], attributesToRetrieve: ['title']`).

## Limits

`Config::$limits` decides how much of a large result a search reads
([Concepts](concepts.md#exact-results-and-limits) explains what each cap does to a result):

```php
use Fuzor\Config;
use Fuzor\Limits;

new Config(limits: Limits::fast());                        // the default
new Config(limits: Limits::exact());                       // rankings and facet counts over every match
new Config(limits: Limits::exact(totalHits: 10_000));      // and 10,000 reachable hits
new Config(limits: new Limits(candidatesPerWord: 1_000));  // fast, ranking from more candidates
```

- **`Limits::fast()`** keeps broad searches on large indexes fast and reports what its caps cut out.
  With the defaults, nearly every first page equals the full ranking.
- **`Limits::exact()`** reads every word and counts facets over every match, at a cost that grows
  with the matches: fine for tens of thousands of documents, slow for broad queries on millions.
- **`totalHits`** above 1,000 lets visitors page deeper; searches with many matches count up to it.

## Other settings

The settings below trade speed for something else; the [reference](reference.md#config) lists every
setting with its default.

- **`fuzzyPrefixLength`** (3): lower finds typos in the first characters too, and costs more.
- **`fuzzyMaxExpansions`** (50): how many indexed words a typo or a prefix expands to.
- **`proxWindowSize`** (0): caps how many documents get the proximity boost; `0` computes it for as
  many as the page needs.
- **`insertChunkSize`** (2,000): documents per step of a bulk write; memory follows it. Lower it
  under a tight `memory_limit`.
- **`bulkSynchronousOff`** (`true`): skip the sync to disk during bulk writes
  ([Durability](indexing.md#durability-during-bulk-loads)).
- **`cacheSizeKb`** and **`mmapSizeBytes`**: SQLite's cache per connection and the memory map
  shared between processes ([Operations](operations.md#memory-with-many-workers)).

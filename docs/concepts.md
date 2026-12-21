# Concepts

What goes into an index, how a search finds and orders documents, and when a result is exact.
The other pages build on these.

## Documents and fields

A document is a PHP array with a unique integer `id`. Its other fields are strings, numbers, bools,
or arrays of them. The schema gives each field one or more roles:

| Role | Declared with | Used by |
|---|---|---|
| Searchable | `searchableAttributes` (default: every field that is not filterable or sortable) | the query text |
| Filterable | `filterableAttributes` | `filter`, `facets`, `facetStatsOnly`, `distinct`, `facetSearch()` |
| Sortable | `sortableAttributes` | `sort` |
| Stored only | in no list, once `searchableAttributes` is set | returned with each hit |

A field can have several roles (a brand that is filtered and also matched by the search box). Using
a field in an option its role does not allow throws a `QueryException` naming the field, so a typo in
a filter never silently matches everything.

Numbers are numbers only as PHP `int` or `float`: ranges, `facetStats` and numeric sorting ignore a
numeric string such as `'129'`.

With the document store (the default), each document is stored as JSON and returned as the hit, so
a search page needs no second query to your database.

## Schema and config

- **`SchemaConfig`** decides what is written to the file: the field roles, `stripHtml`, the
  stemmer, stop words and the document store. It is stored when the file is created. Passing the
  same schema on later opens just opens the file, so one line can create and open it; a different
  schema throws a `QueryException` naming the difference. Change it with `Index::rebuild()`.
- **`Config`** decides how this connection searches: limits, typo and BM25 settings, field boosts,
  SQLite cache sizes. It is passed on every open and may differ between processes.
- **`SearchOptions`** holds the choices of one request: filters, facets, sorting, paging,
  formatting.

## Words

Text is split into words at spaces and punctuation and lowercased; letters, digits and combining
marks stay together, so `t-shirt` gives `t` and `shirt`. Accents are kept: `café` and `cafe` are
different words. Chinese, Japanese, Korean and Thai are split into overlapping character n-grams
([Language](language.md)).

A query is split the same way. Its last word is matched as a prefix while it is typed (`asYouType`),
and a word of five letters or more also matches indexed words within one typo, from nine letters
two. Synonyms add other words a query word matches. With a stemmer, both sides are reduced to stems
first.

## How a search ranks

Each rule only decides between documents the rules before it left tied:

1. **Words.** How many of the query's words a document contains, counted from the first word
   (`matchingStrategy`, default `Last`): documents with all words first, then those missing the last
   word, and so on. A document without the first word is not returned.
2. **Typos.** Fewer typos first.
3. **Sort.** The `sort` fields, when given.
4. **Relevance.** BM25: a word weighs more when it is rare in the index and frequent in the
   document, less in long documents. Words close together in the same field get a proximity boost,
   and `Config::$fieldBoosts` makes some fields weigh more.
5. **Document ID**, ascending, so the order is always the same.

An empty query is a **browse**: every document that passes the filters, newest first (highest ID)
or by `sort`. A category page is a browse with a filter.

`searchBoolean()` evaluates AND / OR / NOT instead and has no relevance score; it orders by `sort`,
then document ID.

## Filters and facet counts

A filter keeps the documents whose values match: a value, any of a list, a numeric range or an
exclusion, combined with AND across fields, or any AND / OR / NOT tree with `Filter`. Values match
exactly, case included.

Facet counts (`facetDistribution`) give the number of matching documents per value of a field. A
field that is filtered and counted in the same request is counted **without its own filter**, so a
sidebar keeps showing the other brands while one is selected. Every other field is counted over the
filtered result. See [Filtering and facets](filtering-and-facets.md).

## Exact results and limits

A common word can match most of a large catalog, and ranking every match on every keystroke would
be slow. Three caps in `Config::$limits` bound that work, and a result always says when one of them
cut something off:

| Cap (default) | Bounds | When it applies, the result has |
|---|---|---|
| `candidatesPerWord` (500) | The documents each query word is ranked from. The page is ranked exactly when the documents it can come from are few enough to rank in full; otherwise it comes from each word's best candidates | `exhaustive === false` |
| `facetCountDocs` (50,000) | The matching documents facet counts cover. Above it, the newest matches (highest IDs) are counted | the field in `approximateFacets` |
| `totalHits` (1,000) | How far a search reaches: `totalHits` stops here, and `offset` / `limit` are clamped to it | `totalHitsCapped === true` |

A last word whose prefix matches more than `Config::$fuzzyMaxExpansions` (50) words is also cut,
so `s` does not expand to every word starting with s; the result is then not exhaustive either.
Each cap that was hit also adds a line to `warnings`, meant for logs.

What stays exact:

- **Totals** are counted over every match, up to `totalHits`, whatever the candidates were, also
  with `distinct` and in `searchBoolean()`. Every page up to the total is full: pages past the
  ranked candidates hold the other matches, newest first or by `sort`. Only the total of a cut
  prefix is an estimate.
- **Facet counts** of `search()` cover every match up to `facetCountDocs`. Counts without a filter
  or query, or with only exclusions, are always exact. `searchBoolean()` counts its candidates.
- **A browse** is exact at any size; only its filtered facet counts can reach `facetCountDocs`.

`Limits::exact()` lifts the first two caps, at a cost that grows with the number of matches:
fine for tens of thousands of documents, slow for broad queries on millions
([Performance](performance.md#limits)).

## The index file

An index is one SQLite file in WAL mode, with `-wal` and `-shm` files next to it while it is open.
Any number of PHP processes search it while one writes, and a write is visible to the next search
in every process. `rebuild()`, `snapshotTo()` and `install()` write a new file and switch to it
atomically, so readers never see a half-written index; the path is then a symlink to the current
version. See [Operations](operations.md).

## Not supported

- Vector or semantic search, and geo filters or sorting.
- Search across several machines: an index is a file on one server, copied with `snapshotTo()` or
  `install()`.
- Accent folding in search: `cafe` does not find `café`.
- Highlighting of non-string fields, and multi-word synonyms.

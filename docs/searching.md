# Searching

`search()` ranks documents by relevance; `searchBoolean()` evaluates AND / OR / NOT queries. Both
take the query text and a `SearchOptions`, whose options all have defaults:

```php
use Fuzor\SearchOptions;

$result = $index->search('city car');
$result = $index->search('city car', new SearchOptions(limit: 20, offset: 40));
```

Filters, facets, sorting and highlighting are options of the same call, on their own pages:
[Filtering and facets](filtering-and-facets.md), [Sorting](sorting.md), [Formatting](formatting.md).

## The result

```php
$result->hits;        // the documents of this page, best first
$result->totalHits;   // matches over all pages, up to Limits::$totalHits (1,000)
$result->hitsCount;   // documents in this page; also count($result)

$result->getHit(0);   // first document, or [] when there is none
$result->getIds();    // [3, 1, 7]
foreach ($result as $hit) { … }
$result->toArray();   // everything as a plain array; toJSON() for JSON
```

Each hit is the stored document; without a document store it is an `['id' => 3]` stub, and
`attributesToRetrieve` trims its fields ([Performance](performance.md#returning-less-per-hit)).

`exhaustive`, `approximateFacets`, `totalHitsCapped` and `warnings` say when a limit made the
result approximate; [Concepts](concepts.md#exact-results-and-limits) explains each.

## Pagination

`offset` and `limit` (default 20) select the page. Pages reach up to `Limits::$totalHits` (1,000):
`offset` and `limit` are clamped to it, so a page past it is empty, and `totalHitsCapped` tells you
to show "1,000+ results". Raise `totalHits` to page deeper; broad queries then cost more.

```php
$page = $index->search('city car', new SearchOptions(limit: 20, offset: 20));  // page 2

$pages = (int) ceil($page->totalHits / 20);
$label = $page->totalHitsCapped ? "{$page->totalHits}+ results" : "{$page->totalHits} results";
```

## Browse (empty query)

An empty or whitespace-only query returns every document that passes the filters, newest first
(highest ID) or by `sort`. Every option works as with a query, and the total, page and order are
exact at any index size:

```php
use Fuzor\Sort;

$index->search('');                                                         // all, newest first
$index->search('', new SearchOptions(sort: [Sort::asc('price')]));
$index->search('', new SearchOptions(filter: ['category' => 'shoes'], facets: ['brand']));
```

`searchBoolean('')` is the same browse.

## Search as you type

With `asYouType` (the default) the last word is matched as a prefix: `fast se` also finds "sedan".
A prefix expands to at most `Config::$fuzzyMaxExpansions` (50) indexed words, shortest first. Turn
it off for queries that are submitted whole:

```php
$index->search('sedan', new SearchOptions(asYouType: false));
```

## Typo tolerance

A query word long enough also matches the indexed words within its typo budget, and documents that
match with fewer typos rank first, before `sort`:

| Word length | Typos allowed |
|---|---|
| up to 4 characters | 0 (exact, or prefix for the last word) |
| 5–8 characters | 1 |
| 9 or more | 2 |

A typo is one inserted, deleted or replaced character, or two neighbouring characters swapped
(`casaul` finds "casual"). The first three characters must be right (`Config::$fuzzyPrefixLength`).
A word that is in the index itself also matches its typos: "bluetoth" finds the documents with
"bluetoth" first, then those with "bluetooth".

`Config::$typoTolerance` changes the word sizes and turns typos off for numbers, for given words,
or entirely ([reference](reference.md#config)):

```php
use Fuzor\Config;
use Fuzor\TypoTolerance;

$index = new Index('/path/to/products.db', config: new Config(typoTolerance: new TypoTolerance(
    minWordSizeForOneTypo:  4,
    minWordSizeForTwoTypos: 8,
    disableOnNumbers:       true,      // "fz04218" no longer finds "fz04217"
    disableOnWords:         ['ikea'],  // brand names that must be spelled right
)));
```

**Compared with Meilisearch:** the same settings and defaults, and the same rule that fewer typos
rank first. Fuzor requires the first three characters to match instead of counting a typo on the
first character as two, counts a swap of neighbouring characters as one typo, and has no
`disableOnAttributes`.

## Phrases

Double quotes require the words together, in order, within one field:

```php
$index->search('"quick brown fox"');
$index->search('"quick brown" sedan');  // a phrase and a word
```

Phrase words count for relevance like other words but match exactly: no typos, no prefix, no
synonyms. A phrase is required: if one of its words is in no document, `search()` finds nothing.
Quotes pair from the left, and a quote left open makes a phrase of the rest of the query.

## Matching strategy

For a query of several words, `matchingStrategy` decides which documents are returned. They are
ranked in "words" buckets: a document matching more of the words comes first, before `sort` and
relevance.

```php
use Fuzor\MatchingStrategy;

$index->search('big fat cat');  // MatchingStrategy::Last, the default
$index->search('big fat cat', new SearchOptions(matchingStrategy: MatchingStrategy::All));
```

| Strategy | Returns | Ranked first |
|---|---|---|
| `Last` | Documents containing the first word | All words, then "big fat", then "big" |
| `All` | Only documents containing every word | (one bucket) |
| `Frequency` | Documents containing the rarest word | Words kept rarest first; the most common is dropped first |

Only leading words count: with `Last`, a document with "big" and "cat" but not "fat" is in the
"big" bucket. A word that is in no document still counts, so `big zzz cat` returns the "big" bucket
with `Last` and nothing with `All`. `searchBoolean()` ignores the strategy; `facetSearch()` with a
`q` requires every word.

**Compared with Meilisearch:** the same three strategies and the same default. Fuzor returns all
buckets, in order, and counts them all in `totalHits`.

## Excluding words and phrases

A `-` before a word or a quoted phrase leaves out the documents that contain it:

```php
$index->search('shirt -formal');         // shirts, except those mentioning "formal"
$index->search('dress -"long sleeve"');  // only the two words together exclude
$index->search('-sale');                 // every document without "sale"
```

- The `-` counts at the start of the query or after a space, so `t-shirt` is an ordinary word.
- Excluded words match exactly: no typos, prefix or synonyms. A word no document contains, or a
  stop word, excludes nothing.
- A query of only exclusions is a browse of every other document.
- Exclusions also apply to facet counts and to `facetSearch()`'s `q`. They are not highlighted.

## Synonyms

Synonyms are stored in the index and applied at query time, so changing them needs no reindex:

```php
// Every word of a group finds the others
$index->setSynonyms(equivalences: [['car', 'automobile', 'vehicle'], ['couch', 'sofa']]);

// One way: "phone" also finds "smartphone" and "mobile", not the reverse
$index->setSynonyms(oneWay: ['phone' => ['smartphone', 'mobile']]);

$index->getSynonyms();    // normalized source => targets
$index->clearSynonyms();
```

`setSynonyms()` replaces the whole configuration, so pass both arguments in one call to have both
kinds. Words are lowercased (and stemmed, with a stemmer) before they are stored. Only single words
work: `setSynonyms()` returns the entries it skipped (`['mobile phone']`). Synonyms do not apply
inside quoted phrases or to excluded words.

## Relevance settings

Within a words bucket and typo tier, documents without `sort` are ordered by BM25 with a proximity
boost. `Config` sets the weights ([reference](reference.md#config)):

```php
$index = new Index('/path/to/articles.db', config: new Config(
    fieldBoosts:    ['title' => 5.0],  // a title match weighs five times a match elsewhere
    proximityBoost: 1.0,               // 0 turns proximity off
));
```

`fieldBoosts` costs nothing while empty. Words in different fields count as 8 positions apart for
proximity.

## Boolean search

`searchBoolean()` returns the documents that satisfy a boolean expression, without relevance
scores: by document ID, or by `sort`.

```php
$index->searchBoolean('sedan or coupe');
$index->searchBoolean('(sedan or coupe) -electric');
$index->searchBoolean('sedan or coupe', new SearchOptions(sort: [Sort::asc('price')]));
```

| Syntax | Meaning |
|---|---|
| `a b`, `a & b` | both |
| `a or b`, `a \| b` | either |
| `-a`, `~a` | not `a` |
| `-(a b)`, `~(…)` | not the group |
| `"a b"`, `-"a b"` | the phrase, not the phrase |
| `(…)` | grouping |

NOT binds tightest, then AND, then OR. Spacing never changes the meaning (`a|b` is `a | b`), and
half-typed input is forgiven: a dangling operator (`shirt |`), an unclosed parenthesis or a lone
symbol is dropped instead of emptying the result.

- NOT removes from what it is combined with by AND, in either order: `shirt -jeans` equals
  `-jeans shirt`. A query of only negations matches nothing, and inside an OR a negation adds
  nothing (`shirt or -jeans` is `shirt`).
- A quoted phrase applies to the whole result, also to the other side of an OR. Inside quotes,
  operators are words: `"black or white"` is a phrase.
- All `SearchOptions` apply. Each word contributes its first `candidatesPerWord` documents, so
  facet counts come from those; `totalHits` is counted over every match.

# Getting started

A product search page in five steps: an index, documents, a search box with typo tolerance, brand
and category filters with counts, a price range, sorting, highlighting and pagination.

## Install

```bash
composer require onstage2426/fuzor
```

Fuzor needs PHP 8.5+ (64-bit) with `pdo_sqlite` and `mbstring`, and SQLite 3.46.0 or newer.

## 1. Create the index

An index is one SQLite file. Its schema says what each field is for:

```php
use Fuzor\Index;
use Fuzor\SchemaConfig;

$index = new Index(__DIR__ . '/var/products.db', schema: new SchemaConfig(
    searchableAttributes: ['title', 'description'],        // matched by the search box
    filterableAttributes: ['brand', 'category', 'price'],  // filters and facet counts
    sortableAttributes:   ['price'],                       // sort options
    stripHtml:            true,                            // descriptions are HTML
));
```

The first `new Index()` creates the file and later ones open it, so the same line works everywhere.
Fields in no list (here `url`) are only stored and come back with each hit. To change the schema
later, `rebuild()` the index ([Concepts](concepts.md#schema-and-config)).

## 2. Add documents

Every document is an array with a unique integer `id`:

```php
$index->insert([
    ['id' => 1, 'title' => 'Waterproof hiking boots', 'description' => '<p>Full-grain leather …</p>',
     'brand' => 'Northpeak', 'category' => 'Boots', 'price' => 129, 'url' => '/p/1'],
    ['id' => 2, 'title' => 'Trail running shoes', 'description' => '<p>Light and grippy …</p>',
     'brand' => 'Fellwalk', 'category' => 'Shoes', 'price' => 89, 'url' => '/p/2'],
]);
```

Pass a whole catalog at once, or a generator for one too large for memory
([Indexing](indexing.md#inserting)). Numbers must be PHP `int` or `float`, so cast what your database
returns as strings.

## 3. The search page

One `search()` call returns the page, the total and the facet counts. An empty query is a browse:
every product that passes the filters, which is a category page.

```php
use Fuzor\FacetRange;
use Fuzor\SearchOptions;
use Fuzor\Sort;

$perPage = 24;
$page    = max(1, (int) ($_GET['page'] ?? 1));

$filter = [];
if (!empty($_GET['brand'])) {
    $filter['brand'] = array_values((array) $_GET['brand']);  // several brands: any of them
}
if (!empty($_GET['category'])) {
    $filter['category'] = (string) $_GET['category'];
}
if (isset($_GET['min'], $_GET['max'])) {
    $filter['price'] = FacetRange::between((float) $_GET['min'], (float) $_GET['max']);
}

$sorts = ['price-asc' => [Sort::asc('price')], 'price-desc' => [Sort::desc('price')]];

$result = $index->search((string) ($_GET['q'] ?? ''), new SearchOptions(
    filter:                $filter,
    facets:                ['brand', 'category'],
    facetStatsOnly:        ['price'],                          // min and max for the price slider
    sort:                  $sorts[$_GET['sort'] ?? ''] ?? [],  // default: relevance
    limit:                 $perPage,
    offset:                ($page - 1) * $perPage,
    attributesToHighlight: ['title', 'description'],
    attributesToCrop:      ['description'],
    cropLength:            160,
    escapeFormatted:       true,                               // _formatted is safe HTML
));
```

Field names in filters and sorting come from your own code here, never from the request: an
undeclared field throws a `QueryException`.

**Results.** `_formatted` holds the title and an excerpt of the description with the matched words
in `<mark>`, safe to print. The other fields are the stored values, so escape them yourself:

```php
foreach ($result->hits as $hit) {
    printf(
        '<a href="%s">%s</a><p>%s</p><span>€ %.2f</span>',
        htmlspecialchars($hit['url']),
        $hit['_formatted']['title'],
        $hit['_formatted']['description'],
        $hit['price'],
    );
}
```

**Filters.** Each brand and category comes with its number of matching products. A selected field
is counted without its own filter, so the other brands stay visible while one is selected:

```php
foreach ($result->facetDistribution['brand'] ?? [] as $brand => $count) {
    // checkbox "$brand ($count)"
}
['min' => $lowest, 'max' => $highest] = $result->facetStats['price'] ?? ['min' => 0, 'max' => 0];
```

**Pagination.** `totalHits` is exact up to 1,000; past that `totalHitsCapped` is `true` and pages
stop there:

```php
$pages = (int) ceil($result->totalHits / $perPage);
$label = $result->totalHitsCapped ? "{$result->totalHits}+ results" : "{$result->totalHits} results";
```

## 4. Keep it in sync

Write each change when it happens in your application:

```php
$index->upsert([$product]);      // created or changed: pass every field
$index->delete($product['id']);  // removed
```

Changes are visible to the next search, also in other PHP processes. To reindex everything, for
example after changing the schema, `Index::rebuild()` builds a new file and swaps it in atomically
while searches go on ([Operations](operations.md#rebuilding)).

## Next

[Concepts](concepts.md) explains how ranking, filters and the limits fit together. The guides cover
[searching](searching.md) (typos, phrases, exclusions, synonyms, boolean queries),
[filtering and facets](filtering-and-facets.md), [sorting](sorting.md), [language](language.md)
(CJK, stemming, stop words) and [operations](operations.md).

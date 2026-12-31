<p align="center"><a href="https://github.com/onstage2426/fuzor" target="_blank"><picture><source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/onstage2426/fuzor/refs/heads/assets/kit/fuzor-lockup-dark.svg"><img src="https://raw.githubusercontent.com/onstage2426/fuzor/refs/heads/assets/kit/fuzor-lockup-light.svg" width="300" alt="Fuzor"></picture></a></p>

<p align="center">
<img alt="PHP 8.5+" src="https://img.shields.io/badge/PHP-8.5%2B-777BB4?logo=php&amp;logoColor=white">
<a href="https://packagist.org/packages/onstage2426/fuzor"><img alt="Packagist Version" src="https://img.shields.io/packagist/v/onstage2426/fuzor"></a>
<a href="https://packagist.org/packages/onstage2426/fuzor"><img alt="Downloads" src="https://img.shields.io/packagist/dt/onstage2426/fuzor"></a>
<a href="https://github.com/onstage2426/fuzor/actions/workflows/ci.yml"><img alt="CI" src="https://github.com/onstage2426/fuzor/actions/workflows/ci.yml/badge.svg"></a>
<img alt="PHPStan level max" src="https://img.shields.io/badge/PHPStan-level%20max-brightgreen">
<a href="LICENSE"><img alt="License: MIT" src="https://img.shields.io/badge/license-MIT-green"></a>
</p>

<p align="center"><b>Full-text search for PHP in a single SQLite file.</b><br>
Typo-tolerant ranking, filters, facets and sorting, with no search server to run.</p>

Fuzor indexes your documents into one SQLite file and searches them from PHP, with BM25 ranking,
typo tolerance, filters, facet counts and sorting. Its options use the names and behaviour of
Meilisearch (`filterableAttributes`, `matchingStrategy`, `typoTolerance`, `facetDistribution`,
`_formatted`, …), so the concepts carry over.

## Quick start

```bash
composer require onstage2426/fuzor
```

```php
use Fuzor\FacetRange;
use Fuzor\Index;
use Fuzor\SchemaConfig;
use Fuzor\SearchOptions;
use Fuzor\Sort;

$index = new Index('products.db', schema: new SchemaConfig(
    filterableAttributes: ['brand', 'price'],
    sortableAttributes: ['price'],
));

$index->insert([
    ['id' => 1, 'title' => 'Waterproof hiking boots',  'brand' => 'Northpeak', 'price' => 129],
    ['id' => 2, 'title' => 'Trail running shoes',      'brand' => 'Fellwalk',  'price' => 89],
    ['id' => 3, 'title' => 'Leather hiking boots',     'brand' => 'Northpeak', 'price' => 159],
    ['id' => 4, 'title' => 'Lightweight hiking boots', 'brand' => 'Fellwalk',  'price' => 99],
]);

$result = $index->search('boots', new SearchOptions(
    filter: ['price' => FacetRange::max(150)],
    facets: ['brand'],
    sort:   [Sort::asc('price')],
));

$result->hits;              // Lightweight hiking boots (99), Waterproof hiking boots (129)
$result->totalHits;         // 2
$result->facetDistribution; // ['brand' => ['Fellwalk' => 1, 'Northpeak' => 1]]

$index->search('waterprof boots'); // a typo still finds "Waterproof hiking boots"
```

[Getting started](https://onstage2426.github.io/fuzor/getting-started) builds a complete search page from here.

Using Laravel? [Fuzor for Laravel Scout](https://github.com/onstage2426/fuzor-scout) searches your Eloquent models.

## Why Fuzor

- **Nothing to run.** One file per index, searched by any number of PHP workers. No server, no
  daemon, no package dependencies: only PHP's SQLite and mbstring extensions.
- **Results you can trust.** Totals are exact up to `totalHits` (1,000 by default) and facet counts
  over up to 50,000 matches. Where a limit makes a result approximate, the result says so instead of
  showing a smaller number. Rankings are tested against a brute-force reference, on the oldest
  supported SQLite and the latest.
- **Fast where a shop spends its time.** On tens of thousands of products, category pages with
  facets and sorted listings take a few milliseconds, searches tens of milliseconds; on over a
  million products searches stay within tens of milliseconds.
- **Safe to operate.** Rebuilds, snapshots and installing an index built elsewhere switch to the new
  file atomically, so readers never see a half-written index.

It covers what a site search needs: typo tolerance, search as you type, phrases, `-word`
exclusions, synonyms and boolean queries; value, range and nested AND / OR / NOT filters with facet
counts; sorting and `distinct`; highlighting and excerpts; Chinese, Japanese, Korean and Thai
without setup, and your own stemmer.

## When to use something else

Fuzor runs inside your PHP process on one machine. Pick a search server instead when you need search
spread over several machines, vector or semantic search, or the lowest latency on catalogs of millions
of products with heavy traffic. Up to that point, a single file you can copy, snapshot and ship with
your application is usually the simpler choice.

## Requirements

- PHP 8.5+ (64-bit) with the `pdo_sqlite` and `mbstring` extensions
- SQLite 3.46.0+, the library PHP's `pdo_sqlite` is linked against. An older library or a 32-bit PHP
  is refused with a `FuzorException` when an index is opened.

## Documentation

The documentation is at [onstage2426.github.io/fuzor](https://onstage2426.github.io/fuzor/). Start with
[Getting started](https://onstage2426.github.io/fuzor/getting-started) and
[Concepts](https://onstage2426.github.io/fuzor/concepts); the
[API reference](https://onstage2426.github.io/fuzor/reference) lists every class and option.

The same pages ship with the package as Markdown, for the version you installed: see
[docs/](docs/README.md), or `vendor/onstage2426/fuzor/docs/` offline. For language models there is
[llms.txt](https://onstage2426.github.io/fuzor/llms.txt).

Upgrading from 1.x: the [changelog](CHANGELOG.md) lists every breaking change of 2.0. Indexes written by
1.x have to be rebuilt.

## Contributing

Bug reports and pull requests are welcome; see [CONTRIBUTING.md](CONTRIBUTING.md). Report security
issues as described in [SECURITY.md](SECURITY.md).

## License

MIT, see [LICENSE](LICENSE).

<?php

namespace Fuzor\Tests;

use Fuzor\Config;
use Fuzor\FacetExclude;
use Fuzor\FacetOrder;
use Fuzor\FacetRange;
use Fuzor\FacetSearchQuery;
use Fuzor\Filter;
use Fuzor\Index;
use Fuzor\Limits;
use Fuzor\MatchType;
use Fuzor\MatchingStrategy;
use Fuzor\QueryToken;
use Fuzor\SchemaConfig;
use Fuzor\SearchOptions;
use Fuzor\SearchResult;
use Fuzor\Tokenizer;
use Fuzor\TypoTolerance;
use Fuzor\Exceptions\FuzorException;
use Fuzor\Exceptions\IOException;
use Fuzor\Exceptions\QueryException;
use Fuzor\Tests\Support\EnglishStemmer;
use Fuzor\Tests\Support\PluralStemmer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class IndexTest extends TestCase
{
    private string $dbPath;

    protected function setUp(): void
    {
        $this->dbPath = sys_get_temp_dir() . '/fuzor_test_' . uniqid() . '.db';
    }

    protected function tearDown(): void
    {
        self::removeIndexFiles($this->dbPath);
    }

    /** Remove an index path and everything published or built next to it (versions, sidecars, temp files). */
    private static function removeIndexFiles(string $path): void
    {
        foreach ([$path, ...(glob($path . '[.-]*') ?: [])] as $f) {
            if (is_link($f) || file_exists($f)) {
                unlink($f);
            }
        }
    }

    // --- Factory ---

    public function testCreateReturnsIndexInstance(): void
    {
        $index = new Index($this->dbPath);
        $this->assertInstanceOf(Index::class, $index);
    }

    public function testOpenReturnsIndexInstance(): void
    {
        new Index($this->dbPath)->close();

        $index = new Index($this->dbPath);
        $this->assertInstanceOf(Index::class, $index);
    }

    public function testCloseReleasesConnection(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'sedan']]);
        $index->close();

        $reopened = new Index($this->dbPath);
        $this->assertContains(1, $reopened->search('sedan')->getIds());
    }

    public function testStatsPersistAfterReopen(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'sedan'],
            ['id' => 2, 'title' => 'coupe'],
        ]);
        $index->delete(1);
        $index->close();
        $index = new Index($this->dbPath);
        $info = $index->inspectQuery('coupe');
        $this->assertSame(1, $info->totalDocuments);
    }

    public function testConstructorThrowsIfDirectoryDoesNotExist(): void
    {
        $this->expectException(IOException::class);
        new Index('/nonexistent/fuzor_no_such.db');
    }

    public function testConstructorThrowsIfDirectoryDoesNotExistLong(): void
    {
        $this->expectException(IOException::class);
        new Index('/nonexistent/dir/index.db');
    }

    public function testConstructorWithUnknownStemmerThrowsBeforePathResolution(): void
    {
        // Stemmer guard must fire before resolvePath(); using a non-existent directory
        // proves it: without the early throw the code would reach resolvePath() and produce
        // an IOException instead of QueryException.
        $this->expectException(QueryException::class);
        // @phpstan-ignore argument.type (the point of the test)
        new Index('/nonexistent/dir/index.db', schema: new SchemaConfig(stemmer: 'Fuzor\\Tests\\NoSuchStemmer'));
    }

    public function testSchemaOnExistingIndexThrowsQueryException(): void
    {
        new Index($this->dbPath)->close();

        $this->expectException(QueryException::class);
        new Index($this->dbPath, schema: new SchemaConfig(stemmer: EnglishStemmer::class));
    }

    public function testSchemaWithForceDoesNotThrow(): void
    {
        new Index($this->dbPath)->close();

        // force: true means "recreate", so schema is applied to the new index — no throw.
        $index = new Index($this->dbPath, force: true, schema: new SchemaConfig(stemmer: EnglishStemmer::class));
        $this->assertSame(EnglishStemmer::class, $index->stemmer);
    }

    public function testCreateWithForceOverwritesExistingFile(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'sedan']]);
        $index->close();

        $fresh = new Index($this->dbPath, force: true);
        $this->assertSame([], $fresh->search('sedan')->getIds());
    }

    public function testCreateWithForceRefusesToOverwriteNonSqliteFile(): void
    {
        file_put_contents($this->dbPath, 'this is not a sqlite file');

        $this->expectException(IOException::class);
        $this->expectExceptionMessageMatches('/Refusing to overwrite non-Fuzor file/');
        new Index($this->dbPath, force: true);

        $this->assertStringEqualsFile($this->dbPath, 'this is not a sqlite file');
    }

    public function testCreateErrorMessageContainsDirectory(): void
    {
        $this->expectException(IOException::class);
        // Require BOTH the fixed prefix AND the path so that mutants which reverse the
        // concatenation order (path . "Directory does not exist: ") or drop the prefix
        // (leaving just the path) are caught.
        $this->expectExceptionMessageMatches('#^Directory does not exist: .*?/nonexistent/dir#');
        new Index('/nonexistent/dir/index.db');
    }

    // --- exists ---

    public function testExistsTrueForValidIndex(): void
    {
        new Index($this->dbPath)->close();
        $this->assertTrue(Index::exists($this->dbPath));
    }

    public function testExistsFalseWhenFileAbsent(): void
    {
        $this->assertFalse(Index::exists($this->dbPath));
    }

    public function testExistsFalseForNonSqliteFile(): void
    {
        file_put_contents($this->dbPath, 'not a sqlite file');
        $this->assertFalse(Index::exists($this->dbPath));
    }

    public function testExistsFalseForSqliteWithoutFuzorSchema(): void
    {
        $pdo = new \PDO('sqlite:' . $this->dbPath);
        $pdo->exec('CREATE TABLE unrelated (id INTEGER PRIMARY KEY)');
        unset($pdo);
        $this->assertFalse(Index::exists($this->dbPath));
    }

    public function testExistsFalseForNonexistentDirectory(): void
    {
        $this->assertFalse(Index::exists('/nonexistent/dir/index.db'));
    }

    public function testExistsDoesNotCreateFileForMissingPath(): void
    {
        // Without the early return false on !file_exists(), PDO would create an empty SQLite
        // file at the path. Assert no file is left behind as a side effect.
        Index::exists($this->dbPath);
        $this->assertFileDoesNotExist($this->dbPath);
    }

    // --- insert / search ---

    public function testInsertWithoutIdThrows(): void
    {
        $index = new Index($this->dbPath);
        $this->expectException(QueryException::class);
        $index->insert([['title' => 'no id here']]);
    }

    public function testInsertDuplicateIdThrows(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'sedan']]);

        $this->expectException(QueryException::class);
        $index->insert([['id' => 1, 'title' => 'duplicate']]);
    }

    public function testInsertManyWithMissingIdThrows(): void
    {
        $index = new Index($this->dbPath);
        $this->expectException(QueryException::class);
        $index->insert([
            ['id' => 1, 'title' => 'sedan'],
            ['title' => 'no id'],
        ]);
    }

    public function testInsertManyWithDuplicateInputIdsThrows(): void
    {
        $index = new Index($this->dbPath);
        $this->expectException(QueryException::class);
        $index->insert([
            ['id' => 1, 'title' => 'sedan'],
            ['id' => 1, 'title' => 'duplicate in same batch'],
        ]);
    }

    public function testInsertManyWithExistingIdThrows(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'sedan']]);

        $this->expectException(QueryException::class);
        // Require the full structure: prefix, then the conflicting ID, then the suffix.
        // This kills concat-order mutations (ID moved to front/end) and partial-removal
        // mutations (missing ID or missing "Use update()" suffix).
        $this->expectExceptionMessageMatches('#^Document 1 already exists\. Use update\(\)#');
        $index->insert([['id' => 1, 'title' => 'already exists']]);
    }

    public function testUpdateWithoutIdThrows(): void
    {
        $index = new Index($this->dbPath);
        $this->expectException(QueryException::class);
        $index->update([['title' => 'no id here']]);
    }

    public function testInsertAndSearchReturnsMatchingId(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'fast sedan', 'body' => 'comfortable city car']]);

        $result = $index->search('sedan');
        $this->assertContains(1, $result->getIds());
    }

    public function testStoredOnlyFieldIsNotIndexed(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(searchableAttributes: ['title']));
        $index->insert([[
            'id'        => 1,
            'title'     => 'sedan',
            'permalink' => '/cars/sedan',
            'unique'    => 'shouldnotbeindexed',
        ]]);

        $this->assertSame([1], $index->search('sedan')->getIds());
        $this->assertSame([], $index->search('shouldnotbeindexed')->getIds());
        $this->assertSame([], $index->search('permalink')->getIds());
    }

    public function testStoredOnlyFieldIsPreservedInDocumentStore(): void
    {
        $doc   = ['id' => 1, 'title' => 'sedan', 'permalink' => '/cars/sedan', 'published' => '2026-05-14'];
        $index = new Index($this->dbPath, schema: new SchemaConfig(store: true, searchableAttributes: ['title']));
        $index->insert([$doc]);

        $this->assertSame($doc, $index->search('sedan')->getHit(0));
    }

    public function testSearchReturnsEmptyForNoMatch(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'sedan car']]);

        $result = $index->search('helicopter');
        $this->assertSame([], $result->getIds());
        $this->assertSame(0, $result->totalHits);
    }

    public function testSearchHitsCountsAllMatchingDocs(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'sedan'],
            ['id' => 2, 'title' => 'sedan'],
            ['id' => 3, 'title' => 'coupe'],
        ]);

        $result = $index->search('sedan');
        $this->assertSame(2, $result->totalHits);
    }

    public function testInsertSharedTermAcrossCallsPreservesTermAfterDelete(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'sedan']]); // cache miss: INSERT path, termIdCache seeded
        $index->insert([['id' => 2, 'title' => 'sedan']]); // cache hit: UPDATE path in upsertWordlist()
        $index->delete(1);

        // If the cache-hit UPDATE was a no-op, wordlist num_hits for 'sedan' would still be 1
        // after the second insert. Deleting doc 1 (1 hit) would zero it and prune the term.
        $this->assertContains(2, $index->search('sedan')->getIds());
    }

    public function testSearchRespectsNumOfResults(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'sedan'],
            ['id' => 2, 'title' => 'sedan'],
            ['id' => 3, 'title' => 'sedan'],
        ]);

        $result = $index->search('sedan', new SearchOptions(limit: 2));
        $this->assertCount(2, $result->getIds());
        $this->assertSame(3, $result->totalHits); // total untruncated
    }

    public function testSearchDefaultNumOfResultsIsTwenty(): void
    {
        // Insert 21 docs so the parameterless call must cap at exactly 20 — not 19 or 21.
        $index = new Index($this->dbPath);
        $index->insert(array_map(fn(int $i): array => ['id' => $i, 'title' => 'sedan'], range(1, 21)));

        $result = $index->search('sedan');
        $this->assertCount(20, $result->getIds());
        $this->assertSame(21, $result->totalHits);

        $resultBool = $index->searchBoolean('sedan');
        $this->assertCount(20, $resultBool->getIds());
        $this->assertSame(21, $resultBool->totalHits);

        $this->assertCount(20, $index->search('')->getIds());
    }

    public function testSearchIsCaseInsensitive(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'SEDAN']]);

        $this->assertContains(1, $index->search('sedan')->getIds());
        $this->assertContains(1, $index->search('SEDAN')->getIds());
    }

    public function testSearchLowercasesMultibyteQueryViaSearch(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'über']]);

        // MBString mutation in getWordlistByKeyword replaces mb_strtolower with strtolower.
        // 'Ü' (U+00DC) is two UTF-8 bytes; strtolower leaves it unchanged, so 'ÜBER' stays
        // uppercase and doesn't match the lowercase-stored term 'über'.
        // searchBoolean already lowercases in lexExpression, so this test must use search().
        $this->assertContains(1, $index->search('ÜBER', new SearchOptions(asYouType: false))->getIds());
    }

    public function testShortWordsSkipFuzzyGate(): void
    {
        // 'helo' is 4 codepoints — below the default minWordSizeForOneTypo of 5.
        // It must not trigger the Levenshtein fallback and must return no results.
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'hello']]);

        $this->assertEmpty($index->search('helo', new SearchOptions(asYouType: false))->getIds());
    }

    public function testLongWordTypoFuzzyFires(): void
    {
        // 'hellow' is 6 codepoints — above the default minWordSizeForOneTypo of 5.
        // The Levenshtein fallback should fire and match 'hello'.
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'hello']]);

        $this->assertContains(1, $index->search('hellow', new SearchOptions(asYouType: false))->getIds());
    }

    public function testSearchOrdersByRelevance(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'sedan'],
            ['id' => 2, 'title' => 'sedan sedan sedan'],
        ]);

        $result = $index->search('sedan');
        $this->assertSame(2, $result->getIds()[0]);
    }

    public function testSearchResultsOrderedByBm25NotFetchOrder(): void
    {
        $index = new Index($this->dbPath);
        // Doc 1: tf=1, dl=1 — very short, high BM25 score per term.
        // Doc 2: tf=3, dl=100 — long doc; DB fetches it first (higher hit_count), but BM25 penalises length.
        $index->insert([
            ['id' => 1, 'title' => 'sedan'],
            ['id' => 2, 'title' => 'sedan sedan sedan ' . str_repeat('filler ', 97)],
        ]);
        $result = $index->search('sedan');
        // Short doc must rank first; without arsort the raw DB order (doc 2) would win.
        $this->assertSame(1, $result->getIds()[0]);
    }

    public function testMultiKeywordSearchAccumulatesScoresAcrossTerms(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'car sedan'],           // both terms, dl=2
            ['id' => 2, 'title' => str_repeat('sedan ', 10)],  // sedan only, tf=10, dl=10
        ]);
        // Doc 1 earns score for both 'car' (rare term, high IDF) and 'sedan'.
        // Doc 2 earns only a sedan score (high TF but heavily length-penalised).
        // Without accumulation the coalesce bug resets doc1 to sedan-only, so doc2 wins.
        $result = $index->search('car sedan', new SearchOptions(asYouType: false));
        $this->assertSame(1, $result->getIds()[0]);
    }

    public function testMatchCountTierRanksFullMatchAbovePartialMatch(): void
    {
        // Corpus: 40 filler docs containing 'common', driving IDF(common) very low (~0.035).
        // Doc 1 matches only 'rare' with high TF → raw BM25 ≈ 4.5.
        // Doc 2 matches both 'rare' and 'common' with TF=1 → raw BM25 ≈ 3.1.
        // Without the match-count tier, doc 1 wins on raw BM25. With the tier,
        // doc 2 (matchCount=2) must rank above doc 1 (matchCount=1).
        $index = new Index($this->dbPath);
        $fillers = array_map(
            fn(int $i): array => ['id' => $i, 'title' => "common filler{$i}"],
            range(10, 49),
        );
        $index->insert($fillers);
        $index->insert([
            ['id' => 1, 'title' => str_repeat('rare ', 20)], // high TF for 'rare', no 'common'
            ['id' => 2, 'title' => 'rare common'],            // both terms, low TF
        ]);

        $result = $index->search('rare common', new SearchOptions(asYouType: false));

        $this->assertSame(2, $result->getIds()[0], 'Doc matching both query terms must rank first');
    }

    public function testSearchReturnsEmptyIdsWhenNumOfResultsIsZero(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'sedan']]);
        $result = $index->search('sedan', new SearchOptions(limit: 0));
        $this->assertSame([], $result->getIds());
        $this->assertSame(1, $result->totalHits);
    }

    // --- as-you-type prefix ---

    public function testAsYouTypePrefixMatchesPartialWord(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'Mercedes Benz']]);

        $result = $index->search('merc');
        $this->assertContains(1, $result->getIds());
    }

    public function testAsYouTypeDisabledNoPartialMatch(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'Mercedes Benz']]);

        $result = $index->search('merc', new SearchOptions(asYouType: false));
        $this->assertNotContains(1, $result->getIds());
    }

    public function testPrefixSearchExpandsAllMatchingTerms(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'sedan'],
            ['id' => 2, 'title' => 'suv'],
        ]);
        // Mutant 190 returns only the first wordlist row, so one doc would be missing.
        $result = $index->search('s');
        $this->assertContains(1, $result->getIds());
        $this->assertContains(2, $result->getIds());
    }

    public function testPrefixRankingHoldsWhenExpansionsCountMoreDocumentsThanTheIndex(): void
    {
        // "car" expands to cara (2 docs), carb and carc (1 each): summed df 4 > 2 documents.
        // An uncapped df makes the IDF negative and ranks the document with more matches last.
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'cara carb carc zzz'],
            ['id' => 2, 'title' => 'cara zzz zzz zzz'],
        ]);

        $this->assertSame([1, 2], $index->search('car')->getIds());
    }

    // --- candidatesPerWord ---

    public function testMaxDocsLimitsResultsPerKeyword(): void
    {
        // Above 4 × candidatesPerWord a word is not read whole (EXACT_RANKED_DOCS_PER_MAX_DOCS).
        $index = new Index($this->dbPath, config: new \Fuzor\Config(limits: new \Fuzor\Limits(candidatesPerWord: 2)));
        $index->insert(array_map(fn(int $id): array => ['id' => $id, 'title' => 'sedan'], range(1, 9)));

        // The page holds the 2 ranked candidates, then the rest of the result set.
        $result = $index->search('sedan');
        $this->assertCount(9, $result->getIds());
        $this->assertSame(9, $result->totalHits);
        $this->assertFalse($result->exhaustive);
    }

    // --- top-k / heap ---

    public function testSearchTopKFromHeapIsOrdered(): void
    {
        $index = new Index($this->dbPath);
        // Five docs; TF increases with ID so BM25 score increases monotonically with ID.
        $index->insert([
            ['id' => 1, 'title' => 'sedan'],
            ['id' => 2, 'title' => 'sedan sedan'],
            ['id' => 3, 'title' => 'sedan sedan sedan'],
            ['id' => 4, 'title' => 'sedan sedan sedan sedan'],
            ['id' => 5, 'title' => 'sedan sedan sedan sedan sedan'],
        ]);

        // Request only 3 results (total=5 > 3 triggers the heap path).
        $result = $index->search('sedan', new SearchOptions(limit: 3));

        $this->assertCount(3, $result->getIds());
        // Doc 5 has the highest TF so it must be ranked first.
        $this->assertSame(5, $result->getIds()[0]);
        // IDs must be in descending relevance order (5 > 4 > 3 by TF).
        $this->assertSame([5, 4, 3], $result->getIds());
    }

    public function testSearchTopKSelectsByBm25NotByHitCount(): void
    {
        $index = new Index($this->dbPath);
        // Docs 1 and 2: high term frequency, long documents → low BM25 (length penalty).
        // DB returns these first (by doc_id). Docs 3 and 4: single occurrence, very
        // short → higher BM25 despite lower hit_count.
        $index->insert([
            ['id' => 1, 'title' => str_repeat('sedan ', 5) . str_repeat('filler ', 195)],
            ['id' => 2, 'title' => str_repeat('sedan ', 3) . str_repeat('filler ', 147)],
            ['id' => 3, 'title' => 'sedan'],
            ['id' => 4, 'title' => 'sedan'],
        ]);
        // Heap path fires because total (4) > numOfResults (2).
        // Correct: short docs win on BM25 → ids [3, 4].
        // Mutant 34 (> → <=): short docs are never swapped in → ids [1, 2] instead.
        $result = $index->search('sedan', new SearchOptions(limit: 2));
        $this->assertContains(3, $result->getIds());
        $this->assertContains(4, $result->getIds());
        $this->assertNotContains(1, $result->getIds());
        $this->assertNotContains(2, $result->getIds());
    }

    public function testSearchHeapMinIsSetWhenHeapBecomesFull(): void
    {
        $index = new Index($this->dbPath);
        // avgdl = (3+1+2)/3 = 2, k1=1.2, b=0.75. BM25 scores ∝ tf/(1.3 + 0.9/avgdl*dl):
        //   doc1 tf=3 dl=3: 3/2.65 ≈ 1.13 (highest); doc2 tf=1 dl=1: 1/1.75 ≈ 0.57 (lowest);
        //   doc3 tf=2 dl=2: 2/2.2  ≈ 0.91 (middle).
        // Fetch order by doc_id: doc1(high), doc2(low), doc3(mid).
        // Fill heap (numOfResults=2): doc1→heapSize=1, doc2→heapSize=2=full.
        // Original: heapMin = heap.top() = doc2's low score → doc3(mid) > low → replaces doc2.
        // Mutation Identical (L352): heapMin set at heapSize≠2 (step 1, recording doc1's high
        //   score) → doc3(mid) > high? No → doc3 not inserted → result = [doc1, doc2] (wrong).
        $index->insert([
            ['id' => 1, 'title' => 'sedan sedan sedan'],  // tf=3, highest BM25
            ['id' => 2, 'title' => 'sedan'],              // tf=1, lowest BM25
            ['id' => 3, 'title' => 'sedan sedan'],        // tf=2, middle BM25
        ]);

        $result = $index->search('sedan', new SearchOptions(limit: 2));

        $this->assertCount(2, $result->getIds());
        $this->assertContains(1, $result->getIds());     // always in top-2
        $this->assertContains(3, $result->getIds());     // middle replaces weakest (correct heapMin)
        $this->assertNotContains(2, $result->getIds()); // weakest is evicted
    }

    public function testSearchTopKWithNumOfResultsOneReturnsStrictlyBestDoc(): void
    {
        $index = new Index($this->dbPath);
        // Doc 1 has 3 hits (highest BM25), doc 2 has 1 hit (lowest), doc 3 has 2 hits (middle).
        // Fetch order from doclist: doc_id ascending → 1, 2, 3.
        // With numOfResults=1:
        //   Normal: insert doc1, heapSize=1===1 → heapMin=score(doc1)≈high.
        //     doc2: high > high? No. doc3: high > high? No. Result: [doc1]. ✓
        //   Mutation (===→!==): insert doc1, heapSize=1!==1? false → heapMin stays -INF.
        //     Else branch for doc2: score(doc2)>-INF? Yes → replace doc1 with doc2. heapMin=score(doc2).
        //     doc3: score(doc3)>score(doc2)? Yes → replace. heapMin=score(doc3).
        //     Result: [doc3], not [doc1]. ✗
        $index->insert([
            ['id' => 1, 'title' => 'sedan sedan sedan'],
            ['id' => 2, 'title' => 'sedan'],
            ['id' => 3, 'title' => 'sedan sedan'],
        ]);
        $result = $index->search('sedan', new SearchOptions(limit: 1));
        $this->assertCount(1, $result->getIds());
        $this->assertSame(1, $result->getIds()[0]); // doc1 has the highest BM25 score
    }

    public function testSearchOffsetSkipsTopResults(): void
    {
        $index = new Index($this->dbPath);
        // tf proportional to id: doc5 scores highest, doc1 lowest.
        $index->insert([
            ['id' => 1, 'title' => 'sedan'],
            ['id' => 2, 'title' => 'sedan sedan'],
            ['id' => 3, 'title' => 'sedan sedan sedan'],
            ['id' => 4, 'title' => 'sedan sedan sedan sedan'],
            ['id' => 5, 'title' => 'sedan sedan sedan sedan sedan'],
        ]);

        $page1 = $index->search('sedan', new SearchOptions(limit: 2, offset: 0));
        $page2 = $index->search('sedan', new SearchOptions(limit: 2, offset: 2));
        $page3 = $index->search('sedan', new SearchOptions(limit: 2, offset: 4));

        $this->assertCount(2, $page1->getIds());
        $this->assertCount(2, $page2->getIds());
        $this->assertCount(1, $page3->getIds());

        // hits is always the full total regardless of offset.
        $this->assertSame(5, $page1->totalHits);
        $this->assertSame(5, $page2->totalHits);
        $this->assertSame(5, $page3->totalHits);

        // Pages are non-overlapping and together cover all 5 docs.
        $allIds = array_merge($page1->getIds(), $page2->getIds(), $page3->getIds());
        $this->assertEqualsCanonicalizing([1, 2, 3, 4, 5], array_unique($allIds));

        // Page 1 must start with the best-scoring doc.
        $this->assertSame(5, $page1->getIds()[0]);
        // Pages must not overlap.
        $this->assertEmpty(array_intersect($page1->getIds(), $page2->getIds()));
        $this->assertEmpty(array_intersect($page2->getIds(), $page3->getIds()));
    }

    public function testSearchOffsetBeyondTotalReturnsEmptyIds(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'sedan']]);

        $result = $index->search('sedan', new SearchOptions(limit: 10, offset: 5));

        $this->assertSame([], $result->getIds());
        $this->assertSame(1, $result->totalHits);
    }

    public function testSearchBooleanOffsetSkipsTopResults(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'sedan'],
            ['id' => 2, 'title' => 'sedan'],
            ['id' => 3, 'title' => 'sedan'],
        ]);

        $page1 = $index->searchBoolean('sedan', new SearchOptions(limit: 2, offset: 0));
        $page2 = $index->searchBoolean('sedan', new SearchOptions(limit: 2, offset: 2));

        $this->assertCount(2, $page1->getIds());
        $this->assertCount(1, $page2->getIds());
        $this->assertSame(3, $page1->totalHits);
        $this->assertSame(3, $page2->totalHits);
        $this->assertEmpty(array_intersect($page1->getIds(), $page2->getIds()));
    }

    // --- insertMany ---

    public function testInsertManyIndexesAllDocuments(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'sedan car'],
            ['id' => 2, 'title' => 'suv truck'],
        ]);

        $this->assertContains(1, $index->search('sedan')->getIds());
        $this->assertContains(2, $index->search('suv')->getIds());
    }

    public function testInsertManyWithEmptyArrayIsNoop(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([]);

        $this->assertSame(0, $index->search('anything')->totalHits);
    }

    // --- update ---

    public function testUpdateReplacesOldContent(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'sedan car']]);
        $index->update([['id' => 1, 'title' => 'suv truck']]);

        $this->assertEmpty($index->search('sedan')->getIds());
        $this->assertContains(1, $index->search('suv')->getIds());
    }

    public function testUpdatePreservesTotalDocumentCount(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'sedan'],
            ['id' => 2, 'title' => 'coupe'],
        ]);
        $index->update([['id' => 1, 'title' => 'suv']]);

        $this->assertSame(2, $index->search('suv')->totalHits + $index->search('coupe')->totalHits);
    }

    public function testUpdateExistingDocDoesNotIncrementTotalDocuments(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'sedan'],
            ['id' => 2, 'title' => 'coupe'],
        ]);
        $index->update([['id' => 1, 'title' => 'suv']]);

        // A mutation that swaps the strict branch would call adjustStats(+1, newLength)
        // instead of adjustStats(0, delta), growing total_documents from 2 to 3.
        $info = $index->inspectQuery('suv');
        $this->assertSame(2, $info->totalDocuments);
    }

    public function testUpdateThrowsIfDocumentDoesNotExist(): void
    {
        $index = new Index($this->dbPath);
        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/does not exist/');
        $index->update([['id' => 999, 'title' => 'sedan']]);
    }

    public function testUpdateChangesAvgDocLength(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'alpha beta gamma delta']]);
        $index->update([['id' => 1, 'title' => 'zeta']]);
        $info = $index->inspectQuery('zeta');
        $this->assertEqualsWithDelta(1.0, $info->avgDocLength, 0.01);
    }

    // --- update: unchanged searchable fields ---

    /**
     * Catalog with a searchable title and body, a filterable + sortable price and a filterable color.
     *
     * @param list<string>|null $searchable
     */
    private function catalogIndex(bool $store = true, ?array $searchable = ['title', 'body']): Index
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            store: $store,
            filterableAttributes: ['price', 'color'],
            sortableAttributes: ['price'],
            searchableAttributes: $searchable,
        ));
        $index->insert([
            ['id' => 1, 'title' => 'red sedan', 'body' => 'fast city car', 'price' => 100, 'color' => 'red'],
            ['id' => 2, 'title' => 'blue coupe', 'body' => 'sporty car', 'price' => 200, 'color' => 'blue'],
            ['id' => 3, 'title' => 'green truck', 'body' => 'heavy load', 'price' => 300, 'color' => 'green'],
        ]);
        return $index;
    }

    /**
     * Count every row written to the term-index tables from now on, through triggers in the file.
     * Rewriting identical rows leaves identical content, so the content alone cannot show a skip.
     */
    private function countPostingWrites(): void
    {
        $pdo = new \PDO('sqlite:' . $this->dbPath);
        $pdo->exec('CREATE TABLE write_log (tbl TEXT NOT NULL)');
        foreach (['wordlist', 'doclist', 'positions'] as $table) {
            foreach (['INSERT', 'UPDATE', 'DELETE'] as $op) {
                $pdo->exec(
                    "CREATE TRIGGER log_{$table}_{$op} AFTER {$op} ON {$table}"
                    . " BEGIN INSERT INTO write_log VALUES ('{$table}'); END"
                );
            }
        }
    }

    private function postingWrites(): int
    {
        return $this->scalarQuery('SELECT COUNT(*) FROM write_log');
    }

    /** @return array<string, array{0: string}> */
    public static function replaceProvider(): array
    {
        return ['update' => ['update'], 'upsert' => ['upsert']];
    }

    /** @param list<array<string, mixed>> $docs */
    private static function replace(Index $index, string $method, array $docs): void
    {
        $method === 'update' ? $index->update($docs) : $index->upsert($docs);
    }

    #[DataProvider('replaceProvider')]
    public function testPriceOnlyChangeLeavesTheTermIndexAlone(string $method): void
    {
        $index = $this->catalogIndex();
        $this->countPostingWrites();

        self::replace($index, $method, [
            ['id' => 1, 'title' => 'red sedan', 'body' => 'fast city car', 'price' => 150, 'color' => 'blue'],
            ['id' => 2, 'title' => 'blue coupe', 'body' => 'sporty car', 'price' => 250, 'color' => 'blue'],
        ]);

        $this->assertSame(0, $this->postingWrites());
        $this->assertSame(150, $index->get(1)['price'] ?? null);
        $this->assertSame([1], $index->search('sedan')->getIds());
        $this->assertSame([1, 2], $index->search('', new SearchOptions(
            filter: ['color' => 'blue'],
            sort: ['price:asc'],
        ))->getIds());
        $this->assertSame([], $index->search('', new SearchOptions(filter: ['price' => '100']))->getIds());
        $result = $index->search('', new SearchOptions(facets: ['color']));
        $this->assertSame(['blue' => 2, 'green' => 1], $result->facetDistribution['color']);
        $this->assertSame(3, $index->count());
        $this->assertCount(3, $index);
        $this->assertEqualsWithDelta(13 / 3, $index->inspectQuery('car')->avgDocLength, 0.01);
    }

    #[DataProvider('replaceProvider')]
    public function testSingleDocumentPriceChangeLeavesTheTermIndexAlone(string $method): void
    {
        $index = $this->catalogIndex();
        $this->countPostingWrites();

        self::replace($index, $method, [
            ['id' => 3, 'title' => 'green truck', 'body' => 'heavy load', 'price' => 50, 'color' => 'green'],
        ]);

        $this->assertSame(0, $this->postingWrites());
        $this->assertSame([3, 1, 2], $index->search('', new SearchOptions(sort: ['price:asc']))->getIds());
        $this->assertSame([3], $index->search('truck')->getIds());
    }

    public function testMixedBatchReindexesOnlyChangedDocuments(): void
    {
        $index = $this->catalogIndex();

        $index->upsert([
            ['id' => 1, 'title' => 'red sedan', 'body' => 'fast city car', 'price' => 110, 'color' => 'red'],
            ['id' => 2, 'title' => 'blue roadster', 'body' => 'sporty car', 'price' => 200, 'color' => 'blue'],
            ['id' => 4, 'title' => 'yellow van', 'body' => 'family car', 'price' => 400, 'color' => 'yellow'],
        ]);

        $this->assertSame([], $index->search('coupe')->getIds());
        $this->assertSame([2], $index->search('roadster')->getIds());
        $this->assertSame([4], $index->search('van')->getIds());
        $this->assertSame([1], $index->search('sedan')->getIds());
        $cars = $index->search('car', new SearchOptions(limit: 50))->getIds();
        sort($cars);
        $this->assertSame([1, 2, 4], $cars);
        $this->assertSame(4, $index->count());
        $this->assertSame(
            0,
            $this->scalarQuery(
                'SELECT COUNT(*) FROM wordlist w'
                . ' WHERE num_docs <> (SELECT COUNT(*) FROM doclist d WHERE d.term_id = w.id)'
                . ' OR num_hits <> (SELECT SUM(hit_count) FROM doclist d WHERE d.term_id = w.id)'
            )
        );
    }

    public function testChangedSearchableFieldIsReindexed(): void
    {
        $index = $this->catalogIndex();
        $this->countPostingWrites();

        $index->update([
            ['id' => 1, 'title' => 'red sedan', 'body' => 'slow city car', 'price' => 100, 'color' => 'red'],
        ]);

        $this->assertGreaterThan(0, $this->postingWrites());
        $this->assertSame([1], $index->search('slow')->getIds());
        $this->assertSame([], $index->search('fast')->getIds());
    }

    public function testReorderedSearchableFieldsAreReindexed(): void
    {
        // Without searchableAttributes the fields are tokenised in document order, each in its own
        // position slot: reordering the fields moves "red" from the first slot to the second.
        $index = $this->catalogIndex(searchable: null);
        $this->assertSame([0], $this->positionsOf(1, 'red'));

        $index->update([
            ['id' => 1, 'body' => 'fast city car', 'title' => 'red sedan', 'price' => 100, 'color' => 'red'],
        ]);

        $this->assertSame([1 << 20], $this->positionsOf(1, 'red'));
    }

    /** @return list<int> */
    private function positionsOf(int $docId, string $term): array
    {
        $pdo  = new \PDO('sqlite:' . $this->dbPath);
        $stmt = $pdo->prepare(
            'SELECT p.position FROM positions p JOIN wordlist w ON w.id = p.term_id
              WHERE p.doc_id = ? AND w.term = ? ORDER BY p.position'
        );
        $stmt->execute([$docId, $term]);
        /** @var list<int> $positions */
        $positions = $stmt->fetchAll(\PDO::FETCH_COLUMN);
        return $positions;
    }

    public function testValueOfAnotherTypeWithTheSameWordsWritesNoTermRows(): void
    {
        // 7 and '7' are different input, so the document is compared row by row: same rows.
        $index = new Index($this->dbPath, schema: new SchemaConfig(searchableAttributes: ['code']));
        $index->insert([['id' => 1, 'code' => 7], ['id' => 2, 'code' => 8]]);
        $this->countPostingWrites();

        $index->update([['id' => 1, 'code' => '7']]);

        $this->assertSame(0, $this->postingWrites());
        $this->assertSame([1], $index->search('7')->getIds());
    }

    public function testWithoutStoreAPriceOnlyUpdateWritesNoTermRows(): void
    {
        $index = $this->catalogIndex(store: false);
        $this->countPostingWrites();

        $index->update([
            ['id' => 1, 'title' => 'red sedan', 'body' => 'fast city car', 'price' => 150, 'color' => 'red'],
        ]);

        $this->assertSame(0, $this->postingWrites());
        $this->assertSame([1], $index->search('sedan', new SearchOptions(filter: ['price' => '150']))->getIds());
    }

    /** @return array<string, array{0: bool, 1: int}> */
    public static function editedDocumentProvider(): array
    {
        return [
            'single, store'    => [true, 1],
            'single, no store' => [false, 1],
            'bulk, store'      => [true, 2],
            'bulk, no store'   => [false, 2],
        ];
    }

    #[DataProvider('editedDocumentProvider')]
    public function testAWordAddedToTheTitleWritesOnlyItsOwnRows(bool $store, int $docs): void
    {
        $index = $this->catalogIndex(store: $store);
        $this->countPostingWrites();

        $batch = [
            ['id' => 1, 'title' => 'red sedan deluxe', 'body' => 'fast city car', 'price' => 100, 'color' => 'red'],
        ];
        if ($docs > 1) {
            $batch[] = ['id' => 2, 'title' => 'blue coupe', 'body' => 'sporty car', 'price' => 210, 'color' => 'blue'];
        }
        $index->update($batch);

        // One word list row, and the new word's doclist and positions rows (single-field term).
        $this->assertSame(3, $this->postingWrites());
        $this->assertSame([1], $index->search('deluxe')->getIds());
        $this->assertSame([1], $index->search('"fast city car"')->getIds());
    }

    #[DataProvider('editedDocumentProvider')]
    public function testAWordRemovedFromItsOnlyDocumentLeavesTheWordList(bool $store, int $docs): void
    {
        $index = $this->catalogIndex(store: $store);
        $green = ['id' => 3, 'title' => 'green van', 'body' => 'light load', 'price' => 300, 'color' => 'green'];
        $extra = [['id' => 2, 'title' => 'blue coupe', 'body' => 'sporty car', 'price' => 220, 'color' => 'blue']];

        $index->update($docs > 1 ? [$green, ...$extra] : [$green]);

        $this->assertSame(0, $this->scalarQuery("SELECT COUNT(*) FROM wordlist WHERE term IN ('truck', 'heavy')"));
        $this->assertSame([], $index->search('truck')->getIds());

        // The pruned word comes back under a new ID.
        $index->update([
            ['id' => 3, 'title' => 'green truck', 'body' => 'heavy load', 'price' => 300, 'color' => 'green'],
        ]);
        $this->assertSame([3], $index->search('truck')->getIds());
        $this->assertSame([3], $index->search('"heavy load"')->getIds());
    }

    /**
     * Random edits through update() / upsert(), one and many documents at a time, with and
     * without a store: the term-index tables must end up exactly as an index built from the
     * final documents.
     */
    #[DataProvider('editedDocumentProvider')]
    public function testRewrittenTermRowsMatchAFreshIndex(bool $store, int $_): void
    {
        $words = ['red', 'blue', 'car', 'fast', 'city', 'sedan', 'van', 'big', 'small', 'road', 'old', 'new'];
        mt_srand(42);
        $text = function (int $min, int $max) use ($words): string {
            $n = mt_rand($min, $max);
            $out = [];
            for ($i = 0; $i < $n; $i++) {
                $out[] = $words[mt_rand(0, count($words) - 1)];
            }
            return implode(' ', $out);
        };
        $schema = new SchemaConfig(
            store: $store,
            filterableAttributes: ['color'],
            searchableAttributes: ['title', 'body'],
        );
        $docs   = [];
        for ($id = 1; $id <= 20; $id++) {
            $docs[$id] = ['id' => $id, 'title' => $text(1, 3), 'body' => $text(0, 8), 'color' => 'c' . ($id % 3)];
        }
        $index = new Index($this->dbPath, schema: $schema);
        $index->insert(array_values($docs));
        for ($round = 0; $round < 8; $round++) {
            $batch = [];
            foreach ((array) array_rand($docs, mt_rand(1, 6)) as $id) {
                $doc = $docs[$id];
                match (mt_rand(0, 3)) {
                    0 => $doc['title'] .= ' ' . $text(1, 1),
                    1 => $doc['body'] = $text(0, 8),
                    2 => $doc['title'] = $text(1, 3),
                    default => $doc['color'] = 'c' . mt_rand(0, 5),
                };
                $docs[$id] = $doc;
                $batch[]   = $doc;
            }
            // A new document now and then, first in the batch so it goes through upsert().
            if ($round % 3 === 0) {
                $id        = 100 + $round;
                $docs[$id] = ['id' => $id, 'title' => $text(1, 3), 'body' => $text(0, 8), 'color' => 'c1'];
                array_unshift($batch, $docs[$id]);
            }
            $round % 2 === 0 ? $index->upsert($batch) : $index->upsert(array_slice($batch, 0, 1));
            if ($round % 2 === 1) {
                $index->update(array_slice($batch, 1));
            }
        }
        $index->close();
        $edited = $this->termIndexContent($this->dbPath);

        $freshPath = $this->dbPath . '.fresh';
        $fresh     = new Index($freshPath, schema: $schema);
        $fresh->insert(array_values($docs));
        $fresh->close();
        $expected = $this->termIndexContent($freshPath);
        Index::remove($freshPath);

        $this->assertSame($expected, $edited);
    }

    /** @return array<string, list<string>> term-index rows by term text, sorted */
    private function termIndexContent(string $path): array
    {
        $pdo     = new \PDO('sqlite:' . $path);
        $queries = [
            'wordlist'   => 'SELECT term, num_hits, num_docs FROM wordlist',
            'doclist'    => 'SELECT w.term, d.doc_id, d.hit_count, COALESCE(n.name, \'-\'), d.field_split'
                . ' FROM doclist d JOIN wordlist w ON w.id = d.term_id LEFT JOIN field_names n ON n.id = d.field_id',
            'positions'  => 'SELECT w.term, p.doc_id, p.position FROM positions p JOIN wordlist w ON w.id = p.term_id',
            'orphans'    => 'SELECT d.term_id FROM doclist d'
                . ' LEFT JOIN wordlist w ON w.id = d.term_id WHERE w.id IS NULL',
            'lengths'    => 'SELECT doc_id, length FROM doc_lengths',
        ];
        $content = [];
        foreach ($queries as $name => $sql) {
            $stmt = $pdo->query($sql);
            $this->assertNotFalse($stmt);
            $rows = [];
            /** @var list<list<int|string>> $fetched */
            $fetched = $stmt->fetchAll(\PDO::FETCH_NUM);
            foreach ($fetched as $row) {
                $rows[] = implode('|', $row);
            }
            sort($rows);
            $content[$name] = $rows;
        }
        return $content;
    }

    // --- upsert ---

    public function testUpsertCreatesDocWhenIdNotFound(): void
    {
        $index = new Index($this->dbPath);
        $index->upsert([['id' => 999, 'title' => 'sedan']]);

        $this->assertContains(999, $index->search('sedan')->getIds());
    }

    public function testUpsertNonExistentDocIncrementsCount(): void
    {
        $index = new Index($this->dbPath);
        $index->upsert([['id' => 1, 'title' => 'sedan']]);
        $info = $index->inspectQuery('sedan');
        $this->assertSame(1, $info->totalDocuments);
    }

    public function testUpsertReplacesOldContent(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'sedan car']]);
        $index->upsert([['id' => 1, 'title' => 'suv truck']]);

        $this->assertEmpty($index->search('sedan')->getIds());
        $this->assertContains(1, $index->search('suv')->getIds());
    }

    public function testUpsertExistingDocDoesNotIncrementTotalDocuments(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'sedan'],
            ['id' => 2, 'title' => 'coupe'],
        ]);
        $index->upsert([['id' => 1, 'title' => 'suv']]);

        $info = $index->inspectQuery('suv');
        $this->assertSame(2, $info->totalDocuments);
    }

    // --- updateMany ---

    public function testUpdateManyReplacesOldContent(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'sedan car'],
            ['id' => 2, 'title' => 'coupe sport'],
        ]);
        $index->update([
            ['id' => 1, 'title' => 'suv truck'],
            ['id' => 2, 'title' => 'hatchback'],
        ]);

        $this->assertEmpty($index->search('sedan')->getIds());
        $this->assertEmpty($index->search('coupe')->getIds());
        $this->assertContains(1, $index->search('suv')->getIds());
        $this->assertContains(2, $index->search('hatchback')->getIds());
    }

    public function testUpdateManyPreservesTotalDocumentCount(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'sedan'],
            ['id' => 2, 'title' => 'coupe'],
            ['id' => 3, 'title' => 'suv'],
        ]);
        $index->update([
            ['id' => 1, 'title' => 'hatchback'],
            ['id' => 2, 'title' => 'convertible'],
        ]);

        $info = $index->inspectQuery('suv');
        $this->assertSame(3, $info->totalDocuments);
    }

    public function testUpdateManyExistingDocsDoNotIncrementTotalDocuments(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'sedan'],
            ['id' => 2, 'title' => 'coupe'],
        ]);
        $index->update([
            ['id' => 1, 'title' => 'suv'],
            ['id' => 2, 'title' => 'truck'],
        ]);

        $info = $index->inspectQuery('suv');
        $this->assertSame(2, $info->totalDocuments);
    }

    public function testUpdateManyThrowsIfAnyIdMissing(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'sedan']]);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/do not exist/');
        // id 2 does not exist — must throw before any write
        $index->update([
            ['id' => 1, 'title' => 'suv'],
            ['id' => 2, 'title' => 'coupe'],
        ]);
    }

    public function testUpdateManyThrowsListsMissingIds(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'sedan']]);

        $this->expectException(QueryException::class);
        // Prefix must come first, then the missing IDs, then the suffix — kills concat-order mutations.
        $this->expectExceptionMessageMatches(
            '/^Documents do not exist with ids: .*\b2\b.*\. Use upsert\(\)/'
        );
        $index->update([
            ['id' => 1, 'title' => 'suv'],
            ['id' => 2, 'title' => 'coupe'],
            ['id' => 3, 'title' => 'truck'],
        ]);
    }

    public function testUpdateManyIsAtomicOnMissingId(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'sedan']]);

        try {
            $index->update([
                ['id' => 1, 'title' => 'suv'],
                ['id' => 99, 'title' => 'ghost'],
            ]);
        } catch (QueryException) {
        }

        // id 1 must be unchanged — the upfront check prevented any write
        $this->assertContains(1, $index->search('sedan')->getIds());
        $this->assertEmpty($index->search('suv')->getIds());
    }

    public function testUpdateManyUpdatesAvgDocLength(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'alpha beta gamma delta'],  // 4 tokens
            ['id' => 2, 'title' => 'epsilon zeta'],             // 2 tokens
        ]);
        // Replace both with 1-token docs; new avg = (1+1)/2 = 1.0
        $index->update([
            ['id' => 1, 'title' => 'eta'],
            ['id' => 2, 'title' => 'theta'],
        ]);

        // MinusEqual/PlusEqual mutations on `$lengthDelta += $newLength - (int) $oldLength`
        // corrupt the accumulated delta, yielding an avg_doc_length other than 1.0.
        $info = $index->inspectQuery('eta');
        $this->assertEqualsWithDelta(1.0, $info->avgDocLength, 0.01);
    }

    public function testUpdateManyThrowsOnMissingIdKey(): void
    {
        $index = new Index($this->dbPath);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches("/must contain an 'id' key/");
        $index->update([['title' => 'sedan']]);
    }

    // --- upsertMany ---

    public function testUpsertManyCreatesDocWhenIdNotFound(): void
    {
        $index = new Index($this->dbPath);
        $index->upsert([
            ['id' => 1, 'title' => 'sedan'],
            ['id' => 2, 'title' => 'coupe'],
        ]);

        $this->assertContains(1, $index->search('sedan')->getIds());
        $this->assertContains(2, $index->search('coupe')->getIds());
    }

    public function testUpsertManyMixedExistingAndNewIdsUpdatesCount(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'sedan']]);
        $index->upsert([
            ['id' => 1, 'title' => 'suv'],    // existing — no count change
            ['id' => 2, 'title' => 'coupe'],   // new — count +1
        ]);

        // If docDelta accumulation is wrong (e.g., incremented for every doc instead of
        // only new ones), total_documents would be 3 instead of 2.
        $info = $index->inspectQuery('suv');
        $this->assertSame(2, $info->totalDocuments);
    }

    public function testUpsertManyAllNewDocsAccumulatesAvgDocLength(): void
    {
        $index = new Index($this->dbPath);
        $index->upsert([
            ['id' => 1, 'title' => 'alpha beta gamma'],  // 3 tokens
            ['id' => 2, 'title' => 'delta epsilon'],       // 2 tokens
            ['id' => 3, 'title' => 'zeta'],                // 1 token
        ]);

        // Assignment/MinusEqual mutations on `$lengthDelta += $newLength` (the all-new-docs
        // branch) use direct assignment or subtraction instead of accumulation, so the last
        // doc's length wins and avg_doc_length ends up as 1.0 instead of (3+2+1)/3 = 2.0.
        $info = $index->inspectQuery('alpha');
        $this->assertEqualsWithDelta(2.0, $info->avgDocLength, 0.01);
    }

    public function testUpsertManyWithEmptyIterableIsNoop(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'sedan']]);
        $index->upsert([]);

        $this->assertContains(1, $index->search('sedan')->getIds());
        $info = $index->inspectQuery('sedan');
        $this->assertSame(1, $info->totalDocuments);
    }

    // --- delete ---

    public function testDeleteRemovesDocumentFromResults(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'sedan car']]);
        $index->delete(1);

        $this->assertEmpty($index->search('sedan')->getIds());
    }

    public function testDeleteDoesNotAffectOtherDocuments(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'sedan car'],
            ['id' => 2, 'title' => 'suv truck'],
        ]);
        $index->delete(1);

        $this->assertContains(2, $index->search('suv')->getIds());
    }

    public function testDeleteNonexistentDocumentIsNoop(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'sedan']]);
        $index->delete(999);

        $this->assertContains(1, $index->search('sedan')->getIds());
    }

    public function testDeleteDecrementsDocumentCount(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'sedan']]);
        $index->delete(1);

        // NotIdentical / MethodCallRemoval / IncrementInteger mutations on the adjustStats call
        // inside delete() skip or corrupt the document-count decrement, leaving total_documents=1
        // instead of 0 after the deletion.
        $info = $index->inspectQuery('any');
        $this->assertSame(0, $info->totalDocuments);
    }

    // --- deleteMany ---

    public function testDeleteManyRemovesAllSpecifiedDocuments(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'sedan'],
            ['id' => 2, 'title' => 'coupe'],
            ['id' => 3, 'title' => 'suv'],
        ]);
        $index->delete(1, 2);

        $this->assertEmpty($index->search('sedan')->getIds());
        $this->assertEmpty($index->search('coupe')->getIds());
        $this->assertContains(3, $index->search('suv')->getIds());
    }

    public function testDeleteManyUpdatesDocumentCount(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'sedan'],
            ['id' => 2, 'title' => 'coupe'],
            ['id' => 3, 'title' => 'suv'],
        ]);
        $index->delete(1, 2);

        $info = $index->inspectQuery('suv');
        $this->assertSame(1, $info->totalDocuments);
    }

    public function testDeleteManyOfOnlyOneDocResetsCount(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'sedan']]);
        $index->delete(1);

        // DecrementInteger mutation on `if ($docDelta !== 0)` changes 0 to -1:
        // the guard then reads `$docDelta !== -1`, which is false when exactly one doc
        // is deleted ($docDelta=-1), so adjustStats is never called and total stays at 1.
        $info = $index->inspectQuery('any');
        $this->assertSame(0, $info->totalDocuments);
    }

    public function testDeleteManyUpdatesAverageDocLength(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'alpha beta gamma'],  // 3 tokens
            ['id' => 2, 'title' => 'delta epsilon'],      // 2 tokens
            ['id' => 3, 'title' => 'zeta'],               // 1 token
        ]);
        // avg after insert = (3+2+1)/3 = 2; delete docs 1+2, leaving only doc 3 (len=1)
        $index->delete(1, 2);

        // Assignment/MinusEqual mutations on `$lengthDelta -= $length` use direct assignment
        // instead of accumulation, so the total removed length is wrong (last doc's length
        // only instead of the sum), yielding avg_doc_length ≠ 1.
        $info = $index->inspectQuery('zeta');
        $this->assertEqualsWithDelta(1.0, $info->avgDocLength, 0.01);
    }

    public function testDeleteManyWithEmptyArrayIsNoop(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'sedan']]);
        $index->delete();

        $this->assertContains(1, $index->search('sedan')->getIds());
    }

    public function testDeleteManyIgnoresNonexistentIds(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'sedan']]);
        $index->delete(1, 999);

        $this->assertEmpty($index->search('sedan')->getIds());
    }

    public function testDeleteManyIsAtomicOnFailure(): void
    {
        // All deletions happen inside a single transaction; if the call does not throw,
        // the state must be consistent (this test ensures the empty-array guard works
        // and that a mixed real/missing batch completes without error).
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'sedan'],
            ['id' => 2, 'title' => 'coupe'],
        ]);
        $index->delete(1, 888, 2);

        $this->assertEmpty($index->search('sedan')->getIds());
        $this->assertEmpty($index->search('coupe')->getIds());
    }

    // --- delete: tombstones ---

    /** 30 documents that all contain "car"; documents 1-3 contain it three times (its best BM25 rows). */
    private function tombstoneIndex(?Config $config = null): Index
    {
        $index = new Index($this->dbPath, config: $config);
        $docs  = [];
        for ($i = 1; $i <= 30; $i++) {
            $docs[] = [
                'id'    => $i,
                'title' => ($i <= 3 ? 'car car car' : 'car') . " model{$i} " . ($i % 2 === 0 ? 'red' : 'blue'),
            ];
        }
        $index->insert($docs);
        return $index;
    }

    /** First column of the first row of $sql, read from the index file over a separate connection. */
    private function scalarQuery(string $sql): int
    {
        $pdo  = new \PDO('sqlite:' . $this->dbPath);
        $stmt = $pdo->query($sql);
        $this->assertNotFalse($stmt);
        return (int) $stmt->fetchColumn();
    }

    public function testDeleteRecordsTheIdAndKeepsPostingRowsUntilPurged(): void
    {
        $index = $this->tombstoneIndex();
        $index->delete(4);

        $this->assertSame(1, $this->scalarQuery('SELECT COUNT(*) FROM deleted_docs WHERE doc_id = 4'));
        $this->assertGreaterThan(0, $this->scalarQuery('SELECT COUNT(*) FROM doclist WHERE doc_id = 4'));
        $this->assertSame(0, $this->scalarQuery('SELECT COUNT(*) FROM doc_lengths WHERE doc_id = 4'));
        $this->assertSame(0, $this->scalarQuery('SELECT COUNT(*) FROM documents WHERE doc_id = 4'));

        $this->assertNotContains(4, $index->search('model4')->getIds());
        $this->assertSame(29, $index->search('car', new SearchOptions(limit: 50))->totalHits);
        $this->assertSame(29, $index->count());
        $this->assertFalse($index->has(4));
        $this->assertNull($index->get(4));
    }

    public function testDeletedDocumentsDoNotTakeCandidateSlots(): void
    {
        // candidatesPerWord 3 fetches the three best "car" rows: exactly the deleted documents 1 and 2 plus 3.
        $index = $this->tombstoneIndex(new Config(limits: new Limits(candidatesPerWord: 3)));
        $index->delete(1, 2);

        $ids = $index->search('car', new SearchOptions(limit: 3))->getIds();
        $this->assertCount(3, $ids);
        $this->assertSame([], array_intersect([1, 2], $ids));
        $this->assertSame(3, $ids[0]);
    }

    public function testSearchBooleanSkipsDeletedDocuments(): void
    {
        $index = $this->tombstoneIndex(new Config(limits: new Limits(candidatesPerWord: 3)));
        $index->delete(1, 2);

        $ids = $this->booleanIds($index, 'car');
        $this->assertCount(3, $ids);
        $this->assertSame([], array_intersect([1, 2], $ids));
        $this->assertNotContains(1, $this->booleanIds($index, 'car or blue'));
        $this->assertNotContains(1, $this->booleanIds($index, 'car blue'));
    }

    public function testNegationOnlyTotalsIgnoreDeletedDocuments(): void
    {
        $index = $this->tombstoneIndex();
        $index->delete(1);

        // 29 live documents: 14 blue (odd ids 3..29), 15 red; "car car" in documents 2 and 3.
        $this->assertSame(15, $index->search('-blue')->totalHits);
        $this->assertSame(27, $index->search('-"car car"')->totalHits);
        $this->assertNotContains(1, $index->search('-red', new SearchOptions(limit: 50))->getIds());
    }

    public function testDeletedDocumentsStayOutOfPhraseAndBoostedSearch(): void
    {
        $index = $this->tombstoneIndex(new Config(fieldBoosts: ['title' => 2.0]));
        $index->delete(1);

        $phrase = $index->search('"car car"')->getIds();
        sort($phrase);
        $this->assertSame([2, 3], $phrase);
        $this->assertNotContains(1, $index->search('car', new SearchOptions(limit: 50))->getIds());
    }

    public function testAnotherConnectionSeesTheDelete(): void
    {
        $reader = $this->tombstoneIndex();
        $this->assertContains(4, $reader->search('model4')->getIds());

        $writer = new Index($this->dbPath);
        $writer->delete(4);
        $writer->close();

        $this->assertNotContains(4, $reader->search('model4')->getIds());
        $this->assertSame(29, $reader->search('car', new SearchOptions(limit: 50))->totalHits);
    }

    /** @return array<string, array{0: callable(Index): void}> */
    public static function reinsertProvider(): array
    {
        $bus = ['id' => 5, 'title' => 'bus'];
        return [
            'insert one'  => [fn(Index $i) => $i->insert([$bus])],
            'insert many' => [fn(Index $i) => $i->insert([$bus, ['id' => 31, 'title' => 'van']])],
            'upsert one'  => [fn(Index $i) => $i->upsert([$bus])],
            'upsert many' => [fn(Index $i) => $i->upsert([$bus, ['id' => 6, 'title' => 'van']])],
        ];
    }

    /** @param callable(Index): void $write */
    #[DataProvider('reinsertProvider')]
    public function testReinsertingADeletedIdIndexesOnlyTheNewDocument(callable $write): void
    {
        $index = $this->tombstoneIndex();
        $index->delete(5);
        $write($index);

        $this->assertSame([5], $index->search('bus')->getIds());
        $this->assertNotContains(5, $index->search('model5')->getIds());
        $this->assertNotContains(5, $index->search('car', new SearchOptions(limit: 50))->getIds());
        $this->assertSame(0, $this->scalarQuery('SELECT COUNT(*) FROM deleted_docs'));
        $this->assertSame(1, $this->scalarQuery('SELECT COUNT(*) FROM doclist WHERE doc_id = 5'));

        // A later purge must not touch the live document.
        $this->assertSame(0, $index->optimize());
        $this->assertSame([5], $index->search('bus')->getIds());
    }

    public function testUpdateOfADeletedIdThrows(): void
    {
        $index = $this->tombstoneIndex();
        $index->delete(5);

        $this->expectException(QueryException::class);
        $index->update([['id' => 5, 'title' => 'bus']]);
    }

    public function testOptimizePurgesDeletedDocuments(): void
    {
        $index = $this->tombstoneIndex();
        $index->delete(4, 7);

        $this->assertSame(2, $index->optimize());

        $this->assertSame(0, $this->scalarQuery('SELECT COUNT(*) FROM deleted_docs'));
        foreach (['doclist', 'positions'] as $table) {
            $this->assertSame(0, $this->scalarQuery("SELECT COUNT(*) FROM {$table} WHERE doc_id IN (4, 7)"), $table);
        }
        $this->assertSame(0, $this->scalarQuery("SELECT COUNT(*) FROM wordlist WHERE term = 'model4'"));
        $this->assertSame(28, $this->scalarQuery("SELECT num_docs FROM wordlist WHERE term = 'car'"));
        $this->assertSame(
            0,
            $this->scalarQuery(
                'SELECT COUNT(*) FROM wordlist w'
                . ' WHERE num_docs <> (SELECT COUNT(*) FROM doclist d WHERE d.term_id = w.id)'
                . ' OR num_hits <> (SELECT SUM(hit_count) FROM doclist d WHERE d.term_id = w.id)'
            )
        );
        $this->assertSame(28, $index->search('car', new SearchOptions(limit: 50))->totalHits);
        $this->assertSame(0, $index->optimize());
    }

    public function testDeleteReachingTheRatioPurgesEveryDeletedDocument(): void
    {
        $index = $this->tombstoneIndex();
        $index->delete(1, 2);
        $this->assertSame(2, $this->scalarQuery('SELECT COUNT(*) FROM deleted_docs'));

        // 3 of 30 documents deleted: 10%.
        $index->delete(3);
        $this->assertSame(0, $this->scalarQuery('SELECT COUNT(*) FROM deleted_docs'));
        $this->assertSame(0, $this->scalarQuery('SELECT COUNT(*) FROM doclist WHERE doc_id IN (1, 2, 3)'));
        $this->assertSame(27, $this->scalarQuery("SELECT num_docs FROM wordlist WHERE term = 'car'"));
    }

    public function testClearForgetsDeletedDocuments(): void
    {
        $index = $this->tombstoneIndex();
        $index->delete(4);
        $index->clear();

        $this->assertSame(0, $this->scalarQuery('SELECT COUNT(*) FROM deleted_docs'));
        $index->insert([['id' => 4, 'title' => 'bus']]);
        $this->assertSame([4], $index->search('bus')->getIds());
    }

    public function testRebuildDropsDeletedDocuments(): void
    {
        $index = $this->tombstoneIndex();
        $index->delete(4);
        $index->close();

        Index::rebuild($this->dbPath)->close();

        $this->assertSame(0, $this->scalarQuery('SELECT COUNT(*) FROM deleted_docs'));
        $this->assertSame(0, $this->scalarQuery('SELECT COUNT(*) FROM doclist WHERE doc_id = 4'));
        $this->assertSame(29, $this->scalarQuery("SELECT num_docs FROM wordlist WHERE term = 'car'"));
    }

    public function testReadonlyOptimizeThrows(): void
    {
        $this->tombstoneIndex()->close();
        $index = new Index($this->dbPath, readonly: true);

        $this->expectException(IOException::class);
        $index->optimize();
    }

    // --- deleteByFilter ---

    /** 30 products: brand acme for ids 1-6, globex otherwise; color red for even ids; price = id × 10; tags on 1-3. */
    private function productIndex(): Index
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['brand', 'color', 'price', 'tags', 'unused'],
        ));
        $docs = [];
        for ($i = 1; $i <= 30; $i++) {
            $docs[] = [
                'id'    => $i,
                'title' => "product{$i} shirt",
                'brand' => $i <= 6 ? 'acme' : 'globex',
                'color' => $i % 2 === 0 ? 'red' : 'blue',
                'price' => $i * 10,
            ] + ($i <= 3 ? ['tags' => ['sale', 'new']] : []);
        }
        $index->insert($docs);
        return $index;
    }

    /** @return list<int> */
    private function remainingIds(Index $index): array
    {
        $ids = $index->search('', new SearchOptions(limit: 100))->getIds();
        sort($ids);
        return $ids;
    }

    public function testDeleteByFilterRemovesTheMatchingDocuments(): void
    {
        $index = $this->productIndex();

        $this->assertSame(2, $index->deleteByFilter(['brand' => 'acme', 'tags' => 'sale', 'color' => 'blue']));

        $this->assertSame([2, ...range(4, 30)], $this->remainingIds($index));
        $this->assertSame(28, $index->count());
        $this->assertNotContains(1, $index->search('product1')->getIds());
        $facets = $index->search('', new SearchOptions(facets: ['brand']))->facetDistribution['brand'];
        $this->assertSame(['acme' => 4, 'globex' => 24], $facets);
        // Under 10% of the index: marked deleted, not purged yet.
        $this->assertSame(2, $this->scalarQuery('SELECT COUNT(*) FROM deleted_docs'));
    }

    /** @return array<string, array{0: array<string, FacetExclude|FacetRange|list<string>|string>, 1: list<int>}> */
    public static function deleteFilterProvider(): array
    {
        return [
            'value list' => [['color' => ['red', 'green'], 'brand' => 'acme'], [2, 4, 6]],
            'range'      => [['price' => new FacetRange(gte: 280)], [28, 29, 30]],
            'exclusion'  => [['brand' => new FacetExclude('globex'), 'color' => new FacetExclude('blue')], [2, 4, 6]],
        ];
    }

    /**
     * @param array<string, FacetExclude|FacetRange|list<string>|string> $filter
     * @param list<int>                                                  $expected
     */
    #[DataProvider('deleteFilterProvider')]
    public function testDeleteByFilterTakesEveryFilterForm(array $filter, array $expected): void
    {
        $index = $this->productIndex();

        $this->assertSame(count($expected), $index->deleteByFilter($filter));

        $this->assertSame(array_values(array_diff(range(1, 30), $expected)), $this->remainingIds($index));
    }

    public function testDeleteByFilterMatchingNothingDeletesNothing(): void
    {
        $index = $this->productIndex();

        $this->assertSame(0, $index->deleteByFilter(['brand' => 'initech']));
        $this->assertSame(0, $index->deleteByFilter(['unused' => 'x']));
        $this->assertSame(0, $index->deleteByFilter(['brand' => []]));
        $this->assertSame(0, $index->deleteByFilter(['brand' => 'acme', 'color' => 'green']));
        $this->assertSame(30, $index->count());
    }

    public function testDeleteByFilterWithAnExclusionNobodyMatchesDeletesEverything(): void
    {
        // Same meaning as in search(): every document without the value, which is all of them.
        $index = $this->productIndex();

        $this->assertSame(30, $index->deleteByFilter(['brand' => new FacetExclude('initech')]));

        $this->assertSame(0, $index->count());
        $this->assertSame(0, $this->scalarQuery('SELECT COUNT(*) FROM doclist'));
    }

    public function testAnAllGroupOfExclusionsOnEmptyFieldsKeepsEveryDocument(): void
    {
        // No document has a size or a fit: the all() group holds for every document, so the
        // any() around it does too.
        $index = new Index($this->dbPath, schema: new SchemaConfig(filterableAttributes: ['color', 'size', 'fit']));
        $index->insert([['id' => 1, 'title' => 'x', 'color' => 'red'], ['id' => 2, 'title' => 'x', 'color' => 'blue']]);
        $filter = Filter::any(
            Filter::all(['size' => new FacetExclude('xl')], ['fit' => new FacetExclude('slim')]),
            ['color' => 'red'],
        );

        $this->assertSame([2, 1], $index->search('', new SearchOptions(filter: $filter))->getIds());
        $this->assertEqualsCanonicalizing([1, 2], $index->search('x', new SearchOptions(filter: $filter))->getIds());
    }

    public function testNullAndBoolFacetValuesAreLeftOutOnEveryWritePath(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(filterableAttributes: ['color']));
        $index->insert([['id' => 1, 'title' => 'x', 'color' => null]]);
        $index->insert([
            ['id' => 2, 'title' => 'x', 'color' => true],
            ['id' => 3, 'title' => 'x', 'color' => [null, 'red']],
        ]);
        $index->upsert([['id' => 4, 'title' => 'x', 'color' => [false, 'blue']]]);
        $index->update([['id' => 1, 'title' => 'y', 'color' => [null]]]);

        $result = $index->search('', new SearchOptions(facets: ['color']));
        $this->assertSame(4, $result->totalHits);
        $this->assertSame(['blue' => 1, 'red' => 1], $result->facetDistribution['color']);
    }

    public function testDeleteByFilterWithAnExclusionOnAnEmptyFieldDeletesEverything(): void
    {
        // No document has a size: the exclusion keeps every document and leaves no condition.
        $index = new Index($this->dbPath, schema: new SchemaConfig(filterableAttributes: ['color', 'size']));
        $index->insert([['id' => 1, 'title' => 'a', 'color' => 'red'], ['id' => 2, 'title' => 'b', 'color' => 'blue']]);

        $this->assertSame(2, $index->deleteByFilter(['size' => new FacetExclude('xl')]));
        $this->assertSame(0, $index->count());
    }

    public function testDeleteByFilterPurgesOnceTheRatioIsReached(): void
    {
        $index = $this->productIndex();

        $this->assertSame(6, $index->deleteByFilter(['brand' => 'acme']));

        $this->assertSame(0, $this->scalarQuery('SELECT COUNT(*) FROM deleted_docs'));
        $this->assertSame(24, $this->scalarQuery("SELECT num_docs FROM wordlist WHERE term = 'shirt'"));
    }

    public function testDeleteByFilterNeedsAFilter(): void
    {
        $index = $this->productIndex();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('clear()');
        $index->deleteByFilter([]);
    }

    public function testDeleteByFilterRejectsAFieldThatIsNotFilterable(): void
    {
        $index = $this->productIndex();

        try {
            $index->deleteByFilter(['brand' => 'acme', 'title' => 'product1 shirt']);
            $this->fail('Expected a QueryException');
        } catch (QueryException $e) {
            $this->assertStringContainsString("'title'", $e->getMessage());
        }
        $this->assertSame(30, $index->count());
    }

    public function testReadonlyDeleteByFilterThrows(): void
    {
        $this->productIndex()->close();
        $index = new Index($this->dbPath, readonly: true);

        $this->expectException(IOException::class);
        $index->deleteByFilter(['brand' => 'acme']);
    }

    // --- clear ---

    public function testClearRemovesAllDocuments(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'sedan'],
            ['id' => 2, 'title' => 'coupe'],
            ['id' => 3, 'title' => 'suv'],
        ]);
        $index->clear();

        $this->assertEmpty($index->search('sedan')->getIds());
        $this->assertEmpty($index->search('coupe')->getIds());
        $this->assertEmpty($index->search('suv')->getIds());
    }

    public function testClearResetsDocumentCount(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'sedan'],
            ['id' => 2, 'title' => 'coupe'],
        ]);
        $index->clear();

        $this->assertSame(0, $index->count());
    }

    public function testClearResetsAverageDocLength(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'alpha beta gamma'],
            ['id' => 2, 'title' => 'delta epsilon'],
        ]);
        $index->clear();

        $info = $index->inspectQuery('any');
        $this->assertEqualsWithDelta(0.0, $info->avgDocLength, 0.001);
    }

    public function testClearAllowsReinsertionAfterwards(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'sedan']]);
        $index->clear();
        $index->insert([['id' => 1, 'title' => 'coupe']]);

        $this->assertEmpty($index->search('sedan')->getIds());
        $this->assertContains(1, $index->search('coupe')->getIds());
        $this->assertSame(1, $index->count());
    }

    public function testClearEmptiesTheWordList(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'sedan'], ['id' => 2, 'title' => 'coupe']]);
        $index->clear();

        $token = $index->inspectQuery('sedan', false)->tokens[0];
        $this->assertFalse($token->found);
        $this->assertSame([], $token->wordlistRows);
    }

    public function testClearResetsTheStoredStatistics(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'alpha beta gamma'], ['id' => 2, 'title' => 'delta']]);
        $index->clear();
        $index->close();

        $reopened = new Index($this->dbPath);
        $this->assertSame(0, $reopened->count());
        $this->assertEqualsWithDelta(0.0, $reopened->inspectQuery('alpha')->avgDocLength, 0.001);
    }

    public function testClearOnEmptyIndexIsNoop(): void
    {
        $index = new Index($this->dbPath);
        $index->clear();

        $this->assertSame(0, $index->count());
    }

    // --- count ---

    public function testCountReturnsZeroOnFreshIndex(): void
    {
        $index = new Index($this->dbPath);
        $this->assertSame(0, $index->count());
    }

    public function testCountReflectsInsertedDocuments(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'sedan'],
            ['id' => 2, 'title' => 'coupe'],
        ]);
        $this->assertSame(2, $index->count());
    }

    public function testCountDecrementsAfterDelete(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'sedan']]);
        $index->delete(1);
        $this->assertSame(0, $index->count());
    }

    public function testCountIsStableAfterUpdate(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'sedan'],
            ['id' => 2, 'title' => 'coupe'],
        ]);
        $index->update([['id' => 1, 'title' => 'suv']]);
        $this->assertSame(2, $index->count());
    }

    public function testCountPersistsAfterReopen(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'sedan'],
            ['id' => 2, 'title' => 'coupe'],
        ]);
        $index->close();

        $this->assertSame(2, new Index($this->dbPath)->count());
    }

    // --- lastModified ---

    public function testLastModifiedReturnsNonZeroAfterCreate(): void
    {
        new Index($this->dbPath);
        $this->assertGreaterThan(0, Index::lastModified($this->dbPath));
    }

    public function testLastModifiedIsWithinReasonableRange(): void
    {
        $before = time();
        new Index($this->dbPath);
        $after  = time();

        $mtime = Index::lastModified($this->dbPath);
        $this->assertGreaterThanOrEqual($before, $mtime);
        $this->assertLessThanOrEqual($after + 1, $mtime);
    }

    public function testLastModifiedReturnsZeroForMissingFile(): void
    {
        $this->assertSame(0, Index::lastModified('/nonexistent/path.db'));
    }

    public function testLastModifiedAdvancesAfterWriteAndClose(): void
    {
        // Backdate the file so any checkpoint write is detectable regardless of clock granularity.
        $index = new Index($this->dbPath);
        $index->close();
        touch($this->dbPath, time() - 10);
        clearstatcache();

        $before = Index::lastModified($this->dbPath);

        // A write followed by close triggers a WAL checkpoint, which writes pages back to the
        // main DB file and updates its mtime.
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'sedan']]);
        $index->close();
        clearstatcache();

        $this->assertGreaterThan($before, Index::lastModified($this->dbPath));
    }

    public function testLastModifiedAdvancesOnACommitBeforeAnyCheckpoint(): void
    {
        $index = new Index($this->dbPath);
        $index->close();
        touch($this->dbPath, time() - 100);
        $before = Index::lastModified($this->dbPath);

        // The commit lands in the -wal; the database file keeps its old mtime until a checkpoint.
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'sedan']]);
        clearstatcache();
        $this->assertSame($before, (int) filemtime($this->dbPath));
        $this->assertGreaterThan($before, Index::lastModified($this->dbPath));
        $index->close();
    }

    public function testLastModifiedFollowsThePublishedVersion(): void
    {
        new Index($this->dbPath)->insert([['id' => 1, 'title' => 'sedan']]);
        Index::rebuild($this->dbPath);
        $this->assertTrue(is_link($this->dbPath));
        $target = (string) realpath($this->dbPath);
        $then = time() - 100;
        touch($target, $then);
        $this->assertSame($then, Index::lastModified($this->dbPath));

        $index = new Index($this->dbPath);
        $index->insert([['id' => 2, 'title' => 'coupe']]);
        $this->assertGreaterThanOrEqual(time() - 1, Index::lastModified($this->dbPath));
        $index->close();
    }

    // --- has ---

    public function testHasReturnsTrueForExistingDocument(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'sedan']]);

        $this->assertTrue($index->has(1));
    }

    public function testHasReturnsFalseForMissingDocument(): void
    {
        $index = new Index($this->dbPath);

        $this->assertFalse($index->has(999));
    }

    public function testHasReturnsFalseAfterDelete(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'sedan']]);
        $index->delete(1);

        $this->assertFalse($index->has(1));
    }

    public function testHasReturnsTrueAfterUpdate(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'sedan']]);
        $index->update([['id' => 1, 'title' => 'coupe']]);

        $this->assertTrue($index->has(1));
    }

    public function testHasReturnsTrueForUpsertedDocument(): void
    {
        $index = new Index($this->dbPath);
        $index->upsert([['id' => 42, 'title' => 'sedan']]);

        $this->assertTrue($index->has(42));
    }

    // --- hasMany ---

    public function testHasManyReturnsTrueForAllPresentIds(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'sedan'],
            ['id' => 2, 'title' => 'coupe'],
            ['id' => 3, 'title' => 'suv'],
        ]);

        $this->assertSame([1 => true, 2 => true, 3 => true], $index->hasMany(1, 2, 3));
    }

    public function testHasManyReturnsMixedBooleans(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'sedan'],
            ['id' => 3, 'title' => 'suv'],
        ]);

        // ID 2 was never inserted — its value must be false, not absent from the map.
        $this->assertSame([1 => true, 2 => false, 3 => true], $index->hasMany(1, 2, 3));
    }

    public function testHasManyReturnsFalseForAllAbsentIds(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'sedan']]);

        $this->assertSame([99 => false, 100 => false], $index->hasMany(99, 100));
    }

    public function testHasManyWithNoArgumentsReturnsEmptyArray(): void
    {
        $index = new Index($this->dbPath);
        $this->assertSame([], $index->hasMany());
    }

    public function testHasManyPreservesInputOrder(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 5, 'title' => 'sedan'],
            ['id' => 1, 'title' => 'coupe'],
            ['id' => 3, 'title' => 'suv'],
        ]);

        // Keys must follow the input order [5, 3, 1], not ascending DB order.
        $this->assertSame([5 => true, 3 => true, 1 => true], $index->hasMany(5, 3, 1));
    }

    public function testHasManyReturnsFalseForDeletedId(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'sedan'],
            ['id' => 2, 'title' => 'coupe'],
        ]);
        $index->delete(2);

        $this->assertSame([1 => true, 2 => false], $index->hasMany(1, 2));
    }

    // --- search (fuzzy) ---

    public function testSearchFuzzyMatchesTypo(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'Mercedes Benz', 'body' => 'luxury car']]);

        $result = $index->search('mercdes');
        $this->assertContains(1, $result->getIds());
    }

    public function testSearchFuzzyReturnsMatch(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'Volkswagen Golf']]);

        $this->assertContains(1, $index->search('volksagen')->getIds());
    }

    public function testSearchFuzzyNoMatchReturnsEmpty(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'sedan']]);

        $result = $index->search('xqzpwk');
        $this->assertSame([], $result->getIds());
        $this->assertSame(0, $result->totalHits);
    }

    public function testFuzzyMinWordLengthGateBlocksShortWords(): void
    {
        // Default minWordSizeForOneTypo = 5. 'sedn' is 4 codepoints — gate blocks the fallback.
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'sedan']]);

        $this->assertEmpty($index->search('sedn', new SearchOptions(asYouType: false))->getIds());
    }

    public function testFuzzyMinWordLengthGateAllowsLongWords(): void
    {
        // 'sedaan' is 6 codepoints — above the default gate; Levenshtein fires and matches.
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'sedan']]);

        $this->assertContains(1, $index->search('sedaan', new SearchOptions(asYouType: false))->getIds());
    }

    public function testMinWordSizeForOneTypoConfigurable(): void
    {
        // With minWordSizeForOneTypo=3, even 'sedn' (4 chars) triggers the fuzzy fallback.
        // 'sedn' shares the 'sed' prefix with 'sedan' (required by fuzzyPrefixLength=3)
        // and is at Levenshtein distance=1 → matched by the 5–8 char tier (1 typo allowed).
        $config = new Config(typoTolerance: new TypoTolerance(minWordSizeForOneTypo: 3));
        $index  = new Index($this->dbPath, config: $config);
        $index->insert([['id' => 1, 'title' => 'sedan']]);

        $this->assertContains(1, $index->search('sedn', new SearchOptions(asYouType: false))->getIds());
    }

    public function testSwappedLettersCountAsOneTypo(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'casual shirt'], ['id' => 2, 'title' => 'formal shirt']]);

        $this->assertSame([1], $index->search('casaul', new SearchOptions(asYouType: false))->getIds());
    }

    /** @param list<int> $expected */
    private function assertTypoMatch(
        TypoTolerance $typo,
        string $query,
        array $expected,
        string $title = 'sedan',
    ): void {
        $index = new Index($this->dbPath, force: true, config: new Config(typoTolerance: $typo));
        $index->insert([['id' => 1, 'title' => $title]]);
        $result = $index->search($query, new SearchOptions(asYouType: false));

        $this->assertSame($expected, $result->getIds(), $query);
    }

    public function testTypoToleranceWordSizes(): void
    {
        $this->assertTypoMatch(new TypoTolerance(), 'sedn', []);
        $this->assertTypoMatch(new TypoTolerance(minWordSizeForOneTypo: 4), 'sedn', [1]);
        // 'seddaan' is two typos away: only allowed from minWordSizeForTwoTypos (7 codepoints here).
        $this->assertTypoMatch(new TypoTolerance(), 'seddaan', []);
        $this->assertTypoMatch(new TypoTolerance(minWordSizeForTwoTypos: 7), 'seddaan', [1]);
        $this->assertTypoMatch(new TypoTolerance(minWordSizeForTwoTypos: 8), 'seddaan', []);
    }

    public function testTypoToleranceCanBeDisabled(): void
    {
        $this->assertTypoMatch(new TypoTolerance(), 'sedaan', [1]);
        $this->assertTypoMatch(new TypoTolerance(enabled: false), 'sedaan', []);
        // Exact and prefix matching are unaffected.
        $this->assertTypoMatch(new TypoTolerance(enabled: false), 'sedan', [1]);
    }

    public function testTypoToleranceDisableOnNumbers(): void
    {
        $this->assertTypoMatch(new TypoTolerance(), 'fz04218', [1], 'fz04217');
        $this->assertTypoMatch(new TypoTolerance(disableOnNumbers: true), 'fz04218', [], 'fz04217');
        $this->assertTypoMatch(new TypoTolerance(disableOnNumbers: true), 'fz04217', [1], 'fz04217');
        $this->assertTypoMatch(new TypoTolerance(disableOnNumbers: true), 'sedaan', [1]);
    }

    public function testTypoToleranceDisableOnWords(): void
    {
        $this->assertTypoMatch(new TypoTolerance(disableOnWords: ['Sedaan']), 'sedaan', []);
        $this->assertTypoMatch(new TypoTolerance(disableOnWords: ['Sedaan']), 'seddan', [1]);
    }

    public function testTypoToleranceDisableOnWordsIsStemmed(): void
    {
        $config = new Config(typoTolerance: new TypoTolerance(disableOnWords: ['Shirtz']));
        $index  = new Index($this->dbPath, config: $config, schema: new SchemaConfig(stemmer: EnglishStemmer::class));
        $index->insert([['id' => 1, 'title' => 'shirts']]);

        // 'shirtzs' stems to the listed 'shirtz', so it gets no typo either.
        $this->assertSame([], $index->search('shirtz', new SearchOptions(asYouType: false))->getIds());
        $this->assertSame([], $index->search('shirtzs', new SearchOptions(asYouType: false))->getIds());
        $this->assertSame([1], $index->search('shirst', new SearchOptions(asYouType: false))->getIds());
    }

    public function testTypoMatchIsFoundBehindMoreFrequentTermsWithTheSamePrefix(): void
    {
        // The candidates sharing the prefix used to be cut to fuzzyMaxExpansions by hit count
        // before the distance check, so frequent but distant terms crowded out the right one.
        $index = new Index($this->dbPath, config: new Config(fuzzyMaxExpansions: 2));
        $index->insert([
            ['id' => 1, 'title' => 'sedxx sedxx sedxx'],
            ['id' => 2, 'title' => 'sedyy sedyy sedyy'],
            ['id' => 3, 'title' => 'sedzz sedzz'],
            ['id' => 4, 'title' => 'sedan'],
        ]);

        $this->assertSame([4], $index->search('sedaan', new SearchOptions(asYouType: false))->getIds());
    }

    public function testTypoMatchesAreCappedAfterRankingByDistance(): void
    {
        $index = new Index($this->dbPath, config: new Config(fuzzyMaxExpansions: 1));
        $index->insert([
            ['id' => 1, 'title' => 'sedans sedans sedans'],
            ['id' => 2, 'title' => 'sedan'],
        ]);

        // 'sedam' is one typo from 'sedan' and two from the more frequent 'sedans'.
        $this->assertSame([2], $index->search('sedam', new SearchOptions(asYouType: false))->getIds());
    }

    public function testEquallyCloseTypoMatchesKeepTheMoreFrequentWordAtTheCap(): void
    {
        $index = new Index($this->dbPath, config: new Config(fuzzyMaxExpansions: 1));
        $index->insert([
            ['id' => 1, 'title' => 'shirts'],
            ['id' => 2, 'title' => 'shirts'],
            ['id' => 3, 'title' => 'shirks'],
        ]);

        // 'shirss' is one typo from both words; 'shirts' has more hits, though 'shirks' sorts first.
        $result = $index->search('shirss', new SearchOptions(asYouType: false));
        $this->assertEqualsCanonicalizing([1, 2], $result->getIds());
    }

    /** @return iterable<string, array{0: int, 1: int}> */
    public static function invalidTypoWordSizes(): iterable
    {
        yield 'negative' => [-1, 9];
        yield 'one above two' => [6, 5];
        yield 'above 255' => [5, 256];
    }

    #[DataProvider('invalidTypoWordSizes')]
    public function testTypoToleranceRejectsInvalidWordSizes(int $one, int $two): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new TypoTolerance(minWordSizeForOneTypo: $one, minWordSizeForTwoTypos: $two);
    }

    public function testFuzzyAutoTierShortWordCappedAtOneTypo(): void
    {
        // 'seddaan' (7 chars) is distance=2 from 'sedan'. Words < 9 codepoints are capped at
        // 1 typo, so this must NOT match.
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'sedan']]);

        $this->assertNotContains(1, $index->search('seddaan')->getIds());
    }

    public function testFuzzyAutoTierLongWordAllowsTwoTypos(): void
    {
        // 'volkswaagen' (11 chars) is distance=2 from 'volkswagen'. Words ≥ 9 codepoints allow
        // 2 typos, so this MUST match. 'volkswaagen' starts with 'vol' (prefix ✓).
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'volkswaagen']]);

        $this->assertContains(1, $index->search('volkswagen')->getIds());
    }

    public function testFuzzySearchCloserMatchRanksFirst(): void
    {
        $index = new Index($this->dbPath);
        // Query 'volkswage' (9 chars) → effective distance=2; 'volkswagen' is d=1, 'volkswaagen' is d=2.
        // Both share the 'vol' prefix required by fuzzyPrefixLength=3.
        $index->insert([
            ['id' => 1, 'title' => 'volkswagen'],   // distance=1 from query
            ['id' => 2, 'title' => 'volkswaagen'],  // distance=2 from query
        ]);

        $result = $index->search('volkswage', new SearchOptions(asYouType: false));

        $this->assertContains(1, $result->getIds());
        $this->assertContains(2, $result->getIds());
        $pos = array_flip($result->getIds());
        $this->assertLessThan($pos[2], $pos[1]);
    }

    public function testSearchFuzzySecondaryOrderByPopularity(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'drake drake drake drake drake'], // 5 hits — high num_hits
            ['id' => 2, 'title' => 'draka'],                        // 1 hit — low num_hits
        ]);
        // 'drako' is NOT a prefix of 'drake' or 'draka', so the prefix lookup finds nothing
        // and the fuzzy Levenshtein path kicks in. Both 'drake' (d=1) and 'draka' (d=1)
        // are at the same edit distance from 'drako', so the secondary sort by num_hits
        // decides order: DESC → 'drake' first (5 hits), ASC (mutant) → 'draka' first (1 hit).
        $result = $index->search('drako');
        $this->assertSame(1, $result->getIds()[0]);
    }

    // --- searchBoolean ---

    public function testSearchBooleanAnd(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'sedan coupe'],
            ['id' => 2, 'title' => 'sedan only'],
            ['id' => 3, 'title' => 'coupe only'],
        ]);

        $result = $index->searchBoolean('sedan coupe');
        $this->assertContains(1, $result->getIds());
        $this->assertNotContains(2, $result->getIds());
        $this->assertNotContains(3, $result->getIds());
    }

    public function testSearchBooleanOr(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'sedan car'],
            ['id' => 2, 'title' => 'suv truck'],
            ['id' => 3, 'title' => 'coupe sports'],
        ]);

        $result = $index->searchBoolean('sedan or suv');
        $this->assertContains(1, $result->getIds());
        $this->assertContains(2, $result->getIds());
        $this->assertNotContains(3, $result->getIds());
    }

    public function testSearchBooleanNot(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'bmw sedan'],
            ['id' => 2, 'title' => 'audi sedan'],
        ]);

        $result = $index->searchBoolean('sedan -bmw');
        $this->assertContains(2, $result->getIds());
        $this->assertNotContains(1, $result->getIds());
    }

    public function testSearchBooleanNotRespectsAsYouTypePrefix(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'mercedes sedan'],
            ['id' => 2, 'title' => 'audi sedan'],
        ]);

        // Both docs match 'sedan', but doc 1 must be excluded because
        // 'mercedes' starts with 'merc' and asYouType prefix NOT is enabled.
        $result = $index->searchBoolean('sedan -merc');
        $this->assertContains(2, $result->getIds());
        $this->assertNotContains(1, $result->getIds());

        // Without asYouType the negated last word is exact: no document holds 'merc'.
        $exact = $index->searchBoolean('sedan -merc', new SearchOptions(asYouType: false));
        $this->assertEqualsCanonicalizing([1, 2], $exact->getIds());
    }

    public function testSearchBooleanAndLastTermPrefixMatches(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'bmw sedan'],
            ['id' => 2, 'title' => 'bmw coupe'],
            ['id' => 3, 'title' => 'audi sedan'],
        ]);

        $result = $index->searchBoolean('bmw sed');
        $this->assertContains(1, $result->getIds());
        $this->assertNotContains(2, $result->getIds());
        $this->assertNotContains(3, $result->getIds());
    }

    public function testSearchBooleanOrLastTermPrefixMatches(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'bmw coupe'],
            ['id' => 2, 'title' => 'audi sedan'],
            ['id' => 3, 'title' => 'tesla electric'],
        ]);

        $result = $index->searchBoolean('bmw or sed');
        $this->assertContains(1, $result->getIds());
        $this->assertContains(2, $result->getIds());
        $this->assertNotContains(3, $result->getIds());
    }

    public function testSearchBooleanAsYouTypeDisabledNoPartialMatch(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'bmw sedan'],
            ['id' => 2, 'title' => 'audi coupe'],
        ]);

        $result = $index->searchBoolean('bmw sed', new SearchOptions(asYouType: false));
        $this->assertEmpty($result->getIds());
    }

    public function testSearchBooleanOnlyLastTermIsPrefixExpanded(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'sedan coupe'],
            ['id' => 2, 'title' => 'sedan hatchback'],
        ]);

        // 'sed' should NOT expand 'sedan' for the first AND term;
        // 'cou' should expand 'coupe' only for the last term.
        $result = $index->searchBoolean('sed cou');
        // 'sed' is not the last term so it must match exactly — no doc has 'sed' literally.
        $this->assertEmpty($result->getIds());
    }

    public function testSearchBooleanSingleTermAsYouTypePrefix(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'sedan'],
            ['id' => 2, 'title' => 'coupe'],
        ]);

        // A single-term boolean query: the term is at postfix index 0.
        // The loop that finds lastTerm must reach index 0 or prefix expansion breaks.
        $result = $index->searchBoolean('sed');
        $this->assertContains(1, $result->getIds());
        $this->assertNotContains(2, $result->getIds());
    }

    public function testSearchBooleanAndMissingTermReturnsEmpty(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'sedan']]);

        $result = $index->searchBoolean('sedan helicopter');
        $this->assertSame([], $result->getIds());
    }

    public function testSearchBooleanHitsExceedsNumOfResults(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'sedan'],
            ['id' => 2, 'title' => 'sedan'],
            ['id' => 3, 'title' => 'sedan'],
        ]);

        $result = $index->searchBoolean('sedan', new SearchOptions(limit: 2));
        $this->assertCount(2, $result->getIds());
        $this->assertSame(3, $result->totalHits);
    }

    public function testSearchBooleanMultipleNots(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'bmw sedan'],
            ['id' => 2, 'title' => 'audi sedan'],
            ['id' => 3, 'title' => 'tesla sedan'],
        ]);

        $result = $index->searchBoolean('sedan -bmw -audi');
        $this->assertContains(3, $result->getIds());
        $this->assertNotContains(1, $result->getIds());
        $this->assertNotContains(2, $result->getIds());
    }

    /**
     * A negated word in more than candidatesPerWord documents still removes every document containing it,
     * not only its first candidatesPerWord (those with the most hits).
     */
    public function testSearchBooleanNotRemovesEveryDocumentWithACutWord(): void
    {
        $index = new Index($this->dbPath);
        $docs  = [];
        for ($id = 1; $id <= 10; $id++) {
            $docs[] = ['id' => $id, 'title' => 'tee tee tee blue'];
        }
        $index->insert([
            ...$docs,
            ['id' => 11, 'title' => 'red tee'],
            ['id' => 12, 'title' => 'red tee blue'],
            ['id' => 13, 'title' => 'red blue'],
            ['id' => 14, 'title' => 'red'],
        ]);
        $capped  = new Index($this->dbPath, config: new Config(
            limits: new Limits(candidatesPerWord: 5),
        ), readonly: true);
        $options = new SearchOptions(asYouType: false);

        $result = $capped->searchBoolean('red -tee', $options);
        $this->assertSame([13, 14], self::sorted($result->getIds()));
        $this->assertSame(2, $result->totalHits);
        $this->assertTrue($result->exhaustive);

        $this->assertSame([13, 14], self::sorted($capped->searchBoolean('-tee red', $options)->getIds()));
        $this->assertSame([14], $capped->searchBoolean('red -tee -blue', $options)->getIds());
        $this->assertSame([13, 14], self::sorted($capped->searchBoolean('(red | blue) -tee', $options)->getIds()));
    }

    /**
     * A word in more documents than candidatesPerWord (and than the bucket read whole): every page up to
     * totalHits is full, no document is on two pages, and with a sort the pages follow one order.
     */
    public function testSearchPagesPastCutCandidatesComeFromTheResultSet(): void
    {
        $schema = new SchemaConfig(filterableAttributes: ['price', 'colour'], sortableAttributes: ['price']);
        $index  = new Index($this->dbPath, schema: $schema);
        $docs   = [];
        for ($id = 1; $id <= 60; $id++) {
            $docs[] = [
                'id'     => $id,
                'title'  => str_repeat('coat ', 1 + $id % 4) . "model {$id}",
                'price'  => $id % 17,
                'colour' => $id % 3 === 0 ? 'red' : 'blue',
            ];
        }
        $index->insert($docs);
        $capped = new Index($this->dbPath, config: new Config(
            limits: new Limits(candidatesPerWord: 5),
        ), readonly: true);

        foreach (
            [
                [[], [], 60],
                [['price:desc'], [], 60],
                [[], ['colour' => 'blue'], 40],
                [['price:asc'], ['colour' => 'blue'], 40],
            ] as [$sort, $filter, $expected]
        ) {
            $seen   = [];
            $prices = [];
            for ($offset = 0; $offset < $expected; $offset += 7) {
                $result = $capped->search('coat', new SearchOptions(
                    asYouType: false,
                    limit: 7,
                    offset: $offset,
                    sort: $sort,
                    filter: $filter,
                ));
                $this->assertSame($expected, $result->totalHits);
                $this->assertFalse($result->exhaustive);
                $this->assertCount(min(7, $expected - $offset), $result->hits, "offset {$offset}");
                foreach ($result->hits as $hit) {
                    /** @var array{id: int, price: int} $hit */
                    $seen[]   = $hit['id'];
                    $prices[] = $hit['price'];
                }
            }
            $this->assertSame($seen, array_values(array_unique($seen)));
            $this->assertCount($expected, $seen);
            if ($sort !== []) {
                $ordered = $prices;
                $sort === ['price:desc'] ? rsort($ordered) : sort($ordered);
                $this->assertSame($ordered, $prices);
            }
        }
    }

    /**
     * A negated phrase whose rarest word is rare next to the searched word is excluded by a
     * list of its documents; the total, the facet counts and the documents returned are the
     * uncapped search's, in search() and searchBoolean().
     */
    public function testCappedSearchExcludesANegatedPhraseListedFromItsRarestWord(): void
    {
        $schema = new SchemaConfig(filterableAttributes: ['colour']);
        $index  = new Index($this->dbPath, schema: $schema);
        $docs   = [];
        for ($id = 1; $id <= 80; $id++) {
            $docs[] = [
                'id'     => $id,
                // "long sleeve" as a phrase in every 8th, both words apart in every 5th.
                'title'  => 'coat ' . match (true) {
                    $id % 8 === 0 => 'with long sleeve',
                    $id % 5 === 0 => 'sleeve not long',
                    default       => 'plain',
                } . " model {$id}",
                'colour' => $id % 3 === 0 ? 'red' : 'blue',
            ];
        }
        $index->insert($docs);
        $index->delete(16);
        $index->close();
        $options = new SearchOptions(asYouType: false, facets: ['colour'], limit: 80, attributesToRetrieve: []);

        $exact  = new Index($this->dbPath, config: new Config(limits: Limits::exact()), readonly: true);
        $capped = new Index($this->dbPath, config: new Config(
            limits: new Limits(candidatesPerWord: 4),
        ), readonly: true);
        foreach (['search' => 'coat -"long sleeve"', 'searchBoolean' => 'coat -"long sleeve"'] as $method => $query) {
            $expected = $exact->{$method}($query, $options);
            $result   = $capped->{$method}($query, $options);
            $this->assertInstanceOf(SearchResult::class, $expected);
            $this->assertInstanceOf(SearchResult::class, $result);
            $this->assertSame(70, $expected->totalHits, $method);   // 79 live, 9 with the phrase
            $this->assertSame(70, $result->totalHits, $method);
            $this->assertFalse($result->exhaustive, $method);
            if ($method === 'search') {
                $this->assertSame($expected->facetDistribution, $result->facetDistribution);
                $this->assertSame(self::sorted($expected->getIds()), self::sorted($result->getIds()));
            }
        }
    }

    /**
     * A filtered browse with few matches reads its total and its page together: every page
     * is the matches newest first with the exact total, also a page past the last match and
     * with a document deleted.
     *
     * @param array<string, string|list<string>|FacetRange|FacetExclude>|Filter $filter
     * @param \Closure(array<string, mixed>): bool                              $passes
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('sparseBrowseCases')]
    public function testSparseFilteredBrowsePagesNewestFirstWithExactTotal(array|Filter $filter, \Closure $passes): void
    {
        $schema = new SchemaConfig(filterableAttributes: ['colour', 'sizes', 'price', 'stock', 'id']);
        $index  = new Index($this->dbPath, schema: $schema);
        $docs   = [];
        for ($id = 1; $id <= 400; $id++) {
            $docs[] = [
                'id'     => $id,
                'title'  => "model {$id}",
                'colour' => ['red', 'blue', 'green', 'grey', 'white'][$id % 5],
                'sizes'  => $id % 20 === 0 ? ['big', 'wide'] : ['small'],
                'price'  => $id % 50,
                'stock'  => $id % 3 === 0 ? 'out' : 'in',
            ];
        }
        $index->insert($docs);
        $index->delete(350, 385);
        $expected = array_reverse(array_column(array_filter(
            $docs,
            fn(array $d): bool => $d['id'] !== 350 && $d['id'] !== 385 && $passes($d),
        ), 'id'));
        $this->assertGreaterThan(12, count($expected));
        $this->assertLessThan(60, count($expected));

        for ($offset = 0; $offset <= count($expected) + 5; $offset += 5) {
            $result = $index->search('', new SearchOptions(
                filter: $filter,
                limit: 5,
                offset: $offset,
                attributesToRetrieve: [],
            ));
            $this->assertSame(array_slice($expected, $offset, 5), $result->getIds(), "offset {$offset}");
            $this->assertSame(count($expected), $result->totalHits, "offset {$offset}");
        }
    }

    /**
     * @return array<string, array{
     *     0: array<string, string|list<string>|FacetRange|FacetExclude>|Filter,
     *     1: \Closure(array<string, mixed>): bool,
     * }>
     */
    public static function sparseBrowseCases(): array
    {
        $sizes = static fn(array $d): array => is_array($d['sizes']) ? $d['sizes'] : [];
        // One condition holds far more rows than the smallest, so they are not read into PHP.
        $recent = FacetRange::min(20.0);
        return [
            'two ranges' => [
                ['price' => FacetRange::between(5.0, 9.0), 'id' => $recent],
                static fn(array $d): bool => $d['price'] >= 5 && $d['price'] <= 9 && $d['id'] >= 20,
            ],
            'two ranges and an exclusion' => [
                ['price' => FacetRange::between(5.0, 9.0), 'id' => $recent, 'stock' => new FacetExclude('out')],
                static fn(array $d): bool => $d['price'] >= 5 && $d['price'] <= 9 && $d['id'] >= 20
                    && $d['stock'] !== 'out',
            ],
            // A document holds both listed values: once.
            'list on a multi-valued key and a range' => [
                ['sizes' => ['big', 'wide'], 'id' => $recent],
                static fn(array $d): bool => in_array('big', $sizes($d), true) && $d['id'] >= 20,
            ],
            'group and range' => [
                Filter::all(Filter::any(['sizes' => 'wide'], ['price' => '7']), ['id' => $recent]),
                static fn(array $d): bool => (in_array('wide', $sizes($d), true) || $d['price'] === 7)
                    && $d['id'] >= 20,
            ],
        ];
    }

    /**
     * A one-word search whose filter holds far fewer documents than the word ranks the
     * filtered matches themselves: the page is the uncapped ranking's, although none of the
     * word's best documents passes the filter.
     */
    public function testOneWordSearchRanksTheMatchesOfASelectiveFilter(): void
    {
        $schema = new SchemaConfig(filterableAttributes: ['colour']);
        $index  = new Index($this->dbPath, schema: $schema);
        $docs   = [];
        for ($id = 1; $id <= 240; $id++) {
            $rare   = $id % 20 === 0;
            $docs[] = [
                'id'     => $id,
                // Documents of the rare colour hold the word once, in texts of different lengths.
                'title'  => $rare
                    ? 'coat ' . str_repeat('model ', 1 + intdiv($id, 20) * 7 % 12)
                    : str_repeat('coat ', 3 + $id % 4) . 'model',
                'colour' => $rare ? 'red' : 'blue',
            ];
        }
        $index->insert($docs);
        $index->close();
        $options = new SearchOptions(
            asYouType: false,
            filter: ['colour' => 'red'],
            limit: 12,
            attributesToRetrieve: [],
        );

        $exact  = new Index($this->dbPath, config: new Config(limits: Limits::exact()), readonly: true);
        $capped = new Index($this->dbPath, config: new Config(
            limits: new Limits(candidatesPerWord: 3),
        ), readonly: true);
        $expected = $exact->search('coat', $options);
        $result   = $capped->search('coat', $options);

        $this->assertSame(12, $expected->totalHits);
        $this->assertSame(12, $result->totalHits);
        $this->assertFalse($result->exhaustive);
        // The three ranked documents are the best three of the matches; the rest follow newest first.
        $this->assertSame(array_slice($expected->getIds(), 0, 3), array_slice($result->getIds(), 0, 3));
        $this->assertSame(self::sorted($expected->getIds()), self::sorted($result->getIds()));
    }

    /**
     * The matches past the ranked candidates follow newest first (document ID descending),
     * whichever way they are listed: from a word's rows, from the merged rows of a prefix's
     * terms, or from a filter with fewer rows than the word (one value, a value list, a
     * group of values on two keys, a range), and every page reports the same exact total.
     *
     * @param array<string, string|list<string>|FacetRange>|Filter $filter
     * @param \Closure(array<string, mixed>): bool                 $passes
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('restOrderCases')]
    public function testMatchesPastCutCandidatesAreNewestFirst(
        string $query,
        bool $asYouType,
        array|Filter $filter,
        \Closure $passes,
    ): void {
        $schema = new SchemaConfig(filterableAttributes: ['colour', 'sizes', 'price']);
        $index  = new Index($this->dbPath, schema: $schema);
        $docs   = [];
        for ($id = 1; $id <= 90; $id++) {
            $docs[] = [
                'id'     => $id,
                'title'  => str_repeat($id % 5 === 0 ? 'coats ' : 'coat ', 1 + $id % 4) . "model {$id}",
                'colour' => $id % 4 === 0 ? 'red' : ($id % 9 === 0 ? 'green' : 'blue'),
                'sizes'  => $id % 5 === 0 ? ['big', 'wide'] : ['small'],
                'price'  => $id,
            ];
        }
        $index->insert($docs);
        $index->delete(84, 90);
        $capped = new Index($this->dbPath, config: new Config(
            limits: new Limits(candidatesPerWord: 3),
        ), readonly: true);

        $ids    = [];
        $totals = [];
        for ($offset = 0; $offset < 90; $offset += 10) {
            $result = $capped->search($query, new SearchOptions(
                asYouType: $asYouType,
                limit: 10,
                offset: $offset,
                filter: $filter,
                attributesToRetrieve: [],
            ));
            $ids      = [...$ids, ...$result->getIds()];
            $totals[] = $result->totalHits;
        }
        $matching = array_filter($docs, fn(array $d): bool => $d['id'] !== 84 && $d['id'] !== 90
            && $passes($d)
            && ($asYouType || !str_contains($d['title'], 'coats')));
        $this->assertSame(self::sorted(array_column($matching, 'id')), self::sorted($ids));
        $this->assertSame([count($matching)], array_values(array_unique($totals)));
        // The ranked candidates come first (at most 4 x candidatesPerWord are scored); the
        // rest is in descending document order.
        $rest     = array_slice($ids, 12);
        $expected = $rest;
        rsort($expected);
        $this->assertGreaterThan(2, count($rest));
        $this->assertSame($expected, $rest);
    }

    /**
     * @return array<string, array{
     *     0: string,
     *     1: bool,
     *     2: array<string, string|list<string>|FacetRange>|Filter,
     *     3: \Closure(array<string, mixed>): bool,
     * }>
     */
    public static function restOrderCases(): array
    {
        $sizes = static fn(array $d): array => is_array($d['sizes']) ? $d['sizes'] : [];
        return [
            'one term'              => ['coat', false, [], static fn(array $d): bool => true],
            'prefix of two terms'   => ['coa', true, [], static fn(array $d): bool => true],
            'word walk with filter' => [
                'coat',
                false,
                ['colour' => 'blue'],
                static fn(array $d): bool => $d['colour'] === 'blue',
            ],
            'listed from a value' => [
                'coat',
                false,
                ['colour' => 'red'],
                static fn(array $d): bool => $d['colour'] === 'red',
            ],
            'listed from a value list' => [
                'coat',
                false,
                ['colour' => ['red', 'green']],
                static fn(array $d): bool => $d['colour'] !== 'blue',
            ],
            // Both values of a document's key: the document comes once.
            'listed from a list on a multi-valued key' => [
                'coa',
                true,
                ['sizes' => ['big', 'wide']],
                static fn(array $d): bool => in_array('big', $sizes($d), true),
            ],
            // Documents 20, 40, … hold both values: once each.
            'listed from a group of values' => [
                'coa',
                true,
                Filter::any(['colour' => 'red'], ['sizes' => 'big']),
                static fn(array $d): bool => $d['colour'] === 'red' || in_array('big', $sizes($d), true),
            ],
            'listed from a group with a second condition' => [
                'coa',
                true,
                Filter::any(['colour' => 'red', 'sizes' => 'small'], ['sizes' => 'wide']),
                static fn(array $d): bool => ($d['colour'] === 'red' && in_array('small', $sizes($d), true))
                    || in_array('wide', $sizes($d), true),
            ],
            'word walk with a range' => [
                'coa',
                true,
                ['price' => FacetRange::between(30.0, 55.0)],
                static fn(array $d): bool => $d['price'] >= 30 && $d['price'] <= 55,
            ],
        ];
    }

    /**
     * A facet count over more matches than facetCountDocs counts the newest of them (highest
     * document IDs), the same documents whichever condition lists them; a browse whose
     * matches are listed from a range on a single-valued key ($rangeKey) counts those with
     * the lowest values of that key.
     *
     * @param array<string, string|list<string>|FacetRange|FacetExclude> $filter
     * @param list<string>                                                $facets
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('cappedFacetCases')]
    public function testFacetCountsAtTheCapCountTheNewestMatches(
        string $query,
        array $filter,
        array $facets,
        ?string $rangeKey = null,
    ): void {
        $schema = new SchemaConfig(
            filterableAttributes: ['price', 'stock', 'stars', 'colour', 'tags', 'brand'],
        );
        $index  = new Index($this->dbPath, schema: $schema);
        $docs   = [];
        for ($id = 1; $id <= 60; $id++) {
            $doc = [
                'id'    => $id,
                'title' => ($id % 4 === 0 ? 'widgets' : 'widget') . ' ' . ($id % 2 === 0 ? 'even' : 'odd'),
                'price' => $id,
                'stock' => $id,
                'stars' => $id % 5,
                'tags'  => $id % 3 === 0 ? ['a', 'b'] : [$id % 3 === 1 ? 'a' : 'c'],
                'brand' => 'brand' . $id % 7,
            ];
            if ($id % 10 !== 0) {
                $doc['colour'] = ['red', 'blue', 'green', 'green', 'blue', 'blue'][$id % 6];
            }
            $docs[$id] = $doc;
        }
        $index->insert(array_values($docs));
        $capped = new Index($this->dbPath, config: new Config(
            limits: new Limits(candidatesPerWord: 2, facetCountDocs: 6),
        ), readonly: true);

        $result = $capped->search($query, new SearchOptions(filter: $filter, facets: $facets, limit: 1));

        foreach ($facets as $facet) {
            $counted = array_filter($docs, function (array $doc) use ($query, $filter, $facet): bool {
                if ($query !== '' && !str_contains(self::heldValues($doc, 'title')[0], rtrim($query, 's'))) {
                    return false;
                }
                foreach ($filter as $key => $value) {
                    $own = $key === $facet && !$value instanceof FacetExclude;
                    if (!$own && !self::passesFilter($doc, $key, $value)) {
                        return false;
                    }
                }
                return true;
            });
            $this->assertGreaterThan(6, count($counted), $facet);
            krsort($counted);
            if ($rangeKey !== null) {
                // Listed from the range: lowest value first, then document ID.
                ksort($counted);
                $values = array_map(fn(array $doc): float => (float) self::heldValues($doc, $rangeKey)[0], $counted);
                array_multisort($values, SORT_ASC, SORT_NUMERIC, $counted);
            }
            $expected = [];
            foreach (array_slice($counted, 0, 6) as $doc) {
                foreach (self::heldValues($doc, $facet) as $value) {
                    $expected[$value] = ($expected[$value] ?? 0) + 1;
                }
            }
            ksort($expected);
            $this->assertSame($expected, $result->facetDistribution[$facet] ?? [], $facet);
            $this->assertContains($facet, $result->approximateFacets);
        }
    }

    /**
     * A document's values of a key, as text.
     *
     * @param  array<string, mixed> $doc
     * @return list<string>
     */
    private static function heldValues(array $doc, string $key): array
    {
        return array_map(
            fn(mixed $value): string => is_scalar($value) ? (string) $value : '',
            array_values((array) ($doc[$key] ?? [])),
        );
    }

    /**
     * @param array<string, mixed>                       $doc
     * @param string|list<string>|FacetRange|FacetExclude $value
     */
    private static function passesFilter(array $doc, string $key, string|array|FacetRange|FacetExclude $value): bool
    {
        $held = self::heldValues($doc, $key);
        if ($value instanceof FacetExclude) {
            return is_string($value->filter) && !in_array($value->filter, $held, true);
        }
        if ($value instanceof FacetRange) {
            return $held !== [] && (float) $held[0] >= $value->gte && (float) $held[0] <= $value->lte;
        }
        return array_intersect($held, (array) $value) !== [];
    }

    /**
     * @return array<string, array{
     *     0: string,
     *     1: array<string, string|list<string>|FacetRange|FacetExclude>,
     *     2: list<string>,
     *     3?: string,
     * }>
     */
    public static function cappedFacetCases(): array
    {
        return [
            'browse, wide range'                      => [
                '',
                ['price' => FacetRange::between(11, 50)],
                ['brand'],
                'price',
            ],
            'browse, narrow range'                    => [
                '',
                ['price' => FacetRange::between(1, 7)],
                ['brand'],
                'price',
            ],
            'browse, two ranges on the same docs'     => [
                '',
                ['price' => FacetRange::between(21, 35), 'stock' => FacetRange::between(21, 35)],
                ['brand'],
                'price',
            ],
            'browse, range over a few numbers'        => [
                '',
                ['stars' => FacetRange::between(1, 3)],
                ['brand'],
                'stars',
            ],
            'browse, one value'                       => ['', ['colour' => 'blue'], ['brand', 'tags']],
            'browse, value list'                      => ['', ['colour' => ['red', 'green']], ['brand']],
            'browse, list on a multi-valued key'      => ['', ['tags' => ['a', 'b']], ['brand']],
            'browse, own key counted over the others' => [
                '',
                ['colour' => 'red', 'price' => FacetRange::between(11, 50)],
                ['colour'],
                'price',
            ],
            'browse, exclusion next to a range'       => [
                '',
                ['price' => FacetRange::between(11, 50), 'colour' => new FacetExclude('red')],
                ['brand'],
                'price',
            ],
            'search, one term'                        => ['widget', [], ['brand']],
            'search, prefix of two terms'             => ['widg', [], ['brand', 'colour']],
            'search, word walk with a filter'         => ['widg', ['colour' => 'blue'], ['brand']],
            'search, listed from a filter'            => ['widg', ['colour' => 'red'], ['brand']],
            'search, own key over the word'           => ['widg', ['colour' => 'red'], ['colour']],
        ];
    }

    /**
     * @param  list<int> $ids
     * @return list<int>
     */
    private static function sorted(array $ids): array
    {
        sort($ids);
        return $ids;
    }

    public function testSearchBooleanNormalizesUnicodeUppercase(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'café']]);
        $result = $index->searchBoolean('CAFÉ', new SearchOptions(asYouType: false));
        $this->assertContains(1, $result->getIds());
    }

    public function testBooleanAndBindsTighterThanOr(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'sedan'],          // only sedan
            ['id' => 2, 'title' => 'coupe truck'],     // coupe AND truck
            ['id' => 3, 'title' => 'coupe'],           // only coupe
        ]);

        // "sedan or coupe truck" must parse as sedan OR (coupe AND truck).
        // Correct: matches 1 and 2; not 3 (coupe without truck).
        // With reversed precedence it would parse as (sedan OR coupe) AND truck — matching 2 only.
        $result = $index->searchBoolean('sedan or coupe truck', new SearchOptions(asYouType: false));
        $this->assertContains(1, $result->getIds());
        $this->assertContains(2, $result->getIds());
        $this->assertNotContains(3, $result->getIds());
    }

    public function testBooleanNotBindsTighterThanAnd(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'php laravel'],
            ['id' => 2, 'title' => 'php symfony'],
        ]);
        // 'php -laravel' → after lex: '|php&~laravel'.
        // Postfix (~ binds tighter than &): [php, laravel, ~, &, |].
        // If '~' priority raised to 4 the output is the same (still highest).
        // But '&' priority change OR default priority change could shift grouping.
        // This exercises both '&'(2) and '~'(3) precedence in one query.
        $result = $index->searchBoolean('php -laravel', new SearchOptions(asYouType: false));
        $this->assertContains(2, $result->getIds());    // php AND NOT laravel → doc2
        $this->assertNotContains(1, $result->getIds()); // doc1 has laravel → excluded
    }

    public function testBooleanExplicitAndWithParenthesisedOrOnRight(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'php laravel'],
            ['id' => 2, 'title' => 'php nodejs'],
            ['id' => 3, 'title' => 'golang'],
        ]);
        // 'php&(laravel or nodejs)' → postfix [php, laravel, nodejs, |, &, |].
        // At '&': right = resolved [laravel∪nodejs] array, not a lazy string.
        // Mutation L449: is_array(right) || isset(right['__not__']) → true → AND-NOT branch
        //   → array_diff(ids('php'), right['__not__']) where right['__not__'] is undefined
        //   → TypeError / wrong result.
        $result = $index->searchBoolean('php&(laravel or nodejs)', new SearchOptions(asYouType: false));
        $this->assertContains(1, $result->getIds());
        $this->assertContains(2, $result->getIds());
        $this->assertNotContains(3, $result->getIds());
    }

    public function testBooleanAndWithMaterializedOrResultIsIntersection(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'php laravel'],
            ['id' => 2, 'title' => 'php nodejs'],
            ['id' => 3, 'title' => 'laravel nodejs'],  // no php
        ]);

        // Postfix for '|php&(laravel or nodejs)': [php, laravel, nodejs, |, &, |].
        // At '&': right=[1,2,3] (laravel∪nodejs), left='php'.
        // Normal (&&): right has no '__not__' → AND → intersect(ids(php)=[1,2], [1,2,3]) = [1,2].
        // Mutation (||): is_array(right)=true → AND-NOT branch → array_diff(ids(php), right['__not__']).
        //   right['__not__'] is undefined → null → TypeError (fatal — kills the mutant).
        $result = $index->searchBoolean('php&(laravel or nodejs)', new SearchOptions(asYouType: false));
        $this->assertCount(2, $result->getIds());
        $this->assertContains(1, $result->getIds());
        $this->assertContains(2, $result->getIds());
        $this->assertNotContains(3, $result->getIds());
    }

    public function testBooleanSliceStartsAtIndexZero(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'sedan'],
            ['id' => 2, 'title' => 'sedan'],
            ['id' => 3, 'title' => 'sedan'],
        ]);
        // total=3 > numOfResults=2 → slice path.
        // Original: array_slice($docIds, 0, 2) → first two docs; doc 1 is included.
        // Mutation IncrementInteger: array_slice($docIds, 1, 2) → skips doc 1.
        $result = $index->searchBoolean('sedan', new SearchOptions(asYouType: false, limit: 2));
        $this->assertCount(2, $result->getIds());
        $this->assertSame(3, $result->totalHits);
        $this->assertContains(1, $result->getIds()); // first doc must survive the slice
    }

    public function testBooleanSearchLowercasesNonAsciiViaMultibyte(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'naïve']]);
        // mb_strtolower('NAÏVE') → 'naïve'. strtolower('NAÏVE') → 'naÏve' (Ï stays uppercase).
        // Without mb_, the mutated query 'naÏve' does not match 'naïve' in the wordlist.
        $result = $index->searchBoolean('NAÏVE', new SearchOptions(asYouType: false));
        $this->assertContains(1, $result->getIds());
    }

    public function testBooleanSearchStripsSpacesAroundParentheses(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'café'],
            ['id' => 2, 'title' => 'latté'],
        ]);
        // Mutation Coalesce: '$s ?? preg_replace(...)' evaluates to $s (string is never null)
        //   → preg_replace skipped → spaces around parens survive → str_replace converts them
        //   to spurious '&' operators inside the group → malformed postfix → empty result.
        $result = $index->searchBoolean('( café or latté )', new SearchOptions(asYouType: false));
        $this->assertContains(1, $result->getIds());
        $this->assertContains(2, $result->getIds());
    }

    public function testBooleanSearchFindsDocumentByUppercaseMultibyteQuery(): void
    {
        $index = new Index($this->dbPath);
        // Index the lowercase form; the query must be lowercased with mb_strtolower.
        // 'Ü' (U+00DC) is two bytes in UTF-8; strtolower leaves it unchanged.
        $index->insert([['id' => 1, 'title' => 'über']]);
        $result = $index->searchBoolean('ÜBER', new SearchOptions(asYouType: false));
        $this->assertContains(1, $result->getIds());
    }

    public function testBooleanGroupNotFollowedByNot(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'sedan coupe'],
            ['id' => 2, 'title' => 'sedan electric'],
            ['id' => 3, 'title' => 'coupe electric'],
            ['id' => 4, 'title' => 'suv'],
        ]);
        // '(sedan or coupe) -electric': the space between ')' and '-electric' must survive
        // the paren-strip step so str_replace can convert ' -' to '&~'.
        // Without the negative lookahead fix the space is consumed and '-electric' becomes
        // a literal word token rather than a NOT operator, returning docs 1–3 instead of 1.
        $result = $index->searchBoolean('(sedan or coupe) -electric', new SearchOptions(asYouType: false));
        $this->assertContains(1, $result->getIds());
        $this->assertNotContains(2, $result->getIds());
        $this->assertNotContains(3, $result->getIds());
        $this->assertNotContains(4, $result->getIds());
    }

    public function testBooleanGroupingConstrainsChainedAnd(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'alpha beta delta'],   // all three → should match
            ['id' => 2, 'title' => 'alpha gamma delta'],  // all three → should match
            ['id' => 3, 'title' => 'alpha beta'],          // missing delta → must be excluded
            ['id' => 4, 'title' => 'gamma delta'],         // missing alpha → must be excluded
        ]);
        // Query: alpha & (beta OR gamma) & delta
        // While_ mutation (L525) replaces the ')' pop-loop with while(false), leaving the '|'
        // operator inside the group on the stack. The resulting malformed postfix evaluates to
        // alpha ∪ (gamma ∩ delta) instead of alpha ∩ (beta ∪ gamma) ∩ delta, including doc 3.
        $result = $index->searchBoolean('alpha&(beta or gamma)&delta', new SearchOptions(asYouType: false));
        $this->assertCount(2, $result->getIds());
        $this->assertContains(1, $result->getIds());
        $this->assertContains(2, $result->getIds());
        $this->assertNotContains(3, $result->getIds());
        $this->assertNotContains(4, $result->getIds());
    }

    /** @return list<int> */
    private function booleanIds(Index $index, string $query): array
    {
        $ids = $index->searchBoolean($query, new SearchOptions(asYouType: false))->getIds();
        sort($ids);
        return $ids;
    }

    private function booleanFixture(): Index
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'shirt'],
            ['id' => 2, 'title' => 'jeans'],
            ['id' => 3, 'title' => 'shirt jeans'],
            ['id' => 4, 'title' => 'shirt blue'],
        ]);
        return $index;
    }

    public function testBooleanOperatorsWithSpacesWork(): void
    {
        $index = $this->booleanFixture();

        // Spaces around '|' and '&' used to become implicit ANDs, returning no results at all.
        $this->assertSame([1, 2, 3, 4], $this->booleanIds($index, 'shirt | jeans'));
        $this->assertSame([3], $this->booleanIds($index, 'shirt & jeans'));
        $this->assertSame([3], $this->booleanIds($index, 'shirt  jeans'));
        $this->assertSame([1, 4], $this->booleanIds($index, 'shirt ~ jeans'));
    }

    public function testBooleanIgnoresTrailingSpaceAndDanglingOperators(): void
    {
        $index = $this->booleanFixture();

        foreach (['shirt ', 'shirt |', 'shirt or', 'or shirt', '(shirt'] as $query) {
            $this->assertSame([1, 3, 4], $this->booleanIds($index, $query), $query);
        }
    }

    public function testBooleanNegationFirstSubtractsFromTheRest(): void
    {
        $index = $this->booleanFixture();

        $this->assertSame([1, 4], $this->booleanIds($index, '~jeans shirt'));
        $this->assertSame([1], $this->booleanIds($index, '-jeans -blue shirt'));
        $this->assertSame([1], $this->booleanIds($index, 'shirt ~(jeans | blue)'));
    }

    public function testBooleanBareNegationReturnsNothingInsteadOfFailing(): void
    {
        $index = $this->booleanFixture();

        // There is no "all documents" set to subtract from, so a lone negation matches nothing.
        $this->assertSame([], $this->booleanIds($index, '~jeans'));
        $this->assertSame([], $this->booleanIds($index, '~(shirt | jeans)'));
        $this->assertSame([1, 3, 4], $this->booleanIds($index, 'shirt | ~jeans'));
    }

    public function testBooleanPunctuationRunsDoNotEmptyTheResult(): void
    {
        $index = $this->booleanFixture();

        $this->assertSame([3], $this->booleanIds($index, 'shirt + jeans'));
        $this->assertSame([3], $this->booleanIds($index, 'shirt - jeans'));
    }

    public function testBooleanWordFollowedByGroupIsAnd(): void
    {
        $index = $this->booleanFixture();

        $this->assertSame([3, 4], $this->booleanIds($index, 'shirt (jeans | blue)'));
    }

    // --- inspectQuery ---

    public function testAStemmedPhraseKeepsTheGapOfItsStopWord(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(stemmer: PluralStemmer::class, stopWords: ['of']));
        $index->insert([['id' => 1, 'title' => 'banks of england'], ['id' => 2, 'title' => 'banks england']]);

        $this->assertSame([1], $index->search('"banks of england"')->getIds());
        $this->assertSame([2], $index->search('england -"bank of england"')->getIds());
        // The negated phrase's tokens as a list, without the stop word's gap.
        $negation = $index->inspectQuery('x -"bank of england"')->negations[0];
        $this->assertSame(['bank', 'england'], $negation['tokens']);
    }

    public function testStreamKeysAreTheDocumentIds(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 7, 'title' => 'a'], ['id' => 9, 'title' => 'b']]);

        $this->assertSame([7, 9], array_keys(iterator_to_array($index->stream(1), true)));
    }

    public function testInspectQueryReportsNegationsApartFromTheSearchedWords(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            stemmer: EnglishStemmer::class,
            stopWords: ['t', 'long', 'the'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'casual cotton shirt'],
            ['id' => 2, 'title' => 'formal shirt with long sleeves'],
        ]);

        $info = $index->inspectQuery('shirt -formal -"long sleeves" -zzzunknown -the t-shirt');

        // "t-shirt" is not a negation ("t" itself is a stop word).
        $this->assertSame(['shirt', 'shirt'], $info->filteredTokens);
        $this->assertSame(['shirt', 'shirt'], array_map(fn(QueryToken $t): string => $t->processed, $info->tokens));
        $this->assertSame([
            ['raw' => 'formal', 'tokens' => ['formal'], 'applied' => true],
            ['raw' => 'long sleeves', 'tokens' => ['sleev'], 'applied' => true],   // "long" is a stopword
            ['raw' => 'zzzunknown', 'tokens' => ['zzzunknown'], 'applied' => false],
            ['raw' => 'the', 'tokens' => ['the'], 'applied' => false],              // stopwords are not indexed
        ], $info->negations);
        // searchBoolean() keeps its own NOT: its postfix still covers the whole query.
        $this->assertContains('formal', $info->booleanPostfix);
        $this->assertSame([1], $index->search('shirt -formal')->getIds());
    }

    public function testInspectQueryWithoutNegationsHasNone(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 't-shirt']]);

        $this->assertSame([], $index->inspectQuery('t-shirt')->negations);
    }

    public function testInspectQueryEndingInAPhraseHasNoWordBeingTyped(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'red shirt']]);

        $isLast = fn(string $q): array => array_map(
            fn(QueryToken $t): bool => $t->isLast,
            $index->inspectQuery($q)->tokens,
        );
        $this->assertSame([false, false], $isLast('"red shirt"'));
        $this->assertSame([false, true], $isLast('red shi'));
    }

    public function testNewTermsOfAnUpdateAreCountedPerDocument(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'alpha'],
            ['id' => 2, 'title' => 'beta'],
            ['id' => 3, 'title' => 'gamma'],
        ]);
        $index->update([
            ['id' => 1, 'title' => 'alpha zeta zeta zeta'],
            ['id' => 2, 'title' => 'beta zeta'],
        ]);

        $token = $index->inspectQuery('zeta', false)->tokens[0];
        $this->assertSame(4, $token->numHits);
        $this->assertSame(2, $token->numDocs);
    }

    public function testInspectQueryRawTokensMatchTokenizer(): void
    {
        $index = new Index($this->dbPath);
        $result = $index->inspectQuery('Hello World');
        $this->assertSame(['hello', 'world'], $result->rawTokens);
    }

    public function testInspectQueryNoLanguageFilteredTokensEqualRaw(): void
    {
        $index = new Index($this->dbPath);
        $result = $index->inspectQuery('hello world');
        $this->assertSame($result->rawTokens, $result->filteredTokens);
        $this->assertFalse($result->stopwordsActive);
        $this->assertFalse($result->stemmerActive);
    }

    public function testInspectQueryStopwordsActiveWithStopWords(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(stopWords: ['the']));
        $this->assertTrue($index->inspectQuery('hello world')->stopwordsActive);
    }

    public function testInspectQueryStopwordsInactiveWithALanguageOnly(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(stemmer: EnglishStemmer::class));
        $this->assertFalse($index->inspectQuery('hello world')->stopwordsActive);
    }

    public function testInspectQueryStemmerActiveWhenLanguageSet(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(stemmer: EnglishStemmer::class));
        $result = $index->inspectQuery('hello world');
        $this->assertTrue($result->stemmerActive);
    }

    public function testInspectQueryFilteredTokensDropsStopwords(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(stemmer: EnglishStemmer::class, stopWords: ['the']));
        $result = $index->inspectQuery('the quick');
        $this->assertNotContains('the', $result->filteredTokens);
        $this->assertContains('the', $result->rawTokens);
    }

    public function testInspectQueryAllStrippedTrueWhenOnlyStopwords(): void
    {
        // Single-token all-stopword query: filterQueryTokens only strips when count > 1,
        // so use two stopwords to trigger the all-stripped fallback.
        $index = new Index($this->dbPath, schema: new SchemaConfig(stopWords: ['the', 'and']));
        $result = $index->inspectQuery('the and');
        $this->assertTrue($result->allStripped);
        // Fallback fires — filtered_tokens equals raw_tokens.
        $this->assertSame($result->rawTokens, $result->filteredTokens);
    }

    /** @return iterable<string, array{string, list<int>}> */
    public static function stopWordPhraseQueries(): iterable
    {
        yield 'stop word between'    => ['"bank of england"', [1, 3, 6]];
        yield 'none between'         => ['"bank england"', [2]];
        yield 'two between'          => ['"bank of the england"', [4]];
        yield 'leading stop word'    => ['"the bank england"', [2]];
        yield 'with a word'          => ['blue "bank of england"', [6]];
        yield 'negated'              => ['bank -"bank england"', [1, 3, 4, 5, 6]];
        yield 'negated with a gap'   => ['bank -"bank of england"', [2, 4, 5]];
    }

    /**
     * A stop word is not indexed but keeps its position: in a phrase it stands for any one
     * word, and a phrase without it does not match across it.
     *
     * @param list<int> $expected
     */
    #[DataProvider('stopWordPhraseQueries')]
    public function testStopWordKeepsItsPlaceInAPhrase(string $query, array $expected): void
    {
        foreach ([500, 1] as $candidatesPerWord) {
            $path = $this->dbPath . $candidatesPerWord;
            $index = new Index(
                $path,
                config: new Config(limits: new Limits(candidatesPerWord: $candidatesPerWord)),
                schema: new SchemaConfig(stopWords: ['of', 'the'], filterableAttributes: ['tag']),
            );
            $index->insert([
                ['id' => 1, 'title' => 'bank of england', 'tag' => 'a'],
                ['id' => 2, 'title' => 'bank england', 'tag' => 'b'],
                ['id' => 3, 'title' => 'bank the england', 'tag' => 'c'],
                ['id' => 4, 'title' => 'bank of the england', 'tag' => 'd'],
                ['id' => 5, 'title' => 'england bank', 'tag' => 'e'],
                ['id' => 6, 'title' => 'blue bank of england', 'tag' => 'f'],
            ]);
            $options = new SearchOptions(asYouType: false, limit: 1);
            $result  = $index->search($query, new SearchOptions(asYouType: false));
            $ids     = $result->getIds();
            sort($ids);
            $this->assertSame($expected, $ids, "search, candidatesPerWord {$candidatesPerWord}");
            // The exact total of a capped search counts in SQL (phrase conditions).
            $this->assertSame(count($expected), $index->search($query, $options)->totalHits);
            $tags = array_column(
                $index->facetSearch(new FacetSearchQuery('tag', q: $query, limit: 10))->facetHits,
                'value',
            );
            $this->assertSame(
                array_map(fn(int $id): string => 'abcdef'[$id - 1], $expected),
                $tags,
                'facetSearch',
            );
            // A boolean page comes from the candidates: compared where nothing is cut.
            if (!str_contains($query, '-') && $candidatesPerWord > 1) {
                $boolean = $index->searchBoolean($query, new SearchOptions(asYouType: false))->getIds();
                sort($boolean);
                $this->assertSame($expected, $boolean, 'searchBoolean');
            }
            $index->close();
            Index::remove($path);
        }
    }

    /** The phrase check over many positions per document (in PHP) keeps the gaps too. */
    public function testStopWordPhraseOverManyPositions(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(stopWords: ['of']));
        $repeat = fn(string $text): string => implode(' ', array_fill(0, 6, $text));
        $index->insert([
            ['id' => 1, 'title' => $repeat('bank river of england')],
            ['id' => 2, 'title' => $repeat('bank river england')],
            ['id' => 3, 'title' => $repeat('river blue of england')],
        ]);
        $this->assertSame([1], $index->search('"river of england"', new SearchOptions(asYouType: false))->getIds());
        $this->assertSame([2], $index->search('"river england"', new SearchOptions(asYouType: false))->getIds());
    }

    /** Proximity counts a stop word between two query words. */
    public function testProximityCountsAStopWord(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(stopWords: ['of']));
        $index->insert([
            ['id' => 1, 'title' => 'red of car'],
            ['id' => 2, 'title' => 'red car'],
        ]);
        $this->assertSame([2, 1], $index->search('red car', new SearchOptions(asYouType: false))->getIds());
    }

    /** @return iterable<string, array{string, list<int>}> */
    public static function booleanQuoteQueries(): iterable
    {
        yield 'negated phrase'       => ['bank -"blue bank"', [1, 3, 4]];
        yield 'tilde phrase'         => ['bank ~"blue bank"', [1, 3, 4]];
        yield 'phrase first'         => ['-"blue bank" bank', [1, 3, 4]];
        yield 'negated unknown word' => ['bank -"zzz bank"', [1, 2, 3, 4]];
        yield 'negated group'        => ['bank -(blue river)', [1, 2, 3, 4]];
        yield 'negated or group'     => ['bank -(blue | river)', [1]];
        yield 'only a negation'      => ['-"blue bank"', []];
        yield 'minus in a phrase'    => ['"blue -bank"', [2]];
        yield 'or in a phrase'       => ['"bank or england"', [1, 2]];
        yield 'bar in a phrase'      => ['"blue | bank"', [2]];
        yield 'quote pairs first'    => ['"bank -" england', [1, 2]];
    }

    /**
     * Quoted text in searchBoolean() is a phrase: a '-' or '~' before it excludes the phrase
     * (it used to require it), operators inside it are words, and a '-' before a group
     * negates the group.
     *
     * @param list<int> $expected
     */
    #[DataProvider('booleanQuoteQueries')]
    public function testBooleanSearchQuotedPhrases(string $query, array $expected): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'bank of england'],
            ['id' => 2, 'title' => 'blue bank of england'],
            ['id' => 3, 'title' => 'bank blue house'],
            ['id' => 4, 'title' => 'river bank'],
        ]);
        $ids = $index->searchBoolean($query, new SearchOptions(asYouType: false))->getIds();
        sort($ids);
        $this->assertSame($expected, $ids);
    }

    /** The exact total of a capped boolean search leaves the negated phrase's documents out too. */
    public function testBooleanNegatedPhraseCountsInTheExactTotal(): void
    {
        $index = new Index($this->dbPath, config: new Config(limits: new Limits(candidatesPerWord: 2)));
        $docs  = [];
        for ($id = 1; $id <= 12; $id++) {
            $docs[] = ['id' => $id, 'title' => $id % 3 === 0 ? 'blue bank' : 'bank blue'];
        }
        $index->insert($docs);
        $result = $index->searchBoolean('bank -"blue bank"', new SearchOptions(asYouType: false));
        $this->assertFalse($result->exhaustive);
        $this->assertSame(8, $result->totalHits);
    }

    /** A quote pair is taken whole before negations: '"a -" b' holds no negation. */
    public function testSearchNegationDoesNotStartInsideAQuotePair(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'bank of england'],
            ['id' => 2, 'title' => 'river bank'],
        ]);
        $this->assertSame([], $index->inspectQuery('"bank -" "england"')->negations);
        $this->assertSame([1], $index->search('"bank -" "england"')->getIds());
    }

    /** @return iterable<string, array{string, list<int>}> */
    public static function unclosedQuoteQueries(): iterable
    {
        yield 'whole query'   => ['"river bank', [3]];
        yield 'after a word'  => ['blue "bank of', [2]];
        yield 'one word'      => ['"rive', []];
        yield 'negated'       => ['bank -"river bank', [1, 2, 4]];
        yield 'after a pair'  => ['"blue bank" "of england', [2]];
        yield 'quote at end'  => ['blue "', [2, 5]];
    }

    /**
     * A quote left open makes a phrase of the rest of the query, the same as closing it at the
     * end: its words match exactly and in order, and none of them is the as-you-type prefix.
     *
     * @param list<int> $expected
     */
    #[DataProvider('unclosedQuoteQueries')]
    public function testUnclosedQuoteMakesAPhraseOfTheRest(string $query, array $expected): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(filterableAttributes: ['color']));
        $index->insert([
            ['id' => 1, 'title' => 'bank of england', 'color' => 'red'],
            ['id' => 2, 'title' => 'blue bank of england', 'color' => 'blue'],
            ['id' => 3, 'title' => 'river bank house', 'color' => 'green'],
            ['id' => 4, 'title' => 'bank river', 'color' => 'red'],
            ['id' => 5, 'title' => 'blue riverside', 'color' => 'blue'],
        ]);
        $ids = $index->search($query)->getIds();
        sort($ids);
        $this->assertSame($expected, $ids);
        $closed = $query . '"';
        $this->assertSame($index->search($closed)->getIds(), $index->search($query)->getIds());
        $this->assertSame($index->searchBoolean($closed)->getIds(), $index->searchBoolean($query)->getIds());
        $this->assertSame($index->inspectQuery($closed)->phraseGroups, $index->inspectQuery($query)->phraseGroups);
        $facets = fn(string $q): array => $index->facetSearch(new FacetSearchQuery('color', q: $q))->facetHits;
        $this->assertSame($facets($closed), $facets($query));
    }

    public function testUnclosedQuoteWordIsNotHighlightedAsAPrefix(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'blue river riverside']]);
        $hit = $index->search('blue "river', new SearchOptions(attributesToHighlight: ['title']))->getHit(0);
        $this->assertSame(
            ['title' => '<mark>blue</mark> <mark>river</mark> riverside'],
            $hit['_formatted'] ?? null,
        );
    }

    public function testBooleanStopWordsLeaveWholeGroupsAround(): void
    {
        // Removing a stop word rebuilds the expression around it: a negated group and the
        // two sides of an operator must keep every word they hold.
        $index = new Index($this->dbPath, schema: new SchemaConfig(stopWords: ['the']));
        $index->insert([
            ['id' => 1, 'title' => 'apple berry'],
            ['id' => 2, 'title' => 'apple cherry'],
            ['id' => 3, 'title' => 'apple date'],
            ['id' => 4, 'title' => 'berry date'],
        ]);
        $ids = fn(string $q): array => $index->searchBoolean($q, new SearchOptions(asYouType: false))->getIds();

        $this->assertEqualsCanonicalizing([3], $ids('apple & ~(berry | cherry) & the'));
        $this->assertEqualsCanonicalizing([1, 2, 3], $ids('apple & ~(the | berry cherry)'));
        $this->assertEqualsCanonicalizing([2, 3], $ids('(apple | the) & (date | cherry)'));
        $this->assertEqualsCanonicalizing([1, 2], $ids('apple & (berry | cherry) & the'));
    }

    /** @return iterable<string, array{string, list<int>, list<string>}> */
    public static function booleanStopWordQueries(): iterable
    {
        yield 'and'             => ['bank of england', [1, 2, 3], ['bank', 'england', '&']];
        yield 'leading'         => ['of england', [1, 2, 3, 4], ['england']];
        yield 'trailing'        => ['bank the', [1, 2, 3, 5], ['bank']];
        yield 'or'              => ['bank | of', [1, 2, 3, 5], ['bank']];
        yield 'negated'         => ['bank -of', [1, 2, 3, 5], ['bank']];
        yield 'group'           => ['(of | the) england', [1, 2, 3, 4], ['england']];
        yield 'typed prefix'    => ['ban of', [1, 2, 3, 5], ['ban']];
        yield 'only stop words' => ['of the', [], ['of', 'the', '&', '|']];
    }

    /**
     * A stop word is never indexed, so as a boolean operand it is left out like in search():
     * an AND with it takes its other side instead of matching nothing.
     *
     * @param list<int>    $expected
     * @param list<string> $postfix
     */
    #[DataProvider('booleanStopWordQueries')]
    public function testBooleanSearchLeavesStopWordsOut(string $query, array $expected, array $postfix): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(stopWords: ['of', 'the']));
        $index->insert([
            ['id' => 1, 'title' => 'bank of england'],
            ['id' => 2, 'title' => 'england bank'],
            ['id' => 3, 'title' => 'the bank england'],
            ['id' => 4, 'title' => 'england rose'],
            ['id' => 5, 'title' => 'river bank'],
        ]);
        $ids = $index->searchBoolean($query, new SearchOptions(asYouType: $query === 'ban of'))->getIds();
        sort($ids);
        $this->assertSame($expected, $ids);
        $this->assertSame($postfix, $index->inspectQuery($query)->booleanPostfix);
    }

    public function testInspectQueryAllStrippedFalseWithoutStopWords(): void
    {
        $index = new Index($this->dbPath);
        $result = $index->inspectQuery('the and');
        $this->assertFalse($result->allStripped);
    }

    public function testInspectQueryStemmerApplied(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(stemmer: EnglishStemmer::class));
        $result = $index->inspectQuery('running');
        // 'running' stems to 'run' in English Snowball
        $this->assertSame('run', $result->filteredTokens[0]);
    }

    public function testInspectQueryRawToProcessedMapping(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(stemmer: EnglishStemmer::class));
        $result = $index->inspectQuery('running');
        $this->assertSame('running', $result->tokens[0]->raw);
        $this->assertSame('run', $result->tokens[0]->processed);
    }

    public function testInspectQueryFoundTrueForIndexedTerm(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'body' => 'sedan']]);
        $result = $index->inspectQuery('sedan', asYouType: false);
        $this->assertTrue($result->tokens[0]->found);
        $this->assertGreaterThanOrEqual(1, $result->tokens[0]->numDocs);
        $this->assertGreaterThanOrEqual(1, $result->tokens[0]->numHits);
    }

    public function testInspectQueryFoundFalseForMissingTerm(): void
    {
        $index = new Index($this->dbPath);
        $result = $index->inspectQuery('zzznomatch', asYouType: false);
        $this->assertFalse($result->tokens[0]->found);
        $this->assertSame(MatchType::None, $result->tokens[0]->matchType);
        $this->assertSame(0, $result->tokens[0]->numDocs);
        $this->assertSame(0, $result->tokens[0]->numHits);
    }

    public function testInspectQueryMatchTypeExact(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'body' => 'sedan']]);
        $result = $index->inspectQuery('sedan', asYouType: false);
        $this->assertSame(MatchType::Exact, $result->tokens[0]->matchType);
    }

    public function testInspectQueryMatchTypePrefix(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'body' => 'sedan']]);
        $result = $index->inspectQuery('sed');
        $this->assertSame(MatchType::Prefix, $result->tokens[0]->matchType);
        $terms = array_column($result->tokens[0]->wordlistRows, 'term');
        $this->assertContains('sedan', $terms);
    }

    public function testInspectQueryMatchTypeFuzzy(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'body' => 'sedan']]);
        $result = $index->inspectQuery('sedaan', asYouType: false);
        $this->assertSame(MatchType::Fuzzy, $result->tokens[0]->matchType);
        $this->assertNotNull($result->tokens[0]->wordlistRows[0]['distance']);
    }

    public function testInspectQueryMatchTypeNoneWhenNoCandidate(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'body' => 'sedan']]);
        $result = $index->inspectQuery('zzznomatch', asYouType: false);
        $this->assertSame(MatchType::None, $result->tokens[0]->matchType);
    }

    public function testInspectQueryPrefixExpandsMultipleTerms(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'body' => 'sedan'],
            ['id' => 2, 'body' => 'sediment'],
        ]);
        $result = $index->inspectQuery('sed');
        $terms = array_column($result->tokens[0]->wordlistRows, 'term');
        $this->assertContains('sedan', $terms);
        $this->assertContains('sediment', $terms);
    }

    public function testInspectQueryIsLastOnlyTrueForFinalToken(): void
    {
        $index = new Index($this->dbPath);
        $result = $index->inspectQuery('fast sedan review');
        $this->assertFalse($result->tokens[0]->isLast);
        $this->assertFalse($result->tokens[1]->isLast);
        $this->assertTrue($result->tokens[2]->isLast);
    }

    public function testInspectQueryIndexInfoContainsDocumentCount(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'body' => 'sedan']]);
        $info = $index->inspectQuery('sedan');
        $this->assertSame(1, $info->totalDocuments);
        $this->assertGreaterThanOrEqual(0.0, $info->avgDocLength);
    }

    public function testInspectQueryBooleanPostfixAndOperator(): void
    {
        $index = new Index($this->dbPath);
        $result = $index->inspectQuery('php laravel');
        $this->assertContains('&', $result->booleanPostfix);
    }

    public function testInspectQueryBooleanPostfixOrOperator(): void
    {
        $index = new Index($this->dbPath);
        $result = $index->inspectQuery('php or laravel');
        $this->assertContains('|', $result->booleanPostfix);
    }

    public function testInspectQueryBooleanPostfixNotOperator(): void
    {
        $index = new Index($this->dbPath);
        $result = $index->inspectQuery('php -wordpress');
        $this->assertContains('~', $result->booleanPostfix);
    }

    public function testInspectQueryBooleanPostfixContainsOrForSingleTerm(): void
    {
        $index = new Index($this->dbPath);

        // Mutation ConcatOperandRemoval: toPostfix('php') → ['php'] — no '|'.
        // Original: toPostfix('|php') → ['php', '|'].
        $result = $index->inspectQuery('php');
        $this->assertContains('|', $result->booleanPostfix);
    }

    public function testInspectQueryEmptyPhraseReturnsEmptyLists(): void
    {
        $index = new Index($this->dbPath);
        $result = $index->inspectQuery('');
        $this->assertSame([], $result->rawTokens);
        $this->assertSame([], $result->filteredTokens);
        $this->assertSame([], $result->tokens);
    }

    public function testInspectQueryDoesNotChangeDocumentCount(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'body' => 'sedan']]);
        $before = $index->inspectQuery('sedan')->totalDocuments;
        $index->inspectQuery('sedan');
        $this->assertSame($before, $index->inspectQuery('sedan')->totalDocuments);
    }

    public function testInspectQueryWarmsWordlistCacheForSearch(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'body' => 'sedan']]);
        $index->inspectQuery('sedan', asYouType: false);
        // If cache is warm, search returns the same result without extra DB reads.
        $result = $index->search('sedan');
        $this->assertContains(1, $result->getIds());
    }

    public function testInspectQueryShortWordSkipsFuzzy(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'sedan']]);

        // 'sedn' is 4 codepoints — below minWordSizeForOneTypo=5.
        // Mutation TrueValue: gate removed → fuzzy fires → 'sedn' matches 'sedan' → 'fuzzy'.
        // Original: gate blocks → no match → 'none'.
        $result = $index->inspectQuery('sedn', asYouType: false);
        $this->assertSame(MatchType::None, $result->tokens[0]->matchType);
    }

    public function testInspectQueryExactMatchIsNotFuzzyType(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'sedan']]);

        // Exact wordlist hit has no 'distance' key → match_type must be 'exact', not 'fuzzy'.
        $result = $index->inspectQuery('sedan', asYouType: false);
        $this->assertSame(MatchType::Exact, $result->tokens[0]->matchType);
    }

    public function testInspectQueryWordlistRowsHaveExactKeys(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'sedan']]);

        $rows = $index->inspectQuery('sedan', asYouType: false)->tokens[0]->wordlistRows;
        $this->assertNotEmpty($rows);
        $this->assertSame('sedan', $rows[0]['term']);
    }

    public function testInspectQueryNumHitsAndNumDocsValues(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'sedan sedan']]);

        $token = $index->inspectQuery('sedan', asYouType: false)->tokens[0];
        $this->assertSame(2, $token->numHits);
        $this->assertSame(1, $token->numDocs);
    }

    // --- rebuild ---

    public function testRebuildReturnsIndex(): void
    {
        $index = new Index($this->dbPath);
        $index->close();

        $rebuilt = Index::rebuild($this->dbPath, function (Index $new): void {
            $new->insert([['id' => 1, 'title' => 'sedan']]);
        });

        $this->assertInstanceOf(Index::class, $rebuilt);
    }

    public function testRebuildNewContentIsSearchable(): void
    {
        $index = new Index($this->dbPath);
        $index->close();

        $rebuilt = Index::rebuild($this->dbPath, function (Index $new): void {
            $new->insert([['id' => 1, 'title' => 'sedan']]);
        });

        $this->assertContains(1, $rebuilt->search('sedan')->getIds());
    }

    public function testRebuildRemovesOldContent(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'old content']]);
        $index->close();

        $rebuilt = Index::rebuild($this->dbPath, function (Index $new): void {
            $new->insert([['id' => 2, 'title' => 'new content']]);
        });

        $this->assertEmpty($rebuilt->search('old')->getIds());
        $this->assertContains(2, $rebuilt->search('new')->getIds());
    }

    public function testRebuildLeavesOriginalIntactOnCallbackException(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'original']]);
        $index->close();

        try {
            Index::rebuild($this->dbPath, function (Index $new): void {
                $new->insert([['id' => 2, 'title' => 'partial']]);
                throw new \RuntimeException('simulated failure');
            });
        } catch (\RuntimeException) {
        }

        $surviving = new Index($this->dbPath);
        $this->assertContains(1, $surviving->search('original')->getIds());
        $this->assertEmpty($surviving->search('partial')->getIds());
    }

    public function testRebuildPropagatesCallbackException(): void
    {
        new Index($this->dbPath)->close();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('simulated failure');

        Index::rebuild($this->dbPath, function (): void {
            throw new \RuntimeException('simulated failure');
        });
    }

    public function testRebuildLeaksNoTempFileOnFailure(): void
    {
        new Index($this->dbPath)->close();

        try {
            Index::rebuild($this->dbPath, function (): void {
                throw new \RuntimeException('simulated failure');
            });
        } catch (\RuntimeException) {
        }

        $dir   = dirname($this->dbPath);
        $base  = basename($this->dbPath);
        $found = glob($dir . '/' . $base . '.tmp-*');
        $this->assertSame([], $found);
    }

    public function testRebuildPreservesLanguageFromExistingIndex(): void
    {
        new Index($this->dbPath, schema: new SchemaConfig(stemmer: EnglishStemmer::class))->close();

        $rebuilt = Index::rebuild($this->dbPath, function (Index $new): void {
            $new->insert([['id' => 1, 'title' => 'running']]);
        });

        $this->assertSame(EnglishStemmer::class, $rebuilt->stemmer);
    }

    public function testRebuildWorksWhenFileDoesNotExistYet(): void
    {
        $rebuilt = Index::rebuild($this->dbPath, function (Index $new): void {
            $new->insert([['id' => 1, 'title' => 'sedan']]);
        });

        $this->assertContains(1, $rebuilt->search('sedan')->getIds());
    }

    /**
     * Start a PHP child process holding a read-write Index on $path. Each line written to the
     * returned stdin pipe is one JSON document the child inserts; it answers "ok" per insert.
     *
     * It has to be another process: SQLite's file locks are per process, so a second
     * connection in this process would see itself as the only user of a -shm file and reset it.
     *
     * @return array{0: resource, 1: array<int, resource>}
     */
    private function startWriterProcess(string $path): array
    {
        if (!function_exists('proc_open') || PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('needs proc_open and POSIX file locks');
        }
        $script = sprintf(
            'require %s; $i = new Fuzor\Index(%s);'
            . ' while (($l = fgets(STDIN)) !== false) { $i->insert([json_decode($l, true)]); echo "ok\n"; }',
            var_export(dirname(__DIR__) . '/vendor/autoload.php', true),
            var_export($path, true),
        );
        $child = proc_open([PHP_BINARY, '-r', $script], [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($child);
        return [$child, $pipes];
    }

    /**
     * @param array<int, resource>    $pipes
     * @param array<string, mixed>    $doc
     */
    private function insertInWriterProcess(array $pipes, array $doc): void
    {
        fwrite($pipes[0], json_encode($doc) . "\n");
        $this->assertSame("ok\n", fgets($pipes[1]));
    }

    /**
     * @param resource             $child
     * @param array<int, resource> $pipes
     */
    private function stopWriterProcess($child, array $pipes): void
    {
        fclose($pipes[0]);
        fclose($pipes[1]);
        proc_close($child);
    }

    /**
     * Start $count PHP child processes running $code, each with $path set and Fuzor loaded.
     * They wait for one another, so that all reach $code at the same moment.
     *
     * @param  string $disable PHP functions the children do not have, comma-separated.
     * @return list<string> What each child printed, errors included.
     */
    private function runTogether(int $count, string $path, string $code, string $disable = ''): array
    {
        if (!function_exists('proc_open') || PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('needs proc_open and POSIX file locks');
        }
        $script = sprintf(
            'require %s; $path = %s;'
            . ' set_error_handler(function (int $level, string $message): bool {'
            . ' if ((error_reporting() & $level) === 0) { return false; }'
            . ' throw new ErrorException($message); });'
            . ' class_exists(Fuzor\Index::class); echo "ready\n"; fgets(STDIN);'
            . ' try { %s } catch (Throwable $e) { echo $e::class, ": ", $e->getMessage(); }',
            var_export(dirname(__DIR__) . '/vendor/autoload.php', true),
            var_export($path, true),
            $code,
        );
        $children = [];
        for ($i = 0; $i < $count; $i++) {
            $child = proc_open(
                [PHP_BINARY, '-d', "disable_functions={$disable}", '-r', $script, (string) ($i + 1)],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w']],
                $pipes,
            );
            $this->assertIsResource($child);
            $children[] = [$child, $pipes];
        }
        foreach ($children as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]));
        }
        foreach ($children as [, $pipes]) {
            fwrite($pipes[0], "go\n");
        }
        $output = [];
        foreach ($children as [$child, $pipes]) {
            $output[] = (string) stream_get_contents($pipes[1]);
            fclose($pipes[0]);
            fclose($pipes[1]);
            proc_close($child);
        }
        return $output;
    }

    /** @return list<string> Names of the files whose name starts with the index's. */
    private function indexFiles(): array
    {
        return array_map(basename(...), glob($this->dbPath . '*') ?: []);
    }

    public function testProcessesCreatingTheSameIndexAtOnceShareOneFile(): void
    {
        $code = '$i = new Fuzor\Index($path, schema: new Fuzor\SchemaConfig(filterableAttributes: ["brand"]));'
            . ' $i->insert([["id" => (int) $argv[1], "title" => "sedan", "brand" => "volvo"]]);'
            . ' $i->close(); echo "ok";';
        for ($round = 0; $round < 5; $round++) {
            $this->assertSame(array_fill(0, 6, 'ok'), $this->runTogether(6, $this->dbPath, $code));

            $index = new Index($this->dbPath);
            $this->assertSame(6, $index->count(), 'no process replaced the file of another');
            $this->assertCount(6, $index->search('sedan')->hits);
            $index->close();
            $this->assertFalse(is_link($this->dbPath));
            $this->assertSame([basename($this->dbPath)], $this->indexFiles());
            Index::remove($this->dbPath);
        }
    }

    public function testCreatingAnIndexAtOnceWithAnotherSchemaThrowsTheSchemaError(): void
    {
        $code = '$i = new Fuzor\Index($path, schema: new Fuzor\SchemaConfig(filterableAttributes: ["f" . $argv[1]]));'
            . ' echo "ok";';
        $output = $this->runTogether(4, $this->dbPath, $code);

        $failed = array_filter($output, static fn(string $line): bool => $line !== 'ok');
        $this->assertCount(3, $failed, implode("\n", $output));
        foreach ($failed as $line) {
            $this->assertStringContainsString('was created with another schema: filterableAttributes', $line);
        }
    }

    public function testWithoutHardLinksANewIndexIsPublishedBehindASymlink(): void
    {
        $code = '$i = new Fuzor\Index($path); $i->insert([["id" => (int) $argv[1], "title" => "sedan"]]); echo "ok";';
        $this->assertSame(array_fill(0, 4, 'ok'), $this->runTogether(4, $this->dbPath, $code, 'link'));

        $this->assertTrue(is_link($this->dbPath));
        $this->assertSame(4, new Index($this->dbPath)->count());
        $this->assertCount(1, glob($this->dbPath . '.v-????????') ?: []);
        $this->assertSame([], glob($this->dbPath . '.tmp-*'));
    }

    public function testWithoutAnyLinksANewIndexIsCreatedInPlace(): void
    {
        $code = '$i = new Fuzor\Index($path); $i->insert([["id" => 1, "title" => "sedan"]]); $i->close(); echo "ok";';
        $this->assertSame(['ok'], $this->runTogether(1, $this->dbPath, $code, 'link,symlink'));

        $this->assertSame([basename($this->dbPath)], $this->indexFiles());
        $this->assertSame([1], new Index($this->dbPath)->search('sedan')->getIds());
    }

    public function testAProcessKilledWhileCreatingLeavesNoFileAtThePath(): void
    {
        if (!function_exists('posix_kill')) {
            $this->markTestSkipped('needs ext-posix');
        }
        // The stemmer's id() is stored in the middle of the creation, between two tables.
        $code = 'final class KillingStemmer implements Fuzor\Stemmer {'
            . ' public function id(): string { posix_kill(getmypid(), 9); return "never"; }'
            . ' public function stem(string $word): string { return $word; } }'
            . ' new Fuzor\Index($path, schema: new Fuzor\SchemaConfig(stemmer: KillingStemmer::class)); echo "ok";';
        $this->assertSame([''], $this->runTogether(1, $this->dbPath, $code));

        $this->assertFileDoesNotExist($this->dbPath);
        $this->assertNotSame([], $this->indexFiles(), 'the process was killed after it began to write');
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'sedan']]);
        $this->assertSame([1], $index->search('sedan')->getIds());
        $index->close();
        $this->assertNotSame([], Index::cleanupTempFiles($this->dbPath, 0));
        $this->assertSame([basename($this->dbPath)], $this->indexFiles());
    }

    public function testANewIndexIgnoresTheWalOfADeletedOne(): void
    {
        $old = new Index($this->dbPath);
        $old->insert([['id' => 1, 'title' => 'sedan']]);
        $wal = (string) file_get_contents($this->dbPath . '-wal');
        $this->assertNotSame('', $wal);
        $old->close();
        unlink($this->dbPath);
        file_put_contents($this->dbPath . '-wal', $wal);

        $index = new Index($this->dbPath);
        $this->assertSame(0, $index->count());
        $index->insert([['id' => 2, 'title' => 'coupe']]);
        $this->assertSame([], $index->search('sedan')->getIds());
        $index->close();

        $this->assertSame([2], new Index($this->dbPath)->search('coupe')->getIds());
    }

    public function testANewIndexIsCreatedAtTheTargetOfADanglingLink(): void
    {
        $target = $this->dbPath . '.target';
        symlink(basename($target), $this->dbPath);

        new Index($this->dbPath)->insert([['id' => 1, 'title' => 'sedan']]);

        $this->assertTrue(is_link($this->dbPath));
        $this->assertFileExists($target);
        $this->assertSame([1], new Index($this->dbPath)->search('sedan')->getIds());
    }

    public function testRebuildIgnoresTheReplacedFilesWal(): void
    {
        new Index($this->dbPath)->close();
        // Another process's open writer keeps its commits in the -wal (no checkpoint before 1000 pages).
        [$child, $pipes] = $this->startWriterProcess($this->dbPath);
        try {
            $this->insertInWriterProcess($pipes, ['id' => 1, 'title' => 'old sedan']);
            $this->insertInWriterProcess($pipes, ['id' => 2, 'title' => 'old coupe']);

            Index::rebuild($this->dbPath, function (Index $new): void {
                $new->insert([['id' => 10, 'title' => 'new wagon']]);
            })->close();

            $fresh = new Index($this->dbPath, readonly: true);
            $this->assertSame(1, $fresh->count());
            $this->assertSame([10], $fresh->search('wagon')->getIds());
            $this->assertSame([], $fresh->search('sedan')->getIds());

            // A commit through the connection still open on the old file must not reach the new one.
            $this->insertInWriterProcess($pipes, ['id' => 3, 'title' => 'late hatchback']);
            $late = new Index($this->dbPath, readonly: true);
            $this->assertSame([], $late->search('hatchback')->getIds());
            $this->assertSame([10], $late->search('wagon')->getIds());
            $late->close();
            $fresh->close();
        } finally {
            $this->stopWriterProcess($child, $pipes);
        }
    }

    public function testSnapshotToIgnoresTheReplacedFilesWal(): void
    {
        $readPath = sys_get_temp_dir() . '/fuzor_snap_' . uniqid() . '.db';
        new Index($readPath)->close();
        // Another process with a read-write connection on the snapshot path and commits in its -wal.
        [$child, $pipes] = $this->startWriterProcess($readPath);
        try {
            $this->insertInWriterProcess($pipes, ['id' => 1, 'title' => 'old sedan']);

            $write = new Index($this->dbPath);
            $write->insert([['id' => 10, 'title' => 'new wagon']]);
            $write->snapshotTo($readPath);
            $write->close();

            // Commits through the old connection after the swap must not reach the snapshot.
            $this->insertInWriterProcess($pipes, ['id' => 2, 'title' => 'late coupe']);

            $read = new Index($readPath, readonly: true);
            $this->assertSame(1, $read->count());
            $this->assertSame([10], $read->search('wagon')->getIds());
            $this->assertSame([], $read->search('coupe')->getIds());
            $read->close();
        } finally {
            $this->stopWriterProcess($child, $pipes);
            self::removeIndexFiles($readPath);
        }
    }

    public function testRebuildPublishesAVersionBehindASymlink(): void
    {
        new Index($this->dbPath)->close();

        Index::rebuild($this->dbPath, function (Index $new): void {
            $new->insert([['id' => 1, 'title' => 'sedan']]);
        })->close();

        $this->assertTrue(is_link($this->dbPath));
        $target = (string) readlink($this->dbPath);
        $pattern = '/^' . preg_quote(basename($this->dbPath), '/') . '\.v-[0-9a-f]{8}$/';
        $this->assertMatchesRegularExpression($pattern, $target);

        // SQLite names the sidecars after the version, never after the link.
        $index = new Index($this->dbPath);
        $index->insert([['id' => 2, 'title' => 'coupe']]);
        $this->assertFileExists(dirname($this->dbPath) . '/' . $target . '-wal');
        $this->assertFileDoesNotExist($this->dbPath . '-wal');
        $index->close();
    }

    public function testPublishKeepsOnlyTheCurrentAndPreviousVersion(): void
    {
        $build = function (int $id): void {
            Index::rebuild($this->dbPath, function (Index $new) use ($id): void {
                $new->insert([['id' => $id, 'title' => 'sedan']]);
            })->close();
        };

        $build(1);
        $first = dirname($this->dbPath) . '/' . readlink($this->dbPath);
        $build(2);
        $second = dirname($this->dbPath) . '/' . readlink($this->dbPath);
        $this->assertFileExists($first, 'the previous version stays for connections still opening it');
        $build(3);

        $this->assertFileDoesNotExist($first);
        $this->assertFileExists($second);
        $this->assertCount(2, glob($this->dbPath . '.v-*[0-9a-f]') ?: []);
        $this->assertSame([3], new Index($this->dbPath)->search('sedan')->getIds());
    }

    public function testPublishRemovesSidecarsOfAPlainFileOnePublishLater(): void
    {
        $plain = new Index($this->dbPath);
        $plain->insert([['id' => 1, 'title' => 'sedan']]);

        Index::rebuild($this->dbPath, fn (Index $new) => $new->insert([['id' => 2, 'title' => 'sedan']]))->close();
        $this->assertFileExists($this->dbPath . '-wal', 'still in use by the open plain-file connection');

        $plain->close();
        Index::rebuild($this->dbPath, fn (Index $new) => $new->insert([['id' => 3, 'title' => 'sedan']]))->close();
        $this->assertFileDoesNotExist($this->dbPath . '-wal');
        $this->assertFileDoesNotExist($this->dbPath . '-shm');
    }

    public function testPublishNeverRemovesAVersionOfALiveBuild(): void
    {
        $other = $this->dbPath . '.v-0badc0de';
        $lock  = fopen($this->dbPath . '.tmp-0badc0de.lock', 'c');
        $this->assertNotFalse($lock);
        flock($lock, LOCK_EX);
        try {
            file_put_contents($other, 'another rebuild, between its rename and its symlink swap');
            Index::rebuild($this->dbPath, fn (Index $new) => $new->insert([['id' => 1, 'title' => 'a']]))->close();
            Index::rebuild($this->dbPath, fn (Index $new) => $new->insert([['id' => 2, 'title' => 'b']]))->close();
            $this->assertFileExists($other);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function testForceCreatePublishesAnEmptyVersion(): void
    {
        $plain = new Index($this->dbPath);
        $plain->insert([['id' => 1, 'title' => 'sedan']]);
        $plain->close();

        $forced = new Index($this->dbPath, force: true, schema: new SchemaConfig(stemmer: EnglishStemmer::class));
        $this->assertTrue(is_link($this->dbPath));
        $this->assertSame(0, $forced->count());
        $this->assertSame(EnglishStemmer::class, $forced->stemmer);
        $forced->insert([['id' => 2, 'title' => 'coupe']]);
        $forced->close();

        $rebuilt = Index::rebuild($this->dbPath);
        $this->assertSame([2], $rebuilt->search('coupe')->getIds());
        $this->assertSame([], $rebuilt->search('sedan')->getIds());
        $rebuilt->close();
    }

    public function testForceCreateIgnoresWritesToTheReplacedFile(): void
    {
        new Index($this->dbPath)->close();
        [$child, $pipes] = $this->startWriterProcess($this->dbPath);
        try {
            $this->insertInWriterProcess($pipes, ['id' => 1, 'title' => 'old sedan']);

            $forced = new Index($this->dbPath, force: true);
            $forced->insert([['id' => 10, 'title' => 'new wagon']]);

            // A commit through the connection still open on the old file must not reach the new one.
            $this->insertInWriterProcess($pipes, ['id' => 2, 'title' => 'late coupe']);

            $fresh = new Index($this->dbPath, readonly: true);
            $this->assertSame(1, $fresh->count());
            $this->assertSame([10], $fresh->search('wagon')->getIds());
            $this->assertSame([], $fresh->search('coupe')->getIds());
            $fresh->close();
            $forced->close();
        } finally {
            $this->stopWriterProcess($child, $pipes);
        }
    }

    public function testRebuildCountReflectsNewDocuments(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'a'], ['id' => 2, 'title' => 'b']]);
        $index->close();

        $rebuilt = Index::rebuild($this->dbPath, function (Index $new): void {
            $new->insert([['id' => 10, 'title' => 'only one']]);
        });

        $this->assertSame(1, $rebuilt->count());
    }

    // --- CJK / Thai n-grams (by script, no setting) ---

    public function testZhInsertAndSearchBigram(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig());
        $index->insert([['id' => 1, 'body' => '轿车测试']]);

        $this->assertContains(1, $index->search('轿车')->getIds());
    }

    public function testMixedScriptsNeedNoSettingAndKeepLatinPrefixes(): void
    {
        // A Japanese title next to an English description: each word is tokenised by its own
        // script, and the last Latin word is still typed as a prefix.
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => '東京タワー', 'body' => 'Observation tower in Tokyo'],
            ['id' => 2, 'title' => 'Eiffel', 'body' => 'Iron tower in Paris'],
        ]);

        $this->assertSame([1], $index->search('東京')->getIds());
        $this->assertSame([1], $index->search('tokyo obser')->getIds());
        $this->assertSame([1], $index->search('東京 tow')->getIds());
        $this->assertSame([2, 1], $index->search('tow')->getIds());
    }

    public function testZhSingleCharSearch(): void
    {
        // Unigrams are emitted at index time for zh so single-character searches work.
        $index = new Index($this->dbPath, schema: new SchemaConfig());
        $index->insert([['id' => 1, 'body' => '轿车测试']]);

        $this->assertContains(1, $index->search('车')->getIds());
    }

    public function testZhDoesNotMatchUnrelatedDocument(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig());
        $index->insert([
            ['id' => 1, 'body' => '轿车测试'],
            ['id' => 2, 'body' => '飞机起飞'],
        ]);

        $this->assertNotContains(2, $index->search('轿车')->getIds());
    }

    public function testJaInsertAndSearchBigram(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig());
        $index->insert([['id' => 1, 'body' => '東京タワー']]);

        $this->assertContains(1, $index->search('東京')->getIds());
    }

    public function testKoInsertAndSearchBigram(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig());
        $index->insert([['id' => 1, 'body' => '서울특별시']]);

        $this->assertContains(1, $index->search('서울')->getIds());
    }

    public function testThInsertAndSearchTrigram(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig());
        $index->insert([['id' => 1, 'body' => 'กรุงเทพมหานคร']]);

        // 'กรุงเท' is a trigram within the indexed text
        $this->assertContains(1, $index->search('กรุงเท')->getIds());
    }

    public function testZhBooleanSearch(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig());
        $index->insert([
            ['id' => 1, 'body' => '轿车测试'],
            ['id' => 2, 'body' => '飞机起飞'],
        ]);

        $result = $index->searchBoolean('轿车 -飞机');
        $this->assertContains(1, $result->getIds());
        $this->assertNotContains(2, $result->getIds());
    }

    public function testZhQueryTokensAreNgrammed(): void
    {
        // inspectQuery must show bigrams in filtered_tokens, not the raw full string.
        $index  = new Index($this->dbPath, schema: new SchemaConfig());
        $result = $index->inspectQuery('轿车');

        $this->assertContains('轿车', $result->filteredTokens);
        // Raw tokens show the output of the base tokenizer (whole string as one unit).
        $this->assertSame(['轿车'], $result->rawTokens);
    }

    public function testZhMixedQueryAsciiTokenPassthrough(): void
    {
        // ASCII tokens in a mixed query must not be ngrammed.
        $index = new Index($this->dbPath, schema: new SchemaConfig());
        $index->insert([
            ['id' => 1, 'body' => 'BMW 轿车'],
            ['id' => 2, 'body' => '轿车'],
        ]);

        // Both docs contain '轿车'; only doc 1 also contains 'bmw'.
        $result = $index->searchBoolean('bmw 轿车');
        $this->assertContains(1, $result->getIds());
        $this->assertNotContains(2, $result->getIds());
    }

    // --- positions ---

    public function testPositionsWritesCorrectRowCount(): void
    {
        $index = new Index($this->dbPath);
        // "city car" → 2 tokens → 2 position rows
        $index->insert([['id' => 1, 'title' => 'city car']]);
        $index->close();

        $pdo  = new \PDO('sqlite:' . $this->dbPath);
        $stmt = $pdo->query('SELECT COUNT(*) FROM positions WHERE doc_id = 1');
        $this->assertNotFalse($stmt);
        $count = (int) $stmt->fetchColumn();
        $this->assertSame(2, $count);
    }

    public function testStorePositionsRecordsCorrectPositionValues(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'city car review']]);

        $pdo  = new \PDO('sqlite:' . $this->dbPath);
        $stmt = $pdo->query(
            'SELECT w.term, p.position
             FROM positions p
             JOIN wordlist w ON w.id = p.term_id
             WHERE p.doc_id = 1
             ORDER BY p.position'
        );
        $this->assertNotFalse($stmt);
        $rows = $stmt->fetchAll(\PDO::FETCH_KEY_PAIR);

        // Positions are sequential: city=0, car=1, review=2
        $this->assertSame(0, $rows['city']);
        $this->assertSame(1, $rows['car']);
        $this->assertSame(2, $rows['review']);
    }

    public function testStorePositionsStartEachFieldInItsOwnSlot(): void
    {
        $index = new Index($this->dbPath);
        // title contributes tokens at 0, 1; body starts at its slot, 1 << 20
        $index->insert([['id' => 1, 'title' => 'city car', 'body' => 'fast sedan']]);

        $pdo  = new \PDO('sqlite:' . $this->dbPath);
        $stmt = $pdo->query(
            'SELECT w.term, p.position
             FROM positions p
             JOIN wordlist w ON w.id = p.term_id
             WHERE p.doc_id = 1
             ORDER BY p.position'
        );
        $this->assertNotFalse($stmt);
        $rows = $stmt->fetchAll(\PDO::FETCH_KEY_PAIR);

        $this->assertSame(0, $rows['city']);
        $this->assertSame(1, $rows['car']);
        $this->assertSame(1 << 20, $rows['fast']);
        $this->assertSame((1 << 20) + 1, $rows['sedan']);
    }

    #[DataProvider('replaceProvider')]
    public function testFieldHitsKeepOnlyTermsFoundInSeveralFields(string $method): void
    {
        $index = new Index($this->dbPath);
        $docs  = [
            ['id' => 1, 'title' => 'red car', 'body' => 'fast car'],
            ['id' => 2, 'title' => 'blue van', 'body' => 'slow'],
        ];
        // insert() takes the bulk path for two documents; update/upsert of one the single path.
        $index->insert($docs);
        self::replace($index, $method, [['id' => 2, 'title' => 'blue van van', 'body' => 'slow van']]);

        $pdo  = new \PDO('sqlite:' . $this->dbPath);
        $rows = function (string $sql) use ($pdo): array {
            $stmt = $pdo->query($sql);
            $this->assertNotFalse($stmt);
            return $stmt->fetchAll(\PDO::FETCH_NUM);
        };
        // "car" (doc 1) and "van" (doc 2) span both fields: field_id NULL, field_split set.
        // Every other term is in one field: field_id non-null, field_split null.
        $this->assertSame(
            ['car', 'van'],
            array_column(
                $rows('SELECT w.term FROM doclist d JOIN wordlist w ON w.id = d.term_id'
                    . ' WHERE d.field_id IS NULL ORDER BY 1'),
                0
            )
        );
        $this->assertSame(
            ['blue', 'fast', 'red', 'slow'],
            array_column(
                $rows('SELECT w.term FROM doclist d JOIN wordlist w ON w.id = d.term_id'
                    . ' WHERE d.field_id IS NOT NULL ORDER BY 1'),
                0
            )
        );
        $this->assertSame(
            [['blue', 'title'], ['car', '-'], ['fast', 'body'], ['red', 'title'], ['slow', 'body'], ['van', '-']],
            $rows("SELECT w.term, COALESCE(n.name, '-') FROM doclist d JOIN wordlist w ON w.id = d.term_id"
                . ' LEFT JOIN field_names n ON n.id = d.field_id ORDER BY 1'),
        );

        // Boosts read both: a title boost lifts the document with "van" twice in its title.
        $boosted = new Index($this->dbPath, config: new Config(fieldBoosts: ['title' => 5.0]));
        $this->assertSame([2], $boosted->search('van')->getIds());
        $this->assertSame([1], $boosted->search('red')->getIds());
    }

    public function testPhraseDoesNotJoinTheEndOfOneFieldToTheStartOfTheNext(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'city car', 'body' => 'fast sedan'],
            ['id' => 2, 'title' => 'a car fast on the road', 'body' => 'sedan'],
        ]);

        $this->assertSame([2], $index->search('"car fast"')->getIds());
        $this->assertSame([1], $index->search('"fast sedan"')->getIds());
    }

    public function testArrayFieldValuesAreSearchableElementByElement(): void
    {
        $index = new Index($this->dbPath);
        set_error_handler(static fn(int $no, string $message): never => throw new \ErrorException($message, 0, $no));
        try {
            $index->insert([
                ['id' => 1, 'title' => 'sedan', 'tags' => ['city car', 'fast', [], null, ['electric', ['blue']]]],
                ['id' => 2, 'title' => 'van', 'specs' => ['doors' => 5, 'seats' => ['front' => 2]]],
                ['id' => 3, 'title' => 'bike', 'notes' => (object) ['colour' => 'green']],
            ]);
        } finally {
            restore_error_handler();
        }

        $this->assertSame([1], $index->search('electric', new SearchOptions(asYouType: false))->getIds());
        $this->assertSame([1], $index->search('blue', new SearchOptions(asYouType: false))->getIds());
        $this->assertSame([2], $index->search('5')->getIds());
        $this->assertSame([3], $index->search('green')->getIds());
        $this->assertSame([], $index->search('array', new SearchOptions(asYouType: false))->getIds());
        // Elements are apart: a phrase does not join two of them.
        $this->assertSame([1], $index->search('"city car"')->getIds());
        $this->assertSame([], $index->search('"car fast"')->getIds());
    }

    public function testBoolFieldValuesIndexTheirName(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'sedan', 'used' => true],
            ['id' => 2, 'title' => 'van', 'used' => false],
            ['id' => 3, 'title' => 'bike', 'used' => [true]],
        ]);

        $exact = new SearchOptions(asYouType: false);
        $this->assertEqualsCanonicalizing([1, 3], $index->search('true', $exact)->getIds());
        $this->assertSame([2], $index->search('false', $exact)->getIds());
    }

    public function testUpdatingAnArrayFieldReplacesItsWords(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'sedan', 'tags' => ['red', 'fast']]]);
        $index->update([['id' => 1, 'title' => 'sedan', 'tags' => ['red', 'electric']]]);

        $this->assertSame([], $index->search('fast', new SearchOptions(asYouType: false))->getIds());
        $this->assertSame([1], $index->search('electric', new SearchOptions(asYouType: false))->getIds());
        $this->assertSame([1], $index->search('red', new SearchOptions(asYouType: false))->getIds());
    }

    public function testArrayElementsAreFartherApartForProximityThanWordsOfOneElement(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'tags' => ['red', 'car']],
            ['id' => 2, 'tags' => ['red car']],
        ]);

        // Same words and length: without proximity the doc ID would order them 1, 2.
        $this->assertSame([2, 1], $index->search('red car', new SearchOptions(asYouType: false))->getIds());
    }

    public function testArrayElementsGoThroughStripHtmlOneByOne(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(stripHtml: true));
        $index->insert([
            ['id' => 1, 'tags' => ['<p>red <b>car</b></p>', '<script>hidden</script>', '<i>fast</i>']],
        ]);

        $exact = new SearchOptions(asYouType: false);
        $this->assertSame([1], $index->search('"red car"', $exact)->getIds());
        $this->assertSame([1], $index->search('fast', $exact)->getIds());
        $this->assertSame([], $index->search('hidden', $exact)->getIds());
        $this->assertSame([], $index->search('"car fast"', $exact)->getIds());
    }

    public function testStringableArrayElementsIndexTheirString(): void
    {
        $element = new class () implements \Stringable {
            public function __toString(): string
            {
                return 'electric';
            }
        };
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'sedan', 'tags' => ['red', $element]]]);

        $this->assertSame([1], $index->search('electric', new SearchOptions(asYouType: false))->getIds());
    }

    public function testQuotedPhraseWordsAreExactEvenAsTheLastWord(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(filterableAttributes: ['brand']));
        $index->insert([
            ['id' => 1, 'title' => 'blue jeans', 'brand' => 'a'],
            ['id' => 2, 'title' => 'blue jeanswear', 'brand' => 'b'],
            ['id' => 3, 'title' => 'blue jeans and jeanswear', 'brand' => 'c'],
        ]);

        // As-you-type is on by default, but a closed phrase is never a prefix.
        $this->assertEqualsCanonicalizing([1, 3], $index->search('"blue jeans"')->getIds());
        $this->assertEqualsCanonicalizing([1, 3], $index->searchBoolean('"blue jeans"')->getIds());
        $brands = $index->facetSearch(new FacetSearchQuery(facetName: 'brand', q: '"blue jeans"'))->facetHits;
        $this->assertSame(['a', 'c'], array_column($brands, 'value'));
        $this->assertFalse($index->inspectQuery('"blue jeans"')->tokens[1]->isLast);
        // A word typed after the phrase is still a prefix; the phrase stays exact.
        $all = new SearchOptions(matchingStrategy: MatchingStrategy::All);
        $this->assertEqualsCanonicalizing([2, 3], $index->search('"blue" jeanswe', $all)->getIds());
        $this->assertSame([3], $index->search('"blue jeans" jeanswe', $all)->getIds());

        $highlighted = $index->search('"blue jeans"', new SearchOptions(
            filter: ['brand' => 'c'],
            attributesToHighlight: ['title'],
        ));
        $this->assertSame(
            '<mark>blue</mark> <mark>jeans</mark> and jeanswear',
            $this->formattedField($highlighted, 'title'),
        );
    }

    public function testAPhraseWithAWordNoDocumentHoldsMatchesNothing(): void
    {
        $docs = [
            ['id' => 1, 'title' => 'blue jeans shirt', 'brand' => 'a'],
            ['id' => 2, 'title' => 'blue shirt', 'brand' => 'b'],
            ['id' => 3, 'title' => 'blue shirt', 'brand' => 'c'],
        ];
        $schema = new SchemaConfig(filterableAttributes: ['brand']);
        $index  = new Index($this->dbPath, schema: $schema);
        $index->insert($docs);

        // "jaens" is in no document (phrase words have no typos), so no document holds the phrase,
        // and a phrase is never dropped from the query.
        $this->assertSame([], $index->search('"blue jaens"')->getIds());
        $this->assertSame(0, $index->search('shirt "blue jaens"')->totalHits);
        $brands = $index->facetSearch(new FacetSearchQuery(facetName: 'brand', q: '"blue jaens"'));
        $this->assertSame([], $brands->facetHits);
        // searchBoolean() applies phrases to the whole result, so it leaves such a phrase out.
        $this->assertEqualsCanonicalizing([1, 2, 3], $index->searchBoolean('"blue jaens" | shirt')->getIds());
        $index->close();

        // The same with the candidates cut at candidatesPerWord, where the total is counted in SQL.
        Index::remove($this->dbPath);
        $capped = new Index($this->dbPath, config: new Config(
            limits: new Limits(candidatesPerWord: 1),
        ), schema: $schema);
        $more   = array_map(fn(int $id): array => ['id' => $id, 'title' => 'blue shirt', 'brand' => 'd'], range(4, 9));
        $capped->insert([...$docs, ...$more]);
        $result = $capped->search('blue "shirt jaens"', new SearchOptions(facets: ['brand']));
        $this->assertFalse($result->exhaustive);
        $this->assertSame([], $result->getIds());
        $this->assertSame(0, $result->totalHits);
        $this->assertSame([], $result->facetDistribution);
    }

    public function testProximityRanksWordsInOneFieldAboveWordsSplitAcrossFields(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            // Both words in the body, next to each other, in a longer document (lower BM25).
            ['id' => 1, 'title' => 'listing', 'body' => 'red car with a long description of everything'],
            // "red" ends the title and "car" starts the body: adjacent only across the field boundary.
            ['id' => 2, 'title' => 'red', 'body' => 'car'],
        ]);

        $this->assertSame([1, 2], $index->search('red car', new SearchOptions(asYouType: false))->getIds());
    }

    public function testStorePositionsDeletedOnDocumentRemoval(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'city car']]);
        $index->delete(1);
        $index->close();

        $pdo  = new \PDO('sqlite:' . $this->dbPath);
        $stmt = $pdo->query('SELECT COUNT(*) FROM positions WHERE doc_id = 1');
        $this->assertNotFalse($stmt);
        $count = (int) $stmt->fetchColumn();
        $this->assertSame(0, $count);
    }

    public function testStorePositionsInsertManyWritesCorrectRows(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'city car'],     // 2 tokens
            ['id' => 2, 'title' => 'fast sedan review'], // 3 tokens
        ]);
        $index->close();

        $pdo   = new \PDO('sqlite:' . $this->dbPath);
        $stmt1 = $pdo->query('SELECT COUNT(*) FROM positions WHERE doc_id = 1');
        $this->assertNotFalse($stmt1);
        $c1    = (int) $stmt1->fetchColumn();
        $stmt2 = $pdo->query('SELECT COUNT(*) FROM positions WHERE doc_id = 2');
        $this->assertNotFalse($stmt2);
        $c2    = (int) $stmt2->fetchColumn();
        $this->assertSame(2, $c1);
        $this->assertSame(3, $c2);
    }

    public function testPositionsTableAlwaysCreated(): void
    {
        new Index($this->dbPath);
        $pdo   = new \PDO('sqlite:' . $this->dbPath);
        $stmt  = $pdo->query("SELECT name FROM sqlite_master WHERE type='table'");
        $this->assertNotFalse($stmt);
        $tables = $stmt->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertContains('positions', $tables);
    }

    // --- Proximity ranking ---------------------------------------------------

    public function testProximityBoostRanksCloserTermsHigher(): void
    {
        // doc 1: terms adjacent (minSpan = 1), doc 2: terms far apart (minSpan = 10)
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'fast car review review review review review review review review review'],
            ['id' => 2, 'title' => 'fast review review review review review review review review review car'],
        ]);

        $results = $index->search('fast car');

        // Both docs have the same terms; proximity should rank doc 1 higher (adjacent terms).
        $this->assertSame([1, 2], $results->getIds());
    }

    public function testProximityBoostDisabledWhenBoostIsZero(): void
    {
        $config = new Config(proximityBoost: 0.0);
        $index  = new Index($this->dbPath, config: $config);
        $index->insert([
            ['id' => 1, 'title' => 'fast car review review review review review review review review review'],
            ['id' => 2, 'title' => 'fast review review review review review review review review review car'],
        ]);

        // With proximityBoost=0.0 the result order is pure BM25 (identical here → stable order).
        $results = $index->search('fast car');
        $this->assertCount(2, $results->getIds());
        $this->assertContains(1, $results->getIds());
        $this->assertContains(2, $results->getIds());
    }

    public function testProximityBoostNoEffectOnSingleKeyword(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'fast sedan'],
            ['id' => 2, 'title' => 'fast coupe'],
        ]);

        // Single keyword: no proximity applied, just BM25.
        $results = $index->search('fast');
        $this->assertCount(2, $results->getIds());
    }

    public function testProximityBoostPartialMatchDocNotBoosted(): void
    {
        // doc 1 has both terms, doc 2 has only "fast" — partial match should not get boosted.
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'fast car'],
            ['id' => 2, 'title' => 'fast review'],
        ]);

        $results = $index->search('fast car');
        // doc 1 should rank above doc 2 (has both terms; doc 2 misses "car").
        $this->assertSame(1, $results->getIds()[0]);
    }

    public function testProxWindowSizeDefaultIsZero(): void
    {
        $this->assertSame(0, (new Config())->proxWindowSize);
    }

    public function testProxWindowSizeZeroAppliesProximityToAllCandidates(): void
    {
        // Both docs have identical BM25 (same dl, same TF for both terms). With proxWindowSize=0
        // (unlimited), both receive the proximity pass and the adjacent-terms doc (id=1) wins.
        $config = new Config(proxWindowSize: 0);
        $index  = new Index($this->dbPath, config: $config);
        $index->insert([
            ['id' => 1, 'title' => 'fast car review review review review review review review review review'],
            ['id' => 2, 'title' => 'fast review review review review review review review review review car'],
        ]);

        $results = $index->search('fast car');

        $this->assertSame([1, 2], $results->getIds());
    }

    public function testProxWindowSizePositiveCapsBoostedCandidates(): void
    {
        // proxWindowSize=1: only the top-1-by-BM25 doc enters the proximity pass.
        // Doc 1 (dl=2, "fast car") has the highest raw BM25 (shorter doc) → enters the window.
        // It is penalised: fast at pos 0, car at pos 1, minSpan=1 → score ×0.5.
        // Doc 2 (dl=11, far terms) is outside the window and retains its full raw BM25.
        // Doc 2's full score (~0.28) edges past doc 1's penalised score (~0.25) → doc 2 wins.
        // With proxWindowSize=0 the order reverses: both are penalised, and doc 2's large span
        // (minSpan=10, ÷11) drops it far below doc 1's mild penalty (×0.5) → doc 1 wins.
        // This demonstrates that the windowed path produces a different result from unlimited.
        $config = new Config(proxWindowSize: 1);
        $index  = new Index($this->dbPath, config: $config);
        $index->insert([
            ['id' => 1, 'title' => 'fast car'],
            ['id' => 2, 'title' => 'fast review review review review review review review review review car'],
        ]);

        $results = $index->search('fast car');

        // Doc 1 is proximity-penalised inside the window; doc 2 escapes it and wins on full BM25.
        $this->assertSame(2, $results->getIds()[0]);
    }

    // --- insertMany progress callback ---

    public function testInsertManyProgressCallbackFiresForEachDocument(): void
    {
        $index = new Index($this->dbPath);
        $docs  = [
            ['id' => 1, 'title' => 'sedan'],
            ['id' => 2, 'title' => 'coupe'],
            ['id' => 3, 'title' => 'suv'],
        ];

        $calls = [];
        $index->insert($docs, progress: function (int $done, int $total) use (&$calls): void {
            $calls[] = [$done, $total];
        });

        $this->assertSame([[1, 3], [2, 3], [3, 3]], $calls);
    }

    public function testInsertManyProgressTotalIsConsistent(): void
    {
        $index  = new Index($this->dbPath);
        $docs   = array_map(fn(int $i): array => ['id' => $i, 'title' => "doc $i"], range(1, 10));
        $totals = [];

        $index->insert($docs, progress: function (int $done, int $total) use (&$totals): void {
            $totals[] = $total;
        });

        $this->assertSame(array_fill(0, 10, 10), $totals);
    }

    public function testInsertManyProgressNullCallbackIsDefault(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'sedan']]);
        $this->assertContains(1, $index->search('sedan')->getIds());
    }

    public function testInsertManyProgressEmptyBatchFiresZeroTimes(): void
    {
        $index = new Index($this->dbPath);
        $fired = false;

        $index->insert([], progress: function () use (&$fired): void {
            $fired = true;
        });

        $this->assertFalse($fired);
    }

    // --- insert in chunks ---

    /** @return list<array{id: int, title: string, body: string, color: string|list<string>, price: int}> */
    private static function chunkDocs(): array
    {
        $docs = [];
        for ($i = 1; $i <= 10; $i++) {
            $docs[] = [
                'id'    => $i,
                'title' => "car model{$i} " . ($i % 3 === 0 ? 'red car' : 'blue van'),
                'body'  => str_repeat('fast ', $i % 4) . 'city',
                'color' => $i % 5 === 0 ? ['red', 'blue'] : ($i % 2 === 0 ? 'Red' : 'blue'),
                'price' => $i * 10,
            ];
        }
        return $docs;
    }

    /**
     * @param  list<array<string, mixed>> $docs
     * @param-out int                     $pulled Documents handed out so far.
     * @return \Generator<int, array<string, mixed>>
     */
    private static function generate(array $docs, int &$pulled = 0): \Generator
    {
        $pulled = 0;
        foreach ($docs as $doc) {
            $pulled++;
            yield $doc;
        }
    }

    public function testAnUpsertInChunksCountsTheNewDocumentsOfEveryChunk(): void
    {
        $index = $this->chunkIndex($this->dbPath, 2);
        $index->insert([['id' => 1, 'title' => 'one']]);
        $index->upsert([
            ['id' => 1, 'title' => 'one again'],
            ['id' => 2, 'title' => 'two'],
            ['id' => 3, 'title' => 'three'],
            ['id' => 4, 'title' => 'four'],
            ['id' => 5, 'title' => 'five'],
        ]);
        $this->assertSame(5, $index->count());
        $index->close();

        $this->assertSame(5, new Index($this->dbPath)->count(), 'the stored total');
    }

    public function testExistingIdsInTheFirstChunkThrowNamingThem(): void
    {
        $index = $this->chunkIndex($this->dbPath, 3);
        $index->insert([['id' => 1, 'title' => 'first'], ['id' => 2, 'title' => 'second']]);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('Documents already exist with ids: 1, 2. Use update() to replace them.');
        $index->insert([['id' => 1, 'title' => 'x'], ['id' => 2, 'title' => 'y'], ['id' => 3, 'title' => 'z']]);
    }

    private function chunkIndex(string $path, ?int $chunkSize): Index
    {
        return new Index(
            $path,
            config: $chunkSize === null ? null : new Config(insertChunkSize: $chunkSize),
            schema: new SchemaConfig(filterableAttributes: ['color'], sortableAttributes: ['color', 'price']),
        );
    }

    /**
     * Every table's rows, keyed by names and terms instead of IDs (term IDs depend on insert order).
     *
     * @return array<string, array<mixed>>
     */
    private function indexContents(string $path): array
    {
        $pdo   = new \PDO('sqlite:' . $path);
        $query = function (string $sql) use ($pdo): array {
            $stmt = $pdo->query($sql);
            $this->assertNotFalse($stmt);
            return $stmt->fetchAll(\PDO::FETCH_NUM);
        };
        return [
            'wordlist'     => $query('SELECT term, num_hits, num_docs FROM wordlist ORDER BY term'),
            'doclist'      => $query(
                'SELECT w.term, d.doc_id, d.hit_count, d.field_id, d.field_split FROM doclist d'
                . ' JOIN wordlist w ON w.id = d.term_id ORDER BY 1, 2'
            ),
            'positions'    => $query(
                'SELECT w.term, p.doc_id, p.position FROM positions p'
                . ' JOIN wordlist w ON w.id = p.term_id ORDER BY 1, 2, 3'
            ),
            'doc_lengths'  => $query('SELECT doc_id, length FROM doc_lengths ORDER BY 1'),
            'documents'    => $query('SELECT doc_id, data FROM documents ORDER BY 1'),
            'facet_keys'   => $query('SELECT name, multi_valued FROM facet_keys ORDER BY 1'),
            'facet_values' => $query(
                'SELECT k.name, v.value, v.doc_id, v.num_value FROM facet_values v'
                . ' JOIN facet_keys k ON k.id = v.key_id ORDER BY 1, 2, 3'
            ),
            'facet_counts' => $query(
                'SELECT k.name, c.value, c.count, c.num_count, c.num_value FROM facet_counts c'
                . ' JOIN facet_keys k ON k.id = c.key_id ORDER BY 1, 2'
            ),
            'sort_keys'    => $query(
                'SELECT k.name, s.sort_key, s.doc_id FROM sort_keys s'
                . ' JOIN facet_keys k ON k.id = s.key_id ORDER BY 1, 2, 3'
            ),
            'stats'        => $query(
                "SELECT key, value FROM info WHERE key IN ('total_documents', 'avg_doc_length') ORDER BY 1"
            ),
            'indexes'      => $query(
                "SELECT name FROM sqlite_master WHERE type = 'index' AND sql IS NOT NULL ORDER BY 1"
            ),
        ];
    }

    /** @return array<string, array{0: bool}> */
    public static function chunkInputProvider(): array
    {
        return ['array' => [false], 'generator' => [true]];
    }

    #[DataProvider('chunkInputProvider')]
    public function testChunkedInsertWritesTheSameIndexAsOneBatch(bool $generator): void
    {
        $docs = self::chunkDocs();
        $this->chunkIndex($this->dbPath, null)->insert($docs);

        $chunkedPath = $this->dbPath . '-chunked.db';
        try {
            $this->chunkIndex($chunkedPath, 3)->insert($generator ? self::generate($docs) : $docs);
            $this->assertSame($this->indexContents($this->dbPath), $this->indexContents($chunkedPath));
        } finally {
            self::removeIndexFiles($chunkedPath);
        }
    }

    public function testChunkedInsertIntoAFilledIndexMatchesOneBatch(): void
    {
        $docs  = self::chunkDocs();
        $first = array_slice($docs, 0, 4);
        $rest  = array_slice($docs, 4);
        $index = $this->chunkIndex($this->dbPath, null);
        $index->insert($first);
        $index->insert($rest);

        $chunkedPath = $this->dbPath . '-chunked.db';
        try {
            $chunked = $this->chunkIndex($chunkedPath, 2);
            $chunked->insert($first);
            $chunked->insert(self::generate($rest));
            $this->assertSame($this->indexContents($this->dbPath), $this->indexContents($chunkedPath));
            $sorted = $chunked->search('"red car"', new SearchOptions(sort: ['price:asc']));
            $this->assertSame([3, 6, 9], $sorted->getIds());
        } finally {
            self::removeIndexFiles($chunkedPath);
        }
    }

    public function testGeneratorIsReadOneChunkAtATime(): void
    {
        $pulledAtFirstProgress = null;
        $pulled                = 0;
        $docs                  = self::generate(self::chunkDocs(), $pulled);

        $this->chunkIndex($this->dbPath, 3)->insert(
            $docs,
            progress: function (int $done) use (&$pulled, &$pulledAtFirstProgress): void {
                $pulledAtFirstProgress ??= $pulled;
            },
        );

        // The first chunk (3) and the one after it (3) to know whether more follow.
        $this->assertSame(6, $pulledAtFirstProgress);
        $this->assertSame(10, $pulled);
    }

    public function testProgressCountsAcrossChunksAndReportsZeroTotalForAGenerator(): void
    {
        $calls = [];
        $this->chunkIndex($this->dbPath, 3)->insert(
            self::generate(self::chunkDocs()),
            progress: function (int $done, int $total) use (&$calls): void {
                $calls[] = [$done, $total];
            },
        );

        $this->assertSame(array_map(fn(int $i): array => [$i, 0], range(1, 10)), $calls);
    }

    public function testDuplicateIdInALaterChunkInsertsNothing(): void
    {
        $docs   = self::chunkDocs();
        $docs[] = ['id' => 2, 'title' => 'again'];
        $index  = $this->chunkIndex($this->dbPath, 3);

        try {
            $index->insert(self::generate($docs));
            $this->fail('Expected a QueryException');
        } catch (QueryException $e) {
            $this->assertStringContainsString('2', $e->getMessage());
        }

        $this->assertSame(0, $index->count());
        $this->assertSame([], $index->search('car')->getIds());
        $this->assertSame(0, $this->scalarQuery('SELECT COUNT(*) FROM doclist'));
    }

    public function testDuplicateIdInsideALaterChunkIsReportedWithItsPosition(): void
    {
        $docs    = self::chunkDocs();
        $docs[7] = ['id' => 7, 'title' => 'again'];
        $index   = $this->chunkIndex($this->dbPath, 3);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('Duplicate id 7 at index 7.');
        $index->insert(self::generate($docs));
    }

    public function testMissingIdInALaterChunkIsReportedWithItsPosition(): void
    {
        $docs    = self::chunkDocs();
        $docs[8] = ['title' => 'no id'];
        $index   = $this->chunkIndex($this->dbPath, 3);

        try {
            $index->insert(self::generate($docs));
            $this->fail('Expected a QueryException');
        } catch (QueryException $e) {
            $this->assertSame("Document at index 8 must contain an 'id' key.", $e->getMessage());
        }
        $this->assertSame(0, $index->count());
    }

    public function testExistingIdInALaterChunkThrows(): void
    {
        $index = $this->chunkIndex($this->dbPath, 3);
        $index->insert([['id' => 9, 'title' => 'first']]);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches(
            '/^Documents already exist with ids: (\d+, )*9(, \d+)* \(in the index or earlier in this insert\)\.'
            . ' Use update\(\) to replace them\.$/',
        );
        $index->insert(self::generate(array_slice(self::chunkDocs(), 0, 9)));
    }

    public function testWritesAfterARolledBackInsertStayFindable(): void
    {
        // The first chunk creates the term 'zebra' and the facet key 'color', the duplicate in
        // the second chunk rolls both back: IDs cached for them must not be reused.
        $index = new Index(
            $this->dbPath,
            config: new Config(insertChunkSize: 1),
            schema: new SchemaConfig(filterableAttributes: ['color']),
        );
        try {
            $index->insert([['id' => 1, 'title' => 'zebra', 'color' => 'red'], ['id' => 1, 'title' => 'zebra']]);
            $this->fail('Expected a QueryException');
        } catch (QueryException) {
        }
        $this->assertSame(0, $index->count());
        $index->insert([['id' => 2, 'title' => 'zebra', 'color' => 'red']]);

        $red = new SearchOptions(filter: ['color' => 'red']);
        $this->assertSame([2], $index->search('zebra')->getIds());
        $this->assertSame(1, $index->count());
        $reopened = new Index($this->dbPath);
        $this->assertSame([2], $reopened->search('zebra')->getIds());
        $this->assertSame([2], $reopened->search('', $red)->getIds());
    }

    public function testGeneratorWithOneDocumentIsInserted(): void
    {
        $index = $this->chunkIndex($this->dbPath, 3);
        $index->insert(self::generate([['id' => 1, 'title' => 'sedan']]));
        $index->insert(self::generate([]));

        $this->assertSame([1], $index->search('sedan')->getIds());
        $this->assertSame(1, $index->count());
    }

    public function testChunkedInsertPurgesPendingDeletesFirst(): void
    {
        $index = $this->tombstoneIndex(new Config(insertChunkSize: 3));
        $index->delete(5);

        $index->insert(self::generate([
            ['id' => 5, 'title' => 'bus'],
            ['id' => 31, 'title' => 'van'],
            ['id' => 32, 'title' => 'tram'],
            ['id' => 33, 'title' => 'ferry'],
        ]));

        $this->assertSame([5], $index->search('bus')->getIds());
        $this->assertNotContains(5, $index->search('car', new SearchOptions(limit: 50))->getIds());
        $this->assertSame(0, $this->scalarQuery('SELECT COUNT(*) FROM deleted_docs'));
    }

    #[DataProvider('chunkInputProvider')]
    public function testChunkedUpsertWritesTheSameIndexAsOneBatch(bool $generator): void
    {
        $docs    = self::chunkDocs();
        $changed = [];
        foreach (array_slice($docs, 2) as $d) {
            $title     = $d['title'] . ($d['id'] % 2 === 0 ? ' edition' : '');
            $changed[] = ['title' => $title, 'price' => $d['price'] + 1] + $d;
        }
        $changed[] = ['id' => 11, 'title' => 'new van', 'color' => 'blue', 'price' => 5];
        $index = $this->chunkIndex($this->dbPath, null);
        $index->insert($docs);
        $index->upsert($changed);

        $chunkedPath = $this->dbPath . '-chunked.db';
        try {
            $chunked = $this->chunkIndex($chunkedPath, 3);
            $chunked->insert($docs);
            $chunked->upsert($generator ? self::generate($changed) : $changed);
            $this->assertSame($this->indexContents($this->dbPath), $this->indexContents($chunkedPath));
        } finally {
            self::removeIndexFiles($chunkedPath);
        }
    }

    public function testUpdateReadsAGeneratorOneChunkAtATime(): void
    {
        $index = $this->chunkIndex($this->dbPath, 3);
        $index->insert(self::chunkDocs());
        $seen = [];
        $feed = function () use ($index, &$seen): \Generator {
            foreach (self::chunkDocs() as $doc) {
                // Before document 8 is read, the chunks holding documents 1-3 must be written.
                if ($doc['id'] === 8) {
                    $seen = [$index->get(1)['title'] ?? null, $index->get(7)['title'] ?? null];
                }
                yield ['title' => 'renamed ' . $doc['id']] + $doc;
            }
        };

        $index->update($feed());

        $this->assertSame('renamed 1', $seen[0]);
        $all = new SearchOptions(asYouType: false, matchingStrategy: MatchingStrategy::All);
        $this->assertSame([7], $index->search('renamed 7', $all)->getIds());
    }

    public function testUpdateWithAMissingIdInALaterChunkChangesNothing(): void
    {
        $index = $this->chunkIndex($this->dbPath, 3);
        $index->insert(self::chunkDocs());
        $docs    = array_map(fn(array $d): array => ['title' => 'renamed'] + $d, self::chunkDocs());
        $docs[8] = ['id' => 99, 'title' => 'renamed'];

        try {
            $index->update(self::generate($docs));
            $this->fail('Expected a QueryException');
        } catch (QueryException $e) {
            $this->assertStringContainsString('99', $e->getMessage());
        }
        $this->assertSame([], $index->search('renamed')->getIds());
        $this->assertSame(10, $index->count());
    }

    public function testUpsertMissingIdKeyInALaterChunkIsReportedWithItsPosition(): void
    {
        $index   = $this->chunkIndex($this->dbPath, 3);
        $docs    = self::chunkDocs();
        $docs[7] = ['title' => 'no id'];

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage("Document at index 7 must contain an 'id' key.");
        $index->upsert(self::generate($docs));
    }

    public function testInsertChunkSizeMustBePositive(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Config(insertChunkSize: 0);
    }

    // --- readonly ---

    public function testReadonlyOpenSucceeds(): void
    {
        new Index($this->dbPath)->close();
        $index = new Index($this->dbPath, readonly: true);
        $this->assertInstanceOf(Index::class, $index);
    }

    public function testReadonlyWithForceTrowsQueryException(): void
    {
        $this->expectException(QueryException::class);
        new Index($this->dbPath, force: true, readonly: true);
    }

    public function testReadonlyWithNonExistentFileThrowsIOException(): void
    {
        $this->expectException(IOException::class);
        new Index($this->dbPath, readonly: true);
    }

    public function testReadonlySearchWorks(): void
    {
        $write = new Index($this->dbPath);
        $write->insert([['id' => 1, 'title' => 'electric sedan']]);
        $write->close();

        $read = new Index($this->dbPath, readonly: true);
        $this->assertContains(1, $read->search('sedan')->getIds());
    }

    public function testReadonlyInsertThrows(): void
    {
        new Index($this->dbPath)->close();
        $this->expectException(IOException::class);
        new Index($this->dbPath, readonly: true)->insert([['id' => 1, 'title' => 'x']]);
    }

    public function testReadonlyInsertManyThrows(): void
    {
        new Index($this->dbPath)->close();
        $this->expectException(IOException::class);
        new Index($this->dbPath, readonly: true)->insert([['id' => 1, 'title' => 'x']]);
    }

    public function testReadonlyUpdateThrows(): void
    {
        $write = new Index($this->dbPath);
        $write->insert([['id' => 1, 'title' => 'x']]);
        $write->close();
        $this->expectException(IOException::class);
        new Index($this->dbPath, readonly: true)->update([['id' => 1, 'title' => 'y']]);
    }

    public function testReadonlyUpsertThrows(): void
    {
        new Index($this->dbPath)->close();
        $this->expectException(IOException::class);
        new Index($this->dbPath, readonly: true)->upsert([['id' => 1, 'title' => 'x']]);
    }

    public function testReadonlyUpdateManyThrows(): void
    {
        new Index($this->dbPath)->close();
        $this->expectException(IOException::class);
        new Index($this->dbPath, readonly: true)->update([['id' => 1, 'title' => 'x']]);
    }

    public function testReadonlyUpsertManyThrows(): void
    {
        new Index($this->dbPath)->close();
        $this->expectException(IOException::class);
        new Index($this->dbPath, readonly: true)->upsert([['id' => 1, 'title' => 'x']]);
    }

    public function testReadonlyDeleteThrows(): void
    {
        new Index($this->dbPath)->close();
        $this->expectException(IOException::class);
        new Index($this->dbPath, readonly: true)->delete(1);
    }

    public function testReadonlyDeleteManyThrows(): void
    {
        new Index($this->dbPath)->close();
        $this->expectException(IOException::class);
        new Index($this->dbPath, readonly: true)->delete(1);
    }

    public function testReadonlyClearThrows(): void
    {
        new Index($this->dbPath)->close();
        $this->expectException(IOException::class);
        new Index($this->dbPath, readonly: true)->clear();
    }

    public function testReadonlySetSynonymsThrows(): void
    {
        new Index($this->dbPath)->close();
        $this->expectException(IOException::class);
        new Index($this->dbPath, readonly: true)->setSynonyms([['car', 'auto']]);
    }

    // --- remove ---

    /** @return list<string> Every file next to the index path that belongs to it (path, versions, sidecars, temp). */
    private function filesOfIndex(): array
    {
        clearstatcache();
        $files = array_values(array_filter(
            [$this->dbPath, ...(glob($this->dbPath . '[.-]*') ?: [])],
            fn(string $f): bool => is_link($f) || file_exists($f),
        ));
        sort($files);
        return $files;
    }

    public function testRemoveDeletesThePathItsVersionsAndSidecars(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'sedan']]);
        $index->close();
        Index::rebuild($this->dbPath)->close();
        $reader = new Index($this->dbPath, readonly: true);   // leaves -wal / -shm next to the version
        Index::rebuild($this->dbPath)->close();
        $before = $this->filesOfIndex();
        $this->assertGreaterThanOrEqual(3, count($before), implode(', ', $before));

        $removed = Index::remove($this->dbPath);

        $this->assertSame($before, $removed);
        $this->assertSame([], $this->filesOfIndex());
        $this->assertFalse(Index::exists($this->dbPath));
        // A connection opened before keeps reading the deleted files until it closes.
        $this->assertSame([1], $reader->search('sedan')->getIds());
        $reader->close();
    }

    public function testRemoveDeletesAPlainIndexFileWithItsWal(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'sedan']]);
        $this->assertFileExists($this->dbPath . '-wal');
        $index->close();
        file_put_contents($this->dbPath . '-wal', '');

        $removed = Index::remove($this->dbPath);

        $this->assertContains($this->dbPath, $removed);
        $this->assertSame([], $this->filesOfIndex());
    }

    public function testRemoveDeletesA1xIndex(): void
    {
        new Index($this->dbPath)->close();
        $this->setSchemaVersion($this->dbPath, 3);

        Index::remove($this->dbPath);

        $this->assertSame([], $this->filesOfIndex());
    }

    public function testRemoveOfNothingIsANoop(): void
    {
        $this->assertSame([], Index::remove($this->dbPath));
    }

    public function testRemoveRefusesAFileThatIsNoIndex(): void
    {
        new \PDO('sqlite:' . $this->dbPath)->exec('CREATE TABLE notes (body TEXT)');
        file_put_contents($this->dbPath . '.notes', 'keep me');
        try {
            $this->expectException(IOException::class);
            Index::remove($this->dbPath);
        } finally {
            $this->assertFileExists($this->dbPath);
            @unlink($this->dbPath . '.notes');
        }
    }

    public function testRemoveRefusesAFileThatIsNoDatabase(): void
    {
        file_put_contents($this->dbPath, str_repeat('not a database, just text. ', 10));
        try {
            $this->expectExceptionMessage('Not a Fuzor index');
            Index::remove($this->dbPath);
        } finally {
            $this->assertFileExists($this->dbPath);
        }
    }

    public function testReadonlyOpenAndRemoveWorkUnderOpenBasedir(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'sedan']]);
        $index->close();

        // PHP's SQLite driver refuses every file: URI under open_basedir, also an allowed one.
        $script = 'require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . ';'
            . '$path = ' . var_export($this->dbPath, true) . ';'
            . '$read = new Fuzor\Index($path, readonly: true);'
            . 'echo json_encode($read->search("sedan")->getIds()); $read->close();'
            . 'echo count(Fuzor\Index::remove($path)) > 0 ? " removed" : " kept";';
        $allowed = dirname(__DIR__) . PATH_SEPARATOR . dirname($this->dbPath);
        $command = [PHP_BINARY, '-d', 'open_basedir=' . $allowed, '-r', $script];
        $output  = [];
        exec(implode(' ', array_map(escapeshellarg(...), $command)) . ' 2>&1', $output);

        $this->assertSame('[1] removed', implode("\n", $output));
    }

    public function testRemoveLeavesOtherIndexesAndALiveBuildAlone(): void
    {
        $sibling = $this->dbPath . '2';   // shares the prefix, is another index
        new Index($sibling)->close();
        Index::rebuild($sibling)->close();
        new Index($this->dbPath)->close();
        // A build still running in another process: its temp lock is held.
        [$tmp] = $this->makeTempFiles(['.tmp-0123abcd'], 7200);
        $lock  = fopen($tmp . '.lock', 'c');
        $this->assertNotFalse($lock);
        flock($lock, LOCK_EX);
        try {
            Index::remove($this->dbPath);

            $this->assertFileExists($tmp);
            $this->assertTrue(Index::exists($sibling));
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
            @unlink($tmp . '.lock');
            @unlink($tmp);
            self::removeIndexFiles($sibling);
        }
        $this->assertFalse(Index::exists($this->dbPath));
    }

    // --- install ---

    /** A snapshot of a small index at a fresh temp path (a file received from elsewhere). */
    private function snapshotFile(string $title = 'electric sedan'): string
    {
        $source = sys_get_temp_dir() . '/fuzor_src_' . uniqid() . '.db';
        $file   = sys_get_temp_dir() . '/fuzor_received_' . uniqid() . '.db';
        $index  = new Index($source);
        $index->insert([['id' => 1, 'title' => $title], ['id' => 2, 'title' => 'off-road suv']]);
        $index->snapshotTo($file);
        $index->close();
        self::removeIndexFiles($source);
        // A plain file, as a transfer would leave it.
        $plain = sys_get_temp_dir() . '/fuzor_plain_' . uniqid() . '.db';
        copy((string) realpath($file), $plain);
        self::removeIndexFiles($file);
        return $plain;
    }

    /** @return list<string> Files next to $path that are neither $path nor one of its versions. */
    private function leftoversNextTo(string $path): array
    {
        return array_values(array_filter(
            glob($path . '[.-]*') ?: [],
            fn(string $f): bool => preg_match('/\.v-[0-9a-f]{8}$/', $f) !== 1,
        ));
    }

    public function testInstallPublishesTheFileAtThePath(): void
    {
        $file = $this->snapshotFile();
        try {
            Index::install($file, $this->dbPath);

            $this->assertTrue(is_link($this->dbPath));
            $index = new Index($this->dbPath);
            $this->assertSame([1], $index->search('sedan')->getIds());
            $index->insert([['id' => 3, 'title' => 'cargo van']]);
            $this->assertSame(3, $index->count());
            $index->close();
            $this->assertFileExists($file);
            $this->assertSame([], $this->leftoversNextTo($this->dbPath));
        } finally {
            @unlink($file);
        }
    }

    public function testInstallReplacesAnIndexWhileAReaderKeepsTheOldOne(): void
    {
        $old = new Index($this->dbPath);
        $old->insert([['id' => 7, 'title' => 'old wagon']]);
        $reader = new Index($this->dbPath, readonly: true);
        $this->assertSame([7], $reader->search('wagon')->getIds());

        $file = $this->snapshotFile();
        try {
            Index::install($file, $this->dbPath, check: true);

            $this->assertSame([7], $reader->search('wagon')->getIds());
            $fresh = new Index($this->dbPath, readonly: true);
            $this->assertSame([], $fresh->search('wagon')->getIds());
            $this->assertSame([1], $fresh->search('sedan')->getIds());
            $fresh->close();
        } finally {
            $reader->close();
            $old->close();
            @unlink($file);
        }
    }

    /** @return array<string, array{0: callable(string): mixed, 1: class-string<\Throwable>}> */
    public static function badInstallFileProvider(): array
    {
        return [
            'not SQLite'   => [
                fn(string $f) => file_put_contents($f, str_repeat('not a database ', 500)),
                QueryException::class,
            ],
            'other SQLite' => [
                fn(string $f) => unlink($f) && new \PDO('sqlite:' . $f)->exec('CREATE TABLE t (x)') !== false,
                QueryException::class,
            ],
            'truncated'    => [self::truncateToHalf(...), QueryException::class],
            'missing'      => [fn(string $f) => @unlink($f), IOException::class],
            '1.x revision' => [
                fn(string $f) => new \PDO('sqlite:' . $f)
                    ->exec("UPDATE info SET value = '3' WHERE key = 'schema_version'"),
                QueryException::class,
            ],
        ];
    }

    private static function truncateToHalf(string $file): void
    {
        $h = fopen($file, 'r+');
        assert($h !== false);
        ftruncate($h, max(0, intdiv((int) filesize($file), 2)));
        fclose($h);
    }

    /**
     * @param callable(string): mixed  $spoil
     * @param class-string<\Throwable> $exception
     */
    #[DataProvider('badInstallFileProvider')]
    public function testInstallRejectsABadFileAndKeepsTheIndex(callable $spoil, string $exception): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 7, 'title' => 'old wagon']]);
        $index->close();
        $file = $this->snapshotFile();
        $spoil($file);
        try {
            Index::install($file, $this->dbPath);
            $this->fail("Expected {$exception}");
        } catch (\Throwable $e) {
            $this->assertInstanceOf($exception, $e);
        } finally {
            @unlink($file);
        }

        $this->assertFalse(is_link($this->dbPath));
        $this->assertSame([7], new Index($this->dbPath, readonly: true)->search('wagon')->getIds());
        $temp = array_filter($this->leftoversNextTo($this->dbPath), fn(string $f) => !preg_match('/-(wal|shm)$/', $f));
        $this->assertSame([], $temp);
    }

    public function testInstallCheckFindsADamagedPage(): void
    {
        $file = $this->snapshotFile(str_repeat('long description words ', 400));
        // Overwrite a B-tree page, keeping the size: only an integrity check notices. (Damage
        // inside a stored text value would go unnoticed even by the check.)
        $pdo  = new \PDO('sqlite:' . $file);
        $root = $pdo->query("SELECT rootpage FROM sqlite_schema WHERE name = 'doclist'");
        $size = $pdo->query('PRAGMA page_size');
        \assert($root !== false && $size !== false);
        $offset = ((int) $root->fetchColumn() - 1) * (int) $size->fetchColumn();
        $root = $size = $pdo = null;
        $h = fopen($file, 'r+');
        assert($h !== false);
        fseek($h, $offset);
        fwrite($h, str_repeat("\xff", 4096));
        fclose($h);
        try {
            $this->expectException(QueryException::class);
            $this->expectExceptionMessage('integrity');
            Index::install($file, $this->dbPath, check: true);
        } finally {
            @unlink($file);
            $this->assertFileDoesNotExist($this->dbPath);
        }
    }

    public function testInstallRefusesAFileWithAWriteAheadLog(): void
    {
        $live = sys_get_temp_dir() . '/fuzor_live_' . uniqid() . '.db';
        $index = new Index($live);
        $index->insert([['id' => 1, 'title' => 'sedan']]);
        try {
            $this->expectException(IOException::class);
            $this->expectExceptionMessage('snapshotTo()');
            Index::install($live, $this->dbPath);
        } finally {
            $index->close();
            self::removeIndexFiles($live);
        }
    }

    // --- snapshotTo ---

    public function testSnapshotToCreatesFile(): void
    {
        $readPath = sys_get_temp_dir() . '/fuzor_snap_' . uniqid() . '.db';
        try {
            $write = new Index($this->dbPath);
            $write->insert([['id' => 1, 'title' => 'electric sedan']]);
            $write->snapshotTo($readPath);
            $this->assertFileExists($readPath);
        } finally {
            self::removeIndexFiles($readPath);
        }
    }

    public function testSnapshotToIsSearchable(): void
    {
        $readPath = sys_get_temp_dir() . '/fuzor_snap_' . uniqid() . '.db';
        try {
            $write = new Index($this->dbPath);
            $write->insert([
                ['id' => 1, 'title' => 'electric sedan'],
                ['id' => 2, 'title' => 'off-road suv'],
            ]);
            $write->snapshotTo($readPath);

            $read = new Index($readPath);
            $this->assertContains(1, $read->search('sedan')->getIds());
            $this->assertContains(2, $read->search('suv')->getIds());
            $read->close();
        } finally {
            self::removeIndexFiles($readPath);
        }
    }

    public function testSnapshotToIsOpenableReadonly(): void
    {
        $readPath = sys_get_temp_dir() . '/fuzor_snap_' . uniqid() . '.db';
        try {
            $write = new Index($this->dbPath);
            $write->insert([['id' => 1, 'title' => 'sedan']]);
            $write->snapshotTo($readPath);

            $read = new Index($readPath, readonly: true);
            $this->assertContains(1, $read->search('sedan')->getIds());
            $read->close();
        } finally {
            self::removeIndexFiles($readPath);
        }
    }

    public function testSnapshotToAtomicallyReplacesExistingFile(): void
    {
        $readPath = sys_get_temp_dir() . '/fuzor_snap_' . uniqid() . '.db';
        try {
            $write = new Index($this->dbPath);
            $write->insert([['id' => 1, 'title' => 'first']]);
            $write->snapshotTo($readPath);

            $write->insert([['id' => 2, 'title' => 'second']]);
            $write->snapshotTo($readPath);

            $read = new Index($readPath);
            $this->assertContains(2, $read->search('second')->getIds());
            $read->close();
        } finally {
            self::removeIndexFiles($readPath);
        }
    }

    public function testSnapshotToCleansUpStaleTempFiles(): void
    {
        $readPath = sys_get_temp_dir() . '/fuzor_snap_' . uniqid() . '.db';
        $stale    = $readPath . '.tmp-deadbeef';
        try {
            file_put_contents($stale, 'leftover');
            touch($stale, time() - 7200);

            $write = new Index($this->dbPath);
            $write->insert([['id' => 1, 'title' => 'sedan']]);
            $write->snapshotTo($readPath);

            $this->assertFileDoesNotExist($stale);
        } finally {
            self::removeIndexFiles($readPath);
            @unlink($stale);
        }
    }

    /**
     * Create files next to the test index and set their mtime $ageSeconds in the past.
     *
     * @param  list<string> $suffixes
     * @return list<string>
     */
    private function makeTempFiles(array $suffixes, int $ageSeconds): array
    {
        $paths = [];
        foreach ($suffixes as $suffix) {
            $path = $this->dbPath . $suffix;
            file_put_contents($path, 'x');
            touch($path, time() - $ageSeconds);
            $paths[] = $path;
        }
        return $paths;
    }

    /** @param list<string> $paths */
    private function removeFiles(array $paths): void
    {
        foreach ($paths as $path) {
            @unlink($path);
        }
    }

    public function testCleanupTempFilesRemovesStaleGroup(): void
    {
        $files = $this->makeTempFiles(['.tmp-aaaaaaaa', '.tmp-aaaaaaaa-wal', '.tmp-aaaaaaaa-shm'], 7200);
        try {
            $deleted = Index::cleanupTempFiles($this->dbPath);

            $expected = $files;
            sort($expected);
            $this->assertSame($expected, $deleted);
            foreach ($files as $file) {
                $this->assertFileDoesNotExist($file);
            }
        } finally {
            $this->removeFiles($files);
        }
    }

    public function testCleanupTempFilesUsesNewestFileOfGroup(): void
    {
        // During a long build only the -wal may be written to; the group is live if any file is fresh.
        $old   = $this->makeTempFiles(['.tmp-bbbbbbbb'], 7200);
        $fresh = $this->makeTempFiles(['.tmp-bbbbbbbb-wal'], 10);
        try {
            $this->assertSame([], Index::cleanupTempFiles($this->dbPath));
            $this->assertFileExists($old[0]);

            $this->assertCount(2, Index::cleanupTempFiles($this->dbPath, 0));
        } finally {
            $this->removeFiles([...$old, ...$fresh]);
        }
    }

    public function testCleanupTempFilesKeepsLockedGroupRegardlessOfAge(): void
    {
        $files = $this->makeTempFiles(['.tmp-cccccccc', '.tmp-cccccccc-wal', '.tmp-cccccccc.lock'], 7200);
        $lock  = fopen($this->dbPath . '.tmp-cccccccc.lock', 'r');
        $this->assertNotFalse($lock);
        try {
            $this->assertTrue(flock($lock, LOCK_EX));
            $this->assertSame([], Index::cleanupTempFiles($this->dbPath, 0));
            $this->assertFileExists($files[0]);

            // Once the owner is gone the lock is free and the whole group goes, lock file included.
            flock($lock, LOCK_UN);
            $this->assertCount(3, Index::cleanupTempFiles($this->dbPath));
        } finally {
            fclose($lock);
            $this->removeFiles($files);
        }
    }

    public function testCleanupTempFilesIgnoresUnrelatedFiles(): void
    {
        $files = $this->makeTempFiles([
            '.tmp-backup',
            '.tmp-1234567',
            '.tmp-ABCDEF12',
            '.tmp-deadbeef.bak',
            '.tmp-deadbeef-old',
            '-wal',
        ], 7200);
        $other = dirname($this->dbPath) . '/other_' . uniqid() . '.db.tmp-deadbeef';
        file_put_contents($other, 'x');
        touch($other, time() - 7200);
        try {
            $this->assertSame([], Index::cleanupTempFiles($this->dbPath, 0));
            foreach ([...$files, $other] as $file) {
                $this->assertFileExists($file);
            }
        } finally {
            $this->removeFiles([...$files, $other]);
        }
    }

    public function testCleanupTempFilesNeverTouchesALiveRebuild(): void
    {
        new Index($this->dbPath)->close();
        $seen = [];

        Index::rebuild($this->dbPath, function (Index $new) use (&$seen): void {
            $new->insert([['id' => 1, 'title' => 'sedan']]);
            // Even with no age threshold, the build's lock protects its files.
            $seen['deleted'] = Index::cleanupTempFiles($this->dbPath, 0);
            $seen['files']   = glob($this->dbPath . '.tmp-*') ?: [];
        });

        $this->assertSame([], $seen['deleted']);
        $this->assertNotSame([], $seen['files']);
        $this->assertSame([], glob($this->dbPath . '.tmp-*'), 'no temp or lock file is left behind');
        $this->assertSame([1], new Index($this->dbPath)->search('sedan')->getIds());
    }

    public function testCleanupTempFilesRemovesLeftoversOfAKilledRebuild(): void
    {
        if (!function_exists('proc_open') || PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('needs proc_open and POSIX signals');
        }
        new Index($this->dbPath)->close();
        $ready  = $this->dbPath . '.ready';
        $script = sprintf(
            'require %s; Fuzor\Index::rebuild(%s, function ($i) { $i->insert([["id" => 1, "title" => "x"]]);'
            . ' file_put_contents(%s, "1"); sleep(30); });',
            var_export(dirname(__DIR__) . '/vendor/autoload.php', true),
            var_export($this->dbPath, true),
            var_export($ready, true),
        );
        $child = proc_open([PHP_BINARY, '-r', $script], [], $pipes);
        $this->assertIsResource($child);
        try {
            for ($i = 0; $i < 200 && !file_exists($ready); $i++) {
                usleep(25_000);
            }
            $this->assertFileExists($ready, 'child rebuild did not start');
            // While the child runs, its lock protects its files from another process's sweep.
            $this->assertSame([], Index::cleanupTempFiles($this->dbPath, 0));
            proc_terminate($child, 9); // SIGKILL: no catch, no finally, no cleanup.
            proc_close($child);

            $leftovers = glob($this->dbPath . '.tmp-*') ?: [];
            $this->assertNotSame([], $leftovers, 'the killed rebuild left its temp files behind');
            // Fresh files are kept by the default age threshold...
            $this->assertSame([], Index::cleanupTempFiles($this->dbPath));
            // ...but the dead process no longer holds the lock, so they are safe to remove.
            $this->assertSame($leftovers, Index::cleanupTempFiles($this->dbPath, 0));
            $this->assertSame([], glob($this->dbPath . '.tmp-*'));
        } finally {
            @unlink($ready);
            $this->removeFiles(glob($this->dbPath . '.tmp-*') ?: []);
        }
    }

    public function testRebuildSweepsStaleTempFiles(): void
    {
        new Index($this->dbPath)->close();
        $files = $this->makeTempFiles(['.tmp-dddddddd', '.tmp-dddddddd-shm'], 7200);
        try {
            Index::rebuild($this->dbPath, function (Index $new): void {
                $new->insert([['id' => 1, 'title' => 'sedan']]);
            });

            $this->assertSame([], glob($this->dbPath . '.tmp-*'));
        } finally {
            $this->removeFiles($files);
        }
    }

    public function testCleanupTempFilesRejectsMissingDirectory(): void
    {
        $this->expectException(IOException::class);
        Index::cleanupTempFiles('/nonexistent-dir-' . uniqid() . '/index.db');
    }

    public function testSnapshotToLeavesFreshTempFilesOfOtherRunsAlone(): void
    {
        // A temp file this young may belong to a snapshot or rebuild still running in another
        // process; deleting it would break that run's final rename.
        $readPath = sys_get_temp_dir() . '/fuzor_snap_' . uniqid() . '.db';
        $inFlight = $readPath . '.tmp-0123abcd';
        try {
            file_put_contents($inFlight, 'in progress');

            $write = new Index($this->dbPath);
            $write->insert([['id' => 1, 'title' => 'sedan']]);
            $write->snapshotTo($readPath);

            $this->assertFileExists($inFlight);
            $this->assertSame([], glob($readPath . '.tmp-*.lock'), 'the snapshot released its own lock');
        } finally {
            self::removeIndexFiles($readPath);
            @unlink($inFlight);
        }
    }

    public function testSnapshotToPreservesLanguage(): void
    {
        $readPath = sys_get_temp_dir() . '/fuzor_snap_' . uniqid() . '.db';
        try {
            $write = new Index($this->dbPath, schema: new SchemaConfig(stemmer: EnglishStemmer::class));
            $write->insert([['id' => 1, 'title' => 'running fast']]);
            $write->snapshotTo($readPath);

            $read = new Index($readPath);
            $this->assertSame(EnglishStemmer::class, $read->stemmer);
            $read->close();
        } finally {
            self::removeIndexFiles($readPath);
        }
    }

    // --- Document store: construction ---

    public function testDocumentStoreEnabledByDefault(): void
    {
        $index = new Index($this->dbPath);
        $this->assertTrue($index->documentStoreEnabled);
    }

    public function testDocumentStorePersistedAfterReopen(): void
    {
        new Index($this->dbPath)->close();

        $index = new Index($this->dbPath);
        $this->assertTrue($index->documentStoreEnabled);
    }

    public function testDocumentStorePersistedWhenDisabled(): void
    {
        new Index($this->dbPath, schema: new SchemaConfig(store: false))->close();

        $index = new Index($this->dbPath);
        $this->assertFalse($index->documentStoreEnabled);
    }

    // --- Document store: get / getMany guards ---

    public function testGetThrowsWhenStoreNotEnabled(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(store: false));
        $index->insert([['id' => 1, 'title' => 'sedan']]);

        $this->expectException(QueryException::class);
        $index->get(1);
    }

    public function testGetManyThrowsWhenStoreNotEnabled(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(store: false));
        $index->insert([['id' => 1, 'title' => 'sedan']]);

        $this->expectException(QueryException::class);
        $index->getMany(1);
    }

    public function testGetReturnsNullForMissingId(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(store: true));
        $this->assertNull($index->get(999));
    }

    public function testGetManyEmptyArgumentsReturnsEmpty(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(store: true));
        $this->assertSame([], $index->getMany());
    }

    public function testGetManyOmitsMissingIds(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(store: true));
        $index->insert([['id' => 1, 'title' => 'sedan']]);

        $result = $index->getMany(1, 999);
        $this->assertArrayHasKey(1, $result);
        $this->assertArrayNotHasKey(999, $result);
    }

    // --- Document store: insert ---

    public function testInsertStoresDocument(): void
    {
        $doc   = ['id' => 1, 'title' => 'sedan', 'body' => 'city car'];
        $index = new Index($this->dbPath, schema: new SchemaConfig(store: true));
        $index->insert([$doc]);

        $this->assertSame($doc, $index->get(1));
    }

    public function testInsertDoesNotStoreWhenDisabled(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(store: false));
        $index->insert([['id' => 1, 'title' => 'sedan']]);

        $this->expectException(QueryException::class);
        $index->get(1);
    }

    // --- Document store: insertMany ---

    public function testInsertManyStoresAllDocuments(): void
    {
        $docs = [
            ['id' => 1, 'title' => 'sedan'],
            ['id' => 2, 'title' => 'coupe'],
            ['id' => 3, 'title' => 'suv'],
        ];
        $index = new Index($this->dbPath, schema: new SchemaConfig(store: true));
        $index->insert($docs);

        $this->assertSame($docs[0], $index->get(1));
        $this->assertSame($docs[1], $index->get(2));
        $this->assertSame($docs[2], $index->get(3));
    }

    // --- Document store: update ---

    public function testUpdateReplacesStoredDocument(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(store: true));
        $index->insert([['id' => 1, 'title' => 'old title']]);
        $index->update([['id' => 1, 'title' => 'new title']]);

        $this->assertSame(['id' => 1, 'title' => 'new title'], $index->get(1));
    }

    // --- Document store: upsert ---

    public function testUpsertStoresNewDocument(): void
    {
        $doc   = ['id' => 1, 'title' => 'sedan'];
        $index = new Index($this->dbPath, schema: new SchemaConfig(store: true));
        $index->upsert([$doc]);

        $this->assertSame($doc, $index->get(1));
    }

    public function testUpsertReplacesStoredDocument(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(store: true));
        $index->insert([['id' => 1, 'title' => 'old']]);
        $index->upsert([['id' => 1, 'title' => 'new']]);

        $this->assertSame(['id' => 1, 'title' => 'new'], $index->get(1));
    }

    // --- Document store: updateMany ---

    public function testUpdateManyReplacesStoredDocuments(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(store: true));
        $index->insert([
            ['id' => 1, 'title' => 'old one'],
            ['id' => 2, 'title' => 'old two'],
        ]);
        $index->update([
            ['id' => 1, 'title' => 'new one'],
            ['id' => 2, 'title' => 'new two'],
        ]);

        $this->assertSame(['id' => 1, 'title' => 'new one'], $index->get(1));
        $this->assertSame(['id' => 2, 'title' => 'new two'], $index->get(2));
    }

    // --- Document store: upsertMany ---

    public function testUpsertManyStoresNewAndReplacesExisting(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(store: true));
        $index->insert([['id' => 1, 'title' => 'old']]);
        $index->upsert([
            ['id' => 1, 'title' => 'replaced'],
            ['id' => 2, 'title' => 'new'],
        ]);

        $this->assertSame(['id' => 1, 'title' => 'replaced'], $index->get(1));
        $this->assertSame(['id' => 2, 'title' => 'new'], $index->get(2));
    }

    // --- Document store: delete ---

    public function testDeleteRemovesDocumentFromStore(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(store: true));
        $index->insert([['id' => 1, 'title' => 'sedan']]);
        $index->delete(1);

        $this->assertNull($index->get(1));
    }

    // --- Document store: deleteMany ---

    public function testDeleteManyRemovesDocumentsFromStore(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(store: true));
        $index->insert([
            ['id' => 1, 'title' => 'sedan'],
            ['id' => 2, 'title' => 'coupe'],
        ]);
        $index->delete(1, 2);

        $this->assertNull($index->get(1));
        $this->assertNull($index->get(2));
    }

    // --- Document store: clear ---

    public function testClearRemovesAllDocumentsFromStore(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(store: true));
        $index->insert([
            ['id' => 1, 'title' => 'sedan'],
            ['id' => 2, 'title' => 'coupe'],
        ]);
        $index->clear();

        $this->assertNull($index->get(1));
        $this->assertNull($index->get(2));
    }

    public function testClearOnStoreDisabledIndexDoesNotThrow(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(store: false));
        $index->insert([['id' => 1, 'title' => 'sedan']]);
        $index->clear();

        $this->assertSame(0, $index->count());
    }

    // --- Document store: hits ---

    public function testHitsContainIdStubsWhenStoreDisabled(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(store: false));
        $index->insert([['id' => 1, 'title' => 'sedan']]);

        $this->assertSame([['id' => 1]], $index->search('sedan')->hits);
    }

    public function testHitsContainFullDocWhenStoreEnabled(): void
    {
        $doc   = ['id' => 1, 'title' => 'sedan'];
        $index = new Index($this->dbPath, schema: new SchemaConfig(store: true));
        $index->insert([$doc]);

        $this->assertSame($doc, $index->search('sedan')->getHit(0));
    }

    public function testHitsEmptyWhenNoResults(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(store: true));
        $index->insert([['id' => 1, 'title' => 'sedan']]);

        $this->assertSame([], $index->search('coupe')->hits);
    }

    // --- Document store: search hydration ---

    public function testSearchHitsStubsWhenStoreDisabled(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(store: false));
        $index->insert([['id' => 1, 'title' => 'sedan']]);

        $this->assertSame([['id' => 1]], $index->search('sedan')->hits);
    }

    public function testSearchHydratesDocuments(): void
    {
        $doc   = ['id' => 1, 'title' => 'sedan', 'body' => 'city car'];
        $index = new Index($this->dbPath, schema: new SchemaConfig(store: true));
        $index->insert([$doc]);

        $this->assertSame($doc, $index->search('sedan')->getHit(0));
    }

    public function testSearchHitsKeyedByPosition(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(store: true));
        $index->insert([
            ['id' => 10, 'title' => 'fast sedan'],
            ['id' => 20, 'title' => 'sedan coupe'],
        ]);

        $result = $index->search('sedan');
        $byId   = array_column($result->hits, null, 'id');
        $this->assertArrayHasKey(10, $byId);
        $this->assertArrayHasKey(20, $byId);
        $this->assertSame(10, $byId[10]['id']);
        $this->assertSame(20, $byId[20]['id']);
    }

    public function testSearchBooleanHitsStubsWhenStoreDisabled(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(store: false));
        $index->insert([['id' => 1, 'title' => 'sedan']]);

        $this->assertSame([['id' => 1]], $index->searchBoolean('sedan')->hits);
    }

    public function testSearchBooleanHydratesDocuments(): void
    {
        $doc   = ['id' => 1, 'title' => 'sedan', 'body' => 'city car'];
        $index = new Index($this->dbPath, schema: new SchemaConfig(store: true));
        $index->insert([$doc]);

        $this->assertSame($doc, $index->searchBoolean('sedan')->getHit(0));
    }

    // --- Document store: rebuild ---

    public function testRebuildInheritsStoreFromExistingIndex(): void
    {
        new Index($this->dbPath, schema: new SchemaConfig(store: false))->close();

        $rebuilt = Index::rebuild($this->dbPath, function (Index $new): void {
            $new->insert([['id' => 1, 'title' => 'sedan']]);
        });

        $this->assertFalse($rebuilt->documentStoreEnabled);
    }

    public function testRebuildCanEnableStore(): void
    {
        new Index($this->dbPath, schema: new SchemaConfig(store: false))->close();

        $rebuilt = Index::rebuild($this->dbPath, function (Index $new): void {
            $new->insert([['id' => 1, 'title' => 'sedan']]);
        }, schema: new SchemaConfig(store: true));

        $this->assertTrue($rebuilt->documentStoreEnabled);
    }

    public function testRebuildCanDisableStore(): void
    {
        new Index($this->dbPath)->close();

        $rebuilt = Index::rebuild($this->dbPath, function (Index $new): void {
            $new->insert([['id' => 1, 'title' => 'sedan']]);
        }, schema: new SchemaConfig(store: false));

        $this->assertFalse($rebuilt->documentStoreEnabled);
    }

    public function testRebuildWithStoreStoresDocuments(): void
    {
        new Index($this->dbPath, schema: new SchemaConfig(store: false))->close();

        $doc     = ['id' => 1, 'title' => 'sedan'];
        $rebuilt = Index::rebuild($this->dbPath, function (Index $new) use ($doc): void {
            $new->insert([$doc]);
        }, schema: new SchemaConfig(store: true));

        $this->assertSame($doc, $rebuilt->get(1));
    }

    // --- Document store: snapshotTo ---

    public function testSnapshotPreservesDocumentStore(): void
    {
        $snapPath = sys_get_temp_dir() . '/fuzor_snap_' . uniqid() . '.db';
        try {
            $doc   = ['id' => 1, 'title' => 'sedan'];
            $write = new Index($this->dbPath, schema: new SchemaConfig(store: true));
            $write->insert([$doc]);
            $write->snapshotTo($snapPath);

            $snap = new Index($snapPath);
            $this->assertTrue($snap->documentStoreEnabled);
            $this->assertSame($doc, $snap->get(1));
            $snap->close();
        } finally {
            self::removeIndexFiles($snapPath);
        }
    }

    // --- _formatted (highlight / crop) ---

    /** The first hit's '_formatted' value for $field, asserted to be a string. */
    private function formattedField(SearchResult $result, string $field): string
    {
        $formatted = $result->getHit(0)['_formatted'] ?? null;
        $this->assertIsArray($formatted);
        $value = $formatted[$field] ?? null;
        $this->assertIsString($value);
        return $value;
    }

    public function testEscapeFormattedEscapesStoredText(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'Fast & <Furious>']]);

        $hit = $index->search('fast', new SearchOptions(
            attributesToHighlight: ['title'],
            escapeFormatted:       true,
        ))->getHit(0);

        $this->assertSame(['title' => '<mark>Fast</mark> &amp; &lt;Furious&gt;'], $hit['_formatted']);
        $this->assertSame('Fast & <Furious>', $hit['title'], 'the original field stays raw');
    }

    public function testEscapeFormattedEscapesExactlyOnce(): void
    {
        $body  = str_repeat('filler ', 40) . 'Tom & Jerry <3 needle ' . str_repeat('filler ', 40);
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'doc', 'body' => $body, 'note' => $body]]);

        $result = $index->search('needle', new SearchOptions(
            attributesToHighlight: ['body'],
            attributesToCrop:      ['body', 'note'],
            cropLength:            60,
            escapeFormatted:       true,
        ));
        $body = $this->formattedField($result, 'body');
        $note = $this->formattedField($result, 'note');

        // Cropped and highlighted.
        $this->assertStringContainsString('Tom &amp; Jerry &lt;3 <mark>needle</mark>', $body);
        $this->assertStringStartsWith('… ', $body);
        // Cropped only: escaped by the formatter itself, not by the highlighter.
        $this->assertStringContainsString('Tom &amp; Jerry &lt;3 needle', $note);
        $this->assertStringNotContainsString('&amp;amp;', $body . $note);
        $this->assertStringNotContainsString('<mark>', $note);
    }

    public function testEscapeFormattedCropOnlyIsEscaped(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'A & B needle']]);

        $formatted = $index->search('needle', new SearchOptions(
            attributesToCrop: ['title'],
            escapeFormatted:  true,
        ))->getHit(0)['_formatted'];

        $this->assertSame(['title' => 'A &amp; B needle'], $formatted);
    }

    public function testEscapeFormattedOnStripHtmlIndexFormatsVisibleText(): void
    {
        $body  = '<p>fast</p><p>delivery &amp; returns</p><script>track()</script>';
        $index = new Index($this->dbPath, schema: new SchemaConfig(stripHtml: true));
        $index->insert([['id' => 1, 'body' => $body]]);

        $escaped = $index->search('fast', new SearchOptions(attributesToHighlight: ['body'], escapeFormatted: true));
        $raw     = $index->search('fast', new SearchOptions(attributesToHighlight: ['body']));

        $this->assertSame('<mark>fast</mark> delivery &amp; returns', $this->formattedField($escaped, 'body'));
        $this->assertSame($body, $escaped->getHit(0)['body']);
        // Without escapeFormatted the stored HTML is highlighted as before.
        $this->assertSame(
            '<p><mark>fast</mark></p><p>delivery &amp; returns</p><script>track()</script>',
            $this->formattedField($raw, 'body'),
        );
    }

    public function testIndexHighlighterAndSnippeterAcceptEscape(): void
    {
        $index = new Index($this->dbPath);

        $this->assertSame('<b>a</b> &amp;', $index->highlighter('<b>', '</b>', escape: true)->highlight('a', 'a &'));
        $this->assertSame('x &lt; y', $index->snippeter(escape: true)->snippet('x', 'x < y'));
    }

    public function testFormattedHighlightSingleField(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'Mercedes Benz', 'body' => 'Great car']]);
        $result    = $index->search('mercedes', new SearchOptions(attributesToHighlight: ['title']));
        $formatted = $result->getHit(0)['_formatted'];
        $this->assertIsArray($formatted);
        $this->assertSame('<mark>Mercedes</mark> Benz', $formatted['title']);
        $this->assertArrayNotHasKey('body', $formatted);
    }

    public function testFormattedHighlightAllFields(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'Mercedes', 'body' => 'Mercedes is a brand']]);
        $result    = $index->search('mercedes', new SearchOptions(attributesToHighlight: ['*']));
        $formatted = $result->getHit(0)['_formatted'];
        $this->assertIsArray($formatted);
        $this->assertSame('<mark>Mercedes</mark>', $formatted['title']);
        $this->assertSame('<mark>Mercedes</mark> is a brand', $formatted['body']);
    }

    public function testFormattedHighlightCustomTags(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'Mercedes Benz']]);
        $result = $index->search(
            'mercedes',
            new SearchOptions(
                attributesToHighlight: ['title'],
                highlightPreTag: '<mark>',
                highlightPostTag: '</mark>',
            ),
        );
        $formatted = $result->getHit(0)['_formatted'];
        $this->assertIsArray($formatted);
        $this->assertSame('<mark>Mercedes</mark> Benz', $formatted['title']);
    }

    public function testFormattedCropSingleField(): void
    {
        $index = new Index($this->dbPath);
        $long  = 'aaa bbb ccc ddd eee fff ggg hhh iii jjj mercedes kkk lll mmm nnn ooo ppp qqq rrr sss ttt';
        $index->insert([['id' => 1, 'title' => 'car', 'body' => $long]]);
        $result    = $index->search('mercedes', new SearchOptions(attributesToCrop: ['body'], cropLength: 80));
        $formatted = $result->getHit(0)['_formatted'];
        $this->assertIsArray($formatted);
        $this->assertArrayHasKey('body', $formatted);
        $this->assertIsString($formatted['body']);
        $this->assertStringContainsStringIgnoringCase('mercedes', $formatted['body']);
        $this->assertLessThan(mb_strlen($long), mb_strlen($formatted['body']));
        $this->assertArrayNotHasKey('title', $formatted);
    }

    public function testFormattedCropThenHighlight(): void
    {
        $index = new Index($this->dbPath);
        $pre   = str_repeat('aaa bbb ', 10);  // 80 chars before the term
        $post  = str_repeat('kkk lll ', 10);  // 80 chars after the term
        $long  = $pre . 'mercedes ' . $post;
        $index->insert([['id' => 1, 'body' => $long]]);
        $result = $index->search(
            'mercedes',
            new SearchOptions(
                attributesToCrop: ['body'],
                cropLength: 80,
                attributesToHighlight: ['body'],
            ),
        );
        $formatted = $result->getHit(0)['_formatted'];
        $this->assertIsArray($formatted);
        $this->assertArrayHasKey('body', $formatted);
        $this->assertIsString($formatted['body']);
        $this->assertStringContainsString('<mark>', $formatted['body']);
        $this->assertStringContainsStringIgnoringCase('mercedes', $formatted['body']);
        // Cropped text (without tags) must be shorter than the full body.
        $stripped = strip_tags($formatted['body']);
        $this->assertLessThan(mb_strlen($long), mb_strlen($stripped));
    }

    public function testFormattedAbsentWhenNoOptionsSet(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'Mercedes Benz']]);
        $result = $index->search('mercedes');
        $this->assertArrayNotHasKey('_formatted', $result->getHit(0));
    }

    public function testFormattedAbsentWhenStoreDisabled(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(store: false));
        $index->insert([['id' => 1, 'title' => 'Mercedes Benz']]);
        $result = $index->search('mercedes', new SearchOptions(attributesToHighlight: ['title']));
        $this->assertSame(['id' => 1], $result->getHit(0));
    }

    public function testFormattedBooleanSearch(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'Mercedes Benz']]);
        $result    = $index->searchBoolean('mercedes', new SearchOptions(attributesToHighlight: ['title']));
        $formatted = $result->getHit(0)['_formatted'];
        $this->assertIsArray($formatted);
        $this->assertSame('<mark>Mercedes</mark> Benz', $formatted['title']);
    }

    // --- Facets: construction ---

    // --- Facets: insert / delete isolation ---

    public function testFacetFieldNotIndexedAsText(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['color'],
            sortableAttributes: ['color'],
        ));
        $index->insert([['id' => 1, 'title' => 'hello', 'color' => 'red']]);

        // 'red' should NOT appear in search results (it's a facet value, not a text token)
        $result = $index->search('red');
        $this->assertNotContains(1, $result->getIds());
    }

    public function testInsertSingleDocWithFacets(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['color'],
            sortableAttributes: ['color'],
        ));
        $index->insert([['id' => 1, 'title' => 'car', 'color' => 'red']]);

        $result = $index->search('car', new SearchOptions(facets: ['color']));
        $this->assertContains(1, $result->getIds());
        $this->assertSame(['red' => 1], $result->facetDistribution['color']);
    }

    public function testDeleteRemovesFacetValues(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['color'],
            sortableAttributes: ['color'],
        ));
        $index->insert([['id' => 1, 'title' => 'car', 'color' => 'red']]);
        $index->delete(1);

        $result = $index->search('car', new SearchOptions(facets: ['color']));
        $this->assertNotContains(1, $result->getIds());
        $this->assertSame([], $result->facetDistribution);
    }

    // --- Facets: bulk insert / delete ---

    public function testInsertManyStoresFacets(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['color'],
            sortableAttributes: ['color'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'car', 'color' => 'red'],
            ['id' => 2, 'title' => 'car', 'color' => 'blue'],
            ['id' => 3, 'title' => 'car', 'color' => 'red'],
        ]);

        $result = $index->search('car', new SearchOptions(facets: ['color']));
        $this->assertSame(2, $result->facetDistribution['color']['red']);
        $this->assertSame(1, $result->facetDistribution['color']['blue']);
    }

    public function testDeleteManyRemovesFacetValues(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['color'],
            sortableAttributes: ['color'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'car', 'color' => 'red'],
            ['id' => 2, 'title' => 'car', 'color' => 'blue'],
        ]);
        $index->delete(1, 2);

        $result = $index->search('car', new SearchOptions(facets: ['color']));
        $this->assertSame([], $result->facetDistribution);
    }

    // --- Facets: string filter ---

    public function testSearchWithStringSingleValueFilter(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['color'],
            sortableAttributes: ['color'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'car', 'color' => 'red'],
            ['id' => 2, 'title' => 'car', 'color' => 'blue'],
        ]);

        $result = $index->search('car', new SearchOptions(filter: ['color' => 'red']));
        $this->assertSame([1], $result->getIds());
        $this->assertSame(1, $result->totalHits);
    }

    public function testSearchWithStringMultiValueOrFilter(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['color'],
            sortableAttributes: ['color'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'car', 'color' => 'red'],
            ['id' => 2, 'title' => 'car', 'color' => 'blue'],
            ['id' => 3, 'title' => 'car', 'color' => 'green'],
        ]);

        $result = $index->search('car', new SearchOptions(filter: ['color' => ['red', 'blue']]));
        $this->assertCount(2, $result->getIds());
        $this->assertContains(1, $result->getIds());
        $this->assertContains(2, $result->getIds());
        $this->assertNotContains(3, $result->getIds());
    }

    // --- Facets: numeric range filter ---

    public function testSearchWithNumericRangeFilter(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['price'],
            sortableAttributes: ['price'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'car', 'price' => 10000],
            ['id' => 2, 'title' => 'car', 'price' => 25000],
            ['id' => 3, 'title' => 'car', 'price' => 50000],
        ]);

        $result = $index->search('car', new SearchOptions(filter: ['price' => FacetRange::between(10000, 30000)]));
        $this->assertCount(2, $result->getIds());
        $this->assertContains(1, $result->getIds());
        $this->assertContains(2, $result->getIds());
        $this->assertNotContains(3, $result->getIds());
    }

    // --- Facets: exclusion filter ---

    /**
     * Six shoes with shop-style visibility terms. Docs 3 and 6 have no visibility at all; doc 6 has no price.
     */
    private function exclusionIndex(?Config $config = null): Index
    {
        $index = new Index(
            $this->dbPath,
            schema: new SchemaConfig(
                filterableAttributes: ['visibility', 'brand', 'price', 'unused'],
                sortableAttributes: ['visibility', 'brand', 'price', 'unused'],
            ),
            config: $config,
        );
        $index->insert([
            ['id' => 1, 'title' => 'shoe', 'visibility' => ['exclude-from-search'], 'brand' => 'Nike', 'price' => 10],
            [
                'id'         => 2,
                'title'      => 'shoe',
                'visibility' => ['exclude-from-catalog', 'outofstock'],
                'brand'      => 'Adidas',
                'price'      => 20,
            ],
            ['id' => 3, 'title' => 'shoe', 'brand' => 'Nike', 'price' => 30],
            ['id' => 4, 'title' => 'shoe', 'visibility' => ['featured'], 'brand' => 'Puma', 'price' => 40],
            [
                'id'         => 5,
                'title'      => 'shoe',
                'visibility' => ['exclude-from-search', 'featured'],
                'brand'      => 'Adidas',
                'price'      => 50,
            ],
            ['id' => 6, 'title' => 'shoe', 'brand' => 'Puma'],
        ]);
        return $index;
    }

    /**
     * Run $options through search(), searchBoolean(), and a browse; each must match exactly $expectedIds.
     *
     * @param  list<int> $expectedIds
     * @return array<string, SearchResult>
     */
    private function assertFilterOnEveryPath(Index $index, SearchOptions $options, array $expectedIds): array
    {
        $results = [
            'search'        => $index->search('shoe', $options),
            'searchBoolean' => $index->searchBoolean('shoe', $options),
            'browse'        => $index->search('', $options),
        ];
        foreach ($results as $path => $result) {
            $this->assertEqualsCanonicalizing($expectedIds, $result->getIds(), $path);
            $this->assertSame(count($expectedIds), $result->totalHits, $path);
        }
        return $results;
    }

    public function testExcludeFilterRemovesDocsWithTheValueAndKeepsDocsWithoutTheField(): void
    {
        $index = $this->exclusionIndex();

        $results = $this->assertFilterOnEveryPath(
            $index,
            new SearchOptions(filter: ['visibility' => new FacetExclude('exclude-from-search')]),
            [2, 3, 4, 6],
        );
        $this->assertSame([], $results['browse']->warnings);
    }

    public function testExcludeFilterWithValueListRemovesDocsWithAnyOfThem(): void
    {
        $index = $this->exclusionIndex();

        $this->assertFilterOnEveryPath(
            $index,
            new SearchOptions(filter: ['visibility' => new FacetExclude(['outofstock', 'featured'])]),
            [1, 3, 6],
        );
    }

    public function testExcludeFilterWithRangeKeepsDocsWithoutANumericValue(): void
    {
        $index = $this->exclusionIndex();

        $this->assertFilterOnEveryPath(
            $index,
            new SearchOptions(filter: ['price' => new FacetExclude(FacetRange::between(20, 40))]),
            [1, 5, 6],
        );
    }

    public function testExcludeFilterCombinesWithPositiveFiltersInAnyOrder(): void
    {
        $index = $this->exclusionIndex();
        $exclude = new FacetExclude('exclude-from-search');

        $this->assertFilterOnEveryPath(
            $index,
            new SearchOptions(filter: ['brand' => ['Nike', 'Adidas'], 'visibility' => $exclude]),
            [2, 3],
        );
        $this->assertFilterOnEveryPath(
            $index,
            new SearchOptions(filter: ['visibility' => $exclude, 'price' => FacetRange::min(30)]),
            [3, 4],
        );
    }

    public function testExcludeFiltersOnSeveralFieldsAllApply(): void
    {
        $index = $this->exclusionIndex();

        $this->assertFilterOnEveryPath(
            $index,
            new SearchOptions(filter: [
                'visibility' => new FacetExclude('outofstock'),
                'brand'      => new FacetExclude('Nike'),
            ]),
            [4, 5, 6],
        );
    }

    public function testExcludeFilterAppliesWhenCountingItsOwnField(): void
    {
        $index = $this->exclusionIndex();
        $options = new SearchOptions(
            filter: ['visibility' => new FacetExclude('exclude-from-search')],
            facets: ['visibility', 'brand'],
        );

        foreach ($this->assertFilterOnEveryPath($index, $options, [2, 3, 4, 6]) as $path => $result) {
            $visibility = $result->facetDistribution['visibility'];
            $brand      = $result->facetDistribution['brand'];
            ksort($visibility);
            ksort($brand);
            $this->assertSame(['exclude-from-catalog' => 1, 'featured' => 1, 'outofstock' => 1], $visibility, $path);
            $this->assertSame(['Adidas' => 1, 'Nike' => 1, 'Puma' => 2], $brand, $path);
        }
    }

    public function testExcludeFilterStillAppliesToDisjunctiveCountsOfPositiveFilters(): void
    {
        $index = $this->exclusionIndex();
        $options = new SearchOptions(
            filter: ['brand' => 'Nike', 'visibility' => new FacetExclude('exclude-from-search')],
            facets: ['brand'],
        );

        foreach ($this->assertFilterOnEveryPath($index, $options, [3]) as $path => $result) {
            // Brand is counted without its own filter, but never over the excluded docs 1 and 5.
            $brand = $result->facetDistribution['brand'];
            ksort($brand);
            $this->assertSame(['Adidas' => 1, 'Nike' => 1, 'Puma' => 2], $brand, $path);
        }
    }

    public function testExcludeFilterThatExcludesNothingKeepsEveryDoc(): void
    {
        $index = $this->exclusionIndex();

        foreach (['unused' => new FacetExclude('x'), 'visibility' => new FacetExclude([])] as $field => $exclude) {
            $options = new SearchOptions(filter: [$field => $exclude], facets: ['brand']);
            foreach ($this->assertFilterOnEveryPath($index, $options, [1, 2, 3, 4, 5, 6]) as $path => $result) {
                $this->assertSame([], $result->warnings, "{$field} {$path}");
                $this->assertSame(6, array_sum($result->facetDistribution['brand']), "{$field} {$path}");
            }
            $facets = $index->facetSearch(new FacetSearchQuery(facetName: 'brand', filter: [$field => $exclude]));
            $this->assertSame(6, array_sum(array_column($facets->facetHits, 'count')), $field);
        }
    }

    public function testFacetSearchWithExcludeFilter(): void
    {
        $index = $this->exclusionIndex();
        $filter = ['visibility' => new FacetExclude('exclude-from-search')];

        foreach (['', 'shoe'] as $query) {
            $result = $index->facetSearch(new FacetSearchQuery(facetName: 'brand', q: $query, filter: $filter));
            $counts = array_column($result->facetHits, 'count', 'value');
            ksort($counts);
            $this->assertSame(['Adidas' => 1, 'Nike' => 1, 'Puma' => 2], $counts, "query '{$query}'");

            $own = $index->facetSearch(new FacetSearchQuery(facetName: 'visibility', q: $query, filter: $filter));
            $this->assertNotContains('exclude-from-search', array_column($own->facetHits, 'value'), "query '{$query}'");
        }
    }

    /**
     * Facet counts from every path, keys sorted, so the browse complement paths can be compared
     * with the search paths, which count the kept candidates directly.
     *
     * @param  array<string, SearchResult> $results
     * @return array<string, array{0: array<string, array<array-key, int>>, 1: array<string, mixed>}>
     */
    private function sortedFacets(array $results): array
    {
        return array_map(function (SearchResult $result): array {
            $distribution = $result->facetDistribution;
            foreach ($distribution as &$counts) {
                ksort($counts);
            }
            ksort($distribution);
            return [$distribution, $result->facetStats];
        }, $results);
    }

    public function testExclusionOnlyBrowseFacetCountsAreExactAtAnyCap(): void
    {
        // The cap does not change exclusion-only counts: they are exact at every cap and match
        // what the search paths count over the kept candidates when nothing caps them (cap 100,
        // run first).
        $reference = null;
        foreach ([100, 2, 1] as $cap) {
            $this->tearDown();
            $index   = $this->exclusionIndex(new Config(limits: new Limits(facetCountDocs: $cap)));
            $options = new SearchOptions(
                filter: ['brand' => new FacetExclude('Nike')],
                facets: ['brand', 'visibility', 'price'],
            );
            $results   = $this->assertFilterOnEveryPath($index, $options, [2, 4, 5, 6]);
            $facets    = $this->sortedFacets($results);
            $reference ??= $facets['search'];

            $this->assertSame([], $results['browse']->approximateFacets, "cap {$cap}");
            $this->assertSame($reference, $facets['browse'], "cap {$cap}");
            // Price 10 (doc 1) is gone, so the minimum moves up to 20.
            $this->assertSame(['min' => 20.0, 'max' => 50.0], $results['browse']->facetStats['price'], "cap {$cap}");
            $this->assertSame(['Adidas' => 2, 'Puma' => 2], $facets['browse'][0]['brand'], "cap {$cap}");
        }
    }

    /** 20 products: brand cycles Nike/Adidas/Puma/Asics, price = id, tags on some; doc 1 carries three tags. */
    private function shareIndex(): Index
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['brand', 'tags', 'price'],
            sortableAttributes: ['price'],
        ));
        $brands = ['Nike', 'Adidas', 'Puma', 'Asics'];
        $docs   = [];
        for ($i = 1; $i <= 20; $i++) {
            $docs[] = ['id' => $i, 'title' => 'shoe', 'brand' => $brands[$i % 4], 'price' => $i]
                + match (true) {
                    $i === 1  => ['tags' => ['hidden', 'archived', 'sale']],
                    $i <= 3   => ['tags' => ['hidden']],
                    $i <= 6   => ['tags' => ['sale']],
                    default   => [],
                };
        }
        $index->insert($docs);
        return $index;
    }

    /** @return array<string, array{0: array<string, FacetExclude>, 1: non-empty-list<int>}> */
    public static function excludedShareProvider(): array
    {
        return [
            // 3 of 20 excluded: subtracted from the whole-index counts; doc 1 matches three times.
            'few excluded'  => [
                [
                    'tags'  => new FacetExclude(['hidden', 'archived']),
                    'price' => new FacetExclude(new FacetRange(lte: 1)),
                ],
                range(4, 20),
            ],
            // 15 of 20 excluded: the kept rows are counted directly.
            'most excluded' => [
                ['brand' => new FacetExclude(['Nike', 'Adidas', 'Asics'])],
                [2, 6, 10, 14, 18],
            ],
        ];
    }

    /**
     * @param array<string, FacetExclude> $filter
     * @param non-empty-list<int>         $kept
     */
    #[DataProvider('excludedShareProvider')]
    public function testExclusionOnlyFacetCountsAreExactWhateverShareIsExcluded(array $filter, array $kept): void
    {
        $index   = $this->shareIndex();
        $options = new SearchOptions(filter: $filter, facets: ['brand', 'tags', 'price'], limit: 50);

        $results = $this->assertFilterOnEveryPath($index, $options, $kept);
        $facets  = $this->sortedFacets($results);

        $this->assertSame($facets['search'], $facets['browse']);
        $this->assertSame([], $results['browse']->approximateFacets);
        $priceStats = ['min' => (float) min($kept), 'max' => (float) max($kept)];
        $this->assertSame($priceStats, $results['browse']->facetStats['price']);
        $brands   = ['Nike', 'Adidas', 'Puma', 'Asics'];
        $expected = array_count_values(array_map(fn(int $i): string => $brands[$i % 4], $kept));
        ksort($expected);
        $this->assertSame($expected, $facets['browse'][0]['brand']);
    }

    /** @return array<string, array{0: array<string, FacetExclude|FacetRange|list<string>|string>, 1: list<int>}> */
    public static function mixedExclusionProvider(): array
    {
        return [
            // 3 excluded rows against 5 driver rows: counted as Adidas minus the hidden Adidas docs.
            'one positive'                 => [
                ['brand' => 'Adidas', 'tags' => new FacetExclude('hidden')],
                [5, 9, 13, 17],
            ],
            // Doc 1 holds both tags: the positive count must not count it twice.
            'multi-valued value list'      => [
                ['tags' => ['hidden', 'sale'], 'brand' => new FacetExclude('Nike')],
                [1, 2, 3, 5, 6],
            ],
            // Docs 1 and 2 match both exclusions.
            'overlapping exclusions'       => [
                [
                    'brand' => ['Adidas', 'Puma'],
                    'tags'  => new FacetExclude('hidden'),
                    'price' => new FacetExclude(FacetRange::max(2)),
                ],
                [5, 6, 9, 10, 13, 14, 17, 18],
            ],
            // Two positive conditions: the positive count is a query of its own.
            'two positives'                => [
                ['brand' => ['Adidas', 'Puma'], 'price' => FacetRange::max(15), 'tags' => new FacetExclude('hidden')],
                [5, 6, 9, 10, 13, 14],
            ],
            // 18 excluded rows against 5 driver rows: probed per Adidas doc.
            'exclusion larger than driver' => [
                ['brand' => 'Adidas', 'price' => new FacetExclude(FacetRange::min(3))],
                [1],
            ],
        ];
    }

    /**
     * @param array<string, FacetExclude|FacetRange|list<string>|string> $filter
     * @param list<int>                                                  $expected
     */
    #[DataProvider('mixedExclusionProvider')]
    public function testBrowseTotalWithPositiveFiltersAndExclusionsIsExact(array $filter, array $expected): void
    {
        $this->assertFilterOnEveryPath($this->shareIndex(), new SearchOptions(filter: $filter, limit: 50), $expected);
    }

    public function testExclusionOnlyBrowseStatsAppearWhenOnlyNumbersRemain(): void
    {
        $reference = null;
        foreach ([100, 1] as $cap) {
            $this->tearDown();
            $index = new Index(
                $this->dbPath,
                schema: new SchemaConfig(
                    filterableAttributes: ['size', 'group'],
                    sortableAttributes: ['size', 'group'],
                ),
                config: new Config(limits: new Limits(facetCountDocs: $cap)),
            );
            $index->insert([
                ['id' => 1, 'title' => 'shoe', 'size' => 'L', 'group' => 'a'],
                ['id' => 2, 'title' => 'shoe', 'size' => 10, 'group' => 'b'],
                ['id' => 3, 'title' => 'shoe', 'size' => 20, 'group' => 'b'],
                ['id' => 4, 'title' => 'shoe', 'size' => 'L', 'group' => 'a'],
            ]);
            $options = new SearchOptions(filter: ['group' => new FacetExclude('a')], facets: ['size']);
            $facets     = $this->sortedFacets($this->assertFilterOnEveryPath($index, $options, [2, 3]));
            $reference ??= $facets['search'];

            $this->assertSame($reference, $facets['browse'], "cap {$cap}");
            $this->assertSame(['size' => ['min' => 10.0, 'max' => 20.0]], $facets['browse'][1], "cap {$cap}");
        }
    }

    public function testExclusionOnlyBrowseTotalCountsOverlappingExclusionsOnce(): void
    {
        $index = $this->exclusionIndex();

        // Doc 1 matches both exclusions, doc 5 matches two values of the first one.
        $this->assertFilterOnEveryPath(
            $index,
            new SearchOptions(filter: [
                'visibility' => new FacetExclude(['exclude-from-search', 'featured']),
                'brand'      => new FacetExclude('Nike'),
            ]),
            [2, 6],
        );
    }

    public function testFacetSearchExclusionOnlyWithPrefix(): void
    {
        $index = $this->exclusionIndex();

        $result = $index->facetSearch(new FacetSearchQuery(
            facetName:  'brand',
            facetQuery: 'a',
            filter:     ['visibility' => new FacetExclude('exclude-from-search')],
        ));

        $this->assertSame([['value' => 'Adidas', 'count' => 1]], $result->facetHits);
    }

    public function testBrowseExcludeFilterShapesAgree(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['price', 'color', 'brand'],
            sortableAttributes: ['price', 'color', 'brand'],
        ));
        $index->insert($this->browseCatalog());

        // Broad (probed walk): everything but red. Selective (materialised IN): 1 of 12 left, once
        // driven by a positive filter and once by exclusions alone.
        $broad    = $index->search('', new SearchOptions(filter: ['color' => new FacetExclude('red')], limit: 3));
        $positive = $index->search('', new SearchOptions(
            filter: ['color' => 'red', 'brand' => new FacetExclude('Zeta')],
        ));
        $onlyExclusions = $index->search('', new SearchOptions(
            filter: ['color' => new FacetExclude('blue'), 'brand' => new FacetExclude('Zeta')],
        ));

        $this->assertSame([11, 10, 8], $broad->getIds());
        $this->assertSame(8, $broad->totalHits);
        $this->assertSame([3], $positive->getIds());
        $this->assertSame([3], $onlyExclusions->getIds());
        $this->assertSame(1, $onlyExclusions->totalHits);
    }

    public function testBrowseDistinctWithExcludeFilter(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['price', 'color', 'brand'],
            sortableAttributes: ['price', 'color', 'brand'],
        ));
        $index->insert($this->browseCatalog());

        $result = $index->search('', new SearchOptions(
            filter:   ['color' => new FacetExclude('blue')],
            sort:     ['price:asc'],
            distinct: 'brand',
        ));

        $this->assertSame([3, 6], $result->getIds());
        $this->assertSame(2, $result->totalHits);
    }

    // --- Facets: counts ---

    public function testSearchFacetCountsStringFacet(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['color'],
            sortableAttributes: ['color'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'car', 'color' => 'red'],
            ['id' => 2, 'title' => 'car', 'color' => 'red'],
            ['id' => 3, 'title' => 'car', 'color' => 'blue'],
        ]);

        $result = $index->search('car', new SearchOptions(facets: ['color']));
        $this->assertSame(2, $result->facetDistribution['color']['red']);
        $this->assertSame(1, $result->facetDistribution['color']['blue']);
        $this->assertNull($result->facetDistribution['color']['green'] ?? null);
    }

    public function testSearchFacetCountsNumericFacet(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['price'],
            sortableAttributes: ['price'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'car', 'price' => 10000.0],
            ['id' => 2, 'title' => 'car', 'price' => 20000.0],
            ['id' => 3, 'title' => 'car', 'price' => 30000.0],
        ]);

        $result = $index->search('car', new SearchOptions(facets: ['price']));
        $this->assertSame(1, $result->facetDistribution['price'][10000]);
        $this->assertSame(1, $result->facetDistribution['price'][20000]);
        $this->assertSame(1, $result->facetDistribution['price'][30000]);
        $this->assertSame(['min' => 10000.0, 'max' => 30000.0], $result->facetStats['price']);
    }

    public function testFacetStatsKeepAZeroMinOrMax(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['price', 'delta'],
            sortableAttributes: ['price', 'delta'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'item', 'price' => 0, 'delta' => -10],
            ['id' => 2, 'title' => 'item', 'price' => 5, 'delta' => 0],
            ['id' => 3, 'title' => 'item', 'price' => 15.5, 'delta' => -2.5],
        ]);

        // A browse counts each key with a whole-key scan, a search with the doc-driven join.
        foreach (['browse' => '', 'search' => 'item'] as $path => $query) {
            $stats = $index->search($query, new SearchOptions(facets: ['price', 'delta']))->facetStats;
            $this->assertSame(['min' => 0.0, 'max' => 15.5], $stats['price'], $path);
            $this->assertSame(['min' => -10.0, 'max' => 0.0], $stats['delta'], $path);
        }
    }

    public function testFacetDistributionRespectMaxValuesPerFacet(): void
    {
        $index = new Index(
            $this->dbPath,
            config: new Config(maxValuesPerFacet: 2),
            schema: new SchemaConfig(filterableAttributes: ['color'], sortableAttributes: ['color']),
        );
        $index->insert([
            ['id' => 1, 'title' => 'car', 'color' => 'red'],
            ['id' => 2, 'title' => 'car', 'color' => 'red'],
            ['id' => 3, 'title' => 'car', 'color' => 'blue'],
            ['id' => 4, 'title' => 'car', 'color' => 'green'],
        ]);

        $result = $index->search('car', new SearchOptions(
            facets: ['color'],
            sortFacetValuesBy: ['*' => FacetOrder::Count],
        ));
        // Top 2 by count: red (2), then one of blue/green (1 each)
        $this->assertCount(2, $result->facetDistribution['color']);
        $this->assertSame(2, $result->facetDistribution['color']['red']);
    }

    public function testFacetDistributionUnlimitedWhenMaxValuesPerFacetIsZero(): void
    {
        $index = new Index(
            $this->dbPath,
            config: new Config(maxValuesPerFacet: 0),
            schema: new SchemaConfig(filterableAttributes: ['color'], sortableAttributes: ['color']),
        );
        $index->insert([
            ['id' => 1, 'title' => 'car', 'color' => 'red'],
            ['id' => 2, 'title' => 'car', 'color' => 'blue'],
            ['id' => 3, 'title' => 'car', 'color' => 'green'],
        ]);

        $result = $index->search('car', new SearchOptions(facets: ['color']));
        $this->assertCount(3, $result->facetDistribution['color']);
    }

    // --- Facets: disjunctive counts ---

    public function testDisjunctiveFacetCountsShowAllValuesWhenFiltered(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['color'],
            sortableAttributes: ['color'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'car', 'color' => 'red'],
            ['id' => 2, 'title' => 'car', 'color' => 'blue'],
            ['id' => 3, 'title' => 'car', 'color' => 'red'],
        ]);

        // Filter by 'red' but count against the full result set for the 'color' key
        $result = $index->search('car', new SearchOptions(filter: ['color' => 'red'], facets: ['color']));
        // Disjunctive: both 'red' (2) and 'blue' (1) should appear even though filter is active
        $this->assertSame(2, $result->facetDistribution['color']['red']);
        $this->assertSame(1, $result->facetDistribution['color']['blue']);
    }

    public function testDisjunctiveCountsOverCandidatesWithSeveralOwnFilters(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['color', 'size', 'brand', 'stock'],
        ));
        $colors = ['red', 'blue', 'green'];
        $sizes  = ['s', 'm', 'l', 'xl'];
        $docs   = [];
        /** @var array<int, array{car: bool, values: array<string, list<string>>}> $truth */
        $truth = [];
        for ($id = 1; $id <= 60; $id++) {
            $values = ['brand' => ['b' . ($id % 5)], 'stock' => [$id % 3 === 0 ? 'out' : 'in']];
            if ($id % 11 !== 0) {
                $values['color'] = $id % 4 === 0
                    ? [$colors[$id % 3], $colors[($id + 1) % 3]]
                    : [$colors[$id % 3]];
            }
            if ($id % 13 !== 0) {
                $values['size'] = [$sizes[$id % 4]];
            }
            $docs[]     = ['id' => $id, 'title' => $id % 7 === 0 ? 'lamp' : 'car', ...$values];
            $truth[$id] = ['car' => $id % 7 !== 0, 'values' => $values];
        }
        $index->insert($docs);
        $filter = [
            'color' => ['red', 'green'],
            'size'  => 'm',
            'stock' => 'in',
            'brand' => new FacetExclude('b2'),
        ];
        $wanted = ['color' => ['red', 'green'], 'size' => ['m'], 'stock' => ['in']];
        $expected = ['color' => [], 'size' => [], 'brand' => []];
        foreach (array_keys($expected) as $key) {
            foreach ($truth as ['car' => $car, 'values' => $values]) {
                $passes = $car && $values['brand'] !== ['b2'];
                foreach ($wanted as $field => $list) {
                    $passes = $passes && ($field === $key || array_intersect($values[$field] ?? [], $list) !== []);
                }
                foreach ($passes ? $values[$key] ?? [] : [] as $value) {
                    $expected[$key][$value] = ($expected[$key][$value] ?? 0) + 1;
                }
            }
            ksort($expected[$key]);
        }
        $options = new SearchOptions(asYouType: false, filter: $filter, facets: ['color', 'size', 'brand']);
        foreach ([$index->search('car', $options), $index->searchBoolean('car', $options)] as $result) {
            $this->assertSame(['color', 'size', 'brand'], array_keys($result->facetDistribution));
            $actual = $result->facetDistribution;
            foreach ($actual as &$counts) {
                ksort($counts);
            }
            unset($counts);
            $this->assertSame($expected, $actual);
        }
    }

    // --- Facets: multi-value per document ---

    public function testMultiValueFacetOnSingleDocument(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['color'],
            sortableAttributes: ['color'],
        ));
        $index->insert([['id' => 1, 'title' => 'car', 'color' => ['red', 'blue']]]);

        $result = $index->search('car', new SearchOptions(facets: ['color']));
        $this->assertSame(1, $result->facetDistribution['color']['red']);
        $this->assertSame(1, $result->facetDistribution['color']['blue']);
    }

    // --- Facets: boolean search ---

    public function testSearchBooleanWithFilter(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['color'],
            sortableAttributes: ['color'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'car sedan', 'color' => 'red'],
            ['id' => 2, 'title' => 'car coupe', 'color' => 'blue'],
        ]);

        $result = $index->searchBoolean('car', new SearchOptions(filter: ['color' => 'red']));
        $this->assertSame([1], $result->getIds());
        $this->assertSame(1, $result->totalHits);
    }

    public function testSearchBooleanWithFacetCounts(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['color'],
            sortableAttributes: ['color'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'car', 'color' => 'red'],
            ['id' => 2, 'title' => 'car', 'color' => 'blue'],
        ]);

        $result = $index->searchBoolean('car', new SearchOptions(facets: ['color']));
        $this->assertSame(1, $result->facetDistribution['color']['red']);
        $this->assertSame(1, $result->facetDistribution['color']['blue']);
    }

    // --- Facets: no data for requested key ---

    public function testFacetCountsEmptyWhenNoFacetData(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(filterableAttributes: ['color']));
        $index->insert([['id' => 1, 'title' => 'car']]);

        $result = $index->search('car', new SearchOptions(facets: ['color']));
        $this->assertSame([], $result->facetDistribution);
    }

    // --- facetSearch ---

    public function testFacetSearchReturnsAllValuesOrderedByCountDesc(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['genre'],
            sortableAttributes: ['genre'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'doc', 'genre' => 'Action'],
            ['id' => 2, 'title' => 'doc', 'genre' => 'Action'],
            ['id' => 3, 'title' => 'doc', 'genre' => 'Drama'],
        ]);

        $result = $index->facetSearch(new FacetSearchQuery(facetName: 'genre'));

        $this->assertSame(2, count($result));
        $this->assertSame([
            ['value' => 'Action', 'count' => 2],
            ['value' => 'Drama',  'count' => 1],
        ], $result->facetHits);
    }

    public function testFacetSearchPrefixMatchesCaseInsensitively(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['genre'],
            sortableAttributes: ['genre'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'doc', 'genre' => 'Science Fiction'],
            ['id' => 2, 'title' => 'doc', 'genre' => 'Action'],
        ]);

        $result = $index->facetSearch(new FacetSearchQuery(facetName: 'genre', facetQuery: 'sc'));

        $this->assertCount(1, $result);
        $this->assertSame('Science Fiction', $result->facetHits[0]['value']);
        $this->assertSame('sc', $result->facetQuery);
    }

    public function testFacetSearchPrefixUppercaseInputMatchesMixedCaseValues(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['genre'],
            sortableAttributes: ['genre'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'doc', 'genre' => 'Science Fiction'],
            ['id' => 2, 'title' => 'doc', 'genre' => 'Action'],
        ]);

        $result = $index->facetSearch(new FacetSearchQuery(facetName: 'genre', facetQuery: 'SC'));

        $this->assertCount(1, $result);
        $this->assertSame('Science Fiction', $result->facetHits[0]['value']);
    }

    public function testFacetSearchPrefixNoMatchReturnsEmpty(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['genre'],
            sortableAttributes: ['genre'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'doc', 'genre' => 'Action'],
        ]);

        $result = $index->facetSearch(new FacetSearchQuery(facetName: 'genre', facetQuery: 'zzz'));

        $this->assertSame([], $result->facetHits);
    }

    public function testFacetSearchEmptyPrefixReturnsAllValues(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['genre'],
            sortableAttributes: ['genre'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'doc', 'genre' => 'Action'],
            ['id' => 2, 'title' => 'doc', 'genre' => 'Drama'],
        ]);

        $result = $index->facetSearch(new FacetSearchQuery(facetName: 'genre', facetQuery: ''));

        $this->assertCount(2, $result);
    }

    public function testFacetSearchLikeSpecialCharsInPrefixAreEscaped(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['tag'],
            sortableAttributes: ['tag'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'doc', 'tag' => '50%_off'],
            ['id' => 2, 'title' => 'doc', 'tag' => 'sale'],
        ]);

        // Without escaping, '%' would wildcard-match everything; '_' would match any char.
        $result = $index->facetSearch(new FacetSearchQuery(facetName: 'tag', facetQuery: '50%'));

        $this->assertCount(1, $result);
        $this->assertSame('50%_off', $result->facetHits[0]['value']);
    }

    public function testFacetSearchFtsQueryRestrictsCandidateDocs(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['genre'],
            sortableAttributes: ['genre'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'adventure movie', 'genre' => 'Action'],
            ['id' => 2, 'title' => 'drama film',      'genre' => 'Drama'],
        ]);

        $result = $index->facetSearch(new FacetSearchQuery(facetName: 'genre', q: 'adventure'));

        $this->assertCount(1, $result);
        $this->assertSame('Action', $result->facetHits[0]['value']);
        $this->assertSame(1, $result->facetHits[0]['count']);
    }

    public function testFacetSearchFtsQueryMultiKeywordRequiresBothWords(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['genre'],
            sortableAttributes: ['genre'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'space adventure', 'genre' => 'Action'],   // matches both
            ['id' => 2, 'title' => 'space opera',     'genre' => 'Drama'],    // matches 'space' only
            ['id' => 3, 'title' => 'time adventure',  'genre' => 'Comedy'],   // matches 'adventure' only
        ]);

        $result = $index->facetSearch(new FacetSearchQuery(facetName: 'genre', q: 'space adventure'));

        $values = array_column($result->facetHits, 'value');
        $this->assertContains('Action', $values);
        $this->assertNotContains('Drama', $values);
        $this->assertNotContains('Comedy', $values);
    }

    public function testFacetSearchFtsQueryPhraseIsApplied(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['genre'],
            sortableAttributes: ['genre'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'science fiction film', 'genre' => 'Sci-Fi'],  // phrase present, adjacent
            ['id' => 2, 'title' => 'fiction about science', 'genre' => 'Drama'],  // words present but not adjacent
        ]);

        $result = $index->facetSearch(new FacetSearchQuery(facetName: 'genre', q: '"science fiction"'));

        $values = array_column($result->facetHits, 'value');
        $this->assertContains('Sci-Fi', $values);
        $this->assertNotContains('Drama', $values);
    }

    public function testFacetSearchFtsQueryNoMatchReturnsEmpty(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['genre'],
            sortableAttributes: ['genre'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'adventure', 'genre' => 'Action'],
        ]);

        $result = $index->facetSearch(new FacetSearchQuery(facetName: 'genre', q: 'zzznomatch'));

        $this->assertSame([], $result->facetHits);
    }

    public function testFacetSearchWhitespaceOnlyQueryIsEquivalentToNoRestriction(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['genre'],
            sortableAttributes: ['genre'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'doc', 'genre' => 'Action'],
            ['id' => 2, 'title' => 'doc', 'genre' => 'Drama'],
        ]);

        $result = $index->facetSearch(new FacetSearchQuery(facetName: 'genre', q: '   '));

        $this->assertCount(2, $result);
    }

    public function testFacetSearchStringFilterRestrictsCandidateDocs(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['genre', 'lang'],
            sortableAttributes: ['genre', 'lang'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'doc', 'genre' => 'Action', 'lang' => 'en'],
            ['id' => 2, 'title' => 'doc', 'genre' => 'Drama',  'lang' => 'fr'],
        ]);

        $result = $index->facetSearch(new FacetSearchQuery(facetName: 'genre', filter: ['lang' => 'en']));

        $this->assertCount(1, $result);
        $this->assertSame('Action', $result->facetHits[0]['value']);
    }

    public function testFacetSearchNumericRangeFilterRestrictsCandidateDocs(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['genre', 'year'],
            sortableAttributes: ['genre', 'year'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'doc', 'genre' => 'Action', 'year' => 2010],
            ['id' => 2, 'title' => 'doc', 'genre' => 'Drama',  'year' => 1990],
        ]);

        $result = $index->facetSearch(new FacetSearchQuery(
            facetName: 'genre',
            filter:    ['year' => FacetRange::min(2000)],
        ));

        $this->assertCount(1, $result);
        $this->assertSame('Action', $result->facetHits[0]['value']);
    }

    public function testFacetSearchFtsAndFilterAndPrefixCombined(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['genre', 'year'],
            sortableAttributes: ['genre', 'year'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'space adventure', 'genre' => 'Science Fiction', 'year' => 2010],
            ['id' => 2, 'title' => 'space adventure', 'genre' => 'Action',          'year' => 2010],
            ['id' => 3, 'title' => 'space adventure', 'genre' => 'Science Fiction', 'year' => 1990],
            ['id' => 4, 'title' => 'comedy film',     'genre' => 'Science Fiction', 'year' => 2010],
        ]);

        // prefix 'sc' + FTS 'space adventure' + year >= 2000 → only id 1 qualifies
        $result = $index->facetSearch(new FacetSearchQuery(
            facetName: 'genre',
            facetQuery: 'sc',
            q: 'space adventure',
            filter: ['year' => FacetRange::min(2000)],
        ));

        $this->assertCount(1, $result);
        $this->assertSame('Science Fiction', $result->facetHits[0]['value']);
        $this->assertSame(1, $result->facetHits[0]['count']);
    }

    public function testFacetSearchLimitCapsResults(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['genre'],
            sortableAttributes: ['genre'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'doc', 'genre' => 'Action'],
            ['id' => 2, 'title' => 'doc', 'genre' => 'Action'],
            ['id' => 3, 'title' => 'doc', 'genre' => 'Drama'],
            ['id' => 4, 'title' => 'doc', 'genre' => 'Comedy'],
        ]);

        $result = $index->facetSearch(new FacetSearchQuery(facetName: 'genre', limit: 2));

        $this->assertCount(2, $result);
        // Top value by count must be first
        $this->assertSame('Action', $result->facetHits[0]['value']);
    }

    public function testFacetSearchFilterWithoutQueryIsExact(): void
    {
        $index = new Index(
            $this->dbPath,
            schema: new SchemaConfig(filterableAttributes: ['genre', 'color'], sortableAttributes: ['genre', 'color']),
        );
        $docs = [];
        for ($i = 1; $i <= 7; $i++) {
            $docs[] = ['id' => $i, 'title' => 'doc', 'genre' => $i % 2 !== 0 ? 'Action' : 'Drama', 'color' => 'red'];
        }
        $index->insert($docs);

        $result = $index->facetSearch(new FacetSearchQuery(facetName: 'genre', filter: ['color' => 'red']));

        $this->assertSame(
            [['value' => 'Action', 'count' => 4], ['value' => 'Drama', 'count' => 3]],
            $result->facetHits,
        );
    }

    public function testFacetSearchQueryWithNoMatchesReturnsEmptyWithFilter(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['genre', 'color'],
            sortableAttributes: ['genre', 'color'],
        ));
        $index->insert([['id' => 1, 'title' => 'doc', 'genre' => 'Action', 'color' => 'red']]);

        $result = $index->facetSearch(new FacetSearchQuery(
            facetName: 'genre',
            q:     'nothingmatches',
            filter:    ['color' => 'red'],
        ));

        $this->assertSame([], $result->facetHits);
    }

    public function testFacetSearchDeclaredButUnpopulatedFieldDoesNotWarn(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['genre', 'year'],
            sortableAttributes: ['genre', 'year'],
        ));
        $index->insert([['id' => 1, 'title' => 'doc', 'genre' => 'Action']]);

        $result = $index->facetSearch(new FacetSearchQuery(facetName: 'year'));

        $this->assertSame([], $result->facetHits);
        $this->assertSame([], $result->warnings);
    }

    public function testFacetSearchEmptyIndexReturnsEmpty(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['genre'],
            sortableAttributes: ['genre'],
        ));

        $result = $index->facetSearch(new FacetSearchQuery(facetName: 'genre'));

        $this->assertSame([], $result->facetHits);
    }

    public function testFacetSearchMultiValueFacetCountsEachValueOnce(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['tag'],
            sortableAttributes: ['tag'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'doc', 'tag' => ['php', 'search']],
            ['id' => 2, 'title' => 'doc', 'tag' => ['php', 'sqlite']],
        ]);

        $result = $index->facetSearch(new FacetSearchQuery(facetName: 'tag'));

        $counts = array_column($result->facetHits, 'count', 'value');
        $this->assertSame(2, $counts['php']);
        $this->assertSame(1, $counts['search']);
        $this->assertSame(1, $counts['sqlite']);
    }

    public function testFacetSearchPrefixOnNumericFacetMatchesStringRepresentation(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['year'],
            sortableAttributes: ['year'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'doc', 'year' => 2010],
            ['id' => 2, 'title' => 'doc', 'year' => 2014],
            ['id' => 3, 'title' => 'doc', 'year' => 1990],
        ]);

        $result = $index->facetSearch(new FacetSearchQuery(facetName: 'year', facetQuery: '201'));

        $values = array_column($result->facetHits, 'value');
        $this->assertContains('2010', $values);
        $this->assertContains('2014', $values);
        $this->assertNotContains('1990', $values);
    }

    public function testFacetSearchMultiValueOrFilterRestrictsCandidateDocs(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['genre', 'lang'],
            sortableAttributes: ['genre', 'lang'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'doc', 'genre' => 'Action', 'lang' => 'en'],
            ['id' => 2, 'title' => 'doc', 'genre' => 'Drama',  'lang' => 'fr'],
            ['id' => 3, 'title' => 'doc', 'genre' => 'Comedy', 'lang' => 'de'],
        ]);

        $result = $index->facetSearch(new FacetSearchQuery(facetName: 'genre', filter: ['lang' => ['en', 'fr']]));

        $values = array_column($result->facetHits, 'value');
        $this->assertContains('Action', $values);
        $this->assertContains('Drama', $values);
        $this->assertNotContains('Comedy', $values);
    }

    public function testFacetSearchResultIsIterable(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['genre'],
            sortableAttributes: ['genre'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'doc', 'genre' => 'Action'],
            ['id' => 2, 'title' => 'doc', 'genre' => 'Drama'],
        ]);

        $result   = $index->facetSearch(new FacetSearchQuery(facetName: 'genre'));
        $iterated = [];
        foreach ($result as $hit) {
            $iterated[] = $hit['value'];
        }

        $this->assertContains('Action', $iterated);
        $this->assertContains('Drama', $iterated);
    }

    public function testFacetSearchResultToArray(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['genre'],
            sortableAttributes: ['genre'],
        ));
        $index->insert([['id' => 1, 'title' => 'doc', 'genre' => 'Action']]);

        $arr = $index->facetSearch(new FacetSearchQuery(facetName: 'genre', facetQuery: 'ac'))->toArray();

        $this->assertArrayHasKey('facetHits', $arr);
        $this->assertArrayHasKey('facetQuery', $arr);
        $this->assertSame('ac', $arr['facetQuery']);
        $this->assertSame([['value' => 'Action', 'count' => 1]], $arr['facetHits']);
        $this->assertSame([], $arr['warnings']);
    }

    // --- filterableAttributes / sortableAttributes / searchableAttributes schema persistence ---

    public function testFacetFieldsPersistedAcrossReopen(): void
    {
        new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['color', 'brand'],
            sortableAttributes: ['color', 'brand'],
        ))->close();

        $index = new Index($this->dbPath);
        $this->assertSame(['color', 'brand'], $index->filterableAttributes);
    }

    public function testSearchableFieldsPersistedAcrossReopen(): void
    {
        new Index($this->dbPath, schema: new SchemaConfig(searchableAttributes: ['title', 'description']))->close();

        $index = new Index($this->dbPath);
        $this->assertSame(['title', 'description'], $index->searchableAttributes);
    }

    public function testNullSearchableFieldsRoundTrips(): void
    {
        new Index($this->dbPath)->close();

        $index = new Index($this->dbPath);
        $this->assertNull($index->searchableAttributes);
    }

    public function testEmptySearchableFieldsMeansNothingTokenized(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(searchableAttributes: []));
        $index->insert([['id' => 1, 'title' => 'car']]);

        $this->assertSame([], $index->search('car')->getIds());
    }

    public function testFacetFieldNotReturnedByFts(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['color'],
            sortableAttributes: ['color'],
        ));
        $index->insert([['id' => 1, 'title' => 'car', 'color' => 'scarlet']]);

        $this->assertSame([], $index->search('scarlet')->getIds());
        $this->assertSame([1], $index->search('car')->getIds());
    }

    public function testSearchableFieldsRestrictsTokenization(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(searchableAttributes: ['title']));
        $index->insert([['id' => 1, 'title' => 'car', 'sku' => 'ABC-123']]);

        $this->assertSame([1], $index->search('car')->getIds());
        $this->assertSame([], $index->search('ABC')->getIds());
    }

    public function testFieldInBothFacetAndSearchableIsIndexedAndFaceted(): void
    {
        $schema = new SchemaConfig(
            filterableAttributes: ['brand'],
            sortableAttributes: ['brand'],
            searchableAttributes: ['title', 'brand'],
        );
        $index  = new Index($this->dbPath, schema: $schema);
        $index->insert([['id' => 1, 'title' => 'watch', 'brand' => 'Casio']]);

        // brand is searchable
        $this->assertSame([1], $index->search('casio')->getIds());
        // brand is also faceted
        $result = $index->search('casio', new SearchOptions(facets: ['brand']));
        $this->assertSame(1, $result->facetDistribution['brand']['Casio']);
    }

    public function testRebuildInheritsFacetAndSearchableFields(): void
    {
        new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['color'],
            sortableAttributes: ['color'],
            searchableAttributes: ['title'],
        ))->close(); // phpcs:ignore

        Index::rebuild($this->dbPath, function (Index $idx): void {
            $idx->insert([['id' => 1, 'title' => 'car', 'color' => 'red']]);
        });

        $index = new Index($this->dbPath);
        $this->assertSame(['color'], $index->filterableAttributes);
        $this->assertSame(['title'], $index->searchableAttributes);
    }

    public function testStoredOnlyFieldAppearsInDocumentStore(): void
    {
        $doc   = ['id' => 1, 'title' => 'car', 'image_url' => 'https://example.com/car.jpg'];
        $index = new Index($this->dbPath, schema: new SchemaConfig(store: true, searchableAttributes: ['title']));
        $index->insert([$doc]);

        // image_url is stored but not indexed
        $this->assertSame([], $index->search('example')->getIds());
        $this->assertSame($doc, $index->get(1));
    }

    // --- Facets: rebuild ---

    public function testRebuildPreservesFacets(): void
    {
        new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['color'],
            sortableAttributes: ['color'],
        ))->close();

        Index::rebuild($this->dbPath, function (Index $idx): void {
            $idx->insert([['id' => 1, 'title' => 'car', 'color' => 'red']]);
        });

        $index = new Index($this->dbPath);
        $this->assertSame(['color'], $index->filterableAttributes);
    }

    // --- Facets: clear ---

    public function testClearRemovesFacetValues(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['color'],
            sortableAttributes: ['color'],
        ));
        $index->insert([['id' => 1, 'title' => 'car', 'color' => 'red']]);
        $index->clear();

        $result = $index->search('car', new SearchOptions(facets: ['color']));
        $this->assertSame([], $result->facetDistribution);
    }

    // --- Sort ---

    public function testSortByNumericFacetAsc(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['price'],
            sortableAttributes: ['price'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'product', 'price' => 30],
            ['id' => 2, 'title' => 'product', 'price' => 10],
            ['id' => 3, 'title' => 'product', 'price' => 20],
        ]);
        $this->assertSame([2, 3, 1], $index->search('product', new SearchOptions(sort: ['price:asc']))->getIds());
    }

    public function testSortByNumericFacetDesc(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['price'],
            sortableAttributes: ['price'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'product', 'price' => 30],
            ['id' => 2, 'title' => 'product', 'price' => 10],
            ['id' => 3, 'title' => 'product', 'price' => 20],
        ]);
        $this->assertSame([1, 3, 2], $index->search('product', new SearchOptions(sort: ['price:desc']))->getIds());
    }

    public function testSortByStringFacetAsc(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['brand'],
            sortableAttributes: ['brand'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'product', 'brand' => 'Nike'],
            ['id' => 2, 'title' => 'product', 'brand' => 'Adidas'],
            ['id' => 3, 'title' => 'product', 'brand' => 'Puma'],
        ]);
        $this->assertSame([2, 1, 3], $index->search('product', new SearchOptions(sort: ['brand:asc']))->getIds());
    }

    public function testSortByStringFacetDesc(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['brand'],
            sortableAttributes: ['brand'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'product', 'brand' => 'Nike'],
            ['id' => 2, 'title' => 'product', 'brand' => 'Adidas'],
            ['id' => 3, 'title' => 'product', 'brand' => 'Puma'],
        ]);
        $this->assertSame([3, 1, 2], $index->search('product', new SearchOptions(sort: ['brand:desc']))->getIds());
    }

    public function testSortDirectionCaseInsensitive(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['price'],
            sortableAttributes: ['price'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'product', 'price' => 30],
            ['id' => 2, 'title' => 'product', 'price' => 10],
        ]);
        $this->assertSame([2, 1], $index->search('product', new SearchOptions(sort: ['price:ASC']))->getIds());
    }

    public function testSortNullsLastAsc(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['price'],
            sortableAttributes: ['price'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'product', 'price' => 10],
            ['id' => 2, 'title' => 'product'],
            ['id' => 3, 'title' => 'product', 'price' => 5],
        ]);
        $this->assertSame([3, 1, 2], $index->search('product', new SearchOptions(sort: ['price:asc']))->getIds());
    }

    public function testSortNullsLastDesc(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['price'],
            sortableAttributes: ['price'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'product', 'price' => 10],
            ['id' => 2, 'title' => 'product'],
            ['id' => 3, 'title' => 'product', 'price' => 5],
        ]);
        $this->assertSame([1, 3, 2], $index->search('product', new SearchOptions(sort: ['price:desc']))->getIds());
    }

    public function testSortMultiKey(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['category', 'price'],
            sortableAttributes: ['category', 'price'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'product', 'category' => 'b', 'price' => 20],
            ['id' => 2, 'title' => 'product', 'category' => 'a', 'price' => 30],
            ['id' => 3, 'title' => 'product', 'category' => 'a', 'price' => 10],
            ['id' => 4, 'title' => 'product', 'category' => 'b', 'price' => 5],
        ]);
        $result = $index->search('product', new SearchOptions(sort: ['category:asc', 'price:asc']));
        $this->assertSame([3, 2, 4, 1], $result->getIds());
    }

    public function testSortWithFacetFilter(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['category', 'price'],
            sortableAttributes: ['category', 'price'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'product', 'category' => 'a', 'price' => 20],
            ['id' => 2, 'title' => 'product', 'category' => 'b', 'price' => 10],
            ['id' => 3, 'title' => 'product', 'category' => 'a', 'price' => 5],
        ]);
        $result = $index->search('product', new SearchOptions(filter: ['category' => 'a'], sort: ['price:asc']));
        $this->assertSame([3, 1], $result->getIds());
        $this->assertSame(2, $result->totalHits);
    }

    public function testSortDoesNotAffectHitsCount(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['price'],
            sortableAttributes: ['price'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'product', 'price' => 30],
            ['id' => 2, 'title' => 'product', 'price' => 10],
            ['id' => 3, 'title' => 'product', 'price' => 20],
        ]);
        $this->assertSame(
            $index->search('product')->totalHits,
            $index->search('product', new SearchOptions(sort: ['price:asc']))->totalHits,
        );
    }

    public function testSortDoesNotAffectFacetCounts(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['price', 'color'],
            sortableAttributes: ['price', 'color'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'product', 'price' => 30, 'color' => 'red'],
            ['id' => 2, 'title' => 'product', 'price' => 10, 'color' => 'blue'],
            ['id' => 3, 'title' => 'product', 'price' => 20, 'color' => 'red'],
        ]);
        $this->assertSame(
            $index->search('product', new SearchOptions(facets: ['color']))->facetDistribution,
            $index->search('product', new SearchOptions(facets: ['color'], sort: ['price:asc']))->facetDistribution,
        );
    }

    public function testSortWithPagination(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['price'],
            sortableAttributes: ['price'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'product', 'price' => 40],
            ['id' => 2, 'title' => 'product', 'price' => 10],
            ['id' => 3, 'title' => 'product', 'price' => 30],
            ['id' => 4, 'title' => 'product', 'price' => 20],
        ]);
        $page1 = $index->search('product', new SearchOptions(limit: 2, offset: 0, sort: ['price:asc']));
        $page2 = $index->search('product', new SearchOptions(limit: 2, offset: 2, sort: ['price:asc']));
        $this->assertSame([2, 4], $page1->getIds());
        $this->assertSame([3, 1], $page2->getIds());
    }

    /** An index with 'brand' filterable only, 'price' sortable only, and 'size' in both lists. */
    private function fieldContractIndex(): Index
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['brand', 'size'],
            sortableAttributes: ['price', 'size'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'product', 'brand' => 'Nike', 'price' => 30, 'size' => 'M'],
            ['id' => 2, 'title' => 'product', 'brand' => 'Adidas', 'price' => 10, 'size' => 'L'],
            ['id' => 3, 'title' => 'product', 'brand' => 'Nike', 'price' => 20, 'size' => 'L'],
        ]);
        return $index;
    }

    /** @return iterable<string, array{0: SearchOptions, 1: string}> */
    public static function undeclaredFieldReferences(): iterable
    {
        yield 'sort undeclared' => [new SearchOptions(sort: ['weight:asc']), "Sort field 'weight' is not sortable"];
        yield 'sort on a filterable-only field' => [
            new SearchOptions(sort: ['brand:asc']),
            "Sort field 'brand' is not sortable",
        ];
        yield 'sort id without declaring it' => [
            new SearchOptions(sort: ['id:asc']),
            "Sort field 'id' is not sortable",
        ];
        yield 'second sort spec undeclared' => [
            new SearchOptions(sort: ['price:asc', 'title:asc']),
            "Sort field 'title'",
        ];
        yield 'filter undeclared' => [
            new SearchOptions(filter: ['color' => 'red']),
            "Filter field 'color' is not filterable",
        ];
        yield 'filter on a sortable-only field' => [
            new SearchOptions(filter: ['price' => '10']),
            "Filter field 'price' is not filterable",
        ];
        yield 'exclusion on an undeclared field' => [
            new SearchOptions(filter: ['tags' => new FacetExclude('x')]),
            "Filter field 'tags' is not filterable",
        ];
        yield 'facets undeclared' => [
            new SearchOptions(facets: ['brand', 'color']),
            "Facet field 'color' is not filterable",
        ];
        yield 'facets on a sortable-only field' => [
            new SearchOptions(facets: ['price']),
            "Facet field 'price' is not filterable",
        ];
        yield 'distinct undeclared' => [new SearchOptions(distinct: 'sku'), "Distinct field 'sku' is not filterable"];
        yield 'distinct on a sortable-only field' => [
            new SearchOptions(distinct: 'price'),
            "Distinct field 'price' is not filterable",
        ];
    }

    #[DataProvider('undeclaredFieldReferences')]
    public function testUndeclaredFieldReferenceThrowsOnEveryPath(SearchOptions $options, string $message): void
    {
        $index = $this->fieldContractIndex();
        $paths = [
            'search'        => fn() => $index->search('product', $options),
            'searchBoolean' => fn() => $index->searchBoolean('product', $options),
            'browse'        => fn() => $index->search('', $options),
        ];
        foreach ($paths as $path => $run) {
            try {
                $run();
                $this->fail("{$path}: expected a QueryException");
            } catch (QueryException $e) {
                $this->assertStringContainsString($message, $e->getMessage(), $path);
            }
        }
    }

    public function testUndeclaredFieldMessageListsTheDeclaredFields(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage(
            "Sort field 'brand' is not sortable. Declare it in SchemaConfig::\$sortableAttributes when creating"
            . ' the index (declared: price, size).',
        );
        $this->fieldContractIndex()->search('', new SearchOptions(sort: ['brand:asc']));
    }

    public function testUndeclaredFieldMessageWithNoDeclaredFields(): void
    {
        $index = new Index($this->dbPath);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('(declared: none)');
        $index->search('', new SearchOptions(filter: ['color' => 'red']));
    }

    /** @return iterable<string, array{0: FacetSearchQuery, 1: string}> */
    public static function undeclaredFacetSearchReferences(): iterable
    {
        yield 'facetName undeclared' => [
            new FacetSearchQuery(facetName: 'color'),
            "Facet field 'color' is not filterable",
        ];
        yield 'facetName sortable-only' => [
            new FacetSearchQuery(facetName: 'price'),
            "Facet field 'price' is not filterable",
        ];
        yield 'filter undeclared' => [
            new FacetSearchQuery(facetName: 'brand', filter: ['color' => 'red']),
            "Filter field 'color' is not filterable",
        ];
        yield 'exclusion undeclared' => [
            new FacetSearchQuery(facetName: 'brand', q: 'product', filter: ['tags' => new FacetExclude('x')]),
            "Filter field 'tags' is not filterable",
        ];
    }

    #[DataProvider('undeclaredFacetSearchReferences')]
    public function testFacetSearchUndeclaredFieldThrows(FacetSearchQuery $query, string $message): void
    {
        $index = $this->fieldContractIndex();

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage($message);
        $index->facetSearch($query);
    }

    public function testSortableOnlyAndFilterableOnlyFieldsWork(): void
    {
        $index = $this->fieldContractIndex();

        $sorted = $index->search('product', new SearchOptions(filter: ['brand' => 'Nike'], sort: ['price:asc']));
        $this->assertSame([3, 1], $sorted->getIds());
        $this->assertSame([], $sorted->warnings);
        $browse = $index->search('', new SearchOptions(
            filter: ['size' => 'L'],
            facets: ['brand', 'size'],
            sort: ['size:asc', 'price:desc'],
        ));
        $this->assertSame([3, 2], $browse->getIds());
        $this->assertSame(['Adidas' => 1, 'Nike' => 1], $browse->facetDistribution['brand']);
        $this->assertSame(
            [['value' => 'Adidas', 'count' => 1], ['value' => 'Nike', 'count' => 2]],
            $index->facetSearch(new FacetSearchQuery(facetName: 'brand'))->facetHits,
        );
    }

    public function testFilterableAndSortableFieldsAreNotTokenised(): void
    {
        $index = $this->fieldContractIndex();

        $this->assertSame([], $index->search('nike', new SearchOptions(asYouType: false))->getIds());
        $this->assertSame([], $index->search('adidas', new SearchOptions(asYouType: false))->getIds());
    }

    public function testDeclaredButUnpopulatedFieldIsNotAnError(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['color'],
            sortableAttributes: ['weight'],
        ));
        $index->insert([['id' => 1, 'title' => 'product']]);

        $result = $index->search('product', new SearchOptions(
            filter: ['color' => new FacetExclude('red')],
            facets: ['color'],
            sort: ['weight:asc'],
            distinct: 'color',
        ));

        $this->assertSame([1], $result->getIds());
        $this->assertSame([], $result->facetDistribution);
        $this->assertSame([], $result->warnings);
        $this->assertSame([], $index->facetSearch(new FacetSearchQuery(facetName: 'color'))->facetHits);
    }

    /**
     * A distinct total over more matches than the key's scan share counts only the matches'
     * values: the key is read whole there, and the other documents' values must not count.
     */
    public function testDistinctTotalOverManyMatchesCountsOnlyTheirValues(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(filterableAttributes: ['group']));
        $docs  = [];
        for ($id = 1; $id <= 2400; $id++) {
            $docs[] = $id <= 1200
                ? ['id' => $id, 'title' => 'alpha', 'group' => 'g' . ($id % 10)]
                : ['id' => $id, 'title' => 'beta', 'group' => "other{$id}"];
        }
        $index->insert($docs);
        $capped = new Index($this->dbPath, config: new Config(
            limits: new Limits(candidatesPerWord: 50),
        ), readonly: true);

        $result = $capped->search('alpha', new SearchOptions(asYouType: false, distinct: 'group'));

        $this->assertFalse($result->exhaustive);
        $this->assertSame(10, $result->totalHits);
    }

    public function testSortDeclaredButUnpopulatedFieldDoesNotWarn(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['price', 'weight'],
            sortableAttributes: ['price', 'weight'],
        ));
        $index->insert([['id' => 1, 'title' => 'product', 'price' => 10]]);

        $result = $index->search('product', new SearchOptions(sort: ['weight:asc']));

        $this->assertSame([1], $result->getIds());
        $this->assertSame([], $result->warnings);
    }

    public function testSortByIdWhenDeclaredAsFacetField(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['id'],
            sortableAttributes: ['id'],
        ));
        $index->insert([
            ['id' => 3, 'title' => 'product red'],
            ['id' => 1, 'title' => 'product product'],
            ['id' => 20, 'title' => 'product'],
        ]);
        $index->insert([['id' => 7, 'title' => 'product blue']]);

        foreach (['search', 'searchBoolean'] as $method) {
            foreach (['', 'product'] as $query) {
                $asc  = $index->$method($query, new SearchOptions(sort: ['id:asc']));
                $desc = $index->$method($query, new SearchOptions(sort: ['id:desc']));
                $this->assertSame([1, 3, 7, 20], $asc->getIds(), "{$method}('{$query}') asc");
                $this->assertSame([20, 7, 3, 1], $desc->getIds(), "{$method}('{$query}') desc");
                $this->assertSame([], $asc->warnings);
            }
        }
    }

    public function testSortNumbersBeforeStringsInBothDirections(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['size'],
            sortableAttributes: ['size'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'product', 'size' => 'M'],
            ['id' => 2, 'title' => 'product', 'size' => 42],
            ['id' => 3, 'title' => 'product', 'size' => 'L'],
            ['id' => 4, 'title' => 'product', 'size' => 38],
            ['id' => 5, 'title' => 'product'],
        ]);

        $asc  = $index->search('product', new SearchOptions(sort: ['size:asc']))->getIds();
        $desc = $index->search('product', new SearchOptions(sort: ['size:desc']))->getIds();

        $this->assertSame([4, 2, 3, 1, 5], $asc);
        $this->assertSame([2, 4, 1, 3, 5], $desc);
    }

    public function testSortNumericLookingStringsCompareAsBytes(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['code'],
            sortableAttributes: ['code'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'product', 'code' => '9'],
            ['id' => 2, 'title' => 'product', 'code' => '10'],
            ['id' => 3, 'title' => 'product', 'code' => '100'],
        ]);

        $result = $index->search('product', new SearchOptions(sort: ['code:asc']));

        $this->assertSame([2, 3, 1], $result->getIds());
    }

    /** @return iterable<string, array{0: string}> */
    public static function sortPaths(): iterable
    {
        yield 'search' => ['search'];
        yield 'searchBoolean' => ['boolean'];
        yield 'browse' => ['browse'];
    }

    /** @return list<int> */
    private function sortedIds(Index $index, string $path, SearchOptions $options): array
    {
        $result = match ($path) {
            'search'  => $index->search('product', $options),
            'boolean' => $index->searchBoolean('product', $options),
            default   => $index->search('', $options),
        };
        return $result->getIds();
    }

    #[DataProvider('sortPaths')]
    public function testSortStringsIgnoreCaseButNotAccents(string $path): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(sortableAttributes: ['name']));
        $index->insert([
            ['id' => 1, 'title' => 'product', 'name' => 'apple'],
            ['id' => 2, 'title' => 'product', 'name' => 'Zebra'],
            ['id' => 3, 'title' => 'product', 'name' => 'Éclair'],
            ['id' => 4, 'title' => 'product', 'name' => 'Banana'],
            ['id' => 5, 'title' => 'product', 'name' => 'ÖL'],
            ['id' => 6, 'title' => 'product', 'name' => 'öko'],
        ]);

        // 'é' and 'ö' sort after 'z' (accents are not folded); 'ÖL' folds to 'öl', after 'öko'.
        $this->assertSame([1, 4, 2, 3, 6, 5], $this->sortedIds($index, $path, new SearchOptions(sort: ['name:asc'])));
        $this->assertSame([5, 6, 3, 2, 4, 1], $this->sortedIds($index, $path, new SearchOptions(sort: ['name:desc'])));
    }

    #[DataProvider('sortPaths')]
    public function testSortValuesDifferingOnlyInCaseTie(string $path): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(sortableAttributes: ['name', 'rank']));
        $index->insert([
            ['id' => 1, 'title' => 'product', 'name' => 'apple', 'rank' => 2],
            ['id' => 2, 'title' => 'product', 'name' => 'APPLE', 'rank' => 1],
            ['id' => 3, 'title' => 'product', 'name' => 'Apple', 'rank' => 3],
            ['id' => 4, 'title' => 'product', 'name' => 'apricot', 'rank' => 0],
        ]);

        $asc  = new SearchOptions(sort: ['name:asc', 'rank:asc']);
        $desc = new SearchOptions(sort: ['name:desc', 'rank:desc']);

        $this->assertSame([2, 1, 3, 4], $this->sortedIds($index, $path, $asc));
        $this->assertSame([4, 3, 1, 2], $this->sortedIds($index, $path, $desc));
    }

    #[DataProvider('sortPaths')]
    public function testMultiValueSortUsesFoldedExtremes(string $path): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(sortableAttributes: ['tags']));
        $index->insert([
            ['id' => 1, 'title' => 'product', 'tags' => ['banana', 'Zulu']],
            ['id' => 2, 'title' => 'product', 'tags' => ['Apple', 'mango']],
            ['id' => 3, 'title' => 'product', 'tags' => ['cherry', 'CHERRY']],
        ]);

        // Ascending by the smallest folded value, descending by the largest.
        $this->assertSame([2, 1, 3], $this->sortedIds($index, $path, new SearchOptions(sort: ['tags:asc'])));
        $this->assertSame([1, 2, 3], $this->sortedIds($index, $path, new SearchOptions(sort: ['tags:desc'])));
    }

    /** @return list<array{0: int, 1: string, 2: int}> rows of sort_keys, read straight from the file */
    private function sortKeyRows(): array
    {
        $stmt = new \PDO('sqlite:' . $this->dbPath)
            ->query('SELECT key_id, sort_key, doc_id FROM sort_keys ORDER BY 1, 2, 3');
        $this->assertNotFalse($stmt);
        /** @var list<array{0: int, 1: string, 2: int}> $rows */
        $rows = $stmt->fetchAll(\PDO::FETCH_NUM);
        return $rows;
    }

    public function testSortKeysAreKeptOnlyForSortableStrings(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['brand', 'color'],
            sortableAttributes: ['brand', 'price'],
        ));
        $index->insert([['id' => 1, 'title' => 'a', 'brand' => 'Nike', 'color' => 'Red', 'price' => 5]]);
        $index->insert([
            ['id' => 2, 'title' => 'b', 'brand' => ['ACME', 'acme', 'Zeta'], 'color' => 'Blue', 'price' => 7],
            ['id' => 3, 'title' => 'c', 'brand' => 'Óscar'],
        ]);
        // Only brand (a sortable string field): no color (filterable only), no price (numeric).
        $rows = $this->sortKeyRows();

        $this->assertCount(1, array_unique(array_column($rows, 0)));
        $this->assertSame(
            [['acme', 2], ['nike', 1], ['zeta', 2], ['óscar', 3]],
            array_map(static fn(array $r): array => [$r[1], $r[2]], $rows),
        );
    }

    public function testSortKeysFollowUpdatesDeletesAndClear(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(sortableAttributes: ['brand']));
        $index->insert([
            ['id' => 1, 'title' => 'a', 'brand' => 'Nike'],
            ['id' => 2, 'title' => 'b', 'brand' => 'Puma'],
            ['id' => 3, 'title' => 'c', 'brand' => 'Fila'],
        ]);

        $index->update([['id' => 1, 'title' => 'a', 'brand' => 'Asics']]);
        $index->upsert([['id' => 2, 'title' => 'b']]);
        $index->delete(3);
        $this->assertSame([[1, 'asics', 1]], $this->sortKeyRows());

        $index->upsert([
            ['id' => 4, 'title' => 'd', 'brand' => 'Umbro'],
            ['id' => 5, 'title' => 'e', 'brand' => 'Kappa'],
        ]);
        $index->delete(1, 4);
        $this->assertSame([[1, 'kappa', 5]], $this->sortKeyRows());

        $index->clear();
        $this->assertSame([], $this->sortKeyRows());
    }

    public function testDistinctGroupsByExactValueNotSortKey(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['brand'],
            sortableAttributes: ['brand'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'product', 'brand' => 'Nike'],
            ['id' => 2, 'title' => 'product', 'brand' => 'nike'],
        ]);

        $result = $index->search('', new SearchOptions(sort: ['brand:asc'], distinct: 'brand'));

        $this->assertSame([1, 2], $result->getIds());
    }

    public function testSortMixedStringsIsIndependentOfInsertionOrder(): void
    {
        // Loose comparison compared '9' and '10' numerically but '10a' byte-wise, which is not
        // a total order: the result depended on the order candidates arrived in.
        $orders = [];
        foreach ([['9', '10', '10a'], ['10a', '10', '9'], ['10', '10a', '9']] as $n => $codes) {
            $index = new Index($this->dbPath, force: true, schema: new SchemaConfig(
                filterableAttributes: ['code'],
                sortableAttributes: ['code'],
            ));
            $docs  = [];
            foreach ($codes as $i => $code) {
                $docs[] = ['id' => $i + 1, 'title' => 'product', 'code' => $code];
            }
            $index->insert($docs);
            $hits = $index->search('product', new SearchOptions(
                sort: ['code:asc'],
                attributesToRetrieve: ['code'],
            ))->hits;
            $orders[$n] = array_column($hits, 'code');
            $index->close();
        }

        $this->assertSame(['10', '10a', '9'], $orders[0]);
        $this->assertSame($orders[0], $orders[1]);
        $this->assertSame($orders[0], $orders[2]);
    }

    public function testSortMultiValueFieldUsesSmallestAscAndLargestDesc(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['size'],
            sortableAttributes: ['size'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'product', 'size' => [1, 50]],
            ['id' => 2, 'title' => 'product', 'size' => [10]],
            ['id' => 3, 'title' => 'product', 'size' => [20, 30]],
        ]);

        $asc  = $index->search('product', new SearchOptions(sort: ['size:asc']))->getIds();
        $desc = $index->search('product', new SearchOptions(sort: ['size:desc']))->getIds();

        $this->assertSame([1, 2, 3], $asc);
        $this->assertSame([1, 3, 2], $desc);
    }

    public function testSortOnBooleanSearch(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['price'],
            sortableAttributes: ['price'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'product', 'price' => 30],
            ['id' => 2, 'title' => 'product', 'price' => 10],
            ['id' => 3, 'title' => 'product', 'price' => 20],
        ]);
        $result = $index->searchBoolean('product', new SearchOptions(sort: ['price:asc']));
        $this->assertSame([2, 3, 1], $result->getIds());
    }

    public function testSortBooleanNullsLast(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['price'],
            sortableAttributes: ['price'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'product', 'price' => 10],
            ['id' => 2, 'title' => 'product'],
            ['id' => 3, 'title' => 'product', 'price' => 5],
        ]);
        $result = $index->searchBoolean('product', new SearchOptions(sort: ['price:asc']));
        $this->assertSame([3, 1, 2], $result->getIds());
    }

    public function testSortInvalidSpecThrowsOnSearch(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['price'],
            sortableAttributes: ['price'],
        ));
        $index->insert([['id' => 1, 'title' => 'product', 'price' => 10]]);
        $this->expectException(\InvalidArgumentException::class);
        $index->search('product', new SearchOptions(sort: ['price_asc']));
    }

    public function testSortInvalidDirectionThrows(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['price'],
            sortableAttributes: ['price'],
        ));
        $index->insert([['id' => 1, 'title' => 'product', 'price' => 10]]);
        $this->expectException(\InvalidArgumentException::class);
        $index->search('product', new SearchOptions(sort: ['price:up']));
    }

    public function testSortInvalidSpecThrowsOnBoolean(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['price'],
            sortableAttributes: ['price'],
        ));
        $index->insert([['id' => 1, 'title' => 'product', 'price' => 10]]);
        $this->expectException(\InvalidArgumentException::class);
        $index->searchBoolean('product', new SearchOptions(sort: ['price:up']));
    }

    public function testEmptySortIsNoop(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['price'],
            sortableAttributes: ['price'],
        ));
        $index->insert([['id' => 1, 'title' => 'product', 'price' => 10]]);
        $this->assertContains(1, $index->search('product', new SearchOptions(sort: []))->getIds());
    }

    // --- Browse (empty phrase) ---

    public function testBrowseEmptyPhraseReturnsAllDocsInsertionOrderDesc(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'apple'],
            ['id' => 2, 'title' => 'banana'],
            ['id' => 3, 'title' => 'cherry'],
        ]);
        $this->assertSame([3, 2, 1], $index->search('')->getIds());
    }

    public function testBrowseWhitespaceOnlyPhraseRoutes(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'apple'],
            ['id' => 2, 'title' => 'banana'],
        ]);
        $this->assertSame([2, 1], $index->search('   ')->getIds());
    }

    public function testBrowseEmptyIndexReturnsEmptyResult(): void
    {
        $index = new Index($this->dbPath);
        $result = $index->search('');
        $this->assertSame([], $result->getIds());
        $this->assertSame(0, $result->totalHits);
    }

    public function testBrowseTotalHits(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'apple'],
            ['id' => 2, 'title' => 'banana'],
            ['id' => 3, 'title' => 'cherry'],
        ]);
        $this->assertSame(3, $index->search('')->totalHits);
    }

    public function testBrowsePagination(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'a'],
            ['id' => 2, 'title' => 'b'],
            ['id' => 3, 'title' => 'c'],
            ['id' => 4, 'title' => 'd'],
        ]);
        $result = $index->search('', new SearchOptions(limit: 2, offset: 1));
        $this->assertSame([3, 2], $result->getIds());
        $this->assertSame(4, $result->totalHits);
    }

    public function testBrowseWithSort(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['price'],
            sortableAttributes: ['price'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'a', 'price' => 30],
            ['id' => 2, 'title' => 'b', 'price' => 10],
            ['id' => 3, 'title' => 'c', 'price' => 20],
        ]);
        $this->assertSame([2, 3, 1], $index->search('', new SearchOptions(sort: ['price:asc']))->getIds());
    }

    public function testBrowseWithFilter(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['category'],
            sortableAttributes: ['category'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'a', 'category' => 'shoes'],
            ['id' => 2, 'title' => 'b', 'category' => 'shirts'],
            ['id' => 3, 'title' => 'c', 'category' => 'shoes'],
        ]);
        $result = $index->search('', new SearchOptions(filter: ['category' => 'shoes']));
        $this->assertSame([3, 1], $result->getIds());
        $this->assertSame(2, $result->totalHits);
    }

    public function testBrowseWithFacetCounts(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['color'],
            sortableAttributes: ['color'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'a', 'color' => 'red'],
            ['id' => 2, 'title' => 'b', 'color' => 'blue'],
            ['id' => 3, 'title' => 'c', 'color' => 'red'],
        ]);
        $result = $index->search('', new SearchOptions(facets: ['color']));
        $this->assertSame(['blue' => 1, 'red' => 2], $result->facetDistribution['color']);
    }

    public function testBrowseViaBooleanSearch(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'apple'],
            ['id' => 2, 'title' => 'banana'],
        ]);
        $this->assertSame([2, 1], $index->searchBoolean('')->getIds());
    }

    public function testBrowseSortAndFilter(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['category', 'price'],
            sortableAttributes: ['category', 'price'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'a', 'category' => 'shoes', 'price' => 50],
            ['id' => 2, 'title' => 'b', 'category' => 'shirts', 'price' => 20],
            ['id' => 3, 'title' => 'c', 'category' => 'shoes', 'price' => 30],
        ]);
        $result = $index->search('', new SearchOptions(filter: ['category' => 'shoes'], sort: ['price:asc']));
        $this->assertSame([3, 1], $result->getIds());
    }

    // --- Browse: exact SQL path ---

    /**
     * Twelve products; the oldest are the cheapest, so a newest-first candidate window misses them.
     *
     * @return list<array<string, mixed>>
     */
    private function browseCatalog(): array
    {
        $docs = [];
        for ($i = 1; $i <= 12; $i++) {
            $docs[] = [
                'id'    => $i,
                'title' => 'product',
                'price' => $i * 10,
                'color' => $i % 3 === 0 ? 'red' : 'blue',
                'brand' => $i <= 4 ? 'Acme' : 'Zeta',
            ];
        }
        return $docs;
    }

    public function testBrowseIsExactBeyondCandidateCaps(): void
    {
        $index = new Index(
            $this->dbPath,
            schema: new SchemaConfig(
                filterableAttributes: ['price', 'color', 'brand'],
                sortableAttributes: ['price', 'color', 'brand'],
            ),
            config: new Config(limits: new Limits(facetCountDocs: 2)),
        );
        $index->insert($this->browseCatalog());

        $sorted = $index->search('', new SearchOptions(sort: ['price:asc'], limit: 3));
        $this->assertSame([1, 2, 3], $sorted->getIds());
        $this->assertSame(12, $sorted->totalHits);

        $filtered = $index->search('', new SearchOptions(filter: ['color' => 'blue'], facets: ['color']));
        $this->assertSame(8, $filtered->totalHits);
        $this->assertSame([11, 10, 8, 7, 5, 4, 2, 1], $filtered->getIds());
        // Disjunctive with no other filter: counted over the whole index, so exact at any size.
        $this->assertSame(['blue' => 8, 'red' => 4], $filtered->facetDistribution['color']);

        $unfiltered = $index->search('', new SearchOptions(facets: ['brand']));
        $this->assertSame(['Acme' => 4, 'Zeta' => 8], $unfiltered->facetDistribution['brand']);
    }

    public function testBrowseFilteredFacetCountsUnderCapAreExact(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['price', 'color', 'brand'],
            sortableAttributes: ['price', 'color', 'brand'],
        ));
        $index->insert($this->browseCatalog());

        $result = $index->search('', new SearchOptions(filter: ['color' => 'blue'], facets: ['brand', 'color']));

        $this->assertSame(['Acme' => 3, 'Zeta' => 5], $result->facetDistribution['brand']);
        $this->assertSame(['blue' => 8, 'red' => 4], $result->facetDistribution['color']);
    }

    public function testBrowseFilteredFacetCountsAreCappedLikeSearch(): void
    {
        $index = new Index(
            $this->dbPath,
            schema: new SchemaConfig(
                filterableAttributes: ['price', 'color', 'brand'],
                sortableAttributes: ['price', 'color', 'brand'],
            ),
            config: new Config(limits: new Limits(facetCountDocs: 3)),
        );
        // A product without a color keeps the color filter a capped positive one (complementSelections()).
        $index->insert([...$this->browseCatalog(), ['id' => 13, 'title' => 'product', 'brand' => 'Acme']]);

        $result = $index->search('', new SearchOptions(filter: ['color' => 'blue'], facets: ['brand']));

        $this->assertSame(8, $result->totalHits);
        $this->assertSame(3, array_sum($result->facetDistribution['brand']));
    }

    public function testBrowseCountsOtherKeysExactlyWhenAFilteredKeysCountIsCapped(): void
    {
        $docs = [
            ['id' => 1, 'gender' => 'Men', 'color' => 'Blue', 'brand' => 'a'],
            ['id' => 2, 'gender' => 'Men', 'color' => 'Blue', 'brand' => 'a'],
            ['id' => 3, 'gender' => 'Men', 'color' => 'Red', 'brand' => 'b'],
            ['id' => 4, 'gender' => 'Men', 'color' => 'Black', 'brand' => 'c'],
            ['id' => 5, 'gender' => 'Men', 'color' => 'Black', 'brand' => 'd'],
            ['id' => 6, 'gender' => 'Women', 'color' => 'Black', 'brand' => 'e'],
            // Without gender and color: both filters stay positive value lists (complementSelections()).
            ['id' => 7, 'brand' => 'f'],
        ];
        $options = new SearchOptions(filter: ['gender' => 'Men', 'color' => 'Black'], facets: ['color', 'brand']);
        $schema  = new SchemaConfig(filterableAttributes: ['gender', 'color', 'brand']);

        $index = new Index($this->dbPath, schema: $schema);
        $index->insert($docs);
        $exact = $index->search('', $options);
        $this->assertSame(['Black' => 2, 'Blue' => 2, 'Red' => 1], $exact->facetDistribution['color']);
        $this->assertSame(['c' => 1, 'd' => 1], $exact->facetDistribution['brand']);
        $this->assertSame([], $exact->approximateFacets);
        $index->close();

        // The 5 Men documents exceed the cap of 3, so color is counted over the newest 3 (ids 5,
        // 4, 3); the 2 documents with both filters are under it and their brands stay exact.
        Index::remove($this->dbPath);
        $capped = new Index($this->dbPath, config: new Config(limits: new Limits(facetCountDocs: 3)), schema: $schema);
        $capped->insert($docs);
        $result = $capped->search('', $options);
        $this->assertSame(['Black' => 2, 'Red' => 1], $result->facetDistribution['color']);
        $this->assertSame(['c' => 1, 'd' => 1], $result->facetDistribution['brand']);
        $this->assertSame(['color'], $result->approximateFacets);
        $this->assertSame(2, $result->totalHits);
    }

    public function testBrowseFacetStatsWithFilter(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['price', 'color', 'brand'],
            sortableAttributes: ['price', 'color', 'brand'],
        ));
        $index->insert($this->browseCatalog());

        $result = $index->search('', new SearchOptions(filter: ['brand' => 'Zeta'], facets: ['price', 'brand']));

        $this->assertSame(['min' => 50.0, 'max' => 120.0], $result->facetStats['price']);
        $this->assertCount(8, $result->facetDistribution['price']);
        $this->assertArrayNotHasKey('brand', $result->facetStats);
    }

    public function testBrowseSortMatchesInMemorySortReference(): void
    {
        // The SQL walk must order exactly like sortDocIdsBySpecs(), which searchBoolean() uses
        // over the same candidates: mixed types, multi-value fields, missing values, ties,
        // secondary specs, both filter shapes (probed for broad filters, IN for selective), and
        // exclusions, which the walk probes with NOT EXISTS.
        $schema = new SchemaConfig(
            filterableAttributes: ['size', 'group', 'color', 'unused'],
            sortableAttributes: ['size', 'group', 'color', 'unused'],
        );
        $index  = new Index($this->dbPath, schema: $schema);
        $sizes  = [7, 'L', [3, 40], 12, null, 'M', 7, [2.5, 'XL'], 30, null];
        $sizes  = [...$sizes, 'S', 12, 7, [15, 1], 'L', 22, null, 9, 3, 'M'];
        // Mixed case: 'l' ties with 'L', 'xs' sorts between 'S'/'s' and 'XL'; 'Ä' after all ASCII.
        $sizes  = [...$sizes, 'l', 's', ['xs', 'M'], 'Ä', ['m', 'Xl'], 'ä'];
        $docs   = [];
        foreach ($sizes as $i => $size) {
            $doc = [
                'id'    => $i + 1,
                'title' => 'product',
                'group' => ['a', 'b', 'c'][$i % 3],
                'color' => $i % 7 === 0 ? 'red' : 'blue',
            ];
            if ($size !== null) {
                $doc['size'] = $size;
            }
            $docs[] = $doc;
        }
        $index->insert($docs);

        $sorts   = [
            ['size:asc'],
            ['size:desc'],
            ['group:asc', 'size:desc'],
            ['group:desc', 'size:asc'],
            ['size:asc', 'group:desc'],
            ['unused:asc', 'size:desc'],
        ];
        $filters = [
            [],
            ['group' => ['a', 'b']],
            ['color' => 'red'],
            ['size' => FacetRange::between(3, 20)],
            ['size' => new FacetExclude(['L', 'M'])],
            ['size' => ['l', 'L', 'Ä']],
            ['size' => new FacetExclude(FacetRange::between(3, 20))],
            ['color' => new FacetExclude('blue'), 'group' => ['a', 'b']],
            ['group' => new FacetExclude('c'), 'color' => new FacetExclude('red')],
        ];
        $pages   = [[0, 5], [3, 4], [0, 100], [17, 5]];
        foreach ($sorts as $sort) {
            foreach ($filters as $filter) {
                foreach ($pages as [$offset, $limit]) {
                    $options  = new SearchOptions(filter: $filter, sort: $sort, offset: $offset, limit: $limit);
                    $expected = $index->searchBoolean('product', $options);
                    $actual   = $index->search('', $options);
                    $label    = json_encode([$sort, $filter, $offset, $limit]);
                    $this->assertSame($expected->getIds(), $actual->getIds(), "ids {$label}");
                    $this->assertSame($expected->totalHits, $actual->totalHits, "totalHits {$label}");
                }
            }
        }
    }

    public function testBudgetedSortedBrowseWalkMatchesTheReference(): void
    {
        // A sorted browse walks the sort field's index while the expected walk is short, and
        // stops after SORTED_WALK_ROWS_PER_MATCH rows per match (here 2 × 60 = 120) to
        // materialise instead. Group x holds the 60 highest prices, so price:asc pages cut the
        // walk after 120 rows of group y and fall back; price:desc fills within the budget. Its
        // documents also carry string sizes and missing sizes, so the size walk crosses phases.
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['group', 'size', 'price'],
            sortableAttributes: ['price', 'size', 'group'],
        ));
        $docs = [];
        for ($i = 1; $i <= 200; $i++) {
            $doc = ['id' => $i, 'title' => 'product', 'price' => $i, 'group' => $i > 140 ? 'x' : 'y'];
            $size = match ($i % 4) {
                0 => $i % 9,
                1 => ['S', 'm', 'L'][$i % 3],
                2 => null,
                default => [$i % 5, 'XL'],
            };
            if ($size !== null) {
                $doc['size'] = $size;
            }
            $docs[] = $doc;
        }
        $index->insert($docs);

        $filters = [
            ['group' => 'x'],
            ['group' => 'y'],
            ['group' => 'x', 'price' => FacetRange::min(150)],
            ['group' => new FacetExclude('y')],
        ];
        $sorts   = [['price:asc'], ['price:desc'], ['size:asc'], ['size:desc', 'price:asc'], ['group:asc', 'size:asc']];
        $pages   = [[0, 5], [10, 5], [55, 10], [0, 200]];
        foreach ($filters as $filter) {
            foreach ($sorts as $sort) {
                foreach ($pages as [$offset, $limit]) {
                    $options  = new SearchOptions(filter: $filter, sort: $sort, offset: $offset, limit: $limit);
                    $label    = json_encode([$filter, $sort, $offset, $limit]);
                    $expected = $index->searchBoolean('product', $options);
                    $actual   = $index->search('', $options);
                    $this->assertSame($expected->getIds(), $actual->getIds(), "ids {$label}");
                    $this->assertSame($expected->totalHits, $actual->totalHits, "total {$label}");
                }
            }
        }
    }

    public function testRangeRowCountFromFacetCountsMatchesTheRows(): void
    {
        // conditionRowCount() sums a range from facet_counts: only the numeric rows of the
        // values in range count, also when one value is stored both as a number and as text.
        $index = new Index($this->dbPath, schema: new SchemaConfig(filterableAttributes: ['size']));
        $index->insert([
            ['id' => 1, 'title' => 'x', 'size' => 4],
            ['id' => 2, 'title' => 'x', 'size' => '4'],
            ['id' => 3, 'title' => 'x', 'size' => [2, 9.5]],
            ['id' => 4, 'title' => 'x', 'size' => 'L'],
            ['id' => 5, 'title' => 'x', 'size' => 9.5],
            ['id' => 6, 'title' => 'x'],
        ]);
        $conditions = new \ReflectionMethod(Index::class, 'facetFilterConditions');
        $rowCount   = new \ReflectionMethod(Index::class, 'conditionRowCount');
        $pdo        = new \PDO('sqlite:' . $this->dbPath);
        $ranges     = [FacetRange::min(3), FacetRange::max(4), FacetRange::between(4, 9.5), FacetRange::gt(9.5)];
        foreach ($ranges as $range) {
            $list = $conditions->invoke($index, ['size' => $range]);
            $this->assertIsArray($list);
            $condition = $list[0];
            $this->assertIsArray($condition);
            $this->assertIsString($condition['rows']);
            $this->assertIsArray($condition['params']);
            $count = $pdo->prepare('SELECT COUNT(*) ' . sprintf($condition['rows'], 'ff'));
            $count->execute($condition['params']);
            $this->assertSame(
                (int) $count->fetchColumn(),
                $rowCount->invoke($index, $condition),
                json_encode($range) ?: '',
            );
        }
    }

    public function testRangeOnTheSortFieldOfASingleValuedKeyMatchesTheReference(): void
    {
        // Single-valued price: the browse walk seeks into the range instead of probing past every
        // price outside it. It must order exactly like the in-memory sort (searchBoolean()).
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['price', 'group'],
            sortableAttributes: ['price', 'group'],
        ));
        $prices = [12, 7.5, 'n/a', 30, null, 7.5, 18, 3, 25, null, 12, 9, 'free', 40, 15, 12, 22, 5, 18, 11];
        $docs   = [];
        foreach ($prices as $i => $price) {
            $doc = ['id' => $i + 1, 'title' => 'product', 'group' => ['a', 'b', 'c'][$i % 3]];
            if ($price !== null) {
                $doc['price'] = $price;
            }
            $docs[] = $doc;
        }
        $index->insert($docs);

        $ranges = [FacetRange::between(7, 20), FacetRange::min(15), FacetRange::max(9), FacetRange::between(100, 200)];
        $sorts  = [['price:asc'], ['price:desc'], ['price:asc', 'group:desc']];
        foreach ($ranges as $range) {
            foreach ($sorts as $sort) {
                foreach ([[0, 3], [2, 4], [0, 50]] as [$offset, $limit]) {
                    foreach ([[], ['group' => ['a', 'b']]] as $extra) {
                        $options  = new SearchOptions(
                            filter: ['price' => $range, ...$extra],
                            sort: $sort,
                            offset: $offset,
                            limit: $limit,
                        );
                        $label    = json_encode([$range, $sort, $offset, $limit, $extra]);
                        $expected = $index->searchBoolean('product', $options);
                        $actual   = $index->search('', $options);
                        $this->assertSame($expected->getIds(), $actual->getIds(), "ids {$label}");
                        $this->assertSame($expected->totalHits, $actual->totalHits, "total {$label}");
                    }
                }
            }
        }
    }

    public function testFilteredBrowseWithFacetsKeepsAnExactTotalAboveTheFacetCap(): void
    {
        $index = new Index($this->dbPath, config: new Config(
            limits: new Limits(facetCountDocs: 3),
        ), schema: new SchemaConfig(
            filterableAttributes: ['color', 'brand'],
        ));
        $docs = [];
        for ($id = 1; $id <= 6; $id++) {
            $docs[] = [
                'id'    => $id,
                'title' => 'x',
                'color' => $id <= 5 ? 'red' : 'blue',
                'brand' => $id % 2 !== 0 ? 'A' : 'B',
            ];
        }
        // A document without a color keeps the color filter a capped positive one (complementSelections()).
        $docs[] = ['id' => 7, 'title' => 'x', 'brand' => 'A'];
        $index->insert($docs);

        $capped = $index->search('', new SearchOptions(filter: ['color' => 'red'], facets: ['brand']));
        $under  = $index->search('', new SearchOptions(filter: ['color' => 'blue'], facets: ['brand']));

        $this->assertSame(5, $capped->totalHits);
        $this->assertSame(['brand'], $capped->approximateFacets);
        $this->assertSame(3, array_sum($capped->facetDistribution['brand']));
        $this->assertSame(1, $under->totalHits);
        $this->assertSame([], $under->approximateFacets);
        $this->assertSame(['B' => 1], $under->facetDistribution['brand']);
    }

    public function testValueListTotalsOnSingleAndMultiValuedKeys(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(filterableAttributes: ['color', 'tags']));
        $index->insert([
            ['id' => 1, 'title' => 'x', 'color' => 'red', 'tags' => ['a', 'b']],
            ['id' => 2, 'title' => 'x', 'color' => 'blue', 'tags' => ['b']],
            ['id' => 3, 'title' => 'x', 'color' => 'green', 'tags' => ['a', 'c']],
        ]);

        $single = $index->search('', new SearchOptions(filter: ['color' => ['red', 'blue']]));
        $multi  = $index->search('', new SearchOptions(filter: ['tags' => ['a', 'b']]));

        $this->assertSame(2, $single->totalHits);
        $this->assertSame([2, 1], $single->getIds());
        $this->assertSame(3, $multi->totalHits);
        $this->assertSame([3, 2, 1], $multi->getIds());
    }

    public function testBrowseUnsortedFilterShapesAgree(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['price', 'color', 'brand'],
            sortableAttributes: ['price', 'color', 'brand'],
        ));
        $index->insert($this->browseCatalog());

        // 'blue' matches 8/12 (probed walk); 'Acme' + 'red' matches 1/12 (materialised IN).
        $broad     = $index->search('', new SearchOptions(filter: ['color' => 'blue'], limit: 3, offset: 2));
        $selective = $index->search('', new SearchOptions(filter: ['color' => 'red', 'brand' => 'Acme']));

        $this->assertSame([8, 7, 5], $broad->getIds());
        $this->assertSame([3], $selective->getIds());
        $this->assertSame(1, $selective->totalHits);
    }

    public function testBrowseEmptyFilterValueListMatchesNothing(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['price', 'color', 'brand'],
            sortableAttributes: ['price', 'color', 'brand'],
        ));
        $index->insert($this->browseCatalog());

        $result = $index->search('', new SearchOptions(filter: ['color' => []], facets: ['brand']));

        $this->assertSame(0, $result->totalHits);
        $this->assertSame([], $result->getIds());
        $this->assertSame([], $result->facetDistribution);
    }

    public function testBrowseLimitZeroReportsExactTotal(): void
    {
        $index = new Index(
            $this->dbPath,
            schema: new SchemaConfig(
                filterableAttributes: ['price', 'color', 'brand'],
                sortableAttributes: ['price', 'color', 'brand'],
            ),
            config: new Config(limits: new Limits(facetCountDocs: 2)),
        );
        $index->insert($this->browseCatalog());

        $result = $index->search('', new SearchOptions(filter: ['brand' => 'Zeta'], limit: 0));

        $this->assertSame([], $result->getIds());
        $this->assertSame(8, $result->totalHits);
    }

    public function testBrowseDistinctIsExactBeyondCandidateCaps(): void
    {
        $index = new Index(
            $this->dbPath,
            schema: new SchemaConfig(
                filterableAttributes: ['price', 'color', 'brand'],
                sortableAttributes: ['price', 'color', 'brand'],
            ),
            config: new Config(limits: new Limits(facetCountDocs: 2)),
        );
        $index->insert($this->browseCatalog());

        $result = $index->search('', new SearchOptions(sort: ['price:asc'], distinct: 'brand'));

        $this->assertSame([1, 5], $result->getIds());
        $this->assertSame(2, $result->totalHits);
    }

    /** @return array<string, array{0: string, 1: bool}> */
    public static function largeDistinctSortProvider(): array
    {
        return [
            'number desc'           => ['rank', false],
            'multi-valued text asc' => ['tags', true],
        ];
    }

    /**
     * Enough documents (1,044 after the exclusion) that sort and distinct values are read by
     * scanning the key's rows (fetchSortValues()); checked against the order computed here.
     */
    #[DataProvider('largeDistinctSortProvider')]
    public function testLargeDistinctSortedBrowseMatchesReferenceOrder(string $field, bool $asc): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['group', 'rank', 'tags'],
            sortableAttributes: ['rank', 'tags'],
        ));
        $docs   = [];
        $groups = [];
        $values = [];
        for ($i = 1; $i <= 1200; $i++) {
            $group = $i % 11 === 0 ? null : 'g' . ($i % 7);
            $rank  = $i % 13 === 0 ? null : ($i * 37) % 101;
            $tags  = ['T' . ($i % 5), 't' . ($i % 3)];
            $docs[] = array_filter(
                ['id' => $i, 'title' => 'item', 'group' => $group, 'rank' => $rank, 'tags' => $tags],
                fn(mixed $v): bool => $v !== null,
            );
            if ($group !== 'g0') {
                $groups[$i] = $group;
                // Sort value: the number, or the multi-valued field's folded value that sorts first.
                $values[$i] = $field === 'rank' ? $rank : min('t' . ($i % 5), 't' . ($i % 3));
            }
        }
        $index->insert($docs);

        $ids = array_keys($values);
        usort($ids, function (int $a, int $b) use ($values, $asc): int {
            [$va, $vb] = [$values[$a], $values[$b]];
            if ($va === null || $vb === null) {
                return ($va === null) <=> ($vb === null) ?: $a <=> $b;
            }
            return ($asc ? $va <=> $vb : $vb <=> $va) ?: $a <=> $b;
        });
        $seen     = [];
        $expected = [];
        foreach ($ids as $id) {
            $group = $groups[$id];
            if ($group !== null && isset($seen[$group])) {
                continue;
            }
            $expected[] = $id;
            if ($group !== null) {
                $seen[$group] = true;
            }
        }

        $result = $index->search('', new SearchOptions(
            filter: ['group' => new FacetExclude('g0')],
            sort: [$field . ($asc ? ':asc' : ':desc')],
            distinct: 'group',
            limit: 60,
        ));

        $this->assertSame(array_slice($expected, 0, 60), $result->getIds());
        $this->assertSame(count($expected), $result->totalHits);
    }

    /**
     * @return array<string, array{
     *     0: array<string, FacetExclude|list<string>|string>,
     *     1: list<string>,
     *     2: list<int>,
     *     3: array<string, array<string, int>>,
     *     4: list<string>,
     * }>
     */
    public static function broadSelectionProvider(): array
    {
        return [
            // 8 of 10 documents: counted as all documents minus green, exactly.
            'most values'           => [
                ['color' => ['red', 'blue']],
                ['price:desc'],
                [8, 7, 6, 5, 4, 3, 2, 1],
                ['color' => ['red' => 6, 'blue' => 2, 'green' => 2], 'brand' => ['A' => 4, 'B' => 4]],
                [],
            ],
            'every value'           => [
                ['color' => ['red', 'blue', 'green']],
                [],
                [10, 9, 8, 7, 6, 5, 4, 3, 2, 1],
                ['color' => ['red' => 6, 'blue' => 2, 'green' => 2], 'brand' => ['A' => 5, 'B' => 5]],
                [],
            ],
            // The color counts keep the brand exclusion; the brand counts keep the color filter.
            'with an exclusion'     => [
                ['color' => ['red', 'blue'], 'brand' => new FacetExclude('A')],
                [],
                [8, 6, 4, 2],
                ['color' => ['red' => 3, 'blue' => 1, 'green' => 1], 'brand' => ['B' => 4]],
                [],
            ],
            // 4 other documents, above facetCountDocs (2): left as a capped positive filter.
            'others above the cap'  => [
                ['color' => 'red'],
                [],
                [6, 5, 4, 3, 2, 1],
                ['color' => ['red' => 6, 'blue' => 2, 'green' => 2], 'brand' => ['A' => 1, 'B' => 1]],
                ['brand'],
            ],
            // A multi-valued key is left as it is: counted over at most facetCountDocs.
            'multi-valued key'      => [
                ['tags' => ['new', 'old']],
                [],
                [10, 9, 8, 7, 6, 5, 4, 3, 2, 1],
                ['tags' => ['new' => 10, 'old' => 1], 'brand' => ['A' => 1, 'B' => 1]],
                ['brand'],
            ],
        ];
    }

    /**
     * A value filter covering most of a single-valued key that every document has is counted
     * through the other values (complementSelections()) when those fit within the facet cap:
     * exact facet counts, the field's own counts still disjunctive.
     *
     * @param array<string, FacetExclude|list<string>|string> $filter
     * @param list<string>                                    $sort
     * @param list<int>                                       $ids
     * @param array<string, array<string, int>>               $facets
     * @param list<string>                                    $approximate
     */
    #[DataProvider('broadSelectionProvider')]
    public function testBroadValueFilterIsCountedThroughTheOtherValues(
        array $filter,
        array $sort,
        array $ids,
        array $facets,
        array $approximate,
    ): void {
        $index = new Index(
            $this->dbPath,
            schema: new SchemaConfig(filterableAttributes: ['color', 'brand', 'tags'], sortableAttributes: ['price']),
            config: new Config(limits: new Limits(facetCountDocs: 2)),
        );
        $docs = [];
        for ($i = 1; $i <= 10; $i++) {
            $docs[] = [
                'id'    => $i,
                'title' => 'product',
                'price' => $i,
                'color' => $i <= 6 ? 'red' : ($i <= 8 ? 'blue' : 'green'),
                'brand' => $i % 2 !== 0 ? 'A' : 'B',
                'tags'  => $i === 1 ? ['new', 'old'] : ['new'],
            ];
        }
        $index->insert($docs);

        $result = $index->search('', new SearchOptions(
            filter: $filter,
            facets: array_keys($facets),
            sort: $sort,
            limit: 20,
            sortFacetValuesBy: ['*' => FacetOrder::Count],
        ));

        $this->assertSame($ids, $result->getIds());
        $this->assertSame(count($ids), $result->totalHits);
        $this->assertSame($facets, $result->facetDistribution);
        $this->assertSame($approximate, $result->approximateFacets);
    }

    public function testBrowseSortedPagesConcatenateToFullOrder(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['price', 'color', 'brand'],
            sortableAttributes: ['price', 'color', 'brand'],
        ));
        $index->insert($this->browseCatalog());

        $full  = $index->search('', new SearchOptions(sort: ['brand:desc', 'price:desc'], limit: 100))->getIds();
        $paged = [];
        for ($offset = 0; $offset < 12; $offset += 5) {
            $page  = $index->search('', new SearchOptions(
                sort:   ['brand:desc', 'price:desc'],
                limit:  5,
                offset: $offset,
            ));
            $paged = [...$paged, ...$page->getIds()];
        }

        $this->assertSame([12, 11, 10, 9, 8, 7, 6, 5, 4, 3, 2, 1], $full);
        $this->assertSame($full, $paged);
    }

    // --- Distinct ---

    public function testDistinctCollapsesDuplicateStringValues(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['brand'],
            sortableAttributes: ['brand'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'product alpha', 'brand' => 'Nike'],
            ['id' => 2, 'title' => 'product beta',  'brand' => 'Nike'],
            ['id' => 3, 'title' => 'product gamma', 'brand' => 'Adidas'],
            ['id' => 4, 'title' => 'product delta', 'brand' => 'Adidas'],
        ]);
        $result = $index->search('product', new SearchOptions(distinct: 'brand'));
        $this->assertCount(2, $result->getIds());
        // One doc per brand — IDs 1/2 are Nike, 3/4 are Adidas; both groups must be represented.
        $nikeIds   = array_filter($result->getIds(), fn(int $id): bool => in_array($id, [1, 2], true));
        $adidasIds = array_filter($result->getIds(), fn(int $id): bool => in_array($id, [3, 4], true));
        $this->assertCount(1, $nikeIds);
        $this->assertCount(1, $adidasIds);
    }

    public function testDistinctHitsReflectsDeduplicatedCount(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['brand'],
            sortableAttributes: ['brand'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'product', 'brand' => 'Nike'],
            ['id' => 2, 'title' => 'product', 'brand' => 'Nike'],
            ['id' => 3, 'title' => 'product', 'brand' => 'Adidas'],
            ['id' => 4, 'title' => 'product', 'brand' => 'Adidas'],
        ]);
        $result = $index->search('product', new SearchOptions(distinct: 'brand'));
        $this->assertSame(2, $result->totalHits);
    }

    public function testDistinctCountAllowsMultiplePerGroup(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['brand'],
            sortableAttributes: ['brand'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'product', 'brand' => 'Nike'],
            ['id' => 2, 'title' => 'product', 'brand' => 'Nike'],
            ['id' => 3, 'title' => 'product', 'brand' => 'Nike'],
            ['id' => 4, 'title' => 'product', 'brand' => 'Adidas'],
        ]);
        $result = $index->search('product', new SearchOptions(distinct: 'brand', distinctCount: 2));
        $this->assertSame(3, $result->totalHits);
        // 2 Nike (IDs 1,2,3) + 1 Adidas (ID 4) survive
        $ids    = $result->getIds();
        $this->assertCount(3, $ids);
        $nikes  = array_filter($ids, fn(int $id): bool => in_array($id, [1, 2, 3], true));
        $adidas = array_filter($ids, fn(int $id): bool => $id === 4);
        $this->assertCount(2, $nikes);
        $this->assertCount(1, $adidas);
    }

    public function testDistinctPreservesScoreOrderWithinGroup(): void
    {
        // Doc 1 has "widget" once; doc 2 has "widget widget" — doc 2 scores higher.
        // With distinct on brand (same group), only the top scorer survives.
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['brand'],
            sortableAttributes: ['brand'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'widget',        'brand' => 'Acme'],
            ['id' => 2, 'title' => 'widget widget',  'brand' => 'Acme'],
        ]);
        $result = $index->search('widget', new SearchOptions(distinct: 'brand'));
        $this->assertSame([2], $result->getIds());
    }

    public function testDistinctNullPassesThrough(): void
    {
        // Docs without the distinct field value each appear independently.
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['brand'],
            sortableAttributes: ['brand'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'product'],
            ['id' => 2, 'title' => 'product'],
            ['id' => 3, 'title' => 'product', 'brand' => 'Nike'],
        ]);
        $result = $index->search('product', new SearchOptions(distinct: 'brand'));
        // Both null-brand docs pass through; Nike collapses to 1 → 3 total
        $this->assertSame(3, $result->totalHits);
        $this->assertContains(1, $result->getIds());
        $this->assertContains(2, $result->getIds());
        $this->assertContains(3, $result->getIds());
    }

    public function testDistinctWithPagination(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['brand'],
            sortableAttributes: ['brand'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'product alpha',  'brand' => 'A'],
            ['id' => 2, 'title' => 'product beta',   'brand' => 'A'],
            ['id' => 3, 'title' => 'product gamma',  'brand' => 'B'],
            ['id' => 4, 'title' => 'product delta',  'brand' => 'B'],
            ['id' => 5, 'title' => 'product epsilon','brand' => 'C'],
        ]);
        // 3 distinct groups; page 1 (offset 0, limit 2) gets groups A and B
        $page1 = $index->search('product', new SearchOptions(limit: 2, offset: 0, distinct: 'brand'));
        $page2 = $index->search('product', new SearchOptions(limit: 2, offset: 2, distinct: 'brand'));
        $this->assertSame(3, $page1->totalHits);
        $this->assertSame(3, $page2->totalHits);
        $this->assertCount(2, $page1->getIds());
        $this->assertCount(1, $page2->getIds());
        // No overlap between pages
        $this->assertEmpty(array_intersect($page1->getIds(), $page2->getIds()));
    }

    public function testDistinctLimitZeroReportsAccurateHits(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['brand'],
            sortableAttributes: ['brand'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'product', 'brand' => 'Nike'],
            ['id' => 2, 'title' => 'product', 'brand' => 'Nike'],
            ['id' => 3, 'title' => 'product', 'brand' => 'Adidas'],
        ]);
        $result = $index->search('product', new SearchOptions(limit: 0, distinct: 'brand'));
        $this->assertSame([], $result->getIds());
        $this->assertSame(2, $result->totalHits);
    }

    public function testDistinctCountOneWithAllUniqueValuesMatchesNonDistinct(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['sku'],
            sortableAttributes: ['sku'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'product', 'sku' => 'A'],
            ['id' => 2, 'title' => 'product', 'sku' => 'B'],
            ['id' => 3, 'title' => 'product', 'sku' => 'C'],
        ]);
        $plain    = $index->search('product');
        $distinct = $index->search('product', new SearchOptions(distinct: 'sku'));
        $this->assertSame($plain->totalHits, $distinct->totalHits);
        $this->assertEqualsCanonicalizing($plain->getIds(), $distinct->getIds());
    }

    public function testDistinctOnBooleanSearch(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['brand'],
            sortableAttributes: ['brand'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'product', 'brand' => 'Nike'],
            ['id' => 2, 'title' => 'product', 'brand' => 'Nike'],
            ['id' => 3, 'title' => 'product', 'brand' => 'Adidas'],
        ]);
        $result = $index->searchBoolean('product', new SearchOptions(distinct: 'brand'));
        $this->assertSame(2, $result->totalHits);
        $this->assertCount(2, $result->getIds());
    }

    public function testDistinctBooleanWithPagination(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['brand'],
            sortableAttributes: ['brand'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'product', 'brand' => 'A'],
            ['id' => 2, 'title' => 'product', 'brand' => 'A'],
            ['id' => 3, 'title' => 'product', 'brand' => 'B'],
            ['id' => 4, 'title' => 'product', 'brand' => 'C'],
        ]);
        $page1 = $index->searchBoolean('product', new SearchOptions(limit: 2, offset: 0, distinct: 'brand'));
        $page2 = $index->searchBoolean('product', new SearchOptions(limit: 2, offset: 2, distinct: 'brand'));
        $this->assertSame(3, $page1->totalHits);
        $this->assertSame(3, $page2->totalHits);
        $this->assertCount(2, $page1->getIds());
        $this->assertCount(1, $page2->getIds());
        $this->assertEmpty(array_intersect($page1->getIds(), $page2->getIds()));
    }

    public function testDistinctWithSort(): void
    {
        // sort: price:asc determines which doc wins per brand group, not BM25 score
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['brand', 'price'],
            sortableAttributes: ['brand', 'price'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'product', 'brand' => 'Nike',   'price' => 90],
            ['id' => 2, 'title' => 'product', 'brand' => 'Nike',   'price' => 50],
            ['id' => 3, 'title' => 'product', 'brand' => 'Adidas', 'price' => 70],
            ['id' => 4, 'title' => 'product', 'brand' => 'Adidas', 'price' => 30],
        ]);
        $result = $index->search('product', new SearchOptions(sort: ['price:asc'], distinct: 'brand'));
        // Cheapest Nike (id 2, price 50) and cheapest Adidas (id 4, price 30) survive
        // Sort order: Adidas $30 first, then Nike $50
        $this->assertSame([4, 2], $result->getIds());
    }

    public function testDistinctWithFacetFilter(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['brand', 'category'],
            sortableAttributes: ['brand', 'category'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'product', 'brand' => 'Nike',   'category' => 'shoes'],
            ['id' => 2, 'title' => 'product', 'brand' => 'Nike',   'category' => 'shirts'],
            ['id' => 3, 'title' => 'product', 'brand' => 'Adidas', 'category' => 'shoes'],
            ['id' => 4, 'title' => 'product', 'brand' => 'Adidas', 'category' => 'shoes'],
        ]);
        $result = $index->search('product', new SearchOptions(filter: ['category' => 'shoes'], distinct: 'brand'));
        // Only shoe docs remain (IDs 1, 3, 4); one per brand → IDs 1 (Nike) and one of 3/4 (Adidas)
        $this->assertSame(2, $result->totalHits);
        $this->assertCount(2, $result->getIds());
        $nikeId   = array_filter($result->getIds(), fn(int $id): bool => $id === 1);
        $adidasId = array_filter($result->getIds(), fn(int $id): bool => in_array($id, [3, 4], true));
        $this->assertCount(1, $nikeId);
        $this->assertCount(1, $adidasId);
    }

    public function testDistinctWithFacetCounts(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['brand', 'category'],
            sortableAttributes: ['brand', 'category'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'product', 'brand' => 'Nike',   'category' => 'shoes'],
            ['id' => 2, 'title' => 'product', 'brand' => 'Nike',   'category' => 'shirts'],
            ['id' => 3, 'title' => 'product', 'brand' => 'Adidas', 'category' => 'shoes'],
        ]);
        // Facet counts are computed on the pre-distinct filtered result set (same as without distinct)
        $result = $index->search('product', new SearchOptions(facets: ['category'], distinct: 'brand'));
        $this->assertSame(2, $result->facetDistribution['category']['shoes']);
        $this->assertSame(1, $result->facetDistribution['category']['shirts']);
    }

    public function testDistinctOnNumericFacet(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['rating'],
            sortableAttributes: ['rating'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'product', 'rating' => 5],
            ['id' => 2, 'title' => 'product', 'rating' => 5],
            ['id' => 3, 'title' => 'product', 'rating' => 4],
        ]);
        $result = $index->search('product', new SearchOptions(distinct: 'rating'));
        $this->assertSame(2, $result->totalHits);
        // IDs 1/2 = rating 5 (one survives); ID 3 = rating 4 (survives)
        $rating5 = array_filter($result->getIds(), fn(int $id): bool => in_array($id, [1, 2], true));
        $rating4 = array_filter($result->getIds(), fn(int $id): bool => $id === 3);
        $this->assertCount(1, $rating5);
        $this->assertCount(1, $rating4);
    }

    public function testDistinctMultiValueFieldIsDeterministic(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['tag'],
            sortableAttributes: ['tag'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'product', 'tag' => ['b', 'a']],
            ['id' => 2, 'title' => 'product', 'tag' => ['a']],
            ['id' => 3, 'title' => 'product', 'tag' => ['b']],
        ]);
        // Doc 1 is represented by its smallest value 'a', so it collapses with doc 2, not doc 3.
        $result = $index->searchBoolean('product', new SearchOptions(distinct: 'tag'));
        $this->assertSame(2, $result->totalHits);
        $this->assertContains(3, $result->getIds());
    }

    // --- Warnings ---

    public function testWarningsEmptyByDefault(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['brand'],
            sortableAttributes: ['brand'],
        ));
        $index->insert([['id' => 1, 'title' => 'product', 'brand' => 'Nike']]);

        $result = $index->search('product', new SearchOptions(
            filter: ['brand' => 'Nike'],
            facets: ['brand'],
            sort: ['brand:asc'],
            distinct: 'brand',
        ));

        $this->assertSame([], $result->warnings);
        $this->assertSame([], $result->toArray()['warnings']);
    }

    // --- Approximate results ---

    /** @return list<array<string, mixed>> */
    private function sameWordDocs(int $n): array
    {
        $docs = [];
        for ($i = 1; $i <= $n; $i++) {
            $docs[] = ['id' => $i, 'title' => 'widget', 'color' => $i % 2 !== 0 ? 'red' : 'blue'];
        }
        return $docs;
    }

    public function testSearchIsExhaustiveByDefault(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['color'],
            sortableAttributes: ['color'],
        ));
        $index->insert($this->sameWordDocs(3));

        $result = $index->search('widget', new SearchOptions(facets: ['color']));

        $this->assertTrue($result->exhaustive);
        $this->assertTrue($result->exhaustive);
        $this->assertSame([], $result->approximateFacets);
        $this->assertSame([], $result->warnings);
        $this->assertTrue($result->toArray()['exhaustive']);
        $this->assertSame([], $result->toArray()['approximateFacets']);
    }

    public function testSearchKeywordAboveMaxDocsIsNotExhaustive(): void
    {
        $index = new Index($this->dbPath, config: new Config(limits: new Limits(candidatesPerWord: 2)));
        $index->insert($this->sameWordDocs(9));   // above 4 × candidatesPerWord: not read whole

        $result = $index->search('widget');

        $this->assertFalse($result->exhaustive);
        $this->assertSame(9, $result->totalHits);   // counted exactly, beyond the candidates
        $this->assertCount(1, $result->warnings);
        $this->assertStringContainsString('Limits::$candidatesPerWord (2)', $result->warnings[0]);
    }

    public function testTotalHitsStopsAtMaxTotalHits(): void
    {
        $index = new Index($this->dbPath, config: new Config(limits: new Limits(totalHits: 4)));
        $index->insert($this->sameWordDocs(6));

        foreach ([$index->search('widget'), $index->searchBoolean('widget'), $index->search('')] as $result) {
            $this->assertSame(4, $result->totalHits);
            $this->assertTrue($result->totalHitsCapped);
            $this->assertTrue($result->totalHitsCapped);
            $this->assertTrue($result->toArray()['totalHitsCapped']);
            $this->assertCount(4, $result->getIds());
            $this->assertStringContainsString('Limits::$totalHits (4)', $result->warnings[0]);
        }
    }

    public function testTotalHitsAtMaxTotalHitsIsNotCapped(): void
    {
        $index = new Index($this->dbPath, config: new Config(limits: new Limits(totalHits: 3)));
        $index->insert($this->sameWordDocs(3));

        $result = $index->search('widget');

        $this->assertSame(3, $result->totalHits);
        $this->assertFalse($result->totalHitsCapped);
        $this->assertSame([], $result->warnings);
    }

    public function testNoHitPastMaxTotalHitsCanBePagedTo(): void
    {
        $index = new Index($this->dbPath, config: new Config(limits: new Limits(totalHits: 4)));
        $index->insert($this->sameWordDocs(6));

        foreach (['widget', ''] as $q) {
            $all  = $index->search($q, new SearchOptions(limit: 10))->getIds();
            $tail = $index->search($q, new SearchOptions(offset: 3, limit: 10));
            $past = $index->search($q, new SearchOptions(offset: 4, limit: 10));

            $this->assertCount(4, $all);
            $this->assertSame(array_slice($all, 3), $tail->getIds());
            $this->assertSame(1, $tail->limit);
            $this->assertSame([], $past->getIds());
            $this->assertSame(4, $past->totalHits);
        }
    }

    public function testExactLimitsRankAndCountEveryMatch(): void
    {
        $docs = [];
        for ($id = 1; $id <= 40; $id++) {
            $color  = $id % 3 === 0 ? 'a' : 'b';
            $docs[] = ['id' => $id, 'text' => 'red cotton ' . str_repeat('filler ', $id), 'color' => $color];
        }
        $schema = new SchemaConfig(filterableAttributes: ['color']);
        $fast   = new Index($this->dbPath, force: true, schema: $schema, config: new Config(
            limits: new Limits(candidatesPerWord: 2, facetCountDocs: 5),
        ));
        $fast->insert($docs);
        $exact = new Index($this->dbPath, readonly: true, config: new Config(limits: Limits::exact()));

        $options = new SearchOptions(asYouType: false, limit: 40, facets: ['color'], filter: ['color' => ['a', 'b']]);
        $capped  = $fast->search('red cotton', $options);
        $full    = $exact->search('red cotton', $options);

        $this->assertFalse($capped->exhaustive);
        $this->assertSame(['color'], $capped->approximateFacets);
        $this->assertTrue($full->exhaustive);
        $this->assertSame([], $full->approximateFacets);
        $this->assertSame([], $full->warnings);
        $this->assertSame(range(1, 40), $full->getIds());
        $this->assertSame(['a' => 13, 'b' => 27], $full->facetDistribution['color']);
    }

    public function testCappedSearchCountsMatchesExactly(): void
    {
        $index = new Index($this->dbPath, config: new Config(
            limits: new Limits(candidatesPerWord: 2),
        ), schema: new SchemaConfig(
            filterableAttributes: ['color'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'red widget box', 'color' => 'red'],
            ['id' => 2, 'title' => 'red widget', 'color' => 'blue'],
            ['id' => 3, 'title' => 'widget red', 'color' => 'red'],
            ['id' => 4, 'title' => 'red widget lamp', 'color' => 'red'],
            ['id' => 5, 'title' => 'red lamp', 'color' => 'red'],
            ['id' => 6, 'title' => 'widgte red', 'color' => 'red'],   // "widget" through a typo
            ['id' => 7, 'title' => 'red widget', 'color' => 'red'],
            // "red" in 11 documents, above 4 × candidatesPerWord: the count reaches past the candidates.
            ['id' => 8, 'title' => 'red', 'color' => 'blue'],
            ['id' => 9, 'title' => 'red', 'color' => 'blue'],
            ['id' => 10, 'title' => 'red', 'color' => 'blue'],
            ['id' => 11, 'title' => 'red', 'color' => 'blue'],
        ]);
        $count = fn(string $q, ?string $color = null): int => $index->search($q, new SearchOptions(
            asYouType: false,
            filter: $color === null ? [] : ['color' => $color],
        ))->totalHits;

        // Every document has the first word "red" (MatchingStrategy::Last).
        $this->assertFalse($index->search('red widget')->exhaustive);
        $this->assertSame(11, $count('red widget'));
        $this->assertSame(6, $count('red widget', 'red'));
        $this->assertSame(4, $count('red widget -lamp', 'red'));
        $this->assertSame(3, $count('"red widget"', 'red'));   // 1, 4, 7: the words in order
    }

    public function testCappedSearchCountsFacetsOverEveryMatch(): void
    {
        $schema = new SchemaConfig(filterableAttributes: ['color']);
        $index  = new Index($this->dbPath, config: new Config(
            limits: new Limits(candidatesPerWord: 2),
        ), schema: $schema);
        $index->insert($this->sameWordDocs(9));

        $all  = $index->search('widget', new SearchOptions(facets: ['color']));
        $blue = $index->search('widget', new SearchOptions(filter: ['color' => 'blue'], facets: ['color']));

        $this->assertFalse($all->exhaustive);
        $this->assertSame(['blue' => 4, 'red' => 5], $all->facetDistribution['color']);
        $this->assertSame([], $all->approximateFacets);
        // Its own filter left out (disjunctive): every value stays visible.
        $this->assertSame(['blue' => 4, 'red' => 5], $blue->facetDistribution['color']);
        $this->assertSame(4, $blue->totalHits);
    }

    public function testCappedSearchCountsAKeyUnderAnotherKeysValueList(): void
    {
        $schema = new SchemaConfig(filterableAttributes: ['color', 'size']);
        $index  = new Index($this->dbPath, config: new Config(
            limits: new Limits(candidatesPerWord: 1),
        ), schema: $schema);
        $index->insert([
            ['id' => 1, 'title' => 'widget', 'color' => 'red', 'size' => 'S'],
            ['id' => 2, 'title' => 'widget', 'color' => 'blue', 'size' => ['S', 'M']],
            ['id' => 3, 'title' => 'widget', 'color' => 'green', 'size' => 'M'],
            ['id' => 4, 'title' => 'widget', 'color' => 'red', 'size' => 'L'],
            ['id' => 5, 'title' => 'widget', 'color' => 'blue'],
            ['id' => 6, 'title' => 'widget', 'size' => 'S'],
            ['id' => 7, 'title' => 'widget', 'color' => 'red', 'size' => 'M'],
        ]);

        // size is counted under the color list and color under the size list (each without its
        // own filter); the candidates are cut at candidatesPerWord, so both count the whole result set.
        $result = $index->search('widget', new SearchOptions(
            filter: ['color' => ['red', 'blue'], 'size' => ['S', 'M']],
            facets: ['color', 'size'],
        ));

        $this->assertFalse($result->exhaustive);
        $this->assertSame(3, $result->totalHits);   // 1, 2, 7
        $this->assertSame(['blue' => 1, 'green' => 1, 'red' => 2], $result->facetDistribution['color']);
        $this->assertSame(['L' => 1, 'M' => 2, 'S' => 2], $result->facetDistribution['size']);

        // Exclusions on two keys apply to every key's count, their own included.
        $excluded = $index->search('widget', new SearchOptions(
            filter: ['color' => new FacetExclude('red'), 'size' => new FacetExclude('L')],
            facets: ['color', 'size'],
        ));

        $this->assertSame(4, $excluded->totalHits);   // 2, 3, 5, 6
        $this->assertSame(['blue' => 2, 'green' => 1], $excluded->facetDistribution['color']);
        $this->assertSame(['M' => 2, 'S' => 2], $excluded->facetDistribution['size']);
    }

    public function testCappedSearchFacetsOverMaxFacetCountDocsAreApproximate(): void
    {
        $schema = new SchemaConfig(filterableAttributes: ['color']);
        $config = new Config(limits: new Limits(candidatesPerWord: 2, facetCountDocs: 5));
        $index  = new Index($this->dbPath, config: $config, schema: $schema);
        $index->insert($this->sameWordDocs(9));

        $result = $index->search('widget', new SearchOptions(facets: ['color']));

        $this->assertSame(['color'], $result->approximateFacets);
        $this->assertSame(5, array_sum($result->facetDistribution['color']));
    }

    public function testSearchKeywordExactlyAtMaxDocsIsExhaustive(): void
    {
        $index = new Index($this->dbPath, config: new Config(limits: new Limits(candidatesPerWord: 3)));
        $index->insert($this->sameWordDocs(3));

        $this->assertTrue($index->search('widget')->exhaustive);
        $this->assertTrue($index->searchBoolean('widget')->exhaustive);
    }

    public function testBooleanKeywordAboveMaxDocsIsNotExhaustive(): void
    {
        $index = new Index($this->dbPath, config: new Config(limits: new Limits(candidatesPerWord: 2)));
        $index->insert($this->sameWordDocs(3));

        $result = $index->searchBoolean('widget');

        $this->assertFalse($result->exhaustive);
        $this->assertSame(2, $result->hitsCount);   // the page comes from the candidates
        $this->assertSame(3, $result->totalHits);   // the total counts every match
        $this->assertCount(1, $result->warnings);
    }

    public function testCappedPrefixExpansionIsNotExhaustive(): void
    {
        $index = new Index($this->dbPath, config: new Config(fuzzyMaxExpansions: 2));
        $index->insert([
            ['id' => 1, 'title' => 'car'],
            ['id' => 2, 'title' => 'cart'],
            ['id' => 3, 'title' => 'carbon'],
        ]);

        $capped = $index->search('ca');
        $cached = $index->search('ca');
        $bool   = $index->searchBoolean('ca');

        $this->assertFalse($capped->exhaustive);
        $ids = $capped->getIds();
        sort($ids);
        $this->assertSame([1, 2], $ids, 'only the two shortest completions are searched');
        $this->assertFalse($cached->exhaustive, 'the flag must survive a wordlist cache hit');
        $this->assertFalse($bool->exhaustive);
        $this->assertStringContainsString('Config::$fuzzyMaxExpansions (2)', $capped->warnings[0]);
    }

    public function testPrefixExpansionExactlyAtCapIsExhaustive(): void
    {
        $index = new Index($this->dbPath, config: new Config(fuzzyMaxExpansions: 2));
        $index->insert([
            ['id' => 1, 'title' => 'car'],
            ['id' => 2, 'title' => 'cart'],
        ]);

        $this->assertTrue($index->search('ca')->exhaustive);
        // Without asYouType the last keyword is an exact lookup; no expansion to cap.
        $this->assertTrue($index->search('ca', new SearchOptions(asYouType: false))->exhaustive);
    }

    public function testSearchFacetCountsAboveCapAreReportedApproximate(): void
    {
        $index = new Index(
            $this->dbPath,
            schema: new SchemaConfig(filterableAttributes: ['color'], sortableAttributes: ['color']),
            config: new Config(limits: new Limits(facetCountDocs: 2)),
        );
        $index->insert($this->sameWordDocs(3));

        $plain       = $index->search('widget', new SearchOptions(facets: ['color']));
        $disjunctive = $index->searchBoolean('widget', new SearchOptions(
            filter: ['color' => 'red'],
            facets: ['color'],
        ));

        $this->assertTrue($plain->exhaustive);
        $this->assertSame(['color'], $plain->approximateFacets);
        $this->assertSame(['color'], $disjunctive->approximateFacets);
        $this->assertStringContainsString("Facet counts for 'color' cover only 2", $plain->warnings[0]);
    }

    public function testSearchFacetCountsUnderCapAreNotApproximate(): void
    {
        $index = new Index(
            $this->dbPath,
            schema: new SchemaConfig(filterableAttributes: ['color'], sortableAttributes: ['color']),
            config: new Config(limits: new Limits(facetCountDocs: 3)),
        );
        $index->insert($this->sameWordDocs(3));

        $result = $index->search('widget', new SearchOptions(filter: ['color' => 'red'], facets: ['color']));

        $this->assertSame([], $result->approximateFacets);
        $this->assertSame([], $result->warnings);
    }

    public function testBrowseIsExhaustiveAndReportsOnlyCappedFilteredFacets(): void
    {
        $index = new Index(
            $this->dbPath,
            schema: new SchemaConfig(
                filterableAttributes: ['price', 'color', 'brand'],
                sortableAttributes: ['price', 'color', 'brand'],
            ),
            config: new Config(limits: new Limits(candidatesPerWord: 1, facetCountDocs: 3)),
        );
        // A product without a color keeps the color filter a capped positive one (complementSelections()).
        $index->insert([...$this->browseCatalog(), ['id' => 13, 'title' => 'product', 'brand' => 'Acme']]);

        // color is disjunctive with no other filter → whole-index count, exact; brand uses the 8 blue docs.
        $result = $index->search('', new SearchOptions(filter: ['color' => 'blue'], facets: ['brand', 'color']));
        $plain  = $index->search('', new SearchOptions(sort: ['price:asc'], facets: ['brand']));

        $this->assertTrue($result->exhaustive);
        $this->assertSame(['brand'], $result->approximateFacets);
        $this->assertCount(1, $result->warnings);
        $this->assertTrue($plain->exhaustive);
        $this->assertSame([], $plain->approximateFacets);
    }

    public function testFacetSearchReportsCappedQueryCandidates(): void
    {
        $index = new Index(
            $this->dbPath,
            schema: new SchemaConfig(filterableAttributes: ['color'], sortableAttributes: ['color']),
            config: new Config(limits: new Limits(facetCountDocs: 2)),
        );
        $index->insert($this->sameWordDocs(3));

        $capped  = $index->facetSearch(new FacetSearchQuery(facetName: 'color', q: 'widget'));
        $noQuery = $index->facetSearch(new FacetSearchQuery(facetName: 'color'));

        $this->assertFalse($capped->exhaustive);
        $this->assertFalse($capped->exhaustive);
        $this->assertSame(2, array_sum(array_column($capped->facetHits, 'count')));
        $this->assertStringContainsString('Limits::$facetCountDocs (2)', $capped->warnings[0]);
        $this->assertTrue($noQuery->exhaustive);
        $this->assertSame(3, array_sum(array_column($noQuery->facetHits, 'count')));
        $this->assertFalse($capped->toArray()['exhaustive']);
    }

    // --- Field boosts ---

    public function testFieldBoostPromotesTitleMatchOverBodyMatch(): void
    {
        // Doc 1 has "turbo" only in title (1 hit); doc 2 has "turbo" 3 times in body.
        // Without boosts, doc 2 would win (higher raw TF).
        // With title boost 5x vs body boost 1x, weighted_tf: doc1 = 5*1 = 5, doc2 = 1*3 = 3 → doc 1 wins.
        $index = new Index($this->dbPath, config: new Config(fieldBoosts: ['title' => 5.0, 'body' => 1.0]));
        $index->insert([
            ['id' => 1, 'title' => 'turbo engine', 'body' => 'A standard engine with no special features.'],
            ['id' => 2, 'title' => 'engine overview', 'body' => 'turbo turbo turbo details here'],
        ]);
        $result = $index->search('turbo');
        $this->assertSame([1, 2], $result->getIds());
    }

    public function testExclusionFacetCountsSubtractValuesStatsAndOrder(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            searchableAttributes: ['title'],
            filterableAttributes: ['hidden', 'price', 'label', 'mixedOut', 'mixedIn'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'a', 'price' => 10, 'label' => 'x', 'mixedOut' => 1, 'mixedIn' => 'small'],
            ['id' => 2, 'title' => 'b', 'price' => 5, 'label' => 'y', 'mixedOut' => 2, 'mixedIn' => 'small'],
            ['id' => 3, 'title' => 'c', 'label' => 'y'],
            ['id' => 4, 'title' => 'd', 'hidden' => 'yes', 'price' => 10, 'label' => 'x', 'mixedOut' => 'big'],
            ['id' => 5, 'title' => 'e', 'hidden' => 'yes', 'price' => 99, 'label' => 'x', 'mixedIn' => 3],
            ['id' => 6, 'title' => 'f', 'hidden' => 'yes', 'label' => 'x'],
        ]);
        $result = $index->search('', new SearchOptions(
            filter: ['hidden' => new FacetExclude('yes')],
            facets: ['price', 'label', 'mixedOut', 'mixedIn', 'hidden'],
            sortFacetValuesBy: ['*' => FacetOrder::Count],
        ));
        $this->assertSame([
            // A value left with no document goes, also as a bound; ties by value bytes ('10' < '5').
            'price'    => [10 => 1, 5 => 1],
            // x held 4 documents and y 2: three of x's are excluded, so y comes first now.
            'label'    => ['y' => 2, 'x' => 1],
            'mixedOut' => [1 => 1, 2 => 1],
            'mixedIn'  => ['small' => 2],
        ], $result->facetDistribution);
        $this->assertSame([
            'price'    => ['min' => 5.0, 'max' => 10.0],
            // The only string value was excluded: what remains is numeric, so it has stats.
            'mixedOut' => ['min' => 1.0, 'max' => 2.0],
        ], $result->facetStats);
    }

    public function testFieldBoostScoreIsTheSameWhateverTheFilterLeaves(): void
    {
        // Unfiltered, the pairs cover the term's rows (read in sequence); filtered to one document
        // of many, each pair is sought. Doc 1 holds the word in two fields (field_split), doc 2 in
        // one (field_id). Neither read, nor filtering before re-scoring, may change a score.
        $index = new Index(
            $this->dbPath,
            config: new Config(fieldBoosts: ['title' => 3.0, 'body' => 0.5]),
            schema: new SchemaConfig(searchableAttributes: ['title', 'body'], filterableAttributes: ['kind']),
        );
        $docs = [
            ['id' => 1, 'title' => 'turbo engine', 'body' => 'a turbo turbo story', 'kind' => 'one'],
            ['id' => 2, 'title' => 'turbo pump', 'body' => 'nothing else', 'kind' => 'two'],
        ];
        for ($id = 3; $id <= 12; $id++) {
            $docs[] = ['id' => $id, 'title' => 'plain', 'body' => 'turbo filler text', 'kind' => 'rest'];
        }
        $index->insert($docs);
        $details = function (?string $kind) use ($index): array {
            $hits = $index->search('turbo', new SearchOptions(
                limit: 20,
                filter: $kind === null ? [] : ['kind' => $kind],
                showRankingScoreDetails: true,
            ))->hits;
            return array_column($hits, '_rankingScoreDetails', 'id');
        };
        $all = $details(null);
        $this->assertCount(12, $all);
        $this->assertNotEquals($all[1], $all[2]);
        $this->assertSame([1 => $all[1]], $details('one'));
        $this->assertSame([2 => $all[2]], $details('two'));
    }

    /** @return array<string, array{0: int}> */
    public static function boostIdOffsetProvider(): array
    {
        // IDs that pack into one integer with their term, and IDs that do not (JSON pairs).
        return ['small ids' => [0], 'ids above 2^32' => [5_000_000_000], 'negative ids' => [-1_000]];
    }

    #[DataProvider('boostIdOffsetProvider')]
    public function testFieldBoostRanksAPrefixAndSeveralWordsAtAnyDocumentId(int $offset): void
    {
        // Doc +1: "turbo" twice in the body; doc +2: "turbine" once in the title; doc +3: "turbo"
        // in both. A title boost of 4 puts title matches first for the prefix "tur", and the
        // two-word query ranks the document with both words in its title first.
        $index = new Index($this->dbPath, config: new Config(fieldBoosts: ['title' => 4.0]));
        $index->insert([
            ['id' => $offset + 1, 'title' => 'engine kit', 'body' => 'turbo parts and turbo hoses for the engine'],
            ['id' => $offset + 2, 'title' => 'turbine', 'body' => 'a quiet unit'],
            ['id' => $offset + 3, 'title' => 'turbo engine', 'body' => 'one turbo'],
        ]);

        $this->assertSame([$offset + 3, $offset + 2, $offset + 1], $index->search('tur')->getIds());
        $this->assertSame([$offset + 3, $offset + 1], $index->search('turbo engine', new SearchOptions(
            matchingStrategy: MatchingStrategy::All,
        ))->getIds());
    }

    #[DataProvider('boostIdOffsetProvider')]
    public function testFieldBoostSeeksTheCandidatePairsAtAnyDocumentId(int $base): void
    {
        // 30 documents hold "lamp" once, only the second in its title. With two candidates the
        // field hits are sought per (term, document) pair: packed into one integer, or as JSON
        // pairs for IDs that do not fit (above 2^32, negative).
        $index = new Index($this->dbPath, config: new Config(
            fieldBoosts: ['title' => 10.0],
            limits: new Limits(candidatesPerWord: 2),
        ));
        $docs = [];
        for ($n = 0; $n < 30; $n++) {
            $title  = $n === 1;
            $docs[] = ['id' => $base + $n, 'title' => $title ? 'lamp' : 'plain', 'body' => $title ? 'plain' : 'lamp'];
        }
        $index->insert($docs);

        $ids = $index->search('lamp', new SearchOptions(asYouType: false, limit: 2))->getIds();
        $this->assertSame([$base + 1, $base], $ids);
    }

    public function testFieldBoostsOfOneGiveThePlainScores(): void
    {
        // The field-weighted rescoring with every weight 1 must equal plain BM25: a word repeated
        // in one field (field_id), a word in two fields (field_split), a field without a boost,
        // two query words and a one-word document.
        $docs = [
            ['id' => 1, 'title' => 'lamp lamp', 'body' => 'desk'],
            ['id' => 2, 'title' => 'desk', 'body' => 'lamp'],
            ['id' => 3, 'title' => 'lamp', 'body' => 'lamp desk lamp'],
            ['id' => 4, 'title' => 'lamp'],
            ['id' => 5, 'title' => 'chair', 'body' => 'table'],
        ];
        $scores = function (Config $config) use ($docs): array {
            $index = new Index($this->dbPath, config: $config, force: true);
            $index->insert($docs);
            $scores = [];
            foreach (['lamp', 'lamp desk'] as $q) {
                $hits  = $index->search($q, new SearchOptions(asYouType: false, showRankingScoreDetails: true))->hits;
                $byDoc = [];
                foreach ($hits as $hit) {
                    /** @var array{id: int, _rankingScoreDetails: array{bm25: array{score: float}}} $hit */
                    $byDoc[$hit['id']] = $hit['_rankingScoreDetails']['bm25']['score'];
                }
                ksort($byDoc);
                $scores[$q] = $byDoc;
            }
            $index->close();
            return $scores;
        };

        $plain    = $scores(new Config());
        $weighted = $scores(new Config(fieldBoosts: ['title' => 1.0]));
        $this->assertSame(array_map('array_keys', $plain), array_map('array_keys', $weighted));
        $this->assertEqualsWithDelta($plain, $weighted, 1e-9);
    }

    public function testFieldBoostEmptyArrayUsesNormalBM25(): void
    {
        // Empty fieldBoosts = uniform path; search should still return results normally.
        $index = new Index($this->dbPath, config: new Config(fieldBoosts: []));
        $index->insert([
            ['id' => 1, 'title' => 'alpha beta', 'body' => 'gamma delta'],
            ['id' => 2, 'title' => 'gamma delta', 'body' => 'alpha beta'],
        ]);
        $result = $index->search('alpha');
        $this->assertContains(1, $result->getIds());
        $this->assertContains(2, $result->getIds());
    }

    public function testFieldBoostWithUnknownFieldNameIsIgnored(): void
    {
        // A boost for a field that no document has should not crash; scoring degrades to 0 tf,
        // but the query still returns the docs (they have the term in another field).
        $index = new Index($this->dbPath, config: new Config(fieldBoosts: ['nonexistent' => 10.0]));
        $index->insert([
            ['id' => 1, 'title' => 'widget', 'body' => 'some content'],
        ]);
        $result = $index->search('widget');
        $this->assertContains(1, $result->getIds());
    }

    public function testFieldBoostOnReopenedIndex(): void
    {
        // Build the index, close, reopen with a config that has boosts.
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'turbo car', 'body' => 'generic content'],
            ['id' => 2, 'title' => 'generic car', 'body' => str_repeat('turbo ', 10)],
        ]);
        $index->close();

        $index2 = new Index($this->dbPath, config: new Config(fieldBoosts: ['title' => 5.0, 'body' => 1.0]));
        $result = $index2->search('turbo');
        $this->assertSame([1, 2], $result->getIds());
    }

    public function testFieldBoostUpsertUpdatesFieldHits(): void
    {
        // Upsert should replace old doclist field rows, not accumulate them.
        $index = new Index($this->dbPath, config: new Config(fieldBoosts: ['title' => 3.0, 'body' => 1.0]));
        $index->insert([['id' => 1, 'title' => 'widget', 'body' => 'generic content']]);
        // Now replace: "widget" moved to body only; title no longer has it.
        $index->upsert([['id' => 1, 'title' => 'product overview', 'body' => 'widget listed here']]);

        $result = $index->search('widget');
        $this->assertContains(1, $result->getIds());
    }

    public function testFieldBoostDeleteClearsFieldHits(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'target document', 'body' => 'content']]);
        $index->delete(1);
        // After delete, index should be empty.
        $result = $index->search('target');
        $this->assertSame([], $result->getIds());
    }

    public function testFieldBoostClearClearsFieldHits(): void
    {
        $index = new Index($this->dbPath, config: new Config(fieldBoosts: ['title' => 2.0]));
        $index->insert([['id' => 1, 'title' => 'alpha', 'body' => 'content']]);
        $index->clear();
        $this->assertSame(0, $index->count());
        $result = $index->search('alpha');
        $this->assertSame([], $result->getIds());
    }

    public function testFieldBoostBulkInsertPreservesScoreOrder(): void
    {
        // Bulk insert (>1 doc) should produce the same boost-ordering as single inserts.
        // Title boost 5x: weighted_tf for doc1 = 5*1=5, doc2 body 3 hits = 1*3=3 → doc1 ranks first.
        $index = new Index($this->dbPath, config: new Config(fieldBoosts: ['title' => 5.0, 'body' => 1.0]));
        $index->insert([
            ['id' => 1, 'title' => 'turbo engine', 'body' => 'a plain description'],
            ['id' => 2, 'title' => 'engine specs', 'body' => 'turbo turbo turbo here'],
            ['id' => 3, 'title' => 'car guide', 'body' => 'another plain description'],
        ]);
        $result = $index->search('turbo');
        $this->assertSame(1, $result->getIds()[0], 'Title match should rank first with high title boost');
    }

    // --- Synonyms: API management ---

    public function testGetSynonymsEmptyOnFreshIndex(): void
    {
        $index = new Index($this->dbPath);
        $this->assertSame([], $index->getSynonyms());
    }

    public function testSetEquivalencesStoresBothDirections(): void
    {
        $index = new Index($this->dbPath);
        $index->setSynonyms(equivalences: [['car', 'automobile']]);
        $synonyms = $index->getSynonyms();
        $this->assertContains('automobile', $synonyms['car']);
        $this->assertContains('car', $synonyms['automobile']);
    }

    public function testSetOneWayStoresOnlySourceToTarget(): void
    {
        $index = new Index($this->dbPath);
        $index->setSynonyms(oneWay: ['phone' => ['smartphone', 'mobile']]);
        $synonyms = $index->getSynonyms();
        $this->assertContains('smartphone', $synonyms['phone']);
        $this->assertContains('mobile', $synonyms['phone']);
        $this->assertArrayNotHasKey('smartphone', $synonyms);
        $this->assertArrayNotHasKey('mobile', $synonyms);
    }

    public function testSetSynonymsReplacesExisting(): void
    {
        $index = new Index($this->dbPath);
        $index->setSynonyms(equivalences: [['car', 'automobile']]);
        $index->setSynonyms(equivalences: [['sedan', 'coupe']]);
        $synonyms = $index->getSynonyms();
        $this->assertArrayNotHasKey('car', $synonyms);
        $this->assertArrayHasKey('sedan', $synonyms);
    }

    public function testASynonymTargetMatchesOnlyItsWholeWord(): void
    {
        // "automobile" starts with the target auto, "sedam" is a typo of the target sedan:
        // neither is a synonym match, in search() or searchBoolean().
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'automobile'],
            ['id' => 2, 'title' => 'sedam'],
            ['id' => 3, 'title' => 'auto'],
        ]);
        $index->setSynonyms(oneWay: ['car' => ['auto'], 'vehicle' => ['sedan']]);
        $exact = new SearchOptions(asYouType: false);

        $this->assertSame([3], $index->search('car', $exact)->getIds());
        $this->assertSame([], $index->search('vehicle', $exact)->getIds());
        $this->assertSame([3], $index->searchBoolean('car', $exact)->getIds());
        $this->assertSame([], $index->searchBoolean('vehicle', $exact)->getIds());
    }

    public function testSetSynonymsKeepsPairsThatShareATargetOrTheirLetters(): void
    {
        $index = new Index($this->dbPath);
        $index->setSynonyms(oneWay: [
            'car' => ['auto', 'auto'],
            'bus' => ['auto'],
            'xy'  => ['z'],
            'x'   => ['yz'],
        ]);

        $synonyms = $index->getSynonyms();
        ksort($synonyms);
        $this->assertSame(['bus' => ['auto'], 'car' => ['auto'], 'x' => ['yz'], 'xy' => ['z']], $synonyms);
    }

    public function testClearSynonymsEmptiesAll(): void
    {
        $index = new Index($this->dbPath);
        $index->setSynonyms(equivalences: [['car', 'automobile']]);
        $index->clearSynonyms();
        $this->assertSame([], $index->getSynonyms());
    }

    public function testSetSynonymsNormalizesCase(): void
    {
        $index = new Index($this->dbPath);
        $index->setSynonyms(equivalences: [['CAR', 'Automobile']]);
        $synonyms = $index->getSynonyms();
        $this->assertArrayHasKey('car', $synonyms);
        $this->assertContains('automobile', $synonyms['car']);
    }

    public function testSetSynonymsSkipsMultiWordTerms(): void
    {
        $index   = new Index($this->dbPath);
        $skipped = $index->setSynonyms(oneWay: ['mobile phone' => ['smartphone']]);
        $this->assertSame([], $index->getSynonyms());
        $this->assertSame(['mobile phone'], $skipped);
    }

    public function testSetSynonymsSkipsMultiWordTargets(): void
    {
        $index   = new Index($this->dbPath);
        $skipped = $index->setSynonyms(oneWay: ['phone' => ['mobile device', 'smartphone']]);
        $synonyms = $index->getSynonyms();
        $this->assertArrayHasKey('phone', $synonyms);
        $this->assertNotContains('mobile device', $synonyms['phone']);
        $this->assertContains('smartphone', $synonyms['phone']);
        $this->assertSame(['mobile device'], $skipped);
    }

    public function testSetSynonymsReturnsEmptyWhenNoTermsSkipped(): void
    {
        $index   = new Index($this->dbPath);
        $skipped = $index->setSynonyms(equivalences: [['car', 'automobile']]);
        $this->assertSame([], $skipped);
    }

    public function testSetSynonymsSkipsMultiWordTermsInEquivalenceGroup(): void
    {
        $index   = new Index($this->dbPath);
        $skipped = $index->setSynonyms(equivalences: [['car', 'automobile', 'motor vehicle']]);
        $synonyms = $index->getSynonyms();
        $this->assertArrayHasKey('car', $synonyms);
        $this->assertContains('automobile', $synonyms['car']);
        $this->assertSame(['motor vehicle'], $skipped);
    }

    // --- Synonyms: search expansion ---

    public function testEquivalenceSynonymExpandsSearchForOriginalTerm(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'automobile show'],
            ['id' => 2, 'title' => 'bike race'],
        ]);
        $index->setSynonyms(equivalences: [['car', 'automobile']]);
        $this->assertContains(1, $index->search('car')->getIds());
    }

    public function testEquivalenceSynonymExpandsSearchForOtherTerm(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'car show'],
            ['id' => 2, 'title' => 'bike race'],
        ]);
        $index->setSynonyms(equivalences: [['car', 'automobile']]);
        $this->assertContains(1, $index->search('automobile')->getIds());
    }

    public function testOneWaySynonymExpandsSearch(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'smartphone review'],
            ['id' => 2, 'title' => 'laptop review'],
        ]);
        $index->setSynonyms(oneWay: ['phone' => ['smartphone']]);
        $this->assertContains(1, $index->search('phone')->getIds());
        $this->assertNotContains(2, $index->search('phone')->getIds());
    }

    public function testOneWaySynonymDoesNotExpandReverse(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'phone review'],
            ['id' => 2, 'title' => 'laptop review'],
        ]);
        $index->setSynonyms(oneWay: ['phone' => ['smartphone']]);
        $this->assertNotContains(1, $index->search('smartphone')->getIds());
    }

    public function testMultipleSynonymTargetsAllExpand(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'smartphone model'],
            ['id' => 2, 'title' => 'mobile model'],
            ['id' => 3, 'title' => 'laptop model'],
        ]);
        $index->setSynonyms(oneWay: ['phone' => ['smartphone', 'mobile']]);
        $ids = $index->search('phone')->getIds();
        $this->assertContains(1, $ids);
        $this->assertContains(2, $ids);
        $this->assertNotContains(3, $ids);
    }

    public function testNoSynonymExpansionWithoutSynonymsSet(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'automobile'],
            ['id' => 2, 'title' => 'car'],
        ]);
        $ids = $index->search('car', new SearchOptions(asYouType: false))->getIds();
        $this->assertContains(2, $ids);
        $this->assertNotContains(1, $ids);
    }

    // --- Synonyms: boolean search expansion ---

    public function testSynonymExpandsBooleanSearch(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'automobile show'],
            ['id' => 2, 'title' => 'bike race'],
        ]);
        $index->setSynonyms(equivalences: [['car', 'automobile']]);
        $this->assertContains(1, $index->searchBoolean('car')->getIds());
    }

    public function testOneWaySynonymInBooleanDoesNotExpandReverse(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'phone review'],
        ]);
        $index->setSynonyms(oneWay: ['phone' => ['smartphone']]);
        $this->assertNotContains(1, $index->searchBoolean('smartphone')->getIds());
    }

    // --- Synonyms: phrase exclusion ---

    public function testSynonymNotAppliedInsideQuotedPhrase(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'automobile show'],
            ['id' => 2, 'title' => 'car show'],
        ]);
        $index->setSynonyms(equivalences: [['car', 'automobile']]);
        $result = $index->search('"automobile"');
        $this->assertContains(1, $result->getIds());
        $this->assertNotContains(2, $result->getIds());
    }

    // --- Synonyms: persistence ---

    public function testSynonymsPersistAfterReopenAndSearch(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'automobile']]);
        $index->setSynonyms(equivalences: [['car', 'automobile']]);
        $index->close();

        $index = new Index($this->dbPath);
        $this->assertContains(1, $index->search('car')->getIds());
    }

    // --- Synonyms: stemmer normalization ---

    public function testSetSynonymsNormalizesWithStemmer(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(stemmer: EnglishStemmer::class));
        $index->insert([['id' => 1, 'title' => 'sedan']]);
        // 'cars' stems to 'car'; synonym target 'sedan' is unchanged.
        // Searching 'car' should find the sedan doc via synonym.
        $index->setSynonyms(oneWay: ['cars' => ['sedan']]);
        $this->assertContains(1, $index->search('car', new SearchOptions(asYouType: false))->getIds());
    }

    // --- Synonyms: rebuild ---

    public function testRebuildPreservesSynonymsMap(): void
    {
        $index = new Index($this->dbPath);
        $index->setSynonyms(equivalences: [['car', 'automobile']]);
        $index->close();

        $rebuilt = Index::rebuild($this->dbPath, function (Index $new): void {
            $new->insert([['id' => 1, 'title' => 'car']]);
        });

        $synonyms = $rebuilt->getSynonyms();
        $this->assertArrayHasKey('car', $synonyms);
        $this->assertContains('automobile', $synonyms['car']);
    }

    public function testRebuildPreservedSynonymsWorkInSearch(): void
    {
        $index = new Index($this->dbPath);
        $index->setSynonyms(equivalences: [['car', 'automobile']]);
        $index->close();

        $rebuilt = Index::rebuild($this->dbPath, function (Index $new): void {
            $new->insert([['id' => 1, 'title' => 'automobile']]);
        });

        $this->assertContains(1, $rebuilt->search('car')->getIds());
    }

    public function testRebuildCallbackCanClearSynonyms(): void
    {
        $index = new Index($this->dbPath);
        $index->setSynonyms(equivalences: [['car', 'automobile']]);
        $index->close();

        $rebuilt = Index::rebuild($this->dbPath, function (Index $new): void {
            $new->clearSynonyms();
            $new->insert([['id' => 1, 'title' => 'automobile']]);
        });

        $this->assertSame([], $rebuilt->getSynonyms());
        $this->assertNotContains(1, $rebuilt->search('car')->getIds());
    }

    public function testRebuildWithNoExistingSynonymsIsOk(): void
    {
        new Index($this->dbPath)->close();

        $rebuilt = Index::rebuild($this->dbPath, function (Index $new): void {
            $new->insert([['id' => 1, 'title' => 'sedan']]);
        });

        $this->assertSame([], $rebuilt->getSynonyms());
        $this->assertContains(1, $rebuilt->search('sedan')->getIds());
    }

    // --- Write-lock contention (BEGIN IMMEDIATE) ---

    public function testWriteFailsFastWhenLockHeldAndBusyTimeoutZero(): void
    {
        $index = new Index($this->dbPath, config: new Config(busyTimeoutMs: 0));
        $index->insert([['id' => 1, 'title' => 'sedan']]);

        // A second connection takes the write lock and holds it.
        $blocker = new \PDO('sqlite:' . $this->dbPath);
        $blocker->exec('PRAGMA busy_timeout = 0');
        $blocker->exec('BEGIN IMMEDIATE');

        try {
            $this->expectException(\PDOException::class);
            $index->insert([['id' => 2, 'title' => 'coupe']]);
        } finally {
            $blocker->exec('ROLLBACK');
        }
    }

    public function testWriteSucceedsAfterLockReleased(): void
    {
        $index = new Index($this->dbPath, config: new Config(busyTimeoutMs: 0));
        $index->insert([['id' => 1, 'title' => 'sedan']]);

        $blocker = new \PDO('sqlite:' . $this->dbPath);
        $blocker->exec('PRAGMA busy_timeout = 0');
        $blocker->exec('BEGIN IMMEDIATE');
        $caught = null;
        try {
            $index->insert([['id' => 2, 'title' => 'coupe']]);
        } catch (\Throwable $caught) {
        }
        $this->assertInstanceOf(\PDOException::class, $caught);
        $blocker->exec('ROLLBACK');

        $index->insert([['id' => 2, 'title' => 'coupe']]);
        $this->assertContains(2, $index->search('coupe')->getIds());
    }

    // --- Cross-connection cache invalidation (PRAGMA data_version) ---

    public function testReaderSeesExternalInsertAfterWarmCaches(): void
    {
        $writer = new Index($this->dbPath);
        $writer->insert([['id' => 1, 'title' => 'sedan']]);

        $reader = new Index($this->dbPath, readonly: true);
        $this->assertSame(1, $reader->count());
        $this->assertSame(1, $reader->inspectQuery('sedan')->tokens[0]->numDocs);

        $writer->insert([['id' => 2, 'title' => 'sedan coupe']]);

        $this->assertSame(2, $reader->count());
        $this->assertSame(2, $reader->inspectQuery('sedan')->tokens[0]->numDocs);
        $this->assertSame(2, $reader->search('sedan')->totalHits);
    }

    public function testReaderSeesExternalSynonymChange(): void
    {
        $writer = new Index($this->dbPath);
        $writer->insert([['id' => 1, 'title' => 'automobile']]);

        $reader = new Index($this->dbPath, readonly: true);
        $this->assertSame([], $reader->getSynonyms());
        $this->assertNotContains(1, $reader->search('car')->getIds());

        $writer->setSynonyms(equivalences: [['car', 'automobile']]);

        $this->assertArrayHasKey('car', $reader->getSynonyms());
        $this->assertContains(1, $reader->search('car')->getIds());
    }

    public function testWriteAfterExternalTermPruneReindexesTerm(): void
    {
        // B caches the term ID for 'sedan'; A then deletes the only document using
        // it, pruning the wordlist row. B's next insert must not trust the dead
        // cached ID, or the term would silently vanish from the index.
        $b = new Index($this->dbPath);
        $b->insert([['id' => 1, 'title' => 'sedan']]);

        $a = new Index($this->dbPath);
        $a->delete(1);

        $b->insert([['id' => 2, 'title' => 'sedan']]);
        $this->assertContains(2, $b->search('sedan')->getIds());
        $this->assertContains(2, $a->search('sedan')->getIds());
    }

    // --- attributesToRetrieve ---

    private function retrievalIndex(): Index
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'electric sedan', 'body' => 'a quiet electric car', 'year' => 2024],
            ['id' => 2, 'title' => 'diesel coupe', 'body' => 'a loud diesel car', 'year' => 2019],
        ]);
        return $index;
    }

    /** @return array<string, mixed> */
    private function fullDocOne(): array
    {
        return ['id' => 1, 'title' => 'electric sedan', 'body' => 'a quiet electric car', 'year' => 2024];
    }

    public function testAttributesToRetrieveNullReturnsWholeDocument(): void
    {
        $hit = $this->retrievalIndex()->search('sedan')->getHit(0);
        $this->assertSame($this->fullDocOne(), $hit);
    }

    public function testAttributesToRetrieveEmptyReturnsIdStubs(): void
    {
        $result = $this->retrievalIndex()->search('car', new SearchOptions(attributesToRetrieve: []));

        $this->assertSame(2, $result->totalHits);
        foreach ($result as $hit) {
            $this->assertSame(['id'], array_keys($hit));
        }
        $this->assertSame([1, 2], $result->getIds());
    }

    public function testAttributesToRetrieveFieldListKeepsOnlyThoseFields(): void
    {
        $hit = $this->retrievalIndex()
            ->search('sedan', new SearchOptions(attributesToRetrieve: ['title']))
            ->getHit(0);

        $this->assertSame(['id' => 1, 'title' => 'electric sedan'], $hit);
    }

    public function testAttributesToRetrieveKeepsEveryListedField(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'a', 'body' => 'b', 'extra' => 'c']]);

        $hit = $index->search('a', new SearchOptions(attributesToRetrieve: ['title', 'body']))->getHit(0);
        $this->assertSame(['id' => 1, 'title' => 'a', 'body' => 'b'], $hit);
    }

    public function testAttributesToRetrieveWildcardReturnsWholeDocument(): void
    {
        $hit = $this->retrievalIndex()
            ->search('sedan', new SearchOptions(attributesToRetrieve: ['*']))
            ->getHit(0);

        $this->assertSame($this->fullDocOne(), $hit);
    }

    public function testAttributesToRetrieveKeepsFormattedAndHighlightsFullText(): void
    {
        // 'body' is highlighted but not retrieved: the highlight must still be computed
        // from the full stored value, and _formatted must survive the key filtering.
        $hit = $this->retrievalIndex()->search('quiet', new SearchOptions(
            attributesToHighlight: ['body'],
            attributesToRetrieve: ['title'],
        ))->getHit(0);

        $this->assertSame(['id', 'title', '_formatted'], array_keys($hit));
        $this->assertIsArray($hit['_formatted']);
        $this->assertSame('a <mark>quiet</mark> electric car', $hit['_formatted']['body']);
        $this->assertArrayNotHasKey('body', $hit);
    }

    public function testAttributesToRetrieveEmptySkipsStoreLookup(): void
    {
        $index = $this->retrievalIndex();
        $index->close();

        // A readonly reopen proves nothing is written; the point is that an empty
        // retrieve list produces stubs even though the store is enabled and populated.
        $read   = new Index($this->dbPath, readonly: true);
        $result = $read->search('sedan', new SearchOptions(attributesToRetrieve: []));

        $this->assertSame([['id' => 1]], $result->hits);
        $this->assertNotNull($read->get(1));
    }

    public function testAttributesToRetrieveAppliesToBooleanSearch(): void
    {
        $hit = $this->retrievalIndex()
            ->searchBoolean('sedan', new SearchOptions(attributesToRetrieve: ['year']))
            ->getHit(0);

        $this->assertSame(['id' => 1, 'year' => 2024], $hit);
    }

    public function testAttributesToRetrieveAppliesToBrowse(): void
    {
        $result = $this->retrievalIndex()->search('', new SearchOptions(attributesToRetrieve: ['title']));

        $this->assertSame(['id' => 2, 'title' => 'diesel coupe'], $result->getHit(0));
    }

    // --- schema version / covering facet index ---

    /**
     * @param  list<string> $params
     * @return list<string>
     */
    private function indexPlanFor(string $path, string $sql, array $params): array
    {
        $pdo  = new \PDO('sqlite:' . $path);
        $stmt = $pdo->prepare('EXPLAIN QUERY PLAN ' . $sql);
        $stmt->execute($params);
        /** @var list<array{detail: string}> $rows */
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        return array_map(static fn(array $r): string => $r['detail'], $rows);
    }

    /** Read the stored DDL for a named index, or '' when it does not exist. */
    private function indexDdl(string $path, string $indexName): string
    {
        $pdo  = new \PDO('sqlite:' . $path);
        $stmt = $pdo->prepare("SELECT sql FROM sqlite_master WHERE type='index' AND name=?");
        $stmt->execute([$indexName]);
        $sql = $stmt->fetchColumn();

        return is_string($sql) ? $sql : '';
    }

    private function facetIndex(): Index
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['color', 'size'],
            sortableAttributes: ['color', 'size'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'red shirt',  'color' => 'red',  'size' => 42],
            ['id' => 2, 'title' => 'blue shirt', 'color' => 'blue', 'size' => 44],
            ['id' => 3, 'title' => 'red pants',  'color' => 'red',  'size' => 42],
        ]);
        return $index;
    }

    private const string HTML_BODY = '<p>fast</p><p>delivery</p> <script>trackingpixel()</script> '
        . '<p>Fit &amp; Flare caf&eacute;</p>';

    public function testStripHtmlIndexesVisibleText(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(stripHtml: true));
        $index->insert([['id' => 1, 'body' => self::HTML_BODY]]);

        $this->assertSame([1], $index->search('fast', new SearchOptions(asYouType: false))->getIds());
        $this->assertSame([1], $index->search('delivery', new SearchOptions(asYouType: false))->getIds());
        $this->assertSame([1], $index->search('café', new SearchOptions(asYouType: false))->getIds());
        $this->assertSame([], $index->search('fastdelivery', new SearchOptions(asYouType: false))->getIds());
        $this->assertSame([], $index->search('trackingpixel', new SearchOptions(asYouType: false))->getIds());
        $this->assertSame([], $index->searchBoolean('amp', new SearchOptions(asYouType: false))->getIds());
        // The stored document keeps the raw HTML.
        $this->assertSame(self::HTML_BODY, $index->get(1)['body'] ?? null);
    }

    /** Set the schema_version key of a closed index file; null deletes it (files before 1.5.0). */
    private function setSchemaVersion(string $path, ?int $revision): void
    {
        $pdo = new \PDO('sqlite:' . $path);
        $revision === null
            ? $pdo->exec("DELETE FROM info WHERE key = 'schema_version'")
            : $pdo->exec("UPDATE info SET value = '{$revision}' WHERE key = 'schema_version'");
    }

    /** @return iterable<string, array{0: int|null}> */
    public static function oneXRevisions(): iterable
    {
        yield 'no version key (before 1.5.0)' => [null];
        yield 'revision 1' => [1];
        yield 'revision 2' => [2];
        yield 'revision 3 (1.6.0 to 1.7.x)' => [3];
    }

    #[DataProvider('oneXRevisions')]
    public function testOpeningA1xIndexThrowsWithRecreateHint(?int $revision): void
    {
        new Index($this->dbPath)->close();
        $this->setSchemaVersion($this->dbPath, $revision);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('written by Fuzor 1.x');
        $this->expectExceptionMessage('force: true');
        new Index($this->dbPath);
    }

    public function testOpeningA1xIndexReadonlyThrows(): void
    {
        new Index($this->dbPath)->close();
        $this->setSchemaVersion($this->dbPath, 3);

        $this->expectException(QueryException::class);
        new Index($this->dbPath, readonly: true);
    }

    public function testOpeningAnIndexFromANewerVersionThrows(): void
    {
        new Index($this->dbPath)->close();
        $this->setSchemaVersion($this->dbPath, Index::CURRENT_SCHEMA_VERSION + 1);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('newer version of Fuzor');
        new Index($this->dbPath);
    }

    /** @return iterable<string, array{0: int|null}> */
    public static function otherRevisions(): iterable
    {
        yield from self::oneXRevisions();
        yield 'newer revision' => [Index::CURRENT_SCHEMA_VERSION + 1];
    }

    #[DataProvider('otherRevisions')]
    public function testRebuildWithACallbackReplacesAnIndexOfAnotherRevision(?int $revision): void
    {
        $old = new Index($this->dbPath);
        $old->insert([['id' => 1, 'title' => 'old sedan']]);
        $old->close();
        $this->setSchemaVersion($this->dbPath, $revision);

        $index = Index::rebuild(
            $this->dbPath,
            fn(Index $new) => $new->insert([['id' => 2, 'title' => 'new wagon', 'color' => 'red']]),
            new SchemaConfig(filterableAttributes: ['color']),
        );

        $this->assertSame(Index::CURRENT_SCHEMA_VERSION, $index->schemaVersion);
        $this->assertSame([2], $index->search('wagon', new SearchOptions(filter: ['color' => 'red']))->getIds());
        $this->assertSame([], $index->search('sedan')->getIds());
        $this->assertSame(['color'], $index->filterableAttributes);
    }

    public function testRebuildOfAnotherRevisionNeedsASchema(): void
    {
        new Index($this->dbPath)->close();
        $this->setSchemaVersion($this->dbPath, 3);

        try {
            Index::rebuild($this->dbPath, fn(Index $new) => $new->insert([['id' => 1, 'title' => 'x']]));
            $this->fail('Expected a QueryException');
        } catch (QueryException $e) {
            $this->assertStringContainsString('cannot inherit its schema', $e->getMessage());
        }
        $this->assertFalse(is_link($this->dbPath));
    }

    public function testRebuildWithoutACallbackStillRejectsAnotherRevision(): void
    {
        $old = new Index($this->dbPath);
        $old->insert([['id' => 1, 'title' => 'old sedan']]);
        $old->close();
        $this->setSchemaVersion($this->dbPath, 3);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('written by Fuzor 1.x');
        Index::rebuild($this->dbPath);
    }

    public function testRebuildStillRejectsAFileThatIsNoIndex(): void
    {
        new \PDO('sqlite:' . $this->dbPath)->exec('CREATE TABLE notes (body TEXT)');

        try {
            Index::rebuild($this->dbPath, fn(Index $new) => null, new SchemaConfig());
            $this->fail('Expected an exception');
        } catch (\Throwable $e) {
            $this->assertNotInstanceOf(\PHPUnit\Framework\AssertionFailedError::class, $e);
        }
        $this->assertFalse(is_link($this->dbPath));
        $this->assertSame(1, $this->scalarQuery("SELECT COUNT(*) FROM sqlite_master WHERE name = 'notes'"));
    }

    public function testForceRecreatesA1xIndex(): void
    {
        new Index($this->dbPath)->close();
        $this->setSchemaVersion($this->dbPath, 3);

        $index = new Index($this->dbPath, force: true, schema: new SchemaConfig(
            filterableAttributes: ['color'],
            sortableAttributes: ['color'],
        ));
        $index->insert([['id' => 1, 'title' => 'red shirt', 'color' => 'red']]);

        $this->assertSame(Index::CURRENT_SCHEMA_VERSION, $index->schemaVersion);
        $this->assertSame([1], $index->search('shirt', new SearchOptions(filter: ['color' => 'red']))->getIds());
    }

    public function testDocumentStoreFlagIsWrittenEitherWay(): void
    {
        new Index($this->dbPath, schema: new SchemaConfig(store: false))->close();
        $stmt = new \PDO('sqlite:' . $this->dbPath)->query("SELECT value FROM info WHERE key = 'has_document_store'");

        $this->assertNotFalse($stmt);
        $this->assertSame('0', $stmt->fetchColumn());
        $this->assertFalse(new Index($this->dbPath)->documentStoreEnabled);
    }

    public function testNewIndexReportsCurrentSchemaVersion(): void
    {
        $index = new Index($this->dbPath);
        $this->assertSame(Index::CURRENT_SCHEMA_VERSION, $index->schemaVersion);
        $index->close();

        $this->assertSame(Index::CURRENT_SCHEMA_VERSION, new Index($this->dbPath)->schemaVersion);
    }

    public function testCurrentSchemaUsesCoveringIndexForFacetJoin(): void
    {
        $this->facetIndex()->close();

        $plan = $this->indexPlanFor(
            $this->dbPath,
            'SELECT fv.key_id, fv.value, fv.num_value
             FROM json_each(?) je
             CROSS JOIN facet_values fv ON fv.doc_id = je.value
             WHERE fv.key_id IN (SELECT value FROM json_each(?))',
            [json_encode([1, 2, 3], JSON_THROW_ON_ERROR), json_encode([1], JSON_THROW_ON_ERROR)],
        );

        $this->assertNotEmpty(
            array_filter($plan, static fn(string $d): bool => str_contains($d, 'COVERING INDEX facet_doc_id_index')),
            "Expected a covering-index plan, got:\n" . implode("\n", $plan),
        );
    }

    public function testBulkLoadPreservesCurrentSchemaIndexShape(): void
    {
        $index = $this->facetIndex();
        $docs  = [];
        for ($i = 10; $i < 1_015; $i++) {
            $docs[] = ['id' => $i, 'title' => "shirt {$i}", 'color' => 'green', 'size' => 40];
        }
        $index->insert($docs);
        $index->close();

        $this->assertStringContainsString('num_value', $this->indexDdl($this->dbPath, 'facet_doc_id_index'));
    }

    public function testSnapshotPropagatesSourceSchemaVersion(): void
    {
        $snapPath = sys_get_temp_dir() . '/fuzor_test_schemasnap_' . uniqid() . '.db';
        $index    = $this->facetIndex();

        try {
            $index->snapshotTo($snapPath);
            $index->close();
            $this->assertSame(Index::CURRENT_SCHEMA_VERSION, new Index($snapPath)->schemaVersion);
        } finally {
            self::removeIndexFiles($snapPath);
        }
    }

    // --- completing keyword groups truncated at candidatesPerWord ---

    /** Five docs where "shirt" is frequent, one with both words, two with "casual" only (doc 7 twice). */
    private function truncationIndex(int $maxDocs): Index
    {
        $index = new Index($this->dbPath, force: true, config: new Config(
            limits: new Limits(candidatesPerWord: $maxDocs),
        ));
        $index->insert([
            ['id' => 1, 'title' => 'shirt shirt shirt'],
            ['id' => 2, 'title' => 'shirt shirt shirt'],
            ['id' => 3, 'title' => 'shirt shirt shirt'],
            ['id' => 4, 'title' => 'shirt shirt'],
            ['id' => 5, 'title' => 'shirt shirt'],
            ['id' => 6, 'title' => 'casual shirt'],
            ['id' => 7, 'title' => 'casual casual'],
            ['id' => 8, 'title' => 'casual jacket'],
        ]);
        return $index;
    }

    public function testDocumentMatchingAllWordsRanksFirstWhenACommonWordIsTruncated(): void
    {
        // "shirt" (6 docs) is cut to its 3 best rows; doc 6 is found through "casual" and must
        // still count as matching both words.
        $result = $this->truncationIndex(3)->search('casual shirt', new SearchOptions(asYouType: false));

        $this->assertSame(6, $result->getIds()[0]);
        // Both buckets are complete: the full matches are read exactly, and "casual" alone was
        // read whole. Documents with only "shirt" are not results (MatchingStrategy::Last).
        $this->assertTrue($result->exhaustive);
    }

    /**
     * Every word's candidatesPerWord (2) best rows are documents with that word only (repeated, so they rank
     * first); the full matches 1 and 2 mention each word once, docs 3 and 4 have women + cotton.
     */
    private function commonWordsIndex(): Index
    {
        $index = new Index($this->dbPath, force: true, config: new Config(
            limits: new Limits(candidatesPerWord: 2),
        ), schema: new SchemaConfig(
            filterableAttributes: ['color'],
        ));
        $docs = [
            ['id' => 1, 'title' => 'women cotton dress', 'color' => 'red'],
            ['id' => 2, 'title' => 'cotton dress for women', 'color' => 'blue'],
            ['id' => 3, 'title' => 'women cotton socks', 'color' => 'red'],
            ['id' => 4, 'title' => 'cotton gloves women', 'color' => 'blue'],
        ];
        $id = 10;
        foreach (['women', 'cotton', 'dress', 'dresser'] as $word) {
            for ($i = 0; $i < 4; $i++) {
                $docs[] = ['id' => $id++, 'title' => "{$word} {$word} {$word} {$word}", 'color' => 'red'];
            }
        }
        $index->insert($docs);
        return $index;
    }

    public function testFullMatchesOutsideEveryWordsBestRowsAreFound(): void
    {
        $result = $this->commonWordsIndex()->search('women cotton dress', new SearchOptions(asYouType: false));

        // Words buckets: both full matches, then women + cotton, then women alone.
        $this->assertEqualsCanonicalizing([1, 2], array_slice($result->getIds(), 0, 2));
        $this->assertEqualsCanonicalizing([3, 4], array_slice($result->getIds(), 2, 2));
        // "women" (8 documents) was cut at candidatesPerWord but is within 4 × candidatesPerWord, so it was read
        // whole: every bucket is exact.
        $this->assertTrue($result->exhaustive);
    }

    public function testAllStrategyCountsEveryFullMatchExactly(): void
    {
        $result = $this->commonWordsIndex()->search('women cotton dress', new SearchOptions(
            asYouType: false,
            matchingStrategy: MatchingStrategy::All,
        ));

        $this->assertEqualsCanonicalizing([1, 2], $result->getIds());
        $this->assertSame(2, $result->totalHits);
        $this->assertTrue($result->exhaustive);
    }

    public function testExactBucketsHoldUnderAFilterAndAPrefixWord(): void
    {
        $index = $this->commonWordsIndex();

        // "dre" expands to dress and dresser (a group of several terms).
        $prefix = $index->search('women cotton dre', new SearchOptions(matchingStrategy: MatchingStrategy::All));
        $this->assertEqualsCanonicalizing([1, 2], $prefix->getIds());
        $this->assertTrue($prefix->exhaustive);
        // With a rare first word the expanded group is probed per document instead.
        $index->insert([['id' => 5, 'title' => 'zebra dresser', 'color' => 'red'], ['id' => 6, 'title' => 'zebra']]);
        $rare = $index->search('zebra dre', new SearchOptions(matchingStrategy: MatchingStrategy::All));
        $this->assertSame([5], $rare->getIds());

        // The filter leaves one full match; the women + cotton bucket follows exactly.
        $red = $index->search('women cotton dress', new SearchOptions(asYouType: false, filter: ['color' => 'red']));
        $this->assertSame([1, 3], array_slice($red->getIds(), 0, 2));
    }

    public function testPhraseMatchesOutsideEveryWordsBestRowsAreFound(): void
    {
        $result = $this->commonWordsIndex()->search('women "cotton dress"', new SearchOptions(asYouType: false));

        $this->assertEqualsCanonicalizing([1, 2], $result->getIds());
    }

    public function testCappedPhraseTotalsCountOnlyTheContiguousSequence(): void
    {
        // candidatesPerWord 1 cuts every word, so totals, facet counts and the distinct total come from
        // the result-set SQL, which may drive from the phrase's positions rows.
        $index = new Index($this->dbPath, config: new Config(
            limits: new Limits(candidatesPerWord: 1),
        ), schema: new SchemaConfig(
            filterableAttributes: ['color', 'brand'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'blue jeans shirt', 'color' => 'red', 'brand' => 'a'],
            ['id' => 2, 'title' => 'blue jeans shirt', 'color' => 'red', 'brand' => 'a'],
            ['id' => 3, 'title' => 'jeans blue shirt', 'color' => 'red', 'brand' => 'b'],
            ['id' => 4, 'title' => 'blue shirt jeans', 'color' => 'green', 'brand' => 'b'],
            ['id' => 5, 'title' => 'blue jeans', 'color' => 'green', 'brand' => 'b'],
            ['id' => 6, 'title' => 'shirt blue jeans blue jeans', 'color' => 'green', 'brand' => 'c'],
            ['id' => 7, 'title' => 'blue jeans shirt', 'color' => 'red', 'brand' => 'c'],
            ['id' => 8, 'title' => 'jeans shirt blue', 'color' => 'red', 'brand' => 'd'],
            // More phrase matches than the 4 x candidatesPerWord a words bucket scores, so the phrase
            // search stays capped after its bucket is filtered by the phrase.
            ['id' => 9, 'title' => 'blue jeans', 'color' => 'blue', 'brand' => 'e'],
            ['id' => 10, 'title' => 'blue jeans', 'color' => 'blue', 'brand' => 'e'],
            ['id' => 11, 'title' => 'blue jeans', 'color' => 'blue', 'brand' => 'e'],
        ]);
        // Enough other documents that the deleted one stays a tombstone (below PURGE_RATIO).
        $index->insert(array_map(fn(int $id): array => ['id' => $id, 'title' => 'socks'], range(100, 109)));
        $index->delete(7);

        $phrase = $index->search('"blue jeans"', new SearchOptions(asYouType: false, facets: ['color']));
        $this->assertFalse($phrase->exhaustive);
        $this->assertSame(7, $phrase->totalHits);
        $this->assertSame(['blue' => 3, 'green' => 2, 'red' => 2], $phrase->facetDistribution['color']);

        $withWord = $index->search('shirt "blue jeans"', new SearchOptions(asYouType: false, facets: ['color']));
        $this->assertSame(3, $withWord->totalHits);
        $this->assertSame(['green' => 1, 'red' => 2], $withWord->facetDistribution['color']);

        $distinct = $index->search('"blue jeans"', new SearchOptions(asYouType: false, distinct: 'brand'));
        $this->assertSame(4, $distinct->totalHits);
    }

    public function testAPageInsideTheFullBucketIsExactWithoutLowerBuckets(): void
    {
        $index = $this->commonWordsIndex();

        $page = $index->search('women cotton dress', new SearchOptions(asYouType: false, limit: 2));
        $this->assertEqualsCanonicalizing([1, 2], $page->getIds());
    }

    public function testASortedPageComesFromEveryFullMatch(): void
    {
        // Each word's candidatesPerWord (2) best rows are docs 1 and 2: full matches that already fill the
        // page. The cheapest full match, doc 3, mentions each word once and is not among them.
        $index = new Index($this->dbPath, config: new Config(
            limits: new Limits(candidatesPerWord: 2),
        ), schema: new SchemaConfig(
            sortableAttributes: ['price'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'blue shirt blue shirt blue shirt', 'price' => 50],
            ['id' => 2, 'title' => 'blue shirt blue shirt blue shirt', 'price' => 60],
            ['id' => 3, 'title' => 'blue shirt', 'price' => 10],
        ]);

        $page = $index->search('blue shirt', new SearchOptions(asYouType: false, sort: ['price:asc'], limit: 2));
        $this->assertSame([3, 1], $page->getIds());

        $all = $index->search('blue shirt', new SearchOptions(
            asYouType: false,
            sort: ['price:asc'],
            limit: 2,
            matchingStrategy: MatchingStrategy::All,
        ));
        $this->assertSame([3, 1], $all->getIds());
        $this->assertSame(3, $all->totalHits);
        $this->assertTrue($all->exhaustive);
    }

    public function testExactBucketsSkipDeletedDocuments(): void
    {
        $index = $this->commonWordsIndex();
        $index->delete(1);

        $result = $index->search('women cotton dress', new SearchOptions(
            asYouType: false,
            matchingStrategy: MatchingStrategy::All,
        ));
        $this->assertSame([2], $result->getIds());
    }

    public function testShortFullMatchOutsideTheBestRowsRanksFirst(): void
    {
        $docs = [
            // Most hits of both words, so the best rows by hit count, but long.
            ['id' => 1, 'title' => 'red red red shoe shoe shoe alpha beta gamma delta epsilon zeta eta theta'],
            // One hit each in a short document: the best BM25 score.
            ['id' => 2, 'title' => 'red shoe'],
            ['id' => 3, 'title' => 'red shoe lamp desk chair table'],
        ];
        for ($id = 4; $id <= 6; $id++) {
            $docs[] = ['id' => $id, 'title' => 'red red alpha'];
            $docs[] = ['id' => $id + 3, 'title' => 'shoe shoe beta'];
        }
        new Index($this->dbPath)->insert($docs);
        $options = new SearchOptions(asYouType: false, limit: 1);

        // candidatesPerWord 1: each word's best row is doc 1, which alone would fill the page.
        $capped = new Index($this->dbPath, config: new Config(
            limits: new Limits(candidatesPerWord: 1),
        ))->search('red shoe', $options);
        $full   = new Index($this->dbPath, config: new Config(
            limits: new Limits(candidatesPerWord: 100),
        ))->search('red shoe', $options);

        $this->assertSame([2], $full->getIds());
        $this->assertSame([2], $capped->getIds());
    }

    public function testTruncatedRankingMatchesTheFullRankingForTheDocumentsItFinds(): void
    {
        $options = new SearchOptions(asYouType: false);
        $full    = $this->truncationIndex(100)->search('shirt casual', $options)->getIds();
        $hits    = $this->truncationIndex(1)->search(
            'shirt casual',
            new SearchOptions(asYouType: false, showRankingScoreDetails: true),
        )->hits;
        $whole   = $this->truncationIndex(3)->search('shirt casual', $options)->getIds();

        // "shirt" comes first, so every result contains it (MatchingStrategy::Last). With
        // candidatesPerWord 1 (6 documents > 4 × candidatesPerWord) only some are ranked (the rest of the result set
        // follows them unscored); the ranked ones must keep the order (so the scores) of the
        // untruncated search.
        /** @var list<int> $ranked */
        $ranked = [];
        /** @var list<int> $capped */
        $capped = [];
        foreach ($hits as $hit) {
            /** @var array{id: int, _rankingScoreDetails: array{bm25: array{score: float}}} $hit */
            $capped[] = $hit['id'];
            if ($hit['_rankingScoreDetails']['bm25']['score'] > 0) {
                $ranked[] = $hit['id'];
            }
        }
        $this->assertSame(self::sorted($full), self::sorted($capped));
        $this->assertSame(array_values(array_intersect($full, $ranked)), $ranked);
        $this->assertLessThan(count($full), count($ranked));
        // With candidatesPerWord 3, "shirt" is within 4 × candidatesPerWord and read whole: the full ranking.
        $this->assertSame($full, $whole);
    }

    public function testTruncatedPrefixGroupIsCompletedToo(): void
    {
        $index = new Index($this->dbPath, config: new Config(limits: new Limits(candidatesPerWord: 2)));
        $index->insert([
            ['id' => 1, 'title' => 'shiny shiny shiny'],
            ['id' => 2, 'title' => 'shiny shiny shiny'],
            ['id' => 3, 'title' => 'shin shin'],
            ['id' => 4, 'title' => 'casual shirts'],
            ['id' => 5, 'title' => 'casual casual'],
        ]);

        // The last word "shi" expands to shiny, shin, shirts (several term IDs, over candidatesPerWord).
        $result = $index->search('casual shi');

        $this->assertSame(4, $result->getIds()[0]);
    }

    public function testCompletedGroupAddsTermsPastTheCutForADocumentItHolds(): void
    {
        $docs = [
            // Doc 2 has "shoe" once: its row ranks below the fillers' and is cut at candidatesPerWord.
            ['id' => 1, 'title' => 'red shoes shoes shoes shoes shoes blue', 'color' => 'red'],
            ['id' => 2, 'title' => 'red shoes shoes shoes shoes shoes shoe', 'color' => 'red'],
        ];
        for ($id = 3; $id <= 7; $id++) {
            $docs[] = ['id' => $id, 'title' => 'shoe shoe shoe shoe', 'color' => 'red'];
        }
        $schema = new SchemaConfig(filterableAttributes: ['color']);
        new Index($this->dbPath, schema: $schema)->insert($docs);
        // A filter reads the full-match bucket exactly, so the capped result claims to be exhaustive.
        $options = new SearchOptions(filter: ['color' => 'red']);

        $capped = new Index($this->dbPath, config: new Config(
            limits: new Limits(candidatesPerWord: 3),
        ))->search('red sho', $options);
        $full   = new Index($this->dbPath, config: new Config(
            limits: new Limits(candidatesPerWord: 1000),
        ))->search('red sho', $options);

        // Doc 2 also contains "shoe", so it scores above doc 1 (same length) in both.
        $this->assertSame([2, 1], $full->getIds());
        $this->assertTrue($capped->exhaustive);
        $this->assertSame($full->getIds(), $capped->getIds());
    }

    /** 300 documents containing both words at varying distances, with a 'grade' of 1–4 (big ties). */
    private function proximityCorpus(): Index
    {
        mt_srand(7);
        $fill  = ['alpha', 'beta', 'gamma', 'delta', 'omega', 'sigma', 'kappa'];
        $docs  = [];
        for ($id = 1; $id <= 300; $id++) {
            $words = [];
            for ($i = 0, $n = mt_rand(4, 30); $i < $n; $i++) {
                $words[] = $fill[mt_rand(0, count($fill) - 1)];
            }
            for ($i = 0, $n = mt_rand(1, 3); $i < $n; $i++) {
                array_splice($words, mt_rand(0, count($words)), 0, ['blue']);
            }
            for ($i = 0, $n = mt_rand(1, 3); $i < $n; $i++) {
                array_splice($words, mt_rand(0, count($words)), 0, ['jeans']);
            }
            $docs[] = ['id' => $id, 'title' => implode(' ', $words), 'grade' => mt_rand(1, 4)];
        }
        $index = new Index($this->dbPath, schema: new SchemaConfig(sortableAttributes: ['grade']));
        $index->insert($docs);
        return $index;
    }

    public function testProximityEarlyStopGivesTheSamePagesAsRerankingEverything(): void
    {
        $index   = $this->proximityCorpus();
        $options = fn(int $offset, int $limit) => new SearchOptions(asYouType: false, offset: $offset, limit: $limit);

        $all = $index->search('blue jeans', $options(0, 1000))->getIds();
        $this->assertCount(300, $all);
        foreach ([[0, 1], [0, 10], [0, 20], [5, 20], [40, 10], [100, 50], [290, 20]] as [$offset, $limit]) {
            $this->assertSame(
                array_slice($all, $offset, $limit),
                $index->search('blue jeans', $options($offset, $limit))->getIds(),
                "offset {$offset}, limit {$limit}",
            );
        }
    }

    public function testSortedPagesRerankTiesLikeRerankingEverything(): void
    {
        // A page computed with the tie-only rerank must equal the same slice of a page that
        // covers every document (every tie group reranked).
        $index   = $this->proximityCorpus();
        $options = fn(int $offset, int $limit) => new SearchOptions(
            asYouType: false,
            sort: ['grade:desc'],
            offset: $offset,
            limit: $limit,
        );

        $all = $index->search('blue jeans', $options(0, 1000))->getIds();
        $this->assertCount(300, $all);
        foreach ([[0, 1], [0, 20], [7, 20], [60, 30], [150, 75], [295, 10]] as [$offset, $limit]) {
            $this->assertSame(
                array_slice($all, $offset, $limit),
                $index->search('blue jeans', $options($offset, $limit))->getIds(),
                "offset {$offset}, limit {$limit}",
            );
        }
    }

    // --- facet value order and facetSearch() matching ---

    private function facetValuesIndex(): Index
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(filterableAttributes: ['brand', 'size']));
        $index->insert([
            ['id' => 1, 'title' => 'dress', 'brand' => 'Rosa Clará', 'size' => 10],
            ['id' => 2, 'title' => 'dress', 'brand' => 'rosa-clara', 'size' => 9],
            ['id' => 3, 'title' => 'dress', 'brand' => 'Pronovias', 'size' => 9],
            ['id' => 4, 'title' => 'dress', 'brand' => 'Pronovias', 'size' => 12],
            ['id' => 5, 'title' => 'dress', 'brand' => 'Élan', 'size' => 36],
            ['id' => 6, 'title' => 'dress', 'brand' => 'atelier_aimée', 'size' => 36],
            ['id' => 7, 'title' => 'dress', 'brand' => 'Pronovias', 'size' => 36],
        ]);
        return $index;
    }

    /** @return list<string> */
    private function facetValues(Index $index, string $facetQuery, FacetOrder $order = FacetOrder::Count): array
    {
        $hits = $index->facetSearch(new FacetSearchQuery(
            facetName: 'brand',
            facetQuery: $facetQuery,
            sortFacetValuesBy: $order,
        ))->facetHits;
        return array_column($hits, 'value');
    }

    public function testFacetSearchMatchesTheStartOfAnyWordIgnoringCaseAndAccents(): void
    {
        $index = $this->facetValuesIndex();

        $this->assertEqualsCanonicalizing(['Rosa Clará', 'rosa-clara'], $this->facetValues($index, 'CLARA'));
        $this->assertEqualsCanonicalizing(['Rosa Clará', 'rosa-clara'], $this->facetValues($index, 'rosa cl'));
        $this->assertSame(['Élan'], $this->facetValues($index, 'ela'));
        $this->assertSame(['atelier_aimée'], $this->facetValues($index, 'Aimee'));
        // Only word starts: "ova" is inside "Pronovias".
        $this->assertSame([], $this->facetValues($index, 'ova'));
    }

    public function testWordsWithCombiningMarksAreIndexedWhole(): void
    {
        // Without typos: the two Hindi words below are one vowel sign apart.
        $index = new Index($this->dbPath, config: new Config(typoTolerance: new TypoTolerance(enabled: false)));
        $index->insert([
            ['id' => 1, 'title' => 'हिन्दी भाषा'],
            ['id' => 2, 'title' => 'हिन्द महासागर'],
            ['id' => 3, 'title' => 'ที่นี่ น้ำ'],
        ]);
        $exact = new SearchOptions(asYouType: false);
        // Cut at its marks, either word was the consonants ह न द and matched both documents.
        $this->assertSame([1], $index->search('हिन्दी', $exact)->getIds());
        $this->assertSame([2], $index->search('हिन्द', $exact)->getIds());
        $asYouType = $index->search('हिन्द')->getIds();
        sort($asYouType);
        $this->assertSame([1, 2], $asYouType);
        $this->assertSame([3], $index->search('น้ำ', $exact)->getIds());
        $this->assertSame([], $index->search('ह', $exact)->getIds());
        $this->assertSame(
            '<mark>हिन्दी</mark> भाषा',
            $index->highlighter(asYouType: false)->highlight('हिन्दी', 'हिन्दी भाषा'),
        );
        $this->assertSame(
            'हिन्दी <mark>भाषा</mark>',
            $index->highlighter(asYouType: false)->highlight('भाषा', 'हिन्दी भाषा'),
        );
    }

    public function testCandidateRowsWithEqualHitCountsKeepTheirOrder(): void
    {
        // Every row has hit count 1, so only the tie order decides which rows a limit keeps:
        // one term's rows by document ID, and of two terms the earlier one's rows first.
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 7, 'title' => 'shirt'],
            ['id' => 3, 'title' => 'shirts'],
            ['id' => 5, 'title' => 'shirt'],
            ['id' => 1, 'title' => 'shirts'],
            ['id' => 2, 'title' => 'shirt'],
            ['id' => 9, 'title' => 'shirts'],
        ]);
        $pdo   = new \PDO('sqlite:' . $this->dbPath);
        $terms = $pdo->query("SELECT term, id FROM wordlist WHERE term IN ('shirt', 'shirts')");
        $this->assertNotFalse($terms);
        /** @var array<string, int> $ids */
        $ids   = $terms->fetchAll(\PDO::FETCH_KEY_PAIR);
        $word  = fn(string $term): array => [
            'id' => (int) $ids[$term], 'term' => $term, 'num_hits' => 3, 'num_docs' => 3,
        ];
        $fetch = new \ReflectionMethod(Index::class, 'fetchDocsByTermIds');
        $docs  = function (array $words, int $limit) use ($fetch, $index): array {
            /** @var list<array{0: int, 1: int, 2: float}> $rows */
            $rows = $fetch->invoke($index, $words, $limit, false, 1.0, 1.0, 1.0);
            return array_map(fn(array $row): int => (int) $row[1], $rows);
        };

        $this->assertSame([2, 5], $docs([$word('shirt')], 2));
        $this->assertSame([1, 3, 9, 2], $docs([$word('shirts'), $word('shirt')], 4));
        $this->assertSame([2, 5, 7, 1], $docs([$word('shirt'), $word('shirts')], 4));

        // searchBoolean()'s candidates: by hit count, then term, then document.
        $boolean = new \ReflectionMethod(Index::class, 'fetchBooleanDocIds');
        $this->assertLessThan($ids['shirts'], $ids['shirt']);
        $this->assertSame([2, 5], $boolean->invoke($index, [$ids['shirt']], 2));
        $this->assertSame([2, 5, 7, 1], $boolean->invoke($index, [$ids['shirts'], $ids['shirt']], 4));
        $this->assertSame([2, 5, 7, 1], $boolean->invoke($index, [$ids['shirt'], $ids['shirts']], 4));
    }

    public function testAPrefixWithMoreTermsThanACompoundSelectHoldsIsSearched(): void
    {
        // 520 words start with "ka": more than one compound SELECT may merge.
        $index = new Index($this->dbPath, config: new Config(fuzzyMaxExpansions: 1_000));
        $docs  = [];
        for ($i = 1; $i <= 1_560; $i++) {
            $docs[] = ['id' => $i, 'title' => str_repeat('ka' . ($i % 520) . 'x ', $i % 3 + 1)];
        }
        $index->insert($docs);

        $result = $index->search('ka', new SearchOptions(limit: 5));
        $this->assertSame(1_000, $result->totalHits);
        $this->assertCount(5, $result->hits);

        // Both shapes give the rows in one order: hit count, the term's place in the list, document.
        $pdo  = new \PDO('sqlite:' . $this->dbPath);
        $stmt = $pdo->query("SELECT term, id FROM wordlist WHERE term LIKE 'ka%'");
        $this->assertNotFalse($stmt);
        /** @var array<string, int> $ids */
        $ids   = $stmt->fetchAll(\PDO::FETCH_KEY_PAIR);
        $words = [];
        foreach ($ids as $term => $id) {
            $words[] = ['id' => $id, 'term' => (string) $term];
        }
        mt_srand(7);
        shuffle($words);
        $fetch    = new \ReflectionMethod(Index::class, 'fetchDocsByTermIds');
        $expected = function (array $words, int $limit) use ($pdo): array {
            /** @var list<array{id: int, term: string}> $words */
            $rows = [];
            foreach ($words as $place => $word) {
                $stmt = $pdo->prepare('SELECT doc_id, hit_count FROM doclist WHERE term_id = ?');
                $stmt->execute([$word['id']]);
                /** @var list<array{0: int, 1: int}> $found */
                $found = $stmt->fetchAll(\PDO::FETCH_NUM);
                foreach ($found as [$doc, $hits]) {
                    $rows[] = [$hits, $place, $doc, $word['id']];
                }
            }
            usort($rows, fn(array $a, array $b): int => [$b[0], $a[1], $a[2]] <=> [$a[0], $b[1], $b[2]]);
            return array_map(fn(array $row): array => [$row[3], $row[2]], array_slice($rows, 0, $limit));
        };
        foreach ([array_slice($words, 0, 500), $words] as $list) {
            /** @var list<array{0: int, 1: int, 2: float}> $rows */
            $rows = $fetch->invoke($index, $list, 1_200, false, 1.0, 1.0, 1.0);
            $this->assertSame(
                $expected($list, 1_200),
                array_map(fn(array $row): array => [(int) $row[0], (int) $row[1]], $rows),
            );
        }
    }

    public function testSqliteLibraryBelowTheMinimumIsRefused(): void
    {
        $check = new \ReflectionMethod(Index::class, 'checkSqliteVersion');
        foreach ([Index::MIN_SQLITE_VERSION, '3.46.1', '3.100.0', '4.0.0'] as $version) {
            $check->invoke(null, $version);
        }
        foreach (['3.45.3', '3.9.2', '2.8.17'] as $version) {
            try {
                $check->invoke(null, $version);
                $this->fail("SQLite {$version} was accepted");
            } catch (FuzorException $e) {
                $this->assertStringContainsString(Index::MIN_SQLITE_VERSION . ' or newer', $e->getMessage());
                $this->assertStringContainsString("uses {$version}.", $e->getMessage());
            }
        }
    }

    public function testThePlatformIsCheckedWhenAnIndexIsConstructed(): void
    {
        $checked = new \ReflectionProperty(Index::class, 'platformChecked');
        $checked->setValue(null, false);
        new Index($this->dbPath)->close();
        $this->assertTrue($checked->getValue());
    }

    public function testFacetMatchKeyAsciiFastPathAgreesWithTheGeneralPath(): void
    {
        $key = new \ReflectionMethod(Index::class, 'facetMatchKey');
        foreach (['Rosa-Clara', ' A  B_c/D ', "tab\tsep", 'UPPER', '', 'x--y__z//w', 'Ünïcode ÉLAN'] as $text) {
            $general = trim(preg_replace('~[\s\-_/]+~u', ' ', Tokenizer::sortKey($text)) ?? '');
            $this->assertSame($general, $key->invoke(null, $text), $text);
        }
    }

    public function testFacetSearchTreatsLikeWildcardsLiterally(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(filterableAttributes: ['tag']));
        $index->insert([
            ['id' => 1, 'title' => 'x', 'tag' => '50% off'],
            ['id' => 2, 'title' => 'x', 'tag' => '500 club'],
            ['id' => 3, 'title' => 'x', 'tag' => 'a%b'],
            ['id' => 4, 'title' => 'x', 'tag' => 'axb'],
        ]);
        $values = fn(string $q) => array_column(
            $index->facetSearch(new FacetSearchQuery(facetName: 'tag', facetQuery: $q))->facetHits,
            'value',
        );

        $this->assertSame(['50% off'], $values('50%'));
        $this->assertSame(['a%b'], $values('a%'));
        $this->assertSame([], $values('a_b'));
    }

    public function testFacetSearchOrder(): void
    {
        $index = $this->facetValuesIndex();

        $this->assertSame(
            ['Pronovias', 'Rosa Clará', 'atelier_aimée', 'rosa-clara', 'Élan'],
            $this->facetValues($index, ''),
        );
        $this->assertSame(
            ['atelier_aimée', 'Pronovias', 'Rosa Clará', 'rosa-clara', 'Élan'],
            $this->facetValues($index, '', FacetOrder::Alpha),
        );
        $this->assertSame(['Rosa Clará', 'rosa-clara'], $this->facetValues($index, 'ros', FacetOrder::Alpha));
    }

    /** @param array<string, FacetOrder> $sortBy */
    private function facetOrderOptions(array $sortBy): SearchOptions
    {
        return new SearchOptions(facets: ['brand', 'size'], sortFacetValuesBy: $sortBy);
    }

    public function testFacetDistributionOrder(): void
    {
        $index = $this->facetValuesIndex();

        // Alphabetical unless asked otherwise, as in Meilisearch.
        $this->assertSame(
            $index->search('dress', $this->facetOrderOptions(['*' => FacetOrder::Alpha]))->facetDistribution,
            $index->search('dress', $this->facetOrderOptions([]))->facetDistribution,
        );

        $count = $index->search('dress', $this->facetOrderOptions(['*' => FacetOrder::Count]))->facetDistribution;
        $this->assertSame([36 => 3, 9 => 2, 10 => 1, 12 => 1], $count['size']);
        $this->assertSame('Pronovias', array_key_first($count['brand']));

        $alpha = $index->search(
            'dress',
            $this->facetOrderOptions(['*' => FacetOrder::Count, 'size' => FacetOrder::Alpha]),
        )->facetDistribution;
        $this->assertSame([9 => 2, 10 => 1, 12 => 1, 36 => 3], $alpha['size']);
        $this->assertSame('Pronovias', array_key_first($alpha['brand']));

        $all = $index->search('', $this->facetOrderOptions(['*' => FacetOrder::Alpha, 'size' => FacetOrder::Count]))
            ->facetDistribution;
        $this->assertSame(
            ['atelier_aimée', 'Pronovias', 'Rosa Clará', 'rosa-clara', 'Élan'],
            array_keys($all['brand']),
        );
        $this->assertSame(36, array_key_first($all['size']));
    }

    public function testAlphaOrderIsAppliedBeforeTheValueCap(): void
    {
        $index = new Index($this->dbPath, config: new Config(maxValuesPerFacet: 2), schema: new SchemaConfig(
            filterableAttributes: ['brand'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'x', 'brand' => 'Zeta'],
            ['id' => 2, 'title' => 'x', 'brand' => 'Zeta'],
            ['id' => 3, 'title' => 'x', 'brand' => 'Beta'],
            ['id' => 4, 'title' => 'x', 'brand' => 'alpha'],
        ]);

        $result = $index->search('x', new SearchOptions(
            facets: ['brand'],
            sortFacetValuesBy: ['brand' => FacetOrder::Alpha],
        ));

        $this->assertSame(['alpha' => 1, 'Beta' => 1], $result->facetDistribution['brand']);
    }

    public function testTheFirstNumbersOfAKeySkipTheValuesAnExclusionEmptied(): void
    {
        $index = new Index($this->dbPath, config: new Config(maxValuesPerFacet: 1), schema: new SchemaConfig(
            filterableAttributes: ['price', 'tags'],
        ));
        $docs = [];
        for ($n = 1; $n <= 45; $n++) {
            $docs[] = ['id' => $n, 'title' => 'item', 'price' => $n, 'tags' => $n <= 21 ? 'gone' : 'kept'];
        }
        $index->insert($docs);

        // The 21 smallest prices belong to excluded documents only: more than the values read
        // in number order for the first value, so the whole key is read.
        $result = $index->search('', new SearchOptions(
            filter: ['tags' => new FacetExclude('gone')],
            facets: ['price'],
        ));
        $this->assertSame(['22' => 1], $result->facetDistribution['price']);
        $this->assertEqualsWithDelta(['min' => 22.0, 'max' => 45.0], $result->facetStats['price'], 0.0);
    }

    // --- facet_counts ---

    /**
     * facet_counts and a fresh GROUP BY over facet_values, both as key_id|value => [count, num_count, num],
     * and each key's stored row count against its rows.
     */
    private function assertFacetCountsMatchFacetValues(string $when): void
    {
        $pdo   = new \PDO('sqlite:' . $this->dbPath);
        $table = static function (\PDO $pdo, string $sql): array {
            $stmt = $pdo->query($sql);
            \assert($stmt !== false);
            $out = [];
            /** @var list<array{0: int, 1: string, 2: int, 3: int, 4: float|null}> $rows */
            $rows = $stmt->fetchAll(\PDO::FETCH_NUM);
            foreach ($rows as [$key, $value, $count, $numCount, $num]) {
                $out["{$key}|{$value}"] = [(int) $count, (int) $numCount, $num === null ? null : (float) $num];
            }
            ksort($out);
            return $out;
        };
        $this->assertSame(
            $table($pdo, 'SELECT key_id, value, COUNT(*), COUNT(num_value), MIN(num_value)
                            FROM facet_values GROUP BY key_id, value'),
            $table($pdo, 'SELECT key_id, value, count, num_count, num_value FROM facet_counts'),
            $when,
        );
        // facet_keys.row_count is the key's number of facet_values rows.
        $rows = static function (\PDO $pdo, string $sql): array {
            $stmt = $pdo->query($sql);
            \assert($stmt !== false);
            return array_map(
                static fn(mixed $n): int => is_numeric($n) ? (int) $n : -1,
                $stmt->fetchAll(\PDO::FETCH_KEY_PAIR),
            );
        };
        $this->assertSame(
            $rows($pdo, 'SELECT k.id, COUNT(fv.doc_id) FROM facet_keys k
                           LEFT JOIN facet_values fv ON fv.key_id = k.id GROUP BY k.id ORDER BY k.id'),
            $rows($pdo, 'SELECT id, row_count FROM facet_keys ORDER BY id'),
            "row_count {$when}",
        );
    }

    /**
     * doc_facets must hold, per document, exactly the facet_value_ids of its facet_values rows
     * of filterable keys (a number and a string with the same text are different IDs).
     *
     * @param list<string> $filterable
     */
    private function assertDocFacetsMatchFacetValues(string $when, array $filterable): void
    {
        $pdo  = new \PDO('sqlite:' . $this->dbPath);
        $stmt = $pdo->prepare(
            'SELECT fv.doc_id, fv.key_id, fv.value, fv.num_value IS NOT NULL
               FROM facet_values fv JOIN facet_keys k ON k.id = fv.key_id
              WHERE k.name IN (SELECT value FROM json_each(?))'
        );
        $stmt->execute([json_encode($filterable)]);
        /** @var list<array{0: int, 1: int, 2: string, 3: int}> $rows */
        $rows     = $stmt->fetchAll(\PDO::FETCH_NUM);
        $expected = array_map(static fn(array $r): string => implode('|', $r), $rows);

        $stmt = $pdo->query('SELECT vid, key_id, value, is_num FROM facet_value_ids');
        \assert($stmt !== false);
        /** @var list<array{0: int, 1: int, 2: string, 3: int}> $idRows */
        $idRows = $stmt->fetchAll(\PDO::FETCH_NUM);
        $ids    = [];
        foreach ($idRows as [$vid, $keyId, $value, $isNum]) {
            $this->assertSame($keyId, $vid >> 32, "{$when}: an ID carries its key");
            $ids[$vid] = "{$keyId}|{$value}|{$isNum}";
        }
        $stmt = $pdo->query('SELECT doc_id, vids, typeof(vids) FROM doc_facets');
        \assert($stmt !== false);
        /** @var list<array{0: int, 1: string, 2: string}> $docRows */
        $docRows = $stmt->fetchAll(\PDO::FETCH_NUM);
        $actual  = [];
        foreach ($docRows as [$docId, $vids, $type]) {
            $this->assertSame('blob', $type, $when);
            /** @var array<int, int> $unpacked */
            $unpacked = unpack('P*', $vids);
            foreach ($unpacked as $vid) {
                $actual[] = "{$docId}|{$ids[$vid]}";
            }
        }
        sort($expected);
        sort($actual);
        $this->assertSame($expected, $actual, $when);
    }

    public function testTiedFacetCountsAreOrderedByValueOnEveryCountingPath(): void
    {
        // 2,100 docs: brands C, A, B inserted in that order, 700 each; filters matching all or
        // a few of them count the documents' doc_facets rows, no filter reads facet_counts.
        $index = new Index($this->dbPath, schema: new SchemaConfig(filterableAttributes: ['brand', 'all', 'few']));
        $docs  = [];
        for ($id = 1; $id <= 2100; $id++) {
            $docs[] = [
                'id'    => $id,
                'title' => 'x',
                'brand' => ['C', 'A', 'B'][intdiv($id - 1, 700)],
                'all'   => 'yes',
                'few'   => $id % 700 < 3 ? 'yes' : 'no',
            ];
        }
        $index->insert($docs);
        foreach ([[], ['all' => 'yes'], ['few' => 'yes']] as $filter) {
            $result = $index->search('', new SearchOptions(filter: $filter, facets: ['brand']));
            $this->assertSame(
                ['A', 'B', 'C'],
                array_keys($result->facetDistribution['brand']),
                implode(',', array_keys($filter)),
            );
        }
    }

    public function testFacetCountsStayExactThroughEveryWritePath(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['tags', 'size'],
            sortableAttributes: ['price'],
        ));
        $check = function (string $when): void {
            $this->assertFacetCountsMatchFacetValues($when);
            $this->assertDocFacetsMatchFacetValues($when, ['tags', 'size']);
        };
        $index->insert([['id' => 1, 'title' => 'a', 'tags' => ['x', 'y', 'x'], 'size' => 10, 'price' => 5]]);
        $check('single insert');
        $index->insert([
            ['id' => 2, 'title' => 'b', 'tags' => ['y', 'z'], 'size' => '10', 'price' => 5.5],
            ['id' => 3, 'title' => 'c', 'tags' => 'z', 'size' => [10, 12], 'price' => 7],
            ['id' => 4, 'title' => 'd', 'tags' => ['x'], 'size' => 9],
            ['id' => 6, 'title' => 'f', 'price' => 1],
        ]);
        $check('bulk insert');
        $index->update([['id' => 1, 'title' => 'a', 'tags' => 'q', 'size' => 12]]);
        $check('single update');
        $index->update([['id' => 1, 'title' => 'a', 'tags' => 'w', 'size' => 11]]);
        $check('single update, searchable input unchanged');
        $index->upsert([
            ['id' => 2, 'title' => 'b', 'tags' => ['x', 'q']],
            ['id' => 5, 'title' => 'e', 'tags' => 'z', 'price' => 5],
        ]);
        $check('bulk upsert');
        $index->delete(3);
        $check('single delete');
        $index->delete(1, 4);
        $check('bulk delete');
        $index->insert([['id' => 3, 'title' => 'c', 'tags' => 'z', 'size' => 9]]);
        $check('insert of a deleted id');
        $this->assertSame(1, $index->deleteByFilter(['size' => '9']));
        $check('delete by filter');
        $index->close();
        Index::rebuild($this->dbPath);
        $check('rebuild');
        $index = new Index($this->dbPath);
        $index->clear();
        $check('clear');
        $index->insert([['id' => 7, 'title' => 'g', 'tags' => 'x', 'size' => 10]]);
        $check('insert after clear');
    }

    public function testFilteredFacetCountsAfterARolledBackInsert(): void
    {
        // The first chunk resolves an ID for 'red', then the duplicate in the second chunk rolls
        // the insert back: the ID must not stay cached for 'red' once another value has it.
        $index = new Index(
            $this->dbPath,
            config: new Config(insertChunkSize: 1),
            schema: new SchemaConfig(filterableAttributes: ['color', 'all']),
        );
        try {
            $index->insert([['id' => 1, 'color' => 'red', 'all' => 'y'], ['id' => 1, 'color' => 'red', 'all' => 'y']]);
            $this->fail('duplicate id accepted');
        } catch (QueryException) {
        }
        $index->insert([['id' => 2, 'color' => 'blue', 'all' => 'y']]);
        $index->insert([['id' => 3, 'color' => 'red', 'all' => 'y']]);

        $result = $index->search('', new SearchOptions(filter: ['all' => 'y'], facets: ['color']));
        $this->assertSame(['blue' => 1, 'red' => 1], $result->facetDistribution['color']);
        $this->assertDocFacetsMatchFacetValues('after rollback', ['color', 'all']);
    }

    // --- matching strategies ---

    /**
     * big: 1,2,3,4 · fat: 1,2,5 · cat: 1,3,5,6 — fat is the rarest word.
     */
    private function strategyIndex(): Index
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['color'],
            sortableAttributes: ['price'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'big fat cat', 'color' => 'red', 'price' => 50],
            ['id' => 2, 'title' => 'big fat', 'color' => 'red', 'price' => 40],
            ['id' => 3, 'title' => 'big cat', 'color' => 'blue', 'price' => 30],
            ['id' => 4, 'title' => 'big', 'color' => 'blue', 'price' => 20],
            ['id' => 5, 'title' => 'fat cat', 'color' => 'blue', 'price' => 10],
            ['id' => 6, 'title' => 'cat', 'color' => 'red', 'price' => 5],
        ]);
        return $index;
    }

    /** @param list<string> $sort */
    private function strategySearch(
        Index $index,
        string $query,
        MatchingStrategy $strategy,
        array $sort = [],
    ): SearchResult {
        return $index->search($query, new SearchOptions(
            asYouType: false,
            matchingStrategy: $strategy,
            sort: $sort,
            facets: ['color'],
        ));
    }

    public function testLastStrategyDropsWordsFromTheEnd(): void
    {
        $result = $this->strategySearch($this->strategyIndex(), 'big fat cat', MatchingStrategy::Last);

        // Bucket 3: doc 1; bucket 2 (big fat): doc 2; bucket 1 (big): docs 3 and 4 — doc 3 also has
        // "cat", but not "fat", so it is not in a higher bucket. Docs without "big" are not returned.
        $this->assertSame([1, 2], array_slice($result->getIds(), 0, 2));
        $this->assertEqualsCanonicalizing([3, 4], array_slice($result->getIds(), 2));
        $this->assertSame(4, $result->totalHits);
        $counts = $result->facetDistribution['color'];
        ksort($counts);
        $this->assertSame(['blue' => 2, 'red' => 2], $counts);
    }

    public function testLastIsTheDefaultStrategy(): void
    {
        $index = $this->strategyIndex();

        $this->assertSame(
            $this->strategySearch($index, 'big fat cat', MatchingStrategy::Last)->getIds(),
            $index->search('big fat cat', new SearchOptions(asYouType: false, facets: ['color']))->getIds(),
        );
    }

    public function testAllStrategyRequiresEveryWord(): void
    {
        $result = $this->strategySearch($this->strategyIndex(), 'big fat cat', MatchingStrategy::All);

        $this->assertSame([1], $result->getIds());
        $this->assertSame(1, $result->totalHits);
        $this->assertSame(['red' => 1], $result->facetDistribution['color']);
    }

    public function testFrequencyStrategyDropsTheMostFrequentWordsFirst(): void
    {
        $result = $this->strategySearch($this->strategyIndex(), 'big fat cat', MatchingStrategy::Frequency);

        // Order: fat (3 docs), then big and cat (4 each, query order). Doc 1 keeps all, doc 2
        // keeps fat + big, doc 5 keeps fat only; docs without "fat" are not returned.
        $this->assertSame([1, 2, 5], $result->getIds());
    }

    public function testUnknownWordStillCountsAsAWord(): void
    {
        $index = $this->strategyIndex();

        $this->assertEqualsCanonicalizing(
            [1, 2, 3, 4],
            $this->strategySearch($index, 'big zzz cat', MatchingStrategy::Last)->getIds(),
        );
        $this->assertSame([], $this->strategySearch($index, 'big zzz cat', MatchingStrategy::All)->getIds());
    }

    public function testSortAppliesAfterTheWordsBucket(): void
    {
        $index  = $this->strategyIndex();
        $result = $this->strategySearch($index, 'big fat cat', MatchingStrategy::Last, ['price:asc']);

        // The full match (price 50) still comes first; sort orders within each bucket.
        $this->assertSame([1, 2, 4, 3], $result->getIds());
    }

    private function typoIndex(): Index
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(sortableAttributes: ['price']));
        $index->insert([
            ['id' => 1, 'title' => 'bluetoth speaker', 'price' => 30],
            ['id' => 2, 'title' => 'bluetooth bluetooth headphones', 'price' => 10],
            ['id' => 3, 'title' => 'bluetooth speaker with a long cable and a case', 'price' => 20],
        ]);
        return $index;
    }

    public function testATypoThatIsIndexedStillFindsTheWord(): void
    {
        // "bluetoth" exists in doc 1, yet it also matches "bluetooth" (one typo), ranked after.
        $result = $this->typoIndex()->search('bluetoth', new SearchOptions(asYouType: false));

        $this->assertSame(1, $result->getIds()[0]);
        $this->assertEqualsCanonicalizing([2, 3], array_slice($result->getIds(), 1));
        $this->assertTrue($result->exhaustive);
    }

    public function testFewerTyposRankFirstWithinABucket(): void
    {
        $index = $this->typoIndex();

        // Doc 2 scores higher for "bluetooth" (two hits) but every match is exact here, and
        // the exact word ranks above its typo in doc 1.
        $exact = $index->search('bluetooth', new SearchOptions(asYouType: false));
        $this->assertSame(1, $exact->getIds()[2]);

        // Both words: doc 3 matches them without typos, doc 1 with one; doc 2 lacks "speaker".
        $both = $index->search('bluetooth speaker', new SearchOptions(asYouType: false));
        $this->assertSame([3, 1, 2], $both->getIds());
    }

    public function testTyposRankBeforeSortFields(): void
    {
        // As in Meilisearch, the typo rule comes before sort: doc 1 (exact, most expensive) first.
        $result = $this->typoIndex()->search('bluetoth', new SearchOptions(asYouType: false, sort: ['price:asc']));

        $this->assertSame([1, 2, 3], $result->getIds());
    }

    public function testProximityRerankKeepsTypoTiers(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'wireless one two three four five six seven eight mouse'],
            ['id' => 2, 'title' => 'wirless mouse'],
        ]);

        // Doc 2 has the words next to each other, but with a typo: doc 1 still ranks first.
        $result = $index->search('wireless mouse', new SearchOptions(asYouType: false, limit: 1));
        $this->assertSame([1], $result->getIds());
    }

    public function testAllStrategyRanksTheExactSkuFirst(): void
    {
        $docs = [
            ['id' => 1, 'title' => 'FZ-04217 evening dress'],
            ['id' => 2, 'title' => 'FZ-04218 evening dress'],
            ['id' => 3, 'title' => 'gift card 04217'],
        ];
        $options = new SearchOptions(asYouType: false, matchingStrategy: MatchingStrategy::All);
        $index   = new Index($this->dbPath);
        $index->insert($docs);

        // "04218" is one typo from "04217": it matches too, ranked after the exact SKU.
        $this->assertSame([1, 2], $index->search('FZ-04217', $options)->getIds());

        $exact = new Index($this->dbPath, force: true, config: new Config(
            typoTolerance: new TypoTolerance(disableOnNumbers: true),
        ));
        $exact->insert($docs);
        $this->assertSame([1], $exact->search('FZ-04217', $options)->getIds());
    }

    public function testAllStrategyIsExactWhenTheRarestWordIsComplete(): void
    {
        // "shirt" exceeds candidatesPerWord; "linen" does not, and every result must contain it.
        $index = new Index($this->dbPath, config: new Config(limits: new Limits(candidatesPerWord: 3)));
        $docs  = [];
        // 13 "shirt" documents: above 4 × candidatesPerWord, so it is not read whole.
        for ($id = 1; $id <= 12; $id++) {
            $docs[] = ['id' => $id, 'title' => 'shirt shirt'];
        }
        $docs[] = ['id' => 13, 'title' => 'linen shirt'];
        $docs[] = ['id' => 14, 'title' => 'linen trousers'];
        $index->insert($docs);

        $all  = $index->search('linen shirt', new SearchOptions(
            asYouType: false,
            matchingStrategy: MatchingStrategy::All,
        ));
        $last = $index->search('shirt linen', new SearchOptions(asYouType: false));

        $this->assertSame([13], $all->getIds());
        $this->assertTrue($all->exhaustive);
        $this->assertFalse($last->exhaustive);
        $this->assertSame(13, $last->getIds()[0]);
    }

    public function testExactBucketHoldsDocumentsMatchingThroughATypo(): void
    {
        $index = new Index($this->dbPath, config: new Config(limits: new Limits(candidatesPerWord: 2)));
        $index->insert([
            ['id' => 1, 'title' => 'classic shirt'],
            ['id' => 2, 'title' => 'classic shirt'],
            ['id' => 3, 'title' => 'classic shirt'],
            ['id' => 4, 'title' => 'classic shirt'],
            ['id' => 5, 'title' => 'clasic shirt'],
        ]);

        // Both words are over candidatesPerWord, so the full matches are read as an exact bucket.
        $result = $index->search('classic shirt', new SearchOptions(
            asYouType: false,
            matchingStrategy: MatchingStrategy::All,
        ));

        $this->assertTrue($result->exhaustive);
        $this->assertSame(5, $result->totalHits);
        $this->assertSame(5, $result->getIds()[4]);   // the typo match ranks last
    }

    // --- negated words and phrases in search() ---

    private function negationIndex(): Index
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            stemmer: EnglishStemmer::class,
            filterableAttributes: ['color'],
            sortableAttributes: ['price'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'casual shirt', 'color' => 'blue', 'price' => 30],
            ['id' => 2, 'title' => 'formal shirt', 'color' => 'white', 'price' => 50],
            ['id' => 3, 'title' => 'slim fit shirt', 'color' => 'blue', 'price' => 40],
            ['id' => 4, 'title' => 'fit red slim shirt', 'color' => 'red', 'price' => 20],
            ['id' => 5, 'title' => 'formal trousers', 'color' => 'black', 'price' => 60],
            ['id' => 6, 'title' => 'wordy t-shirt', 'color' => 'blue', 'price' => 10],
        ]);
        return $index;
    }

    /** @return list<int> */
    private function idsOf(Index $index, string $query, ?SearchOptions $options = null): array
    {
        $ids = $index->search($query, $options ?? new SearchOptions(asYouType: false))->getIds();
        sort($ids);
        return $ids;
    }

    public function testNegatedWordRemovesDocumentsContainingIt(): void
    {
        $index = $this->negationIndex();

        $this->assertSame([1, 3, 4, 6], $this->idsOf($index, 'shirt -formal'));
        // Stemmed like any query word: '-formals' removes 'formal'.
        $this->assertSame([1, 3, 4, 6], $this->idsOf($index, 'shirt -formals'));
        $this->assertSame([1, 6], $this->idsOf($index, 'shirt -formal -slim'));
    }

    public function testNegatedPhraseRemovesOnlyTheContiguousSequence(): void
    {
        $index = $this->negationIndex();

        // Doc 3 has "slim fit"; doc 4 has both words, but not in that order next to each other.
        $this->assertSame([1, 2, 4, 6], $this->idsOf($index, 'shirt -"slim fit"'));
        $this->assertSame([1, 2, 3, 6], $this->idsOf($index, 'shirt -"red slim shirt"'));
    }

    public function testQueryOfOnlyNegationsReturnsEveryOtherDocument(): void
    {
        $index = $this->negationIndex();

        $result = $index->search('-shirt', new SearchOptions(asYouType: false));
        $this->assertSame([5], $result->getIds());
        $this->assertSame(1, $result->totalHits);
        $this->assertSame([1, 3, 6], $this->idsOf($index, '-formal -red', new SearchOptions(
            filter: ['color' => 'blue'],
        )));
        $sorted = $index->search('-"slim fit"', new SearchOptions(sort: ['price:asc'], facets: ['color']));
        $this->assertSame([6, 4, 1, 2, 5], $sorted->getIds());
        $this->assertSame(5, $sorted->totalHits);
        $this->assertSame(['black' => 1, 'blue' => 2, 'red' => 1, 'white' => 1], $sorted->facetDistribution['color']);
    }

    public function testNegationsApplyToFacetCountsOfASearch(): void
    {
        $result = $this->negationIndex()->search('shirt -slim', new SearchOptions(
            asYouType: false,
            filter: ['color' => 'blue'],
            facets: ['color'],
        ));

        $ids = $result->getIds();
        sort($ids);
        $this->assertSame([1, 6], $ids);
        $this->assertSame(['blue' => 2, 'white' => 1], $result->facetDistribution['color']);
    }

    public function testHyphenInsideAWordIsNotANegation(): void
    {
        $index = $this->negationIndex();

        $this->assertSame($this->idsOf($index, 'wordy t shirt'), $this->idsOf($index, 'wordy t-shirt'));
        // A lone dash is ignored; a doubled one negates the word after it.
        $this->assertSame([1, 2, 3, 4, 6], $this->idsOf($index, 'shirt -'));
        $this->assertSame([1, 3, 4, 6], $this->idsOf($index, 'shirt --formal'));
    }

    public function testNegatedWordIsMatchedExactlyEvenWhileTyping(): void
    {
        $index = $this->negationIndex();

        // '-word' would prefix-match 'wordy' if it were treated like the last query word.
        $this->assertSame([1, 2, 3, 4, 6], $this->idsOf($index, 'shirt -word', new SearchOptions()));
        // Unknown words and stopwords exclude nothing.
        $this->assertSame([1, 2, 3, 4, 6], $this->idsOf($index, 'shirt -zzz -the'));
        $this->assertSame([1, 2, 3, 4, 5, 6], $this->idsOf($index, '-zzz'));
    }

    public function testNegatedWordsAreNotHighlighted(): void
    {
        $result = $this->negationIndex()->search('fit -red', new SearchOptions(
            asYouType: false,
            attributesToHighlight: ['title'],
        ));

        $this->assertSame([3], $result->getIds());
        $this->assertSame('slim <mark>fit</mark> shirt', $this->formattedField($result, 'title'));
        $this->assertSame('fit -red', $result->query);
    }

    public function testFacetSearchHonoursNegations(): void
    {
        $index = $this->negationIndex();

        $this->assertSame(
            [['value' => 'blue', 'count' => 2], ['value' => 'white', 'count' => 1]],
            $index->facetSearch(new FacetSearchQuery(facetName: 'color', q: 'shirt -slim'))->facetHits,
        );
        $this->assertSame(
            [['value' => 'blue', 'count' => 3], ['value' => 'red', 'count' => 1]],
            $index->facetSearch(new FacetSearchQuery(facetName: 'color', q: '-formal'))->facetHits,
        );
    }

    public function testSearchBooleanKeepsItsOwnNotOperator(): void
    {
        $this->assertSame(
            [1, 3, 4, 6],
            $this->negationIndex()->searchBoolean('shirt -formal', new SearchOptions(asYouType: false))->getIds(),
        );
    }

    // --- multi-valued facet key flag ---

    /** @return array<string, int> facet key name => multi_valued flag, read straight from the file */
    private function multiValuedFlags(): array
    {
        $stmt = new \PDO('sqlite:' . $this->dbPath)->query('SELECT name, multi_valued FROM facet_keys ORDER BY name');
        $this->assertNotFalse($stmt);
        /** @var array<string, int> $flags */
        $flags = $stmt->fetchAll(\PDO::FETCH_KEY_PAIR);
        return $flags;
    }

    private function multiValuedIndex(): Index
    {
        return new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['tags', 'color'],
            sortableAttributes: ['price'],
        ));
    }

    public function testAKeyFlaggedBeforeDoesNotStopTheNextOneBeingFlagged(): void
    {
        $index = $this->multiValuedIndex();
        $index->insert([['id' => 1, 'title' => 'a', 'tags' => ['x', 'y']]]);
        $index->insert([['id' => 2, 'title' => 'b', 'tags' => ['x', 'y'], 'color' => ['red', 'blue']]]);
        $index->close();

        $this->assertSame(['color' => 1, 'tags' => 1], $this->multiValuedFlags());
    }

    public function testSingleInsertFlagsOnlyKeysWithTwoValues(): void
    {
        $index = $this->multiValuedIndex();
        $index->insert([['id' => 1, 'title' => 'a', 'tags' => ['x', 'y'], 'color' => ['red'], 'price' => 5]]);

        $this->assertSame(['color' => 0, 'price' => 0, 'tags' => 1], $this->multiValuedFlags());
    }

    public function testBulkInsertFlagsOnlyKeysWithTwoValues(): void
    {
        $index = $this->multiValuedIndex();
        $index->insert([
            ['id' => 1, 'title' => 'a', 'tags' => 'x', 'color' => 'red', 'price' => 5],
            ['id' => 2, 'title' => 'b', 'tags' => ['x', 'y'], 'color' => ['blue', ''], 'price' => [7]],
        ]);

        $this->assertSame(['color' => 0, 'price' => 0, 'tags' => 1], $this->multiValuedFlags());
    }

    public function testRepeatedValueIsNotMultiValued(): void
    {
        $index = $this->multiValuedIndex();
        $index->insert([['id' => 1, 'title' => 'a', 'tags' => ['x', 'x']]]);
        $index->insert([
            ['id' => 2, 'title' => 'b', 'tags' => ['y', 'y'], 'price' => [3, 3.0]],
            ['id' => 3, 'title' => 'c', 'tags' => 'z'],
        ]);

        $this->assertSame(['price' => 0, 'tags' => 0], $this->multiValuedFlags());
    }

    public function testUpdateAndUpsertFlagMultiValuedKeys(): void
    {
        $index = $this->multiValuedIndex();
        $index->insert([
            ['id' => 1, 'title' => 'a', 'tags' => 'x', 'color' => 'red'],
            ['id' => 2, 'title' => 'b', 'tags' => 'y', 'color' => 'blue'],
        ]);
        $this->assertSame(['color' => 0, 'tags' => 0], $this->multiValuedFlags());

        $index->update([['id' => 1, 'title' => 'a', 'tags' => ['x', 'y'], 'color' => 'red']]);
        $this->assertSame(['color' => 0, 'tags' => 1], $this->multiValuedFlags());

        $index->upsert([
            ['id' => 2, 'title' => 'b', 'tags' => 'y', 'color' => ['blue', 'navy']],
            ['id' => 3, 'title' => 'c', 'tags' => 'z', 'color' => 'red'],
        ]);
        $this->assertSame(['color' => 1, 'tags' => 1], $this->multiValuedFlags());
    }

    public function testDeleteKeepsTheFlagAndClearResetsIt(): void
    {
        $index = $this->multiValuedIndex();
        $index->insert([['id' => 1, 'title' => 'a', 'tags' => ['x', 'y']]]);
        $index->delete(1);
        $this->assertSame(['tags' => 1], $this->multiValuedFlags());

        $index->clear();
        $this->assertSame(['tags' => 0], $this->multiValuedFlags());
        $index->insert([['id' => 2, 'title' => 'b', 'tags' => ['x', 'y']]]);
        $this->assertSame(['tags' => 1], $this->multiValuedFlags());
    }

    public function testRebuildRecomputesTheFlag(): void
    {
        $index = $this->multiValuedIndex();
        $index->insert([
            ['id' => 1, 'title' => 'a', 'tags' => ['x', 'y']],
            ['id' => 2, 'title' => 'b', 'tags' => 'z'],
        ]);
        $index->delete(1);
        $index->close();

        Index::rebuild($this->dbPath)->close();

        $this->assertSame(['tags' => 0], $this->multiValuedFlags());
    }

    public function testFlagIsSetAgainAfterAnotherConnectionClears(): void
    {
        $writer = $this->multiValuedIndex();
        $writer->insert([['id' => 1, 'title' => 'a', 'tags' => ['x', 'y']]]);

        $other = new Index($this->dbPath);
        $other->clear();
        $other->close();

        $writer->insert([['id' => 2, 'title' => 'b', 'tags' => ['x', 'y']]]);
        $this->assertSame(['tags' => 1], $this->multiValuedFlags());
    }

    // --- checkpoint ---

    public function testCheckpointTruncatesWal(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'sedan']]);
        clearstatcache(true, $this->dbPath . '-wal');
        $this->assertGreaterThan(0, filesize($this->dbPath . '-wal'));

        $result = $index->checkpoint();

        $this->assertSame(0, $result['busy']);
        clearstatcache(true, $this->dbPath . '-wal');
        $this->assertSame(0, filesize($this->dbPath . '-wal'));
        $this->assertContains(1, $index->search('sedan')->getIds());
    }

    public function testCheckpointReturnsPageCounters(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'sedan']]);

        $result = $index->checkpoint('PASSIVE');

        $this->assertGreaterThan(0, $result['log']);
        $this->assertSame($result['log'], $result['checkpointed']);
    }

    public function testCheckpointAcceptsAllModesCaseInsensitively(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'sedan']]);

        foreach (['PASSIVE', 'full', 'Restart', 'TRUNCATE'] as $mode) {
            $result = $index->checkpoint($mode);
            $this->assertSame(0, $result['busy'], "mode {$mode}");
        }
    }

    /** @return array<string, array{0: 'has'|'one value'|'value list'|'distinct'}> */
    public static function readProvider(): array
    {
        return [
            'has'                        => ['has'],
            'one filter value'           => ['one value'],
            'values most documents have' => ['value list'],
            'distinct over 1,000 docs'   => ['distinct'],
        ];
    }

    /** @param 'has'|'one value'|'value list'|'distinct' $read */
    #[DataProvider('readProvider')]
    public function testReadsLeaveNoReadTransactionOpen(string $read): void
    {
        // A cursor left open on a cached statement keeps the reader's read transaction, so a
        // writer's checkpoint (close() runs one too) waits for the busy timeout, here 0.
        $writer = new Index($this->dbPath, config: new Config(busyTimeoutMs: 0), schema: new SchemaConfig(
            filterableAttributes: ['color', 'size'],
        ));
        $docs = [];
        for ($id = 1; $id <= 1200; $id++) {
            $docs[] = ['id' => $id, 'title' => 'sedan', 'color' => $id % 10 === 0 ? 'blue' : 'red', 'size' => $id % 7];
        }
        $writer->insert($docs);
        $reader = new Index($this->dbPath);
        match ($read) {
            'has'        => $reader->has(1),
            'one value'  => $reader->search('', new SearchOptions(filter: ['color' => 'blue'])),
            'value list' => $reader->search('', new SearchOptions(filter: ['color' => ['red', 'green']])),
            'distinct'   => $reader->search('', new SearchOptions(distinct: 'size')),
        };
        $writer->insert([['id' => 5000, 'title' => 'coupe']]);

        $this->assertSame(0, $writer->checkpoint()['busy']);
        $reader->close();
    }

    public function testCheckpointRejectsUnknownMode(): void
    {
        $index = new Index($this->dbPath);
        $this->expectException(\InvalidArgumentException::class);
        $index->checkpoint('SOMETHING');
    }

    public function testCheckpointThrowsOnReadonlyIndex(): void
    {
        new Index($this->dbPath)->close();
        $this->expectException(IOException::class);
        new Index($this->dbPath, readonly: true)->checkpoint();
    }

    // --- cacheSizeKb / mmapSizeBytes ---

    /** Read a pragma value from the index's own connection. */
    private function pragmaOf(Index $index, string $pragma): int
    {
        $pdo = new \ReflectionProperty(Index::class, 'pdo')->getValue($index);
        $this->assertInstanceOf(\PDO::class, $pdo);
        $stmt = $pdo->query("PRAGMA {$pragma}");
        $this->assertNotFalse($stmt);

        return (int) $stmt->fetchColumn();
    }

    public function testDefaultCacheAndMmapPragmas(): void
    {
        $index = new Index($this->dbPath);
        $this->assertSame(-65536, $this->pragmaOf($index, 'cache_size'));
        $this->assertSame(536870912, $this->pragmaOf($index, 'mmap_size'));
    }

    public function testConfiguredCacheAndMmapPragmasApplied(): void
    {
        $index = new Index($this->dbPath, config: new Config(cacheSizeKb: 8_192, mmapSizeBytes: 1_073_741_824));
        $this->assertSame(-8192, $this->pragmaOf($index, 'cache_size'));
        $this->assertSame(1073741824, $this->pragmaOf($index, 'mmap_size'));
    }

    public function testConfiguredCacheAndMmapPragmasAppliedOnReadonlyOpen(): void
    {
        new Index($this->dbPath)->close();

        $read = new Index(
            $this->dbPath,
            readonly: true,
            config: new Config(cacheSizeKb: 4_096, mmapSizeBytes: 0),
        );
        $this->assertSame(-4096, $this->pragmaOf($read, 'cache_size'));
        $this->assertSame(0, $this->pragmaOf($read, 'mmap_size'));
    }

    public function testBulkUpsertRestoresConfiguredCacheSize(): void
    {
        $index = new Index($this->dbPath, config: new Config(cacheSizeKb: 8_192));
        $index->upsert([['id' => 1, 'title' => 'sedan'], ['id' => 2, 'title' => 'coupe']]);
        $this->assertSame(-8192, $this->pragmaOf($index, 'cache_size'));

        $index->update([['id' => 1, 'title' => 'sedan blue'], ['id' => 2, 'title' => 'coupe red']]);
        $this->assertSame(-8192, $this->pragmaOf($index, 'cache_size'));
        $this->assertSame([1], $index->search('blue')->getIds());
    }

    public function testBulkLoadRestoresConfiguredCacheSize(): void
    {
        $index = new Index($this->dbPath, config: new Config(cacheSizeKb: 8_192));
        $docs  = [];
        for ($i = 1; $i <= 5; $i++) {
            $docs[] = ['id' => $i, 'title' => "sedan {$i}"];
        }
        $index->insert($docs);

        // The bulk path overrides cache_size to 512 MB; the finally block must put
        // the configured value back, not the library default.
        $this->assertSame(-8192, $this->pragmaOf($index, 'cache_size'));
        $this->assertSame(5, $index->count());
    }

    // --- reopenIfChanged ---

    public function testReopenIfChangedReturnsFalseWhenFileUntouched(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'sedan']]);

        $this->assertFalse($index->reopenIfChanged());
        $this->assertContains(1, $index->search('sedan')->getIds());
    }

    public function testReopenIfChangedDetectsSnapshotRotation(): void
    {
        $srcPath = sys_get_temp_dir() . '/fuzor_test_rotsrc_' . uniqid() . '.db';
        $writer  = new Index($this->dbPath);
        $writer->insert([['id' => 1, 'title' => 'sedan']]);
        $writer->close();

        $reader = new Index($this->dbPath, readonly: true);
        $this->assertSame(1, $reader->count());

        try {
            $src = new Index($srcPath);
            $src->insert([
                ['id' => 1, 'title' => 'sedan'],
                ['id' => 2, 'title' => 'coupe'],
            ]);
            $src->snapshotTo($this->dbPath);
            $src->close();

            // The open connection still reads the old inode until it reopens.
            $this->assertSame(1, $reader->count());
            $this->assertTrue($reader->reopenIfChanged());
            $this->assertSame(2, $reader->count());
            $this->assertContains(2, $reader->search('coupe')->getIds());
            $this->assertFalse($reader->reopenIfChanged());
        } finally {
            self::removeIndexFiles($srcPath);
        }
    }

    public function testReopenIfChangedDetectsRebuild(): void
    {
        $writer = new Index($this->dbPath);
        $writer->insert([['id' => 1, 'title' => 'sedan']]);
        $writer->close();

        $reader = new Index($this->dbPath, readonly: true);
        $this->assertSame(1, $reader->count());

        Index::rebuild($this->dbPath, function (Index $new): void {
            $new->insert([
                ['id' => 1, 'title' => 'sedan'],
                ['id' => 2, 'title' => 'coupe'],
            ]);
        })->close();

        $this->assertTrue($reader->reopenIfChanged());
        $this->assertSame(2, $reader->count());
    }

    public function testReopenIfChangedThrowsWhenFileGone(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([['id' => 1, 'title' => 'sedan']]);
        $index->close();

        $reopened = new Index($this->dbPath, readonly: true);
        foreach ([$this->dbPath, $this->dbPath . '-wal', $this->dbPath . '-shm'] as $f) {
            @unlink($f);
        }

        $this->expectException(IOException::class);
        $reopened->reopenIfChanged();
    }

    public function testBooleanTotalIsExactWhenCandidatesAreCut(): void
    {
        $index = new Index(
            $this->dbPath,
            config: new Config(limits: new Limits(candidatesPerWord: 1)),
            schema: new SchemaConfig(filterableAttributes: ['tag']),
        );
        $index->insert([
            ['id' => 1, 'title' => 'red lamp', 'tag' => 'a'],
            ['id' => 2, 'title' => 'red chair', 'tag' => 'a'],
            ['id' => 3, 'title' => 'red lamp shade', 'tag' => 'b'],
            ['id' => 4, 'title' => 'blue lamp', 'tag' => 'b'],
            ['id' => 5, 'title' => 'red table'],
            ['id' => 6, 'title' => 'green lamp shade'],
        ]);
        $exact = new SearchOptions(asYouType: false);

        $red = $index->searchBoolean('red', $exact);
        $this->assertFalse($red->exhaustive);
        $this->assertSame(4, $red->totalHits);
        $this->assertSame(2, $index->searchBoolean('red lamp', $exact)->totalHits);
        $this->assertSame(5, $index->searchBoolean('red | lamp -shade', $exact)->totalHits);
        $this->assertSame(2, $index->searchBoolean('red -lamp', $exact)->totalHits);
        $this->assertSame(2, $index->searchBoolean('-lamp red', $exact)->totalHits);
        // A negation outside an AND contributes nothing.
        $this->assertSame(4, $index->searchBoolean('red | -lamp', $exact)->totalHits);
        $this->assertSame(2, $index->searchBoolean('"lamp shade" | blue', $exact)->totalHits);
        $this->assertSame(1, $index->searchBoolean('-red -blue lamp', $exact)->totalHits);
        $this->assertSame(
            3,
            $index->searchBoolean('red', new SearchOptions(asYouType: false, filter: ['tag' => ['a', 'b']]))->totalHits,
        );
        // a (1, 2), b (3), and doc 5 without a tag.
        $distinct = new SearchOptions(asYouType: false, distinct: 'tag');
        $this->assertSame(3, $index->searchBoolean('red', $distinct)->totalHits);
    }

    public function testDistinctTotalIsExactWhenCandidatesAreCut(): void
    {
        $index = new Index(
            $this->dbPath,
            config: new Config(limits: new Limits(candidatesPerWord: 1)),
            schema: new SchemaConfig(filterableAttributes: ['tag']),
        );
        // Bucket 1 ("red" without "lamp") is ranked from the candidates, so most matches are
        // not among them. A multi-valued document collapses on its smallest value ("a" < "b").
        $index->insert([
            ['id' => 1, 'title' => 'red lamp', 'tag' => ['x', 'a']],
            ['id' => 2, 'title' => 'red', 'tag' => 'a'],
            ['id' => 3, 'title' => 'red', 'tag' => 'b'],
            ['id' => 4, 'title' => 'red'],
            ['id' => 5, 'title' => 'red', 'tag' => ['b', 'a']],
            ['id' => 6, 'title' => 'red'],
        ]);

        $one = $index->search('red lamp', new SearchOptions(asYouType: false, distinct: 'tag'));
        $this->assertFalse($one->exhaustive);
        // a, b, and both documents without a tag.
        $this->assertSame(4, $one->totalHits);
        $two = $index->search('red lamp', new SearchOptions(asYouType: false, distinct: 'tag', distinctCount: 2));
        // a twice (of 1, 2, 5), b once, both without a tag.
        $this->assertSame(5, $two->totalHits);
    }

    /**
     * With facets the total of a capped search comes from the facet count's read of the result
     * set when that read was not cut: documents without any filterable value, exclusions checked
     * on the blobs and a filter's own key (counted without it) must give the same total.
     *
     * @return iterable<string, array{
     *     0: array<string, string|list<string>|FacetRange|FacetExclude>, 1: list<string>, 2: int, 3: int, 4: int,
     * }>
     */
    public static function cappedFacetTotals(): iterable
    {
        // "red": 1, 2, 3, 5, 6, 7, 8 (6 and 7 without any filterable value); "red -sofa" without 8.
        // filter, facets, facetCountDocs, total of "red", total of "red -sofa".
        yield 'common group' => [[], ['tag'], 50_000, 7, 6];
        yield 'own key only' => [['tag' => 'a'], ['tag'], 50_000, 3, 2];
        yield 'own key and common keys' => [['tag' => ['a', 'b']], ['tag', 'size'], 50_000, 4, 3];
        yield 'filter on another key' => [['size' => 'l'], ['tag'], 50_000, 3, 2];
        yield 'exclusion' => [['tag' => new FacetExclude('a')], ['size'], 50_000, 4, 4];
        yield 'exclusion and own key' => [['tag' => new FacetExclude('b'), 'size' => 'l'], ['size'], 50_000, 1, 1];
        yield 'range' => [['n' => FacetRange::min(2.0)], ['tag'], 50_000, 4, 3];
        yield 'facet count cut' => [[], ['tag'], 1, 7, 6];
        yield 'facet count cut with a filter' => [['tag' => ['a', 'b']], ['tag', 'size'], 1, 4, 3];
    }

    /**
     * @param array<string, string|list<string>|FacetRange|FacetExclude> $filter
     * @param list<string>                                               $facets
     */
    #[DataProvider('cappedFacetTotals')]
    public function testCappedSearchTotalIsTheSameWithFacets(
        array $filter,
        array $facets,
        int $maxDocs,
        int $red,
        int $redWithoutSofa,
    ): void {
        $index = new Index(
            $this->dbPath,
            config: new Config(limits: new Limits(candidatesPerWord: 1, facetCountDocs: $maxDocs)),
            schema: new SchemaConfig(filterableAttributes: ['tag', 'size', 'n']),
        );
        $index->insert([
            ['id' => 1, 'title' => 'red lamp', 'tag' => 'a', 'size' => 'l', 'n' => 1],
            ['id' => 2, 'title' => 'red chair', 'tag' => ['a', 'b'], 'n' => 2],
            ['id' => 3, 'title' => 'red red table', 'tag' => 'b', 'size' => 'l', 'n' => 3],
            ['id' => 4, 'title' => 'blue lamp', 'tag' => 'b'],
            ['id' => 5, 'title' => 'red shelf', 'tag' => 'c', 'size' => 's', 'n' => 4],
            ['id' => 6, 'title' => 'red stool'],
            ['id' => 7, 'title' => 'red mat'],
            ['id' => 8, 'title' => 'red sofa', 'tag' => ['a', 'b'], 'size' => 'l', 'n' => 5],
        ]);
        // The negation keeps the facet count off the in-PHP classes path (overClasses()).
        foreach (['red' => $red, 'red -sofa' => $redWithoutSofa] as $query => $expected) {
            $plain   = $index->search($query, new SearchOptions(asYouType: false, filter: $filter));
            $faceted = $index->search($query, new SearchOptions(asYouType: false, filter: $filter, facets: $facets));
            $this->assertFalse($faceted->exhaustive, $query);
            $this->assertSame($expected, $plain->totalHits, $query);
            $this->assertSame($expected, $faceted->totalHits, $query);
        }
    }

    // --- Ranking score details ---

    /** @param list<string> $sort */
    private static function detailsOptions(array $sort = [], ?string $distinct = null, int $limit = 20): SearchOptions
    {
        return new SearchOptions(
            asYouType: false,
            limit: $limit,
            sort: $sort,
            distinct: $distinct,
            attributesToRetrieve: [],
            showRankingScoreDetails: true,
        );
    }

    /** @return array<int, array<string, array<mixed>>> doc ID → rule → details, in page order */
    private static function rankingDetails(SearchResult $result): array
    {
        $details = [];
        foreach ($result->hits as $hit) {
            $id    = $hit['id'];
            $rules = $hit['_rankingScoreDetails'] ?? null;
            if (!is_int($id) || !is_array($rules)) {
                throw new \LogicException('hit without ranking details');
            }
            $details[$id] = [];
            foreach ($rules as $rule => $entry) {
                $details[$id][(string) $rule] = is_array($entry) ? $entry : throw new \LogicException('bad entry');
            }
        }
        return $details;
    }

    private static function float(mixed $value): float
    {
        return is_float($value) ? $value : throw new \LogicException('float expected');
    }

    public function testRankingScoreDetailsAreOffByDefault(): void
    {
        $result = $this->strategyIndex()->search('big fat cat', new SearchOptions(asYouType: false));

        foreach ($result->hits as $hit) {
            $this->assertArrayNotHasKey('_rankingScoreDetails', $hit);
        }
    }

    public function testRankingScoreDetailsListTheRulesInRankOrder(): void
    {
        $result = $this->strategyIndex()->search('big fat cat', self::detailsOptions(['price:desc']));

        $this->assertSame([1, 2, 3, 4], $result->getIds());
        $details = array_values(self::rankingDetails($result));
        $this->assertSame(['words', 'typo', 'price:desc', 'bm25'], array_keys($details[0]));
        $this->assertSame([0, 1, 2, 3], array_column($details[0], 'order'));
        $this->assertSame(['order' => 0, 'matchingWords' => 3, 'maxMatchingWords' => 3], $details[0]['words']);
        $this->assertSame(['order' => 1, 'typoCount' => 0, 'maxTypoCount' => 0], $details[0]['typo']);
        $this->assertSame(['order' => 2, 'value' => 50.0], $details[0]['price:desc']);
        // Doc 3 ("big cat") lacks "fat": bucket 1, ranked by price within it before doc 4.
        $this->assertSame(1, $details[2]['words']['matchingWords']);
        $this->assertSame(30.0, $details[2]['price:desc']['value']);
        foreach ($details as $d) {
            $this->assertGreaterThan(0.0, $d['bm25']['score']);
        }
    }

    public function testRankingScoreDetailsCountTyposWithinTheBucket(): void
    {
        $index = new Index($this->dbPath);
        $index->insert([
            ['id' => 1, 'title' => 'brown leather boots'],
            ['id' => 2, 'title' => 'brown leathr boots'],
        ]);

        $result  = $index->search('brown leather', self::detailsOptions());
        $details = self::rankingDetails($result);

        $this->assertSame([1, 2], $result->getIds());
        // "brown" (5 letters) and "leather" (7) may each have one typo.
        $this->assertSame(['order' => 1, 'typoCount' => 0, 'maxTypoCount' => 2], $details[1]['typo']);
        $this->assertSame(['order' => 1, 'typoCount' => 1, 'maxTypoCount' => 2], $details[2]['typo']);
    }

    public function testRankingScoreDetailsSeparateBm25FromTheProximityFactor(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(sortableAttributes: ['price']));
        $index->insert([
            ['id' => 1, 'title' => 'red shoes', 'price' => 10],
            ['id' => 2, 'title' => 'red heavy leather walking shoes', 'price' => 10],
            ['id' => 3, 'title' => 'red', 'price' => 10],
        ]);

        // Unsorted, and sorted with the proximity factor breaking the price tie.
        foreach ([[], ['price:asc']] as $sort) {
            $result  = $index->search('red shoes', self::detailsOptions($sort));
            $details = self::rankingDetails($result);
            $this->assertSame([1, 2, 3], $result->getIds());
            $near = self::float($details[1]['bm25']['proximityFactor']);
            $far  = self::float($details[2]['bm25']['proximityFactor']);
            $this->assertLessThan(1.0, $near);
            $this->assertLessThan($near, $far);
            // A partial match is not reordered by proximity.
            $this->assertEqualsWithDelta(1.0, $details[3]['bm25']['proximityFactor'], 1e-12);
            $this->assertGreaterThan(
                self::float($details[2]['bm25']['score']) * $far,
                self::float($details[1]['bm25']['score']) * $near,
            );
        }
    }

    public function testRankingScoreDetailsReportTheSortValueThatWasCompared(): void
    {
        $index = new Index($this->dbPath, schema: new SchemaConfig(
            filterableAttributes: ['tag'],
            sortableAttributes: ['tag'],
        ));
        $index->insert([
            ['id' => 1, 'title' => 'lamp', 'tag' => ['Zeta', 'alpha']],
            ['id' => 2, 'title' => 'lamp', 'tag' => 'beta'],
            ['id' => 3, 'title' => 'lamp'],
        ]);

        // Strings compare case-insensitively; the stored value is reported.
        $asc = $index->search('lamp', self::detailsOptions(['tag:asc']));
        $this->assertSame([1, 2, 3], $asc->getIds());
        $this->assertSame(['alpha', 'beta', null], array_values(array_map(
            fn(array $rules): mixed => $rules['tag:asc']['value'],
            self::rankingDetails($asc),
        )));
        $desc = $index->search('lamp', self::detailsOptions(['tag:desc']));
        $this->assertSame([1, 2, 3], $desc->getIds());
        $this->assertSame('Zeta', self::rankingDetails($desc)[1]['tag:desc']['value']);
    }

    public function testRankingScoreDetailsOfBrowseAndBooleanSearchHoldOnlySortEntries(): void
    {
        $index = $this->strategyIndex();
        $sorted = self::detailsOptions(['price:asc'], limit: 2);

        $cases = [
            [$index->search('', $sorted), [5.0, 10.0]],
            [$index->searchBoolean('big', $sorted), [20.0, 30.0]],
            [$index->search('-cat', $sorted), [20.0, 40.0]],   // negations only: a browse
        ];
        foreach ($cases as $i => [$result, $prices]) {
            $this->assertSame(
                array_map(fn(float $p): array => ['price:asc' => ['order' => 0, 'value' => $p]], $prices),
                array_values(self::rankingDetails($result)),
                "case $i",
            );
        }
        $boolean = $index->searchBoolean('big fat cat', self::detailsOptions());
        $this->assertSame([1 => []], self::rankingDetails($boolean));
    }

    public function testRankingScoreDetailsWithDistinct(): void
    {
        $result = $this->strategyIndex()->search('big', self::detailsOptions(distinct: 'color'));

        $this->assertCount(2, $result->hits);
        foreach (self::rankingDetails($result) as $rules) {
            $this->assertSame(['words', 'typo', 'bm25'], array_keys($rules));
        }
    }

    /** @return array<string, array{string}> */
    public static function multiWordQueries(): array
    {
        return [
            'two words'      => ['coat model'],
            'three words'    => ['coat model navy'],
            'a typo'         => ['coat modle'],
            'a rare word'    => ['coat navy cotton'],
            'a quoted word'  => ['"coat model" navy'],
        ];
    }

    /**
     * The buckets are far above 4 x candidatesPerWord, so a page deep enough reads them while the first
     * pages do not need to: paging through must still show each document exactly once.
     */
    #[DataProvider('multiWordQueries')]
    public function testPagesOfAMultiWordSearchShowEachDocumentOnce(string $query): void
    {
        $words = ['coat' => 90, 'model' => 60, 'navy' => 45, 'modle' => 15, 'cotton' => 15];
        $docs  = [];
        mt_srand(3);
        for ($id = 1; $id <= 900; $id++) {
            $text = '';
            foreach ($words as $word => $percent) {
                if (mt_rand(0, 99) < $percent) {
                    $text .= str_repeat("{$word} ", mt_rand(1, 4));
                }
            }
            $docs[] = ['id' => $id, 'text' => $text . str_repeat('pad ', mt_rand(0, 25))];
        }
        $index = new Index($this->dbPath, force: true, config: new Config(
            limits: new Limits(candidatesPerWord: 25, totalHits: 2000),
        ));
        $index->insert($docs);

        $seen  = [];
        $total = 0;
        for ($offset = 0; $offset < 1000; $offset += 24) {
            $page  = $index->search($query, new SearchOptions(asYouType: false, limit: 24, offset: $offset));
            $total = $page->totalHits;
            array_push($seen, ...$page->getIds());
        }

        $this->assertGreaterThan(100, $total);
        $this->assertCount($total, $seen);
        $this->assertSame([], array_keys(array_filter(array_count_values($seen), fn(int $n): bool => $n > 1)));
    }

    /** A sort field orders a bucket's unscored members with the scored ones. */
    public function testSortOrdersABucketAboveTheScoredDocuments(): void
    {
        $docs = [];
        for ($id = 1; $id <= 300; $id++) {
            $docs[] = ['id' => $id, 'text' => 'coat model ' . str_repeat('pad ', $id % 7), 'rank' => 301 - $id];
        }
        $index = new Index($this->dbPath, force: true, config: new Config(
            limits: new Limits(candidatesPerWord: 10),
        ), schema: new SchemaConfig(
            sortableAttributes: ['rank'],
        ));
        $index->insert($docs);

        $page = $index->search('coat model', new SearchOptions(asYouType: false, limit: 300, sort: ['rank:asc']));

        $this->assertSame(range(300, 1), $page->getIds());
    }

    public function testFormattingMarksAWordFoundThroughATypo(): void
    {
        $index = new Index($this->dbPath, force: true);
        $index->insert([['id' => 1, 'text' => 'A red Terracotta pot, and a blue one']]);

        $hit = $index->search('terrakotta', new SearchOptions(attributesToHighlight: ['text']))->hits[0];

        $this->assertSame(['text' => 'A red <mark>Terracotta</mark> pot, and a blue one'], $hit['_formatted']);
    }

    public function testFormattingMarksATypoMatchOnAStemmedIndex(): void
    {
        $index = new Index($this->dbPath, force: true, schema: new SchemaConfig(stemmer: EnglishStemmer::class));
        $index->insert([['id' => 1, 'text' => 'Fresh strawberries here']]);

        $hit = $index->search('strawbery', new SearchOptions(
            asYouType: false,
            attributesToHighlight: ['text'],
            escapeFormatted: true,
        ))->hits[0];

        $this->assertSame(['text' => 'Fresh <mark>strawberries</mark> here'], $hit['_formatted']);
    }

    public function testFormattingMarksASynonym(): void
    {
        $index = new Index($this->dbPath, force: true);
        $index->insert([['id' => 1, 'text' => 'A warm sofa'], ['id' => 2, 'text' => 'A warm couch']]);
        $index->setSynonyms([['sofa', 'couch']]);

        $result = $index->search('couch', new SearchOptions(asYouType: false, attributesToHighlight: ['text']));

        $marked = array_column(array_column($result->hits, '_formatted'), 'text');
        sort($marked);
        $this->assertSame(['A warm <mark>couch</mark>', 'A warm <mark>sofa</mark>'], $marked);
    }

    public function testCropCentresOnAWordFoundThroughATypo(): void
    {
        $index = new Index($this->dbPath, force: true);
        $index->insert([['id' => 1, 'text' => str_repeat('filler ', 80) . 'terracotta ' . str_repeat('filler ', 80)]]);

        $hit = $index->search('terrakotta', new SearchOptions(attributesToCrop: ['text'], cropLength: 60))->hits[0];

        $formatted = $hit['_formatted'];
        $this->assertIsArray($formatted);
        $this->assertIsString($formatted['text']);
        $this->assertStringContainsString('terracotta', $formatted['text']);
    }

    /** A quoted word is exact, so a derivation of it is no match to mark. */
    public function testFormattingLeavesDerivationsOfAQuotedWordUnmarked(): void
    {
        $index = new Index($this->dbPath, force: true);
        $index->insert([['id' => 1, 'text' => 'blue jeans and blue jeens']]);

        $hit = $index->search('"blue jeans"', new SearchOptions(attributesToHighlight: ['text']))->hits[0];

        $this->assertSame(
            ['text' => '<mark>blue</mark> <mark>jeans</mark> and <mark>blue</mark> jeens'],
            $hit['_formatted'],
        );
    }

    /**
     * Both words are above the size up to which a words bucket is read (EXACT_BUCKET_MAX_DRIVER), so
     * the pages come from the candidates. A page that reaches the documents with only the first
     * word adds that word's best rows, and those holding both words must not move into the
     * pages before it.
     */
    public function testPagesStayTheSameWhenABucketIsTooLargeToRead(): void
    {
        $docs = [];
        for ($id = 1; $id <= 52_000; $id++) {
            $docs[] = ['id' => $id, 'text' => match (true) {
                $id % 13 === 0 => 'alpha',
                $id % 2 === 0  => 'alpha beta',
                default        => 'alpha alpha alpha beta beta beta filler filler filler filler filler',
            } . ($id > 200 ? ' beta' : '')];
        }
        $index = new Index($this->dbPath, force: true, config: new Config(
            limits: new Limits(candidatesPerWord: 20, totalHits: 600),
        ));
        $index->insert($docs);

        $seen = [];
        for ($offset = 0; $offset < 600; $offset += 30) {
            $page = $index->search('alpha beta', new SearchOptions(
                asYouType: false,
                limit: 30,
                offset: $offset,
                attributesToRetrieve: [],
            ));
            array_push($seen, ...$page->getIds());
        }

        $this->assertCount(600, $seen);
        $this->assertCount(600, array_unique($seen));
    }

    /**
     * A bucket above 4 x candidatesPerWord whose members with the most hits fail a quoted phrase: the
     * phrase matches must all be scored, so the page ranks them as the uncapped search does.
     */
    public function testPhraseMatchesOfALargeBucketAreAllScored(): void
    {
        $docs = [];
        for ($id = 1; $id <= 60; $id++) {
            $docs[] = ['id' => $id, 'text' => 'red red red red filler cotton cotton cotton cotton'];
        }
        for ($id = 61; $id <= 70; $id++) {
            $docs[] = ['id' => $id, 'text' => 'red cotton ' . str_repeat('filler ', 80 - $id)];
        }
        $capped = new Index($this->dbPath, force: true, config: new Config(limits: new Limits(candidatesPerWord: 5)));
        $capped->insert($docs);
        $uncapped = new Index($this->dbPath, readonly: true, config: new Config(
            limits: new Limits(candidatesPerWord: 100_000),
        ));

        $options = new SearchOptions(asYouType: false, limit: 10);
        $page    = $capped->search('"red cotton"', $options);

        $this->assertSame(range(70, 61), $uncapped->search('"red cotton"', $options)->getIds());
        $this->assertSame(range(70, 61), $page->getIds());
        $this->assertTrue($page->exhaustive);
    }

    /**
     * A bucket above 4 x candidatesPerWord scores the members with the best term frequency of its rarest
     * word, not the most hits: long documents that repeat the words rank below short ones that
     * mention them once, so the short ones must be among those scored.
     */
    public function testALargeBucketScoresItsShortMatches(): void
    {
        $docs = [];
        for ($id = 1; $id <= 40; $id++) {
            $docs[] = ['id' => $id, 'text' => 'red red red cotton cotton cotton ' . str_repeat('filler ', 200)];
        }
        for ($id = 41; $id <= 50; $id++) {
            $docs[] = ['id' => $id, 'text' => 'red cotton ' . str_repeat('filler ', $id - 40)];
        }
        $capped = new Index($this->dbPath, force: true, config: new Config(limits: new Limits(candidatesPerWord: 5)));
        $capped->insert($docs);
        $uncapped = new Index($this->dbPath, readonly: true, config: new Config(
            limits: new Limits(candidatesPerWord: 100_000),
        ));

        $options = new SearchOptions(asYouType: false, limit: 10);
        $page    = $capped->search('red cotton', $options);

        $this->assertSame(range(41, 50), $uncapped->search('red cotton', $options)->getIds());
        $this->assertSame(range(41, 50), $page->getIds());
        $this->assertFalse($page->exhaustive);
    }

    /**
     * A range's row count is taken from the key's value counts (few values, or many rows per
     * value) or along the numeric index (many values with a row or two each): the same number
     * on every path, with a string value left out.
     */
    public function testRangeRowCountIsTheSameOnEveryCountingPath(): void
    {
        $index = new Index(
            $this->dbPath,
            config: new Config(limits: new Limits(totalHits: 10_000)),
            schema: new SchemaConfig(filterableAttributes: ['stars', 'sku', 'lot']),
        );
        $docs = [];
        for ($i = 1; $i <= 6300; $i++) {
            $docs[] = ['id' => $i, 'title' => 'item', 'stars' => $i % 5, 'sku' => $i, 'lot' => $i % 2100];
        }
        $docs[] = ['id' => 6301, 'title' => 'item', 'stars' => 'four', 'sku' => 'none', 'lot' => 'spare'];
        $index->insert($docs);

        $cases = [
            'stars' => [FacetRange::between(1, 3), 3780],
            'sku'   => [FacetRange::between(1000.5, 4000), 3000],
            'lot'   => [FacetRange::gt(2089), 30],
        ];
        foreach ($cases as $field => [$range, $expected]) {
            $browse = $index->search('', new SearchOptions(filter: [$field => $range], limit: 1));
            $this->assertSame($expected, $browse->totalHits, $field);
        }
        // Next to a keyword and facets the count is only asked up to the facet limit.
        $capped = new Index($this->dbPath, config: new Config(
            limits: new Limits(candidatesPerWord: 50, facetCountDocs: 500, totalHits: 10_000),
        ));
        foreach ($cases as $field => [$range, $expected]) {
            $result = $capped->search('item', new SearchOptions(filter: [$field => $range], facets: ['stars']));
            $this->assertSame($expected, $result->totalHits, $field);
            $again = $capped->search('', new SearchOptions(filter: [$field => $range], limit: 1));
            $this->assertSame($expected, $again->totalHits, $field);
        }
    }

    /**
     * A common word next to a selective filter or quoted phrase: the exact total, the pages past
     * the ranked candidates, the facet counts, the distinct total and searchBoolean()'s total are
     * read from the selective condition instead of the word's rows. Every one must equal a plain
     * scan of the documents.
     *
     * @param array<string, string|FacetRange|FacetExclude>|Filter               $filter
     * @param \Closure(int, string): bool $matches
     */
    #[DataProvider('selectiveConditionCases')]
    public function testResultSetReadFromASelectiveConditionEqualsAScan(
        string $query,
        array|Filter $filter,
        \Closure $matches,
        ?string $boolean,
    ): void {
        $docs = [];
        for ($i = 1; $i <= 1200; $i++) {
            $docs[] = [
                'id'    => $i,
                'title' => match (true) {
                    $i % 10 === 0 => 'red shirt cotton',
                    $i % 2 === 0  => 'shirt cotton red',
                    default       => 'cotton plain',
                },
                'tag'   => $i % 100 === 0 ? 'rare' : 'common',
                'rank'  => $i,
                'brand' => 'b' . ($i % 7),
            ];
        }
        $index = new Index(
            $this->dbPath,
            config: new Config(limits: new Limits(candidatesPerWord: 20, totalHits: 10_000)),
            schema: new SchemaConfig(filterableAttributes: ['tag', 'rank', 'brand'], sortableAttributes: ['rank']),
        );
        $index->insert($docs);

        $expected = array_values(array_filter($docs, fn(array $d): bool => $matches($d['id'], $d['brand'])));
        $ids      = array_column($expected, 'id');
        $brands   = array_count_values(array_column($expected, 'brand'));
        ksort($brands);
        $this->assertNotSame([], $ids);

        $seen = [];
        for ($offset = 0; $offset <= count($ids); $offset += 50) {
            $page = $index->search($query, new SearchOptions(
                asYouType: false,
                filter: $filter,
                facets: ['brand'],
                offset: $offset,
                limit: 50,
                attributesToRetrieve: [],
            ));
            $this->assertSame(count($ids), $page->totalHits, "total at offset {$offset}");
            $this->assertSame($brands, $page->facetDistribution['brand'] ?? [], "facets at offset {$offset}");
            array_push($seen, ...$page->getIds());
        }
        $this->assertCount(count($ids), $seen, 'a document repeats or is missing over the pages');
        sort($seen);
        $this->assertSame($ids, $seen);

        $sorted = $index->search($query, new SearchOptions(
            asYouType: false,
            filter: $filter,
            sort: ['rank:desc'],
            limit: 1200,
            attributesToRetrieve: [],
        ));
        $this->assertSame(array_reverse($ids), $sorted->getIds());

        $distinct = $index->search($query, new SearchOptions(asYouType: false, filter: $filter, distinct: 'brand'));
        $this->assertSame(count($brands), $distinct->totalHits);
        $this->assertCount(min(20, count($brands)), $distinct->getIds());
        $this->assertSame([], array_diff($distinct->getIds(), $ids));

        if ($boolean !== null) {
            $result = $index->searchBoolean($boolean, new SearchOptions(asYouType: false, filter: $filter));
            $this->assertSame(count($ids), $result->totalHits);
        }
    }

    /**
     * @return iterable<string, array{
     *     string,
     *     array<string, string|FacetRange|FacetExclude>|Filter,
     *     \Closure(int, string): bool,
     *     string|null,
     * }>
     */
    public static function selectiveConditionCases(): iterable
    {
        $rare   = fn(int $id, string $brand): bool => $id % 100 === 0;
        $shirt  = fn(int $id, string $brand): bool => $id % 2 === 0;
        $phrase = fn(int $id, string $brand): bool => $id % 10 === 0;
        $ranked = fn(int $id, string $brand): bool => $id >= 100 && $id <= 260;
        yield 'one value' => ['cotton', ['tag' => 'rare'], $rare, 'cotton'];
        yield 'range' => ['cotton', ['rank' => FacetRange::between(100, 260)], $ranked, 'cotton'];
        yield 'phrase and value' => [
            'cotton "red shirt"',
            ['tag' => 'rare'],
            fn(int $id, string $brand): bool => $id % 100 === 0,
            'cotton "red shirt"',
        ];
        yield 'phrase alone' => ['cotton "red shirt"', [], $phrase, 'cotton "red shirt"'];
        yield 'negated word and range' => [
            'cotton -shirt',
            ['rank' => FacetRange::between(100, 260)],
            fn(int $id, string $brand): bool => $ranked($id, $brand) && !$shirt($id, $brand),
            'cotton -shirt',
        ];
        yield 'negated phrase and range' => [
            'cotton -"red shirt"',
            ['rank' => FacetRange::between(100, 260)],
            fn(int $id, string $brand): bool => $ranked($id, $brand) && !$phrase($id, $brand),
            'cotton -"red shirt"',
        ];
        yield 'tree' => [
            'cotton',
            Filter::all(['rank' => FacetRange::between(100, 260)], Filter::any(['brand' => 'b1'], ['tag' => 'rare'])),
            fn(int $id, string $brand): bool => $ranked($id, $brand) && ($brand === 'b1' || $rare($id, $brand)),
            'cotton',
        ];
        yield 'value and exclusion' => [
            'cotton',
            ['rank' => FacetRange::between(100, 260), 'tag' => new FacetExclude('rare')],
            fn(int $id, string $brand): bool => $ranked($id, $brand) && !$rare($id, $brand),
            'cotton',
        ];
    }

    /**
     * An unfiltered facet over a key of numbers in value order reads only the values the
     * response keeps; the result must equal the one from reading every value, which a key
     * holding a string, a count-ordered request and an uncapped config still do.
     */
    public function testWholeKeyFacetOfNumbersKeepsTheSmallestValues(): void
    {
        $docs   = [];
        $prices = [];
        for ($i = 1; $i <= 420; $i++) {
            $price = match (true) {
                $i === 7      => 0,
                $i === 8      => -0.0,
                $i % 5 === 0  => ($i % 40) - 20,
                $i % 3 === 0  => $i / 8,
                default       => $i * 3,
            };
            $docs[]   = ['id' => $i, 'title' => 'item', 'price' => $price, 'label' => $i % 2 === 0 ? 'even' : 7];
            $prices[] = $price;
        }
        $schema = new SchemaConfig(filterableAttributes: ['price', 'label']);
        $index  = new Index($this->dbPath, schema: $schema);
        $index->insert($docs);

        $counts = [];
        foreach ($prices as $price) {
            $counts[(string) $price] = ($counts[(string) $price] ?? 0) + 1;
        }
        $texts = array_map(strval(...), array_keys($counts));
        usort($texts, fn(string $a, string $b): int => (float) $a <=> (float) $b ?: strcmp($a, $b));
        $expected = [];
        foreach (array_slice($texts, 0, 100) as $text) {
            $expected[$text] = $counts[$text];
        }
        $stats = ['min' => (float) min($prices), 'max' => (float) max($prices)];

        $facets = new SearchOptions(facets: ['price', 'label'], limit: 1);
        $result = $index->search('', $facets);
        $this->assertSame($expected, $result->facetDistribution['price']);
        $this->assertSame($stats, $result->facetStats['price']);
        $this->assertSame([7 => 210, 'even' => 210], $result->facetDistribution['label']);
        $this->assertSame($result->facetDistribution, $index->search('item', $facets)->facetDistribution);
        $this->assertSame($result->facetDistribution, $index->searchBoolean('', $facets)->facetDistribution);

        // With a filter on the key itself the facet is still counted over the whole key.
        $own = $index->search('', new SearchOptions(
            filter: ['price' => FacetRange::between(100, 200)],
            facets: ['price'],
            limit: 1,
        ));
        $this->assertSame($expected, $own->facetDistribution['price']);
        $this->assertSame($stats, $own->facetStats['price']);

        // Every value read: no cap, and count order.
        $all = new Index($this->dbPath, config: new Config(maxValuesPerFacet: 0));
        $this->assertSame(
            $expected,
            array_slice($all->search('', $facets)->facetDistribution['price'], 0, 100, true),
        );
        $byCount = $index->search('', new SearchOptions(
            facets: ['price'],
            sortFacetValuesBy: ['price' => FacetOrder::Count],
            limit: 1,
        ));
        $this->assertSame(max($counts), array_first($byCount->facetDistribution['price']));
        $this->assertSame($stats, $byCount->facetStats['price']);

        // One string among the numbers: no stats, the string after the numbers.
        $index->insert([['id' => 500, 'title' => 'item', 'price' => 'on request', 'label' => 'even']]);
        $mixed = $index->search('', $facets);
        $this->assertSame($expected, $mixed->facetDistribution['price']);
        $this->assertArrayNotHasKey('price', $mixed->facetStats);
    }

    /**
     * Exclusion-only browse: when an exclusion keeps few values the kept documents are counted
     * themselves, and a number facet reads its first values minus the excluded documents'.
     * Totals, counts and stats must equal a plain scan.
     *
     * @param array<string, FacetExclude> $filter
     * @param \Closure(int): bool          $kept
     */
    #[DataProvider('exclusionOnlyCases')]
    public function testExclusionOnlyBrowseEqualsAScan(array $filter, \Closure $kept): void
    {
        $docs = [];
        for ($i = 1; $i <= 900; $i++) {
            $docs[] = [
                'id'       => $i,
                'title'    => 'item',
                'audience' => match (true) {
                    $i % 10 === 0 => 'kids',
                    $i % 10 < 3   => 'women',
                    default       => 'men',
                },
                'kind'     => 'k' . ($i % 4),
                'price'    => $i * 1.5,
            ];
        }
        $index = new Index(
            $this->dbPath,
            schema: new SchemaConfig(filterableAttributes: ['audience', 'kind', 'price']),
        );
        $index->insert($docs);

        $expected = array_values(array_filter($docs, fn(array $d): bool => $kept($d['id'])));
        $count    = function (string $field) use ($expected): array {
            $counts = array_count_values(array_map(strval(...), array_column($expected, $field)));
            ksort($counts, SORT_STRING);
            return $counts;
        };
        $prices = array_column($expected, 'price');
        $first  = [];
        foreach (array_slice($prices, 0, 100) as $price) {
            $first[(string) $price] = 1;
        }

        $result = $index->search('', new SearchOptions(
            filter: $filter,
            facets: ['audience', 'kind', 'price'],
            limit: 5,
        ));
        $this->assertSame(count($expected), $result->totalHits);
        $this->assertSame($count('audience'), $result->facetDistribution['audience'] ?? []);
        $this->assertSame($count('kind'), $result->facetDistribution['kind'] ?? []);
        $this->assertSame($first, $result->facetDistribution['price'] ?? []);
        $this->assertSame(
            $prices === [] ? [] : ['price' => ['min' => min($prices), 'max' => max($prices)]],
            $result->facetStats,
        );
        $this->assertSame(
            array_slice(array_reverse(array_column($expected, 'id')), 0, 5),
            $result->getIds(),
        );
    }

    /** @return iterable<string, array{array<string, FacetExclude>, \Closure(int): bool}> */
    public static function exclusionOnlyCases(): iterable
    {
        yield 'all but one value' => [
            ['audience' => new FacetExclude(['men', 'women'])],
            fn(int $id): bool => $id % 10 === 0,
        ];
        yield 'all but one value and another exclusion' => [
            ['audience' => new FacetExclude(['men', 'women']), 'kind' => new FacetExclude('k0')],
            fn(int $id): bool => $id % 10 === 0 && $id % 4 !== 0,
        ];
        yield 'every value' => [
            ['audience' => new FacetExclude(['men', 'women', 'kids'])],
            fn(int $id): bool => false,
        ];
        yield 'a few values' => [
            ['audience' => new FacetExclude('kids')],
            fn(int $id): bool => $id % 10 !== 0,
        ];
        yield 'the first numbers' => [
            ['price' => new FacetExclude(FacetRange::max(400))],
            fn(int $id): bool => $id * 1.5 > 400,
        ];
        yield 'the last numbers and a value' => [
            ['price' => new FacetExclude(FacetRange::min(900)), 'kind' => new FacetExclude('k1')],
            fn(int $id): bool => $id * 1.5 < 900 && $id % 4 !== 1,
        ];
    }

    /**
     * A browse facet next to an excluded value is counted from the documents' value rows when
     * the kept documents are expected under the facet limit, else with a probe per document:
     * the same counts when they fit, whatever the expectation said.
     */
    public function testBrowseFacetNextToAnExcludedValueCountsTheSameOnBothReads(): void
    {
        $docs = [];
        for ($i = 1; $i <= 400; $i++) {
            $docs[] = [
                'id'    => $i,
                'title' => 'item',
                'kind'  => $i <= 100 ? 'first' : 'other',
                // 80% of the first kind is hidden, 13% of the rest.
                'state' => ($i <= 100 ? $i % 5 !== 0 : $i % 8 === 0) ? 'hidden' : 'shown',
                'size'  => 's' . ($i % 3),
            ];
        }
        $index = new Index(
            $this->dbPath,
            config: new Config(limits: new Limits(facetCountDocs: 50)),
            schema: new SchemaConfig(filterableAttributes: ['kind', 'state', 'size']),
        );
        $index->insert($docs);

        foreach (['first', 'other'] as $kind) {
            $kept = array_filter($docs, fn(array $d): bool => $d['kind'] === $kind && $d['state'] === 'shown');
            $result = $index->search('', new SearchOptions(
                filter: ['kind' => $kind, 'state' => new FacetExclude('hidden')],
                facets: ['size'],
                limit: 1,
            ));
            $this->assertSame(count($kept), $result->totalHits, $kind);
            if (count($kept) <= 50) {
                $sizes = array_count_values(array_column($kept, 'size'));
                ksort($sizes);
                $this->assertSame($sizes, $result->facetDistribution['size'], $kind);
                $this->assertSame([], $result->approximateFacets, $kind);
            } else {
                $this->assertSame(['size'], $result->approximateFacets, $kind);
                $this->assertSame(50, array_sum($result->facetDistribution['size']), $kind);
            }
        }
    }
}

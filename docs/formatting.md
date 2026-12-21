# Formatting search results

`attributesToHighlight` and `attributesToCrop` add a `_formatted` key to each hit, holding the
listed fields with the matched words marked or cut to an excerpt. The hit's own fields stay the
stored values.

## Highlighting

```php
$result = $index->search('fast sedan', new SearchOptions(
    attributesToHighlight: ['title', 'body'],  // ['*'] for every string field
));

echo $result->hits[0]['_formatted']['title'];  // "<mark>Fast</mark> <mark>sedan</mark> review"
```

`highlightPreTag` and `highlightPostTag` change the tags (`<mark>` / `</mark>`). The last word is
marked as a prefix while `asYouType` is on (`merc` marks "Mercedes"), and words that matched through
a typo, a synonym or the stemmer are marked too.

## Excerpts

```php
$result = $index->search('fast connections', new SearchOptions(
    attributesToCrop: ['body'],  // ['*'] for every string field
    cropLength:       160,       // characters, default 200
));

echo $result->hits[0]['_formatted']['body'];  // "… offers fast broadband connections for …"
```

The excerpt is centred on the matches; `cropMarker` (`…`) marks where the text was cut. A field in
both lists is cropped first, then highlighted.

## Safe HTML

By default `_formatted` is the stored text with the tags inserted, nothing escaped. That is only
safe to print when the stored text is trusted: a `<` or `&` in a document becomes markup, and on a
`stripHtml` index the stored HTML itself is highlighted, so a match inside an attribute gets
wrapped too (`href="/<mark>fast</mark>"`).

`escapeFormatted: true` makes every `_formatted` value safe HTML:

```php
$result = $index->search('fast', new SearchOptions(
    attributesToHighlight: ['title'],
    escapeFormatted:       true,
));

// stored title 'Fast & <Furious>'
echo $result->hits[0]['_formatted']['title'];  // '<mark>Fast</mark> &amp; &lt;Furious&gt;'
```

- The text is escaped; the highlight tags are inserted as given, so they can carry your own markup.
  The crop marker is escaped as text.
- Matching runs on the original text, so `amp` never matches inside the `&amp;` made for a `&`.
- On a `stripHtml` index each value is first converted to its visible text, so the result shows
  words, not escaped tags, and an excerpt never cuts through a tag.

`escapeFormatted` is off by default, matching Meilisearch and Elasticsearch, which also leave
escaping to the caller. Turn it on whenever you print `_formatted` as HTML and the text is not fully
trusted. The other fields of a hit are never escaped.

## When `_formatted` is absent

- Neither option is set.
- The index has no document store: hits are `['id' => n]` stubs with no text.
- `attributesToRetrieve` is `[]`, which skips loading the documents. A list of fields does not:
  a field can be highlighted without being returned.

Fields that are not strings, or not listed, are left out of `_formatted`.

## Outside a search

`$index->highlighter()` and `$index->snippeter()` do the same for any text, with the index's
stemmer:

```php
$hl = $index->highlighter();  // open: '<mark>', close: '</mark>', asYouType: true, escape: false
echo $hl->highlight('fast sedan', $doc['title']);
$fields = $hl->highlightMany('fast sedan', ['title' => $doc['title'], 'body' => $doc['body']]);

$snip = $index->snippeter(windowSize: 300, maxSnippets: 2);  // ellipsis: '…', escape: false
echo $snip->snippet('fast connections', $doc['body']);
$fields = $snip->snippetMany('fast connections', ['body' => $doc['body']]);
```

They mark the query's words as typed, not their typo or synonym matches. With `escape: true` the
input is treated as plain text and the output is safe HTML. Without a match, a snippet is the first
`windowSize` characters.

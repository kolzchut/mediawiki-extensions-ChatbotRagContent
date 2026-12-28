Extension:ChatbotRagContent
==============================

This extension is used to notify an external RAG database of content changes,
and supply an API for retrieval of adapted content for that database.
This extension was written specifically for use in a joint chatbot with RAG project between
Kol-Zchut and Webix, and as such, the data format is probably not universally useful.

[Document update flow by Webix](https://docs.google.com/document/d/1igsU6L2FJpWn6rYBwJfLLXwGUYq0vJpmvh6VZv86cn8/edit#heading=h.g0tflggr4vs3)

## Configuration options
| Name                                     | values                 | Role                                                         |
|------------------------------------------|------------------------|--------------------------------------------------------------|
| $wgChatbotRagContentPingURL              | URL                    | Pinged on every content update                               |
| $wgChatbotRagContentNamespaces           | Array of namespaces    | Which namespaces this extension should work in               |
| $wgChatbotRagContentArticleTypeBlocklist | array of article types | Article types to be ignored                                  |
| $wgChatbotRagContentTitleAllowlist	    | array of titles        | Titles that override namespace and article type restrictions |
| $wgChatbotRagContentPingImmediateRetries | integer                | Extra pingback attempts within a single job run              |
| $wgChatbotRagContentPingImmediateRetryDelay | seconds             | Pause between those in-run attempts                          |
| $wgChatbotRagContentPingRetryDelays      | array of seconds       | Backoff before each queued retry (jittered); its length is the ceiling |
| $wgChatbotRagContentExcludedSelectors    | array of CSS selectors | Elements stripped from the content served to the RAG          |

### $wgChatbotRagContentExcludedSelectors
Elements matching any of these selectors are removed from `content` and
`contentHtml` (`.article-summary` is always extracted into `summary` and
removed separately). See `extension.json` for the default list.

Setting the variable **replaces** the default list, so copy the defaults if you
only want to add to it.

### $wgChatbotRagContentPingURL
The data will be sent as JSON to the specified URL, in the following format:
```json
{
     "page_id": 3,
     "revision_id": 13500,
     "callback_url": "https://example.com/w/rest.php/cbragcontent/v0/page_id/"
}
```
### Delivery and retry

A pingback that is not delivered is not merely late: nothing else re-sends it,
so the page's RAG content stays stale until somebody happens to edit it again.
The job therefore owns its own bounded retry instead of leaving failure to the
job queue, which cannot tell a transient 500 from a permanent 400.

* **Success** — 2xx only. Redirects are not followed, so a 3xx means the
  backend never processed the notification; it is logged as a failed attempt
  (with its `location`) rather than as a delivery.
* **Retriable** — 5xx, 3xx, 403, 404, 408, 425, 429, and any failure with no
  usable HTTP status (DNS, connect timeout, TLS). Anything that cannot be
  positively identified as a rejection counts as retriable. 403 and 404 are in
  this set because, from this endpoint, they are far likelier to be a rolling
  restart or an auth blip than a considered rejection.
* **Terminal** — every other 4xx (400, 413, …). The backend has rejected the
  notification itself, and an identical request can only be rejected again.

A `Retry-After` header on a 429 is not honoured: the retry follows the fixed
ladder below regardless.

A retriable failure is retried at once inside the same run
(`$wgChatbotRagContentPingImmediateRetries`), and then, if it still fails, as a
delayed copy of the job carrying the next attempt number
(`$wgChatbotRagContentPingRetryDelays`).

Each queued delay is spread by ±10% before it is scheduled, so the default
`[300, 1800]` ladder actually fires somewhere in 270–330s and then 1620–1980s.
An outage fails every pingback in the window it lasts; without the spread all
of those retries would re-fire on the same second and arrive at the recovering
backend as one burst.

Queued retries need a job queue that supports delayed jobs; if the push is
refused the job is returned to the queue as failed and the refusal is logged at
`critical`.

Once the ceiling is reached — or immediately, on a terminal status — the job
logs `RAG pingback abandoned` at `critical` on the `ChatbotRagContent` channel,
with `reason` (`retries-exhausted` or `non-retriable-status`), `attempts`,
`status` and the page. That log line is the operator surface for a page that has
permanently dropped out of the RAG index; it is deliberately distinct from the
per-attempt `Pingback to RAG endpoint failed` error, which is expected noise.

## API for content retrieval
The extension provides a MediaWiki REST API endpoint, in this form:
`https://example.com/w/rest.php/cbragcontent/v0/page_id/3`

## Listing RAG-relevant page IDs
`maintenance/GetRelevantPageIds.php` prints the IDs of the pages that belong in
the RAG index, by the same `ChatbotRagContent::isRelevantTitle()` test that
decides whether an edit pings the RAG service. Use it to hand the RAG corpus to
another consumer, or to re-ingest a backlog after an endpoint outage.

Without `--from` it lists every relevant page. With `--from` it lists only the
relevant pages that have a revision inside the window. Page IDs go to
**stdout**, one per line; the window and the counts go to **stderr**, so the
output pipes straight into a re-ingest run.

Run from the MediaWiki root:
```bash
php extensions/WikiRights/ChatbotRagContent/maintenance/GetRelevantPageIds.php [options]
```

| Option              | Description |
|---------------------|-------------|
| `--from`            | Start of the window. Relative shorthand (`-30d`, `-2m`, `-1y`, `-6h`, `-90min`), anything `strtotime()` parses (`"-2 months"`, `2026-06-01`), or a 14-digit MediaWiki timestamp. Without it, every relevant page is listed. |
| `--to`              | End of the window, same formats. Defaults to now. Needs `--from`. |
| `--output`          | `list` (one ID per line, the default) or `json` (one array). |
| `--titles`          | Add the prefixed page title: a tab-separated second column in `list` output, `{"id", "title"}` objects in `json`. `--with-titles` is an alias. |
| `--stats-only`      | Report the candidate and relevant counts without listing any IDs. |

In the shorthand, **`m` means months and `min` means minutes**: `--from=-2m` is
two months, not two minutes.

```bash
# Every relevant page
php extensions/WikiRights/ChatbotRagContent/maintenance/GetRelevantPageIds.php > all.list

# Pages changed in the last 30 days, up to yesterday
php extensions/WikiRights/ChatbotRagContent/maintenance/GetRelevantPageIds.php --from=-30d --to=-1d

# TSV with titles, for review
php extensions/WikiRights/ChatbotRagContent/maintenance/GetRelevantPageIds.php --from=-2m --titles > changed.tsv
```

The candidate query in SQL is deliberately broader than the policy: it drops
redirects, non-wikitext pages, pages outside the RAG namespaces and allowlist,
and pages with `__EXCLUDE_FROM_RAG__`, and every row it returns still goes
through `isRelevantTitle()`. The page language and the ArticleType blocklist
are decided only there.

No bot filter is applied: `isRelevantTitle()` has no notion of who made an
edit, and the pingback fires on any edit. Deleted pages are not listed, since
they have no `page` row.

## Scenarios handled
1. Pages updated
2. New pages created directly in an allowed namespace
3. Pages moved in/out of allowed namespaces
4. Pages that an edit takes into or out of the index, in the page itself or
   through a template: `__EXCLUDE_FROM_RAG__` added or removed, or the article
   type changed to or from a blocklisted one
5. Pages turned into a redirect, or changed from wikitext to another content
   model, and the reverse, also when deleted revisions are restored over a page
6. Pages whose language is changed to or from the wiki's own
7. Pages whose whole history is merged into another page

An edit to a page that is outside the index before and after it is not notified.
For a page that has left the index, the REST route answers 404.

## Magic Words

### __EXCLUDE_FROM_RAG__
If this magic word is present anywhere in a page, the page will be excluded from RAG content and API responses.
This is useful for hiding sensitive or irrelevant pages from the RAG system. To use, simply add `__EXCLUDE_FROM_RAG__`
anywhere in the page's wikitext. This also adds the page to the `Pages excluded from RAG` tracking category (localizable).

**Example:**
```
This page should not be included in RAG.
__EXCLUDE_FROM_RAG__
```

## Changelog

### 0.0.14
- An edit, import or undeletion no longer loses the page's other updates (links,
  categories) when the text of an older revision is missing from storage. The RAG
  service is notified if the page might have been in the index, and a warning on
  the `ChatbotRagContent` channel names the page.

### 0.0.13
- A history merge no longer fails when the text of one of the page's revisions
  is missing from storage. The RAG service is not told about such a merge, and a
  warning on the `ChatbotRagContent` channel names the page.

### 0.0.12
- Merging a page's whole history into another page, which leaves a redirect in
  its place, now notifies the RAG service. It is missed if the merge happens
  in the same second as the article's own last save, null edit or
  `refreshLinks` job.

### 0.0.11
- Changing a page's language to or from the wiki's own now notifies the RAG
  service.
- So does restoring a deleted redirect or non-wikitext revision over an article.
- When a page becomes a redirect and is then quickly taken out of the index in
  another way, it is notified even if MediaWiki handles the second edit first.
  It may still be missed if the redirect is saved in the same second as the
  article's own last save, null edit or `refreshLinks` job, and the next edit is
  then handled first.

### 0.0.10
- An edit that changes the article type from a blocklisted one, turns a page into
  a redirect, or changes its content model away from wikitext now notifies the
  RAG service. Before, the first was noticed at the next edit and the others not
  at all.
- Creating a page that is outside the index from the start is no longer notified.

### 0.0.9
- Removing `__EXCLUDE_FROM_RAG__` from a page now notifies the RAG service.
  Before, the page stayed out of the index until its next edit.
- An edit's notification is queued only after the page's properties are stored,
  so the service cannot fetch the page and be answered by the old switch.

### 0.0.8
- `maintenance/GetRelevantPageIds.php` lists the RAG-relevant page IDs, all of
  them or, with `--from`/`--to`, only those edited in a window. It replaces
  KZChatbot's `listChangedRagPages.php`, so the policy and the script that
  reports it live in one extension.

### 0.0.7
- The list of elements stripped from RAG content is now configurable
  (`$wgChatbotRagContentExcludedSelectors`), and by default includes everything
  marked `.noprint` - which drops the "preferred source" call to action.

### 0.0.6
- A 3xx answer to a pingback is no longer logged as a successful delivery; it
  is retried and, if it persists, reported like any other lasting failure.
- 403 and 404 are now retried rather than abandoning the page at once.

### 0.0.5
- A failed pingback is now retried with a bounded, jittered backoff instead of
  being lost, and a page that can never be delivered is reported at `critical`
  rather than dropping silently out of the RAG index.

### 0.0.4
- Modernized the hook and REST wiring to use explicit service injection instead of service-locator lookups.
- Updated the title relevance checks and integration tests to use the refactored constructors and modern TitleFactory-based calls.



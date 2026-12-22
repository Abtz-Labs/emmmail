# ext-imap / c-client 2007f

## The connection probe
`imap_open()` blocks forever on an unreachable host and segfaults PHP at shutdown. c-client
ignores `default_socket_timeout` for TCP connect, so no ini setting helps. Hence the bounded
5s `stream_socket_client` probe in `MailImap::__construct`.

It costs an extra handshake (~40ms) and renders identically. **Do not remove it** without a
live test against an unreachable host — there is no other way to bound that connect.

The constructor takes an optional **mailbox**. Given one, the open is `LOGIN` + `SELECT` and
`selectFolder()` is then free; the half-open costs `NOOP` + `SELECT` on the first select. A
mailbox the server refuses falls back to the half-open, because `imap_for_session()` logs the
user out on a failed connection and a bad `?folder=` must read as "not found", not as that.
The memo is set only when `imap_errors()` is empty after the open (same trap as `imap_reopen`).

## Reading one message
- **`imap_fetchstructure()` before `imap_headerinfo()`.** c-client then puts BODYSTRUCTURE in
  the envelope FETCH. The other order is one command more. Pinned by `tests/imap.php`.
- `getEmailByUid($uid, $allParts)`: `false` walks the fetched structure and fetches **one** text
  part (HTML preferred) — what the reader shows. The default fetches every alternative, which
  reply/forward and draft editing want for the plain text. Measured on multipart/alternative:
  `UID FETCH n UID`, one envelope+structure FETCH, one `BODY.PEEK[k]` — 3 commands.
- c-client **caches fetched sections per connection**, so a test that counts body fetches after
  an earlier read on the same connection sees fewer than the code asks for.

## Bodies are cached, encrypted (schema v5)
`message_bodies` holds the JSON message array under `sodium_crypto_secretbox`, key from
`body_key_derive($password, $accountKey)` at login (`sodium_crypto_pwhash`, Argon2id,
interactive limits, salt from the bound account identity), kept in `$_SESSION['body_key']`
through `session_encrypt()`. Legacy bodies sealed under the bare-email key are dropped when
rows are claimed onto the bound account.
No sodium → `body_cache_key()` is null → no cache, never a plain one. A wrong key is a miss.

- **The stored copy is the decoded raw message**, not the sanitized output: `sanitize_html` and
  the remote-image policy run at render exactly as for a live fetch.
- `message_read_through($getImap, …)` is the one reader: hit → no factory call; miss → fetch,
  `body_cache_put`, return. `handle_read`, `handle_thread` (newest member) and the reply/forward
  forms go through it. Draft editing does not: it needs the server's plain text.
- `body_cache_put` refuses a blob over `BODY_CACHE_MAX_BYTES` and trims to `BODY_CACHE_MAX_ROWS`
  / `BODY_CACHE_MAX_TOTAL` per user, oldest `fetched_at` first. A body row **dies with its
  header row**: `db_delete_messages()` cascades, so the UIDVALIDITY purge, `cache_apply_move()`
  and Clear local cache all clear bodies.
- **The poll prefetches** the newest `SYNC_BODY_PREFETCH` rows of `$new` in `sync_folder()` when
  `opts['prefetch'] > 0` and `opts['body_key']` is set. The render-path cold sync passes neither,
  like `backfill => 0`. Not counted in `changed`. `handle_sync` reads the key **before**
  `session_write_close()`.
- The `\Seen` STORE on a cache hit is skipped when the cached row already says read, else sent
  after the response (`fastcgi_finish_request()` where available), with `redirectOnFail` off:
  a redirect into a sent response is a header error.

## A conversation fetches one body
`handle_thread()` reads only the **newest** member (the one `view_thread()` opens). Other members
come from the body cache when there, else render as a summary from their header row with
`data-lazy="?page=read&uid=…&folder=…&ajax=1"`, which `handle_read` answers as a partial
(action bar + body). Ten members used to cost 37 commands; it is now one read.

## Search
- `imap_search` returns **`false` for "no matches"**, indistinguishable from a failure.
  Normalising it to `[]` inside a reconcile is a mass delete. It must be `?array`.
- `imap_search('ALL')` is resolved **locally** with ⌈N/1000⌉ FETCHes. `'UNDELETED'` goes
  server-side as 1 command. The criteria parser has no `UID`/`NOT`/`OR`/`HEADER`.

## Status and reopen
- `imap_status` degrades to `EXAMINE` on pre-rev1 servers, and `EXAMINE` *strips*
  uidnext/uidvalidity. Read via `property_exists()`, never `?? 0`.
- **`imap_reopen()` returns TRUE when the server answers NO to SELECT**, leaving the stream
  with no mailbox selected. `imap_errors()` catches that at zero round-trip cost.
- `imap_errors()` must be **drained** after a failed CREATE/DELETE, or c-client's queued
  error is dumped at PHP shutdown against whatever ran last.

## QUOTA
`imap_get_quotaroot($conn, 'INBOX')` is the one provider-neutral storage source: RFC 2087
`GETQUOTAROOT`. c-client gates it on the server's QUOTA capability, so a server without
it gets **no command** but still queues `Quota not available on this IMAP server`; drain
`imap_errors()` after the call or PHP prints it at shutdown. The connection may be
half-open with no mailbox selected, and the mailbox argument is sent verbatim (no server
prefix).

- The response is in **1024-octet units**, not bytes. Multiply by 1024.
- ext-imap returns a nested `STORAGE => ['usage','limit']` plus flat `usage`/`limit`
  siblings. Only the nested array is authoritative; `MESSAGE` is a message-count quota,
  not storage.
- `limit <= 0` means no limit, not zero bytes. An OK with no quota data yields `[]`.
- Gmail advertises QUOTA. iCloud, Outlook and Yahoo do not.
- Capability is latched per connection from the greeting, not re-read per command.

## Batching
**No CONDSTORE/QRESYNC. No batched BODYSTRUCTURE API** — but c-client's lookahead *does* batch
it, if the structures are requested ASCENDING and BEFORE the envelopes. That was the single
biggest performance win in the project (21 commands/page -> 1).

A bulk action is **one IMAP command for the whole batch**, not N. c-client takes a
comma-joined UID list, so `markManyAsRead()` is one `UID STORE`, and `moveManyToFolder()`
is one `COPY` + one `UID STORE` + one expunge wipe — still three round trips for 200
messages. Two traps, both pinned by the `tests/imap.php` traces:

- **No MOVE.** c-client 2007f has no `imap_mail_move`, so a batch move is
  COPY-then-wipe. The wipe is `imap_delete` + `imap_expunge` per the target folder,
  which c-client's move helper does in one loop. Never issue that wipe for an
  **empty** UID list: it is a mass-delete primitive with nothing to delete.
- **`imap_setflag_full` with a UID list needs `ST_UID`.** Without the flag the
  comma-joined numbers are read as sequence numbers, and on a folder whose UIDs
  differ from its sequence numbers the batch marks the wrong messages.

The four batch methods return **`int`, not `bool`** (`markManyAsRead`,
`deleteManyByUid`, `moveManyToTrash`, `moveManyToFolder`). The count is the answer:
the client removes exactly the rows the server moved, and a short count is
treated as a refusal. A `bool` here is a different contract, not a weaker truth
value — `if ($count > 0)` against `true` compares against 0 and skips every cache
write, so the list keeps rendering rows the server already moved. Test-guarded by
return type.

**200 cache writes per request is the new cost.** `cache_mark_read` is one
prepared UPDATE per UID plus a counter bump when the flag flips, and it is not
covered by the "budget your round trips" rule above: it is local SQLite, not
IMAP. The two `cache_invalidate_folder()` calls stay *outside* the loop.

## Round trips
No pipelining: every `imap_*` call is one synchronous round trip. Budget them.

## References rides the overview FETCH
`imap_fetch_overview()` returns `message_id`, `in_reply_to` **and** `references`. `References`
is not in the ENVELOPE, but c-client requests `BODY.PEEK[HEADER.FIELDS (… References)]` in the
**same FETCH** as the envelope, so reading it adds no command. Verified against the real
extension: a page costs exactly one command. `overviewRange()` and `fetchOverviews()` export
all three.

The trap is the test stub, not the wire: `tests/_imap_stub.php` answered any `BODY[…]` section
with a body string, so `references` came back empty. It answers a `HEADER.FIELDS` section with a
real `References:` line now, keyed by `references_map` per uid. A stub that does not answer it
makes the feature look absent, never broken.

## Per-message rules
- Body fetches need `FT_PEEK`, or reading/downloading marks the message read.
- Deletes go by **UID**, never sequence number, and must check `selectFolder()`.
- `imap_msgno()` **throws** a `ValueError` for a uid below 1 on PHP 8; `@` does not stop it.
  `getEmailByUid()`, `getAttachmentByUid()` and `moveToFolder()` refuse those, because a
  `?uid=-1` request reaches them (the handlers check only `!$uid`).

## `\Noselect`
`\Noselect` mailboxes are hierarchy nodes; STATUS and SELECT both fail on them.
`folder_list_for()` filters them on the read path, but `getFolders()` must still return them,
because special-folder detection needs to see the tree.

## Sync and reconcile
- **`SYNC_FULL_INTERVAL_SECONDS` (300) must stay several poll periods long.** At 60 it equalled
  `SYNC_CLIENT_MIN_PERIOD`, so the STATUS-only path (2 commands) never won and every poll paid
  `SELECT` + five `UID SEARCH`. STATUS already carries MESSAGES, UIDNEXT and UNSEEN, so
  arrivals, expunges and reads elsewhere are caught without the reconcile; only `\Flagged` /
  `\Answered` changes from another client wait for it. Unit-guarded.
- `db_set_message_flags()` is one autocommit per row; `sync_folder()` wraps the batch in a
  transaction. `db_open()` sets `PRAGMA synchronous=NORMAL` (safe under WAL).
- Sync invariant: `count(UNDELETED) + count(DELETED) === MESSAGES`. Guards: an unknown set
  deletes nothing; a count mismatch refuses; a large delta is capped at `max(50, 20%)`.
- **"No cached rows" is not "nothing cached."** Cold is
  `$state === null || ($cached === 0 && $state['total'] > 0)`. The live fallback is gated on
  `!$knownEmpty`, because a *missing* state row means the total is unknown and must go live.
  That is what stops a failed STATUS from showing an empty mailbox.
- Write `folder_state` from the **opening** STATUS, never from `max(uid)+1` of what was
  fetched: an arrival between STATUS and FETCH would be recorded as already-seen and lost.
  RFC 3501 §6.3.10 also warns that STATUS on the *selected* mailbox is not useful.
- `?page=sync` is throttled before connecting. `cache_invalidate_folder()` /
  `cache_apply_move()` run on every mutation.
- `folder_view_data()` takes an IMAP **factory**, not a connection, so nothing connects
  unless the cache cannot answer the page.
- **Page 1 is answered from any cached rows.** A partial cache (one message short after a
  move) used to fetch a live page on every visit, so going back from a message could wait on
  the server with rows already on hand. Deeper pages keep the full-window rule, where a short
  page would be a hole in the list.

## Folder counts
**Sidebar counters live in `folder_counts`, never in `folder_state`.** `sync_decide()` compares
`folder_state.unseen`, so a sweep or a +/-1 written there makes a changed folder look
unchanged. A `folder_state` row for a never-synced folder also reads as "known empty".

- `sync_folder()` writes the open folder's counts from its STATUS.
- `counts_sweep()` STATUSes the others (60s per folder) on the sync's shared lazy connection.
- `cache_mark_read()` bumps a counter only when the cached flag actually flips.
- The Drafts badge is the total, because drafts are `\Seen`.
- `folder_view_data()` reads them back as `behind`: a counter row with `checked_at` after the
  folder's `last_sync_ts` that disagrees with `folder_state` means the server moved on since
  the rows were cached. `db_bump_folder_unseen()` leaves `checked_at` alone, so a read in the
  app is no evidence. `behind` only flags the chip; it never connects on render.
- `cache_list_rev()` fingerprints a folder's cached rows (count, uid sums, uid-weighted flag
  sums, crc32). One aggregate over the folder's rows, no schema change. It is what the client
  compares, since `changed` cannot see another request's writes.

## The folder list cache has two readers, and only one honours the TTL

`db_get_folder_list()` takes the TTL per call, so the split is visible in the callers:

- **`folder_list_for()`** — applies `FOLDER_LIST_TTL_SECONDS`, re-LISTs on a miss,
  writes the result back. Since the cache-first change the listings call it only when
  nothing is cached at all; the stale-list refresh moved to `handle_sync()`, which
  re-LISTs past the TTL **only on a connection the sync already opened** (a throttled
  poll costs no login just to refresh chrome).
- **`cached_folder_list()`** — every render path: the folder listings, search, the
  sidebar on the compose and settings pages, the reader's Move picker,
  `<body data-kb-map>`, onboarding detection (`detect_folder_map()` resolves roles from
  it before connecting) and the onboarding dialog. Passes an unbounded TTL and **never
  connects**.

That second reader used to apply the TTL too, which was the bug: a page with no
connection behind it turned "the cache is 16 minutes old" into "there are no folders".
The sidebar rendered a bare heading over an empty `<ul>`, and `kb_folder_map()` returned
`[]`, so `render_page()` dropped `data-kb-map` and every `g X` toasted `No such folder.`

**Stale beats empty.** Chrome needs *a* folder list, not a fresh one. A folder created
from another client appears after the next poll that actually syncs, which is where the
connection already is. `view_sidebar()` says `Folders are unavailable` when the list really is
empty, so a genuine miss reads as a condition rather than as a broken page.

## Never cache an empty LIST, and never cache a broken one

`cache_refresh_folder_list()` must not store an empty result — one failed round trip
would blank the sidebar for the whole TTL.

`db_set_folder_list()` must also refuse a payload `json_encode()` returns `false` for,
which is what a non-UTF-8 folder name produces. Bound unchecked, that `false` was stored
as `''`, `json_decode('')` is `null`, and every read missed for ever: a silent failure no
refresh could clear. `JSON_INVALID_UTF8_SUBSTITUTE` is **not** the fix — a substituted
name is a name that cannot be SELECTed, so it trades a loud miss for a quiet wrong folder.

Known gap: a server that really does send a non-UTF-8 folder name makes every write
fail, so the listings re-LIST on each visit and the sidebar stays empty. Honest, but not
fixed.

## Folder ordering
`MailImap::classifyFolder()` ranks Inbox 1, Drafts 2, Sent 3, Archive 4 (group `primary`),
Trash 5. `view_sidebar()` draws the divider purely on a group change, so putting Archive in
`primary` is what places it after Spam and above the separator. The folder list is cached for
`FOLDER_LIST_TTL_SECONDS` (15 min) **with** the `group` key — without it an open session
keeps the old order until the cache expires.

Known gap: `findTrashFolderIn()`/`matchSpecialFolder()` still does not recognise a nested
`INBOX.Deleted Items` as Trash. The destructive gates (`folder_empty_check()`,
`handle_delete()`, `delete_is_permanent()`) instead use exact final-segment matching
(`MailImap::isExactTrashFolder()`/`isExactJunkFolder()` — mapped full name or exact final
path segment), so `Work/Trash-2024` and `NotSpam` are never emptied or hard-deleted and a
nested `INBOX.Deleted Items` is recognised by them. The cost of the remaining gap rose with
bulk delete: `moveManyToTrash()` falls back to a **hard delete** when `findTrashFolder()`
returns null, so one unrecognised Trash mailbox still means up to 200 messages gone with no
undo.

The confirm copy no longer hides that. `MailImap::findTrashFolderIn($folders, $map)`
is the single resolver: `findTrashFolder()` calls it with the live list, and the
delete copy calls it with the list the render path already holds. `delete_is_permanent()`
is `isTrashFolder($folder) || findTrashFolderIn(...) === null`, so the copy warns
"permanently" in exactly the two cases the handler hard-deletes. An empty or missing
list also warns: nothing proves a Trash exists. Only the detection remains unfixed.

## Worker sync and the lease

The optional worker (`apiSync` / `php index.php worker`, scope `sync`) reuses
`sync_request()` exactly like the poll — same throttles, same invariants — for INBOX +
Sent + counts sweep, writing cache under the token's bound `account_key` even when the
identity username differs. Body prefetch happens only when the token seals the real body
key. A per-account lease (`api_sync_leases`, conditional upsert, expiry takeover) keeps
worker and UI poll from reconciling concurrently: whoever loses answers from cache
(`sync_skipped_result()`, reason `worker-syncing`). Every holder releases in a `finally`
— a throw mid-sync must not block the other side until the lease ages out — and a forced
poll the lease skipped labels the chip "Syncing in background" instead of the old time.
Two tabs of one account now also take turns, which is fine: one sync per account is the
point.

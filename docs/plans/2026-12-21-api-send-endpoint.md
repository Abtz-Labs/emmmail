---
status: in progress
---

# Scoped API tokens, worker sync and assistant API

## Why

External automation (a monthly fixed-value client invoice, an optional
background sync worker, an assistant checking mail) needs to act on a mailbox
without a browser session. Emmmail's design invariant stands: **the server
stores no usable authentication data**. The mail password lives only in the
encrypted session; the cookie keeps the session. An earlier local design read
an identity password from server environment — rejected by the operator and
removed. Nothing here is deployed.

The UX follows the pattern users of Tasssks already know — tokens generated in
Settings, shown once, listed with last-used, revocable, Bearer auth with no
session or CSRF, cron examples — with Tasssks' known weaknesses fixed:
tokens are scoped and expiring (not full-access forever), creation requires
password re-authentication, and cron/worker tokens travel in the
`Authorization` header or CLI env/stdin, never in a URL query string.

## Token model

- Created and revoked only from an authenticated session in Settings
  (POST + CSRF + current-password re-auth for every creation, since every
  token seals a credential). Shown exactly once.
- Format `emm_<id>_<secret>`: lookup by id, SHA-256 hash-compare of the
  secret in constant time. The server stores the hash, never the secret.
- The mail credential (session password, or a separately entered provider
  identity username/password validated against IMAP before sealing) is
  encrypted under a key derived from the token secret itself
  (`sodium_crypto_pwhash` Argon2id + secretbox, the body-cache family).
  The server holds ciphertext only; the token is both the capability and
  the decryption key. The optional body-cache key is sealed the same way.
- Bound at creation to the session's `account_key`, mail username and
  IMAP/SMTP host/port/encryption from the session config — never derived
  from the email domain. Cache writes always use the bound account key,
  even when the identity username differs.
- Scopes with per-scope constraints (JSON). One token per scope is the
  recommended shape and the Settings copy says so; several scopes on one
  token only when the user explicitly ticks them. Expiry is mandatory
  (30–365 days). Revoke and expiry are immediate; last-used is listed.
- Audit log: token id, action, timestamp, result code. Never content,
  subjects, recipients or secrets. Per-token rate limits; auth failures
  throttle per IP apart from login attempts.
- Honest tradeoff, documented in README/security knowledge: token + database
  together decrypt the sealed identity password. Use a service-limited,
  revocable provider identity per token, short-ish expiry, one scope each.

## Scopes and routes

All routes are Bearer-authenticated, session-free, CSRF-free (the token is
not ambient), JSON, `no-store`, generic errors. Unknown JSON fields are
refused. A token without the route's scope gets `403 scope_denied` only
after the token itself validates; invalid/expired/revoked is a generic 401.

- `send:invoice` — `POST ?page=apiSend`. Fixed From (account or a configured
  send-as identity), recipient allowlist, no Cc/Bcc, single PDF attachment
  (magic + `%%EOF`, size cap), daily cap, idempotency key stamped as
  `X-Emmmail-Idempotency-Key`, Sent duplicate search + ledger claim before
  SMTP, `unknown` outcome burns the key. Credential decrypted in memory
  from the token; nothing credential-shaped in server environment.
- `sync` — `POST ?page=apiSync`. Optional worker add-on, never default:
  the user activates it with their own crontab/scheduler. Reuses
  `sync_request()` for INBOX + Sent + counts sweep from the cached folder
  list, body prefetch only when the token carries the body key, answers
  counts/status only — no message content. A per-account sync lease stops
  the UI poll and a worker reconciling concurrently; the poll that loses
  the lease answers from cache. Existing sync throttles apply; `force`
  only within the token's constraints.
- `read` — `GET ?page=apiRead&action=folders|list|search|message`.
  Cache-first with freshness metadata (`last_sync_ts`, `stale`, `source`);
  live refresh/search/fetch only when the token's constraints allow it and
  labelled `source: live` in the response. Message bodies return as text
  (plus attachment metadata); raw HTML is not returned. Reading never marks
  a message read (`FT_PEEK` / cache only).
- `read:attachments` — `GET ?page=apiRead&action=attachment`, separate
  scope, base64 JSON, size-capped. Separate because attachment bytes are
  the highest-value exfiltration path.
- `organize` — `POST ?page=apiOrganize`: mark read/unread, archive, move
  to an existing folder. No delete, no spam, no empty-folder: destructive
  actions stay in the UI. Reuses the batch IMAP + cache functions.
- `draft` — `POST ?page=apiDraft`: append a Markdown draft to Drafts with
  a required idempotency key checked against Drafts before appending.
  No attachments in this scope yet.

## Worker (optional add-on)

No daemon, nothing on by default. Two activation shapes, both documented
with crontab examples in README:

- CLI: `php index.php worker [--token-env=NAME | --token-stdin] [--force]`
  runs one sync pass and exits with a meaningful code. The token comes from
  an environment variable or stdin, never argv.
- HTTP: cron `curl` to `?page=apiSync` with the token in the
  `Authorization` header from a 0600 file/environment.

Same-host caveat, documented: a token file beside the database weakens the
separation (one host compromise yields both halves); an external scheduler
holding the token is stronger.

## Cache-first UI

With a worker keeping the cache warm, the UI prefers cache over live
IMAP/SMTP checks as much as possible:

- Listing: already cache-first; the folder list no longer re-LISTs on
  render when a cached list exists, however stale (stale beats a login
  handshake; sync/worker refreshes it). Cold cache still syncs live.
- Search: local cache first and labelled; a local miss no longer falls
  through to a live server search unasked — the server search is offered
  explicitly (`server=1`), as it already was when local search hit.
- Settings: no IMAP connection for quota/detection on a plain render;
  storage shows the cache estimate with an explicit refresh. Folder-map
  detection still connects when no map is saved (first-run setup), because
  there is no cache to answer from.
- Reader/thread: already cache-first (body cache, lazy members); the
  `\Seen` store stays live and after the response, because the flag is a
  server-side fact other clients read.
- Mutations, send, draft edit, attachment download stay live: they change
  or fetch server state the cache cannot authoritatively answer for.

## Status

Implemented locally, not verified live. Full suite 4010 passed / 0 failed /
3 skipped (baseline 3927/0/3) with an ext-imap constants shim outside the
tree — this VM has no ext-imap, so no live send/read/sync against a real
mailbox has been verified, and no browser pass of the Settings card has
been done. Local HTTP smoke with a placeholder database/token covered:
401 without/with a bad token, cache folders/list with freshness, 403
scope denial both ways, query-string token refused, sync answering
`mail_unavailable` against a dead endpoint; CLI worker exit codes 2/3/5.
Not pushed, no PR, not deployed. Remaining operator steps after review:
PR approval, OpenCode review/merge, deploy, create provider identities,
create tokens in Settings, enter each token into the caller's secure
store, first live test with a throwaway key/address.

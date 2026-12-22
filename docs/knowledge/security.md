# Security

## The CSP is not a script barrier
It reads `script-src 'self' 'unsafe-inline'`, because `render_page` emits an inline
`<script>` (the theme bootstrap, the onboarding trigger). A nonce would be a real barrier.
**Treat inline script in the main DOM as trusted-adjacent, not as safe**, and never treat the
CSP as the reason something is OK. The same header carries `frame-ancestors 'none'`,
`base-uri 'self'`, `form-action 'self'` and `object-src 'none'`. Authenticated HTML, JSON
answers and attachment downloads send `Cache-Control: no-store`; static assets stay
publicly cacheable.

## The read iframe
The message body renders in an iframe with
`sandbox="allow-same-origin allow-popups allow-popups-to-escape-sandbox"` and **NO
`allow-scripts`**.

- Links open in a new tab. `sanitize_html()` drops the sender's `target`/`rel` and keeps an
  `href` only through a positive allowlist: `https?://`, `mailto:`, `tel:` and `#…`, checked
  on the canonical form (leading C0/space stripped, tab/CR/LF removed — as browsers parse
  it). The canonical URL is what is emitted, so a tab-split `ht&#9;tps:` becomes a real
  `https://` link and gets `target="_blank" rel="noopener noreferrer"`. Relative/absolute
  app routes, `//host` and backslash spellings, and every other scheme are dropped (link
  text stays). This is **load-bearing**: the popup escapes the sandbox, so a target on a
  relative or script URL would open an unsandboxed window on the app origin. `mailto:`,
  `tel:` and anchors keep in-frame behaviour.

- `sandbox=""` gives an opaque origin, so `contentWindow.document` *throws* in the parent.
  That is why `allow-same-origin` is required for the height measurement.
- That combination is only safe while `allow-scripts` stays off. There is a **source-level
  test** for that, because no runtime test would notice its absence.
- Height = `max(body, documentElement) + 30`, measured in try/catch, refitted by a
  `ResizeObserver`.
- `overflow:hidden` is set **from JS after a successful measure, never in CSS**. In CSS it
  truncates the body when the measurement fails.

## sanitize_css()
CSS is allowed in mail *because of* the iframe above. `sanitize_css()` still cuts:

- `<`, and comments **before** token matching, so `expr/*x*/ession()` cannot reassemble;
- `@import`, `@charset`, `@namespace`;
- declarations with `expression`, `behavior` or `binding`;
- `javascript:`, `vbscript:`, `data:`.

`>` is deliberately **kept**: it is the child combinator. Consequence: inline base64 images
do not render, consistent with the `img src` channel.

## sanitize_html()
It must **recurse into a disallowed element's children before unwrapping**. Without that, a
`<font>` wrapper smuggled `<script>`, `javascript:` and `target` through. `$dropEntirely`
drops a subtree whole.

## Remote images
Off by default. `images_allowed()` whitelists one **exact** address per line. Two channels,
one gate: the `src`/`background=` attribute and CSS image functions. While blocking, the rule
is positive: only a `cid:` inline part (no request) may stay. Backslash spellings,
protocol-relative and relative references (`?page=logout`) are dropped; remote ones are
parked on `data-blocked-src` with `width`/`height` intact, so the layout does not jump, and
counted for the reader CTA. Relative/other references are dropped uncounted so the CTA never
offers to fire an app GET. CSS `url()`, `image-set()`/`-webkit-image-set()`, `cross-fade()`
and `image()` are stripped while blocking, and names/schemes are compared after CSS
unescaping so `\75rl(...)` / `\69mage-set(...)` / `@\69mport` do not slip past. The
`auto_show_images` setting ORs in on top of the `show_remote_images` toggle.

**Assertion trap:** `data-blocked-src="https://x"` *contains* `src="https://x"`, so a test
asserting on `src="https://x"` passes against a blocked image. Assert on `' src="'`, with the
leading space.

## Gates are server-side
Protected folders are enforced by pure gates (`folder_create_check`, `folder_delete_check` ->
`ok|protected|invalid`) **before any connection is opened**. Hiding a button is presentation,
not a control. `folder_move_check()` also builds `move_target_options()`, so the picker can
never offer a move the server will refuse. `folder_empty_check()` is the only thing between a
stray folder name and total loss, and `emptyFolder()` deletes by SEQUENCE NUMBER. It accepts
only an exact resolved Trash/Junk (mapped full name or exact final segment, via
`isExactTrashFolder()`/`isExactJunkFolder()`) and refuses unsafe names; the substring
classifiers are for non-destructive classification only. `MailImap::fullPath()` rejects an
unsafe folder name centrally, and `imap_search_query_clean()` strips quotes, backslashes and
control characters before the search query reaches `TEXT "..."`.

## Addresses compare case-insensitively
RFC 5321 says the local part is case-sensitive. Honouring that puts the user back in their own
reply-all, because their own address is on every message they receive. Compare
case-insensitively and count *other* recipients, not raw ones.

**The send-as list follows the same rule.** `identity_for_message()` and
`reply_all_recipients()` compare every own identity case-insensitively. The posted `from` is
resolved against the stored list (`identity_resolve()`); only a configured address can reach
`From:` or `MAIL FROM`. `smtp_send()` validates the envelope sender again.

## Bcc is never a header in transit
`smtp_raw_with_bcc()` folds Bcc onto the already-built bytes for the Sent copy only.
Rebuilding the message would change the Message-ID and the MIME boundaries. The same rule
applies to any "second copy" of a message.

## Session and login
The password lives only in the session, encrypted with libsodium secretbox. The key is
server-global (`EMMMAIL_ENCRYPTION_KEY`), not session-scoped; sign-in is refused while it is
the public built-in default, unless `EMMMAIL_DEBUG=1` or under test. Without libsodium,
sign-in is refused before any IMAP connection and session values fail closed (`session_encrypt()`/`session_decrypt()` never fall back to base64 plaintext). One CSRF token per
request, shared by all forms (`csrf_page_token()`). A successful login runs
`login_session_reset()` first: clears pre-auth session state, regenerates the id and mints a
fresh CSRF token before any auth field is set. The login page is a preset dropdown only
— never auto-detect, and never derive the server from the email domain. `login_attempts`
throttles per IP and per normalized account. `client_ip()` trusts `REMOTE_ADDR` unless the
peer matches `EMMMAIL_TRUSTED_PROXIES` (IPs/CIDRs, fail-closed); then `X-Forwarded-For` is
walked right-to-left to the first untrusted hop, and `Client-IP` is never read. Test suites
refuse non-CLI SAPIs, and `.htaccess` blocks DB sidecars, tests, docs and dotfiles.

**Custom mail hosts are fenced.** Presets and the server lock are operator-chosen
and exempt; custom fields and the domain-derived fallback must resolve only to public
addresses on IMAP 993/143 or SMTP 587/465/25, unless `EMMMAIL_ALLOW_PRIVATE_MAIL_HOSTS=1`.
Every resolved answer must be public (mixed answers refuse), and the check runs before any
connection. Login failures show one generic message with host/errno/banner only in the server
log, so the pre-auth form is not a port-scan oracle.

**Transport encryption fails closed.** IMAP encryption is allowlisted to `ssl|tls` (and
`notls` only with `EMMMAIL_ALLOW_PLAINTEXT=1`), SMTP to `tls|ssl`; anything else falls back
to the secure default, enforced in `resolve_mail_config()` and again in `MailImap`/
`smtp_connect()`. SMTP `tls` requires STARTTLS and a successful EHLO after TLS before AUTH;
SMTP `ssl` uses implicit TLS (`ssl://`).

Logout is **POST + CSRF**: a GET `?page=logout` redirects without destroying the session, and
internal IMAP failures call `destroy_session()` server-side instead of redirecting to GET
logout. Opt-in HTTPS: `EMMMAIL_FORCE_HTTPS=1` 308-redirects plain HTTP before any session
cookie (host validated, no open redirect) and marks the cookie `Secure`;
`X-Forwarded-Proto` is trusted only from `EMMMAIL_TRUSTED_PROXIES` (the same IP/CIDR matcher
as `client_ip()`).

**Local data is bound to the authenticating server.** Every table is keyed by
`account_key(email, imap_host, imap_port)` (`current_user()`), never by the bare email;
`current_email()` is only for display, From and the IMAP/SMTP username. A bare-email
identity proves nothing because anyone can run an IMAP server accepting any password for a
victim's address. Legacy bare-email rows are claimed only by a locked/preset server whose
stored host:port matches, and only before the bound identity has settings of its own.

## Cached bodies are ciphertext
Message bodies in `message_bodies` are secretbox'd under a key derived from the **mail
password** at login (`body_key_derive`), not under the server key: the server key protects a
copied session file, this one protects a copied database. The key exists only in a live
session, so after logout the rows are opaque, and a password change makes them misses. The
stored JSON is the *unsanitized* decoded message; the sanitizer and the iframe sandbox apply
at render as always, so the cache adds no new HTML surface. Attachments are never stored.
**Never add a plain fallback**: no sodium means no body cache (`body_cache_key()` is null).
Settings says how many bodies are held, and Clear local cache removes them.

## The stylesheet and the script are routes
`?page=asset&k=css|js&v=<hash>` serves `css_inline()` (without its `<style>` wrapper) and
`js_inline()` with `Cache-Control: immutable`; `render_page()` links them. No login — the
login page needs both. The CSP's `script-src 'self'` covers them; `'unsafe-inline'` stays
for the theme-flash and onboarding snippets. The js suite still reads `js_inline()` directly.

The operator can lock the server from the environment: `EMMMAIL_PROVIDER`, or the
`EMMMAIL_IMAP_HOST`/`EMMMAIL_SMTP_HOST` pair, or `EMMMAIL_MAIL_SERVER`. A locked deployment
renders no dropdown, and `handle_login()` ignores the posted preset and custom fields. A
lock that cannot be resolved **fails closed**: `server_lock()` stays locked with no config,
and every sign-in is refused. `EMMMAIL_ALLOWED_DOMAINS` is matched exactly on the part after
the last `@`, and `view_login()` shows the first one as the email placeholder.
`login_gate()` runs both refusals **before the rate limiter and before any
`MailImap`**, and a source-order test guards that.

`detect_post_overflow()` and `parse_php_size()` run **before** `csrf_verify()` in
`handle_save_draft` and `handle_send`: past `post_max_size` PHP empties `$_POST`/`$_FILES`, so
without the early check the user sees "Security token invalid." instead of "Message too
large".

## API tokens seal their credential; the server stores no usable auth

The token routes (`api_routes()`: `apiSend` today) are the routes with no session and no
CSRF: a Bearer token is the credential and it is not ambient. The bootstrap reads that one
list to skip `session_start()` and the CSRF mint, so adding a route is one edit. The UX
mirrors Tasssks (generate in Settings, shown once, listed with last-used, revocable) with
its weaknesses fixed: tokens are scoped and expiring (the one exception is the explicit
*Never expire* choice, `expiry_days = 'never'`, stored as `expires_at = 0` and read only
through `api_token_is_expired()`; a missing or zero expiry is still refused), creation requires password re-auth
(compared `hash_equals()` against the session copy; failures throttle in `api_attempts`
kind `token_create`, never `login_attempts`, so guessing cannot lock sign-in), and a token
never travels in a URL.

**The invariant:** a token row holds the secret's SHA-256 hash and the mail credential
encrypted under a key derived from the secret itself — keyed BLAKE2b
(`sodium_crypto_generichash`, secret as key, token id in the message, so rows cannot be
swapped). No password KDF: the secret is 256 random bits, and Argon2id would cost 64 MiB
per request for no strength. The key is never the stored (unkeyed) hash. The server alone
decrypts nothing. **Token + database together decrypt the identity password** — that
sentence belongs in every doc surface, with its mitigations: service-limited revocable
provider identity per token, one token per scope, short-ish expiry, revoke wipes the
ciphertext. Delete (`db_api_token_delete()`) removes only a revoked or really expired row, on
its own account, so a live token is always revoked first; `api_audit_log` and `api_send_log`
keep their rows (incident history, and the idempotency guard against a replayed send).
Invalid/expired/revoked/deleted are one generic 401; only a proven token lacking the
scope gets 403. Auth failures throttle per `client_ip()` in `api_attempts`, apart from
`login_attempts`. The audit log records token/action/result only. Creation validates an
entered identity against IMAP (and SMTP for send) with hosts from the session config, never
from the form; the identity must belong to the same mailbox, which the server cannot prove.

**Scope lives in the token, never in the request.** Fixed From, recipient allowlist,
unknown JSON fields refused (cc/bcc/from are exactly the scope send does not have), PDF
only by magic + `%%EOF`, daily cap per token.

**Idempotency ordering is load-bearing:** IMAP connect, the Sent duplicate check, then the
`api_send_log` claim (per account + key), then SMTP. `smtp_send()`'s `$stage` out-param
marks the DATA terminator: failure after it with no verdict is `unknown` and burns the key
(`409 outcome_unknown`, manual resolution) because a retry could duplicate an invoice; an
explicit rejection is `failed` and may retry. SMTP success with a failed Sent append still
answers 200 with `filed_in_sent: false` — never invite a retry of a delivered message.

**A TEXT hit is a candidate, never proof.** c-client has no `HEADER` search key, so the
Sent check searches `TEXT "<key>"` — a substring match over headers *and* body. Key
`261221#1` matches a message stamped `261221#10`, and any mail that mentions the invoice
number. Treated as proof, that answered `already_sent` and wrote `sent` into the ledger for
an invoice that never went out — and automation reads `already_sent` as success.
`api_folder_has_idempotency_key()` fetches each candidate's header (`rawHeaderByUid()`,
newest 50) and compares `X-Emmmail-Idempotency-Key` exactly; anything short of an exact
match falls back to the ledger, which stays the primary guard.

## The sync and assistant scopes

`sync`, `read`, `read:organize`, `read:attachments`, `draft` join `send:invoice` in
`api_scopes()`, and their routes join `api_routes()`. The same rules hold, plus:

- **Every `read:*` scope requires `read`** at creation (`read:organize` was plain `organize`
  until it was renamed before any token existed, so there is no migration). The Settings form
  ticks `read` with either and unticks both with it. The constraint key and the rate-limit
  bucket are still named `organize`.

- **`read` is mailbox-content access**; `read:attachments` is separate because bytes are
  the highest-value exfiltration path, and it requires live fetch at creation and at the
  request (`api_read_params()`): attachment bytes are never cached, so a "cache only" token
  that still downloaded attachments would make the setting a lie.
- **Folder allowlists go through `api_folder_allowed()`** — read, the folders listing,
  organize source and `move` destination — case-insensitive and returning the allowlisted
  spelling. #12 had read on `strcasecmp` and organize on `in_array`, so a token allowing
  `inbox` could list `INBOX` but not organize it.
- **Organize never deletes, by any route.** No delete/spam/empty action, and
  `api_organize_destination_check()` refuses a `move` into Trash (a soft delete: Trash is
  purged, and deleting there is permanent) or Spam (trains the filter). It uses the exact
  resolvers *and* the substring classifiers: unlike the empty-folder gate, the safe
  mistake here is refusing a folder merely named like Trash.
- **API folder names are decoded once.** The UI's `urlencode()`/`urldecode()` pair is for
  its own links; `apiRead` takes the real name from `$_GET` (PHP already decoded it), as
  `apiOrganize` takes it from JSON.
- **The optional sealed body key** is the credential's shape and warning. Without it a
  token cannot open cached bodies and the worker does not prefetch: a key derived from an
  identity password would poison the body cache with rows the UI cannot open.
- **The draft idempotency check** uses the same exact-header confirmation as send.

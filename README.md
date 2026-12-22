# Emmmail

![Emmmail inbox](docs/screenshot-inbox.png)

A single-file, self-hosted webmail client built with PHP and SQLite.

No frameworks. No Composer. No build tools. One file, one database, done.

## Concept

Emmmail takes the opposite approach to bloated web mail clients: drop one PHP
file on any server running PHP 8+ and you have a functional email client with
IMAP/SMTP support, compose/send, search, and a Gmail-inspired interface.

The entire application — backend logic, markup, CSS, and JavaScript — lives in a
single `index.php`. The data lives in a single SQLite file created on first use.
That's the whole stack.

## Features

- IMAP and SMTP over the PHP `imap` extension and raw stream sockets
- Login with credentials validated directly against the mail server
- Provider presets (Gmail, Yahoo, Outlook, Migadu, iCloud) or a custom
  IMAP/SMTP server configuration
- Inbox, folder, and single-message (read) views with pagination
- Inbox sorted by received time (newest first)
- Folders ordered sensibly: Inbox, Drafts, Sent, Spam, Archive | Trash | others
- Compose, send (SMTP), reply, reply all, and forward, with attachments
- Scoped API tokens (Settings → API tokens): one expiring token per scope —
  send email (fixed From, recipient allowlist, a daily limit, PDF attachments
  only, idempotency keys), run an optional sync worker from your own crontab, or let an
  assistant read/organize/draft. The server stores no usable credential: each
  token seals its identity password under a key derived from the token itself
- Markdown composer that formats as you type (see [Composer](#composer)); the
  recipient gets HTML, and the Markdown source is the plain-text part
- Cc and Bcc (Bcc travels in the SMTP envelope only; it is recorded solely on
  the copy filed in Sent)
- Send from several addresses: register aliases or provider identities in
  Settings, pick the From in the composer, and reply as the address that
  received the message. See
  [Aliases and send-as addresses](#aliases-and-send-as-addresses)
- Save drafts, and reopen one in the composer to continue it
- Create and delete folders from the sidebar (Inbox, Drafts, Sent, Spam and
  Trash are protected)
- First-access onboarding maps the system roles to your real folder names: the
  app auto-detects Sent/Drafts/Spam/Trash/Archive from your IMAP server and
  opens a pre-filled dialog the first time you log in (dismissible, no dead end)
- Attach inline/uploaded files with size limits
- Move to Trash, restore, and empty Trash or Spam (permanent delete)
- Move a message into any folder
- Mark as spam from a list row or the reader (moves to the Junk mailbox; never
  deletes; not offered inside Spam)
- Mark as read / unread
- Bulk selection and actions on the list view: tick rows, or select-all, then
  mark them read or unread, move them to any folder, mark them as spam, or delete
  them. The
  actions post **one** request for the whole batch (up to 200 messages, and a
  handful of IMAP commands total rather than a few per message) and the rows are
  patched optimistically. A refused batch restores every row, the list count and
  the sidebar badge. `x` or Space picks the row under the keyboard cursor. With
  rows picked, the row shortcuts (read, move, archive, spam, delete) act on the
  whole selection. The bar
  sits in the mailbox header, so it does not push the list down. On a touch
  screen, tap a sender's avatar to start a selection. A background
   poll does not reload the list while rows are picked, so a selection is never
   thrown away mid-batch
- Conversations: replies group into one row, with a count, and open as a
  thread. A reply you filed in Sent joins its Inbox conversation. See
  [Conversations](#conversations)
- Unread counters in the sidebar (Drafts shows how many drafts are waiting; Sent,
  Trash and Archive show none). Other folders refresh with one STATUS each, at
  most once a minute, during the background sync
- Unread Inbox count in the tab title, `(3) Inbox — Emmmail`, and no prefix at
  zero
- A background poll on every signed-in page, not only the folder listings: it
  syncs the Inbox, and the open folder too when you are looking at one. Once a
  minute, which is not a setting. New mail refreshes the open list in place and
  keeps your scroll position; it waits for a later tick only when a dialog, a
  selection or an action is in progress. A tab you have not touched for two
  hours stops asking, and the next click or keystroke starts it again
- Optional browser notifications (Settings → Notifications), per browser and off
  by default: a count of new Inbox messages and nothing else, only while the tab
  is hidden or the window is not focused, replaced rather than stacked, and
  cleared when you come back. Desktop browsers only, and best effort — see
  [Notifications](#notifications)
- Remote images blocked by default, with a per-message reveal and a trusted-sender
  list (exact addresses). Covers `<img src>`, `background=` and CSS `url()`
- Every click that costs a round trip says so at once: opening a message spins its
  row, and a reader action (Back, Reply, Forward, Unread, Move, Spam, Delete),
  a search, the server-side search offer, or Send/Save draft in the composer spins
  its own control while a progress bar runs in the top bar
- Search across a folder: the local cache answers first, even on a miss, and the
  server-side full-text search is always one explicit click away
- Contacts auto-populated from recipients, with autocomplete (arrow keys move the
  highlight, Enter picks it)
- Per-account settings (messages per page, display name, send-as addresses,
  signature, automatic check, undo send, remote images, protected-folder map)
- Provider storage usage on Settings: a percentage and bar when the mail server
  reports it through IMAP QUOTA (RFC 2087), otherwise an approximate total from
  the local header cache, labelled as such (see
  [Storage usage](#storage-usage))
- Session-based authentication with IP binding and rate-limit on logins;
  the login page remembers the last email used and the mail-server settings
  (the preset, or your own IMAP/SMTP fields), focuses the field you still
  need to fill, and spins the Sign in button while it works
- Floating toast notifications (success/error) that never shift the layout
  and never sit translucent over the message: server flashes, login errors
  and refused actions all arrive as fixed toasts that fade out on their own
- HTML sanitization for safe message rendering
- CSRF protection, CSP, and hardened session settings
- Embedded (offline) icon set — no external requests

## Composer

You write in Markdown. The composer formats the text as you type, with no
toolbar and no external library. It sends the message as HTML, with the Markdown
source as the plain-text part. With JavaScript off, you get a plain textarea and
the same Markdown is rendered on send. "Supports simplified Markdown syntax",
above the buttons, opens the same list of options in a modal.

| Type at the start of a line | Result |
|---|---|
| `# ` … `###### ` | Heading 1 to 6 |
| `- `, `* ` or `• ` | Bullet list |
| `1. ` | Numbered list |
| `> ` | Quote (quotes nest: `> > `) |
| ```` ``` ```` + space | Code block (Enter on an empty last line leaves it) |
| `---`, `***` or `___` + Enter | Horizontal rule |

| Type anywhere | Result |
|---|---|
| `**bold**` | **bold** |
| `*italic*` or `_italic_` | *italic* |
| `~~strike~~` | ~~strike~~ |
| `` `code` `` | `code` |
| `[text](https://…)` | Link (`http`, `https` and `mailto` only) |
| `![alt](https://…)` | Remote image (`https` only) |
| a bare `https://…` | Link |

- ⌘B / Ctrl+B and ⌘I / Ctrl+I toggle bold and italic.
- Backspace right after a line-start rule gives back the characters you typed.
  Undo (⌘Z) also works: it takes two steps.
- One Enter starts a new line; an empty line separates paragraphs.
- Ordinary text stays as it is: `snake_case`, `2 * 3`, `#hashtag`, `~5 min` and
  `1986. was a year` are not formatted. A backslash makes a character literal
  (`\*`).
- In a reply or a forward, the original message is quoted as text. Its own
  Markdown, link labels and images are never rendered, so a quoted image
  cannot load when you click Reply.

### Limitations

These are decisions for this version. Each one has a regression test (group
`markdown v1 limitations`).

1. Lists are flat. An indented item joins the same list at the same level.
2. `-- `, `** ` and `•• ` are not nested-list markers. They stay as text.
3. Tab is not captured. It moves the focus out of the composer.
4. Raw HTML is not rendered. `<b>x</b>` is sent as that text.
5. No tables, task lists or footnotes.
6. Images must be `https` remote URLs. You cannot upload or embed an image in
   the body; attach it instead. Many mail clients block remote images by default.
7. Paste and drop insert plain text. Pasted Markdown is not formatted.
8. No link dialog (⌘K). ⌘U does nothing, because Markdown has no underline.
9. There is no setting to turn Markdown off.
10. If the browser restores a form after a reload, the composer shows the
    server's copy of the message, not the restored text.

The composer was verified in Chromium. Safari, Firefox and mobile keyboards
(iOS Smart Punctuation, Android composition) need a manual check.

## Aliases and send-as addresses

One signed-in account can send as more than one address. Add them in Settings →
Send as, one per line:

```
support@example.com
Sales <sales@example.com>
```

The account address is always available and is the default for a new message.
The composer shows a From picker when there is a choice. A reply selects the
alias that received the original message, looking in To first and then Cc; the
account address is the fallback. You can always change it before sending.

Each address has its own signature (Settings → Signature). An alias with no
signature signs with nothing; it does not borrow the account one. A new alias
gets its signature box after you save the Send-as list. When you change From in
the composer, the signature in the body changes with it, as long as you have not
edited it.

The chosen address is both the `From:` header and the SMTP envelope sender
(`MAIL FROM`). The SMTP login stays the account. A draft keeps its From, and undo
send keeps it too.

**The provider must allow it.** On Migadu, a send-as address is an *Identity*
with `may_send` (often created with `password_use: mailbox`), not a receive-only
*Alias*. Gmail and Outlook need a verified send-as address. If the server refuses
the envelope sender, the send fails with its error and nothing is filed in Sent.

If the message goes out but the Sent copy cannot be filed, the app says so. It
does not send the message again.

Limits:

1. The list is manual. There is no provider-neutral discovery. The Migadu API
   needs an admin API key, not the mailbox password.
2. Detection uses the To and Cc headers. A Bcc-only delivery, or mail delivered
   through a mailing list, cannot be detected; choose the From yourself.
3. An alias with no name sends as `From: <address>`; it does not inherit the
   account display name. Add `Name <address>` to give it one.
4. A failed send does not restore the composer text. This is true for every send
   failure, not only an address the provider refuses.
5. The signature follows a From change only in the rich editor, and only while
   the old signature is unchanged. With JavaScript off (or the plain textarea
   fallback), or after you edit the signature, change it by hand. Ctrl+Z after a
   swap is not reliable. A signature with an unclosed code fence is not swapped.
6. If undo send is on and the send fails after the countdown, the message goes to
   Drafts and the error says so. If Drafts cannot take it either, it is tried
   again on later page loads (a minute apart), and dropped after 3 tries.

## Notifications

The tab title always carries the unread Inbox count. Browser notifications are
opt-in, per browser, and switched on from Settings → Notifications (outside the
settings form, because the button acts at once and that form only saves on
Save). The flag lives in this browser's `localStorage`; nothing about it is sent
to the server, so each browser and each device decides for itself.

When it is on and new mail reaches the Inbox, the browser says how many messages
arrived, and only while the tab is hidden or the window is not focused — a
notification for a tab you are looking at is noise. Clicking it focuses the tab
and clears the count. The banner carries a fixed tag, so a second tab or a
second poll replaces it instead of stacking a queue.

This is a poll, not a push service, and it is best effort:

- **The tab must be open.** There is no service worker and no Web Push, so a
  closed tab knows nothing.
- **Desktop browsers only.** iOS Safari needs an installed app (`Add to Home
  Screen`) before `Notification` exists, and the card is hidden without it.
- **Phones freeze background tabs.** iOS and Android will suspend a tab you are
  not looking at, and Safari may suspend a desktop tab too, so the poll can stop
  without warning.
- **Chrome slows hidden tabs** to roughly one timer a minute, which is also the
  interval, so the two line up.
- **A card that cannot work is not shown.** No `Notification` API, or a page
  served over plain HTTP, and the card is removed. If the browser grants
  permission and then refuses to build a notification (Android Chrome does), the
  flag is turned back off and the card says so.
- **Two hours idle stops the poll**, so a forgotten window does not hold your
  session (and the mail password in it) open. Click or type and it starts again.
- **There is no sound.** The operating system plays its own notification sound,
  and a sound from a web page is not something a browser lets us control.

## Conversations

A conversation's root is the first `References` message-id, else `In-Reply-To`, else the
message's own `Message-ID`. Every cached message whose root matches groups into one row,
and the row opens at `?page=thread`. A reply you sent joins the conversation because its
copy in Sent carries the same `References`, and the send path keeps them. The reader
shows the newest 30 messages, oldest first, with the newest open.

This is a v1 with deliberate limits:

1. **A folder is grouped only when its whole message set is cached** (up to the newest
   500, the sync window). A larger folder lists flat, exactly as before, so no page ever
   mixes conversations with a live tail.
2. **Cross-folder members are whatever is cached.** Sent is kept warm by the background
   poll, so a reply you sent appears; a member of a folder that has not synced does not.
   Drafts, Trash and Junk never join a conversation.
3. **Search results are flat.** So are Drafts.
4. **A reply that carries only `In-Reply-To`** (no `References`) and answers a *middle*
   message can be grouped with its parent instead of the root. Clients that send
   `References` (Emmail, Gmail, Outlook, Apple Mail) do not show this.
5. **The reader shows the newest 30 messages** of a conversation and says how many older
   ones it left out.
6. **The upgrade rebuilds the header cache once** (schema v4), and a folder the cache
   still holds rows without a conversation key for (a cache written before the key
   existed) re-syncs itself once on the next visit.
7. A message auto-saved to Sent by the server *and* filed by Emmmail can appear twice.

## Requirements

- PHP 8.1 or later
- `ext-imap` (IMAP client)
- `ext-mbstring` (multibyte string handling)
- `ext-sodium` (encryption)
- `ext-pdo_sqlite` (SQLite database)
- `ext-dom` (HTML sanitization)
- `ext-openssl` (TLS connections)
- A web server (Apache, Nginx, or PHP's built-in server for development)

> Note: the IMAP extension was removed from PHP core at 8.4 and is now split
> out as PECL. See [Installing ext-imap](#installing-ext-imap) below.

## Installation

1. Copy `index.php` to your web root (or any directory served by PHP).
2. Make sure the directory is writable so the SQLite database can be created.
3. Open it in a browser and log in with your email account.

That's it.

### Installing ext-imap

The app requires the PHP `imap` extension.

- **macOS (Homebrew)**:
  ```
  brew tap shivammathur/extensions
  brew trust shivammathur/extensions
  brew install shivammathur/extensions/imap@8.5
  ```
- **Debian / Ubuntu** (ondrej/php PPA/DPA): `php8.4-imap` / `php8.5-imap`
- **Any PHP 8.4+** via PECL (needs `libc-client-dev`):
  ```
  pecl install imap
  ```
- **Docker** (official PHP images) with
  `mlocati/docker-php-extension-installer`:
  ```
  install-php-extensions imap
  ```
  Note: Debian *Trixie* removed `libc-client2007e`; pin the base image to
  *bookworm*.
- **Alpine**: `apk add phpXX-imap`

### Development

With [just](https://github.com/casey/just):

```
just start
```

With a custom port:

```
just start 3000
```

Run in background:

```
just start background
```

Both combined:

```
just start 3000 background
```

Stop the server:

```
just stop
```

`just start` runs four server workers (`PHP_CLI_SERVER_WORKERS=4`), so a background sync
doesn't hold up the next click. Set `PHP_CLI_SERVER_WORKERS` in `.env` to change it.

Or run PHP's built-in server directly:

```
PHP_CLI_SERVER_WORKERS=4 php -S localhost:2525 index.php
```

## Configuration

Config is via environment variables read at startup.

| Variable | Default | Purpose |
|----------|---------|---------|
| `EMMMAIL_DB_PATH` | `./emmmail.sqlite` | SQLite database location |
| `EMMMAIL_MAIL_SERVER` | (empty) | Lock the app to one host for both IMAP and SMTP (see [Locking a deployment](#locking-a-deployment)) |
| `EMMMAIL_PROVIDER` | (empty) | Lock the app to one preset: `gmail`, `yahoo`, `outlook`, `icloud` or `migadu` |
| `EMMMAIL_IMAP_HOST` | (empty) | Lock the IMAP host (needs an SMTP host too) |
| `EMMMAIL_SMTP_HOST` | (empty) | Lock the SMTP host (needs an IMAP host too) |
| `EMMMAIL_ALLOWED_DOMAINS` | (empty) | Comma-separated email domains allowed to sign in; empty = any |
| `EMMMAIL_ALLOW_PRIVATE_MAIL_HOSTS` | (empty) | Set `1` to let custom mail servers resolve to private/LAN addresses on non-standard ports (see below) |
| `EMMMAIL_IMAP_PORT` | `993` | Default IMAP port |
| `EMMMAIL_SMTP_PORT` | `587` | Default SMTP port |
| `EMMMAIL_IMAP_ENCRYPTION` | `ssl` | Default IMAP transport (`ssl` or `tls`; anything else falls back to `ssl`) |
| `EMMMAIL_SMTP_ENCRYPTION` | `tls` | Default SMTP transport (`tls` = required STARTTLS, or `ssl` = implicit TLS; anything else falls back to `tls`) |
| `EMMMAIL_ALLOW_PLAINTEXT` | (empty) | Set `1` to allow plaintext IMAP (`notls`) for a trusted LAN server; off by default, and never applies to SMTP |
| `EMMMAIL_VERIFY_CERT` | `1` | Set `0` to skip TLS certificate verification |
| `EMMMAIL_CAFILE` | (system) | Path to a CA bundle for SMTP TLS verification |
| `EMMMAIL_ENCRYPTION_KEY` | (required) | Secret used to encrypt the session password; sign-in is refused while unset outside `EMMMAIL_DEBUG=1` |
| `EMMMAIL_TRUSTED_PROXIES` | (empty) | Comma-separated proxy IPs/CIDRs whose `X-Forwarded-For` / `X-Forwarded-Proto` may be believed (login rate limiter, HTTPS detection); empty = direct peer only |
| `EMMMAIL_DEBUG` | `0` | Set `1` to surface PHP errors in the response |
| `EMMMAIL_FORCE_HTTPS` | `0` | Set `1` to redirect plain HTTP to HTTPS (308) and mark the session cookie `Secure` |

The login form is never prefilled from stored settings before authentication
(that would disclose a saved account's server config to anyone who types its
address). A returning browser restores its own last email, preset and custom
server fields from `localStorage` instead.

### Locking a deployment

An operator can pin the app to one mail server, one sign-in domain, or both.

- **One server.** Set `EMMMAIL_PROVIDER` to a preset key, or set
  `EMMMAIL_IMAP_HOST` and `EMMMAIL_SMTP_HOST`. The host pair uses the
  `EMMMAIL_*_PORT` and `EMMMAIL_*_ENCRYPTION` values. `EMMMAIL_MAIL_SERVER`
  also locks: it fills whichever host is not set. While locked, the login page
  shows only email and password. Any preset or server fields in the POST are
  ignored.
- **Fails closed.** These settings are treated as a broken lock: an unknown
  provider, a provider set together with a host, or only one of the two hosts.
  The login page then shows an error, and every sign-in is refused. It never
  falls back to the dropdown.
- **Custom servers are fenced.** A preset or a locked server is
  operator-chosen and used as-is. Custom fields, and the host derived from
  the email domain when they are blank, must resolve only to public
  addresses (private, loopback, link-local, and reserved ranges are refused,
  in either address family) and use a standard mail port (IMAP 993/143,
  SMTP 587/465/25). That keeps the unauthenticated login form from probing
  internal addresses; its error is generic for the same reason, with the
  detail in the server log. For a mail server on your own LAN, set
  `EMMMAIL_ALLOW_PRIVATE_MAIL_HOSTS=1` to lift both restrictions.
- **Allowed domains.** `EMMMAIL_ALLOWED_DOMAINS=example.com,example.org` (commas
  or spaces, case-insensitive) limits sign-in to those domains. Subdomains do not
  count. An address from any other domain gets a friendly error. No connection
  is made to the mail server, and the attempt does not count toward the login
  rate limit. The check runs at sign-in only, so a session that already exists
  is not ended. The email field shows the first domain as a hint
  (`you@example.com`).

### API tokens and the send API

External automation — a monthly invoice sender — can send from a mailbox
without a browser session, through a **scoped API token** created in
**Settings → API tokens**. The shape is the one Tasssks users know: generate a
token, it is shown only once, it is listed with its last-used time, it can be
revoked, and callers authenticate with `Authorization: Bearer <token>` — no
session, no CSRF token. The differences are deliberate: tokens are **scoped**
and **expiring** by default (30–365 days; *Never expire* is an explicit,
not-recommended choice, and such a token lasts until you revoke it), creation asks for your current
password again, and a token never travels in a URL query string (URLs land in
logs).

Emmmail stores no usable authentication data on the server, and tokens keep
that invariant. At creation you choose the credential the token seals: your
main password, or — recommended — a separate provider identity (e.g. a Migadu
identity) that is service-limited and revocable on its own. The identity is
checked against the mail server (IMAP and SMTP) before anything is stored,
then encrypted under a key derived from the token secret itself (keyed BLAKE2b
+ secretbox; the secret is 256 random bits, so no password KDF is needed). The
database holds only the token's hash and that ciphertext: **token + database
together** can decrypt the identity password, either half alone cannot. That
is why the Settings copy insists on one token per scope, a short-ish expiry,
and a limited identity. Revoking a token wipes its ciphertext immediately; a
revoked or expired token can then be deleted from the list (its audit entries
are kept). Both ask for confirmation first. The
web server must pass the `Authorization` header through to PHP (Apache +
PHP-FPM sometimes needs `CGIPassAuth On`).

Invalid, expired and revoked tokens all answer the same generic
`401 {"ok":false,"error":"unauthorized"}`; a valid token without the scope
answers `403 scope_denied`. Auth failures throttle per IP on the same terms as
login, in a separate bucket so API probing never locks sign-in. Every call is
audited by token/action/result — the audit log has no column that could hold
a subject, recipient or body (the send ledger below keeps the recipient of
each idempotency key, which is what it exists to check).

#### send — `POST ?page=apiSend`

The From is fixed at creation (your address or a saved send-as address),
recipients must be on the allowlist (1–10 addresses), there is no Cc/Bcc, the
attachment must be a single PDF (checked by its `%PDF-` start and `%%EOF`
end), and sends are capped per day. Every request carries an
`idempotency_key` (e.g. an invoice id): it is stamped on the message as
`X-Emmmail-Idempotency-Key`, claimed in the database (`api_send_log`) before
SMTP, and looked for in Sent before sending, so a retry after a timeout cannot
deliver the same message twice. The Sent check only counts a message whose
stamped header equals the key exactly — IMAP's text search is a substring
match, so `261221#1` would otherwise "find" `261221#10`, or any mail that
mentions the invoice number. A key whose outcome is genuinely unknown (the
connection died after `DATA`) is burned rather than retried; there is no UI
for it yet — check Sent, then resolve the row in `api_send_log` by hand.

```bash
curl -X POST 'https://webmail.example.com/?page=apiSend' \
  -H "Authorization: Bearer $TOKEN" \
  -H 'Content-Type: application/json' \
  -d '{"subject":"Invoice 261221#1","body":"Hello,\n\nInvoice attached.",
       "idempotency_key":"261221#1",
       "attachment":{"filename":"261221#1 - Client Invoice.pdf",
                     "content_base64":"<base64 pdf>"}}'
# {"ok":true,"message_id":"<...>","filed_in_sent":true,"idempotency_key":"261221#1"}
```

`to` may be omitted only when the allowlist has exactly one address. The body
is Markdown, rendered like the composer's. Unknown fields are refused.
Failures answer `{"ok":false,"error":"<code>"}` — `unauthorized`,
`scope_denied`, `recipient_not_allowed`, `invalid_payload`,
`invalid_attachment`, `attachment_too_large`, `already_sent`, `in_progress`,
`outcome_unknown`, `rate_limited`, `send_failed`, `mail_unavailable` — with
matching HTTP statuses and no internal detail. SMTP success with a failed Sent
append still answers 200 with `filed_in_sent: false`: never retry a delivered
message. Contacts are not recorded for API sends.

#### Other scopes

Create **one token per scope**; a token holds several only if you tick
several. Constraints are set at creation, not per request.

| Scope | Route | What it can do |
|-------|-------|----------------|
| `send` | `POST ?page=apiSend` | See above |
| `sync` | `POST ?page=apiSync` | One worker sync pass (INBOX + Sent + counts); answers counts/status only, never content |
| `read` | `GET ?page=apiRead&action=folders\|list\|search\|message` | Assistant read: cache-first, freshness reported, text bodies only |
| `read:organize` | `POST ?page=apiOrganize` | Mark read/unread, archive, move to an existing folder — never delete, never into Trash or Spam; needs `read` |
| `read:attachments` | `GET ?page=apiRead&action=attachment` | Download one attachment (base64 JSON); needs `read` and live fetch |
| `draft` | `POST ?page=apiDraft` | Append a Markdown draft to Drafts; never sends |

`read` and `read:organize` share an optional **folder allowlist** (blank = every
folder), matched case-insensitively: the source folder, and a `move`
destination, must be on it (`archive` always files into the account's
Archive). Read can be **live** or **cache-only**. Optionally a token can seal
the **body-cache key** (the same shape and the same warning as the
credential; only for an identity you trust like the account itself): the
worker then prefetches bodies, and read can open cached bodies. The sync and
assistant routes are rate-limited per token per hour.

##### sync worker (optional add-on)

There is no daemon and nothing runs by default. If you want the cache kept
warm so the UI opens instantly, activate the worker yourself with crontab —
either the CLI entry (token from the environment or stdin, never argv) or a
`curl` to `?page=apiSync` with the token in the header from a 0600 file:

```cron
# CLI worker, token in a 0600 file
*/5 * * * * EMMMAIL_API_TOKEN=$(cat ~/.emmmail-sync-token) php /path/to/index.php worker
# or HTTP, same idea
*/5 * * * * curl -fsS -X POST -H "Authorization: Bearer $(cat ~/.emmmail-sync-token)" 'https://webmail.example.com/?page=apiSync' -H 'Content-Type: application/json' -d '{}'
```

`php index.php worker [--token-env=NAME | --token-stdin] [--force]` exits `0`
when synced or throttled, `2` on usage errors, `3` on auth failure, `4` when
another sync holds the lease or the rate limit trips, `5` when the mail
server is unreachable, and prints one JSON line of counts. `--force` (and
`{"force":true}` over HTTP) passes the sync throttle only if the token allows
it. A per-account lease stops the worker and the UI poll reconciling at the
same time; whichever loses answers from cache, and a "Check for new mail"
click that loses says "Syncing in background".

Same-host caveat: a token file beside the database weakens the separation —
one host compromise yields both halves. An external scheduler holding the
token and calling `apiSync` over HTTPS is stronger.

##### read / organize / draft (assistant API)

```bash
curl -H "Authorization: Bearer $TOKEN" \
  'https://webmail.example.com/?page=apiRead&action=list&folder=INBOX&p=1&per_page=20&unread=1'
curl -H "Authorization: Bearer $TOKEN" \
  'https://webmail.example.com/?page=apiRead&action=search&folder=INBOX&q=invoice'
curl -H "Authorization: Bearer $TOKEN" \
  'https://webmail.example.com/?page=apiRead&action=message&folder=INBOX&uid=123'
```

`folder` is the real mailbox name, URL-encoded once like any query value
(`Clients%2BPartners` for `Clients+Partners`) — not the UI's double-encoded
form. List and search answer from cache with `source`, `last_sync_ts` and
`stale` metadata. Live refresh (`live=1`), live full-text search, fetching an
uncached body and attachment downloads happen only when the token was created
with live access, and the response then says `source: "live"`. A token
without the sealed body key cannot open cached bodies (they are encrypted),
so for a cache-only token without it, `message` answers `404 not_cached`.
Message bodies return as text (`has_html` reports an HTML part; raw HTML is
never returned) plus attachment metadata; reading never marks a message read.

`read:organize` (the `apiOrganize` route) takes `{"action":"mark_read|mark_unread|archive|move","folder":"INBOX",
"uids":[1,2],"destination":"Clients"}` (destination only for `move`; it must
already exist and be on the allowlist, and Trash or Spam answer
`403 destination_is_trash` / `destination_is_spam`). The returned `count` is
messages acted on — for mark actions the underlying batch store does not
report per-message failure. `draft` takes
`{"to":"…","subject":"…","body":"<markdown>","idempotency_key":"…"}` and
appends to Drafts; a draft whose stamped key matches exactly answers
`409 already_exists`, so retries do not stack duplicates. Unknown fields are
refused everywhere.

### Per-account settings

Each account configures its own copy of these (Settings page, stored per user):

- Messages per page (5–200)
- Display name for the primary address, shown on its sent mail
- Send-as addresses: aliases or provider identities, one per line, optionally
  `Name <address>`. Up to 20. The account address is always available and is the
  default for a new message
- Signature, inserted at the top of the compose editor, above any quoted reply
  or forward. One for the account address and one for each send-as address; an
  address with an empty box has no signature
- Protected folders: a map of the system roles (Sent, Drafts, Spam, Trash,
  Archive) to the account's actual folder names. Pre-filled from auto-detection
  until you save your own map; the first login walks you through it
- Remote images: off by default (loading one leaks that you opened the message,
  and when and from where); trusted senders always load
- Check for new mail automatically: on by default. While a page is open the app
  asks the server once a minute; turn this off and it asks only when you click
  the sync button. The interval is fixed, and a server-side throttle stops a
  burst of clicks from becoming a burst of IMAP work
- Undo send: hold sent messages for a short window so a send can be recalled.
  Send closes the composer and returns to the Inbox; a countdown bar with Undo shows on
  every page until the message goes. Undo opens it again as a draft (Drafts
  folder needed). A message whose countdown ended while the tab was closed is
  sent at the next page load. The queue lives in the session: logging out
  during the countdown drops it, and the bar says so. A composer sends once; Back to it and Send
  again is refused

Per browser, on the same page but outside that form, because it acts at once and
never leaves the browser: notifications (see
[Notifications](#notifications)).

### Storage usage

Settings shows the account's storage when the mail server reports it through the
IMAP QUOTA extension (RFC 2087): a percentage, a bar, and "used of limit". Gmail
and many Dovecot/Cyrus servers report it. iCloud, Outlook and Yahoo do not
advertise QUOTA; Migadu's limits are soft and shared across the account, so it
may not report a per-mailbox figure. There is no "Get storage" or "Clean up
space" link. A plain Settings render never contacts the provider (cache-first):
it shows the cache estimate below with a "Check with your provider" link, which
asks for the live figure and says so plainly if the server cannot be reached.

When the server does not report storage, the card shows an approximate total: the
size of the messages whose headers are already in the local cache. It covers the
folders this app has opened, not the whole mailbox, and the card says so. The
SQLite file size is not used; it is a small header index, not the mailbox.

Checking the provider costs one IMAP connection when Settings opens. If the server
is unreachable, the page stays usable and shows the cached estimate instead of
ending the session.

## Projects / Pages

Routing is `index.php?page=<page>`:

- `login`, `logout`
- `inbox`, `folder`, `read`, `thread` (one conversation). `read` and `folder`
  answer a partial with `ajax=1`: a collapsed conversation member loads through
  the former, and a folder switch or a post-sync refresh swaps the mailbox
  section through the latter
- `compose`, `reply`, `replyAll`, `forward`, `saveDraft`
- `createFolder`, `deleteFolder`
- `delete`, `restore`, `spam` (move to the Junk mailbox)
- `move` (file into any folder), `emptyFolder` (wipe Trash or Spam only)
- `download`, `markRead`, `markUnread`
- `asset` (the stylesheet and the script, `k=css|js`, immutable-cached under a
  content hash `v=`; no login)
- `search`, `settings`, `contacts` (JSON autocomplete), `trustSender`
- `saveOnboarding` (JSON; first-access folder-map onboarding save)
- `apiSend`, `apiSync`, `apiOrganize`, `apiDraft` (JSON, POST) and `apiRead`
  (JSON, GET): `Authorization: Bearer` token with the route's scope; no
  session, no CSRF — see [API tokens and the send API](#api-tokens-and-the-send-api)
- `sync` (JSON; background header sync, called by the client every minute, when
  the tab becomes visible, and when the sync chip is clicked. A full flag
  reconcile runs at most every five minutes; the rest is one `STATUS`)

## Database

`emmmail.sqlite` holds fourteen tables. The schema is versioned with SQLite's
`PRAGMA user_version` and migrated forward automatically on first open; there is
no down path.

- `settings` — per-user key/value settings, including the send-as address list
  and its signatures (`send_as_signatures`, JSON keyed by lowercase address)
- `contacts` — auto-populated contacts (search/autocomplete)
- `search_cache` — mail search snippets for fast local search
- `login_attempts` — rate-limit bookkeeping
- `messages` — cached message **headers** (subject, sender, date, flags,
  attachment presence, a short body snippet for messages you have opened, and
  `thread_key`, the conversation root a row groups by)
- `message_bodies` — message **bodies**, encrypted (see below)
- `folder_state` — per-folder sync bookkeeping (UIDVALIDITY, UIDNEXT, counts)
- `folder_list_cache` — the folder list, so no page needs an IMAP round trip for
  it. Every page renders the last copy whatever its age (cache-first); the
  background sync re-reads it every 15 minutes, on a connection it already opened.
- `folder_counts` — the sidebar counters (unseen and total per folder)
- `api_tokens` — scoped API tokens: secret hash, scopes, constraints, and the
  mail credential (and, if chosen, the body-cache key) encrypted under a key
  derived from the token itself
- `api_send_log` — send idempotency ledger, one row per account + key
  (`claimed`/`sent`/`failed`/`unknown`)
- `api_attempts` — API throttle bookkeeping (auth failures, daily send cap,
  per-token hourly caps)
- `api_audit_log` — token/action/result audit; no column can hold content
- `api_sync_leases` — one reconciler per account (UI poll vs worker)

Headers are cached on disk so that list views render without contacting the
server, and opening a message stores a short plain-text snippet to make local
search useful. That cached metadata survives logout, exactly as a desktop mail
client's would.

Message **bodies** are cached too, so that a message opens without a connection,
but only **encrypted at rest**: the key is derived from your mail password at
login (Argon2id) and lives in the session like the password does. A copied
database is unreadable without the password; after logout the rows are opaque
until you sign in again; a changed password turns the old rows into misses. The
body of every message you open is stored, and the background sync stores the
newest ten arrivals of each folder it syncs on the connection it already holds.
At most 300 bodies or 50 MB per account are kept (oldest fetched evicted first);
a body over 1 MB is shown but not stored; attachments are never stored, only
their names and sizes. A body row is deleted with its header row, and **Clear
local cache** in Settings removes them all. Without the `sodium` extension there
is no body cache at all — never a plain one.

Because of this, put the database outside your document root
(`EMMMAIL_DB_PATH`) — see Security below.

## Running Tests

Every suite lives in `tests/`. Run them all:

```
just test          # or: php tests/run.php
```

`tests/run.php` requires each suite in turn, lets their output through as-is, and
prints one total at the end. Any suite also runs on its own:

```
php tests/unit.php    # pure functions + SQLite models
php tests/imap.php    # offline IMAP tests against a local stub server
php tests/smoke.php   # live server (skips without credentials)
```

| File | What it is |
|---|---|
| `tests/run.php` | Runner hub; requires every suite and prints one total |
| `tests/unit.php` | Pure functions and SQLite models |
| `tests/imap.php` | Real `MailImap` code paths against `_imap_stub.php`; asserts behaviour *and* exact IMAP round-trip counts |
| `tests/smoke.php` | Live IMAP/SMTP against your own mailbox |
| `tests/_harness.php` | Shared bootstrap and assertions (support file) |
| `tests/_imap_stub.php` | Wire-level IMAP server used by `imap.php` (support file) |

Files starting with `_` are support code, not suites. `test_suite('<name>')` gives
each suite its own throwaway SQLite database (removed on exit), so suites cannot
see each other's rows and the real `emmmail.sqlite` is never touched.

Adding a suite: create `tests/<name>.php`, start it with
`require_once __DIR__ . '/_harness.php'; test_suite('<name>');`, end it with
`summary();`, and add the name to the list in `tests/run.php`.

To run the live-server smoke tests (Tier 3), pass a preset and email. You'll be
prompted for the password (kept out of the shell history):

```
just test migadu you@example.com
```

Available presets: `gmail`, `yahoo`, `outlook`, `migadu`, `icloud`. The smoke
suite skips gracefully when no credentials are provided.

## Security

- Strict Content-Security-Policy, `X-Frame-Options: DENY`, `nosniff`,
  `strict-origin` referrer policy, and HSTS when served over HTTPS
- HTML message bodies are sanitized with an allowlist and rendered in a
  sandboxed iframe
- Cached message bodies are encrypted at rest with a per-account key derived
  from the mail password (Argon2id + XSalsa20-Poly1305), held only in the session
- State-changing requests require a per-request CSRF token
- Session hardening: HTTP-only, SameSite=Strict, secure flag over HTTPS,
  strict mode, and IP binding
- Login brute-force rate limiting with a sliding window
- API tokens are scoped and expiring (unless you explicitly pick *Never
  expire*), created in Settings with password
  re-auth and shown once; the server stores only each token's hash and its
  credential encrypted under a key derived from the token secret, so the
  database alone decrypts nothing. Token + database together do — use a
  service-limited provider identity per token. The `read` scope is
  mailbox-content access
- SMTP message-building sanitizes/encodes headers against CRLF and header
  injection
- Sensitive secrets are never echoed back after login

## Deployment

For production, serve `index.php` through Apache or Nginx with PHP-FPM. Points
to consider:

- **Database location.** By default the SQLite file (`emmmail.sqlite`) is
  created next to `index.php`. Set `EMMMAIL_DB_PATH` to place it outside the
  web root (recommended) and make sure it is within PHP's `open_basedir`,
  e.g.:

  ```bash
  # PHP built-in server (dev)
  EMMMAIL_DB_PATH=/path/to/data/emmmail.sqlite php -S localhost:2525 index.php

  # Apache
  SetEnv EMMMAIL_DB_PATH /var/data/emmmail.sqlite

  # Nginx + PHP-FPM
  fastcgi_param EMMMAIL_DB_PATH /var/data/emmmail.sqlite;
  ```

- **Encryption key.** Set `EMMMAIL_ENCRYPTION_KEY` to a long random secret
  (e.g. `openssl rand -hex 32`) in the server environment — Emmmail does not
  load a `.env` file, and `.env.example` is only a reference for the variable
  names. It encrypts the account password held in the server-side session.
  The built-in default is public, so sign-in is refused while it is in
  effect, unless `EMMMAIL_DEBUG=1` (development only). Put
  `EMMMAIL_DB_PATH` outside the document root too: the in-docroot default
  relies on `.htaccess` to keep the database and its `-wal`/`-shm` sidecars
  from being downloaded.

- **HTTPS.** Behind a TLS-terminating proxy, set `EMMMAIL_TRUSTED_PROXIES` to
  the proxy's IP or CIDR range so `X-Forwarded-Proto: https` still earns HSTS
  and a `Secure` session cookie. Set `EMMMAIL_FORCE_HTTPS=1` to redirect plain
  HTTP to HTTPS. Both are opt-in; forwarded headers from unlisted peers are
  ignored.

- **Do not deploy the `tests/` directory** (or `tests.php`) to production.
  It is development-only. If it is deployed anyway, `.htaccess` blocks it
  and every suite refuses to run outside the CLI.

## Contributing

Contributions are welcome. Keep these principles in mind:

1. **Single-file architecture.** All application code stays in `index.php`.
   This is a deliberate constraint.
2. **No external PHP dependencies.** No Composer, no autoloaders.
3. **Write tests.** New behavior gets tests in `tests.php`. Use TDD — failing
   tests first, then the implementation.
4. **Keep it simple.** Match the existing style; prefer straightforward code
   over abstraction.
5. **Surgical changes.** A pull request should do one thing.

### Reporting Issues

Open an issue with steps to reproduce, your PHP version, browser, and any
relevant error messages.

## License

[O'SAASy](https://osaasy.dev/). See [LICENSE](LICENSE) for details.

Designed and built by [Rogerio Taques](https://x.com/rogeriotaques).

# Environment

## The imap extension
Installed with `brew install shivammathur/extensions/imap@8.5`. **PECL fails on PHP 8.5** with
`U8T_CANONICAL is missing`.

Config: `/opt/homebrew/etc/php/8.5/conf.d/20-imap.ini`.

## Certificates
System CA bundle: `/opt/homebrew/etc/openssl@3/cert.pem`.

`cafile => null` stays in a stream context and makes `stream_socket_enable_crypto()` throw
`ValueError: Path must not be empty`. `tls_ssl_options(bool $verify)` omits the key unless a
non-blank path is set.

## Migadu
`imap.migadu.com:993` (IMAP) and `smtp.migadu.com:465` (SMTP). **Never derive the server from
the email domain** — the login page uses a preset dropdown only, default `migadu`, with no
auto-detect.

A Migadu **Alias** only forwards incoming mail. Sending from an address needs an **Identity**
with `may_send`, usually created with `password_use: mailbox` so it shares the mailbox
password. Emmmail's send-as list is manual; `api.migadu.com` needs an admin API key, not the
mailbox password.

## Production deployment (webmail.abtz.co)
- `vps-4` under `abtz2`, Hestia layout: releases in
  `/home/abtz2/web/webmail.abtz.co`, document root `public_html`, data in `private/`.
  SSH is tunnel-only: use the `n4-abtz2` alias (Cloudflare Access/cloudflared);
  the raw host IP no longer accepts port 22.
- `bare.config.json` is **git-ignored**: it carries the production
  `EMMMAIL_ENCRYPTION_KEY` used by the deploy post-script.
- `SetEnv` does **not** reach PHP-FPM through `mod_proxy_fcgi`. The post-script
  appends `ProxyFCGISetEnvIf "true" NAME "value"` to each release's `.htaccess`
  instead (DB path, allowed domains, provider, encryption key, and
  `EMMMAIL_TRUSTED_PROXIES` for the local nginx/cloudflared peers). Hestia runs
  this domain on PHP 8.1 with `ext-imap`.
- Production lock: `EMMMAIL_ALLOWED_DOMAINS=abtz.co` and
  `EMMMAIL_PROVIDER=migadu`. Both are read per request. `EMMMAIL_FORCE_PRESET` is **gone**:
  the code ignores it, so a stale one shows the server picker again.

## Releases
`bare deploy` packages the **working tree**, bumps `package.json` (patch by default),
and creates `releases/<timestamp>-<version>` under `/home/abtz2/web/webmail.abtz.co`.
Use `--minor` or `--major` for a feature or breaking release, and `--no-bump` to reuse
the version.

`package.json` is **git-ignored** (it exists locally only for `bare`). The local
`preScripts` entry in the git-ignored `bare.config.json` runs after the bump and
before packaging: it syncs `APP_VERSION` in `index.php` to the `package.json` version,
then commits and pushes `index.php` as `Release <version>`. It refuses when
`index.php` has uncommitted changes, so commit code before releasing. To bump
manually, update both `package.json` and `APP_VERSION`, commit/push `index.php`,
and run `bare deploy --no-bump`.

`bare list` shows current/previous, `bare use <id>` switches release, `bare cleanup`
prunes to `keepReleases`. `bare` alone prints help. **Never pass `--help` to a
subcommand:** `bare deploy --help` is a real deploy, and `bare use --help` switches to
a release named `--help`.

The post-script must set `EMMMAIL_PROVIDER`, not `EMMMAIL_FORCE_PRESET`; the latter is
ignored by the app and leaves the provider picker visible.

## TCP timeouts
`imap_open()` blocks forever on an unreachable host and segfaults PHP at shutdown, and c-client
ignores `default_socket_timeout` for TCP connect. See [imap.md](imap.md) for the bounded probe
in `MailImap::__construct`.

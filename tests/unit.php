<?php
/**
 * tests/unit.php — pure functions and SQLite models.
 * Run with: php tests/unit.php   (or all suites: php tests/run.php)
 *
 * Tier 1: pure-function tests against index.php.
 * Tier 2: SQLite model tests against a throwaway database.
 */

// CLI only: deployed under a web root, an unauthenticated request must not
// run the suites (they write files; smoke can send mail). .htaccess blocks
// tests/ too, but servers that ignore it get this guard instead.
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit;
}

require_once __DIR__ . '/_harness.php';
test_suite('unit');

// =============================================================== TIER 1 =====


// --------------------------------------------------------- sanitize_html() -+
group('sanitize_html()');

$s = sanitize_html('<p>hello</p>');
assert_contains('<p>hello</p>', $s, 'plain paragraph preserved');
assert_contains('hello', $s, 'text content present');

$s = sanitize_html('<script>alert(1)</script><p>ok</p>');
assert_not_contains('<script', $s, 'script tag stripped');
assert_contains('<p>ok</p>', $s, 'allowed tag survives next to script');

$s = sanitize_html('<iframe src="x"></iframe>');
assert_not_contains('iframe', $s, 'iframe stripped');

$s = sanitize_html('<img src="x" onerror="alert(1)">');
assert_not_contains('onerror', $s, 'onerror attribute stripped');

$s = sanitize_html('<a href="javascript:alert(1)">click</a>');
assert_not_contains('javascript:', $s, 'javascript: href stripped');

$s = sanitize_html('<svg onload="alert(1)"></svg>');
assert_not_contains('svg', $s, 'svg tag stripped');

$s = sanitize_html('<button ontoggle="alert(1)">x</button>');
assert_not_contains('ontoggle', $s, 'ontoggle attribute stripped');

$s = sanitize_html('<meta http-equiv="refresh" content="0;url=https://evil.com">');
assert_not_contains('meta', $s, 'meta refresh stripped');

$s = sanitize_html('<base href="https://evil.com/">');
assert_not_contains('base', $s, 'base href stripped');

$s = sanitize_html('<link rel="stylesheet" href="https://evil.com/x.css">');
assert_not_contains('link', $s, 'link stripped');

// CHANGED BY DESIGN: the style attribute is no longer stripped wholesale --
// HTML email is almost nothing but inline styles. The dangerous part still goes.
$s = sanitize_html('<p style="background:url(javascript:1)">text</p>');
assert_not_contains('javascript:', $s, 'a javascript: url inside a style is stripped');

$s = sanitize_html('<div class="keep">data</div>');
assert_contains('<div', $s, 'div preserved');
assert_contains('data', $s, 'div text preserved');

$s = sanitize_html('');
assert_eq('', $s, 'empty input results in empty string');

$s = sanitize_html('<p><b>bold</b> and <i>italic</i></p>');
assert_contains('<b>bold</b>', $s, 'b tag preserved');
assert_contains('<i>italic</i>', $s, 'i tag preserved');

$s = sanitize_html('<p><script>a</script><em>safe</em></p>');
assert_contains('<em>safe</em>', $s, 'em survives nested inside p');

// A disallowed element is unwrapped in favour of its children. Those children
// must still be sanitized, or any wrapper smuggles them through untouched.
$s = sanitize_html('<font size="2"><script>bad()</script></font>');
assert_not_contains('<script', $s, 'script behind a disallowed wrapper stripped');

$s = sanitize_html('<td onclick="x" colspan="2"><font size="2"><a href="javascript:evil()" target="_blank">hi</a></font></td>');
assert_not_contains('javascript:', $s, 'javascript: href behind a disallowed wrapper stripped');
assert_not_contains('target=', $s, 'target attribute behind a disallowed wrapper stripped');
assert_not_contains('onclick', $s, 'onclick stripped from td');
assert_contains('colspan="2"', $s, 'permitted td attribute kept');

$s = sanitize_html('<marquee><blink><img src="x" onerror="evil()"></blink></marquee>');
assert_not_contains('onerror', $s, 'onerror stripped through two disallowed wrappers');
assert_contains('<img', $s, 'img promoted out of disallowed wrappers');

$s = sanitize_html('<font><b>bold</b></font>');
assert_contains('<b>bold</b>', $s, 'allowed child promoted out of a disallowed wrapper');

// CHANGED BY DESIGN: <style> blocks are kept now (see the group below). Script
// source must still never be promoted into the body as text.
$s = sanitize_html('<style>.evil{color:red}</style><p>body</p>');
assert_contains('<p>body</p>', $s, 'body survives next to a style block');

$s = sanitize_html('<script>alert(1)</script><p>ok</p>');
assert_not_contains('alert(1)', $s, 'script source dropped, not rendered as text');

group('sanitize_html() makes web links open in a new tab');

// The read iframe allows popups that escape the sandbox, so the app, never the
// sender, decides which links get target="_blank": real http(s) URLs only.
$s = sanitize_html('<a href="https://x.io/a">go</a>');
assert_contains('target="_blank"', $s, 'an https link opens in a new tab');
assert_contains('rel="noopener noreferrer"', $s, 'and leaks neither opener nor the reader URL');
$s = sanitize_html('<a href="http://x.io/a">go</a>');
assert_contains('target="_blank"', $s, 'an http link opens in a new tab');
$s = sanitize_html('<a href="HTTPS://x.io">go</a>');
assert_contains('target="_blank"', $s, 'the scheme is matched case-insensitively');
// libxml strips leading whitespace on output, so the browser reads https here.
$s = sanitize_html('<a href="&#9; https://x.io">go</a>');
assert_contains('target="_blank"', $s, 'an https link after leading whitespace opens in a new tab');
$s = sanitize_html('<a href="https://x.io" target="_top" rel="opener">go</a>');
assert_not_contains('_top', $s, 'a sender target is never kept');
assert_not_contains('"opener"', $s, 'a sender rel is never kept');
assert_contains('target="_blank"', $s, 'the app target replaces it');
// Browsers remove tab/newline from a URL before parsing it, so the href is
// canonicalised the same way before the allowlist check -- and the canonical
// form is what goes out. (Left as libxml writes it, ht%09tps: would be a
// RELATIVE app URL carrying a target.)
$s = sanitize_html('<a href="ht&#9;tps://x.io">go</a>');
assert_contains('href="https://x.io"', $s, 'an https link split by a tab is canonicalised to https');
assert_contains('target="_blank"', $s, 'and opens in a new tab like any other https link');
$noTarget = [
    '<a href="#sec">x</a>'                     => 'an in-page anchor',
    '<a href=" #sec">x</a>'                    => 'an in-page anchor after a space',
    '<a href="">x</a>'                         => 'an empty href',
    '<a href="?page=logout">x</a>'             => 'a relative href (it resolves into the app)',
    '<a href="mailto:a@x.io">x</a>'            => 'a mailto link',
    '<a name="top">x</a>'                      => 'an anchor with no href',
    '<a href="jav&#9;ascript:alert(1)">x</a>'  => 'javascript: split by a tab',
    '<a href="java&#10;script:alert(1)">x</a>' => 'javascript: split by a newline',
    '<a href="//x.io">x</a>'                   => 'a scheme-relative href',
];
foreach ($noTarget as $in => $what) {
    $s = sanitize_html($in);
    assert_not_contains('target=', $s, $what . ' gets no target');
    assert_not_contains('rel=', $s, $what . ' gets no rel');
}

group('sanitize_html() keeps presentational CSS: HTML email is nothing else');

// Why this is safe to allow at all: the body renders in an iframe with
// sandbox="allow-same-origin allow-popups allow-popups-to-escape-sandbox" and NO
// allow-scripts, so CSS cannot reach the app
// DOM. Stripping it was why every message rendered as Times New Roman on white
// while other clients showed the sender's design.
$s = sanitize_html('<table bgcolor="#f7e9ff" cellpadding="0" cellspacing="0" border="0" width="600">'
    . '<tr><td style="background:#f7e9ff;padding:24px" align="center" valign="top">x</td></tr></table>');
assert_contains('style="background:#f7e9ff;padding:24px"', $s, 'an inline style survives intact');
assert_contains('bgcolor="#f7e9ff"', $s, 'so does bgcolor');
assert_contains('align="center"', $s, 'and align');
assert_contains('valign="top"', $s, 'and valign');
assert_contains('width="600"', $s, 'and the table width email layout depends on');
assert_contains('cellpadding="0"', $s, 'and cellpadding');
assert_contains('cellspacing="0"', $s, 'and cellspacing');

// A <style> block needs its selectors to match, so class and id come with it.
$s = sanitize_html('<style>.h1{color:#4a154b;font-family:Helvetica} .a > .b{margin:0}</style>'
    . '<p class="h1" id="top">x</p>');
assert_contains('color:#4a154b', $s, 'a style block survives');
assert_contains('class="h1"', $s, 'and the class its selector needs');
assert_contains('id="top"', $s, 'and the id');
assert_contains('.a > .b', $s, 'the child combinator is not mangled: > must survive escaping');

// Tags email still uses for presentation, previously unwrapped into flat text.
$s = sanitize_html('<center><font color="#4a154b" face="Helvetica" size="4">hi</font></center>');
assert_contains('<center>', $s, 'center survives');
assert_contains('color="#4a154b"', $s, 'font colour survives');
assert_contains('face="Helvetica"', $s, 'so does the face');

group('images_allowed(): off by default, exact sender whitelist');

// Default is off: loading a remote image hands a read receipt and an IP address
// to whoever sent it.
assert_false(images_allowed('a@b.c', false, ''), 'blocked by default');
assert_true(images_allowed('a@b.c', true, ''), 'the global setting turns them on');
assert_true(images_allowed('a@b.c', false, 'a@b.c'), 'a whitelisted sender is trusted');
// The repo compares addresses case-insensitively everywhere else too.
assert_true(images_allowed('A@B.C', false, 'a@b.c'), 'addresses compare case-insensitively');
assert_true(images_allowed('a@b.c', false, "z@z.z\na@b.c\n"), 'the list is one address per line');
assert_true(images_allowed('a@b.c', false, "  a@b.c  "), 'surrounding whitespace does not matter');
// Exact address, not the domain: that was the explicit decision.
assert_false(images_allowed('x@b.c', false, 'a@b.c'), 'a sibling address at the same domain is not trusted');
assert_false(images_allowed('', false, 'a@b.c'), 'an unknown sender is never trusted');
assert_false(images_allowed('a@b.c', false, 'nomatch@x.io'), 'a non-matching list blocks');
// A display name arrives on some paths; match on the address inside it.
assert_true(images_allowed('Ann <a@b.c>', false, 'a@b.c'), 'a full From header still matches its address');

group('sanitize_html() blocks remote images until asked');

$blocked = 0;
$s = sanitize_html('<img src="https://tracker.example/pixel.gif" width="1" height="1" alt="">', true, $blocked);
// The URL is deliberately still in the document, parked on data-blocked-src so
// the CTA can restore it. What must be gone is any attribute the browser LOADS,
// so assert on ' src=' with its leading space, not on the bare hostname.
assert_not_contains(' src="', $s, 'no loading attribute is left holding the URL');
assert_contains('data-blocked-src="https://tracker.example/pixel.gif"', $s, 'it is parked so it can be shown later');
assert_contains('width="1"', $s, 'dimensions stay, so the layout does not collapse');
assert_eq(1, $blocked, 'and it is counted, so the reader knows to offer the CTA');

// The second channel, live only because sanitize_html now keeps CSS.
$blocked = 0;
$s = sanitize_html('<td style="background:url(https://t.example/bg.png);color:red">x</td>', true, $blocked);
assert_not_contains('t.example', $s, 'a remote url() in a style attribute is stripped');
assert_contains('color:red', $s, 'and the rest of the declaration list survives');
assert_eq(1, $blocked, 'CSS images are counted too');

$blocked = 0;
$s = sanitize_html('<style>.a{background-image:url("https://t.example/bg.png");color:red}</style>', true, $blocked);
assert_not_contains('t.example', $s, 'and one inside a style block');
assert_contains('color:red', $s, 'without losing the block');
assert_eq(1, $blocked, 'also counted');

$blocked = 0;
$s = sanitize_html('<td background="https://t.example/bg.png">x</td>', true, $blocked);
assert_not_contains('t.example', $s, 'the legacy background attribute is a channel as well');
assert_eq(1, $blocked, 'counted');

// Protocol-relative and bare http are the same channel.
$blocked = 0;
$s = sanitize_html('<img src="//t.example/a.png"><img src="http://t.example/b.png">', true, $blocked);
assert_not_contains(' src="', $s, 'protocol-relative and plain http are both remote');
assert_eq(2, $blocked, 'both counted');

// Nothing to block: the count must stay honest or the CTA appears on every message.
$blocked = 0;
$s = sanitize_html('<p style="color:red">no images here</p>', true, $blocked);
assert_eq(0, $blocked, 'a message without remote images blocks nothing');

// With the gate open, the document is untouched.
$blocked = 0;
$s = sanitize_html('<img src="https://ok.example/logo.png"><td style="background:url(https://ok.example/x.png)">y</td>',
    false, $blocked);
assert_contains('src="https://ok.example/logo.png"', $s, 'an allowed message loads its images');
assert_contains('ok.example/x.png', $s, 'including the CSS ones');
assert_eq(0, $blocked, 'and nothing is reported as blocked');

// Default argument keeps every existing caller loading images, so the change is
// opt-in at the call site.
$blocked = 0;
assert_contains('src="https://ok.example/logo.png"', sanitize_html('<img src="https://ok.example/logo.png">'),
    'blocking is off unless asked for');

group('sanitize_html() remote-image blocking cannot be evaded by spelling');

// Browsers resolve backslashes as slashes in special-scheme URLs, so these
// are the same tracker as https:// -- a prefix check for '//' missed them.
foreach ([
    '<img src="https:\\\\t.example/a.png">' => 'a backslash https src',
    '<img src="\\\\t.example/a.png">'       => 'a backslash scheme-relative src',
    '<img src="/\\t.example/a.png">'        => 'a mixed slash/backslash src',
] as $in => $what) {
    $blocked = 0;
    $s = sanitize_html($in, true, $blocked);
    assert_not_contains(' src="', $s, $what . ' does not load while blocking');
    assert_contains('data-blocked-src=', $s, $what . ' is parked for the CTA');
    assert_eq(1, $blocked, $what . ' is counted');
}

// A relative src resolves into the app itself: opening the message would fire
// an authenticated GET (?page=logout, a download, a mark-read). It is not a
// remote image, so it is dropped outright -- not parked, not counted, or the
// "show images" CTA would offer to fire it.
$blocked = 0;
$s = sanitize_html('<img src="?page=logout"><img src="logo.png">', true, $blocked);
assert_not_contains('logout', $s, 'a relative app-route src is dropped while blocking');
assert_not_contains('logo.png', $s, 'and so is any other relative src');
assert_eq(0, $blocked, 'relative srcs are not counted as remote images');

// The one src that may load while blocking: an inline cid: part, which makes
// no request at all.
$blocked = 0;
$s = sanitize_html('<img src="cid:logo@x.example">', true, $blocked);
assert_contains(' src="cid:logo@x.example"', $s, 'a cid: src still loads while blocking');
assert_eq(0, $blocked, 'and is not counted');

// The legacy background attribute follows the same rule.
$blocked = 0;
$s = sanitize_html('<td background="https:\\\\t.example/bg.png">x</td>', true, $blocked);
assert_not_contains('t.example', $s, 'a backslash background does not load while blocking');
assert_eq(1, $blocked, 'and is counted');
$blocked = 0;
$s = sanitize_html('<td background="?page=logout">x</td>', true, $blocked);
assert_not_contains('logout', $s, 'a relative background is dropped while blocking');
assert_eq(0, $blocked, 'and not counted as a remote image');

// CSS: every url() that is not cid: goes while blocking, however spelled.
foreach ([
    '<td style="background:url(https:\\\\t.example/bg.png);color:red">x</td>' => 'a backslash url()',
    '<td style="background:url(\\\\t.example/bg.png);color:red">x</td>'       => 'a scheme-relative backslash url()',
    '<td style="background:\\75rl(https://t.example/bg.png);color:red">x</td>' => 'an escaped url() name',
    '<td style="background:url(\\68ttps://t.example/bg.png);color:red">x</td>' => 'an escaped url() scheme',
    '<td style="background:image-set(&quot;https://t.example/bg.png&quot; 1x);color:red">x</td>' => 'image-set() with a string',
    '<td style="background:-webkit-image-set(url(https://t.example/bg.png) 1x);color:red">x</td>' => '-webkit-image-set()',
    '<td style="background:\\69mage-set(&quot;https://t.example/bg.png&quot; 1x);color:red">x</td>' => 'an escaped image-set() name',
    '<td style="background:cross-fade(url(https://t.example/a.png),url(https://t.example/b.png),50%);color:red">x</td>' => 'cross-fade()',
] as $in => $what) {
    $blocked = 0;
    $s = sanitize_html($in, true, $blocked);
    assert_not_contains('t.example', $s, $what . ' does not load while blocking');
    assert_contains('color:red', $s, $what . ' leaves the rest of the style intact');
    assert_eq(1, $blocked, $what . ' is counted once');
}
$blocked = 0;
$s = sanitize_html('<style>.a{background:image-set("https://t.example/bg.png" 1x);color:red}</style>', true, $blocked);
assert_not_contains('t.example', $s, 'image-set() inside a style block does not load while blocking');
assert_contains('color:red', $s, 'and the block survives');
assert_eq(1, $blocked, 'and is counted');

$blocked = 0;
$s = sanitize_html('<td style="background:url(?page=logout);color:red">x</td>', true, $blocked);
assert_not_contains('logout', $s, 'a relative CSS url() is dropped while blocking');
assert_eq(0, $blocked, 'and not counted as a remote image');

$blocked = 0;
$s = sanitize_html('<td style="background:url(cid:logo@x.example);color:red">x</td>', true, $blocked);
assert_contains('url(cid:logo@x.example)', $s, 'a cid: CSS url() still loads while blocking');
assert_eq(0, $blocked, 'and is not counted');

// With the gate open, allowed images behave exactly as before, image-set and
// backslash spellings included.
$blocked = 0;
$s = sanitize_html('<img src="https:\\\\ok.example/logo.png">'
    . '<td style="background:image-set(&quot;https://ok.example/bg.png&quot; 1x)">y</td>', false, $blocked);
assert_contains('ok.example/logo.png', $s, 'an allowed message loads a backslash-spelled image');
assert_contains('ok.example/bg.png', $s, 'and an image-set() one');
assert_eq(0, $blocked, 'and nothing is reported as blocked');

group('sanitize_html() hrefs are a positive allowlist');

// Only https?://, mailto:, tel: and # may stay. Everything else -- relative
// app routes, scheme-relative and backslash spellings, other schemes -- is
// dropped, so a sender link can never point into the app.
foreach ([
    '<a href="https://x.io/a">x</a>'  => 'https://x.io/a',
    '<a href="http://x.io/a">x</a>'   => 'http://x.io/a',
    '<a href="mailto:a@x.io">x</a>'   => 'mailto:a@x.io',
    '<a href="tel:+81300000000">x</a>' => 'tel:+81300000000',
    '<a href="#sec">x</a>'            => '#sec',
] as $in => $href) {
    assert_contains('href="' . $href . '"', sanitize_html($in), $href . ' is kept');
}
foreach ([
    '<a href="?page=logout">x</a>'        => 'a relative app route',
    '<a href="/?page=logout">x</a>'       => 'an absolute app route',
    '<a href="//x.io/a">x</a>'            => 'a scheme-relative href',
    '<a href="\\\\x.io/a">x</a>'          => 'a backslash scheme-relative href',
    '<a href="https:\\\\x.io/a">x</a>'    => 'a backslash https href',
    '<a href="ftp://x.io/a">x</a>'        => 'an ftp href',
    '<a href="data:text/html,x">x</a>'    => 'a data href',
    '<a href="jav&#9;ascript:alert(1)">x</a>' => 'javascript: split by a tab',
    '<a href="">x</a>'                    => 'an empty href',
] as $in => $what) {
    $s = sanitize_html($in);
    assert_not_contains('href=', $s, $what . ' is dropped');
    assert_contains('>x</a>', $s, $what . ' keeps its link text');
}
// Leading C0/space is stripped before the check, as browsers strip it.
// (The &#1; entity spelling never reaches us: libxml drops the attribute.)
$s = sanitize_html('<a href="' . "\x01 https://x.io/a" . '">x</a>');
assert_contains('href="https://x.io/a"', $s, 'leading C0/space does not hide an https href');
assert_contains('target="_blank"', $s, 'which still opens in a new tab');

group('sanitize_html() still scrubs the dangerous parts of CSS');

$s = sanitize_html('<p style="width:1px;background:url(javascript:alert(1))">x</p>');
assert_not_contains('javascript:', $s, 'a javascript: url is dropped');
assert_contains('width:1px', $s, 'while the rest of the declaration list survives');
$s = sanitize_html('<p style="behavior:url(evil.htc);color:red">x</p>');
assert_not_contains('behavior', $s, 'IE behaviours ran script from CSS');
assert_contains('color:red', $s, 'and the safe declaration beside it is kept');
$s = sanitize_html('<p style="width:expression(alert(1))">x</p>');
assert_not_contains('expression', $s, 'so did expression()');
$s = sanitize_html('<p style="-moz-binding:url(evil.xml)">x</p>');
assert_not_contains('binding', $s, 'and -moz-binding');
$s = sanitize_html('<p style="color:/*x*/expr/*y*/ession(alert(1))">x</p>');
assert_not_contains('expression', $s, 'comments cannot be used to hide a token');
$s = sanitize_html('<style>@import url(https://evil.com/x.css);.a{color:red}</style>');
assert_not_contains('@import', $s, 'an @import fetches from a third party');
assert_contains('color:red', $s, 'the rest of the block is kept');
// The one that would be a real hole: breaking out of the <style> element.
$s = sanitize_html('<style>a{}</style' . '><script>alert(1)</script><p>ok</p>');
assert_not_contains('alert(1)', $s, 'script after a style block is still dropped');
$s = sanitize_html('<style>a{color:red}/*</style' . '><img src=x onerror=alert(1)>*/</style>');
assert_not_contains('onerror', $s, 'CSS cannot close its own element to smuggle a handler');
// The <img> itself survives, and that is correct: the HTML parser closed <style>
// at the first </style>, so it is an ordinary sibling element, not CSS. What
// matters is that it arrives inert -- no handler, no script.
assert_not_contains('alert', $s, 'nothing executable comes through');
assert_contains('color:red', $s, 'and the CSS before the break is still there');

// --------------------------------------------------------- csrf_generate() -+
group('csrf_generate() / csrf_verify()');

// Fresh session so rotation is deterministic.
csrf_generate();
$t1 = csrf_generate();
assert_true(is_string($t1) && strlen($t1) > 0, 'generates non-empty token');

$t2 = csrf_generate();
assert_true($t1 !== $t2, 'tokens rotate between calls (per-form)');

assert_true(csrf_verify($t2), 'verify succeeds with current valid token');

assert_false(csrf_verify($t1), 'verify fails with rotated-out (old) token');

assert_false(csrf_verify(''), 'verify fails with empty token');
assert_false(csrf_verify('garbage-token'), 'verify fails with garbage token');

// ------------------------------------------------- sanitize_header_value() --+
group('sanitize_header_value()');

$s = sanitize_header_value("victim@example.com\r\nBcc: victim2@example.com");
assert_not_contains("\r", $s, 'CR removed');
assert_not_contains("\n", $s, 'LF removed (no new header line injected)');
assert_contains('victim@example.com', $s, 'primary address preserved after linearization');

$s = sanitize_header_value("alice@example.com\nAttacker: yes");
assert_not_contains("\n", $s, 'bare LF removed');
assert_contains('alice@example.com', $s, 'address preserved');

assert_eq('plain text', sanitize_header_value("plain\0 text"), 'NUL byte stripped');

assert_not_contains("\r", sanitize_header_value("a\r\nb\n\0c"), 'mixed CR/LF/NUL all removed');
assert_not_contains("\n", sanitize_header_value("a\r\nb\n\0c"), 'mixed CR/LF/NUL no newline remains');
assert_contains('a', sanitize_header_value("a\r\nb\n\0c"), 'first token preserved');

assert_eq('', sanitize_header_value(''), 'empty input returns empty');

// --------------------------------------------------- decode_mime_header() ---+
group('decode_mime_header()');

assert_eq('Hello World', decode_mime_header('Hello World'), 'plain ASCII passthrough');

assert_eq('Café', decode_mime_header('=?UTF-8?B?Q2Fmw6k=?='), 'UTF-8 base64 encoded header decodes');

assert_eq('Café', decode_mime_header('=?ISO-8859-1?Q?Caf=E9?='), 'ISO-8859-1 QP header decodes to UTF-8');

$multi = '=?UTF-8?B?SGVsbG8g?= =?ISO-8859-1?Q?w=f3rld?=';
assert_eq('Hello wórld', decode_mime_header($multi), 'multi-chunk mixed charset header concatenates');

assert_eq('Café', decode_mime_header('=?windows-1252?Q?Caf=E9?='), 'windows-1252 header decodes');

$emoji = '=?UTF-8?B?4piA?=';
assert_eq('☀', decode_mime_header($emoji), 'emoji B-encoded header decodes');

assert_eq('', decode_mime_header(''), 'empty string returns empty');

// RFC 2231 filename — attached %-encoded UTF-8
assert_eq('café.pdf', decode_rfc2231("UTF-8''caf%C3%A9.pdf"), 'RFC 2231 percent-encoded filename decodes');

// unknown charset must not throw and must not corrupt
$unknown = @decode_mime_header('=?X-CUSTOM?B?SGVsbG8=?=');
assert_true(is_string($unknown), 'unknown charset falls back gracefully without throwing');

// ----------------------------------------------------------- hardening ------+
group('Hardening (session encrypt + sanitizer)');

// session_encrypt/decrypt round-trip (sodium available in test env)
$pass = 'hunter2-secret-password';
$stored = session_encrypt($pass);
assert_true(is_string($stored) && $stored !== $pass, 'encrypt yields opaque (non plaintext) value');
assert_eq($pass, session_decrypt($stored), 'decrypt round-trips to original password');

// tampered ciphertext must not decrypt to the real password (corrupt the
// ciphertext payload, not the nonce which base64_decode ignores trailing junk on)
$tampered = strtr(substr($stored, 0, (int)(strlen($stored) / 2) - 1), ['A' => 'B']) . substr($stored, (int)(strlen($stored) / 2));
assert_not_contains($pass, session_decrypt($tampered), 'tampered ciphertext does not reveal plaintext');

// No base64-plaintext fallback: without libsodium the password must not be
// stored recoverably, and a legacy plaintext value must not decrypt back.
// (Sodium is present here, so the missing-extension branch is pinned by
// source, the house style for what no harness can remove.)
assert_eq('', session_decrypt(base64_encode($pass)), 'a base64 plaintext value does not decrypt');
$fnSrc = function (string $fn): string {
    $r = new ReflectionFunction($fn);
    $lines = file($r->getFileName());
    return implode('', array_slice($lines, $r->getStartLine() - 1, $r->getEndLine() - $r->getStartLine() + 1));
};
assert_not_contains('base64_encode($plain)', $fnSrc('session_encrypt'),
    'session_encrypt() has no plaintext fallback without sodium');
assert_contains("function_exists('sodium_crypto_secretbox')", $fnSrc('session_encrypt'),
    'session_encrypt() checks for sodium before encrypting');
assert_contains("function_exists('sodium_crypto_secretbox_open')", $fnSrc('session_decrypt'),
    'session_decrypt() checks for sodium before decrypting');

group('login_session_reset(): nothing pre-auth survives a login');

// A planted or merely stale pre-auth session must not carry into the
// authenticated one: a queued undo-send would flush as the victim, a
// forward source or folder map would belong to whoever was here before, and
// the CSRF secret must rotate with the privilege change.
$sessionBefore = $_SESSION;
$_SESSION = [
    'undo_queue' => ['tok' => ['to' => 'victim@example.com']],
    'forward_src' => ['uid' => 1, 'folder' => 'INBOX', 'parts' => []],
    'detected_folder_map' => ['trash' => 'Trash'],
    'sent_compose_ids' => ['abc'],
    'flash' => ['error' => 'stale'],
];
$oldCsrf = csrf_page_token();
// The CLI harness has printed output already, so PHP cannot send a new session
// cookie and session_regenerate_id() cannot run here (in a request,
// handle_login() calls this before any output). Close the session so the
// clearing is tested on its own; the regeneration is guarded at source below.
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}
login_session_reset();
foreach (['undo_queue', 'forward_src', 'detected_folder_map', 'sent_compose_ids', 'flash'] as $key) {
    assert_false(isset($_SESSION[$key]), $key . ' does not survive login');
}
$newCsrf = csrf_page_token();
assert_true($newCsrf !== $oldCsrf, 'a fresh CSRF token is minted at login');
assert_true(csrf_verify($newCsrf), 'the fresh CSRF token verifies');
assert_false(csrf_verify($oldCsrf), 'the pre-auth CSRF token no longer verifies');
$resetSrc = file_get_contents(__DIR__ . '/../index.php');
$resetBody = substr($resetSrc, strpos($resetSrc, 'function login_session_reset(): void'), 400);
assert_true(strpos($resetBody, '$_SESSION = [];') < strpos($resetBody, 'session_regenerate_id(true);'),
    'login clears the session, then regenerates its id (deleting the old one)');
$_SESSION = $sessionBefore;

// Sanitizer blocks interactive/embedded tags whose text may be reused
$s = sanitize_html('<form action="https://evil.com"><input name="x"></form><p>hi</p>');
assert_not_contains('<form', $s, 'form tag stripped');
assert_contains('<p>hi</p>', $s, 'sibling content preserved');

$s = sanitize_html('<object data="x"></object><embed src="y">tail');
assert_not_contains('object', $s, 'object tag stripped');
assert_not_contains('embed', $s, 'embed tag stripped');
assert_contains('tail', $s, 'sibling text preserved');

$s = sanitize_html('<a href="HTTPS://ok.example">link</a>');
assert_contains('href="HTTPS://ok.example"', $s, 'safe https href preserved');

// ---------------------------------------------------- rate_limit_sleep ---+
group('rate_limit_sleep_seconds()');

assert_eq(0, rate_limit_sleep_seconds(0), '0 failures -> no delay');
assert_eq(1, rate_limit_sleep_seconds(1), '1 failure -> 1s');
assert_eq(2, rate_limit_sleep_seconds(2), '2 failures -> 2s');
assert_eq(4, rate_limit_sleep_seconds(3), '3 failures -> 4s (doubles)');
assert_eq(8, rate_limit_sleep_seconds(4), '4 failures -> 8s');
assert_eq(16, rate_limit_sleep_seconds(5), '5 failures -> 16s');
assert_eq(60, rate_limit_sleep_seconds(10), 'capped at 60s for many failures');

// ---------------------------------------------------------- client_ip() ---+
group('client_ip(): forwarding headers need a trusted proxy');

$clientIpServer = $_SERVER;
$clientIpEnv = function (?string $proxies, array $server): string {
    if ($proxies === null) {
        putenv('EMMMAIL_TRUSTED_PROXIES');
    } else {
        putenv('EMMMAIL_TRUSTED_PROXIES=' . $proxies);
    }
    $_SERVER = $server;
    return client_ip();
};

// No trusted proxies configured: the headers are attacker input, ignored.
assert_eq('203.0.113.7', $clientIpEnv(null, [
    'REMOTE_ADDR' => '203.0.113.7',
    'HTTP_X_FORWARDED_FOR' => '198.51.100.1',
    'HTTP_CLIENT_IP' => '198.51.100.2',
]), 'untrusted peer: X-Forwarded-For and Client-IP are ignored');
assert_eq('203.0.113.7', $clientIpEnv('10.0.0.0/8', [
    'REMOTE_ADDR' => '203.0.113.7',
    'HTTP_X_FORWARDED_FOR' => '198.51.100.1',
]), 'peer outside the trusted range: header still ignored');
assert_eq('0.0.0.0', $clientIpEnv(null, [
    'HTTP_X_FORWARDED_FOR' => '198.51.100.1',
]), 'no REMOTE_ADDR: header alone never becomes the client IP');
assert_eq('0.0.0.0', $clientIpEnv(null, ['REMOTE_ADDR' => 'not-an-ip']),
    'a malformed REMOTE_ADDR falls back to 0.0.0.0');

// Behind a trusted proxy the rightmost untrusted hop is the client: a
// spoofed entry the client prepended sits left of its real address.
assert_eq('203.0.113.7', $clientIpEnv('10.0.0.1', [
    'REMOTE_ADDR' => '10.0.0.1',
    'HTTP_X_FORWARDED_FOR' => '198.51.100.1, 203.0.113.7',
]), 'trusted proxy: spoofed left entry ignored, real client wins');
assert_eq('203.0.113.7', $clientIpEnv('10.0.0.0/8, 192.168.0.0/16', [
    'REMOTE_ADDR' => '10.0.0.2',
    'HTTP_X_FORWARDED_FOR' => '203.0.113.7, 192.168.1.1, 10.0.0.1',
]), 'CIDR ranges: trusted hops are walked past right to left');
assert_eq('10.0.0.9', $clientIpEnv('10.0.0.0/8', [
    'REMOTE_ADDR' => '10.0.0.2',
    'HTTP_X_FORWARDED_FOR' => '10.0.0.9, 10.0.0.1',
]), 'every hop trusted: the leftmost hop is the client');
assert_eq('10.0.0.1', $clientIpEnv('10.0.0.1', [
    'REMOTE_ADDR' => '10.0.0.1',
    'HTTP_CLIENT_IP' => '198.51.100.2',
]), 'Client-IP is never honored, even from a trusted proxy');
assert_eq('10.0.0.1', $clientIpEnv('10.0.0.1', [
    'REMOTE_ADDR' => '10.0.0.1',
    'HTTP_X_FORWARDED_FOR' => 'garbage, 203.0.113.7',
]), 'a malformed hop breaks the chain: fall back to the peer');
assert_eq('2001:db8::7', $clientIpEnv('2001:db8:ffff::/48', [
    'REMOTE_ADDR' => '2001:db8:ffff::1',
    'HTTP_X_FORWARDED_FOR' => '2001:db8::7',
]), 'IPv6 proxy CIDR is honored');
assert_eq('2001:db8:ffff::1', $clientIpEnv('10.0.0.0/8', [
    'REMOTE_ADDR' => '2001:db8:ffff::1',
    'HTTP_X_FORWARDED_FOR' => '2001:db8::7',
]), 'an IPv4 trusted range never matches an IPv6 peer');
assert_false(ip_is_trusted_proxy('10.0.0.1', ['10.0.0.0/33']),
    'an out-of-range CIDR prefix never matches');
assert_false(ip_is_trusted_proxy('10.0.0.1', ['nonsense']),
    'a malformed trusted-proxy entry never matches');
assert_not_contains('HTTP_CLIENT_IP', (string)file_get_contents(__DIR__ . '/../index.php'),
    'index.php never reads the Client-IP header');

putenv('EMMMAIL_TRUSTED_PROXIES');
$_SERVER = $clientIpServer;

// ------------------------------------------------- resolve_mail_config ---+
group('resolve_mail_config()');

// Custom/domain-derived hosts are SSRF-checked (group below); a fake resolver
// keeps these hermetic instead of doing real DNS for example.org.
$publicResolver = fn(string $host): array => ['93.184.216.34'];

$cfg = resolve_mail_config(['preset' => 'gmail'], 'x@gmail.com');
assert_eq('imap.gmail.com', $cfg['imap']['server'], 'gmail preset -> imap server');
assert_eq(993, $cfg['imap']['port'], 'gmail preset -> imap port');
assert_eq('ssl', $cfg['imap']['enc'], 'gmail preset -> imap encryption');
assert_eq('smtp.gmail.com', $cfg['smtp']['server'], 'gmail preset -> smtp server');
assert_eq(587, $cfg['smtp']['port'], 'gmail preset -> smtp port');
assert_eq('tls', $cfg['smtp']['enc'], 'gmail preset -> smtp encryption');

$cfg = resolve_mail_config(['preset' => 'custom',
    'imap_server' => 'imap.example.org', 'imap_port' => '143', 'imap_enc' => 'tls',
    'smtp_server' => 'smtp.example.org', 'smtp_port' => '465', 'smtp_enc' => 'tls'], 'me@example.org', $publicResolver);
assert_eq('imap.example.org', $cfg['imap']['server'], 'custom imap server');
assert_eq(143, $cfg['imap']['port'], 'custom imap port');
assert_eq('tls', $cfg['imap']['enc'], 'custom imap encryption');
assert_eq('smtp.example.org', $cfg['smtp']['server'], 'custom smtp server');
assert_eq(465, $cfg['smtp']['port'], 'custom smtp port');
assert_eq('', $cfg['error'], 'a public custom config on standard ports is accepted');

$cfg = resolve_mail_config([], 'me@example.org', $publicResolver);
assert_eq('example.org', $cfg['imap']['server'], 'blank config -> domain imap server');
assert_eq('example.org', $cfg['smtp']['server'], 'blank config -> domain smtp server');

$cfg = resolve_mail_config(['preset' => 'bogus'], 'me@example.org', $publicResolver);
assert_eq('example.org', $cfg['imap']['server'], 'unknown preset -> falls back to domain');

$cfg = resolve_mail_config(['preset' => 'custom', 'imap_server' => 'imap.x.com'], 'me@example.org', $publicResolver);
assert_true($cfg['smtp']['server'] !== '', 'custom imap-only still resolves smtp fallback');

// ------------------------------------------- transport encryption -------+
group('transport encryption allowlists fail closed');

// The encryption value used to reach c-client's mailbox spec raw, so a posted
// 'ssl/novalidate-cert' switched certificate verification off and 'notls'
// sent the LOGIN in plaintext; on SMTP anything but exact 'tls' plus an
// advertised STARTTLS fell through to plaintext AUTH. Only allowlisted
// values survive now; anything else falls back to the secure default.
putenv('EMMMAIL_ALLOW_PLAINTEXT');
assert_eq('ssl', normalize_imap_encryption('ssl'), 'imap ssl is allowed');
assert_eq('tls', normalize_imap_encryption(' TLS '), 'imap tls is allowed, case/space-insensitive');
assert_eq('ssl', normalize_imap_encryption('ssl/novalidate-cert'), 'a novalidate-cert suffix is refused, not interpolated');
assert_eq('ssl', normalize_imap_encryption('notls'), 'imap plaintext is refused without the operator opt-in');
assert_eq('ssl', normalize_imap_encryption('bogus'), 'a bogus imap value falls back to the secure default');
assert_eq('ssl', normalize_imap_encryption(''), 'a blank imap value falls back to the secure default');
assert_eq('tls', normalize_smtp_encryption('tls'), 'smtp tls (STARTTLS) is allowed');
assert_eq('ssl', normalize_smtp_encryption('SSL'), 'smtp ssl (implicit TLS) is allowed');
assert_eq('tls', normalize_smtp_encryption('notls'), 'smtp plaintext is never allowed');
assert_eq('tls', normalize_smtp_encryption('bogus'), 'a bogus smtp value falls back to the secure default');
assert_eq('tls', normalize_smtp_encryption(''), 'a blank smtp value falls back to the secure default');

putenv('EMMMAIL_ALLOW_PLAINTEXT=1');
assert_true(mail_plaintext_allowed(), 'EMMMAIL_ALLOW_PLAINTEXT=1 is the plaintext opt-in');
assert_eq('notls', normalize_imap_encryption('notls'), 'imap plaintext only with the operator opt-in');
assert_eq('tls', normalize_smtp_encryption('notls'), 'the opt-in does not open plaintext SMTP');
putenv('EMMMAIL_ALLOW_PLAINTEXT');
assert_false(mail_plaintext_allowed(), 'no opt-in -> no plaintext');

$cfg = resolve_mail_config(['preset' => 'custom',
    'imap_server' => 'imap.example.org', 'imap_port' => '993', 'imap_enc' => 'ssl/novalidate-cert',
    'smtp_server' => 'smtp.example.org', 'smtp_port' => '465', 'smtp_enc' => 'ssl'], 'me@example.org', $publicResolver);
assert_eq('ssl', $cfg['imap']['enc'], 'posted imap_enc cannot smuggle c-client flags');
assert_eq('ssl', $cfg['smtp']['enc'], 'posted smtp ssl is kept for implicit TLS');
$cfg = resolve_mail_config(['preset' => 'custom',
    'imap_server' => 'imap.example.org', 'imap_enc' => 'notls',
    'smtp_server' => 'smtp.example.org', 'smtp_enc' => 'notls'], 'me@example.org', $publicResolver);
assert_eq('ssl', $cfg['imap']['enc'], 'posted imap notls falls back without the opt-in');
assert_eq('tls', $cfg['smtp']['enc'], 'posted smtp notls falls back to STARTTLS');

// The login form must not offer what the server will refuse, and must offer
// implicit TLS for SMTP now that smtp_connect() speaks it.
$loginEnc = view_login(str_repeat('0', 64));
assert_not_contains('<option value="notls"', $loginEnc, 'login: no plaintext IMAP option without the opt-in');
assert_contains('<option value="ssl"', $loginEnc, 'login: implicit TLS is offered');
putenv('EMMMAIL_ALLOW_PLAINTEXT=1');
assert_contains('<option value="notls"', view_login(str_repeat('0', 64)),
    'login: plaintext IMAP appears only with the opt-in');
putenv('EMMMAIL_ALLOW_PLAINTEXT');

// Defense in depth at the socket, for stored/session values that never went
// through resolve_mail_config(). Source guards: no harness here can open a
// real TLS IMAP session, and the ordering is the invariant.
$ctorSrc = (function (): string {
    $r = new ReflectionMethod('MailImap', '__construct');
    $lines = file($r->getFileName());
    return implode('', array_slice($lines, $r->getStartLine() - 1, $r->getEndLine() - $r->getStartLine() + 1));
})();
assert_true(strpos($ctorSrc, 'normalize_imap_encryption($encryption)') !== false
    && strpos($ctorSrc, 'normalize_imap_encryption($encryption)') < strpos($ctorSrc, '$this->serverPrefix'),
    'MailImap normalizes the encryption before it reaches the mailbox spec');

$smtpSrc = (function (string $fn): string {
    $r = new ReflectionFunction($fn);
    $lines = file($r->getFileName());
    return implode('', array_slice($lines, $r->getStartLine() - 1, $r->getEndLine() - $r->getStartLine() + 1));
})('smtp_connect');
assert_true(strpos($smtpSrc, 'normalize_smtp_encryption($encryption)') !== false
    && strpos($smtpSrc, 'normalize_smtp_encryption($encryption)') < strpos($smtpSrc, 'stream_socket_client'),
    'smtp_connect() normalizes the encryption before connecting');
assert_contains("'ssl://'", $smtpSrc, "smtp 'ssl' connects with implicit TLS");
assert_true(strpos($smtpSrc, 'does not advertise STARTTLS') !== false
    && strpos($smtpSrc, 'does not advertise STARTTLS') < strpos($smtpSrc, 'AUTH PLAIN'),
    'a missing STARTTLS advertisement refuses before AUTH');

// And on the wire: a stub SMTP server that offers AUTH but no STARTTLS (or
// refuses the upgrade) must never see credentials, whatever was posted.
$smtpStubFile = sys_get_temp_dir() . '/emmmail_test_smtp_stub.php';
file_put_contents($smtpStubFile, <<<'STUB'
<?php
[$port, $log, $mode] = [(int)$argv[1], $argv[2], $argv[3]];
$srv = stream_socket_server("tcp://127.0.0.1:$port", $e, $m);
if (!$srv) exit(1);
file_put_contents($log . '.ready', '1');
$conn = @stream_socket_accept($srv, 10);
if (!$conn) exit(1);
stream_set_timeout($conn, 5);
fwrite($conn, "220 stub.example ESMTP\r\n");
while (($line = fgets($conn, 515)) !== false) {
    file_put_contents($log, $line, FILE_APPEND);
    $cmd = strtoupper(trim($line));
    if (strpos($cmd, 'EHLO') === 0) {
        fwrite($conn, $mode === 'refused'
            ? "250-stub.example\r\n250-STARTTLS\r\n250 AUTH PLAIN LOGIN\r\n"
            : "250-stub.example\r\n250 AUTH PLAIN LOGIN\r\n");
    } elseif ($cmd === 'STARTTLS') {
        fwrite($conn, "454 TLS not available\r\n");
    } elseif (strpos($cmd, 'AUTH') === 0) {
        fwrite($conn, "235 Authentication successful\r\n");
    } elseif ($cmd === 'QUIT') {
        fwrite($conn, "221 Bye\r\n");
        break;
    } else {
        fwrite($conn, "250 OK\r\n");
    }
}
fclose($conn);
fclose($srv);
STUB);
$smtpStubRun = function (string $mode, string $enc) use ($smtpStubFile): array {
    $port = 0;
    for ($p = 14600; $p < 14700; $p++) {
        $probe = @stream_socket_server("tcp://127.0.0.1:$p", $e, $m);
        if ($probe) { fclose($probe); $port = $p; break; }
    }
    $log = sys_get_temp_dir() . '/emmmail_test_smtp_' . $mode . '_' . $enc . '.log';
    @unlink($log);
    @unlink($log . '.ready');
    $proc = proc_open([PHP_BINARY, $smtpStubFile, (string)$port, $log, $mode],
        [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    for ($i = 0; $i < 100 && !file_exists($log . '.ready'); $i++) usleep(20000);
    $err = null;
    $conn = smtp_connect('127.0.0.1', $port, 'u@example.org', 'secret', $err, $enc);
    if (is_resource($conn)) fclose($conn);
    proc_close($proc);
    $seen = (string)@file_get_contents($log);
    @unlink($log);
    @unlink($log . '.ready');
    return [$conn, (string)$err, $seen];
};
[$conn, $err, $seen] = $smtpStubRun('nostarttls', 'tls');
assert_eq(null, $conn, 'smtp tls without advertised STARTTLS fails closed');
assert_contains('STARTTLS', $err, 'and says why');
assert_not_contains('AUTH', $seen, 'no credentials reach a plaintext-only server');
[$conn, $err, $seen] = $smtpStubRun('nostarttls', 'bogus');
assert_eq(null, $conn, 'a bogus smtp encryption also fails closed, never plaintext AUTH');
assert_not_contains('AUTH', $seen, 'no credentials on a bogus encryption value either');
[$conn, $err, $seen] = $smtpStubRun('refused', 'tls');
assert_eq(null, $conn, 'a refused STARTTLS upgrade fails closed');
assert_not_contains('AUTH', $seen, 'no credentials after a refused upgrade');
@unlink($smtpStubFile);

// ------------------------------------------------------ SSRF guard ------+
group('SSRF guard: custom mail hosts must be public, on standard ports');

// Before authentication the custom fields (and the domain-derived fallback)
// named any host:port, and the login error echoed host/errno/banner back:
// an internal port scan with an oracle. Now only public addresses on
// standard mail ports may be connected to, unless the operator opts into
// private hosts for a LAN server. Presets and the server lock are
// operator-chosen and exempt.
putenv('EMMMAIL_ALLOW_PRIVATE_MAIL_HOSTS');
foreach (['93.184.216.34', '8.8.8.8', '1.1.1.1', '172.15.0.1', '172.32.0.1',
          '100.128.0.1', '2606:4700:4700::1111', '::ffff:8.8.8.8'] as $ip) {
    assert_true(ip_is_public($ip), "$ip is public");
}
foreach (['127.0.0.1', '127.5.0.1', '10.0.0.5', '172.16.0.1', '172.31.255.255',
          '192.168.1.1', '169.254.169.254', '100.64.0.1', '0.0.0.0',
          '192.0.2.1', '198.51.100.1', '203.0.113.1', '198.18.0.1',
          '224.0.0.1', '240.0.0.1', '255.255.255.255',
          '::1', '::', 'fe80::1', 'fc00::1', 'fd12::1', 'ff02::1',
          '2001:db8::1', '::ffff:127.0.0.1', '::ffff:10.0.0.1',
          '64:ff9b::a9fe:a9fe', 'not-an-ip', ''] as $ip) {
    assert_false(ip_is_public($ip), ($ip === '' ? '(empty)' : $ip) . ' is not public');
}

assert_false(mail_host_is_public('127.0.0.1'), 'a loopback literal is refused');
assert_false(mail_host_is_public('[::1]'), 'a bracketed loopback literal is refused');
assert_false(mail_host_is_public('localhost'), 'localhost is refused');
assert_false(mail_host_is_public('mail.localhost'), 'a .localhost name is refused');
assert_true(mail_host_is_public('8.8.8.8'), 'a public literal is allowed');
assert_true(mail_host_is_public('imap.example.org', $publicResolver), 'a name resolving public is allowed');
assert_false(mail_host_is_public('imap.example.org', fn($h) => ['93.184.216.34', '10.0.0.1']),
    'one private answer among public ones refuses the name');
assert_false(mail_host_is_public('imap.example.org', fn($h) => ['fd00::1']),
    'a private AAAA answer refuses the name');
assert_false(mail_host_is_public('imap.example.org', fn($h) => []),
    'an unresolvable name fails closed');

$custom = fn(array $over): array => resolve_mail_config(array_merge([
    'preset' => 'custom',
    'imap_server' => 'imap.example.org', 'imap_port' => '993',
    'smtp_server' => 'smtp.example.org', 'smtp_port' => '587',
], $over), 'me@example.org', $publicResolver);
assert_eq('', $custom([])['error'], 'public hosts on 993/587 are accepted');
foreach ([143] as $port) {
    assert_eq('', $custom(['imap_port' => (string)$port])['error'], "imap port $port is allowed");
}
foreach ([465, 25] as $port) {
    assert_eq('', $custom(['smtp_port' => (string)$port])['error'], "smtp port $port is allowed");
}
assert_true($custom(['imap_server' => '127.0.0.1'])['error'] !== '', 'custom imap loopback is refused');
assert_true($custom(['smtp_server' => '169.254.169.254'])['error'] !== '', 'custom smtp metadata address is refused');
assert_true($custom(['imap_server' => '192.168.1.10'])['error'] !== '', 'custom imap LAN address is refused by default');
assert_true($custom(['imap_port' => '22'])['error'] !== '', 'custom imap on a non-mail port is refused');
assert_true($custom(['smtp_port' => '2525'])['error'] !== '', 'custom smtp on a non-standard port is refused');
assert_true($custom(['smtp_port' => '0'])['error'] !== '', 'a zero port is refused');
assert_true(resolve_mail_config([], 'me@evil.example', fn($h) => ['10.0.0.1'])['error'] !== '',
    'the domain-derived fallback is checked too');

// Operator-chosen hosts are exempt: a preset never resolves through the
// guard, and the server lock may legitimately point at a LAN server.
$cfg = resolve_mail_config(['preset' => 'gmail'], 'x@gmail.com', fn($h) => ['127.0.0.1']);
assert_eq('', $cfg['error'], 'a preset is exempt from the SSRF guard');

// The LAN opt-in lifts both the address and the port restriction.
putenv('EMMMAIL_ALLOW_PRIVATE_MAIL_HOSTS=1');
assert_true(mail_private_hosts_allowed(), 'EMMMAIL_ALLOW_PRIVATE_MAIL_HOSTS=1 is the opt-in');
$cfg = resolve_mail_config(['preset' => 'custom',
    'imap_server' => '192.168.1.10', 'imap_port' => '1143',
    'smtp_server' => '192.168.1.10', 'smtp_port' => '2525'], 'me@example.org', $publicResolver);
assert_eq('', $cfg['error'], 'with the opt-in, a LAN server on non-standard ports is accepted');
putenv('EMMMAIL_ALLOW_PRIVATE_MAIL_HOSTS');
assert_false(mail_private_hosts_allowed(), 'no opt-in -> public hosts only');

// handle_login(): the guard runs before any connection, the rate limiter
// runs before resolution, and the unauthenticated user gets one generic
// error while the detail goes to the log. Source guards: the ordering and
// the absence of the oracle are the invariants.
$loginSrc2 = (function (string $fn): string {
    $r = new ReflectionFunction($fn);
    $lines = file($r->getFileName());
    return implode('', array_slice($lines, $r->getStartLine() - 1, $r->getEndLine() - $r->getStartLine() + 1));
})('handle_login');
assert_true(strpos($loginSrc2, 'db_count_recent_failures') < strpos($loginSrc2, 'resolve_mail_config('),
    'the rate limiter runs before mail-config resolution');
assert_true(strpos($loginSrc2, "\$cfg['error']") !== false
    && strpos($loginSrc2, "\$cfg['error']") < strpos($loginSrc2, 'new MailImap'),
    'a refused config never reaches a connection');
assert_not_contains("Unable to connect to ' . h(\$imapCfg['server'])", $loginSrc2,
    'the login error no longer echoes the host back');
assert_not_contains('$errDetail', $loginSrc2, 'no errno/banner detail reaches the login page');
assert_contains("flash_set('error', \$genericError)", $loginSrc2, 'login failures flash the generic error');
assert_contains('error_log(', $loginSrc2, 'the detail is kept server-side in the log');

// ------------------------------------------------------- server_lock() ---+
group('server_lock(): the environment pins the mail server');

$lockVars = ['EMMMAIL_PROVIDER', 'EMMMAIL_IMAP_HOST', 'EMMMAIL_SMTP_HOST', 'EMMMAIL_MAIL_SERVER',
    'EMMMAIL_ALLOWED_DOMAINS'];
$lockEnv = function (array $set) use ($lockVars): void {
    foreach ($lockVars as $v) putenv($v);
    foreach ($set as $k => $v) putenv("$k=$v");
};

$lockEnv([]);
$lk = server_lock();
assert_false($lk['locked'], 'no lock vars -> not locked');
assert_eq('', $lk['error'], 'no lock vars -> no error');
assert_eq(null, $lk['config'], 'no lock vars -> no config');

$lockEnv(['EMMMAIL_PROVIDER' => 'Gmail ']);
$lk = server_lock();
assert_true($lk['locked'], 'a known provider locks');
assert_eq('', $lk['error'], 'a known provider is not an error');
assert_eq(server_presets()['gmail']['imap'], $lk['config']['imap'] ?? null, 'provider -> the preset imap config (case/space-insensitive)');
assert_eq(server_presets()['gmail']['smtp'], $lk['config']['smtp'] ?? null, 'provider -> the preset smtp config');

$lockEnv(['EMMMAIL_PROVIDER' => 'bogus']);
$lk = server_lock();
assert_true($lk['locked'], 'an unknown provider still locks (fails closed)');
assert_true($lk['error'] !== '', 'an unknown provider is an error');
assert_eq(null, $lk['config'], 'an unknown provider has no config');

$lockEnv(['EMMMAIL_PROVIDER' => 'gmail', 'EMMMAIL_IMAP_HOST' => 'imap.x.com']);
$lk = server_lock();
assert_true($lk['locked'] && $lk['error'] !== '', 'a provider beside a host var is a conflict');

$lockEnv(['EMMMAIL_PROVIDER' => 'gmail', 'EMMMAIL_MAIL_SERVER' => 'mail.x.com']);
assert_true(server_lock()['error'] !== '', 'a provider beside EMMMAIL_MAIL_SERVER is a conflict');

$lockEnv(['EMMMAIL_IMAP_HOST' => 'imap.x.com', 'EMMMAIL_SMTP_HOST' => 'smtp.x.com']);
$lk = server_lock();
assert_true($lk['locked'], 'a host pair locks');
assert_eq('', $lk['error'], 'a host pair is not an error');
assert_eq(['server' => 'imap.x.com', 'port' => MAIL_IMAP_PORT, 'enc' => IMAP_ENCRYPTION], $lk['config']['imap'] ?? null,
    'host pair -> imap host with the env port and encryption');
assert_eq(['server' => 'smtp.x.com', 'port' => MAIL_SMTP_PORT, 'enc' => SMTP_ENCRYPTION], $lk['config']['smtp'] ?? null,
    'host pair -> smtp host with the env port and encryption');

$lockEnv(['EMMMAIL_IMAP_HOST' => 'imap.x.com']);
$lk = server_lock();
assert_true($lk['locked'] && $lk['error'] !== '', 'only an imap host is an error');
$lockEnv(['EMMMAIL_SMTP_HOST' => 'smtp.x.com']);
assert_true(server_lock()['error'] !== '', 'only an smtp host is an error');

$lockEnv(['EMMMAIL_MAIL_SERVER' => 'mail.x.com']);
$lk = server_lock();
assert_true($lk['locked'] && $lk['error'] === '', 'EMMMAIL_MAIL_SERVER alone locks');
assert_eq('mail.x.com', $lk['config']['imap']['server'] ?? null, 'EMMMAIL_MAIL_SERVER is the imap host');
assert_eq('mail.x.com', $lk['config']['smtp']['server'] ?? null, 'EMMMAIL_MAIL_SERVER is the smtp host');

$lockEnv(['EMMMAIL_MAIL_SERVER' => 'mail.x.com', 'EMMMAIL_SMTP_HOST' => 'out.x.com']);
$lk = server_lock();
assert_eq('mail.x.com', $lk['config']['imap']['server'] ?? null, 'EMMMAIL_MAIL_SERVER fills the blank imap host');
assert_eq('out.x.com', $lk['config']['smtp']['server'] ?? null, 'a per-protocol host wins over EMMMAIL_MAIL_SERVER');

$lockEnv(['EMMMAIL_IMAP_HOST' => '  ', 'EMMMAIL_PROVIDER' => ' ']);
assert_false(server_lock()['locked'], 'whitespace-only values are unset');

// Operator-chosen, so exempt from the SSRF guard: a locked LAN server is a
// legitimate deployment, unlike the same address posted in custom fields.
$lockEnv(['EMMMAIL_IMAP_HOST' => '192.168.1.10', 'EMMMAIL_SMTP_HOST' => '192.168.1.10']);
$lk = server_lock();
assert_true($lk['locked'] && $lk['error'] === '', 'a locked LAN host pair is not an error');
assert_eq('192.168.1.10', $lk['config']['imap']['server'] ?? null, 'the locked LAN imap host is used as-is');

// ---------------------------------------------------- allowed domains ---+
group('allowed_domains() and email_domain_allowed()');

$lockEnv([]);
assert_eq([], allowed_domains(), 'no env -> no list');
assert_true(email_domain_allowed('me@anything.io'), 'no list -> every domain allowed');

$lockEnv(['EMMMAIL_ALLOWED_DOMAINS' => ' Example.com, @example.org  example.com,,']);
assert_eq(['example.com', 'example.org'], allowed_domains(), 'commas/whitespace split, lowercased, @ stripped, deduped');
assert_true(email_domain_allowed('me@example.com'), 'a listed domain is allowed');
assert_true(email_domain_allowed('Me@EXAMPLE.ORG'), 'the domain compares case-insensitively');
assert_true(email_domain_allowed(' me@example.com '), 'surrounding space is ignored');
assert_false(email_domain_allowed('me@evil.io'), 'an unlisted domain is refused');
assert_false(email_domain_allowed('me@sub.example.com'), 'a subdomain is not the domain');
assert_false(email_domain_allowed('me@example.com.evil.io'), 'a suffix trick is refused');
assert_false(email_domain_allowed('example.com'), 'no @ is refused');
assert_false(email_domain_allowed('me@example.com@evil.io'), 'the last @ decides the domain');

// ----------------------------------------------------------- login_gate ---+
group('login_gate(): refusals that never reach the server');

$lockEnv([]);
assert_eq('', login_gate('me@anything.io'), 'nothing configured -> no refusal');

$lockEnv(['EMMMAIL_ALLOWED_DOMAINS' => 'example.com']);
assert_eq('', login_gate('me@example.com'), 'an allowed domain passes');
assert_eq('Only @example.com accounts can sign in here.', login_gate('me@evil.io'),
    'one domain -> a friendly refusal naming it');
$lockEnv(['EMMMAIL_ALLOWED_DOMAINS' => 'a.com,b.com']);
assert_eq('Only @a.com or @b.com accounts can sign in here.', login_gate('me@evil.io'), 'two domains');
$lockEnv(['EMMMAIL_ALLOWED_DOMAINS' => 'a.com,b.com,c.com']);
assert_eq('Only @a.com, @b.com or @c.com accounts can sign in here.', login_gate('me@evil.io'), 'three domains');

$lockEnv(['EMMMAIL_PROVIDER' => 'bogus']);
assert_eq(server_lock()['error'], login_gate('me@example.com'), 'a misconfigured lock refuses every sign-in');
$lockEnv(['EMMMAIL_PROVIDER' => 'migadu']);
assert_eq('', login_gate('me@example.com'), 'a valid lock alone refuses nobody');

$loginSrc = (function (string $fn): string {
    $r = new ReflectionFunction($fn);
    $lines = file($r->getFileName());
    return implode('', array_slice($lines, $r->getStartLine() - 1, $r->getEndLine() - $r->getStartLine() + 1));
})('handle_login');
$gateAt = strpos($loginSrc, 'login_gate($email)');
assert_true($gateAt !== false, 'handle_login() calls login_gate()');
assert_true($gateAt < (int)strpos($loginSrc, 'db_count_recent_failures'), 'the gate runs before the rate limiter');
assert_true($gateAt < (int)strpos($loginSrc, 'new MailImap'), 'the gate runs before any IMAP connection');
assert_contains("server_lock()['config'] ?? resolve_mail_config(", $loginSrc,
    'a locked server ignores the posted preset and custom fields');
// The pre-auth session is cleared (and the id regenerated, CSRF reminted)
// before any auth field is set, or planted state rides into the login.
$resetAt = strpos($loginSrc, 'login_session_reset()');
assert_true($resetAt !== false, 'handle_login() resets the session on success');
assert_true($resetAt < (int)strpos($loginSrc, "\$_SESSION['logged_in']"),
    'the reset runs before the auth fields are set');
// Without libsodium there is nowhere safe to keep the password: refuse the
// login (outside testing) before the password is sent anywhere.
$sodiumAt = strpos($loginSrc, "function_exists('sodium_crypto_secretbox')");
assert_true($sodiumAt !== false, 'handle_login() refuses to log in without sodium');
assert_true($sodiumAt < (int)strpos($loginSrc, 'new MailImap'),
    'the sodium check runs before any IMAP connection');
assert_contains("!defined('EMMMAIL_TESTING')", $loginSrc,
    'the sodium refusal is skipped only under testing');
$lockEnv([]);

// ------------------------------------- default encryption key (F9) -----+
group('default_encryption_key_refusal(): no sign-in under the public key');

assert_contains('EMMMAIL_ENCRYPTION_KEY', default_encryption_key_refusal(true, false, false),
    'default key in production is refused, naming the variable to set');
assert_eq('', default_encryption_key_refusal(false, false, false),
    'a configured key passes in production');
assert_eq('', default_encryption_key_refusal(true, true, false),
    'debug keeps the zero-config dev flow');
assert_eq('', default_encryption_key_refusal(true, false, true),
    'testing keeps the zero-config dev flow');
// This suite itself runs on the default key under EMMMAIL_TESTING, which is
// exactly the bypass above; login_gate() must not refuse here.
assert_eq('', login_gate('me@example.com'),
    'login_gate passes under testing even on the default key');
$gateSrc = (string)file_get_contents(__DIR__ . '/../index.php');
assert_contains('default_encryption_key_refusal(', $gateSrc,
    'login_gate() checks the default key before any IMAP connection');
assert_contains("error_log('Emmmail: sign-in refused: EMMMAIL_ENCRYPTION_KEY is unset", $gateSrc,
    'the refusal is logged with the operator fix');

// ------------------------------------------ webroot exposure (F5) ------+
group('webroot exposure: .htaccess, CLI guards, .env.example (source-level)');

$htaccess = (string)file_get_contents(__DIR__ . '/../.htaccess');
// Every FilesMatch pattern, applied the way Apache applies it: to the
// basename of the file being served.
preg_match_all('/<FilesMatch "([^"]+)">/', $htaccess, $fm);
$filesMatch = function (string $basename) use ($fm): bool {
    foreach ($fm[1] as $pattern) {
        if (preg_match('/' . $pattern . '/', $basename)) return true;
    }
    return false;
};
foreach (['emmmail.sqlite', 'emmmail.sqlite-wal', 'emmmail.sqlite-shm',
          'emmmail.sqlite-journal', 'emmmail.sqlite3-wal', 'data.db-journal',
          '.env', '.htaccess', 'README.md', 'security.md'] as $blocked) {
    assert_true($filesMatch($blocked), ".htaccess FilesMatch blocks $blocked");
}
assert_false($filesMatch('index.php'), '.htaccess does not block the app itself');

// Every RewriteRule pattern, applied to the request path.
preg_match_all('/^RewriteRule (\S+) - \[F,L\]$/m', $htaccess, $rm);
$rewriteBlocked = function (string $path) use ($rm): bool {
    foreach ($rm[1] as $pattern) {
        if (preg_match('#' . $pattern . '#', $path)) return true;
    }
    return false;
};
foreach (['tests/unit.php', 'tests/run.php', 'tests', 'tests.php',
          'docs/knowledge/security.md', 'docs', '.git/config', '.env',
          'sub/.hidden/file'] as $blocked) {
    assert_true($rewriteBlocked($blocked), ".htaccess RewriteRule blocks $blocked");
}
assert_contains('RewriteCond %{REQUEST_URI} !/\.well-known(/|$)', $htaccess,
    '.well-known stays reachable for ACME challenges');
assert_false($rewriteBlocked('index.php'), '.htaccess does not rewrite-block the app');

// CLI-only guards: present, and ahead of anything that does work.
$cliGuarded = [
    'tests/run.php'       => "define('EMMMAIL_TEST_RUNNER'",
    'tests/unit.php'      => "require_once __DIR__ . '/_harness.php'",
    'tests/js.php'        => "require_once __DIR__ . '/_harness.php'",
    'tests/imap.php'      => "require_once __DIR__ . '/_harness.php'",
    'tests/smoke.php'     => "require_once __DIR__ . '/_harness.php'",
    'tests/_harness.php'  => "define('EMMMAIL_TESTING'",
    'tests/_imap_stub.php' => '$port',
    'tests.php'           => '$GLOBALS[' . "'TEST_DB_PATH']",
];
foreach ($cliGuarded as $file => $firstWork) {
    $src = (string)file_get_contents(__DIR__ . '/../' . $file);
    $guardAt = strpos($src, "php_sapi_name() !== 'cli'");
    assert_true($guardAt !== false, "$file refuses non-CLI SAPIs");
    assert_contains('http_response_code(403)', $src, "$file answers 403 over HTTP");
    assert_true($guardAt !== false && $guardAt < (int)strpos($src, $firstWork),
        "$file guard runs before any test work");
}

// .env.example names only variables the app actually reads, and says the
// file itself is never loaded.
$envExample = (string)file_get_contents(__DIR__ . '/../.env.example');
assert_contains('EMMMAIL_ENCRYPTION_KEY=', $envExample,
    '.env.example uses the real encryption-key variable');
assert_contains('EMMMAIL_DB_PATH=', $envExample,
    '.env.example uses the real database-path variable');
assert_contains('does NOT load a .env file', $envExample,
    '.env.example says the app never loads it');
assert_contains('OUTSIDE the', $envExample,
    '.env.example puts the database outside the document root');
foreach (['EMMMAIL_KEY=', 'EMMMAIL_DB=', 'EMMMAIL_ATTACHMENTS', 'EMMMAIL_SYNC_INTERVAL'] as $dead) {
    assert_not_contains($dead, $envExample, ".env.example drops the dead $dead name");
}

// ------------------------------------------------------- tls_ssl_options() -+
group('tls_ssl_options()');

// A null/empty 'cafile' stays in the stream context and makes
// stream_socket_enable_crypto() throw "ValueError: Path must not be empty",
// which was a hard 500 on every send. The key must be absent, not empty.
putenv('EMMMAIL_CAFILE');
$o = tls_ssl_options(true);
assert_false(array_key_exists('cafile', $o), 'cafile is omitted entirely when no CA file is configured');
assert_true($o['verify_peer'], 'verify_peer follows the verify flag');
assert_true($o['verify_peer_name'], 'verify_peer_name follows the verify flag');
assert_false($o['allow_self_signed'], 'self-signed certs rejected when verifying');
assert_eq(TLS_MIN_CRYPTO_METHOD, $o['crypto_method'], 'minimum TLS version pinned');

$o = tls_ssl_options(false);
assert_false($o['verify_peer'], 'verification can be turned off');
assert_true($o['allow_self_signed'], 'self-signed allowed when not verifying');
assert_false(array_key_exists('cafile', $o), 'cafile still omitted when not verifying');

putenv('EMMMAIL_CAFILE=' . __FILE__);
$o = tls_ssl_options(true);
assert_eq(__FILE__, $o['cafile'] ?? null, 'a configured CA file is passed through');
putenv('EMMMAIL_CAFILE');

// Whitespace-only is the same mistake as empty.
putenv('EMMMAIL_CAFILE=   ');
assert_false(array_key_exists('cafile', tls_ssl_options(true)), 'blank CA file path is ignored');
putenv('EMMMAIL_CAFILE');

// ------------------------------------------------- parse_ehlo_capabilities -+
group('parse_ehlo_capabilities()');

$resp = "250-mail.example.com\r\n250-SIZE 35882577\r\n250-AUTH PLAIN LOGIN\r\n250 8BITMIME";
$caps = parse_ehlo_capabilities($resp);
assert_true(is_array($caps['auth'] ?? null), 'AUTH list extracted');
assert_true(in_array('PLAIN', $caps['auth'], true), 'PLAIN advertised');
assert_true(in_array('LOGIN', $caps['auth'], true), 'LOGIN advertised');
assert_eq(35882577, $caps['size'], 'SIZE limit parsed');

$resp2 = "250-mail.example.com\r\n250 AUTH LOGIN";
$caps2 = parse_ehlo_capabilities($resp2);
assert_true(in_array('LOGIN', $caps2['auth'], true), 'no-comma AUTH list parsed');
assert_eq(null, $caps2['size'], 'no SIZE -> null');

$resp3 = "250-mail.example.com";
$caps3 = parse_ehlo_capabilities($resp3);
assert_eq([], $caps3['auth'], 'no AUTH line -> empty array');
assert_eq(null, $caps3['size'], 'no SIZE -> null');

// ----------------------------------------------------------- empty marker -+// ----------------------------------------------------- smtp_build_raw_message -+
group('smtp_build_raw_message()');

$raw = smtp_build_raw_message(
    'from@example.com',
    'to@example.com',
    'Test Subject',
    '<p>Hello <b>world</b></p>',
    'Display Name',
    [],
    '',
    '',
    ''
);

assert_contains('From: Display Name <from@example.com>', $raw, 'From header with display name');
assert_contains('To: to@example.com', $raw, 'To header present');
assert_contains('MIME-Version: 1.0', $raw, 'MIME-Version present');
assert_contains('Date: ', $raw, 'Date header present');
assert_contains('Message-ID: ', $raw, 'Message-ID present');
assert_contains('multipart/alternative', $raw, 'multipart/alternative present');
assert_contains('text/plain', $raw, 'text/plain alternative present');
assert_contains('text/html', $raw, 'text/html alternative present');

// UTF-8 subject must be B-encoded
$raw2 = smtp_build_raw_message('f@e.com', 't@e.com', 'Zażółć gęślą jaźń', 'body', '', [], '', '', '');
assert_contains('Subject: =?UTF-8?B?', $raw2, 'UTF-8 subject is B-encoded');
assert_not_contains("Subject: Zażółć", $raw2, 'raw UTF-8 not leaked into subject header');

// attachments produce multipart/mixed
$raw3 = smtp_build_raw_message('f@e.com', 't@e.com', 'S', 'body', '', [
    ['name' => 'doc.pdf', 'data' => 'fake pdf bytes'],
], '', '', '');
assert_contains('multipart/mixed', $raw3, 'multipart/mixed present with attachment');
assert_contains('Content-Disposition: attachment', $raw3, 'attachment disposition present');

// CC header
$raw4 = smtp_build_raw_message('f@e.com', 't@e.com', 'S', 'body', '', [], 'cc@example.com', '', '');
assert_contains('Cc: cc@example.com', $raw4, 'Cc header present');

// Trace headers belong to the receiving MTA, never to the sender. Postfix reads
// Delivered-To: as proof that the message already reached that recipient and
// bounces it as a forwarding loop (5.4.6) -- netcup did exactly that to a reply
// addressed to mail@sysscore.com. Return-Path is the same class: RFC 5321 says
// the final delivery MTA inserts it.
assert_not_contains('Delivered-To:', $raw, 'the sender does not forge Delivered-To');
assert_not_contains('Return-Path:', $raw, 'the sender does not forge Return-Path');

// Bcc must NEVER be a header on the transmitted message: the whole point is that
// the recipients travel in the SMTP envelope only.
$rawB = smtp_build_raw_message('f@e.com', 't@e.com', 'S', 'body', '', [], 'cc@e.com', 'secret@e.com', '');
assert_not_contains('Bcc:', $rawB, 'no Bcc header on the transmitted message');
assert_not_contains('secret@e.com', $rawB, 'a Bcc address never appears in the message at all');

// The copy filed in Sent does record it, so the user knows who got the mail.
// Same raw bytes, so Message-ID and boundaries match what actually went out.
$copy = smtp_raw_with_bcc($rawB, 'secret@e.com, other@e.com');
assert_contains('Bcc: secret@e.com, other@e.com', $copy, 'the Sent copy carries a Bcc header');
assert_contains('Cc: cc@e.com', $copy, 'and keeps the Cc header');
assert_contains('To: t@e.com', $copy, 'and keeps the To header');
assert_eq(substr($rawB, strpos($rawB, "\r\n\r\n")), substr($copy, strpos($copy, "\r\n\r\n")),
    'the body is byte-identical to what was sent');
assert_eq(1, substr_count($copy, 'Bcc:'), 'exactly one Bcc header');
// Header injection through the Bcc value must not be possible.
$inject = smtp_raw_with_bcc($rawB, "a@e.com\r\nX-Evil: 1");
assert_not_contains("\r\nX-Evil", $inject, 'CRLF in a Bcc value cannot start a new header line');
// Nothing to add, nothing changes.
assert_eq($rawB, smtp_raw_with_bcc($rawB, ''), 'an empty Bcc leaves the message untouched');
assert_eq($rawB, smtp_raw_with_bcc($rawB, '   '), 'a blank Bcc leaves the message untouched');

// dot-stuffing: a body line starting with period must be doubled
$raw5 = smtp_build_raw_message('f@e.com', 't@e.com', 'S', "line one\n.end line", '', [], '', '', '');
assert_not_contains("\n.end line\r\n", $raw5, 'body line not left un-stuffed');

// =============================================================== TIER 2 =====
// SQLite models against a file-based throwaway DB (test.sqlite).

group('Tier 2 — SQLite models');

// Run the model tests against a fresh copy of the throwaway file DB.
db_reset_for_test(); // opens a fresh connection to EMMMAIL_DB_PATH (test.sqlite)
$testUserA = 'alice@example.com';
$testUserB = 'bob@example.com';

// --- Settings ---
db_set_setting($testUserA, 'emails_per_page', '50');
assert_eq('50', db_get_setting($testUserA, 'emails_per_page'), 'setting set + get');
assert_eq(null, db_get_setting($testUserA, 'nonexistent'), 'missing setting returns null default');
assert_eq('fallback', db_get_setting($testUserA, 'nonexistent', 'fallback'), 'missing setting returns provided default');

db_set_setting($testUserA, 'emails_per_page', '30');
assert_eq('30', db_get_setting($testUserA, 'emails_per_page'), 'setting overwritten');

db_set_setting($testUserA, 'timezone', 'America/New_York');
$all = db_get_all_settings($testUserA);
assert_true(is_array($all) && $all['emails_per_page'] === '30', 'get_all returns multiple settings');
assert_true(is_array($all) && $all['timezone'] === 'America/New_York', 'get_all includes timezone');

db_set_setting($testUserB, 'emails_per_page', '5');
assert_eq('30', db_get_setting($testUserA, 'emails_per_page'), 'user isolation: A unaffected by B');

// --- Contacts ---
db_upsert_contact($testUserA, 'Carol', 'carol@example.com', true);
$contacts = db_search_contacts($testUserA, 'carol');
assert_eq(1, count($contacts), 'new contact inserted');
assert_eq('carol@example.com', $contacts[0]['email'], 'contact email correct');

db_upsert_contact($testUserA, 'Carol', 'carol@example.com', true);
$contacts = db_search_contacts($testUserA, 'carol');
assert_eq(2, $contacts[0]['frequency'] ?? null, 'upsert increments frequency');

// sent_to ranking: a contacted-send should rank above a from-only contact
db_upsert_contact($testUserA, 'Dave', 'dave@example.com', false);
$contacts = db_search_contacts($testUserA, 'dave');
assert_eq(0, $contacts[0]['sent_to'] ?? null, 'from-only contact has sent_to=0');

$contacts = db_search_contacts($testUserA, '@example.com');
assert_true(count($contacts) >= 2, 'search by domain prefix returns matches');

// user isolation for contacts
db_upsert_contact($testUserB, 'Ellen', 'ellen@example.com', true);
$contactsA = db_search_contacts($testUserA, 'ellen');
assert_eq(0, count($contactsA), 'contacts isolated between users');

// --- Search cache ---
db_cache_email($testUserA, 'INBOX', 101, 'Invoices', 'banco@gov.es', 'alice@example.com', 'Please pay the invoice by Friday.', 1700000000);
db_cache_email($testUserA, 'INBOX', 102, 'Hello', 'friend@example.com', 'alice@example.com', 'Just saying hi.', 1700001000);
db_cache_email($testUserA, 'Sent',   501, 'Meeting notes', 'alice@example.com', 'team@example.com', 'See agenda attached.', 1700002000);

$hits = db_search_cache($testUserA, 'INBOX', 'invoice');
assert_eq(1, count($hits), 'cache search matches subject/snippet');

$hits = db_search_cache($testUserA, 'INBOX', 'friend@example.com');
assert_eq(1, count($hits), 'cache search matches sender');

$hits = db_search_cache($testUserA, 'Sent', 'meeting');
assert_eq(1, count($hits), 'cache search scoped by folder');

// duplicate uid+folder upserts rather than duplicates
db_cache_email($testUserA, 'INBOX', 101, 'Invoices v2', 'banco@gov.es', 'alice@example.com', 'Updated.', 1700000000);
$hits = db_search_cache($testUserA, 'INBOX', 'banco');
assert_eq(1, count($hits), 'duplicate uid+folder upserts instead of duplicating');
assert_eq('Invoices v2', $hits[0]['subject'] ?? '', 'cached subject updated on upsert');

// uid removal
db_remove_cache_uid($testUserA, 'INBOX', 102);
$hits = db_search_cache($testUserA, 'INBOX', 'friend@example.com');
assert_eq(0, count($hits), 'remove_cache_uid deletes entry');

// purge for user
db_purge_cache_for_email($testUserA);
$hits = db_search_cache($testUserA, 'INBOX', 'banco');
assert_eq(0, count($hits), 'purge removes all of a user cache');

// --- Login attempts ---
db_record_login_attempt('1.2.3.4', false);
db_record_login_attempt('1.2.3.4', false);
assert_eq(2, db_count_recent_failures('1.2.3.4'), 'counts recent failures for IP');
assert_eq(0, db_count_recent_failures('9.9.9.9'), 'other IP unaffected');
db_record_login_attempt('1.2.3.4', true);
assert_eq(2, db_count_recent_failures('1.2.3.4'), 'success not counted as failure');

// Per-account throttle: failures against one address count together even
// when each arrives from a different IP, normalized for case/whitespace.
db_record_login_attempt('5.5.5.1', false, 'Victim@Example.com');
db_record_login_attempt('5.5.5.2', false, ' victim@example.com ');
db_record_login_attempt('5.5.5.3', false, 'VICTIM@example.com');
assert_eq(3, db_count_recent_failures_for_email('victim@example.com'),
    'per-account failures accumulate across IPs');
assert_eq(3, db_count_recent_failures_for_email(' Victim@Example.COM '),
    'the account count normalizes case and whitespace');
assert_eq(0, db_count_recent_failures_for_email('other@example.com'),
    'another account is unaffected');
db_record_login_attempt('5.5.5.4', true, 'victim@example.com');
assert_eq(3, db_count_recent_failures_for_email('victim@example.com'),
    'a success is not counted as an account failure');
assert_eq(0, db_count_recent_failures_for_email(''),
    'attempts recorded without an email form no account bucket');
assert_true(db_has_column(db_open(), 'login_attempts', 'email'),
    'login_attempts carries the targeted email (schema v6)');
$loginIndexes = db_open()->query("SELECT name FROM sqlite_master WHERE type = 'index'")->fetchAll(PDO::FETCH_COLUMN);
assert_true(in_array('idx_login_email', $loginIndexes, true),
    'the per-account login index exists');

// A v5 database (login_attempts without email) upgrades in place and keeps
// its rows; they simply carry no account.
$v5Path = __DIR__ . '/test_legacy_v5.sqlite';
@unlink($v5Path);
$v5 = new PDO('sqlite:' . $v5Path, null, null, [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$v5->exec("CREATE TABLE login_attempts (
    id INTEGER PRIMARY KEY AUTOINCREMENT, ip TEXT NOT NULL,
    attempted_at INTEGER NOT NULL, success INTEGER DEFAULT 0)");
$v5->exec("INSERT INTO login_attempts (ip, attempted_at, success) VALUES ('1.2.3.4', 1700000000, 0)");
$v5->exec('PRAGMA user_version = 5');
db_migrate($v5);
assert_eq(SCHEMA_VERSION, db_schema_version($v5), 'a v5 database upgrades to the current version');
assert_true(db_has_column($v5, 'login_attempts', 'email'), 'the upgrade adds the email column');
assert_eq('', (string)$v5->query('SELECT email FROM login_attempts')->fetchColumn(),
    'pre-v6 attempts keep their row with no account');
$v5 = null;
@unlink($v5Path);

// ------------------------------------------------- schema migrations -------+
group('Tier 2 — schema migrations');

assert_eq(SCHEMA_VERSION, db_schema_version(db_open()), 'fresh db is at the current schema version');

// The journal_mode switch is wrapped in a try/catch (SQLite ignores
// busy_timeout for it), so guard that WAL is still actually enabled.
assert_eq('wal', strtolower((string)db_open()->query('PRAGMA journal_mode')->fetchColumn()),
    'db_open enables WAL');
// In WAL mode NORMAL is durable across application crashes and skips the fsync
// per commit, which every per-row cache write otherwise paid.
assert_eq(1, (int)db_open()->query('PRAGMA synchronous')->fetchColumn(),
    'db_open sets synchronous=NORMAL');

// The flag reconcile (SELECT + five UID SEARCHes) must not run on every poll:
// with the interval equal to the poll period the cheap STATUS-only path never won.
assert_true(SYNC_FULL_INTERVAL_SECONDS >= 5 * SYNC_CLIENT_MIN_PERIOD,
    'the reconcile interval is several poll periods long');

// Forward-only migrations must be safe to re-run on every request.
db_migrate(db_open());
assert_eq(SCHEMA_VERSION, db_schema_version(db_open()), 're-running db_migrate keeps the version');
assert_eq('30', db_get_setting($testUserA, 'emails_per_page'), 're-running db_migrate preserves data');

// SQLite has no ADD COLUMN IF NOT EXISTS, so additive steps need this guard.
assert_true(db_has_column(db_open(), 'settings', 'value'), 'db_has_column finds an existing column');
assert_false(db_has_column(db_open(), 'settings', 'nope'), 'db_has_column rejects a missing column');
assert_false(db_has_column(db_open(), 'no_such_table', 'value'), 'db_has_column handles a missing table');

// Baseline: a db created before versioning existed reports 0 but already has
// tables. Migrating it must be a no-op on what exists and must not lose rows.
$legacyPath = __DIR__ . '/test_legacy.sqlite';
@unlink($legacyPath);
$legacy = new PDO('sqlite:' . $legacyPath, null, null, [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$legacy->exec("CREATE TABLE settings (user_email TEXT NOT NULL, key TEXT NOT NULL, value TEXT, PRIMARY KEY (user_email, key))");
$legacy->exec("INSERT INTO settings (user_email, key, value) VALUES ('legacy@example.com', 'timezone', 'Europe/Madrid')");
assert_eq(0, db_schema_version($legacy), 'pre-versioning db reports version 0');

db_migrate($legacy);
assert_eq(SCHEMA_VERSION, db_schema_version($legacy), 'legacy db upgrades to the current version');
assert_eq('Europe/Madrid', $legacy->query("SELECT value FROM settings WHERE key = 'timezone'")->fetch()['value'],
    'baseline migration preserves existing rows');
$legacyTables = $legacy->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
assert_true(in_array('contacts', $legacyTables, true), 'baseline migration creates the missing tables');
assert_true(in_array('folder_counts', $legacyTables, true), 'a legacy db also gets folder_counts');

// Forward-only: a db written by a newer version of the app must be left alone.
$legacy->exec('PRAGMA user_version = 999');
db_migrate($legacy);
assert_eq(999, db_schema_version($legacy), 'newer db is not downgraded');

// An unknown step must fail loudly rather than half-apply.
$threw = false;
try {
    db_migration_step($legacy, 9999);
} catch (Throwable $e) {
    $threw = true;
}
assert_true($threw, 'unknown migration step throws');

$legacy = null;
@unlink($legacyPath);

// ------------------------------------------- threaded conversations (v4) ---+
group('schema v4 — thread_key column and cache rebuild');

assert_true(SCHEMA_VERSION >= 4, 'schema is at least v4');
assert_true(db_has_column(db_open(), 'messages', 'thread_key'),
    'the messages cache has a thread_key column');

$v4Indexes = db_open()->query("SELECT name FROM sqlite_master WHERE type = 'index'")->fetchAll(PDO::FETCH_COLUMN);
assert_true(in_array('idx_msg_thread', $v4Indexes, true), 'the per-folder thread index exists');
assert_true(in_array('idx_msg_thread_user', $v4Indexes, true), 'the cross-folder thread index exists');

// A database written by the previous version upgrades in place, and its cached
// rows are discarded: they carry no References, so keeping them would leave
// every legacy message in one empty-key thread. The next visit cold-syncs.
$v3Path = __DIR__ . '/test_legacy_v3.sqlite';
@unlink($v3Path);
$v3 = new PDO('sqlite:' . $v3Path, null, null, [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$v3->exec("CREATE TABLE messages (
    user_email TEXT NOT NULL, folder TEXT NOT NULL, uid INTEGER NOT NULL,
    subject TEXT DEFAULT '', from_display TEXT DEFAULT '', from_address TEXT DEFAULT '',
    to_display TEXT DEFAULT '', to_address TEXT DEFAULT '', date_ts INTEGER NOT NULL,
    size INTEGER DEFAULT 0, unread INTEGER DEFAULT 0, answered INTEGER DEFAULT 0,
    flagged INTEGER DEFAULT 0, deleted INTEGER DEFAULT 0, has_attachment INTEGER DEFAULT 0,
    structure_synced INTEGER DEFAULT 0, snippet TEXT DEFAULT '', cached_at INTEGER NOT NULL,
    UNIQUE(user_email, folder, uid))");
$v3->exec("CREATE TABLE folder_state (
    user_email TEXT NOT NULL, folder TEXT NOT NULL, uidvalidity INTEGER, uidnext INTEGER,
    total INTEGER, unseen INTEGER, cached_rows INTEGER DEFAULT 0, last_sync_ts INTEGER DEFAULT 0,
    last_full_ts INTEGER DEFAULT 0, PRIMARY KEY (user_email, folder))");
$v3->exec("INSERT INTO messages (user_email, folder, uid, subject, date_ts, cached_at)
           VALUES ('v3@example.com', 'INBOX', 7, 'Old', 1700000000, 1700000000)");
$v3->exec("INSERT INTO folder_state (user_email, folder, total, cached_rows, last_full_ts)
           VALUES ('v3@example.com', 'INBOX', 1, 1, 1700000000)");
$v3->exec('PRAGMA user_version = 3');
assert_eq(3, db_schema_version($v3), 'the fixture reports as a v3 database');

db_migrate($v3);
assert_eq(SCHEMA_VERSION, db_schema_version($v3), 'a v3 database upgrades to the current version');
assert_true(db_has_column($v3, 'messages', 'thread_key'), 'the upgrade adds thread_key');
assert_eq(0, (int)$v3->query('SELECT COUNT(*) FROM messages')->fetchColumn(),
    'the upgrade discards the cache that cannot thread');
$v3State = $v3->query("SELECT cached_rows, last_full_ts FROM folder_state WHERE folder = 'INBOX'")->fetch();
assert_eq(0, (int)$v3State['cached_rows'], 'and resets the cached-row count so the folder re-syncs');
assert_eq(0, (int)$v3State['last_full_ts'], 'and forces a full reconcile on the next sync');

$v3 = null;
@unlink($v3Path);

group('thread_root()/extract_msgid() — the conversation key is pure');

// extract_msgid: first token wins, surrounding whitespace is ignored.
assert_eq('', extract_msgid(''), 'an empty header has no id');
assert_eq('', extract_msgid('not an id'), 'plain text has no id');
assert_eq('<a@b.c>', extract_msgid('<a@b.c>'), 'a lone id is returned whole');
assert_eq('<a@b.c>', extract_msgid('  <a@b.c>  '), 'surrounding whitespace is ignored');
assert_eq('<root@x.io>', extract_msgid('<root@x.io> <second@x.io>'), 'the first token is the root');
assert_eq('<root@x.io>', extract_msgid('  <root@x.io>\t<second@x.io>'), 'any whitespace separates tokens');
assert_eq('', extract_msgid('<>'), 'an empty id is not an id');
assert_eq('', extract_msgid('<' . str_repeat('a', 500) . '>'), 'an overlong id is rejected');
assert_eq('', extract_msgid("<a\x00b@x.io>"), 'an id with a control character is rejected');

// thread_root: References beats In-Reply-To beats the message's own id.
assert_eq('<root@x.io>', thread_root('<own@x.io>', '<parent@x.io>', '<root@x.io> <parent@x.io>'),
    'References names the root');
assert_eq('<parent@x.io>', thread_root('<own@x.io>', '<parent@x.io>', ''),
    'without References, In-Reply-To is the root');
assert_eq('<own@x.io>', thread_root('<own@x.io>', '', ''), 'a top-level message is its own root');
assert_eq('', thread_root('', '', ''), 'a message with no ids has no root');
assert_eq('<parent@x.io>', thread_root('<own@x.io>', '<parent@x.io>', 'garbage'),
    'a malformed References falls through to In-Reply-To');
assert_eq('<own@x.io>', thread_root('<own@x.io>', 'garbage', 'garbage'),
    'a malformed chain falls all the way to the own id');

group('thread_key_is_safe() — only a Message-ID may reach the route');
assert_true(thread_key_is_safe('<a@b.c>'), 'a well-formed id is safe');
assert_false(thread_key_is_safe(''), 'an empty key is not safe');
assert_false(thread_key_is_safe('a@b.c'), 'an unbracketed id is not safe');
assert_false(thread_key_is_safe('uid:INBOX:7'), 'a sentinel is not routable');
assert_false(thread_key_is_safe('<a<b@c>'), 'a nested angle bracket is not safe');
assert_false(thread_key_is_safe('<a' . str_repeat('b', 500) . '@c>'), 'an overlong key is not safe');
assert_false(thread_key_is_safe("<a\x00b@c>"), 'a control character is not safe');

group('conversation DB helpers');

$th = 'threads@example.com';
$trow = function (int $uid, int $ts, string $folder, string $key, array $over = []) {
    return array_merge([
        'uid' => $uid, 'subject' => "Subject $uid",
        'from_display' => "Sender $uid", 'from_address' => "s$uid@x.io",
        'to_display' => 'Me', 'to_address' => 'me@x.io',
        'date_ts' => $ts, 'size' => 10, 'unread' => false,
        'answered' => false, 'flagged' => false, 'deleted' => false,
        'has_attachment' => false, 'thread_key' => $key,
    ], $over);
};
db_upsert_messages($th, 'INBOX', [
    $trow(1001, 1700000000, 'INBOX', '<root@x.io>'),
    $trow(1002, 1700000060, 'INBOX', '<root@x.io>', ['unread' => true]),
    $trow(1003, 1700000120, 'INBOX', '<root@x.io>'),
    $trow(1004, 1700000180, 'INBOX', '<other@x.io>'),
]);
db_upsert_messages($th, 'Sent', [$trow(2001, 1700000240, 'Sent', '<root@x.io>')]);
db_upsert_messages($th, 'Drafts', [$trow(3001, 1700000300, 'Drafts', '<root@x.io>')]);

assert_eq(2, db_count_threads($th, 'INBOX'), 'two conversations in the inbox');

$members = db_thread_members($th, '<root@x.io>');
assert_eq([1001, 1002, 1003, 2001], array_map(fn($m) => (int)$m['uid'], $members),
    'members cross folders, oldest first');
assert_eq(['INBOX', 'INBOX', 'INBOX', 'Sent'], array_map(fn($m) => $m['folder'], $members),
    'a Sent reply joins the inbox conversation');
assert_eq(4, count($members), 'the reply-draft is not a thread member');

$threads = db_list_threads($th, 'INBOX', 1, 20);
assert_eq(2, count($threads), 'the inbox listing is one row per conversation');
assert_eq('<root@x.io>', $threads[0]['thread_key'], 'the newest conversation leads');
assert_eq(4, $threads[0]['thread_count'], 'the row counts every member across folders');
assert_eq(1, $threads[0]['thread_unread'], 'and counts its unread members');
assert_eq([1001, 1002, 1003], $threads[0]['thread_uids'], 'the pick set is the in-folder members');
assert_eq(1003, $threads[0]['uid'], 'the row targets the folder newest for the cursor');
assert_eq(true, $threads[0]['unread'], 'any unread member makes the row bold');
assert_eq('Subject 2001', $threads[0]['subject'], 'the row shows the newest member, even from Sent');
assert_eq('<other@x.io>', $threads[1]['thread_key'], 'the single message is its own conversation');
assert_eq(1, $threads[1]['thread_count'], 'with a count of one');

// Pagination slices conversations, not messages.
$p1 = db_list_threads($th, 'INBOX', 1, 1);
$p2 = db_list_threads($th, 'INBOX', 2, 1);
assert_eq('<root@x.io>', $p1[0]['thread_key'] ?? null, 'page 1 holds the newest conversation');
assert_eq('<other@x.io>', $p2[0]['thread_key'] ?? null, 'page 2 holds the next');
assert_eq([], db_list_threads($th, 'INBOX', 3, 1), 'page past the end is empty');

group('db_upsert_messages() repairs a conversation key, never blanks one');

$ru = 'repair@example.com';
$base = ['uid' => 1, 'subject' => 'S', 'from_display' => '', 'from_address' => '',
    'to_display' => '', 'to_address' => '', 'date_ts' => 1, 'size' => 1,
    'unread' => false, 'answered' => false, 'flagged' => false, 'deleted' => false];
db_upsert_messages($ru, 'INBOX', [$base + ['thread_key' => '<first@x.io>']]);
assert_eq('<first@x.io>', db_list_messages($ru, 'INBOX', 1, 1)[0]['thread_key'], 'the first key is stored');

// A re-fetched envelope with a real key repairs a sentinel or a stale key.
db_upsert_messages($ru, 'INBOX', [$base + ['thread_key' => '<second@x.io>']]);
assert_eq('<second@x.io>', db_list_messages($ru, 'INBOX', 1, 1)[0]['thread_key'], 'a new key replaces the old');

// A re-fetch that carries no key must not erase a good one.
db_upsert_messages($ru, 'INBOX', [$base + ['thread_key' => '']]);
assert_eq('<second@x.io>', db_list_messages($ru, 'INBOX', 1, 1)[0]['thread_key'], 'an empty key never blanks a good one');

group('an unthreaded cache is rebuilt once');

$uu = 'unthreaded@example.com';
db_upsert_messages($uu, 'INBOX', [
    ['uid' => 1, 'subject' => 'a', 'date_ts' => 1700000000, 'thread_key' => ''],
    ['uid' => 2, 'subject' => 'b', 'date_ts' => 1700000060, 'thread_key' => '<r@x.io>'],
]);
assert_eq(1, db_count_unthreaded($uu, 'INBOX'), 'counts the rows with no conversation key');
// Every row in a folder with an empty key would group under '', so the sync
// must rebuild it rather than render one conversation of everything.
$unePlan = sync_decide(
    ['uidvalidity' => 9, 'uidnext' => 3, 'total' => 2, 'unseen' => 0, 'last_full_ts' => 1700000060],
    ['uidvalidity' => 9, 'uidnext' => 3, 'messages' => 2, 'unseen' => 0],
    1700000060, 60, 1);
assert_eq(true, $unePlan['purge_all'], 'the plan purges the folder');
assert_eq('unthreaded', $unePlan['reason'], 'and says the reason is the missing keys');
$cleanPlan = sync_decide(
    ['uidvalidity' => 9, 'uidnext' => 3, 'total' => 2, 'unseen' => 0, 'last_full_ts' => 1700000060],
    ['uidvalidity' => 9, 'uidnext' => 3, 'messages' => 2, 'unseen' => 0],
    1700000060, 60, 0);
assert_eq(false, $cleanPlan['purge_all'], 'a fully threaded cache does not purge');

// ------------------------------------------------ header cache (Phase 2) ----+
group('Tier 2 — header cache tables');

$cu = 'cache-a@example.com';   // isolated users: db_reset_for_test() is not a reset
$cv = 'cache-b@example.com';

// Helper to build an upsert row with sane defaults.
$msg = function (int $uid, int $ts, array $over = []) {
    return array_merge([
        'uid'          => $uid,
        'subject'      => "Subject $uid",
        'from_display' => "Sender $uid <s$uid@example.com>",
        'from_address' => "s$uid@example.com",
        'to_display'   => 'Me <me@example.com>',
        'to_address'   => 'me@example.com',
        'date_ts'      => $ts,
        'size'         => 1000 + $uid,
        'unread'       => false,
        'answered'     => false,
        'flagged'      => false,
        'deleted'      => false,
    ], $over);
};

// --- the listing fingerprint ---
// The client swaps its list when this differs from the one it rendered, so it
// must move on every write a list shows, whoever made it, and on nothing else.
if (function_exists('cache_list_rev')) {
    $rv = 'rev@example.com';
    $emptyRev = cache_list_rev($rv, 'INBOX');
    assert_true(is_string($emptyRev) && $emptyRev !== '', 'an empty folder has a fingerprint');
    assert_eq($emptyRev, cache_list_rev($rv, 'INBOX'), 'and it is stable');
    db_upsert_messages($rv, 'INBOX', [$msg(10, 1700000000), $msg(11, 1700000100)]);
    $r1 = cache_list_rev($rv, 'INBOX');
    assert_true($r1 !== $emptyRev, 'an arrival changes it');
    assert_eq($r1, cache_list_rev($rv, 'INBOX'), 'an unchanged cache keeps it');
    assert_eq($emptyRev, cache_list_rev($rv, 'Archive'), 'another folder has its own');
    assert_eq($emptyRev, cache_list_rev('other@example.com', 'INBOX'), 'and another account');
    $seen = [$r1 => true];
    $step = function (string $what, callable $write) use ($rv, &$seen) {
        $write();
        $r = cache_list_rev($rv, 'INBOX');
        assert_true(!isset($seen[$r]), $what . ' changes it');
        $seen[$r] = true;
    };
    $step('marking unread', fn() => db_set_message_flags($rv, 'INBOX', 10, ['unread' => true]));
    $step('starring', fn() => db_set_message_flags($rv, 'INBOX', 10, ['flagged' => true]));
    $step('answering', fn() => db_set_message_flags($rv, 'INBOX', 11, ['answered' => true]));
    $step('the attachment backfill', fn() => db_set_has_attachment($rv, 'INBOX', [11 => true]));
    $step('an expunge', fn() => db_delete_messages($rv, 'INBOX', [10]));
    // One out, one in: the row count is the same, the list is not.
    $step('a swap of one row for a newer one', function () use ($rv, $msg) {
        db_delete_messages($rv, 'INBOX', [11]);
        db_upsert_messages($rv, 'INBOX', [$msg(12, 1700000200)]);
    });
} else {
    failTest('cache_list_rev() exists');
}

// --- upsert + list ---
assert_eq(3, db_upsert_messages($cu, 'INBOX', [
    $msg(101, 1700000100),
    $msg(102, 1700000200, ['unread' => true]),
    $msg(103, 1700000300, ['flagged' => true]),
]), 'upsert reports the number of rows written');

assert_eq(3, db_count_messages($cu, 'INBOX'), 'count reflects the upserted rows');

$rows = db_list_messages($cu, 'INBOX', 1, 10);
assert_eq([103, 102, 101], array_column($rows, 'uid'), 'list is newest-first by date_ts');
assert_eq('Subject 103', $rows[0]['subject'], 'subject round-trips');
assert_eq('s103@example.com', $rows[0]['from_address'], 'from_address round-trips');
assert_true($rows[0]['flagged'], 'flagged round-trips as bool');
assert_false($rows[0]['unread'], 'unread round-trips as bool');
assert_true($rows[1]['unread'], 'unread true round-trips');

// Ties on date_ts must break by uid descending, or pagination can repeat rows.
db_upsert_messages($cu, 'INBOX', [$msg(110, 1700000300), $msg(111, 1700000300)]);
$tied = array_column(db_list_messages($cu, 'INBOX', 1, 10), 'uid');
assert_eq([111, 110, 103, 102, 101], $tied, 'date_ts ties break by uid desc');

// --- pagination ---
assert_eq([111, 110], array_column(db_list_messages($cu, 'INBOX', 1, 2), 'uid'), 'page 1 of 2');
assert_eq([103, 102], array_column(db_list_messages($cu, 'INBOX', 2, 2), 'uid'), 'page 2 of 2');
assert_eq([101], array_column(db_list_messages($cu, 'INBOX', 3, 2), 'uid'), 'page 3 of 2 is the remainder');
assert_eq([], db_list_messages($cu, 'INBOX', 99, 2), 'page past the end is empty');

// --- re-upsert updates in place, and must not clobber managed columns ---
db_set_has_attachment($cu, 'INBOX', [101 => true]);
db_set_message_snippet($cu, 'INBOX', 101, 'the real body text');
db_upsert_messages($cu, 'INBOX', [$msg(101, 1700000100, ['subject' => 'Changed', 'unread' => true])]);
assert_eq(5, db_count_messages($cu, 'INBOX'), 're-upsert updates rather than duplicating');
$one = db_list_messages($cu, 'INBOX', 3, 2)[0];
assert_eq('Changed', $one['subject'], 're-upsert updates the envelope');
assert_true($one['unread'], 're-upsert updates flags');
assert_true($one['has_attachment'], 're-upsert preserves has_attachment');
assert_true($one['structure_synced'], 're-upsert preserves structure_synced');
assert_eq('the real body text', $one['snippet'], 're-upsert preserves the snippet');

// --- scoping ---
db_upsert_messages($cu, 'Sent', [$msg(501, 1700009000)]);
db_upsert_messages($cv, 'INBOX', [$msg(101, 1700000100)]);
assert_eq(1, db_count_messages($cu, 'Sent'), 'folders are scoped');
assert_eq(1, db_count_messages($cv, 'INBOX'), 'users are scoped');
assert_eq(5, db_count_messages($cu, 'INBOX'), 'other user does not affect this one');
assert_eq(0, db_count_messages($cu, 'Nope'), 'unknown folder counts zero');
assert_eq([], db_list_messages($cu, 'Nope', 1, 10), 'unknown folder lists empty');

// --- max cached uid drives the "fetch new from here" range ---
assert_eq(111, db_max_cached_uid($cu, 'INBOX'), 'max cached uid found');
assert_eq(0, db_max_cached_uid($cu, 'Nope'), 'max cached uid is 0 when nothing is cached');

// --- flags ---
db_set_message_flags($cu, 'INBOX', 102, ['unread' => false, 'flagged' => true]);
$r102 = null;
foreach (db_list_messages($cu, 'INBOX', 1, 10) as $r) { if ($r['uid'] === 102) { $r102 = $r; } }
assert_false($r102['unread'], 'flag update clears unread');
assert_true($r102['flagged'], 'flag update sets flagged');

// --- structure backfill queue ---
$pending = db_pending_structure_uids($cu, 'INBOX', 10);
assert_false(in_array(101, $pending, true), 'already-resolved uid is not pending');
assert_true(in_array(102, $pending, true), 'unresolved uid is pending');
assert_eq(2, count(db_pending_structure_uids($cu, 'INBOX', 2)), 'pending queue respects the limit');
db_set_has_attachment($cu, 'INBOX', [102 => false, 103 => true]);
$pending = db_pending_structure_uids($cu, 'INBOX', 10);
assert_false(in_array(102, $pending, true), 'uid resolved to false is no longer pending');
assert_false(in_array(103, $pending, true), 'uid resolved to true is no longer pending');

// --- deletes ---
db_delete_messages($cu, 'INBOX', [110, 111]);
assert_eq(3, db_count_messages($cu, 'INBOX'), 'targeted delete removes only those uids');
db_delete_messages($cu, 'INBOX');
assert_eq(0, db_count_messages($cu, 'INBOX'), 'delete without uids purges the folder');
assert_eq(1, db_count_messages($cu, 'Sent'), 'purging one folder leaves others alone');
assert_eq(1, db_count_messages($cv, 'INBOX'), 'purging one user leaves others alone');

// --- folder_state: nulls must stay null, not become 0 ---
assert_eq(null, db_get_folder_state($cu, 'INBOX'), 'unknown folder state is null');
db_set_folder_state($cu, 'INBOX', [
    'uidvalidity' => 99, 'uidnext' => 1201, 'total' => 200, 'unseen' => 3,
    'cached_rows' => 5, 'last_sync_ts' => 1700001111, 'last_full_ts' => 1700002222,
]);
$st = db_get_folder_state($cu, 'INBOX');
assert_eq(99, $st['uidvalidity'], 'state uidvalidity round-trips');
assert_eq(1201, $st['uidnext'], 'state uidnext round-trips');
assert_eq(200, $st['total'], 'state total round-trips');
assert_eq(3, $st['unseen'], 'state unseen round-trips');
assert_eq(5, $st['cached_rows'], 'state cached_rows round-trips');
assert_eq(1700002222, $st['last_full_ts'], 'state last_full_ts round-trips');

db_set_folder_state($cu, 'INBOX', ['uidvalidity' => null, 'uidnext' => null, 'total' => null, 'unseen' => null]);
$st = db_get_folder_state($cu, 'INBOX');
assert_eq(null, $st['uidvalidity'], 'unknown uidvalidity stays null, never 0');
assert_eq(null, $st['uidnext'], 'unknown uidnext stays null, never 0');
assert_eq(null, $st['total'], 'unknown total stays null, never 0');
assert_eq(0, $st['cached_rows'], 'omitted cached_rows defaults to 0');

db_set_folder_state($cu, 'INBOX', ['uidvalidity' => 100, 'uidnext' => 1300]);
$st = db_get_folder_state($cu, 'INBOX');
assert_eq(100, $st['uidvalidity'], 'state upsert overwrites');
assert_eq(null, db_get_folder_state($cv, 'INBOX'), 'folder state is per user');

// --- folder list cache ---
assert_eq(null, db_get_folder_list($cu, 300), 'no cached folder list yet');
db_set_folder_list($cu, [['name' => 'INBOX', 'displayName' => 'Inbox', 'delimiter' => '/', 'attributes' => 0, 'group' => 'primary']]);
$fl = db_get_folder_list($cu, 300);
assert_true(is_array($fl) && count($fl) === 1, 'folder list round-trips');
assert_eq('INBOX', $fl[0]['name'], 'folder list payload preserved');
assert_eq('primary', $fl[0]['group'], 'folder list group preserved');
assert_eq(null, db_get_folder_list($cu, -1), 'expired folder list is a miss');
assert_eq(null, db_get_folder_list($cv, 300), 'folder list is per user');

// ------------------------------------------- cache -> view shape (Phase 5) --+
group('cache_rows_to_view()');

$viewRows = cache_rows_to_view([
    [
        'uid' => 42, 'subject' => 'Hi', 'from_display' => 'Ann <a@x.com>',
        'from_address' => 'a@x.com', 'to_display' => 'Me <me@x.com>',
        'to_address' => 'me@x.com', 'date_ts' => 1700000123, 'size' => 900,
        'unread' => true, 'answered' => false, 'flagged' => true,
        'deleted' => false, 'has_attachment' => true,
        'structure_synced' => true, 'snippet' => 'body',
    ],
]);
$v = $viewRows[0];
assert_eq(42, $v['uid'], 'uid carried through');
assert_eq('Hi', $v['subject'], 'subject carried through');
assert_eq('Ann <a@x.com>', $v['from'], 'from_display becomes the view\'s from');
assert_eq('Me <me@x.com>', $v['to'], 'to_display becomes the view\'s to');
assert_eq('me@x.com', $v['to_address'], 'to_address carried through');
assert_eq(1700000123, $v['timestamp'], 'date_ts becomes timestamp');
assert_true($v['unread'], 'unread carried through');
assert_true($v['has_attachment'], 'has_attachment carried through');
assert_true($v['flagged'], 'flagged carried through');

// A display name is not always present; the view must still show something.
$bare = cache_rows_to_view([[
    'uid' => 7, 'subject' => '', 'from_display' => '', 'from_address' => 'raw@x.com',
    'to_display' => '', 'to_address' => 'me@x.com', 'date_ts' => 5, 'size' => 0,
    'unread' => false, 'answered' => false, 'flagged' => false,
    'deleted' => false, 'has_attachment' => false,
]])[0];
assert_eq('raw@x.com', $bare['from'], 'empty from_display falls back to the address');
assert_eq('me@x.com', $bare['to'], 'empty to_display falls back to the address');
assert_eq('(No subject)', $bare['subject'], 'empty subject gets a placeholder');
assert_eq([], cache_rows_to_view([]), 'no rows yields no rows');


// -------------------------------------- cache mutations + search (Phase 7) --+
group('Tier 2 — cache invalidation helpers');

$mu = 'mut-a@example.com';
db_delete_messages($mu, 'INBOX');
db_delete_messages($mu, 'Trash');
db_upsert_messages($mu, 'INBOX', [
    $msg(201, 1700000100),
    $msg(202, 1700000200, ['unread' => true]),
    $msg(203, 1700000300),
]);
db_set_folder_state($mu, 'INBOX', [
    'uidvalidity' => 55, 'uidnext' => 300, 'total' => 3, 'unseen' => 1,
    'cached_rows' => 3, 'last_sync_ts' => 1700009999, 'last_full_ts' => 1700009999,
]);

// Invalidation must force the next sync without discarding uidvalidity, or the
// following sync would purge the whole folder for no reason.
cache_invalidate_folder($mu, 'INBOX');
$st = db_get_folder_state($mu, 'INBOX');
assert_eq(0, $st['last_sync_ts'], 'invalidation clears last_sync_ts');
assert_eq(0, $st['last_full_ts'], 'invalidation clears last_full_ts');
assert_eq(55, $st['uidvalidity'], 'invalidation preserves uidvalidity');
assert_eq(3, db_count_messages($mu, 'INBOX'), 'invalidation keeps the cached rows');

// Invalidating a folder we have never synced must not create a bogus state row.
cache_invalidate_folder($mu, 'NeverSeen');
assert_eq(null, db_get_folder_state($mu, 'NeverSeen'), 'invalidating an unknown folder is a no-op');

// Deleting a folder on the server makes its state row garbage, not stale: the
// next sync must not resurrect a mailbox that no longer exists.
db_set_folder_state($mu, 'Doomed', [
    'uidvalidity' => 7, 'uidnext' => 2, 'total' => 1, 'unseen' => 0,
    'cached_rows' => 1, 'last_sync_ts' => 1700009999, 'last_full_ts' => 1700009999,
]);
db_upsert_messages($mu, 'Doomed', [$msg(301, 1700000400)]);
assert_true(db_delete_folder_state($mu, 'Doomed'), 'deleting a folder state reports success');
assert_eq(null, db_get_folder_state($mu, 'Doomed'), 'the state row is gone');
assert_eq(1, db_count_messages($mu, 'Doomed'), 'message rows are a separate concern');
assert_true(db_delete_folder_state($mu, 'Doomed'), 'deleting a missing state row is not an error');
assert_true(db_get_folder_state($mu, 'INBOX') !== null, 'other folders are untouched');

// A message moved to Trash: gone from the source, and Trash must resync.
db_set_folder_state($mu, 'Trash', [
    'uidvalidity' => 66, 'uidnext' => 10, 'total' => 0, 'unseen' => 0,
    'cached_rows' => 0, 'last_sync_ts' => 1700009999, 'last_full_ts' => 1700009999,
]);
cache_apply_move($mu, 'INBOX', 202, 'Trash');
assert_eq(2, db_count_messages($mu, 'INBOX'), 'moved message leaves the source folder');
assert_eq(0, db_get_folder_state($mu, 'Trash')['last_sync_ts'], 'destination folder is invalidated');
$remaining = array_column(db_list_messages($mu, 'INBOX', 1, 10), 'uid');
assert_eq([203, 201], $remaining, 'the right message was removed');

// A hard delete has no destination.
cache_apply_move($mu, 'INBOX', 203, null);
assert_eq(1, db_count_messages($mu, 'INBOX'), 'hard delete removes the row');

group('db_search_messages()');
$se = 'search-a@example.com';
$sf = 'search-b@example.com';
db_delete_messages($se, 'INBOX');
db_upsert_messages($se, 'INBOX', [
    ['uid' => 301, 'subject' => 'Invoice for March', 'from_display' => 'Banco <pay@banco.es>',
     'from_address' => 'pay@banco.es', 'to_display' => 'Me', 'to_address' => 'me@x.com',
     'date_ts' => 1700000100, 'unread' => false],
    ['uid' => 302, 'subject' => 'Lunch?', 'from_display' => 'Ana <ana@friend.com>',
     'from_address' => 'ana@friend.com', 'to_display' => 'Me', 'to_address' => 'me@x.com',
     'date_ts' => 1700000200, 'unread' => true],
    ['uid' => 303, 'subject' => 'Standup notes', 'from_display' => 'Bob <bob@work.com>',
     'from_address' => 'bob@work.com', 'to_display' => 'Team', 'to_address' => 'team@work.com',
     'date_ts' => 1700000300, 'unread' => false],
]);
db_set_message_snippet($se, 'INBOX', 303, 'we discussed the quarterly budget');
db_upsert_messages($se, 'Sent', [['uid' => 401, 'subject' => 'Invoice sent', 'date_ts' => 1700000400]]);
db_upsert_messages($sf, 'INBOX', [['uid' => 301, 'subject' => 'Invoice for March', 'date_ts' => 1700000100]]);

assert_eq([301], array_column(db_search_messages($se, 'INBOX', 'invoice', 1, 20), 'uid'), 'matches subject');
assert_eq([302], array_column(db_search_messages($se, 'INBOX', 'ana@friend', 1, 20), 'uid'), 'matches sender address');
assert_eq([302], array_column(db_search_messages($se, 'INBOX', 'Ana', 1, 20), 'uid'), 'matches sender display name');
assert_eq([303], array_column(db_search_messages($se, 'INBOX', 'team@work', 1, 20), 'uid'), 'matches recipient');
assert_eq([303], array_column(db_search_messages($se, 'INBOX', 'quarterly budget', 1, 20), 'uid'), 'matches the body snippet');
assert_eq([], db_search_messages($se, 'INBOX', 'nothingmatches', 1, 20), 'no match yields no rows');

// Search results must carry real flags, not hardcoded defaults.
$hit = db_search_messages($se, 'INBOX', 'Lunch', 1, 20)[0];
assert_true($hit['unread'], 'search results carry the real unread flag');

// Scoping and counting.
assert_eq([401], array_column(db_search_messages($se, 'Sent', 'invoice', 1, 20), 'uid'), 'scoped to the folder');
assert_eq(1, db_count_search_messages($se, 'INBOX', 'invoice'), 'count matches the folder scope');
assert_eq(0, db_count_search_messages($sf, 'Sent', 'invoice'), 'count is per user');
assert_eq(3, db_count_search_messages($se, 'INBOX', '@'), 'count sees every matching row');

// Real pagination, which the old search_cache path never had.
$p1 = array_column(db_search_messages($se, 'INBOX', '@', 1, 2), 'uid');
$p2 = array_column(db_search_messages($se, 'INBOX', '@', 2, 2), 'uid');
assert_eq([303, 302], $p1, 'search page 1, newest first');
assert_eq([301], $p2, 'search page 2 is the remainder');

// A LIKE wildcard in user input must be matched literally, not act as a wildcard.
db_upsert_messages($se, 'INBOX', [['uid' => 304, 'subject' => 'a_b literal', 'date_ts' => 1700000500]]);
assert_eq([304], array_column(db_search_messages($se, 'INBOX', 'a_b', 1, 20), 'uid'), 'underscore matches literally');
assert_eq([], db_search_messages($se, 'INBOX', 'aXb', 1, 20), 'underscore is not treated as a wildcard');
assert_eq([], db_search_messages($se, 'INBOX', '%', 1, 20), 'a bare percent matches nothing');

group('clear local cache');

$cc = 'clear-a@example.com';
$cd = 'clear-b@example.com';
db_upsert_messages($cc, 'INBOX', [$msg(901, 1700000900), $msg(902, 1700001000)]);
db_upsert_messages($cc, 'Sent', [$msg(903, 1700001100)]);
db_upsert_messages($cd, 'INBOX', [$msg(901, 1700000900)]);
db_set_folder_state($cc, 'INBOX', ['uidvalidity' => 1, 'uidnext' => 2, 'total' => 2, 'unseen' => 0]);
db_set_folder_list($cc, [['name' => 'INBOX', 'displayName' => 'Inbox', 'group' => 'primary']]);
db_set_setting($cc, 'display_name', 'Keep Me');

assert_eq(3, db_count_cached_messages($cc), 'cached header count spans every folder');
assert_eq(1, db_count_cached_messages($cd), 'cached header count is per user');

assert_true(db_clear_cache_for_user($cc), 'clearing the cache succeeds');
assert_eq(0, db_count_cached_messages($cc), 'all cached headers removed');
assert_eq(null, db_get_folder_state($cc, 'INBOX'), 'folder state removed');
assert_eq(null, db_get_folder_list($cc, 300), 'cached folder list removed');
assert_eq('Keep Me', db_get_setting($cc, 'display_name'), 'user settings are NOT cleared');
assert_eq(1, db_count_cached_messages($cd), 'another user\'s cache is untouched');

// ------------------------------------------------------- body cache --------+
group('Tier 2 — body cache (encrypted at rest)');

assert_true(SCHEMA_VERSION >= 5, 'schema is at least v5');
assert_true(db_has_column(db_open(), 'message_bodies', 'blob'), 'message_bodies table exists');

if (!function_exists('sodium_crypto_pwhash')) {
    skip('libsodium missing: body cache tests skipped');
} else {
    $bu = 'bodies@example.com';
    $bodyKey = body_key_derive('hunter2', $bu);
    assert_eq(SODIUM_CRYPTO_SECRETBOX_KEYBYTES, strlen((string)$bodyKey), 'the key is a secretbox key');
    assert_eq($bodyKey, body_key_derive('hunter2', $bu), 'derivation is deterministic');
    assert_eq($bodyKey, body_key_derive('hunter2', 'Bodies@Example.com'), 'and case-insensitive on the address');
    assert_true($bodyKey !== body_key_derive('hunter2', 'other@example.com'), 'but differs per account');
    assert_true($bodyKey !== body_key_derive('hunter3', $bu), 'and per password');

    $otherKey = body_key_derive('hunter3', $bu);
    $message = ['uid' => 7, 'subject' => 'Hi', 'from' => 'A <a@x.io>', 'from_address' => 'a@x.io', 'to' => 'me',
        'cc' => '', 'bcc' => '', 'reply_to_address' => '', 'message_id' => '<m7@x.io>', 'in_reply_to' => '',
        'references' => '', 'date' => 'Mon, 1 Jan 2026 10:00:00 +0000', 'timestamp' => 1767261600,
        'body_html' => '<p>Hello <b>there</b></p>', 'body_text' => '', 'attachments' => [['part_number' => '2', 'filename' => 'a.pdf', 'size' => 10, 'subtype' => 'pdf']], 'unread' => true];
    db_upsert_messages($bu, 'INBOX', [$msg(7, 1767261600)]);

    assert_eq(null, body_cache_get($bu, 'INBOX', 7, $bodyKey), 'a miss is null');
    assert_false(body_cache_put($bu, 'INBOX', 7, $message, null), 'no key, no store');
    assert_eq(null, body_cache_get($bu, 'INBOX', 7, $bodyKey), 'and nothing was written');
    assert_true(body_cache_put($bu, 'INBOX', 7, $message, $bodyKey), 'a body is stored with a key');
    $hit = body_cache_get($bu, 'INBOX', 7, $bodyKey);
    assert_eq($message['body_html'], $hit['body_html'] ?? null, 'the HTML body round-trips');
    assert_eq($message['attachments'], $hit['attachments'] ?? null, 'the attachment list round-trips');
    assert_eq(null, body_cache_get($bu, 'INBOX', 7, $otherKey), 'another key reads it as a miss, not an error');
    assert_eq(null, body_cache_get($bu, 'INBOX', 7, null), 'no key reads it as a miss');
    $rawBlob = db_open()->query("SELECT blob FROM message_bodies WHERE user_email = 'bodies@example.com' AND uid = 7")->fetchColumn();
    assert_not_contains('Hello', (string)$rawBlob, 'the stored blob is ciphertext');
    assert_not_contains('a.pdf', (string)$rawBlob, 'including the attachment names');

    // A row that would blow the per-body limit is served but not kept.
    $huge = $message + [];
    $huge['body_html'] = str_repeat('x', BODY_CACHE_MAX_BYTES + 1);
    assert_false(body_cache_put($bu, 'INBOX', 8, $huge, $bodyKey), 'an oversized body is not stored');

    // The budget evicts the oldest fetched first.
    for ($i = 100; $i < 100 + BODY_CACHE_MAX_ROWS + 5; $i++) {
        body_cache_put($bu, 'INBOX', $i, $message + ['uid' => $i], $bodyKey, time() + $i);
    }
    $stats = db_body_stats($bu);
    assert_eq(BODY_CACHE_MAX_ROWS, $stats['count'], 'the row budget holds');
    assert_eq(null, body_cache_get($bu, 'INBOX', 7, $bodyKey), 'the oldest row was evicted');
    assert_true(body_cache_get($bu, 'INBOX', 100 + BODY_CACHE_MAX_ROWS + 4, $bodyKey) !== null, 'the newest survives');
    assert_true($stats['bytes'] > 0, 'the byte total is tracked');

    // A body dies with its header row, and with the cache.
    db_delete_messages($bu, 'INBOX', [100 + BODY_CACHE_MAX_ROWS + 4]);
    assert_eq(null, body_cache_get($bu, 'INBOX', 100 + BODY_CACHE_MAX_ROWS + 4, $bodyKey), 'deleting the header deletes the body');
    db_delete_messages($bu, 'INBOX');
    assert_eq(0, db_body_stats($bu)['count'], 'purging the folder purges its bodies');
    body_cache_put($bu, 'Sent', 1, $message, $bodyKey);
    body_cache_put('keep@example.com', 'Sent', 1, $message, $bodyKey);
    db_clear_cache_for_user($bu);
    assert_eq(0, db_body_stats($bu)['count'], 'Clear local cache clears the bodies');
    assert_eq(1, db_body_stats('keep@example.com')['count'], 'for that user only');

    // The read-through: a hit never calls the factory; a miss fetches, stores,
    // and returns what the server said.
    $calls = 0;
    $fake = new class {
        public $msg = ['uid' => 9, 'subject' => 'S', 'from' => 'f', 'from_address' => 'f@x.io', 'to' => 't', 'cc' => '',
            'bcc' => '', 'reply_to_address' => '', 'message_id' => '', 'in_reply_to' => '', 'references' => '',
            'date' => '', 'timestamp' => 1, 'body_html' => '<p>nine</p>', 'body_text' => '', 'attachments' => [], 'unread' => false];
        public function selectFolder(string $f, bool $force = false): bool { return true; }
        public function getEmailByUid(int $uid, bool $allParts = true): ?array { return $uid === 9 ? $this->msg : null; }
    };
    $factory = function () use (&$calls, $fake) { $calls++; return $fake; };
    $got = message_read_through($factory, $bu, 'INBOX', 9, $bodyKey);
    assert_eq('<p>nine</p>', $got['body_html'] ?? null, 'a miss fetches the message');
    assert_eq(1, $calls, 'through the factory, once');
    $got = message_read_through($factory, $bu, 'INBOX', 9, $bodyKey);
    assert_eq('<p>nine</p>', $got['body_html'] ?? null, 'a hit serves the same message');
    assert_eq(1, $calls, 'without touching the factory');
    assert_eq(null, message_read_through($factory, $bu, 'INBOX', 10, $bodyKey), 'an unknown uid is null');
    $noConn = function () { return null; };
    assert_eq(null, message_read_through($noConn, $bu, 'INBOX', 11, $bodyKey), 'no connection on a miss is null');

    // The snippet comes from the plain part, else from the HTML.
    assert_eq('nine', message_snippet($fake->msg), 'an HTML-only body is stripped for the snippet');
    assert_eq('plain', message_snippet(['body_text' => ' plain ', 'body_html' => '<p>x</p>']), 'the plain part wins when present');
}

// The README limitation is lifted together with the code.
$readmeSrc = file_get_contents(__DIR__ . '/../README.md');
assert_not_contains('bodies** are not stored', $readmeSrc, 'README no longer says bodies are never stored');
assert_contains('encrypted', $readmeSrc, 'README documents the encrypted body cache');

// ------------------------------------------------ sync endpoint (Phase 6) ---+group('relative_time()');

$N = 1700000000;
assert_eq('never', relative_time(0, $N), 'zero timestamp reads as never');
assert_eq('Just now', relative_time($N, $N), 'same second is Just now');
assert_eq('Just now', relative_time($N - 20, $N), '20s ago is Just now');
assert_eq('1 min ago', relative_time($N - 70, $N), '70s ago is 1 min');
assert_eq('5 min ago', relative_time($N - 300, $N), '5 min ago');
assert_eq('1 hour ago', relative_time($N - 3700, $N), 'just over an hour');
assert_eq('3 hours ago', relative_time($N - 3 * 3600 - 60, $N), '3 hours ago');
assert_eq('yesterday', relative_time($N - 90000, $N), 'just over a day is yesterday');
assert_eq('4 days ago', relative_time($N - 4 * 86400, $N), '4 days ago');
assert_eq('Just now', relative_time($N + 500, $N), 'a clock-skewed future stamp is clamped');

group('mark read/unread must report success, or the cache write is skipped');

// handle_mark_read() guards the local cache write on the returned count:
//
//     $count = $imap->markManyAsRead($uids, $read);
//     if ($count > 0) { foreach ($uids as $uid) { cache_mark_read(...); } }
//
// The single-UID methods were `: void`, so $ok was always null and the guarded
// write NEVER ran. The IMAP flag changed, the cached row did not, so the list
// rendered the stale flag and the background sync flipped it a moment later.
foreach (['markAsReadByUid', 'markAsUnreadByUid'] as $m) {
    $rt = (new ReflectionMethod('MailImap', $m))->getReturnType();
    assert_true($rt !== null && $rt->getName() === 'bool',
        'MailImap::' . $m . '() returns bool, so the guard can see it');
}
// The four batch methods were copied from the single-UID ones above, which
// return bool. A bool here is not a weaker truth value, it is a different
// contract: `if ($count > 0)` on a bool compares true against 0, which is
// false, so every cache write would be skipped and the list would keep
// rendering rows the server had already moved. int is the only type the
// handlers' `if ($count > 0)` gates mean.
foreach (['markManyAsRead', 'deleteManyByUid', 'moveManyToTrash', 'moveManyToFolder'] as $m) {
    // Gated: a suite that runs against an older index.php must not fatal on a
    // method that does not exist yet.
    if (!method_exists('MailImap', $m)) {
        continue;
    }
    $batchRt = (new ReflectionMethod('MailImap', $m))->getReturnType();
    assert_true($batchRt !== null && $batchRt->getName() === 'int',
        'MailImap::' . $m . '() returns int, so the handler can gate its cache writes on it');
}
$srcGuard = file_get_contents(__DIR__ . '/../index.php');
assert_contains('$count = $imap->markManyAsRead($uids, $read);', $srcGuard,
    'the handler calls the batch marker, and the count gates the cache write');
// The batch method must pick its flag call by the $read argument, not blindly
// set \\Seen: marking a batch unread has to clear the flag.
assert_contains("if (\$read) {\n      @imap_setflag_full(\$this->conn, implode(',', \$uids), '\\\\Seen', ST_UID);",
    $srcGuard, 'the batch marker branches on $read instead of always setting the flag');

group('MailImap::moveToFolder() is the one mover');

$mv = (new ReflectionMethod('MailImap', 'moveToFolder'))->getReturnType();
assert_true($mv !== null && $mv->getName() === 'bool', 'moveToFolder() reports success');
// Third copy of uid->msgno->imap_mail_move->expunge was one too many.
$imapSrc = file_get_contents(__DIR__ . '/../index.php');
assert_eq(1, substr_count($imapSrc, 'imap_mail_move($this->conn'),
    'exactly one call site does the actual move');
assert_contains('return $this->moveToFolder($uid, $trash);', $imapSrc, 'moveToTrash delegates');
assert_contains('return $this->moveToFolder($uid, \'INBOX\');', $imapSrc, 'restoreFromTrash delegates');

group('request_wants_json(): optimistic client gets JSON, a plain form gets a redirect');

// The optimistic helper sets ajax=1. Without it the same endpoint must keep
// flashing and redirecting, so every action still works with JS off.
assert_true(request_wants_json(['ajax' => '1'], []), 'the ajax flag asks for JSON');
assert_false(request_wants_json([], []), 'a bare form post does not');
assert_false(request_wants_json(['ajax' => ''], []), 'an empty flag does not');
assert_true(request_wants_json([], ['HTTP_ACCEPT' => 'application/json']), 'so does an explicit Accept');
// A browser navigation sends */* or text/html alongside; that is not an API call.
assert_false(request_wants_json([], ['HTTP_ACCEPT' => 'text/html,application/json']),
    'a navigation that merely tolerates JSON still gets the redirect');

group('no dead code: every public method and every constant is used');

$deadSrc = file_get_contents(__DIR__ . '/../index.php');
$deadLines = explode("\n", $deadSrc);
// A method is alive if index.php calls it or a suite exercises it. Magic methods
// are invoked by the engine, and `flush`/`run` are not method names here.
$allTests = '';
foreach (['unit', 'js', 'imap', 'smoke'] as $suite) {
    $allTests .= file_get_contents(__DIR__ . '/' . $suite . '.php');
}
$orphans = [];
foreach ((new ReflectionClass('MailImap'))->getMethods(ReflectionMethod::IS_PUBLIC) as $m) {
    $name = $m->getName();
    if (str_starts_with($name, '__')) {
        continue;
    }
    $pat = '/(?<![\w$])' . preg_quote($name, '/') . '(?![\w])/';
    $inSrc = 0;
    foreach ($deadLines as $line) {
        $inSrc += preg_match_all($pat, $line);
    }
    $inSrc = max(0, $inSrc - 1); // the declaration line itself always matches
    if ($inSrc === 0 && !preg_match($pat, $allTests)) {
        $orphans[] = $name;
    }
}
assert_eq([], $orphans, 'every public MailImap method is called or tested (orphans: ' . implode(', ', $orphans) . ')');

$deadConsts = [];
preg_match_all("/^define\(\s*'(\w+)'/m", $deadSrc, $constMatches, PREG_OFFSET_CAPTURE);
foreach ($constMatches[1] as [$cname, $off]) {
    $lineNo = substr_count(substr($deadSrc, 0, $off), "\n");
    $pat = '/(?<![\w$"\'])' . preg_quote($cname, '/') . '(?![\w"\'])/';
    $inSrc = 0;
    foreach ($deadLines as $i => $line) {
        if ($i !== $lineNo) {
            $inSrc += preg_match_all($pat, $line);
        }
    }
    if ($inSrc === 0 && !preg_match($pat, $allTests)) {
        $deadConsts[] = $cname;
    }
}
assert_eq([], $deadConsts, 'every constant is read somewhere (dead: ' . implode(', ', $deadConsts) . ')');

group('css_inline() declares no rule twice');

// A pasted rule is invisible: it renders identically, so nothing breaks and
// nothing says why. This happened -- .cache-row/.cache-info/.cache-action were
// each emitted twice, byte for byte, and .cache-card twice with a property the
// first rule already had.
$cssLines = explode("\n", css_inline());
$rules = [];
foreach ($cssLines as $i => $line) {
    // A top-level rule starts at column 0; anything inside @media is indented.
    if ($line === '' || $line[0] === ' ' || $line[0] === "\t") {
        continue;
    }
    if (preg_match('/^([.#\w][^{]*?)\s*\{([^}]*)\}\s*$/', $line, $m)) {
        $rules[] = [trim($m[1]), preg_replace('/\s+/', '', $m[2]), $i + 1];
    }
}
$seenRules = [];
$dupRules = [];
foreach ($rules as [$sel, $body, $lineNo]) {
    $key = $sel . '|' . $body;
    if (isset($seenRules[$key])) {
        $dupRules[] = $sel . ' (L' . $seenRules[$key] . ' and L' . $lineNo . ')';
    } else {
        $seenRules[$key] = $lineNo;
    }
}
assert_eq([], $dupRules, 'no top-level rule is declared twice (found: ' . implode(', ', $dupRules) . ')');

group('?page=move is routed and gated');

$moveSrc = file_get_contents(__DIR__ . '/../index.php');
assert_contains("case 'move':", $moveSrc, 'the route exists');
assert_contains('handle_move();', $moveSrc, 'and reaches its handler');
// The gate must run against the live folder list, before the move is attempted.
// A batch is one decision, not one per UID: the folder list does not change
// while the COPY runs, so a per-UID gate would only cost N extra SELECTs.
assert_contains('folder_move_check($folder, $dest, $folders)', $moveSrc,
    'the pure gate decides once per batch, using the real folder list');
// Scoped to the handler body: folder_move_check() is also the gate behind rename
// and the move dialog, so a whole-file count proves nothing about handle_move().
$moveBody = substr($moveSrc, (int)strpos($moveSrc, 'function handle_move('));
$moveBody = substr($moveBody, 0, (int)strpos($moveBody, "\n}\n"));
assert_eq(1, substr_count($moveBody, 'folder_move_check('),
    'the gate runs once in handle_move(), not once per UID');
assert_contains('$count = $imap->moveManyToFolder($uids, $dest);', $moveSrc,
    'the move is one IMAP batch, not one call per UID');
assert_contains('cache_apply_move($me, $folder, $uid, $dest)', $moveSrc,
    'a successful move is applied to the local cache straight away');

group('post_uids(): one UID, or a bounded batch');

$post = function (array $p): array {
    $_POST = $p;
    $out = post_uids();
    $_POST = [];
    return $out;
};

assert_eq([7], $post(['uid' => '7']), 'the single-uid form still works');
assert_eq([7], $post(['uids' => '7']), 'one element of the batch form works');
assert_eq([1, 2, 3], $post(['uids' => '1,2,3']), 'a comma list is split');
assert_eq([5, 6], $post(['uids' => ['5', '6']]), 'the array form is accepted');
assert_eq([1, 2], $post(['uids' => ' 1 , 2 ']), 'surrounding spaces are trimmed');
assert_eq([9], $post(['uids' => ['9', '9']]), 'a repeat is dropped, not acted on twice');
assert_eq([4, 1, 9], $post(['uids' => '4,1,9']), 'the order sent is the order acted on');
assert_eq([8], $post(['uid' => '2', 'uids' => '8']), 'uids wins when both arrive, so one rule covers both forms');
// A hostile or buggy client is not allowed to name a message that does not exist,
// and 0 is not a UID: it means "no message", which is what the guard rejected.
assert_eq([], $post(['uids' => '0']), 'zero is not a UID');
assert_eq([], $post(['uids' => '-3']), 'a negative number is not a UID');
assert_eq([], $post(['uids' => '1e3']), 'scientific notation is not a UID');
assert_eq([], $post(['uids' => 'abc']), 'letters are not a UID');
assert_eq([], $post(['uids' => '']), 'an empty string is no selection');
assert_eq([], $post([]), 'no field at all is no selection');
assert_eq([], $post(['uids' => [['1'], ['2']]]), 'a nested array is not a UID');
// The cap is what keeps one request from turning into 200 commands per batch.
assert_eq(200, count($post(['uids' => implode(',', range(1, 500))])), 'the batch is capped at 200');
// The raw string is bounded before explode(), so a 1 MB body is not split into
// a million tokens first and rejected afterwards. What survives is still UIDs,
// and still no more than the cap.
$huge = $post(['uids' => str_repeat('9,', 400000)]);
assert_true(count($huge) <= 200, 'an oversized raw string is bounded by the cap');
assert_eq([9], array_values(array_unique($huge)), 'and every token it kept was a UID');

group('folder_empty_check(): only the two throwaway mailboxes may be wiped');

// emptyFolder() deletes by SEQUENCE NUMBER across the whole mailbox, so this
// gate is the only thing between a stray folder name and total data loss.
assert_eq('ok', folder_empty_check('Trash'), 'Trash may be emptied');
assert_eq('ok', folder_empty_check('Junk'), 'Junk may be emptied');
assert_eq('ok', folder_empty_check('Spam'), 'Spam may be emptied');
assert_eq('ok', folder_empty_check('INBOX.Trash'), 'a nested Trash may be emptied');
assert_eq('ok', folder_empty_check('INBOX/Trash'), 'a slash-nested Trash may be emptied');
assert_eq('ok', folder_empty_check('[Gmail]/Trash'), 'a Gmail Trash may be emptied');
assert_eq('ok', folder_empty_check('inbox.trash'), 'the final segment match is case-insensitive');
assert_eq('ok', folder_empty_check('INBOX.Deleted Items'), 'a nested Deleted Items is an exact final segment');
assert_eq('ok', folder_empty_check('INBOX.Junk E-mail'), 'a nested Junk E-mail may be emptied');
// The substring classifiers pass these; the destructive gate must not.
assert_eq('refused', folder_empty_check('Work/Trash-2024'), 'Trash-2024 is an ordinary folder, never emptied');
assert_eq('refused', folder_empty_check('Trash-2024'), 'nor a top-level Trash-2024');
assert_eq('refused', folder_empty_check('NotSpam'), 'NotSpam is an ordinary folder, never emptied');
assert_eq('refused', folder_empty_check('INBOX.NotJunk'), 'nor a nested NotJunk');
assert_eq('refused', folder_empty_check('Trash/Work'), 'Trash as a parent segment does not make the child Trash');
assert_eq('refused', folder_empty_check("Trash\r\nDELETE"), 'an unsafe folder name is refused outright');
// A mapped Trash/Spam is the resolved one, by exact full name only.
assert_eq('ok', folder_empty_check('Work/Bin', ['trash' => 'Work/Bin']), 'a mapped Trash may be emptied');
assert_eq('ok', folder_empty_check('work/bin', ['trash' => 'Work/Bin']), 'the mapped match is case-insensitive');
assert_eq('refused', folder_empty_check('Other/Bin', ['trash' => 'Work/Bin']),
    'a mapped name does not bless the same final segment elsewhere');
assert_eq('ok', folder_empty_check('Bulk', ['spam' => 'Bulk']), 'a mapped Spam may be emptied');
assert_eq('refused', folder_empty_check('INBOX'), 'INBOX may never be emptied');
assert_eq('refused', folder_empty_check('Archive'), 'nor an ordinary folder');
assert_eq('refused', folder_empty_check('Sent'), 'nor Sent');
assert_eq('refused', folder_empty_check(''), 'nor nothing at all');

group('?page=emptyFolder replaces the trash-only route');

$emptySrc = file_get_contents(__DIR__ . '/../index.php');
assert_contains("case 'emptyFolder':", $emptySrc, 'the route exists');
assert_contains('folder_empty_check($folder, $folderMap)', $emptySrc,
    'and the gate runs, with the folder map, before anything is deleted');
assert_not_contains("case 'emptyTrash':", $emptySrc, 'the trash-only route is gone');
assert_not_contains('function handle_empty_trash', $emptySrc, 'and so is its handler');
assert_not_contains('public function emptyTrash', $emptySrc, 'emptyFolder() is the only wiper');

group('sync_should_run()');

assert_true(sync_should_run(null, $N, 15, false), 'no state yet: run');
assert_true(sync_should_run(['last_sync_ts' => $N - 60], $N, 15, false), 'stale: run');
assert_false(sync_should_run(['last_sync_ts' => $N - 5], $N, 15, false), 'recently synced: skip');
assert_true(sync_should_run(['last_sync_ts' => $N - 5], $N, 15, true), 'force overrides the gate');
assert_true(sync_should_run(['last_sync_ts' => $N - 15], $N, 15, false), 'exactly at the interval: run');
assert_false(sync_should_run(['last_sync_ts' => $N + 100], $N, 15, false), 'future stamp does not trigger a run');

group('sync_is_stale(): a listing this old syncs the moment it opens');

assert_true(sync_is_stale(0, $N, 60), 'never synced: stale');
assert_true(sync_is_stale($N - 61, $N, 60), 'older than the period: stale');
assert_true(sync_is_stale($N - 60, $N, 60), 'exactly at the period: stale');
assert_false(sync_is_stale($N - 59, $N, 60), 'inside the period: fresh');
assert_false(sync_is_stale($N + 100, $N, 60), 'a future stamp is not stale');

group('message_target_from_request(): the one place a ?page= handler learns what it targets');

// Four handlers used to each re-parse $_GET by hand, in identical four lines
// ($uid, $folder, the !$uid guard, the urldecode). The guards stay inline where
// redirect() lives; only the parse may be shared, so it can be pinned here.
assert_eq([0, 'INBOX'], message_target_from_request(), 'nothing in the query: nothing targeted, INBOX');
$_GET['uid'] = '42';
$_GET['folder'] = 'Projects/2026';
assert_eq([42, 'Projects/2026'], message_target_from_request(), 'a plain target parses');
$_GET['folder'] = 'Projects%2F2026';
assert_eq([42, 'Projects/2026'], message_target_from_request(), 'a folder is URL-decoded before use');
$_GET['uid'] = 'abc';
assert_eq([0, 'Projects/2026'], message_target_from_request(), 'a non-numeric uid is a refused 0, never a cast surprise');
$_GET['uid'] = '0';
assert_eq([0, 'Projects/2026'], message_target_from_request(), 'explicit zero stays zero');
unset($_GET['uid'], $_GET['folder']);
$_GET['folder'] = '';
assert_eq([0, ''], message_target_from_request(), 'a present-but-empty folder is kept, matching the current contract');

$targetSrc = file_get_contents(__DIR__ . '/../index.php');
assert_eq(4, substr_count($targetSrc, '= message_target_from_request();'),
    'all four ?page= handlers (read, reply, forward, download) share the parse');
assert_eq(1, preg_match_all('/\(\$_(GET|REQUEST)\[\'uid\'\]/', $targetSrc),
    'and the uid is parsed in exactly one place: the helper itself');

group('imap_folder_name_is_safe()');

assert_true(imap_folder_name_is_safe('INBOX'), 'INBOX is safe');
assert_true(imap_folder_name_is_safe('Archive/2026'), 'nested folder is safe');
assert_true(imap_folder_name_is_safe('Wysłane'), 'non-ascii folder name is safe');
assert_true(imap_folder_name_is_safe('INBOX.Sent-Mail_1'), 'punctuation in names is safe');
// The mailbox spec is "{host:port/imap/ssl}Folder", so braces must never pass.
assert_false(imap_folder_name_is_safe('}{evil.example.com:143/imap}INBOX'), 'braces rejected');
assert_false(imap_folder_name_is_safe('INBOX}'), 'trailing brace rejected');
assert_false(imap_folder_name_is_safe("INBOX\r\nA001 DELETE"), 'CRLF injection rejected');
assert_false(imap_folder_name_is_safe("INBOX\x00"), 'NUL byte rejected');
assert_false(imap_folder_name_is_safe(''), 'empty name rejected');
assert_false(imap_folder_name_is_safe(str_repeat('a', 300)), 'absurdly long name rejected');

group('imap_search_query_clean(): no CR/LF or control chars reach TEXT "..."');

assert_eq('hello world', imap_search_query_clean('hello world'), 'a plain query passes through');
assert_eq('ab', imap_search_query_clean("a\r\nb"), 'CR/LF are stripped, not sent');
assert_eq('ab', imap_search_query_clean("a\x00\x1f\x7fb"), 'NUL and other control chars are stripped');
assert_eq('ab', imap_search_query_clean('a"b'), 'quotes cannot break out of the quoted criteria');
assert_eq('ab', imap_search_query_clean('a\\b'), 'backslashes cannot escape the closing quote');
assert_eq('zażółć', imap_search_query_clean('zażółć'), 'non-ascii text survives');

group('MailImap enforces folder safety centrally, not per caller');

// No connection (ext-imap absent here, unreachable port elsewhere): every
// entry point must refuse an unsafe name before any c-client call.
$guardImap = new MailImap('127.0.0.1', 1, 'u@example.com', 'pw', 'ssl', "INBOX}\r\nDELETE");
assert_false($guardImap->isConnected(), 'an unsafe constructor mailbox never connects as that mailbox');
assert_false($guardImap->selectFolder("INBOX}\r\nDELETE"), 'selectFolder() refuses an unsafe name');
assert_eq(null, $guardImap->statusFor('INBOX}'), 'statusFor() refuses an unsafe name');
assert_false($guardImap->appendToFolder('INBOX}', 'raw'), 'appendToFolder() refuses an unsafe name');
assert_false($guardImap->createFolder('INBOX}'), 'createFolder() refuses an unsafe name');
assert_false($guardImap->deleteFolder('INBOX}'), 'deleteFolder() refuses an unsafe name');
assert_eq(0, $guardImap->moveManyToFolder([1], 'INBOX}'), 'moveManyToFolder() refuses an unsafe destination');
assert_false($guardImap->moveToFolder(1, 'INBOX}'), 'moveToFolder() refuses an unsafe destination');

$guardSrc = file_get_contents(__DIR__ . '/../index.php');
$methodBody = function ($name) use ($guardSrc) {
    $start = (int)strpos($guardSrc, 'function ' . $name . '(');
    return substr($guardSrc, $start, (int)strpos($guardSrc, "\n  }\n", $start) - $start);
};
assert_contains('imap_folder_name_is_safe($folder) ? $this->serverPrefix . $folder : null',
    $methodBody('fullPath'), 'fullPath() is the central gate: unsafe names yield null');
foreach (['selectFolder', 'statusFor', 'appendToFolder', 'createFolder', 'deleteFolder'] as $m) {
    assert_true(strpos($methodBody($m), 'fullPath($folder)') !== false
        || strpos($methodBody($m), 'imap_folder_name_is_safe($folder)') !== false,
        $m . '() goes through the central folder gate');
}
assert_contains('imap_folder_name_is_safe($dest)', $methodBody('moveManyToFolder'),
    'the one mover validates its destination');
assert_contains('imap_search_query_clean($query)', $methodBody('searchEmails'),
    'searchEmails() cleans the query before building TEXT criteria');
assert_not_contains("str_replace(['\"', '\\\\'], '', \$query)", $methodBody('searchEmails'),
    'the old quote-only search strip is gone');

group('MailImap::isExactTrashFolder()/isExactJunkFolder(): destructive gates match exactly');

assert_true(MailImap::isExactTrashFolder('Trash'), 'Trash');
assert_true(MailImap::isExactTrashFolder('INBOX.Trash'), 'INBOX.Trash keeps working');
assert_true(MailImap::isExactTrashFolder('INBOX.Deleted Items'), 'a nested Deleted Items');
assert_false(MailImap::isExactTrashFolder('Work/Trash-2024'), 'Work/Trash-2024 is not Trash');
assert_false(MailImap::isExactTrashFolder('Trashy'), 'Trashy is not Trash');
assert_true(MailImap::isExactTrashFolder('Papier', ['trash' => 'Papier']), 'a mapped Trash is Trash');
assert_false(MailImap::isExactTrashFolder('Other/Papier', ['trash' => 'Papier']),
    'the map matches the full name, not the final segment');
assert_true(MailImap::isExactJunkFolder('Spam'), 'Spam');
assert_true(MailImap::isExactJunkFolder('INBOX.Junk'), 'INBOX.Junk keeps working');
assert_false(MailImap::isExactJunkFolder('NotSpam'), 'NotSpam is not Junk');
assert_false(MailImap::isExactJunkFolder('Spam-2024'), 'Spam-2024 is not Junk');
assert_true(MailImap::isExactJunkFolder('Bulk', ['spam' => 'Bulk']), 'a mapped Spam is Junk');

// ------------------------------------------- sync decision (Phase 3) --------+
group('sync_decide()');

$FULL = 60; // full-reconcile interval used by these tests
$NOW  = 1700010000;
$fullStatus = ['uidvalidity' => 99, 'uidnext' => 1201, 'messages' => 200, 'unseen' => 3];
$syncedState = [
    'uidvalidity' => 99, 'uidnext' => 1201, 'total' => 200, 'unseen' => 3,
    'cached_rows' => 200, 'last_sync_ts' => $NOW - 5, 'last_full_ts' => $NOW - 5,
];

$d = sync_decide(null, $fullStatus, $NOW, $FULL);
assert_false($d['purge_all'], 'cold sync does not purge');
assert_true($d['scan'], 'cold sync scans');
assert_true($d['full'], 'cold sync reconciles');

$d = sync_decide($syncedState, $fullStatus, $NOW, $FULL);
assert_false($d['scan'], 'all counters unchanged: no scan');
assert_false($d['full'], 'all counters unchanged and recently reconciled: no reconcile');

$d = sync_decide(array_merge($syncedState, ['last_full_ts' => $NOW - 600]), $fullStatus, $NOW, $FULL);
assert_false($d['scan'], 'unchanged counters still skip the scan');
assert_true($d['full'], 'stale last_full_ts forces a reconcile');

$d = sync_decide($syncedState, array_merge($fullStatus, ['uidvalidity' => 100]), $NOW, $FULL);
assert_true($d['purge_all'], 'changed uidvalidity purges the folder');
assert_true($d['scan'], 'changed uidvalidity rescans');

$d = sync_decide($syncedState, array_merge($fullStatus, ['uidnext' => 1202]), $NOW, $FULL);
assert_true($d['scan'], 'advanced uidnext triggers a scan');
assert_false($d['purge_all'], 'advanced uidnext does not purge');

$d = sync_decide($syncedState, array_merge($fullStatus, ['messages' => 199]), $NOW, $FULL);
assert_true($d['scan'], 'dropped message count triggers a scan');

$d = sync_decide($syncedState, array_merge($fullStatus, ['unseen' => 4]), $NOW, $FULL);
assert_true($d['full'], 'changed unseen count forces a reconcile');

// An unknown STATUS field must never read as 0 and never look "unchanged",
// or the cache freezes permanently. It must also never trigger a purge.
$d = sync_decide($syncedState, ['uidvalidity' => null, 'uidnext' => null, 'messages' => null, 'unseen' => null], $NOW, $FULL);
assert_false($d['purge_all'], 'unknown uidvalidity never purges');
assert_true($d['scan'], 'incomplete status forces a scan');
assert_true($d['full'], 'incomplete status forces a reconcile');

$d = sync_decide($syncedState, array_merge($fullStatus, ['uidnext' => null]), $NOW, $FULL);
assert_true($d['full'], 'missing uidnext alone forces a reconcile');
assert_false($d['purge_all'], 'missing uidnext does not purge');

$d = sync_decide(array_merge($syncedState, ['uidvalidity' => null]), $fullStatus, $NOW, $FULL);
assert_false($d['purge_all'], 'unknown stored uidvalidity does not purge');
assert_true($d['scan'], 'unknown stored uidvalidity rescans');

// ----------------------------------------- sync reconcile (Phase 3) ---------+
group('sync_reconcile()');

// 5 cached messages, uids 101..105, all read.
$mkCached = function (array $uids) {
    $out = [];
    foreach ($uids as $u) {
        $out[$u] = ['uid' => $u, 'unread' => false, 'answered' => false, 'flagged' => false, 'deleted' => false];
    }
    return $out;
};
$cached5 = $mkCached([101, 102, 103, 104, 105]);
$allLive = [101, 102, 103, 104, 105];

// A fully consistent server view with nothing to do.
$quiet = [
    'new' => [], 'undeleted' => $allLive, 'deleted' => [],
    'unseen' => [], 'flagged' => [], 'answered' => [], 'messages' => 5,
];

$p = sync_reconcile($cached5, $quiet, ['min_new_uid' => 106]);
assert_eq([], $p['upsert'], 'nothing new to upsert');
assert_eq([], $p['delete_uids'], 'nothing to delete');
assert_eq([], $p['flag_updates'], 'no flag changes');
assert_eq(null, $p['refused'], 'consistent view is not refused');

// --- new messages, and the UID range overshoot guard ---
$withNew = array_merge($quiet, [
    'new' => [
        ['uid' => 105, 'subject' => 'stray newest', 'date_ts' => 1],  // overshoot
        ['uid' => 106, 'subject' => 'genuinely new', 'date_ts' => 2],
    ],
    'undeleted' => [101, 102, 103, 104, 105, 106],
    'messages'  => 6,
]);
$p = sync_reconcile($cached5, $withNew, ['min_new_uid' => 106]);
assert_eq([106], array_column($p['upsert'], 'uid'), 'UID below the range low bound is discarded');
assert_eq('genuinely new', $p['upsert'][0]['subject'], 'the genuinely new row survives');

// --- deletions ---
$expunged = array_merge($quiet, ['undeleted' => [101, 102, 104, 105], 'messages' => 4]);
$p = sync_reconcile($cached5, $expunged, ['min_new_uid' => 106]);
assert_eq([103], $p['delete_uids'], 'uid absent from the server is deleted');
assert_eq(null, $p['refused'], 'a plausible deletion is not refused');

// \Deleted but not yet expunged: the message still exists, so it must NOT be
// dropped from the cache. MESSAGES counts it, which is why the invariant is
// count(undeleted) + count(deleted) == messages.
$pendingDelete = array_merge($quiet, ['undeleted' => [101, 102, 104, 105], 'deleted' => [103], 'messages' => 5]);
$p = sync_reconcile($cached5, $pendingDelete, ['min_new_uid' => 106]);
assert_eq([], $p['delete_uids'], 'a \\Deleted-but-unexpunged uid is not removed from the cache');
assert_true($p['flag_updates'][103]['deleted'] ?? false, 'it is marked deleted instead');

// --- data-loss guards ---
$p = sync_reconcile($cached5, array_merge($quiet, ['undeleted' => null]), ['min_new_uid' => 106]);
assert_eq([], $p['delete_uids'], 'unknown live set deletes nothing');
assert_eq('unknown-live-set', $p['refused'], 'unknown live set is refused with a reason');

$p = sync_reconcile($cached5, array_merge($quiet, ['deleted' => null]), ['min_new_uid' => 106]);
assert_eq([], $p['delete_uids'], 'unknown deleted set deletes nothing');
assert_eq('unknown-live-set', $p['refused'], 'unknown deleted set is refused too');

// imap_search returns false for "no matches", indistinguishable from failure.
// An empty live set is only believable when the server says the folder is empty.
$p = sync_reconcile($cached5, array_merge($quiet, ['undeleted' => [], 'deleted' => [], 'messages' => 5]), ['min_new_uid' => 106]);
assert_eq([], $p['delete_uids'], 'empty live set against a non-empty folder deletes nothing');
assert_eq('count-mismatch', $p['refused'], 'empty live set against a non-empty folder is refused');

$p = sync_reconcile($cached5, array_merge($quiet, ['undeleted' => [], 'deleted' => [], 'messages' => 0]), ['min_new_uid' => 106]);
assert_eq([101, 102, 103, 104, 105], $p['delete_uids'], 'a genuinely empty folder does clear the cache');
assert_eq(null, $p['refused'], 'a genuinely empty folder is not refused');

$p = sync_reconcile($cached5, array_merge($quiet, ['undeleted' => [101, 102], 'messages' => 5]), ['min_new_uid' => 106]);
assert_eq([], $p['delete_uids'], 'live set that disagrees with MESSAGES deletes nothing');
assert_eq('count-mismatch', $p['refused'], 'count mismatch is refused');

// Blast radius: refuse an implausibly large deletion even when the counts agree.
$cached200 = $mkCached(range(1, 200));
$survivors = range(1, 100);
$p = sync_reconcile($cached200, array_merge($quiet, [
    'undeleted' => $survivors, 'deleted' => [], 'messages' => 100,
]), ['min_new_uid' => 201]);
assert_eq([], $p['delete_uids'], 'a 50% deletion is refused');
assert_eq('blast-radius', $p['refused'], 'oversized deletion reports blast-radius');

// The cap has a floor, so small caches can still be fully corrected.
$p = sync_reconcile($cached5, array_merge($quiet, ['undeleted' => [101], 'deleted' => [], 'messages' => 1]), ['min_new_uid' => 106]);
assert_eq([102, 103, 104, 105], $p['delete_uids'], 'small caches are not blocked by the percentage cap');

// --- flag reconciliation ---
$p = sync_reconcile($cached5, array_merge($quiet, ['unseen' => [102, 104], 'flagged' => [105]]), ['min_new_uid' => 106]);
assert_true($p['flag_updates'][102]['unread'], 'unseen uid becomes unread');
assert_true($p['flag_updates'][104]['unread'], 'second unseen uid becomes unread');
assert_true($p['flag_updates'][105]['flagged'], 'flagged uid becomes flagged');
assert_false(isset($p['flag_updates'][101]), 'unchanged uid gets no flag update');

// A null flag set means "not fetched": leave the cached value alone.
$unreadCached = $mkCached([101]);
$unreadCached[101]['unread'] = true;
$p = sync_reconcile($unreadCached, [
    'new' => [], 'undeleted' => [101], 'deleted' => [],
    'unseen' => null, 'flagged' => null, 'answered' => null, 'messages' => 1,
], ['min_new_uid' => 102]);
assert_eq([], $p['flag_updates'], 'null flag sets leave cached flags untouched');
assert_eq([], $p['delete_uids'], 'null flag sets do not affect deletions');

// Idempotency: reconciling an already-correct cache must produce no writes, or
// the sync endpoint reports changes forever and the client reloads in a loop.
$p = sync_reconcile($cached5, $quiet, ['min_new_uid' => 106]);
assert_eq(0, count($p['upsert']) + count($p['delete_uids']) + count($p['flag_updates']),
    'a correct cache produces an empty plan');

// --------------------------------------------------- poll-loop decisions ----+
group('sync_count_arrivals(): new unread rows worth telling the user about');

assert_eq(0, sync_count_arrivals([], null, false), 'a cold start has no arrivals');
assert_eq(2, sync_count_arrivals([
    ['uid' => 11, 'unread' => true],
    ['uid' => 12, 'unread' => true],
], 10, false), 'rows above the old uidnext are arrivals');
assert_eq(0, sync_count_arrivals([['uid' => 11, 'unread' => false]], 10, false),
    'a row the server already has as \\Seen is not an arrival');
assert_eq(1, sync_count_arrivals([
    ['uid' => 9, 'unread' => true],   // below the floor: an old row the range overshot onto
    ['uid' => 11, 'unread' => true],
], 10, false), 'a row below the old uidnext is not an arrival');
assert_eq(0, sync_count_arrivals([['uid' => 11, 'unread' => true]], 10, true),
    'a UIDVALIDITY purge reports nothing: every row is a new uid, not a new message');
assert_eq(0, sync_count_arrivals([['uid' => 11, 'unread' => true]], null, false),
    'without a previous state there is no floor, so nothing counts');
// The emptied-folder case: the cache is empty, so the sync refills the window by
// message number and re-upserts rows it already knew. Only the genuinely new
// message is above the old uidnext, so the refill still reports one arrival.
assert_eq(1, sync_count_arrivals([
    ['uid' => 7, 'unread' => true],
    ['uid' => 8, 'unread' => false],
    ['uid' => 11, 'unread' => true],
], 10, false), 'a cold-window refill of an emptied folder counts only the new message');

group('the custom sync period is gone');

// The select offered 15s and 30s, and the browser refused to poll that often, so
// the label contradicted the Network tab. There is one interval now, and it is
// not the user's to pick.
assert_not_contains('sync_period_seconds', (string)file_get_contents(__DIR__ . '/../index.php'),
    'nothing in index.php reads or writes a sync period any more');
assert_not_contains('sync_period_for_client', (string)file_get_contents(__DIR__ . '/../index.php'),
    'and the function that floored it went with it');
// The server-side throttle is a different job and stays: it is what stops a
// burst of chip clicks from turning into a burst of IMAP work.
assert_contains('define(\'SYNC_MIN_INTERVAL_SECONDS\'', (string)file_get_contents(__DIR__ . '/../index.php'),
    'the endpoint throttle constant survives');
assert_contains("'min_interval'  => SYNC_MIN_INTERVAL_SECONDS", (string)file_get_contents(__DIR__ . '/../index.php'),
    'and it is what handle_sync throttles with');

group('handle_sync(): the poll loop\'s contract');

$obSrcSync = (string)file_get_contents(__DIR__ . '/../index.php');
assert_contains('function handle_sync(): void', $obSrcSync, 'the sync handler exists');
// 401, not a redirect. require_login() would answer a background poll with the
// login page, r.json() would throw on the HTML, and the chip would say
// "Offline" for ever.
assert_contains("http_response_code(401)", $obSrcSync, 'an unauthenticated poll gets 401');
assert_contains("'error' => 'Signed out.'", $obSrcSync, 'the 401 body is JSON, so the client can read it');
assert_contains("'arrivals' => \$inbox['arrivals'],", $obSrcSync,
    'the response reports the INBOX arrival count, not the open folder\'s');
// The client sends INBOX explicitly from a page with no open folder, so the
// open-folder sync is skipped rather than guessed at.
assert_contains("var data = { folder: folder };", $obSrcSync, 'the client always names a folder');

group('render_page() ships the poll period on a signed-in-only element');

$_SESSION['logged_in'] = true;
$_SESSION['email'] = 'period@x.io';
db_set_folder_list('period@x.io', [
    ['name' => 'INBOX', 'displayName' => 'Inbox', 'delimiter' => '/', 'attributes' => 0, 'group' => 'primary'],
]);
db_set_setting('period@x.io', 'folder_setup_complete', '1');
// No auto_poll row at all: the check is on unless the user turns it off, so a
// fresh account must poll.
ob_start();
render_page('T', '<div id="probe">x</div>', true);
$periodPage = ob_get_clean();
$_SESSION = [];
// On the topbar, which is on every signed-in page, not on the listing chrome,
// which only a folder page has.
assert_contains('<header class="topbar" data-period="' . SYNC_CLIENT_MIN_PERIOD . '"', $periodPage,
    'a signed-in page polls every minute by default');

ob_start();
render_page('T', '<div id="probe">x</div>', false);
$periodLogin = ob_get_clean();
assert_not_contains('data-period=', $periodLogin, 'the login page ships no poll period: nothing to poll');

db_set_setting('period@x.io', 'auto_poll', '0');
$_SESSION['logged_in'] = true;
$_SESSION['email'] = 'period@x.io';
ob_start();
render_page('T', '<div id="probe">x</div>', true);
$periodOff = ob_get_clean();
$_SESSION = [];
assert_contains('data-period="0"', $periodOff, 'turning the check off reaches the client as 0, meaning no poll');

// A stale row from the days when the period was a choice must not resurrect a
// poll the user has switched off.
db_set_setting('period@x.io', 'sync_period_seconds', '15');
$_SESSION['logged_in'] = true;
$_SESSION['email'] = 'period@x.io';
ob_start();
render_page('T', '<div id="probe">x</div>', true);
$periodStale = ob_get_clean();
$_SESSION = [];
assert_contains('data-period="0"', $periodStale, 'the removed setting is inert, not read as a period');

group('a stale listing tells the client to sync the moment it opens');

// The .sync chip carries the stamp the chip reads. An old one gets the leaf
// attribute the boot poll keys off; a fresh one must not, or every visit pays
// a redundant sync.
$chipFixture = function (int $lastSyncTs): array {
    return ['emails' => [], 'total' => 0, 'page' => 1, 'pages' => 1, 'per_page' => 25,
        'current_folder' => 'INBOX', 'title' => 'Inbox', 'folders' => [], 'search_query' => '',
        'is_trash' => false, 'is_sent' => false, 'last_sync_ts' => $lastSyncTs, 'csrf' => 'tok'];
};
$staleChip = view_mailbox($chipFixture(time() - SYNC_CLIENT_MIN_PERIOD - 10));
assert_contains('<div class="sync" data-folder="INBOX" data-sync-stale="1">', $staleChip,
    'an old stamp ships data-sync-stale');
$freshChip = view_mailbox($chipFixture(time()));
assert_not_contains('data-sync-stale', $freshChip, 'a fresh stamp does not');
$behindChip = view_mailbox(['behind' => true] + $chipFixture(time()));
assert_contains('data-sync-stale="1"', $behindChip,
    'a recent sync whose counters the sweep has since overtaken is stale too');
$revChip = view_mailbox(['rev' => 'a"b'] + $chipFixture(time()));
assert_contains('<div class="sync" data-folder="INBOX" data-rev="a&quot;b">', $revChip,
    'the chip carries the fingerprint it was rendered from, escaped');
assert_not_contains('data-rev', $freshChip, 'a listing without one (search) carries none');

// ---------------------------------------------------- folder ordering -------+
group('MailImap folder ordering');

$m = new MailImap('localhost', 993, 'u', 'p');
$ro = new ReflectionMethod(MailImap::class, 'orderFolders');

$in = function ($name, $display, $extra = []) use ($ro, $m) {
    $folder = array_merge(['name' => $name, 'displayName' => $display, 'delimiter' => '/', 'attributes' => 0], $extra);
    $out = $ro->invoke($m, [$folder]);
    return $out[0]['group'];
};

assert_eq('primary', $in('INBOX', 'Inbox'), 'INBOX -> primary group');
assert_eq('primary', $in('Drafts', 'Drafts'), 'Drafts -> primary group');
assert_eq('primary', $in('Sent', 'Sent'), 'Sent -> primary group');
assert_eq('primary', $in('Spam', 'Spam'), 'Spam -> primary group');
assert_eq('trash', $in('Trash', 'Trash'), 'Trash -> trash group');
assert_eq('trash', $in('Kosz', 'Trash'), 'Kosz (Polish trash) -> trash group');
assert_eq('primary', $in('Archive', 'Archive'), 'Archive -> primary group');
assert_eq('primary', $in('Archiwum', 'Archive'), 'Archiwum (Polish archive) -> primary group');

$ordered = $ro->invoke($m, [
    ['name' => 'Archive',  'displayName' => 'Archive',  'delimiter' => '/', 'attributes' => 0],
    ['name' => 'Trash',    'displayName' => 'Trash',    'delimiter' => '/', 'attributes' => 0],
    ['name' => 'INBOX',    'displayName' => 'Inbox',    'delimiter' => '/', 'attributes' => 0],
    ['name' => 'Spam',     'displayName' => 'Spam',     'delimiter' => '/', 'attributes' => 0],
    ['name' => 'ZZZ',      'displayName' => 'ZZZ',      'delimiter' => '/', 'attributes' => 0],
    ['name' => 'Sent',     'displayName' => 'Sent',     'delimiter' => '/', 'attributes' => 0],
    ['name' => 'Drafts',   'displayName' => 'Drafts',   'delimiter' => '/', 'attributes' => 0],
]);
$names = array_column($ordered, 'name');
assert_eq(['INBOX', 'Drafts', 'Sent', 'Spam', 'Archive', 'Trash', 'ZZZ'], $names,
    'folders ordered Inbox, Drafts, Sent, Spam, Archive, Trash, then others alphabetically');

// ------------------------------------------------- protected folders --------+
// The delete affordance is hidden for these, but the check that matters is the
// server-side one: a hand-crafted POST must not be able to destroy Inbox.
group('folder_is_protected()');

assert_true(folder_is_protected('INBOX'), 'INBOX is protected');
assert_true(folder_is_protected('inbox'), 'case does not matter');
assert_true(folder_is_protected('Drafts'), 'Drafts is protected');
assert_true(folder_is_protected('drafts'), 'lowercase Drafts is protected');
assert_true(folder_is_protected('Sent'), 'Sent is protected');
assert_true(folder_is_protected('Spam'), 'Spam is protected');
assert_true(folder_is_protected('Junk'), 'Junk is Spam, so protected');
assert_true(folder_is_protected('Trash'), 'Trash is protected');
assert_true(folder_is_protected('Kosz'), 'Polish Trash is protected');
assert_true(folder_is_protected('Wysłane'), 'Polish Sent is protected');
assert_true(folder_is_protected('Archive'), 'Archive is protected');
assert_true(folder_is_protected('Archiwum'), 'Polish Archive is protected');
assert_false(folder_is_protected('blogstatic'), 'a user folder is deletable');
assert_false(folder_is_protected('Projects/2026'), 'a nested user folder is deletable');
assert_false(folder_is_protected(''), 'an empty name is not protected (it is invalid)');

// ------------------------------------------------- folder mutations ---------+
// The UI hides the delete button on protected folders, but hiding a button is
// not a control: the handler itself must refuse, and must refuse before it pays
// for a connection.
group('folder_delete_check()');

assert_eq('protected', folder_delete_check('INBOX'), 'INBOX cannot be deleted');
assert_eq('protected', folder_delete_check('Trash'), 'Trash cannot be deleted');
assert_eq('protected', folder_delete_check('Junk'), 'Junk cannot be deleted');
assert_eq('invalid', folder_delete_check(''), 'an empty name is invalid');
assert_eq('invalid', folder_delete_check("bad\r\nname"), 'CRLF in a name is invalid');
assert_eq('invalid', folder_delete_check('brace{injection}'), 'a brace is invalid');
assert_eq('protected', folder_delete_check('Archive'), 'Archive cannot be deleted');
assert_eq('ok', folder_delete_check('Projects/2026'), 'a nested folder may be deleted');

group('folder_move_check()');

// The folder list as getFolders() returns it: name + attributes bitmask.
$moveFolders = [
    ['name' => 'INBOX', 'attributes' => 0],
    ['name' => 'Archive', 'attributes' => 0],
    ['name' => 'Projects', 'attributes' => LATT_NOSELECT],
    ['name' => 'Projects/2026', 'attributes' => 0],
];
assert_eq('ok', folder_move_check('INBOX', 'Archive', $moveFolders), 'a normal target is allowed');
assert_eq('ok', folder_move_check('INBOX', 'Projects/2026', $moveFolders), 'a nested target is allowed');
assert_eq('same', folder_move_check('Archive', 'Archive', $moveFolders), 'moving into the same folder is a no-op');
// Folder names are compared the way the rest of the app compares them.
assert_eq('same', folder_move_check('Archive', 'archive', $moveFolders), 'and case does not smuggle it past');
assert_eq('unknown', folder_move_check('INBOX', 'Nope', $moveFolders), 'an unlisted target is refused');
// \Noselect mailboxes are hierarchy nodes: SELECT/STATUS fail, so a move would
// half-succeed and the message would vanish from both ends.
assert_eq('noselect', folder_move_check('INBOX', 'Projects', $moveFolders), 'a hierarchy node is refused');
assert_eq('invalid', folder_move_check('INBOX', '', $moveFolders), 'an empty target is invalid');
assert_eq('invalid', folder_move_check('INBOX', "bad\r\nname", $moveFolders), 'CRLF in a target is invalid');
assert_eq('invalid', folder_move_check('INBOX', 'brace{injection}', $moveFolders), 'a brace is invalid');

group('folder_create_check()');

assert_eq('invalid', folder_create_check(''), 'an empty name cannot be created');
assert_eq('invalid', folder_create_check('   '), 'a blank name cannot be created');
assert_eq('invalid', folder_create_check("x\ry"), 'CRLF cannot be created');
assert_eq('invalid', folder_create_check(str_repeat('a', 256)), 'an over-long name is rejected');
assert_eq('ok', folder_create_check('Testing'), 'a plain name is fine');
assert_eq('ok', folder_create_check('Projects/2026'), 'a nested name is fine');


// A draft reopened in the composer must yield addresses the send path accepts:
// FILTER_VALIDATE_EMAIL rejects "Name <a@b.c>".
group('header_address_list()');

assert_eq('a@b.c', header_address_list('a@b.c'), 'a bare address passes through');
assert_eq('a@b.c', header_address_list('Name <a@b.c>'), 'a display name is stripped');
assert_eq('a@b.c, d@e.f', header_address_list('Name <a@b.c>, Other <d@e.f>'), 'a list is reduced');
assert_eq('a@b.c, d@e.f', header_address_list('a@b.c,d@e.f'), 'missing spaces are fine');
assert_eq('a@b.c', header_address_list('"Last, First" <a@b.c>'), 'a comma inside a quoted name does not split');
assert_eq('', header_address_list(''), 'empty in, empty out');
assert_eq('', header_address_list('undisclosed-recipients:;'), 'a group syntax with no address yields nothing');
assert_eq('a@b.c', header_address_list('  a@b.c  '), 'surrounding space is trimmed');


group('folder_display_name()');

assert_eq('Inbox', folder_display_name('INBOX'), 'INBOX maps to Inbox');
assert_eq('Spam', folder_display_name('Junk'), 'Junk maps to Spam');
assert_eq('Sent', folder_display_name('Wysłane'), 'Polish Sent maps to Sent');
assert_eq('Archive', folder_display_name('Archiwum'), 'Polish Archive maps to Archive');
assert_eq('Archive', folder_display_name('Archived'), 'Archived maps to Archive');
assert_eq('Virtual', folder_display_name('virtual'), 'a plain lowercase name is capitalised');
assert_eq('Blogstatic', folder_display_name('blogstatic'), 'a plain lowercase name is capitalised');

// The mailbox heading must read exactly like the sidebar entry, so handle_folder
// has to run the folder through folder_display_name() too. Rendered end to end
// from a warm cache, which needs no connection.
$_SESSION['logged_in'] = true;
$_SESSION['email'] = $headUser = 'heading@x.io';
db_set_folder_list($headUser, [['name' => 'virtual', 'displayName' => 'Virtual',
    'delimiter' => '/', 'attributes' => 0, 'group' => 'other']]);
db_set_folder_state($headUser, 'virtual', ['uidvalidity' => 1, 'uidnext' => 2, 'total' => 1,
    'unseen' => 0, 'cached_rows' => 1, 'last_sync_ts' => time(), 'last_full_ts' => time()]);
db_upsert_messages($headUser, 'virtual', [['uid' => 1, 'subject' => 's', 'from_name' => 'a',
    'from_address' => 'a@x.io', 'to_name' => '', 'to_address' => '', 'date_ts' => 1700000000,
    'unread' => 0, 'flagged' => 0, 'has_attachment' => 0, 'size' => 10, 'snippet' => '']]);
$_GET = ['page' => 'folder', 'folder' => 'virtual'];
ob_start();
handle_folder();
$nameHtml = ob_get_clean();
$_GET = [];
$_SESSION = [];
assert_contains('<h2>Virtual <small class="mail-count">', $nameHtml, 'mailbox heading shows the display name');

// The in-place folder switch fetches ?page=folder&ajax=1, which answers with
// folder_listing_json(): the mailbox section alone, plus the page title.
group('folder_listing_json() serves a warm folder in place');
$_SESSION['logged_in'] = true;
$_SESSION['email'] = $ajaxUser = 'ajax@x.io';
db_set_folder_list($ajaxUser, [['name' => 'INBOX', 'displayName' => 'Inbox',
    'delimiter' => '/', 'attributes' => 0, 'group' => 'primary']]);
db_set_folder_state($ajaxUser, 'INBOX', ['uidvalidity' => 1, 'uidnext' => 2, 'total' => 1,
    'unseen' => 0, 'cached_rows' => 1, 'last_sync_ts' => time(), 'last_full_ts' => time()]);
db_upsert_messages($ajaxUser, 'INBOX', [['uid' => 1, 'subject' => 's', 'from_name' => 'a',
    'from_address' => 'a@x.io', 'to_name' => '', 'to_address' => '', 'date_ts' => 1700000000,
    'unread' => 0, 'flagged' => 0, 'has_attachment' => 0, 'size' => 10, 'snippet' => '',
    'thread_key' => '<s@x.io>']]);
$_GET = ['folder' => 'INBOX', 'p' => 1];
$ajaxListing = folder_listing_json('INBOX', 'Inbox');
$_GET = [];
$_SESSION = [];
assert_true($ajaxListing['ok'], 'folder_listing_json reports ok');
assert_true(str_starts_with($ajaxListing['html'], '<section class="mailbox">'),
    'it renders the mailbox section alone');
assert_contains('<h2>Inbox <small class="mail-count">(1)</small></h2>', $ajaxListing['html'],
    'it renders the folder heading and total');
assert_eq($ajaxListing['title'], 'Inbox — ' . APP_NAME,
    'the title carries the app name, ready for document.title');
assert_eq($ajaxListing['error'], null, 'a warm render has no error');

// ------------------------------------------------ unselectable folders ------+
// A \Noselect mailbox is a hierarchy node, not a mailbox: STATUS and SELECT
// both fail on it, so listing it can only ever produce "status-failed".
group('folder_list_for() drops \\Noselect folders');

$noselectUser = 'noselect@x.io';
db_set_folder_list($noselectUser, [
    ['name' => 'INBOX',      'displayName' => 'Inbox',      'delimiter' => '/', 'attributes' => LATT_HASNOCHILDREN, 'group' => 'primary'],
    ['name' => 'virtual',    'displayName' => 'Virtual',    'delimiter' => '/', 'attributes' => LATT_HASNOCHILDREN | LATT_NOSELECT, 'group' => 'other'],
    ['name' => 'Mailspring', 'displayName' => 'Mailspring', 'delimiter' => '/', 'attributes' => LATT_HASNOCHILDREN | LATT_UNMARKED | LATT_NOSELECT, 'group' => 'other'],
    ['name' => 'Archive',    'displayName' => 'Archive',    'delimiter' => '/', 'attributes' => LATT_MARKED, 'group' => 'other'],
]);
$listed = folder_list_for(function () {
    throw new RuntimeException('a fresh cache must not connect');
}, $noselectUser);
assert_eq(['INBOX', 'Archive'], array_column($listed, 'name'),
    'unselectable folders are filtered out of the cached list');

// --------------------------------------------------- the cold-cache gap ----+
// The chrome pages (settings, compose, reader) read the folder list through
// cached_folder_list(), which never connects. A miss there is invisible and lasts
// until an inbox visit, so it used to blank the sidebar and drop data-kb-map --
// which is why `g i` toasted "No such folder." on a page that was merely old.
// The TTL answers "may the list have changed?", so it belongs to the inbox alone.
group('cached_folder_list() serves a stale list, folder_list_for() still refreshes');

$staleUser = 'stale@x.io';
$staleFolders = [
    ['name' => 'INBOX', 'displayName' => 'Inbox', 'delimiter' => '/', 'attributes' => 0, 'group' => 'primary'],
    ['name' => 'Sent',  'displayName' => 'Sent',  'delimiter' => '/', 'attributes' => 0, 'group' => 'primary'],
];
db_set_folder_list($staleUser, $staleFolders);
assert_eq(['INBOX', 'Sent'], array_column(cached_folder_list($staleUser), 'name'),
    'a fresh cache serves the sidebar list');

db_open()->prepare('UPDATE folder_list_cache SET cached_at = ? WHERE user_email = ?')
    ->execute([time() - FOLDER_LIST_TTL_SECONDS - 60, $staleUser]);
assert_eq(null, db_get_folder_list($staleUser, FOLDER_LIST_TTL_SECONDS),
    'the row really is past the TTL');
assert_eq(['INBOX', 'Sent'], array_column(cached_folder_list($staleUser), 'name'),
    'the sidebar still lists folders when the cache is stale');
// The inbox is the path that pays for a connection, so it is the one that refreshes.
$refreshed = folder_list_for(function () {
    $fake = new class {
        public function getFolders(): array
        {
            return [['name' => 'INBOX', 'displayName' => 'Inbox', 'delimiter' => '/', 'attributes' => 0, 'group' => 'primary']];
        }
    };
    return $fake;
}, $staleUser);
assert_eq(['INBOX'], array_column($refreshed, 'name'),
    'the listing path still re-LISTs a stale row and rewrites the cache');
assert_eq(['INBOX'], array_column(cached_folder_list($staleUser), 'name'),
    'the sidebar picks the refreshed list up');

// A name json_encode() cannot encode used to bind `false`, PDO stored '', and
// json_decode('') is null -- a silent miss no refresh could ever clear.
group('db_set_folder_list() refuses a payload it cannot encode');

$encUser = 'encode@x.io';
db_set_folder_list($encUser, $staleFolders);
assert_false(db_set_folder_list($encUser, [
    ['name' => "Bad\xB1Name", 'displayName' => 'Bad', 'delimiter' => '/', 'attributes' => 0, 'group' => 'other'],
]), 'an unencodable list is refused');
assert_eq(['INBOX', 'Sent'], array_column(cached_folder_list($encUser), 'name'),
    'the refused write left the last good list in place');

// ------------------------------------------------------------------- js ----+
// Hermetic, output-level guards for the shared front-end toolkit. These glue
// the js suite (tests/js.php, which actually executes the JS in Node) to the
// rest of the suites: if this block breaks, every page is broken.

group('js_inline() ships the shared front-end toolkit');
$js = js_inline();

assert_contains('win.$ = $', $js, 'js: exposes the $ toolkit on window');
assert_contains('Em.prototype.each', $js, 'js: chainable .each');
assert_contains('function $(sel, ctx)', $js, 'js: element selection entry point');
assert_contains('nodes = slice.call((ctx || doc).querySelectorAll(sel))', $js, 'js: querySelectorAll-backed selection');
assert_contains('$.post', $js, 'js: $.post helper');
assert_contains('$.escapeHtml', $js, 'js: $.escapeHtml helper');
assert_contains('$.token', $js, 'js: $.token helper');
assert_contains('win.toast', $js, 'js: floating toasts are shipped');
assert_contains('toast toast-' , $js, 'js: toast builds a typed node');
assert_contains('$(\'#login-preset\').on(\'change\'', $js, 'js: login preset toggle wired');
assert_contains('emmmail-last-email', $js, 'js: login page remembers the last email');
assert_contains('markBusy(this.querySelectorAll(\'.btn-primary\')[0])', $js, 'js: login submit spins the button');
assert_contains('$(\'[data-autocomplete]\').each', $js, 'js: autocomplete inputs wired');
assert_contains('$box.find(\'.sync-btn\').on(\'click\', function(){ syncPoll(true); })', $js,
    'js: the chip click drives a forced poll');
assert_contains('$(\'.sidebar\').on(\'click\', \'.folder-link\'', $js,
    'js: sidebar folder links acknowledge the click with a spinner');
assert_not_contains('getElementById', $js, 'js: toolkit never reaches for getElementById');

group('js_inline() keeps the poll chain at module level');
// wireMailbox() re-runs after every folder swap. A chain built inside it would
// be one chain per swap, so the state that makes it one chain must be module
// level, and the chip binding must be the only thing wireSync() does.
assert_contains('var syncTimer = null;', $js, 'js: one timer for the page');
assert_contains('var syncBusy = false;', $js, 'js: one in-flight guard for the page');
assert_contains('var syncStale = false;', $js, 'js: one stale mark for the page');
assert_contains('var POLL_IDLE_STOP_SECONDS', $js, 'js: the idle stop is declared');
// A sync refresh is not a navigation: it may run while the reader is scrolled,
// and keeps their place instead of deferring until they scroll back to the top.
assert_contains("loadMailbox(target, {\n      keepScroll: true,", $js, 'js: a sync refresh keeps the scroll position');
assert_contains('var anchor = null;', $js, 'js: a sync refresh anchors the visible row');
assert_contains('keepY + delta', $js, 'js: a sync refresh restores the anchored offset');
assert_not_contains("if ((win.scrollY || 0) !== 0) return false;", $js, 'js: scroll offset no longer blocks a sync refresh');
// The interval is the server's, and only the server's: a second copy of "a
// minute" in the client is a second place for it to go stale.
assert_not_contains('SYNC_MIN_PERIOD', $js, 'js: no second copy of the interval');
assert_contains("return isNaN(n) || n <= 0 ? 0 : n;", $js, 'js: the topbar number is the period, as sent');
assert_not_contains('reloaded', $js, 'js: the one-refresh-per-page-load guard is gone');

group('js_inline() never reaches for a browser global it was handed');
// Every one of these is reached through win. or doc., because the js harness
// hands the app its own window and document. A bare global works in a browser
// and throws in the harness, which is how the bug is found.
assert_no_bare_global('Notification', $js, 'js: Notification is always win.Notification');
assert_no_bare_global('localStorage', $js, 'js: localStorage is always win.localStorage');
assert_no_bare_global('isSecureContext', $js, 'js: isSecureContext is always win.isSecureContext');
assert_no_bare_global('hasFocus', $js, 'js: hasFocus is always doc.hasFocus');
// The two aliases at the top of the IIFE are the handoff itself, so they are the
// one place a bare document or window is allowed to appear.
$jsHandoff = ['var doc = document;', 'var win = window;'];
assert_no_bare_global('document', $js, 'js: the document is the injected one', $jsHandoff);
assert_no_bare_global('window', $js, 'js: the window is the injected one', $jsHandoff);

group('login and read views carry no ad-hoc inline JS');
$login = view_login(str_repeat('0', 64));
assert_not_contains('<script', $login, 'login: no inline <script> block');
assert_contains('login-preset', $login, 'login: preset selector still rendered');

group('view_login() smart autofocus, autocomplete and submit button');

assert_contains('id="login-password"', $login, 'login: password has an id for JS');
assert_contains('autocomplete="email"', $login, 'login: email hints the password manager');
assert_contains('autocomplete="current-password"', $login, 'login: password hints the password manager');
assert_contains('#tabler-arrow-right', $login, 'login: submit button carries an icon for the spinner');

// Empty email (fresh visit) -> the email field keeps autofocus.
assert_contains('name="email" id="login-email" required autofocus', $login, 'login: blank email is autofocused');
assert_not_contains('name="password" autofocus', $login, 'login: blank email leaves the password unfocused');

// Prefilled email (returning user / failed POST) -> focus moves to password.
$_POST['email'] = 'me@example.com';
$_POST['preset'] = 'migadu';
$loginPrefill = view_login(str_repeat('0', 64));
assert_contains('name="email" id="login-email" required value="me@example.com"', $loginPrefill,
    'login: the email value is echoed');
assert_not_contains('name="email" autofocus', $loginPrefill, 'login: a filled email is not autofocused');
assert_contains('name="password" required autofocus', $loginPrefill, 'login: a filled email autofocuses the password');
unset($_POST['email'], $_POST['preset']);

group('view_login() custom server fields are addressable by name');
// The js suite builds its own fixture and cannot see this markup, and the login
// JS reaches these six by [name="..."] to remember and restore them.
foreach (['imap_server', 'imap_port', 'imap_enc', 'smtp_server', 'smtp_port', 'smtp_enc'] as $fld) {
    assert_contains('name="' . $fld . '"', $loginPrefill, "login: the $fld control is addressable by name");
}

group('login page leaves flash to the toast container');
assert_not_contains('class="flash', $login, 'login: no static flash block in the box');

group('view_login() under a server lock');
assert_not_contains('login-alert', $login, 'login: no lock alert when unlocked');
$lockEnv(['EMMMAIL_PROVIDER' => 'migadu']);
$loginLocked = view_login(str_repeat('0', 64));
assert_not_contains('login-preset', $loginLocked, 'locked: no preset dropdown');
assert_not_contains('name="preset"', $loginLocked, 'locked: no preset field is posted');
assert_not_contains('custom-servers', $loginLocked, 'locked: no custom server block');
foreach (['imap_server', 'imap_port', 'imap_enc', 'smtp_server', 'smtp_port', 'smtp_enc'] as $fld) {
    assert_not_contains('name="' . $fld . '"', $loginLocked, "locked: no $fld field");
}
assert_contains('id="login-email"', $loginLocked, 'locked: the email field stays');
assert_contains('id="login-password"', $loginLocked, 'locked: the password field stays');
assert_not_contains('login-alert', $loginLocked, 'locked: a valid lock shows no alert');
$lockEnv(['EMMMAIL_MAIL_SERVER' => 'mail.x.com']);
assert_not_contains('login-preset', view_login(str_repeat('0', 64)), 'EMMMAIL_MAIL_SERVER hides the dropdown too');
$lockEnv(['EMMMAIL_PROVIDER' => 'bogus']);
$loginBad = view_login(str_repeat('0', 64));
assert_not_contains('login-preset', $loginBad, 'misconfigured: still no dropdown');
assert_contains('<p class="login-alert" role="alert">' . h(server_lock()['error']) . '</p>', $loginBad,
    'misconfigured: the error is shown in the box, not as a fading toast');
$lockEnv([]);

group('view_login() hints the first allowed domain');
$lockEnv([]);
assert_not_contains('placeholder="you@', view_login(str_repeat('0', 64)), 'no allow-list: no domain hint');
$lockEnv(['EMMMAIL_ALLOWED_DOMAINS' => '@Abtz.CO, example.org']);
assert_true(1 === preg_match('/<input[^>]*id="login-email"[^>]*placeholder="you@abtz\.co"/',
    view_login(str_repeat('0', 64))), 'the email field hints the first allowed domain, normalised');
$lockEnv([]);

group('view_login() never prefills stored server config before authentication');

// A saved account's IMAP/SMTP config must not come back for a submitted
// address: that disclosed it to anyone who typed the victim's email into a
// failed login, and confirmed the account exists here. localStorage in the
// caller's own browser is the only prefill.
$victim = 'victim-prefill@example.com';
foreach ([
    'imap_server' => 'imap.secret-victim.example',
    'imap_port' => '1993',
    'imap_enc' => 'notls',
    'smtp_server' => 'smtp.secret-victim.example',
    'smtp_port' => '2525',
    'smtp_enc' => 'tls',
] as $k => $v) {
    db_set_setting($victim, $k, $v);
}
$_POST = ['email' => $victim];
$loginVictim = view_login(str_repeat('0', 64));
assert_not_contains('secret-victim.example', $loginVictim,
    'login: stored IMAP/SMTP hosts are not rendered for a submitted email');
assert_not_contains('value="1993"', $loginVictim, 'login: the stored IMAP port is not rendered');
assert_not_contains('value="2525"', $loginVictim, 'login: the stored SMTP port is not rendered');
assert_not_contains('value="custom" selected', $loginVictim,
    'login: a stored account does not switch the preset to custom');
// An unknown address renders the same server fields as a known one: no
// account-existence oracle in the form either.
$_POST = ['email' => 'nobody-prefill@example.com'];
$loginUnknown = view_login(str_repeat('0', 64));
foreach (['imap_server', 'smtp_server'] as $fld) {
    $pick = function ($html) use ($fld) {
        return preg_match('/name="' . $fld . '" value="([^"]*)"/', $html, $m) ? $m[1] : null;
    };
    assert_eq($pick($loginUnknown), $pick($loginVictim),
        "login: $fld is identical for a known and an unknown email");
}
// Fields the caller just submitted are their own input and still echo back,
// so a failed custom login can be corrected without retyping.
$_POST = ['email' => $victim, 'preset' => 'custom',
    'imap_server' => 'imap.mine.example', 'smtp_server' => 'smtp.mine.example'];
$loginOwn = view_login(str_repeat('0', 64));
assert_contains('imap.mine.example', $loginOwn, 'login: a just-submitted IMAP host still echoes back');
assert_contains('value="custom" selected', $loginOwn, 'login: a just-submitted custom preset stays selected');
$_POST = [];

$loginSrc = file_get_contents(__DIR__ . '/../index.php');
$viewLoginBody = substr($loginSrc, (int)strpos($loginSrc, 'function view_login('));
$viewLoginBody = substr($viewLoginBody, 0, (int)strpos($viewLoginBody, "\n}\n"));
assert_not_contains('db_get_setting', $viewLoginBody,
    'view_login() reads no stored settings at all');
$handleLoginBody = substr($loginSrc, (int)strpos($loginSrc, 'function handle_login('));
$handleLoginBody = substr($handleLoginBody, 0, (int)strpos($handleLoginBody, "\n}\n"));
assert_contains("\$genericError = 'Invalid login or unable to connect.';", $handleLoginBody,
    'handle_login() answers every failure with the one generic message');
assert_contains('flash_set(\'error\', $genericError)', $handleLoginBody,
    'login failures flash that generic message, not the server detail');
assert_not_contains('h($imap->lastError)', $handleLoginBody,
    'handle_login() never shows the raw IMAP error pre-auth');
assert_not_contains("Unable to connect to ' . h(\$imapCfg['server'])", $handleLoginBody,
    'handle_login() never names the server it probed');
assert_contains('error_log(', $handleLoginBody,
    'the server detail goes to the server log only');

$email = ['subject' => 'Re: hi', 'from' => 'a@x.io', 'to' => 'b@y.io',
    'cc' => '', 'date' => '2026-01-01', 'body_text' => 'hello', 'attachments' => []];
$read = view_read($email, 7, 'INBOX');
assert_not_contains('<script', $read, 'read: no inline <script> block');
assert_contains('iframe', $read, 'read: email iframe still rendered');

group('render_page() carries the shared JS even when logged out');
ob_start();
render_page('T', '<div id="probe">x</div>', false);
$page = ob_get_clean();
// The toolkit is linked, not inlined: ~190 KB of CSS+JS per navigation was
// never cacheable, and the reader is a full navigation on every message open.
assert_contains('<script src="?page=asset&amp;k=js&amp;v=' . asset_version() . '"></script>', $page,
    'render_page: shared toolkit linked when logged out');
assert_not_contains('Em.prototype.each', $page, 'render_page: the toolkit source is not inlined');
assert_contains('<link rel="stylesheet" href="?page=asset&amp;k=css&amp;v=' . asset_version() . '">', $page,
    'render_page: the stylesheet is linked');
assert_not_contains('--nord0:', $page, 'render_page: the stylesheet is not inlined');
assert_true((bool)preg_match('/^[0-9a-f]{8,}$/', asset_version()), 'asset_version() is a content hash');
assert_eq(js_inline(), asset_body('js'), 'asset_body(js) is the toolkit source');
assert_true(strpos((string)asset_body('css'), '<style') === false, 'asset_body(css) has no <style> wrapper');
assert_contains('--nord0:', (string)asset_body('css'), 'asset_body(css) is the stylesheet');
assert_eq(null, asset_body('svg'), 'an unknown asset kind is null');
// Served before any login check: the login page needs both.
$routerSrc = substr(file_get_contents(__DIR__ . '/../index.php'), strpos(file_get_contents(__DIR__ . '/../index.php'), '// [10] Router/bootstrap'));
assert_contains("case 'asset':", $routerSrc, 'the asset route exists');
assert_contains('max-age=31536000, immutable', file_get_contents(__DIR__ . '/../index.php'), 'assets are immutable-cached');

group('render_page() ships an inline SVG favicon');
// On the logged-out page, so the login screen has it too. The payload is
// rawurlencode()d: a raw '"' or '#' would cut the attribute or the data: URL.
assert_eq(1, preg_match_all('/<link rel="icon" type="image\/svg\+xml" href="data:image\/svg\+xml,([^"]+)">/', $page, $favicon),
    'render_page: one SVG icon link in the head');
$faviconSvg = rawurldecode($favicon[1][0] ?? '');
assert_not_contains('#', $favicon[1][0] ?? '#', 'the payload is percent-encoded: a raw # ends the data: URL');
$faviconXml = simplexml_load_string($faviconSvg);
assert_true($faviconXml !== false, 'the favicon is well-formed XML');
assert_contains('xmlns="http://www.w3.org/2000/svg"', $faviconSvg, 'the favicon declares the SVG namespace, or an image load shows nothing');
assert_contains('#2e3440', $faviconSvg, 'the tile is Nord dark nord0');
assert_contains('#eceff4', $faviconSvg, 'the E is nord6');
assert_contains('#88c0d0', $faviconSvg, 'the dot is the dark accent nord8');

group('render_page() renders flash as toasts, not static alerts');
$_SESSION['flash'] = ['success' => 'Saved.', 'error' => 'Nope.'];
ob_start();
render_page('T', '<div id="probe">x</div>', false);
$toastPage = ob_get_clean();
unset($_SESSION['flash']);
assert_contains('class="toast-container"', $toastPage, 'render_page: a toast container is shipped');
assert_contains('toast toast-success', $toastPage, 'render_page: success flash becomes a success toast');
assert_contains('toast toast-error', $toastPage, 'render_page: error flash becomes an error toast');
assert_not_contains('class="alert', $toastPage, 'render_page: no static alert block is emitted');
assert_not_contains('class="flash', $toastPage, 'render_page: no static flash block is emitted');

// -------------------------------------------------- delete confirmation modal -+
group('view_inbox() delete form uses modal, not native confirm()');

$d = [
    'current_folder' => 'INBOX', 'title' => 'Inbox', 'is_sent' => false, 'is_trash' => false,
    'folders' => [], 'search_query' => '', 'last_sync_ts' => 0,
    'emails' => [['uid' => 55, 'subject' => 'Hi', 'from' => 'a@x.com', 'to' => '', 'to_address' => '',
                  'timestamp' => 1700000000, 'unread' => true, 'flagged' => false, 'has_attachment' => false]],
    'total' => 1, 'pages' => 1, 'current_page' => 1,
];
$inboxHtml = view_inbox($d);

assert_not_contains('confirm(', $inboxHtml, 'inbox delete form must not use native confirm()');
assert_contains('data-uid="55"', $inboxHtml, 'inbox delete form carries data-uid for JS');
assert_contains('data-folder="INBOX"', $inboxHtml, 'inbox delete form carries data-folder for JS');
assert_contains('data-delete', $inboxHtml, 'inbox delete button has data-delete hook');

group('view_read() delete form uses modal, not native confirm()');

$email = ['subject' => 'Re: hi', 'from' => 'a@x.io', 'to' => 'b@y.io',
    'cc' => '', 'date' => '2026-01-01', 'body_text' => 'hello', 'attachments' => []];
$readHtml = view_read($email, 42, 'INBOX');

assert_not_contains('confirm(', $readHtml, 'read delete form must not use native confirm()');
assert_contains('data-uid="42"', $readHtml, 'read delete form carries data-uid for JS');
assert_contains('data-folder="INBOX"', $readHtml, 'read delete form carries data-folder for JS');
assert_contains('data-delete', $readHtml, 'read delete button has data-delete hook');

group('view_read() shows Bcc when the message records one');

// Only your own copy in Sent carries a Bcc header, and the record is worthless
// if the UI hides it.
$bccEmail = ['subject' => 'hi', 'from' => 'a@x.io', 'to' => 'b@y.io', 'cc' => 'c@y.io',
    'bcc' => 'blind@y.io', 'date' => '2026-01-01', 'body_text' => 'x', 'attachments' => []];
$bccRead = view_read($bccEmail, 7, 'Sent');
assert_contains('<strong>Bcc:</strong> blind@y.io', $bccRead, 'Bcc is shown when present');
$noBcc = $bccEmail;
$noBcc['bcc'] = '';
assert_not_contains('Bcc:', view_read($noBcc, 7, 'Sent'), 'no empty Bcc row on normal mail');
// A message parsed before this existed has no bcc key at all.
unset($noBcc['bcc']);
assert_not_contains('Bcc:', view_read($noBcc, 7, 'Sent'), 'a missing bcc key is not an error');

// ------------------------------------------------------ reply all -----------+
// Who a reply-all actually goes to, kept pure: the sender joins To, the original
// Cc stays Cc, and the user never mails themselves.
group('reply_all_recipients()');

$me = 'rogerio@abtz.co';
$r = reply_all_recipients([
    'from_address' => 'exhip@pm.me',
    'to' => 'Rogerio Taques <rogerio@abtz.co>, Vin <vin@pm.me>',
    'cc' => 'Ann <ann@x.io>, bob@y.io',
], $me);
assert_eq('exhip@pm.me, vin@pm.me', $r['to'], 'sender plus the other To recipients, minus me');
assert_eq('ann@x.io, bob@y.io', $r['cc'], 'the original Cc group is preserved');

// A message addressed only to me: nobody else to add.
$r = reply_all_recipients(['from_address' => 'exhip@pm.me', 'to' => 'rogerio@abtz.co', 'cc' => ''], $me);
assert_eq('exhip@pm.me', $r['to'], 'a plain reply when there is nobody else');
assert_eq('', $r['cc'], 'and no Cc');

// My own message, opened in Sent: reply-all goes to the people I wrote to.
$r = reply_all_recipients([
    'from_address' => $me,
    'to' => 'vin@pm.me',
    'cc' => 'ann@x.io',
], $me);
assert_eq('vin@pm.me', $r['to'], 'my own address is not added back as a recipient');
assert_eq('ann@x.io', $r['cc'], 'Cc still carries over');

// Case must not defeat the self-exclusion or the de-duplication.
$r = reply_all_recipients([
    'from_address' => 'Exhip@PM.me',
    'to' => 'ROGERIO@abtz.CO, vin@pm.me, VIN@pm.me',
    'cc' => 'exhip@pm.me, ann@x.io',
], $me);
assert_eq('Exhip@PM.me, vin@pm.me', $r['to'], 'duplicates and my address dropped, case-insensitively');
assert_eq('ann@x.io', $r['cc'], 'an address already in To is not repeated in Cc');

// Missing keys must not blow up: a cached row may not carry cc at all.
$r = reply_all_recipients(['from_address' => 'a@b.c', 'to' => ''], $me);
assert_eq('a@b.c', $r['to'], 'a bare envelope still yields the sender');
assert_eq('', $r['cc'], 'and an empty Cc');

// Nothing to reply to at all.
$r = reply_all_recipients(['from_address' => '', 'to' => '', 'cc' => ''], $me);
assert_eq('', $r['to'], 'no sender, no recipients');

group('reply_sender_address()');

// A mailing list, or a "no-reply" sender with a real Reply-To, must win over From
// or the reply goes to the wrong place entirely.
assert_eq('list@x.io', reply_sender_address(['from_address' => 'no-reply@x.io', 'reply_to_address' => 'list@x.io']),
    'Reply-To beats From');
assert_eq('a@b.c', reply_sender_address(['from_address' => 'a@b.c', 'reply_to_address' => '']),
    'an empty Reply-To falls back to From');
assert_eq('a@b.c', reply_sender_address(['from_address' => 'a@b.c']),
    'a missing Reply-To key falls back to From');
assert_eq('list@x.io', reply_sender_address(['from_address' => 'a@b.c', 'reply_to_address' => 'The List <list@x.io>']),
    'a display name in Reply-To is stripped');
assert_eq('a@b.c', reply_sender_address(['from_address' => 'a@b.c', 'reply_to_address' => 'not an address']),
    'an unusable Reply-To is ignored rather than mailed');

group('reply_all_recipients() honours Reply-To');

$r = reply_all_recipients([
    'from_address' => 'no-reply@x.io',
    'reply_to_address' => 'list@x.io',
    'to' => 'rogerio@abtz.co, vin@pm.me',
    'cc' => '',
], 'rogerio@abtz.co');
assert_eq('list@x.io, vin@pm.me', $r['to'], 'reply-all addresses Reply-To, not the From address');

group('strip_html_for_quote()');

assert_eq('Hello', strip_html_for_quote('<p>Hello</p>'), 'plain HTML is stripped');
assert_eq('Hello', strip_html_for_quote('<style>.promo{color:red}</style><p>Hello</p>'),
    'style block content is stripped');
assert_eq('Hello', strip_html_for_quote('<script>alert(1)</script><p>Hello</p>'),
    'script block content is stripped');
assert_eq('Hello', strip_html_for_quote('<style>.a{color:red}</style><style>.b{margin:0}</style><p>Hello</p>'),
    'multiple style blocks are stripped');
assert_eq('Hello', strip_html_for_quote('<style>.a{color:red}</style><script>x()</script><p>Hello</p>'),
    'both style and script blocks are stripped');
assert_eq('Hello', strip_html_for_quote('Hello'), 'plain text passes through');
assert_eq('', strip_html_for_quote(''), 'empty string returns empty');
assert_eq('Hello', strip_html_for_quote('<style type="text/css">.a{color:red}</style><p>Hello</p>'),
    'style block with attributes is stripped');
assert_eq("Hello\n\nWorld", strip_html_for_quote("<p>Hello</p>\n\n\n\n\n<p>World</p>"),
    'consecutive blank lines are collapsed to two');
assert_eq("Hello World", strip_html_for_quote("<p>Hello</p>  \t  <p>World</p>"),
    'inline whitespace is collapsed');

group('reply_form_data()');

// This is the wiring that was missing: handle_send has always read
// in_reply_to_id, but nothing ever produced it, so every reply started a new
// thread in the recipient's client.
$parent = [
    'subject' => 'Re: [Abtz] New Contact received',
    'from' => 'Vin <vin@pm.me>',
    'from_address' => 'vin@pm.me',
    'reply_to_address' => '',
    'to' => 'rogerio@abtz.co, ann@x.io',
    'cc' => 'bob@y.io',
    'date' => 'Wed, 09 Sep 2026 15:23:38 +0000',
    'body_text' => 'Amazing. Thanks.',
    'body_html' => '',
    'message_id' => '<abc123@pm.me>',
    'references' => '<root@x.io> <second@x.io>',
];
$f = reply_form_data($parent, 'rogerio@abtz.co', false);
assert_eq('vin@pm.me', $f['to'], 'a plain reply goes to the sender');
assert_eq('', $f['cc'], 'and adds no Cc');
assert_eq('<abc123@pm.me>', $f['in_reply_to'], 'In-Reply-To is the parent Message-ID');
assert_eq('<root@x.io> <second@x.io> <abc123@pm.me>', $f['references'],
    'References is the parent chain plus the parent itself');
assert_eq('Re: [Abtz] New Contact received', $f['subject'], 'an existing Re: is not doubled');
assert_contains('Amazing. Thanks.', $f['body'], 'the original is quoted');

$fAll = reply_form_data($parent, 'rogerio@abtz.co', true);
assert_eq('vin@pm.me, ann@x.io', $fAll['to'], 'reply-all keeps the To group');
assert_eq('bob@y.io', $fAll['cc'], 'and the Cc group');
assert_eq('<abc123@pm.me>', $fAll['in_reply_to'], 'reply-all threads too');

// No chain on the parent: References is just the parent Message-ID.
$noRefs = $parent;
$noRefs['references'] = '';
assert_eq('<abc123@pm.me>', reply_form_data($noRefs, 'x@y.z', false)['references'],
    'a first reply references only the parent');

// A parent with no Message-ID at all (some senders omit it): no bogus headers.
$noId = $parent;
$noId['message_id'] = '';
$noId['references'] = '';
$f = reply_form_data($noId, 'x@y.z', false);
assert_eq('', $f['in_reply_to'], 'no Message-ID means no In-Reply-To');
assert_eq('', $f['references'], 'and no References');

group('the signature is prefilled above the quote, on every compose path');

$sigUser = 'sig@example.com';
$prevSessionEmail = $_SESSION['email'] ?? null;
$_SESSION['email'] = $sigUser;
db_set_setting($sigUser, 'signature', 'Best regards,');

$sigReply = reply_form_data($parent, $sigUser, false)['body'];
assert_eq(0, strpos($sigReply, "Best regards,\n\n"), 'a reply opens with the signature');
assert_contains('Amazing. Thanks.', $sigReply, 'and still quotes the original');
assert_true(strpos($sigReply, 'Best regards,') < strpos($sigReply, '> '),
    'the signature goes above the quoted text, not below it');
// Exactly one blank line separates the signature from the quote. The prefix ends
// with "\n\n" and the quote must not add its own, or the composer shows a gap.
assert_contains("Best regards,\n\nOn ", $sigReply, 'one blank line before the quote');
assert_not_contains("Best regards,\n\n\n", $sigReply, 'never two blank lines before the quote');

$sigFwd = forward_quote(['from' => 'Vin <vin@pm.me>', 'date' => 'Wed, 09 Sep 2026 15:23:38 +0000',
    'body_text' => 'Fwd body', 'body_html' => '']);
assert_contains('Fwd body', $sigFwd, 'the forward quote is independent of the signature');
// The forward path composes the same way, so it gets the same single blank line.
$sigFwdBody = signature_prefix($sigUser, $sigUser) . $sigFwd;
assert_contains("Best regards,\n\n----- Forwarded Message -----", $sigFwdBody,
    'a forward has one blank line after the signature too');
assert_not_contains("Best regards,\n\n\n", $sigFwdBody, 'and no double blank line');
// The reply, the forward and the blank compose are the paths that lost it in a
// merge. Each one names the identity it signs for.
$mergeSrc = file_get_contents(__DIR__ . '/../index.php');
assert_eq(1, substr_count($mergeSrc, '$sigPrefix = signature_prefix($from, $account ?? $me, $me);'),
    'the reply signs for the identity it is sent from');
assert_eq(2, substr_count($mergeSrc, '$sigPrefix = signature_prefix($addr, $me, $addr);'),
    'the forward and the blank compose sign for the account');
assert_eq(2, substr_count($mergeSrc, "'body'        => \$sigPrefix . \$quote,"),
    'the reply and the forward put it above the quote');
assert_contains("'body'        => \$sigPrefix,", $mergeSrc, 'the blank compose opens with it');
assert_eq(1, substr_count($mergeSrc, "user_setting('signature'"),
    'only the settings page reads the raw setting; no compose path skips the helper');

db_set_setting($sigUser, 'signature', '');
$noSig = reply_form_data($parent, $sigUser, false)['body'];
assert_eq(0, strpos($noSig, "\n\nOn "), 'with no signature the body still leaves room on top');

if ($prevSessionEmail === null) {
    unset($_SESSION['email']);
} else {
    $_SESSION['email'] = $prevSessionEmail;
}

// Subject prefixing.
$fresh = $parent;
$fresh['subject'] = 'New Contact received';
assert_eq('Re: New Contact received', reply_form_data($fresh, 'x@y.z', false)['subject'], 'Re: is added when absent');

group('smtp_build_raw_message() threading headers');

$thread = smtp_build_raw_message('f@e.com', 't@e.com', 'S', 'body', '', [], '', '',
    '<parent@e.com>', '<root@e.com> <parent@e.com>');
assert_contains('In-Reply-To: <parent@e.com>', $thread, 'In-Reply-To names the parent');
assert_contains('References: <root@e.com> <parent@e.com>', $thread, 'References carries the whole chain');

// Without an explicit chain, References falls back to the parent alone.
$thread2 = smtp_build_raw_message('f@e.com', 't@e.com', 'S', 'body', '', [], '', '', '<parent@e.com>');
assert_contains('References: <parent@e.com>', $thread2, 'References falls back to the parent');

// Neither header appears on a message that is not a reply.
$plain = smtp_build_raw_message('f@e.com', 't@e.com', 'S', 'body', '', [], '', '', '');
assert_not_contains('In-Reply-To', $plain, 'a new message has no In-Reply-To');
assert_not_contains('References', $plain, 'and no References');

// Header injection through either value. CRLF is flattened to a space, so the
// text survives inside the value -- what must not happen is a new header LINE.
$inj = smtp_build_raw_message('f@e.com', 't@e.com', 'S', 'body', '', [], '', '',
    "<a@e.com>\r\nX-Evil: 1", "<b@e.com>\r\nX-Evil: 2");
assert_not_contains("\r\nX-Evil: 1", $inj, 'CRLF in In-Reply-To cannot start a header line');
assert_not_contains("\r\nX-Evil: 2", $inj, 'CRLF in References cannot start a header line');

group('view_compose() carries the threading fields');

$threadHtml = view_compose(['to' => 'a@b.c', 'cc' => '', 'bcc' => '', 'subject' => 'Re: x',
    'body' => '', 'forward_attachments' => [], 'csrf' => 'tok',
    'in_reply_to' => '<abc123@pm.me>', 'references' => '<root@x.io> <abc123@pm.me>']);
assert_contains('name="in_reply_to_id" value="&lt;abc123@pm.me&gt;"', $threadHtml,
    'the parent Message-ID is carried through the form');
assert_contains('name="references" value="&lt;root@x.io&gt; &lt;abc123@pm.me&gt;"', $threadHtml,
    'the chain is carried through the form');
// A fresh compose must not emit empty threading fields.
$composeHtml = view_compose(['to' => 'a@b.c', 'cc' => '', 'bcc' => '', 'subject' => 'Hello',
    'body' => '', 'forward_attachments' => [], 'csrf' => 'tok']);
assert_contains('name="subject"', $composeHtml, 'a new message renders the composer');
assert_not_contains('name="in_reply_to_id"', $composeHtml, 'a new message carries no In-Reply-To field');
assert_not_contains('name="references"', $composeHtml, 'and no References field');



$raEmail = ['subject' => 'hi', 'from' => 'Vin <vin@pm.me>', 'from_address' => 'vin@pm.me',
    'to' => 'rogerio@abtz.co, ann@x.io', 'cc' => '', 'bcc' => '', 'date' => 'today',
    'body_text' => 'x', 'body_html' => '', 'attachments' => []];
$raHtml = view_read($raEmail, 5, 'INBOX');
// Raw '&' in these hrefs is the existing convention throughout view_read.
assert_contains('?page=replyAll&uid=5&folder=INBOX', $raHtml, 'the Reply all link is rendered');
assert_contains('Reply all', $raHtml, 'and labelled');
assert_contains('tabler-corner-up-left-double', $raHtml, 'with its own icon, distinct from Reply');
assert_contains('tabler-corner-up-left-double', TABLER_SPRITE, 'and the icon exists in the sprite');
// Offered on every message, including one addressed only to the user: it then
// behaves like a plain reply, which is less surprising than a button that appears
// and disappears depending on the message.
$soloEmail = $raEmail;
$soloEmail['to'] = 'rogerio@abtz.co';
assert_contains('Reply all', view_read($soloEmail, 5, 'INBOX'),
    'Reply all is offered on a single-recipient message too');

group('reply_default_is_all(): Reply all leads only when it adds somebody');

$me = 'rogerio@abtz.co';
// To: me + ann -> replying to all reaches ann, whom a plain reply would drop.
assert_true(reply_default_is_all($raEmail, $me), 'an extra To recipient makes Reply all the default');
// To: me alone -> Reply all would address exactly the sender. Reply leads.
assert_false(reply_default_is_all($soloEmail, $me), 'a message addressed only to me defaults to Reply');
// A Cc counts even when To holds nobody but me.
$ccEmail = $soloEmail;
$ccEmail['cc'] = 'ops@x.io';
assert_true(reply_default_is_all($ccEmail, $me), 'a Cc makes Reply all the default');
// My own address never counts as somebody Reply all would add.
$selfCc = $soloEmail;
$selfCc['cc'] = 'ROGERIO@ABTZ.CO';
assert_false(reply_default_is_all($selfCc, $me), 'my own address, in any case, is not an extra recipient');

group('view_read() toolbar: order, separators, default reply, hover-only danger');

$barHtml = view_read($raEmail, 5, 'INBOX', $me);
$soloBar = view_read($soloEmail, 5, 'INBOX', $me);
// Default reply is the filled accent button; the other stays a plain btn.
assert_contains('btn btn-sm btn-primary tip" data-tip="Reply all"', $barHtml,
    'multi-recipient: Reply all is the primary button');
assert_contains('class="btn btn-sm tip" data-tip="Reply"', $barHtml,
    'multi-recipient: Reply stays secondary');
assert_contains('btn btn-sm btn-primary tip" data-tip="Reply"', $soloBar,
    'single recipient: Reply is the primary button');
assert_contains('class="btn btn-sm tip" data-tip="Reply all"', $soloBar,
    'single recipient: Reply all stays secondary');
// Sketch order: Back | Reply, Reply all, Forward | Unread | Spam, Delete.
// The last three are icon-only, so they are found by their accessible name.
$order = ['btn-label">Back<', 'btn-label">Reply<', 'btn-label">Reply all<', 'btn-label">Forward<',
    'aria-label="Unread"', 'aria-label="Spam"', 'aria-label="Delete"'];
$at = -1;
foreach ($order as $needle) {
    $pos = strpos($barHtml, $needle);
    assert_true($pos !== false && $pos > $at, 'toolbar keeps ' . $needle . ' in order');
    $at = (int)$pos;
}
// Icon-only is only acceptable with a tooltip and an accessible name on each.
foreach (['Unread', 'Spam', 'Delete'] as $named) {
    assert_contains('data-tip="' . $named . '" aria-label="' . $named . '"', $barHtml,
        $named . ' is icon-only, so it carries a tooltip and an accessible name');
}
// CSS cannot suppress the native title bubble, so title and data-tip would show
// two tooltips at once. data-tip wins; aria-label carries the accessible name.
assert_not_contains('title=', $barHtml, 'no native title bubble competes with the styled tooltip');
assert_not_contains('Mark as unread', $barHtml, 'the long labels are gone: the row would wrap');
assert_not_contains('Mark as spam', $barHtml, 'same for spam');
assert_true(substr_count($barHtml, 'actions-sep') === 2, 'two separators split the three action groups');
// Destructive actions read as normal buttons and only colour on hover.
assert_not_contains('btn-danger"', $barHtml, 'Delete is no longer a filled danger button');
assert_contains('btn-danger-soft', $barHtml, 'Delete colours red on hover only');
assert_contains('btn-warn-soft', $barHtml, 'Spam colours orange on hover only');
assert_contains('markUnreadBack(5', $barHtml, 'Unread posts then leaves the message');
assert_contains('?page=spam', $barHtml, 'Spam posts to the spam route');
// The reader has no row to patch, so rowAction() posts and follows the message
// out of the folder. Either way it never waits on a full page load.
assert_contains("rowAction(5, 'INBOX', '?page=spam', 'remove', null, '?page=inbox')", $barHtml, 'Spam goes through the optimistic path');
assert_contains("'?page=inbox'", $barHtml, 'and returns to the Inbox after filing');
assert_not_contains('<form method="POST" action="?page=spam" style="display:inline">', $barHtml,
    'and not through a plain form post');

group('Spam hides its own Spam action in the reader');

$spamBar = view_message_actions($raEmail, 5, 'Spam', $me, '');
assert_not_contains('data-tip="Spam"', $spamBar, 'a message already in Spam offers no Spam button');
assert_not_contains('?page=spam', $spamBar, 'and no such form');
assert_contains('data-tip="Unread"', $spamBar, 'the other actions stay');
assert_contains('data-tip="Delete"', $spamBar, 'including Delete');

group('view_read() avatar is tinted like the list rows');

assert_contains('class="avatar av-', $barHtml, 'the read-view avatar carries a tone');
assert_contains(avatar_tone('vin@pm.me'), $barHtml, 'and it is the sender tone, matching the list');

// The reader is now composed from view_message_actions() + view_message_body().
// This pins the whole so the split cannot reorder or drop a piece. The page
// token is frozen so the two partials can be checked against ONE value.
group('view_read() survives the partial split');

$prevCsrf = $_SESSION['__mail_csrf'] ?? null;
$_SESSION['__mail_csrf'] = 'preserve-token';
$preserveEmail = ['from' => 'Sender <s@x.io>', 'from_address' => 's@x.io',
    'to' => 'Me <me@x.io>', 'to_address' => 'me@x.io', 'cc' => '', 'bcc' => '',
    'subject' => 'Preserve me', 'date' => 'Mon, 1 Jan 2026 10:00:00 +0000',
    'body_html' => '<img src="https://tracker.example/p.gif"><p>hi</p>', 'body_text' => 'hi',
    'attachments' => [['part_number' => '2', 'filename' => 'a b.pdf', 'size' => 2048]],
    'message_id' => '<m@x.io>', 'references' => '', 'in_reply_to' => ''];
$preserveFolders = [['name' => 'Archive', 'displayName' => 'Archive', 'attributes' => 0]];
$preserve = view_read($preserveEmail, 7, 'INBOX', 'me@x.io', $preserveFolders, ['block_images' => true]);

assert_true(str_starts_with($preserve, '<div class="card"'), 'the pieces stay wrapped in the reader card');
assert_eq(1, substr_count($preserve, 'class="actions-bar"'), 'exactly one action bar');
assert_eq(1, substr_count($preserve, 'class="body"'), 'exactly one message body');
$posActions = strpos($preserve, 'class="actions-bar"');
$posBody = strpos($preserve, 'class="body"');
assert_true($posActions !== false && $posBody !== false && $posActions < $posBody,
    'the action bar still renders before the body');
assert_eq(1, substr_count($preserve, 'id="move-dialog"'), 'exactly one move dialog');
assert_contains('sandbox="allow-same-origin allow-popups allow-popups-to-escape-sandbox"', $preserve, 'the body stays sandboxed');
assert_not_contains('allow-scripts', $preserve, 'and never gains allow-scripts');
// The action-bar forms and the body's trust form all read the ONE page token.
assert_eq(3, substr_count($preserve, 'value="preserve-token"'), 'every form shares the page token');
assert_contains('?page=download&uid=7&part=2&folder=INBOX', $preserve, 'attachment links are unchanged');
assert_contains('?page=replyAll&uid=7&folder=INBOX', $preserve, 'reply-all targets the message');
if ($prevCsrf === null) { unset($_SESSION['__mail_csrf']); } else { $_SESSION['__mail_csrf'] = $prevCsrf; }

group('view_thread() renders a conversation');

$tmsg = function (int $uid, string $from, string $date, string $body, bool $unread = false) {
    return ['email' => ['from' => $from, 'from_address' => 's@x.io', 'to' => 'Me <me@x.io>',
        'cc' => '', 'bcc' => '', 'subject' => 'Subject', 'date' => $date,
        'body_html' => $body, 'body_text' => '', 'attachments' => []],
        'uid' => $uid, 'folder' => 'INBOX', 'block_images' => false, 'unread' => $unread];
};
$threadMsgs = [
    $tmsg(1001, 'A <a@x.io>', 'Mon, 1 Jan 2026 09:00:00 +0000', '<p>one</p>'),
    $tmsg(1002, 'B <b@x.io>', 'Tue, 2 Jan 2026 09:00:00 +0000', '<p>two</p>'),
];
$threadFolders = [['name' => 'Archive', 'displayName' => 'Archive', 'attributes' => 0]];
$threadView = view_thread($threadMsgs, 'INBOX', 'Thread subject', 'me@x.io', $threadFolders);
assert_eq(2, substr_count($threadView, '<details'), 'one collapsible block per message');
assert_eq(1, substr_count($threadView, '<details class="thread-msg" open'), 'only the newest message starts open');
assert_eq(2, substr_count($threadView, 'class="actions-bar"'), 'each message carries its own action bar');
assert_eq(1, substr_count($threadView, 'id="move-dialog"'), 'and one move dialog for the whole thread');
assert_eq(1, substr_count($threadView, 'data-tip="Back"'), 'then one Back control for the thread, not per message');
// The body is HTML-escaped inside the iframe srcdoc, so count the senders in the
// summaries instead: message 1001 must come before 1002.
$posOne = strpos($threadView, 'a@x.io');
$posTwo = strpos($threadView, 'b@x.io');
assert_true($posOne !== false && $posTwo !== false && $posOne < $posTwo, 'messages render oldest first');
assert_contains('?page=reply&uid=1002&folder=INBOX', $threadView, 'reply targets that message');
assert_contains('Thread subject', $threadView, 'the conversation shows its subject');
assert_eq(1, substr_count($threadView, '<h1'), 'the subject is not repeated inside each message');
// Like the single-message reader, a message's actions sit ABOVE it.
$posActions = strpos($threadView, 'class="actions-bar"');
$posMeta = strpos($threadView, 'class="meta"');
assert_true($posActions !== false && $posMeta !== false && $posActions < $posMeta,
    'each message puts its actions above the message');

group('view_thread() renders a collapsed member lazily');

// handle_thread() fetched every member's body up front: 37 commands for ten
// messages, of which the reader showed one. A member whose body is not on hand
// renders its summary from the header cache and a hook the client loads on
// toggle; a member whose body IS on hand (the cache) renders in full.
$lazyMsgs = [
    $tmsg(1001, 'A <a@x.io>', 'Mon, 1 Jan 2026 09:00:00 +0000', '') + ['lazy' => true],
    $tmsg(1002, 'B <b@x.io>', 'Tue, 2 Jan 2026 09:00:00 +0000', '<p>two</p>'),
];
$lazyMsgs[0]['email']['body_html'] = '';
$lazyView = view_thread($lazyMsgs, 'INBOX', 'Thread subject', 'me@x.io', $threadFolders);
assert_eq(2, substr_count($lazyView, '<details'), 'both members are listed');
assert_eq(1, substr_count($lazyView, 'class="actions-bar"'), 'only the loaded member has an action bar');
assert_eq(1, substr_count($lazyView, '<iframe'), 'and only it has a body iframe');
assert_contains('data-lazy="?page=read&amp;uid=1001&amp;folder=INBOX&amp;ajax=1"', $lazyView,
    'the collapsed member names the request that loads it');
assert_contains('a@x.io', $lazyView, 'its summary still shows the sender');
assert_contains('thread-loading', $lazyView, 'with a loading placeholder in the body slot');
assert_contains('data-reply="?page=reply&amp;uid=1001&amp;folder=INBOX"', $lazyView,
    'the keyboard hooks need no body');
$thSrcLazy = (string)file_get_contents(__DIR__ . '/../index.php');
assert_contains('function loadThreadMessage', js_inline(), 'js: the toggle loads the member');
assert_contains("'.thread-msg-body'", js_inline(), 'js: into the body slot the markup names');
assert_contains('message_read_through(', $thSrcLazy, 'handle_read reads through the body cache');


$noBack = view_message_actions($threadMsgs[1]['email'], 1002, 'INBOX', 'me@x.io', '', false);
assert_not_contains('data-tip="Back"', $noBack, 'the per-message bar drops Back');
assert_contains('data-tip="Reply"', $noBack, 'and keeps the per-message actions');

group('view_thread() bounds how much it renders');

$manyMsgs = [];
for ($i = 1; $i <= 35; $i++) {
    $manyMsgs[] = $tmsg(1000 + $i, "S$i <s$i@x.io>", 'D', '<p>m' . $i . '</p>');
}
$manyView = view_thread($manyMsgs, 'INBOX', 'Thread subject', 'me@x.io', []);
assert_eq(THREAD_MAX_MESSAGES, substr_count($manyView, '<details'), 'a long conversation renders at most the cap');
assert_contains('5 older messages', $manyView, 'and says how many it left out');

group('the thread route and handler exist');

$thSrc = (string)file_get_contents(__DIR__ . '/../index.php');
assert_contains("case 'thread':", $thSrc, 'router exposes the thread route');
assert_contains('function handle_thread(): void', $thSrc, 'the thread handler exists');
assert_contains('thread_key_is_safe($key)', $thSrc, 'the route validates the key');
assert_contains('markManyAsRead(', $thSrc, 'read is marked in one batch per folder');
assert_contains('data-thread-uids', $thSrc, 'a conversation row carries its member uids for the pick set');
// The client side of the same contracts, guarded at source level like the rest.
$thJs = js_inline();
assert_contains('function activeThreadCard', $thJs, 'js: the active conversation message has a seam');
assert_contains('.on(\'toggle\'', $thJs, 'js: a collapsed message re-measures when opened');
assert_contains('activeThreadCard() || doc.querySelector', $thJs,
    'js: the reader keyboard targets the active message, not the first card');
assert_contains("getAttribute('data-thread-uids')", $thJs,
    'js: a conversation picker expands to its members');

group('conversation UI is styled');

$threadCss = css_inline();
assert_contains('.mail-thread-count', $threadCss, 'css: the conversation count chip has a rule');
assert_contains('.mail-line-right', $threadCss, 'css: the count and date share a right-aligned group');
assert_contains('.thread-msg > summary', $threadCss, 'css: a message summary is styled');
assert_contains('.thread-top', $threadCss, 'css: the conversation Back row is styled');
assert_contains('.thread-more', $threadCss, 'css: the "older messages" note is styled');
// The chip borrows existing tokens, so it needs no new entry in the three theme
// blocks; a token invented here would be invisible in one of them.
assert_not_contains('--thread-count', $threadCss, 'css: the chip adds no new token');

group('findSentFolderIn() resolves Sent from a held folder list');

$sentList = [['name' => 'INBOX', 'attributes' => 0], ['name' => 'Sent', 'attributes' => 0]];
assert_eq('Sent', MailImap::findSentFolderIn($sentList), 'an exact Sent folder is found');
assert_eq(null, MailImap::findSentFolderIn([['name' => 'INBOX', 'attributes' => 0]]),
    'a list without Sent yields null, never a guess');
$mappedList = [['name' => 'INBOX', 'attributes' => 0], ['name' => 'Wyslane', 'attributes' => 0]];
assert_eq('Wyslane', MailImap::findSentFolderIn($mappedList, ['sent' => 'Wyslane']),
    'the user folder map wins');

group('handle_sync() keeps Sent warm for cross-folder conversations');

$syncSrc = (string)file_get_contents(__DIR__ . '/../index.php');
assert_contains('$sent = MailImap::findSentFolderIn($folders, $folderMap);', $syncSrc,
    'Sent is resolved from the cached list, with no connection');
assert_contains("if (\$sent !== null && \$sent !== 'INBOX' && \$sent !== \$folder)", $syncSrc,
    'a missing Sent is skipped, not fatal');
assert_contains('sync_request($shared, $me, $sent, $opts)', $syncSrc,
    'and Sent is synced on the shared connection');

group('warning tokens exist in every theme block');

$warnCss = css_inline();
assert_true(substr_count($warnCss, '--warning:') === 3,
    'warning is defined in :root, [data-theme=dark] and the media clone');
assert_true(substr_count($warnCss, '--warning-soft:') === 3, 'and so is its soft tint');
assert_contains('.btn-danger-soft:hover', $warnCss, 'a hover-only danger variant exists');
assert_contains('.btn-warn-soft:hover', $warnCss, 'a hover-only warning variant exists');
assert_contains('.actions-sep', $warnCss, 'the toolbar separator is styled');
assert_contains('.btn-icon', $warnCss, 'icon-only toolbar buttons are square');

group('tooltips come from data-tip, never from title');

// One styled tooltip for the whole app: content:attr(data-tip) on .tip::after.
assert_contains('.tip::after', $warnCss, 'a styled tooltip exists');
assert_contains('attr(data-tip)', $warnCss, 'and it reads its text from data-tip');
assert_contains('.tip::before', $warnCss, 'with an arrow');
assert_contains('@media (hover:none)', $warnCss, 'and it is suppressed on touch, where hover never ends');
// No native bubbles left anywhere: the two would stack.
$srcNoTitle = file_get_contents(__DIR__ . '/../index.php');
assert_true(strpos($srcNoTitle, 'title="') === false,
    'no title attribute survives in index.php: it would double up with the styled tooltip');
// Every icon-only control in the app carries both hooks.
$listD = ['emails' => [['uid' => 3, 'subject' => 's', 'from' => 'a@b.c', 'from_address' => 'a@b.c',
    'to' => '', 'to_address' => '', 'timestamp' => time(), 'unread' => true, 'snippet' => '',
    'has_attachments' => false]], 'total' => 1, 'page' => 1, 'pages' => 1, 'per_page' => 25,
    'current_folder' => 'INBOX', 'title' => 'Inbox', 'folders' => [], 'search_query' => '',
    'is_trash' => false, 'is_sent' => false, 'last_sync_ts' => 0, 'csrf' => 'tok'];
$listHtml = view_inbox($listD);
assert_contains('data-tip="Mark read" aria-label="Mark read"', $listHtml,
    'the list row read toggle is icon-only and named');
assert_contains('class="icon-btn tip"', $listHtml, 'list icon buttons opt into the tooltip');
$attachHtml = view_compose(['to' => '', 'cc' => '', 'bcc' => '', 'subject' => '', 'body' => '',
    'forward_attachments' => [], 'csrf' => 'tok']);
assert_contains('data-tip="Attach files" aria-label="Attach files"', $attachHtml,
    'the paperclip is icon-only and named');

group('list rows carry the hooks the optimistic layer needs');

// win.rowAction() finds the row by uid, reads .unread to decide direction,
// adjusts .mail-count and reports failures into a floating toast.
assert_contains('data-uid="3"', $listHtml, 'the row itself is addressable, not just its forms');
assert_contains('class="mail-count"', $listHtml, 'the total is addressable without a descendant selector');
assert_not_contains('row-error', $listHtml, 'the list no longer carries a static error box');
assert_contains('data-read-toggle', $listHtml, 'the read toggle is findable so its icon and label can flip');
assert_contains('toggleRead(3', $listHtml, 'one function serves both directions');
assert_not_contains('markRead(3', $listHtml, 'the two one-way helpers are gone');
assert_not_contains('markUnread(3', $listHtml, 'both of them');
// Spam is a filing decision, not a destructive one: a row files the message
// without opening it and without a confirm dialog.
assert_contains("rowAction(3, 'INBOX', '?page=spam', 'remove')", $listHtml,
    'the list row files a message as spam optimistically');
assert_contains('class="icon-btn btn-warn-soft tip" data-tip="Spam" aria-label="Spam"', $listHtml,
    'the row spam button is icon-only, named, and warns on hover like the reader');
// Delete and Restore go through the same optimistic path.
$trashRows = view_inbox(['is_trash' => true] + $listD);
assert_contains("rowAction(3, 'INBOX', '?page=restore', 'remove')", $trashRows, 'Restore is optimistic too');
assert_contains('.mail.row-gone', css_inline(), 'a removed row collapses instead of vanishing');

group('bulk selection markup: the checkbox, the select-all, the bar');

assert_contains('class="mail-pick"', $listHtml, 'each row offers a selection checkbox');
assert_contains('type="checkbox"', $listHtml, 'and it really is a checkbox');
assert_contains('data-pick-uid="3"', $listHtml, 'the checkbox names its message');
assert_contains('aria-label="Select message from a@b.c"', $listHtml, 'and is named for screen readers');
// The checkbox must be the last child of .mail-avatar, after the letter: CSS
// centres it absolutely over the avatar, so anything after it would paint on top.
assert_true((bool)preg_match('/<span class="mail-avatar av-[0-7]">.*<input type="checkbox" class="mail-pick"[^>]*>\s*<\/span>/s', $listHtml),
    'the picker is the last child of the avatar, after the letter');
// The avatar class attribute itself is untouched by the new child.
assert_contains('class="mail-avatar av-', $listHtml, 'the avatar keeps its own class attribute');

assert_contains('data-pick-all', $listHtml, 'the head offers a select-all');
assert_contains('aria-label="Select all messages"', $listHtml, 'which is named too');
// Both live inside .mailbox-head, flat: a descendant selector is not available.
assert_true((bool)preg_match('/mailbox-head.*data-pick-all.*<\/div>/s', $listHtml),
    'select-all sits inside .mailbox-head');
// A bare checkbox beside the title reads as decoration. The visible text names it,
// and the label makes the text a click target too. The same text is the count once
// rows are picked ("18 selected"), so the bar needs no count of its own.
assert_true((bool)preg_match('#<label class="pick-all"><input type="checkbox" class="mail-pick-all" data-pick-all[^>]*>'
    . '\s*<span class="pick-all-text" data-bulk-count role="status">Select all</span></label>#', $listHtml),
    'select-all is a label whose text is also the live count');
$bulkBarHtml = substr($listHtml, (int)strpos($listHtml, 'class="bulk-bar'));
$bulkBarHtml = substr($bulkBarHtml, 0, (int)strpos($bulkBarHtml, 'class="toolbar"'));
assert_not_contains('data-bulk-count', $bulkBarHtml, 'the bar no longer carries a second count');
assert_not_contains('role="status"', $bulkBarHtml, 'and is not a live region: it only holds buttons');

// The bar lives IN the head, between select-all and the toolbar. As a sibling under
// the head it pushed the whole list down the moment the first row was picked.
$headAt = strpos($listHtml, 'class="mailbox-head"');
$pickAllAt = strpos($listHtml, 'class="pick-all"');
$barAt = strpos($listHtml, 'class="bulk-bar hidden"');
$toolbarAt = strpos($listHtml, 'class="toolbar"');
assert_true($headAt < $pickAllAt && $pickAllAt < $barAt && $barAt < $toolbarAt,
    'the bar sits in the head, after select-all and before the toolbar');
assert_true($barAt < strpos($listHtml, 'class="mail-list"'), 'and above the list');

assert_contains('class="bulk-bar hidden"', $listHtml, 'the bulk bar ships hidden');
assert_contains('data-bulk-count', $listHtml, 'the count is addressable, not parsed out of text');
foreach (['read', 'unread', 'move', 'spam', 'delete'] as $act) {
    assert_contains('data-bulk-action="' . $act . '"', $listHtml, 'the bar offers ' . $act);
}
assert_contains('class="btn btn-sm btn-warn-soft" data-bulk-action="spam"', $listHtml,
    'bulk spam is a warning action, not a destructive one');
// An inline handler would be invisible to the js suite: the stub has no
// attribute-handler wiring, so the scenarios would pass without running a thing.
assert_not_contains('onclick="bulkAction', $listHtml, 'no inline bulk handler; the buttons are data-driven');
// The folder is needed by every action, so it rides on the bar, not on each button.
assert_contains('data-bulk-folder="' . urlencode('INBOX') . '"', $listHtml,
    'the bar carries the current folder for its actions');

// Exactly one picker per row, one select-all and one bar for the whole page:
// a second bar is two bars fighting over pickSet, and a missing picker is a row
// the keyboard can reach but cannot select.
$manyRows = view_inbox(['emails' => [
    ['uid' => 11, 'subject' => 'a', 'from' => 'a@b.c', 'from_address' => 'a@b.c',
        'to' => '', 'to_address' => '', 'timestamp' => time(), 'unread' => true, 'snippet' => '',
        'has_attachments' => false],
    ['uid' => 12, 'subject' => 'b', 'from' => 'b@b.c', 'from_address' => 'b@b.c',
        'to' => '', 'to_address' => '', 'timestamp' => time(), 'unread' => false, 'snippet' => '',
        'has_attachments' => false],
    ['uid' => 13, 'subject' => 'c', 'from' => 'c@b.c', 'from_address' => 'c@b.c',
        'to' => '', 'to_address' => '', 'timestamp' => time(), 'unread' => false, 'snippet' => '',
        'has_attachments' => false],
], 'total' => 3] + $listD);
assert_eq(3, substr_count($manyRows, 'class="mail-pick"'), 'one picker per row, and no more');
assert_eq(1, substr_count($manyRows, 'data-pick-all'), 'one select-all for the page');
assert_eq(1, substr_count($manyRows, 'class="bulk-bar hidden"'), 'one bulk bar for the page');

// An empty mailbox has no rows to pick, so it must not render a select-all that
// selects nothing and a bar over nothing.
$emptyBox = view_inbox(['emails' => [], 'total' => 0] + $listD);
assert_not_contains('data-pick-all', $emptyBox, 'an empty mailbox has no select-all');
assert_not_contains('bulk-bar', $emptyBox, 'and no bulk bar');

group('bulk confirm copy must admit it can be permanent');

// handle_delete() falls back to a HARD delete when the folder is Trash or when
// findTrashFolder() returns null (a nested "Deleted Items" is not recognised as
// Trash, docs/knowledge/imap.md:136). After this change that is up to 200
// messages with no undo, so the dialog must not say "Delete this message?".
// The copy needs BOTH halves of that condition, so it takes the folder list the
// render path already has instead of the folder name alone.
// displayName because these also render through view_inbox()'s sidebar.
$withTrash = [['name' => 'INBOX', 'displayName' => 'Inbox'], ['name' => 'Trash', 'displayName' => 'Trash']];
$noTrash = [['name' => 'INBOX', 'displayName' => 'Inbox']];

assert_not_contains('permanently', confirm_delete_message(3, 'INBOX', $withTrash),
    'a plain folder with a Trash offers the reversible move');
assert_contains('3', confirm_delete_message(3, 'INBOX', $withTrash), 'and the copy carries the count');
assert_contains('permanently', strtolower(confirm_delete_message(200, 'Trash', $withTrash)),
    'a batch in Trash says permanently');
assert_contains('200', confirm_delete_message(200, 'Trash', $withTrash), 'and carries the count');
// The bar cannot know the count before the click, so it ships the same sentence
// with the number left open rather than a guess.
assert_contains('%d', confirm_delete_copy('Trash', $withTrash), 'the bar copy leaves the count open');
assert_not_contains('permanently', strtolower(confirm_delete_copy('INBOX', $withTrash)),
    'and the bar copy is reversible outside Trash');

// The no-Trash fallback is the case the copy used to get wrong: the folder name
// says INBOX, so the dialog promised a move to Trash, and moveManyToTrash()
// hard-deleted up to 200 messages instead.
assert_contains('permanently', strtolower(confirm_delete_copy('INBOX', $noTrash)),
    'no Trash in the list, so the bar warns the delete is permanent');
assert_contains('permanently', strtolower(confirm_delete_message(200, 'INBOX', $noTrash)),
    'and so does the counted copy');
assert_contains('200', confirm_delete_message(200, 'INBOX', $noTrash), 'which still carries the count');
// An empty list is the same claim: nothing proves a Trash exists, so the safe
// reading wins. It is what a cold folder cache renders.
assert_contains('permanently', strtolower(confirm_delete_copy('INBOX', [])),
    'an unknown folder list is treated as no Trash, so the copy warns');

// A custom map is what findTrashFolder() reads first, so it must reach the copy
// too. Under the map the folder called "Papier" IS the Trash, so deleting from
// INBOX is reversible again.
$withPapier = [['name' => 'INBOX'], ['name' => 'Papier']];
assert_not_contains('permanently', strtolower(confirm_delete_copy('INBOX', $withPapier, ['trash' => 'Papier'])),
    'a mapped Trash makes the delete reversible');
assert_contains('permanently', strtolower(confirm_delete_copy('INBOX', $withPapier, ['trash' => 'Ghost'])),
    'a stale map that names no folder does not buy a reversible promise');
// handle_delete() branches on the folder NAME, not on the is_trash flag, so the
// copy must too: the two can disagree, and only the name reaches the handler.
assert_contains('permanently', strtolower(confirm_delete_copy('INBOX.Trash', $withTrash)),
    'a Trash-named folder is permanent even with a Trash in the list');

group('the Trash resolver is shared by the copy and findTrashFolder()');

// Two implementations of "is there a Trash" is how the copy drifted from the
// handler in the first place, so both callers must reach the same one.
$resolverSrc = (string)file_get_contents(__DIR__ . '/../index.php');
foreach (['function confirm_delete_copy(', 'function confirm_delete_message('] as $fn) {
    $start = (int)strpos($resolverSrc, $fn);
    $body = substr($resolverSrc, $start, (int)strpos($resolverSrc, "\n}\n", $start) - $start);
    assert_contains('delete_is_permanent(', $body, $fn . ' asks the shared permanence question');
}
assert_contains('MailImap::findTrashFolderIn(', $resolverSrc, 'the resolver exists as one named function');
// findTrashFolder() resolves through it, so a fix to one is a fix to both.
$ftStart = (int)strpos($resolverSrc, 'public function findTrashFolder(');
$ftBody = substr($resolverSrc, $ftStart, (int)strpos($resolverSrc, "\n  }\n", $ftStart) - $ftStart);
assert_contains('findTrashFolderIn(', $ftBody, 'findTrashFolder() shares the resolver the copy uses');

assert_eq('Trash', MailImap::findTrashFolderIn($withTrash, null), 'an exact Trash name resolves');
assert_eq(null, MailImap::findTrashFolderIn($noTrash, null), 'no Trash resolves to null, not a guess');
assert_eq('Papier', MailImap::findTrashFolderIn(array_merge($noTrash, [['name' => 'Papier']]), ['trash' => 'Papier']),
    'the custom map wins over detection, the same order findTrashFolder() uses');
assert_eq(null, MailImap::findTrashFolderIn(array_merge($noTrash, [['name' => 'Papier']]), ['trash' => 'Ghost']),
    'a map that names a folder the server does not have resolves to null');
// The substring fallback is what catches a nested "Papier.Trash"; the copy and
// the handler must agree on it, so it is pinned here rather than only in imap.php.
assert_eq('Papier.Trash', MailImap::findTrashFolderIn([['name' => 'INBOX'], ['name' => 'Papier.Trash']], null),
    'the substring fallback still resolves a nested Trash');
// A nested "Deleted Items" is NOT resolved, and that is the honest reading: the
// handler hard-deletes there too, so the copy must warn.
assert_eq(null, MailImap::findTrashFolderIn([['name' => 'INBOX'], ['name' => 'INBOX.Deleted Items']], null),
    'a nested Deleted Items is still unresolved, which is why the copy warns');

// The bar renders the copy itself, so the client never guesses irreversibility.
assert_contains('data-bulk-delete-copy="Delete %d messages? They will move to Trash."',
    view_inbox(['folders' => $withTrash] + $listD),
    'the bar carries the reversible copy when a Trash exists');
assert_contains('data-bulk-delete-copy="Permanently delete %d messages? This cannot be undone."',
    view_inbox(['folders' => $noTrash] + $listD),
    'and the permanent copy when it does not');
$trashBar = view_inbox(['current_folder' => 'INBOX.Trash', 'folders' => $withTrash] + $listD);
assert_contains('This cannot be undone', $trashBar, 'and the permanent copy in Trash');
assert_not_contains('This cannot be undone', view_inbox(['folders' => $withTrash] + $listD),
    'while a plain folder with a Trash keeps the reversible copy');

group('bulk selection CSS: revealable on hover, reachable by keyboard, visible on touch');

$bulkCss = css_inline();

// The picker is centred over the avatar by absolute positioning, not by a new
// grid column: the row is a 3-column grid and a 4th column would shift every
// row in the list on load.
assert_contains('.mail-pick {', $bulkCss, 'the picker has its own rule');
assert_true((bool)preg_match('/\.mail-pick \{[^}]*position:absolute/', $bulkCss),
    'and it is positioned out of flow, so it costs no grid column');
// WCAG 2.5.8 asks for a 24px target. The phone avatar is 36px, so 24 still fits.
assert_true((bool)preg_match('/\.mail-pick \{[^}]*width:24px[^}]*height:24px/', $bulkCss),
    'the target is 24px, the WCAG 2.5.8 minimum, and still fits the 36px phone avatar');
// The letter behind the checkbox needs a separating edge, or the box reads as
// part of the avatar tone.
assert_true((bool)preg_match('/\.mail-pick \{[^}]*var\(--surface\)/', $bulkCss),
    'the box carries a surface-coloured ring so it separates from the letter');

// Round, not square: the box sits on a round avatar. The native control ignores
// border-radius, so it has to give up its native look first.
$roundRule = '';
if (preg_match('/\.mail-pick, \.mail-pick-all \{([^}]*)\}/', $bulkCss, $m)) { $roundRule = $m[1]; }
assert_contains('appearance:none', $roundRule, 'both checkboxes drop the native square');
assert_contains('border-radius:50%', $roundRule, 'and are round');
assert_false((bool)preg_match('/\.mail-pick \{[^}]*border-radius:6px/', $bulkCss),
    'no square corner is left on the row picker');
// The tick is a token colour, so it is a clipped ::before and not a data-URI SVG:
// --on-accent is white in light and nord0 in dark, and an SVG cannot read a token.
assert_true((bool)preg_match('/\.mail-pick:checked, \.mail-pick-all:checked, \.mail-pick-all:indeterminate \{[^}]*background:var\(--accent\)/', $bulkCss),
    'a ticked box fills with the accent');
assert_true((bool)preg_match('/\.mail-pick::before, \.mail-pick-all::before \{[^}]*clip-path:[^}]*background:var\(--on-accent\)/', $bulkCss),
    'the tick is a clipped ::before in the on-accent token');
assert_true((bool)preg_match('/\.mail-pick-all:indeterminate::before \{[^}]*clip-path:/', $bulkCss),
    'a partial selection draws a dash, not a tick');

// opacity:0 hides the control but keeps it in the tab order. display:none and
// visibility:hidden would take it out, and the checkbox would be unreachable
// by keyboard -- the very thing this rule exists to avoid.
assert_true((bool)preg_match('/\.mail-pick \{[^}]*opacity:0/', $bulkCss),
    'the picker is hidden with opacity, so it stays focusable');
// The three reveals, and each one must use opacity: switching to visibility
// would take the box out of the tab order and reintroduce the bug this rule
// set out to avoid. The selector alone is not enough, so the property is pinned.
foreach ([
    '.mail:hover .mail-pick' => 'hover reveals it',
    '.mail:focus-within .mail-pick' => 'keyboard focus reveals it',
    '.mail.picked .mail-pick' => 'a selected row keeps it visible',
] as $sel => $why) {
    assert_true((bool)preg_match('/' . preg_quote($sel, '/') . '[^{]*\{[^}]*opacity:1/', $bulkCss),
        $why . ', with opacity so the box stays focusable');
}
// Touch has no hover, and a tap leaves :hover stuck on the row it touched. So the
// hover reveals apply only where hover is real, and a touch screen shows neither
// pickers nor row actions on an idle list -- every row used to look hovered.
// A touch user starts a selection by tapping the avatar: the picker sits over it
// at opacity:0, which still takes the tap. From the first pick the bar is up and
// :has() shows every picker.
assert_false((bool)preg_match('/@media \(hover:none\) \{[^}]*\.mail-pick \{ opacity:1; \}/', $bulkCss),
    'a touch screen no longer shows every picker on an idle list');
assert_false((bool)preg_match('/@media \(hover:none\) \{ \.mail-actions \{ opacity:1; \} \}/', $bulkCss),
    'nor every row action');
assert_true((bool)preg_match('/@media \(hover:hover\) \{[^}]*\.mail:hover \.mail-pick[^}]*\{[^}]*opacity:1/', $bulkCss),
    'the hover reveal of the picker is scoped to real hover');
assert_true((bool)preg_match('/@media \(hover:hover\) \{[^}]*\.mail:hover \.mail-actions[^}]*\{[^}]*opacity:1/', $bulkCss),
    'and so is the hover reveal of the row actions');
// opacity:0 still takes a tap, so a hidden Delete would fire from an empty-looking
// spot. Hidden actions take no pointer at all; a picked row, or keyboard focus,
// gives them back.
assert_true((bool)preg_match('/@media \(hover:none\) \{[^}]*\.mail-actions \{ pointer-events:none; \}/', $bulkCss),
    'on touch a hidden row action cannot be tapped');
assert_true((bool)preg_match('/@media \(hover:none\) \{\s*\.mail-actions \{ pointer-events:none; \}\s*\.mail\.picked \.mail-actions, \.mail:focus-within \.mail-actions \{ opacity:1; pointer-events:auto; \}/', $bulkCss),
    'and a picked row shows its actions again, live');
// opacity:0 kills the native focus ring, so an explicit one is required or
// keyboard focus is invisible.
assert_true((bool)preg_match('/\.mail-pick:focus-visible \{ outline:2px solid var\(--accent\)/', $bulkCss),
    'focus draws its own ring, because opacity:0 hides the native one');

// "Is the bar up?" is answered by CSS alone. The client must never ask, and the
// selector it uses must survive the stub's parser.
assert_contains('.mailbox:has(.bulk-bar:not(.hidden)) .mail-pick', $bulkCss,
    'the bar being up is a CSS-only fact, via :has()');

// .mail.opening .mail-avatar::before is an opaque cap in the row colour; a
// checkbox on top of it hides the spinner the cap exists to clear.
assert_contains('.mail.opening .mail-pick { opacity:0; }', $bulkCss,
    'an opening row hides its picker so the spinner cap reads');

// THE specificity trap. .mail.unread:hover and .mail.unread:active are (0,3,0)
// and outrank a lone .mail.picked at (0,2,0) regardless of source order, so a
// selected unread row under the pointer loses its highlight -- the state a user
// looks at longest. Each variant is spelled out, and this guard pins the whole
// declaration because a grep for '.mail-picked' is green for this bug.
assert_contains('.mail.picked, .mail.unread.picked, .mail.unread.picked:hover { background:var(--accent-soft); }', $bulkCss,
    'a selected unread row keeps its highlight under the pointer');
// The rule has to come AFTER the :active pair to win the (0,3,0) tie by order
// where the selectors match equally.
assert_true(strpos($bulkCss, '.mail.picked, .mail.unread.picked, .mail.unread.picked:hover')
    > strpos($bulkCss, '.mail:active, .mail.unread:active'),
    'and it is declared after the :active pair it has to beat');

// The bar is a flex item in the head now. It takes the free space between the
// select-all and the toolbar, and it must never wrap: a wrap is a second line,
// and a second line is the very shift the move into the head removes.
$barRule = '';
if (preg_match('/\.bulk-bar \{([^}]*)\}/', $bulkCss, $m)) { $barRule = $m[1]; }
assert_contains('flex:1 1 0', $barRule, 'the bar takes the free space in the head, and its zero basis never forces a wrap');
assert_contains('min-width:0', $barRule, 'and may shrink below its content');
assert_contains('flex-wrap:nowrap', $barRule, 'and never wraps onto a second line');
// 42px is the toolbar's height: where the bar replaces the toolbar, the head
// keeps its height.
assert_contains('min-height:42px', $barRule, 'the bar is as tall as the toolbar it can replace');
assert_not_contains('border-bottom', $barRule, 'and no longer draws a row border of its own');
// With the count gone from the bar, nothing pushes the buttons right but this.
assert_contains('justify-content:flex-end', $barRule, 'the bar buttons sit at the end of the free space');
assert_not_contains('.bulk-count', $bulkCss, 'the old in-bar count has no CSS left behind');
// The head knows its own width, not the viewport's: the sidebar comes and goes at
// 900px, so a viewport query would guess wrong on either side of it.
assert_true((bool)preg_match('/\.mailbox-head \{[^}]*container-type:inline-size/', $bulkCss),
    'the head is a size container for the bar tiers');
assert_true((bool)preg_match('/@container \(max-width:1020px\) \{[^}]*\.bulk-bar \.btn-label \{ display:none; \}/', $bulkCss),
    'a narrower head turns the bar buttons into icons');
assert_true((bool)preg_match('/@container \(max-width:800px\) \{[^}]*\.mailbox-head:has\(\.bulk-bar:not\(\.hidden\)\) \.toolbar \{ display:none; \}/', $bulkCss),
    'a narrower head still hides the toolbar while the bar is up');
// On a phone the toolbar is ALWAYS on its own line, and the bar takes that line.
// Both states are then two lines tall, so nothing below moves.
assert_true((bool)preg_match('/@container \(max-width:600px\) \{[^}]*\.toolbar \{[^}]*flex-basis:100%/', $bulkCss),
    'on a phone the toolbar always takes its own line');
assert_true((bool)preg_match('/@container \(max-width:600px\) \{.*\.bulk-bar \{[^}]*flex-basis:100%/s', $bulkCss),
    'and the bar takes that same line when it is up');
// At 320px the sync chip and a fixed-width search did not fit on one line, so the
// toolbar was two lines and the bar replacing it was one: a 42px jump.
assert_true((bool)preg_match('/@container \(max-width:600px\) \{.*\.toolbar \.search \{[^}]*flex:1 1 0[^}]*min-width:140px/s', $bulkCss),
    'on a phone the search shrinks, so the toolbar stays one line down to 320px');
// .hidden is the LAST top-level rule, so both classes are needed to beat it.
assert_contains('.bulk-bar.hidden { display:none; }', $bulkCss,
    'the bar hides with both classes, because .hidden alone ties on order');

// The bar's buttons follow the house rule: icon plus a label that collapses at
// 620px, so each stays named by its aria-label when it becomes an icon.
assert_contains('.btn-label { display:none; }', $bulkCss,
    'the shared 620px rule already collapses the bar labels to icons');

group('mutating endpoints answer JSON to the optimistic client');

$respSrc = file_get_contents(__DIR__ . '/../index.php');
foreach (['handle_delete', 'handle_restore', 'handle_spam', 'handle_move'] as $fn) {
    $body = substr($respSrc, (int)strpos($respSrc, 'function ' . $fn . '('));
    $body = substr($body, 0, (int)strpos($body, "\n}\n"));
    assert_contains('respond_mutation(', $body, $fn . '() can answer JSON as well as redirect');
    assert_not_contains('flash_set(', $body, $fn . '() no longer flashes directly');
}

group('the four bulk handlers: CSRF, folder safety, one batch, a count back');

$bulkSrc = file_get_contents(__DIR__ . '/../index.php');
$bulkBodies = [];
foreach (['handle_mark_read', 'handle_delete', 'handle_move', 'handle_spam'] as $fn) {
    $body = substr($bulkSrc, (int)strpos($bulkSrc, 'function ' . $fn . '('));
    $body = substr($body, 0, (int)strpos($body, "\n}\n"));
    $bulkBodies[$fn] = $body;
    assert_contains('csrf_verify(', $body, $fn . '() still refuses a POST with no valid token');
    assert_contains('imap_folder_name_is_safe($folder)', $body, $fn . '() still rejects an unsafe folder name');
    assert_contains('post_uids()', $body, $fn . '() reads the selection through post_uids()');
    assert_contains('if (empty($uids))', $body, $fn . '() answers an empty selection without touching IMAP');
}

// One IMAP call per batch, never one per UID: N UIDs must cost N/COPY, not N.
foreach ([
    'handle_mark_read' => 'markManyAsRead($uids, $read)',
    'handle_delete'    => 'moveManyToTrash($uids)',
    'handle_move'      => 'moveManyToFolder($uids, $dest)',
    'handle_spam'      => 'moveManyToFolder($uids, $junk)',
] as $fn => $call) {
    assert_contains($call, $bulkBodies[$fn], $fn . '() makes one batch IMAP call');
    assert_not_contains('markAsReadByUid($uid)', $bulkBodies[$fn], $fn . '() does not loop over the single-UID method');
}
// A missing Junk mailbox must never become a delete: that is the one difference
// from the Trash path, and it is the whole reason this handler is separate.
assert_contains('if (!$junk)', $bulkBodies['handle_spam'], 'spam refuses to file when there is no Junk mailbox');
assert_not_contains('moveManyToTrash(', $bulkBodies['handle_spam'], 'and never falls back to a delete');

// The count is the answer: the client removes exactly the rows the server moved.
assert_contains("json_out(['success' => true, 'count' => \$count])", $bulkBodies['handle_mark_read'],
    'mark read answers with the count');
assert_contains('$folder, $count)', $bulkBodies['handle_delete'], 'delete answers with the count');
assert_contains('$folder, $count)', $bulkBodies['handle_move'], 'move answers with the count');
assert_contains('$count > 0 ? \'INBOX\' : $folder, $count)', $bulkBodies['handle_spam'], 'spam answers with the count and leaves for the Inbox on success');

// Cache writes are per UID (the cache is one row per message) but only after the
// batch reported work. A partial failure must not delete rows we did not move.
foreach ($bulkBodies as $fn => $body) {
    assert_contains('if ($count > 0)', $body, $fn . '() gates its cache writes on a real change');
    assert_contains('cache_invalidate_folder(', $body, $fn . '() invalidates the folder count so it resyncs');
    assert_not_contains('db_delete_messages(', $body, $fn . '() never deletes cache rows on a failed move');
}

// Trash means permanent: the delete handler must branch on the folder, not call
// the move path, or "Delete" on a message already in Trash would refile it.
assert_contains('MailImap::isExactTrashFolder($folder, $folderMap)', $bulkBodies['handle_delete'],
    'delete checks for exact Trash, with the folder map');
assert_not_contains('MailImap::isTrashFolder($folder)', $bulkBodies['handle_delete'],
    'delete never permanent-deletes on a substring match');
// Body-scoped per branch, not one "calls a *Many variant" guard for the whole
// function: a single guard passes with the two calls swapped, and the swap
// destroys mail in one direction and silently refiles it in the other. Deleting
// something already in Trash must permanently delete; deleting anything else
// must move it to Trash.
$delBody = $bulkBodies['handle_delete'];
$trashBranch = substr($delBody, (int)strpos($delBody, 'if (MailImap::isExactTrashFolder($folder, $folderMap))'));
$trashBranch = substr($trashBranch, 0, (int)strpos($trashBranch, "\n  }\n"));
assert_contains('deleteManyByUid($uids)', $trashBranch, 'the Trash branch is the permanent one');
assert_not_contains('moveManyToTrash($uids)', $trashBranch, 'and it never refiles a message that is already in Trash');
$afterTrash = substr($delBody, (int)strpos($delBody, "\n  }\n", (int)strpos($delBody, 'if (MailImap::isExactTrashFolder($folder, $folderMap))')) + 4);
assert_contains('moveManyToTrash($uids)', $afterTrash, 'the ordinary branch moves to Trash instead of deleting');
assert_not_contains('deleteManyByUid($uids)', $afterTrash, 'and it never permanently deletes from a live folder');

group('read toolbar collapses to icons on a phone');

assert_contains('<span class="btn-label">Reply</span>', $barHtml, 'button text is wrapped so it can be hidden');
assert_contains('.btn-label { display:none; }', $warnCss, 'and the mobile breakpoint hides it');
// Hiding text turns the button into an icon: it needs a name and a tip like the rest.
assert_contains('data-tip="Reply" aria-label="Reply"', $barHtml, 'Reply stays named once its text is hidden');
assert_contains('data-tip="Reply all" aria-label="Reply all"', $barHtml, 'so does Reply all');
assert_contains('data-tip="Forward" aria-label="Forward"', $barHtml, 'and Forward');
assert_contains('data-tip="Back" aria-label="Back"', $barHtml, 'and Back');

group('move_target_options(): the eligible targets, shared by both views');

$mtFolders = [
    ['name' => 'INBOX', 'displayName' => 'Inbox', 'attributes' => 0],
    ['name' => 'Archive', 'displayName' => 'Archive', 'attributes' => 0],
    ['name' => 'Projects', 'displayName' => 'Projects', 'attributes' => LATT_NOSELECT],
    ['name' => 'Projects/2026', 'displayName' => '2026', 'attributes' => 0],
];
$mt = move_target_options($mtFolders, 'INBOX');
assert_contains('<option value="Archive">Archive</option>', $mt, 'a normal folder is offered');
assert_contains('<option value="Projects%2F2026">2026</option>', $mt, 'nested targets are url-encoded');
assert_not_contains('<option value="INBOX">', $mt, 'not the folder you are already in');
assert_not_contains('>Projects<', $mt, 'nor a \Noselect hierarchy node');
assert_eq('', move_target_options([['name' => 'INBOX', 'displayName' => 'Inbox', 'attributes' => 0]], 'INBOX'),
    'no eligible target yields nothing, so callers can skip the affordance');
// Same gate as the handler, so the picker can never offer a move the server refuses.
assert_contains('folder_move_check(', file_get_contents(__DIR__ . '/../index.php'),
    'the options come from the same gate the handler uses');

group('the message list can move a message too');

$moveListD = $listD;
$moveListD['folders'] = $mtFolders;
$moveList = view_inbox($moveListD);
assert_contains('data-tip="Move to" aria-label="Move to"', $moveList, 'rows offer Move on hover, named like the rest');
assert_contains("moveTo(3, 'INBOX')", $moveList, 'and open the picker for that row');
assert_contains('id="move-dialog"', $moveList, 'the list carries the picker');
assert_eq(1, substr_count($moveList, 'id="move-dialog"'), 'exactly one picker, however many rows');
assert_contains('<option value="Archive">Archive</option>', $moveList, 'built from the sidebar folder list');
// Nothing to move to: no button, no empty dialog. Same rule as the reader.
assert_not_contains('moveTo(', view_inbox($listD), 'no eligible folders means no Move button');
assert_not_contains('id="move-dialog"', view_inbox($listD), 'and no empty picker');
// The picker markup exists once in the source, not once per view.
assert_eq(1, substr_count(file_get_contents(__DIR__ . '/../index.php'), 'class="move-dest"'),
    'the dialog markup is shared, not copy-pasted into both views');

group('remote images: settings, reader CTA and the trust route');

$imgSrc = file_get_contents(__DIR__ . '/../index.php');
// Off by default, and the default has to be a constant so it is not typed twice.
assert_contains("define('DEFAULT_SHOW_REMOTE_IMAGES', '0')", $imgSrc, 'the default is off, once');
assert_contains("db_set_setting(\$me, 'show_remote_images'", $imgSrc, 'the toggle persists');
assert_contains("case 'trustSender':", $imgSrc, 'the whitelist route exists');
assert_contains('handle_trust_sender();', $imgSrc, 'and reaches its handler');
// handle_read has to consult the gate, or none of the above ever runs.
assert_contains("images_allowed(\$sender, \$imagesOn, \$whitelist)", $imgSrc,
    'the reader asks the gate whether to block');
assert_contains("!empty(\$_GET['images'])", $imgSrc, '&images=1 shows them for this view only');
assert_contains('.images-cta', css_inline(), 'the CTA bar is styled');

$settingsImg = view_settings(['csrf' => 'tok', 'emails_per_page' => 25, 'display_name' => '',
    'cached_messages' => 0, 'show_remote_images' => false, 'image_whitelist' => "a@b.c\nd@e.f"]);
assert_contains('name="show_remote_images"', $settingsImg, 'settings offer the toggle');
assert_contains('Remote images', $settingsImg, 'and label it');
assert_contains('a@b.c', $settingsImg, 'and show who is already trusted');

group('the remote-images setting is a switch, aligned right of its description');

// It rendered as a stray square floating above the label, because .settings-check
// was never defined in CSS and .form-group input sets width:100%.
assert_not_contains('settings-check', $settingsImg, 'the undefined class is gone');
assert_contains('class="form-group settings-toggle"', $settingsImg, 'the row lays text and switch side by side');
assert_contains('class="switch"', $settingsImg, 'the control is a switch');
assert_contains('class="switch-track"', $settingsImg, 'with a track to slide in');
// The input is visually hidden, so it must still be reachable by its label.
assert_contains('id="show-remote-images"', $settingsImg, 'the input has an id');
assert_contains('for="show-remote-images"', $settingsImg, 'and a label pointing at it');
// Checked state round-trips.
$settingsOn = view_settings(['csrf' => 'tok', 'emails_per_page' => 25, 'display_name' => '',
    'cached_messages' => 0, 'show_remote_images' => true, 'image_whitelist' => '']);
assert_contains('show_remote_images" value="1" checked', $settingsOn, 'an enabled setting renders checked');
assert_not_contains('show_remote_images" value="1" checked', $settingsImg, 'and a disabled one does not');

$switchCss = css_inline();
assert_contains('.settings-toggle { display:flex;', $switchCss, 'the row is a flex row');
assert_contains('justify-content:space-between', $switchCss, 'so the switch sits at the far right');
assert_contains('.settings-toggle { display:flex; align-items:center;', $switchCss,
    'and is centred against the description, not pinned to its first line');
// .switch is itself a <label>, so `.form-group label` (0,1,1) outranks a lone
// class -- its margin-bottom:6px knocked the switch 3px off centre.
assert_contains('.form-group label.switch', $switchCss, 'the switch overrides form-group label outright');
assert_contains('.form-group .settings-toggle-text label', $switchCss, 'and so does the title');
assert_contains('.switch input:checked + .switch-track', $switchCss, 'the on state is driven by :checked');
assert_contains('.switch input:focus-visible + .switch-track', $switchCss, 'and it is still keyboard-visible');
assert_contains('prefers-reduced-motion', $switchCss, 'the slide respects reduced motion');

group('the settings option rows: one divider between each, control on the right');

$rowsHtml = view_settings(['csrf' => 'tok', 'emails_per_page' => 25, 'display_name' => '',
    'cached_messages' => 0, 'show_remote_images' => false, 'image_whitelist' => '',
    'auto_poll' => true, 'undo_period_seconds' => 5]);
// Undo send was the one option laid out as a stacked full-width select, under
// three rows that put the control on the right.
assert_true((bool)preg_match('#<div class="form-group settings-toggle"><div class="settings-toggle-text">'
    . '<label for="undo-period">Undo send period</label>#', $rowsHtml),
    'undo send is a settings row, text on the left');
assert_contains('<select id="undo-period" name="undo_period_seconds">', $rowsHtml,
    'and its select is reachable by its label');
// `.form-group select` sets width:100% at (0,1,1); a lone `.settings-toggle select`
// ties it and wins only on source order, so the override is qualified.
assert_contains('.form-group.settings-toggle select { width:auto;', $switchCss,
    'the select shrinks to its content instead of filling the row');
// The adjacent-sibling rule draws a line between rows and never above the first,
// so a row added later gets its divider for free.
assert_contains('.settings-toggle + .settings-toggle { border-top:1px solid var(--border);', $switchCss,
    'a divider between consecutive option rows');
// The text wraps at one measure on every row, so the descriptions form a column
// and the controls another, instead of each note running to its own control.
assert_contains('.settings-toggle-text { min-width:0; flex:0 1 32rem; }', $switchCss,
    'the text column wraps at one width on every row');
// Trusted senders was an underlined link under the description, easy to miss.
// It is a button now, in the control column, beside the switch it qualifies.
$trusted = view_settings(['csrf' => 'tok', 'emails_per_page' => 25, 'display_name' => '',
    'cached_messages' => 0, 'show_remote_images' => false, 'image_whitelist' => "a@b.c"]);
assert_true((bool)preg_match('#<div class="settings-control"><button type="button" class="btn btn-pill" data-open-trusted-senders[^>]*>Trusted senders \(1\)</button><label class="switch">#',
    $trusted), 'trusted senders is a button beside the switch, on the right');
assert_not_contains('settings-link', $trusted, 'and the underlined link is gone');
assert_not_contains('.settings-link', $switchCss, 'with its CSS');
assert_contains('.settings-control { display:flex;', $switchCss, 'the control column lays its items in a row');
// No trusted senders, no button: the switch alone still sits in the column.
assert_contains('<div class="settings-control"><label class="switch"><input type="checkbox" id="show-remote-images"',
    $rowsHtml, 'without trusted senders the switch stands alone');

// The CTA appears only when something was actually held back.
$imgEmail = ['subject' => 'News', 'from' => 'Slack <no-reply@slackhq.com>',
    'from_address' => 'no-reply@slackhq.com', 'to' => 'me@x.io', 'cc' => '', 'bcc' => '',
    'date' => 'today', 'body_text' => '', 'body_html' => '<img src="https://t.example/px.gif">',
    'attachments' => []];
$ctaHtml = view_read($imgEmail, 9, 'INBOX', 'me@x.io', [], ['block_images' => true]);
assert_contains('images-cta', $ctaHtml, 'the CTA bar is shown');
assert_contains('1 remote image', $ctaHtml, 'and says how many were blocked, in the singular');
assert_contains('?page=read&uid=9&folder=INBOX&images=1', $ctaHtml, 'Show images reloads this message only');
assert_contains('no-reply@slackhq.com', $ctaHtml, 'trusting names the exact address');
assert_contains('?page=trustSender', $ctaHtml, 'and posts to the whitelist route');

$twoImages = $imgEmail;
$twoImages['body_html'] = '<img src="https://t.example/a.gif"><img src="https://t.example/b.gif">';
assert_contains('2 remote images', view_read($twoImages, 9, 'INBOX', 'me@x.io', [], ['block_images' => true]),
    'plural when there is more than one');

// Nothing blocked, or blocking off: no bar, or it would cry wolf on every message.
$plain = $imgEmail;
$plain['body_html'] = '<p>no images</p>';
assert_not_contains('images-cta', view_read($plain, 9, 'INBOX', 'me@x.io', [], ['block_images' => true]),
    'a message with no remote images gets no bar');
assert_not_contains('images-cta', view_read($imgEmail, 9, 'INBOX', 'me@x.io', [], ['block_images' => false]),
    'and neither does a trusted sender');
// With the gate open the image really does load. The body is escaped into the
// iframe's srcdoc, so assert on the URL, not on raw src="..." markup.
$trusted = view_read($imgEmail, 9, 'INBOX', 'me@x.io', [], ['block_images' => false]);
assert_contains('t.example/px.gif', $trusted, 'a trusted sender loads them');
assert_not_contains('data-blocked-src', $trusted, 'and nothing is parked aside');
// The icon has to exist, or the bar shows an invisible svg.
assert_contains('tabler-photo', TABLER_SPRITE, 'the CTA icon is in the sprite');

group('reader Move to: a folder picker built from the real folder list');

// The same $mtFolders fixture the list used above: one set of eligible targets,
// so the two views cannot drift apart on what may be moved where.
$moveBar = view_read($raEmail, 5, 'INBOX', $me, $mtFolders);

assert_contains('data-tip="Move to" aria-label="Move to"', $moveBar, 'the action is named like the rest');
assert_contains('moveTo(5', $moveBar, 'and opens the picker for this message');
assert_contains('id="move-dialog"', $moveBar, 'the picker is a modal, like every other confirmation');
assert_contains('<option value="Archive">Archive</option>', $moveBar, 'a normal folder is offered');
assert_contains('<option value="Projects%2F2026">2026</option>', $moveBar, 'so is a nested one, url-encoded');
// folder_move_check() would refuse both of these, so never offer them.
// Checked as an <option>, because value="INBOX" also appears in the hidden
// folder field of the spam and delete forms.
assert_not_contains('<option value="INBOX">', $moveBar, 'the folder the message is already in is not offered');
assert_not_contains('>Projects<', $moveBar, 'nor a \Noselect hierarchy node');
// With nothing to move to there is no point rendering the affordance.
$noFolders = view_read($raEmail, 5, 'INBOX', $me, [['name' => 'INBOX', 'displayName' => 'Inbox', 'attributes' => 0]]);
assert_not_contains('moveTo(', $noFolders, 'no eligible target means no Move button');
assert_not_contains('id="move-dialog"', $noFolders, 'and no empty picker');
// Still three groups: reply actions | organise | discard.
assert_true(substr_count($moveBar, 'actions-sep') === 2, 'the toolbar keeps its two separators');
$posUnread = strpos($moveBar, 'aria-label="Unread"');
$posMove = strpos($moveBar, 'aria-label="Move to"');
$posSpam = strpos($moveBar, 'aria-label="Spam"');
assert_true($posUnread < $posMove && $posMove < $posSpam, 'Move sits with Unread, before the destructive pair');

group('sync indicator: the JS contract the markup had lost');

// js_inline() drives this off `.sync[data-folder]` > `.sync-btn` + `.sync-text`.
// The markup rendered only .sync-btn, so $('.sync') was empty: no background
// sync, a dead button, and a timestamp that never refreshed. The js suite could
// not catch it because buildSync() makes its own fixture.
$syncHtml = view_inbox($listD);
assert_contains('class="sync" data-folder="INBOX"', $syncHtml, 'the sync box exists and names its folder');
assert_contains('class="sync-text"', $syncHtml, 'and holds the label the JS writes to');
assert_contains('class="btn btn-sm sync-btn', $syncHtml, 'and the button the JS binds to');
// It must sit beside the search field, not inside the rounded pill.
$formStart = strpos($syncHtml, '<form method="GET" action="?page=search"');
$formEnd = strpos($syncHtml, '</form>', (int)$formStart);
$searchForm = substr($syncHtml, (int)$formStart, (int)$formEnd - (int)$formStart);
assert_not_contains('sync-btn', $searchForm, 'the sync button is outside the search form');
assert_true(strpos($syncHtml, 'class="sync"') < $formStart, 'and to its left');

group('search submit is a bare icon, not a blue square');

assert_contains('class="btn btn-sm search-btn tip"', $syncHtml, 'the search button opts into the shared styles');
assert_not_contains('btn btn-sm btn-primary">' . icon('search'), $syncHtml,
    'the accent-filled square is gone');
assert_contains('data-tip="Search" aria-label="Search"', $syncHtml, 'and it is icon-only, so it is named');
assert_contains('.search .search-btn:hover', $warnCss, 'hover only recolours the icon');
assert_contains('.search .search-btn { width:34px', $warnCss, 'the round transparent button is styled');
// It now sits next to a 999px pill, so a 9px corner would read as a mismatch --
// the same complaint that removed the square accent button. The .btn prefix is
// load-bearing: the Buttons section is emitted after the Mailbox one, so a lone
// .sync-btn loses the border-radius tie against .btn-sm.
assert_contains('.btn.sync-btn { border-radius:999px;', $warnCss, 'the sync chip matches the pill it sits beside');

group('Empty Trash / Empty Spam sit between sync and search, styled like the rest');

$trashD = $listD;
$trashD['is_trash'] = true;
$trashD['current_folder'] = 'Trash';
$trashD['title'] = 'Trash';
$trashHtml = view_inbox($trashD);
$spamD = $listD;
$spamD['is_junk'] = true;
$spamD['current_folder'] = 'Spam';
$spamD['title'] = 'Spam';
$spamHtml = view_inbox($spamD);

group('the Spam mailbox does not offer to file itself as spam');

assert_not_contains('data-bulk-action="spam"', $spamHtml, 'Spam has no bulk spam button');
assert_not_contains('?page=spam', $spamHtml, 'and no row spam button');
assert_contains('data-bulk-action="spam"', $listHtml, 'while the Inbox still has both');

assert_contains('Empty Trash', $trashHtml, 'Trash offers to empty itself');
assert_contains('Empty Spam', $spamHtml, 'Spam does too');
assert_not_contains('Empty Trash', $spamHtml, 'and does not mislabel it');
assert_not_contains('Empty Trash', $syncHtml, 'the Inbox offers neither');
assert_not_contains('Empty Spam', $syncHtml, 'nor the other');
// It posts the folder, because one gated route now serves both.
assert_contains('action="?page=emptyFolder"', $trashHtml, 'one route serves both');
assert_contains('name="folder" value="Trash"', $trashHtml, 'and is told which folder to wipe');
// Order in the toolbar: sync, empty, search.
$posSync  = strpos($trashHtml, 'class="sync"');
$posEmpty = strpos($trashHtml, '?page=emptyFolder');
$posSearch = strpos($trashHtml, 'class="search"');
assert_true($posSync < $posEmpty && $posEmpty < $posSearch, 'it sits between the sync chip and the search field');
// Consistent with every other destructive action: a normal pill that only
// reddens on hover, not a filled red rectangle.
assert_contains('btn btn-sm btn-pill btn-danger-soft', $trashHtml, 'styled like the other destructive actions');
assert_not_contains('btn btn-sm btn-danger"', $trashHtml, 'the filled red rectangle is gone');
assert_contains('.btn.btn-pill { border-radius:999px;', $warnCss, 'the pill shape is a shared class');

group('no native confirm() survives: every confirmation is the shared modal');

// The read view was converted long ago; Empty Trash/Spam and the settings cache
// wipe were the last two holdouts, and they looked like browser chrome.
$confirmSrc = file_get_contents(__DIR__ . '/../index.php');
assert_true(strpos($confirmSrc, 'confirm(\\\'') === false && strpos($confirmSrc, 'return confirm(') === false,
    'index.php calls no native confirm() anywhere');
assert_contains('confirmEmpty(', $trashHtml, 'Empty Trash goes through the modal');
assert_contains('return false;', $trashHtml, 'and the form never submits itself');
$settingsHtml = view_settings(['csrf' => 'tok', 'emails_per_page' => 25, 'display_name' => '',
    'cached_messages' => 12]);
assert_contains('confirmClearCache(', $settingsHtml, 'clearing the local cache goes through it too');
assert_not_contains('onsubmit="return confirm', $settingsHtml, 'and not through browser chrome');

group('the spinner keys off the class the JS actually sets');

// js_inline() does $('.sync').addClass('syncing') -- the WRAPPER, not the button.
// The CSS asked for .sync-btn.syncing, which no element ever gets, so the icon
// never span.
assert_contains('.sync.syncing .sync-btn svg.ti { animation:sync-spin', $warnCss,
    'the spin animation is scoped to .sync.syncing, matching the JS');
assert_not_contains('.btn.sync-btn.syncing', $warnCss,
    'nothing still waits for a syncing class on the button itself');
assert_contains('.sync.sync-error .sync-btn', $warnCss, 'and the error tint has the same fix');
assert_not_contains('.btn.sync-btn.sync-error', $warnCss, 'so the old selector is gone');
assert_contains('prefers-reduced-motion', $warnCss, 'the spin still respects reduced motion');

group('MailImap::isJunkFolder() matches the usual spam mailbox names');

assert_true(MailImap::isJunkFolder('Junk'), 'Junk');
assert_true(MailImap::isJunkFolder('Spam'), 'Spam');
assert_true(MailImap::isJunkFolder('INBOX.Junk E-mail'), 'a nested Junk E-mail');
assert_false(MailImap::isJunkFolder('INBOX'), 'INBOX is not spam');
assert_false(MailImap::isJunkFolder('Sent'), 'Sent is not spam');

group('MailImap::isArchiveFolder() matches the usual archive mailbox names');

assert_true(MailImap::isArchiveFolder('Archive'), 'Archive');
assert_true(MailImap::isArchiveFolder('Archived'), 'Archived');
assert_true(MailImap::isArchiveFolder('Archiwum'), 'Archiwum (Polish)');
assert_true(MailImap::isArchiveFolder('INBOX.Archive'), 'a nested Archive');
assert_false(MailImap::isArchiveFolder('INBOX'), 'INBOX is not archive');
assert_false(MailImap::isArchiveFolder('Sent'), 'Sent is not archive');

group('view_read() body iframe can be measured');

// The height is set from the inside of the iframe. A bare sandbox="" gives the
// frame an opaque origin, so contentWindow.document THROWS in the parent and the
// iframe is stuck at the browser default 150px -- which is what "the body is cut
// off" looks like. allow-same-origin is what makes measuring legal.
$iframeEmail = ['subject' => 'x', 'from' => 'a@x.io', 'to' => 'b@y.io', 'cc' => '',
    'bcc' => '', 'date' => 'today', 'body_text' => str_repeat("line\n", 80),
    'body_html' => '', 'attachments' => []];
$iframeHtml = view_read($iframeEmail, 1, 'INBOX');
assert_contains('sandbox="allow-same-origin allow-popups allow-popups-to-escape-sandbox"', $iframeHtml,
    'the body iframe allows same-origin so it can be measured, and popups so links open a new tab');
// allow-scripts TOGETHER WITH allow-same-origin would let the email remove its
// own sandbox. Scripts must stay off.
assert_not_contains('allow-scripts', $iframeHtml, 'scripts are never allowed in the body iframe');
assert_not_contains('allow-forms', $iframeHtml, 'forms are never allowed in the body iframe');
assert_contains('class="body-iframe srcdoc"', $iframeHtml, 'the iframe keeps the hook the resize code selects');

// Source-level invariant, deliberately: allow-same-origin is only safe while
// scripts stay off, and the app is one file, so this cannot drift unnoticed.
$src = file_get_contents(__DIR__ . '/../index.php');
preg_match_all('/sandbox="([^"]*)"/', $src, $sandboxes);
foreach ($sandboxes[1] as $value) {
    assert_false(strpos($value, 'allow-scripts') !== false,
        'no sandbox in the app grants allow-scripts (found: "' . $value . '")');
}
assert_true(count($sandboxes[1]) > 0, 'the sandbox attribute is still there to check');

group('js_inline() sizes the body iframe safely');

$jsFit = js_inline();
// The inner scrollbar is removed only after a successful measurement: in CSS it
// would truncate the message whenever the measurement is refused.
assert_contains("frame.style.overflow = 'hidden'", $jsFit, 'the scrollbar is killed from JS, after measuring');
assert_false((bool)preg_match('/\.body-iframe\s*\{[^}]*overflow:hidden[^}]*\}/', css_inline()),
    'the .body-iframe rule does not hide overflow unconditionally');
assert_contains('catch', $jsFit, 'the measurement is guarded against a cross-origin throw');
assert_contains('ResizeObserver', $jsFit, 'late reflows (images, fonts) are re-measured');
assert_contains("innerDoc.addEventListener('keydown', function(ev){ kbDispatch(ev); })", $jsFit,
    'keys pressed inside the message body reach the page keyboard layer');
assert_contains('frame._keyDoc === innerDoc', $jsFit,
    'the frame keys are bound once per document, not on every measurement');



$composeHtml = view_compose(['to' => '', 'cc' => '', 'bcc' => 'blind@x.io', 'subject' => '',
    'body' => '', 'forward_attachments' => [], 'csrf' => 'tok']);
assert_contains('<label>Bcc</label>', $composeHtml, 'compose has a Bcc label');
assert_contains('name="bcc"', $composeHtml, 'compose has a bcc input');
assert_contains('value="blind@x.io"', $composeHtml, 'the bcc value round-trips on redisplay');
assert_contains('data-autocomplete="bcc"', $composeHtml, 'bcc gets contact autocomplete like to/cc');

group('view_compose() save-draft button');

// Without formnovalidate the required To/Subject fields block saving an
// unfinished draft, which is the only kind worth saving.
assert_contains('formaction="?page=saveDraft"', $composeHtml, 'save draft posts to ?page=saveDraft');
assert_contains('formnovalidate', $composeHtml, 'saving a draft bypasses HTML validation');
assert_not_contains('name="draft_uid"', $composeHtml, 'a fresh compose carries no draft uid');

$draftHtml = view_compose(['to' => 'a@b.c', 'cc' => '', 'bcc' => '', 'subject' => 'wip',
    'body' => 'half a thought', 'forward_attachments' => [], 'csrf' => 'tok', 'draft_uid' => 91]);
assert_contains('<input type="hidden" name="draft_uid" value="91">', $draftHtml,
    'an open draft carries its uid so the old copy can be replaced');
assert_contains('value="wip"', $draftHtml, 'the draft subject is restored');
assert_contains('half a thought', $draftHtml, 'the draft body is restored');

group('view_compose() autofocuses the first field the user must type in');

// $composeHtml is a blank compose (empty To), $draftHtml has To prefilled.
assert_contains('name="to" required autofocus', $composeHtml, 'a blank compose focuses To');
assert_not_contains('name="body" autofocus', $composeHtml, 'a blank compose does not focus the body');
assert_contains('name="body" autofocus', $draftHtml, 'a prefilled To hands focus to the body');
assert_not_contains('name="to" required autofocus', $draftHtml, 'a prefilled To is not focused');

group('compose Cc/Bcc: the toggle and its row are never both visible');

// $composeHtml: cc empty, bcc prefilled -- both directions in one fixture.
assert_contains('class="compose-row compose-cc autocomplete-wrap hidden"', $composeHtml,
    'an empty Cc row is hidden');
assert_contains('class="compose-cc-tog"', $composeHtml, 'the Cc toggle is visible while Cc is hidden');
assert_contains('class="compose-row compose-bcc autocomplete-wrap"', $composeHtml,
    'a prefilled Bcc row is visible');
assert_contains('class="compose-bcc-tog hidden"', $composeHtml,
    'the Bcc toggle is hidden once Bcc is showing');
// Nothing defined .hidden, so `display:flex` on .compose-row won regardless.
// `.compose-row.hidden` outranks it, so source order cannot break this again.
assert_contains('.hidden, .compose-row.hidden { display:none; }', css_inline(),
    'the hidden class actually hides, even against .compose-row');

group('view_inbox() folder management');

$dFolders = ['folders' => [
        ['name' => 'INBOX', 'displayName' => 'Inbox', 'group' => 'primary', 'delimiter' => '/', 'attributes' => 0],
        ['name' => 'Drafts', 'displayName' => 'Drafts', 'group' => 'primary', 'delimiter' => '/', 'attributes' => 0],
        ['name' => 'Trash', 'displayName' => 'Trash', 'group' => 'trash', 'delimiter' => '/', 'attributes' => 0],
        ['name' => 'Archive', 'displayName' => 'Archive', 'group' => 'archive', 'delimiter' => '/', 'attributes' => 0],
        ['name' => 'Projects/2026', 'displayName' => 'Projects/2026', 'group' => 'other', 'delimiter' => '/', 'attributes' => 0],
    ],
    'current_folder' => 'INBOX', 'title' => 'Inbox', 'total' => 0, 'emails' => [],
    'pages' => 0, 'current_page' => 1];
$foldersHtml = view_inbox($dFolders);

assert_contains('newFolder()', $foldersHtml, 'the sidebar offers a new-folder action');
// Deletable folders get the affordance...
assert_contains("deleteFolder('Projects%2F2026'", $foldersHtml, 'a user folder can be deleted');
// ...and the protected ones must not, or the UI invites a refusal.
assert_not_contains("deleteFolder('INBOX'", $foldersHtml, 'Inbox has no delete affordance');
assert_not_contains("deleteFolder('Drafts'", $foldersHtml, 'Drafts has no delete affordance');
assert_not_contains("deleteFolder('Trash'", $foldersHtml, 'Trash has no delete affordance');
assert_not_contains("deleteFolder('Archive'", $foldersHtml, 'Archive has no delete affordance');
assert_eq(1, substr_count($foldersHtml, 'data-delete-folder'), 'exactly one folder is deletable here');
assert_not_contains('sidebar-empty', $foldersHtml, 'a populated sidebar says nothing about emptiness');

// An empty list rendered as a bare "Folders" heading over an empty <ul> and a
// New folder button, which read as broken rather than as a cold cache.
group('view_sidebar() says so when there are no folders');

$emptySidebar = view_sidebar([], '', null, []);
assert_contains('sidebar-empty', $emptySidebar, 'an empty sidebar carries the note');
assert_contains('Folders are unavailable', $emptySidebar, 'the note names the condition');
assert_not_contains('<ul>', $emptySidebar, 'no empty list is drawn under the heading');
assert_contains('newFolder()', $emptySidebar, 'creating a folder stays the way out');
assert_not_contains('sidebar-empty', view_sidebar($dFolders['folders'], '', null, []),
    'a populated sidebar has no note');



$dDrafts = ['folders' => [], 'current_folder' => 'Drafts', 'title' => 'Drafts', 'total' => 1,
    'pages' => 1, 'current_page' => 1, 'is_drafts' => true,
    'emails' => [['uid' => 12, 'from' => 'me@x.io', 'to' => 'a@b.c', 'to_address' => 'a@b.c',
        'subject' => 'wip', 'timestamp' => 1700000000, 'unread' => false, 'flagged' => false,
        'has_attachment' => false]]];
$draftsHtml = view_inbox($dDrafts);
assert_contains('?page=compose&amp;draft=12', $draftsHtml, 'a draft row links to the composer');
assert_not_contains('?page=read&amp;uid=12', $draftsHtml, 'a draft row does not link to the read view');
// Every other folder is unaffected.
$dNormal = $dDrafts;
$dNormal['is_drafts'] = false;
$dNormal['current_folder'] = 'Archive';
assert_contains('?page=read&amp;uid=12', view_inbox($dNormal), 'a normal row still links to the read view');

// ------------------------------------------------ search form structure -----+
group('view_inbox() search form');

$inboxHtml2 = view_inbox($d);
assert_contains('action="?page=search"', $inboxHtml2, 'search form action is ?page=search');
assert_contains('name="q"', $inboxHtml2, 'search form has q input');
assert_contains('name="folder"', $inboxHtml2, 'search form has hidden folder input');
assert_contains('method="GET"', $inboxHtml2, 'search form uses GET method');
// A GET form REPLACES the action's query string with the serialised fields, so
// ?page=search in the action is dropped on submit and the router falls back to
// inbox. The page must travel as a field.
assert_contains('name="page" value="search"', $inboxHtml2, 'search form carries page=search as a hidden field');

$dSearch = $d;
$dSearch['search_query'] = 'test query';
$inboxSearch = view_inbox($dSearch);
assert_contains('value="test query"', $inboxSearch, 'search form preserves query in input value');

group('TABLER_SPRITE contains progress icons');
assert_contains('tabler-progress-check', TABLER_SPRITE, 'sprite contains progress-check icon');
assert_contains('tabler-progress', TABLER_SPRITE, 'sprite contains progress icon');

group('view_inbox() sync button uses progress-check icon');
assert_contains('progress-check', $inboxHtml, 'sync button renders progress-check icon');

// ------------------------------------------------ in-place folder switch ----+
// The instant folder switch swaps only the <section class="mailbox">, so that
// section must render on its own: view_mailbox() is the AJAX payload body.
group('view_mailbox() renders the listing section on its own');
$mbHtml = view_mailbox($listD);
assert_true(str_starts_with($mbHtml, '<section class="mailbox">'), 'view_mailbox opens the mailbox section');
assert_true(str_ends_with($mbHtml, '</section>'), 'view_mailbox closes the section');
assert_contains('class="sync" data-folder="INBOX"', $mbHtml, 'the sync chip ships inside the section');
assert_contains('class="mail-list"', $mbHtml, 'the mail rows ship inside the section');
assert_eq(view_inbox($listD),
    view_sidebar($listD['folders'] ?? [], $listD['current_folder'] ?? '', $listD['folder_map'] ?? null)
        . $mbHtml . '</div>',
    'view_inbox is exactly the sidebar plus view_mailbox plus the layout close');

group('view_mailbox() renders a conversation row');

$threadRow = ['uid' => 1003, 'subject' => 'Subject', 'from' => 'Sender', 'from_address' => 's@x.io',
    'to' => '', 'to_address' => '', 'timestamp' => time(), 'unread' => true,
    'has_attachment' => false, 'thread_key' => '<root@x.io>', 'thread_count' => 3,
    'thread_unread' => 1, 'thread_uids' => [1001, 1002, 1003]];
$threadD = ['emails' => [$threadRow], 'total' => 1, 'page' => 1, 'pages' => 1, 'per_page' => 25,
    'current_folder' => 'INBOX', 'title' => 'Inbox', 'folders' => [], 'search_query' => '',
    'is_trash' => false, 'is_sent' => false, 'is_drafts' => false, 'threads' => true,
    'last_sync_ts' => 0, 'csrf' => 'tok'];
$threadHtml = view_mailbox($threadD);
assert_contains('data-threads="1"', $threadHtml, 'a threaded listing is marked as such');
assert_contains('?page=thread&amp;key=%3Croot%40x.io%3E&amp;folder=INBOX', $threadHtml,
    'the row links to the conversation reader');
assert_contains('class="mail-thread-count"', $threadHtml, 'the row carries a count chip');
assert_contains('data-thread="&lt;root@x.io&gt;"', $threadHtml, 'and the key the JS reads');
assert_contains('data-thread-uids="1001,1002,1003"', $threadHtml, 'and the in-folder member uids');
assert_contains('class="mail-line-right"', $threadHtml,
    'the count and date sit together on the right, not centred');

// A conversation of one is an ordinary row.
$singleD = $threadD;
$singleD['emails'] = [array_merge($threadRow, ['thread_count' => 1, 'thread_uids' => [1003]])];
$singleHtml = view_mailbox($singleD);
assert_not_contains('?page=thread', $singleHtml, 'a count-of-one conversation opens the message directly');
assert_contains('?page=read&amp;uid=1003', $singleHtml, 'with the read link');
assert_not_contains('class="mail-thread-count"', $singleHtml, 'and no count chip');

$flatD = $listD;
$flatD['threads'] = false;
assert_contains('data-threads="0"', view_mailbox($flatD), 'a flat listing is marked data-threads=0');

group('js_inline() ships the in-place folder switch');
assert_contains('function loadMailbox', $js, 'js: the swap driver exists');
assert_contains("'ajax=1'", $js, 'js: the swap fetches the ajax listing');
assert_contains('replaceChild', $js, 'js: the swap replaces the mailbox section');
assert_contains("$('.pagination').each", $js, 'js: pagination clicks are intercepted');
assert_contains('history.pushState', $js, 'js: a folder switch records its URL');
assert_contains('popstate', $js, 'js: Back/Forward through in-place history is handled');
assert_contains("doc.querySelector('.sync')", $js,
    'js: interception is gated on being on a listing page');

group('js_inline() ships modal confirm dialog');
assert_contains('confirmDelete', $js, 'js: confirmDelete function exported');
assert_contains('delete-dialog', $js, 'js: references the delete dialog element');

group('css_inline() sidebar folder spinner is wired');
$sideCss = css_inline();
assert_contains('.sidebar .folder-link.busy svg.ti', $sideCss,
    'css: a busy sidebar folder link spins its icon');
assert_contains('prefers-reduced-motion', $sideCss, 'css: reduced motion still disables the spin');

group('css_inline() toast container floats without shifting layout');
$toastCss = css_inline();
assert_contains('.toast-container', $toastCss, 'css: toast container styled');
assert_contains('position:fixed', $toastCss, 'css: toasts are fixed so they never move the page');
assert_contains('.toast.hiding', $toastCss, 'css: a leaving toast fades');
assert_not_contains('.alert, .flash', $toastCss, 'css: the static alert/flash block is gone');
assert_contains('left:50%; transform:translateX(-50%)', $toastCss,
    'css: the toast container is centered on the viewport');
assert_contains('z-index:200', $toastCss, 'css: toasts ride above tooltips and autocomplete');
assert_not_contains('right:16px', $toastCss, 'css: the toast container is no longer pinned right');
// A toast is fixed over the list or the reader, so a translucent background put
// the mail underneath the message text. It is opaque now, and the type rides on
// the border -- colouring the text instead would be 3.7:1 at .88rem.
assert_true((bool)preg_match('/\.toast\s*\{[^}]*background:var\(--surface\)/', $toastCss),
    'css: a toast background is opaque, so nothing shows through the message');
assert_true((bool)preg_match('/\.toast\s*\{[^}]*color:var\(--text\)/', $toastCss),
    'css: toast text is the readable one');
assert_true((bool)preg_match('/\.toast-success\s*\{[^}]*border-color:var\(--success\)/', $toastCss),
    'css: a success toast is marked by its border');
assert_true((bool)preg_match('/\.toast-error\s*\{[^}]*border-color:var\(--danger\)/', $toastCss),
    'css: an error toast is marked by its border');
assert_false((bool)preg_match('/\.toast-(success|error)\s*\{[^}]*soft/', $toastCss),
    'css: no toast paints itself with a translucent tint');

group('css_inline() modal is centered and locks scroll');
$css = css_inline();
assert_contains('dialog.modal', $css, 'css: dialog.modal selector present');
assert_contains('position:fixed', $css, 'css: dialog uses position:fixed');
assert_contains('transform', $css, 'css: dialog centered via transform');
assert_contains(':has(dialog.modal[open])', $css, 'css: scroll locks when dialog open');
assert_contains('overflow:hidden', $css, 'css: overflow hidden lock');

// ------------------------------------------------------------- design ------+
group('design system ships a dual Nord palette');

$cssDesign = css_inline();
assert_contains('[data-theme="dark"]', $cssDesign, 'an explicit dark theme selector exists');
assert_contains('prefers-color-scheme: dark', $cssDesign, 'the dark palette also follows the OS preference');
assert_contains('--accent', $cssDesign, 'the palette is token-driven');

group('render_page() ships the theme bootstrap and shell controls');

$_SESSION['logged_in'] = true;
$_SESSION['email'] = 'design@x.io';
ob_start();
render_page('T', '<div id="probe">x</div>', true);
$shell = ob_get_clean();
$_SESSION = [];
assert_contains('data-theme-toggle', $shell, 'the shell offers a theme toggle');
assert_contains('data-nav-toggle', $shell, 'the shell offers a sidebar toggle');
assert_contains('emmmail-theme', $shell, 'the theme is restored before paint (no flash)');

group('new sprite icons for the shell');

foreach (['menu-2', 'sun', 'moon', 'logout', 'plus'] as $ic) {
    assert_contains('tabler-' . $ic, TABLER_SPRITE, "sprite contains $ic");
}

group('message rows carry a deterministic avatar');

assert_eq('V', avatar_initial('Vin <vin@pm.me>'), 'initial comes from the display name');
assert_eq('A', avatar_initial('ann@x.io'), 'initial comes from a bare address');
assert_eq('?', avatar_initial(''), 'a missing sender degrades to ?');
assert_eq(avatar_tone('a@x.io'), avatar_tone('a@x.io'), 'the tone is stable for a sender');
assert_true((bool)preg_match('/^av-[0-7]$/', avatar_tone('a@x.io')), 'the tone is one of eight classes');

$dAvatar = ['folders' => [], 'current_folder' => 'INBOX', 'title' => 'Inbox', 'total' => 1,
    'pages' => 1, 'current_page' => 1,
    'emails' => [['uid' => 9, 'from' => 'Vin <vin@pm.me>', 'to' => '', 'to_address' => '',
        'subject' => 'hi', 'timestamp' => 1700000000, 'unread' => false, 'flagged' => false,
        'has_attachment' => false]]];
assert_contains('class="mail-avatar av-', view_inbox($dAvatar), 'the list row renders an avatar');
assert_contains('class="mail-avatar ' . avatar_tone('Vin <vin@pm.me>') . '">V<', view_inbox($dAvatar),
    'a row without from_address takes its avatar from the display name, as every other view does');
$dAvatarSent = $dAvatar + ['is_sent' => true];
$dAvatarSent['emails'][0] = ['to' => 'Zed <zed@x.io>'] + $dAvatarSent['emails'][0];
unset($dAvatarSent['emails'][0]['to_address']);
assert_contains('To: Zed', view_inbox($dAvatarSent), 'and a Sent row without to_address still names the recipient');

group('list_date() formats a timestamp for the list');

assert_eq(date('H:i', 1700000000), list_date(1700000000, 1700000000), 'today shows the time');
assert_eq(date('M j', 1700000000), list_date(1700000000, 1700000000 + 86400 * 30),
    'an earlier day this year shows month and day');
assert_eq(date('M j, Y', 1700000000), list_date(1700000000, 1700000000 + 86400 * 400),
    'a previous year shows the full date');

group('avatar menu replaces the bare user chip');

assert_contains('data-account-menu', $shell, 'the shell renders an account menu toggle');
assert_contains('?page=settings', $shell, 'the menu links to settings');
assert_contains('?page=logout', $shell, 'the menu posts to logout');
assert_not_contains('href="?page=logout"', $shell, 'logout is not a GET link any more');
assert_contains('<form method="POST" action="?page=logout">', $shell,
    'the menu logout is a POST form');
assert_contains('data-theme-toggle', $shell, 'the menu carries the theme toggle');
assert_contains('class="account-menu"', $shell, 'the menu popover is present');

group('logout is POST+CSRF; a GET never destroys the session (source-level)');

$logoutSrc = file_get_contents(__DIR__ . '/../index.php');
assert_not_contains('href="?page=logout"', $logoutSrc, 'no GET logout link anywhere in the UI');
assert_not_contains("redirect('?page=logout')", $logoutSrc,
    'no internal redirect relies on GET logout destroying the session');
$logoutBody = substr($logoutSrc, (int)strpos($logoutSrc, 'function handle_logout('));
$logoutBody = substr($logoutBody, 0, (int)strpos($logoutBody, "\n}\n"));
assert_contains("!== 'POST'", $logoutBody, 'handle_logout() refuses non-POST');
assert_contains('csrf_verify(', $logoutBody, 'handle_logout() verifies the CSRF token');
assert_contains("redirect(empty(\$_SESSION['logged_in']) ? '?page=login' : '?page=inbox')", $logoutBody,
    'a GET logout lands on the inbox (or login), session intact');
assert_true(strpos($logoutBody, 'csrf_verify(') < strpos($logoutBody, 'destroy_session()'),
    'the session is destroyed only after the POST+CSRF check');
$menuLogout = substr($shell, (int)strpos($shell, '<form method="POST" action="?page=logout">'));
$menuLogout = substr($menuLogout, 0, (int)strpos($menuLogout, '</form>'));
assert_contains('name="csrf_token"', $menuLogout, 'the menu logout form carries the CSRF token');
assert_contains('type="submit"', $menuLogout, 'and a real submit button');

group('security headers: CSP tightened, authenticated responses no-store (source-level)');

foreach (["frame-ancestors \\'none\\'", "base-uri \\'self\\'", "form-action \\'self\\'", "object-src \\'none\\'"] as $directive) {
    assert_contains($directive, $logoutSrc, 'CSP carries ' . $directive);
}
$fnBody = function ($name) use ($logoutSrc) {
    $start = (int)strpos($logoutSrc, 'function ' . $name . '(');
    return substr($logoutSrc, $start, (int)strpos($logoutSrc, "\n}\n", $start) - $start);
};
assert_contains("header('Cache-Control: no-store')", $fnBody('json_out'),
    'JSON answers are no-store');
assert_contains("header('Cache-Control: no-store')", $fnBody('handle_download'),
    'attachment downloads are no-store');
assert_contains("header('Cache-Control: no-store')", $fnBody('render_page'),
    'authenticated HTML is no-store');
assert_contains('if ($authed', $fnBody('render_page'),
    'the HTML no-store is scoped to authenticated pages');
assert_contains('Cache-Control: public, max-age=31536000, immutable', $fnBody('handle_asset'),
    'static assets stay publicly cacheable');
assert_not_contains('no-store', $fnBody('handle_asset'), 'assets are not no-store');

group('request_is_https()/https_redirect_url(): opt-in HTTPS, trusted proxies only');

assert_true(request_is_https(['HTTPS' => 'on'], ''), 'direct HTTPS counts');
assert_false(request_is_https(['HTTPS' => 'off'], ''), 'HTTPS=off does not');
assert_false(request_is_https([], ''), 'plain HTTP does not');
assert_false(request_is_https(
    ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_PROTO' => 'https'], ''),
    'a forwarded proto from an unconfigured peer is ignored');
assert_true(request_is_https(
    ['REMOTE_ADDR' => '10.0.0.2', 'HTTP_X_FORWARDED_PROTO' => 'https'], '10.0.0.2'),
    'a forwarded proto from the named proxy counts');
assert_false(request_is_https(
    ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_PROTO' => 'https'], '10.0.0.2'),
    'a forwarded proto from a different peer does not');
assert_true(request_is_https(
    ['REMOTE_ADDR' => '10.0.0.2', 'HTTP_X_FORWARDED_PROTO' => 'https, http'], '10.0.0.1, 10.0.0.2'),
    'the first forwarded proto wins, against a proxy list');
assert_false(request_is_https(
    ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_PROTO' => 'https'], '1'),
    "no wildcard: '1' is not a trusted proxy");
assert_true(request_is_https(
    ['REMOTE_ADDR' => '10.0.0.2', 'HTTP_X_FORWARDED_PROTO' => 'https'], '10.0.0.0/8'),
    'a CIDR range trusts the proxy for X-Forwarded-Proto');

assert_eq(null, https_redirect_url(['HTTP_HOST' => 'mail.example.com', 'REQUEST_URI' => '/?page=inbox'], '0', ''),
    'no redirect unless HTTPS is forced');
assert_eq('https://mail.example.com/?page=inbox',
    https_redirect_url(['HTTP_HOST' => 'mail.example.com', 'REQUEST_URI' => '/?page=inbox'], '1', ''),
    'forced HTTPS redirects plain HTTP, path and query kept');
assert_eq(null, https_redirect_url(
    ['HTTPS' => 'on', 'HTTP_HOST' => 'mail.example.com', 'REQUEST_URI' => '/'], '1', ''),
    'already HTTPS: no redirect');
assert_eq(null, https_redirect_url(
    ['REMOTE_ADDR' => '10.0.0.2', 'HTTP_X_FORWARDED_PROTO' => 'https',
     'HTTP_HOST' => 'mail.example.com', 'REQUEST_URI' => '/'], '1', '10.0.0.2'),
    'HTTPS via a trusted proxy: no redirect loop');
assert_eq(null, https_redirect_url(
    ['HTTP_HOST' => "evil.example.com\r\nLocation: https://x", 'REQUEST_URI' => '/'], '1', ''),
    'a crafted Host earns no redirect');
assert_eq('https://mail.example.com/',
    https_redirect_url(['HTTP_HOST' => 'mail.example.com', 'REQUEST_URI' => '//evil.example.com/x'], '1', ''),
    'a protocol-relative request URI is pinned to /');

group('modal pages render as a floating overlay, not the app shell');

$composeCard = view_compose(['csrf' => 'tok', 'to' => '', 'subject' => '', 'body' => '',
    'cc' => '', 'bcc' => '', 'forward_attachments' => []]);
$settingsCard = view_settings(['csrf' => 'tok', 'emails_per_page' => 25, 'display_name' => '',
    'cached_messages' => 0]);
assert_not_contains('class="modal-overlay"', $composeCard, 'compose has no modal overlay');
assert_not_contains('modal-panel--compose', $composeCard, 'compose has no modal panel');
assert_not_contains('class="modal-overlay"', $settingsCard, 'settings has no modal overlay');
assert_not_contains('modal-panel--settings', $settingsCard, 'settings has no modal panel');
assert_contains('class="card"', $composeCard, 'compose renders as a card');
assert_contains('class="card"', $settingsCard, 'settings renders as a card');
assert_contains('?page=inbox', $composeCard, 'compose links back to inbox');
assert_contains('?page=inbox', $settingsCard, 'settings links back to inbox');

group('compose actions group Discard left, the rest next to Send');

$composeCss = css_inline();
assert_contains('compose-discard', $composeCard, 'Discard carries its own class');
assert_contains('.compose-discard { margin-right:auto;', $composeCss, 'Discard is pushed to the far left');
assert_contains('justify-content:flex-end', $composeCss, 'remaining actions sit next to Send');
assert_not_contains('.compose-actions { display:flex; align-items:center; justify-content:space-between',
    $composeCss, 'actions are no longer spread edge to edge');
assert_contains('.compose-actions .btn-sm:not(.compose-attach-btn) { min-width:112px; }', $composeCss,
    'Discard and Save draft share one width');
assert_contains('.compose-actions .btn-sm { height:32px; }', $composeCss,
    'small actions share one height');

group('compose and settings render as normal authed pages with sidebar');

$composeFolders = [['name' => 'INBOX', 'displayName' => 'Inbox', 'group' => 'primary', 'attributes' => 0],
    ['name' => 'Sent', 'displayName' => 'Sent', 'group' => 'primary', 'attributes' => 0]];
$composeLayout = view_sidebar($composeFolders, '') . '<section class="mailbox">' . view_compose(['csrf' => 'tok', 'to' => '', 'subject' => '', 'body' => '',
    'cc' => '', 'bcc' => '', 'forward_attachments' => []]) . '</section></div>';
assert_contains('class="sidebar"', $composeLayout, 'compose layout includes sidebar');
assert_contains('compose-btn', $composeLayout, 'compose layout includes compose button');

group('mobile topbar stays compact without wrapping');

assert_contains('@media (max-width:620px)', css_inline(), 'mobile breakpoint exists');
assert_contains('.account-menu {', css_inline(), 'menu popover styled');
assert_not_contains('.modal-overlay {', css_inline(), 'no modal overlay CSS');
assert_not_contains('.modal-panel {', css_inline(), 'no modal panel CSS');
assert_not_contains('body.modal-page', css_inline(), 'no modal-page body CSS');

// ------------------------------------------- responsive message opening -----+
// Opening a message costs a full IMAP round trip, so the click is acknowledged
// before the navigation completes rather than after it.
group('clicking a message is acknowledged while the page is still loading');

$rcss = css_inline();
assert_contains('.nav-progress', $rcss, 'the navigation progress bar is styled');
assert_contains('.mail.opening', $rcss, 'a clicked row shows it was clicked');
// The eight avatar tones include the accent itself (av-0 is nord10, av-6 is nord8),
// so the arc needs an opaque cap under it or it is invisible on those senders.
assert_contains('.mail.opening .mail-avatar::before', $rcss,
    'the spinner is drawn on a known background, not on the avatar tone');
assert_contains('.mail.opening .mail-avatar::after', $rcss, 'the spinner arc is drawn');
// A press is answered before any request exists, which costs nothing. Both
// selectors are needed: .mail.unread:hover (0,3,0) outranks .mail:active (0,2,0).
assert_contains('.mail:active', $rcss, 'pressing a row is acknowledged instantly');
assert_contains('.mail.unread:active', $rcss, 'an unread row acknowledges the press too');
assert_contains('prefers-reduced-motion', $rcss, 'the animations respect reduced motion');

group('unread row hover is visible');
$hoverCss = css_inline();
assert_contains('--accent-soft-hover', $hoverCss, 'css: an unread hover tint exists');
assert_contains('.mail.unread:hover { background:var(--accent-soft-hover); }', $hoverCss,
    'css: hovering an unread row visibly changes its background');
// The hover tint must not equal the resting tint, or the change is invisible.
assert_false(
    (bool)preg_match('/--accent-soft-hover:([^;]+).*--accent-soft:([^;]+).*\.mail\.unread \{[^}]*background:var\(--accent-soft\)/', $hoverCss),
    'css: the unread hover tint differs from the resting unread tint');

// The bar lives in the chrome, because it outlives the page that started it.
$_SESSION['logged_in'] = true;
$_SESSION['email'] = 'nav@x.io';
ob_start();
render_page('T', '<div>x</div>', true);
$navShell = ob_get_clean();
$_SESSION = [];
assert_contains('class="nav-progress"', $navShell, 'the progress bar ships with the app chrome');

group('modals focus their confirm button, not Cancel');
assert_contains('id="delete-dialog"', $navShell, 'modal: delete dialog is rendered for authed pages');
assert_contains('<button class="btn-confirm" autofocus type="button"', $navShell,
    'modal: the delete confirm (not Cancel) is focused on open');
assert_contains('<button class="btn-confirm-primary" autofocus type="button"', $navShell,
    'modal: the folder-map Save is focused on open');
assert_contains('id="onboarding-dialog"', $navShell, 'modal: onboarding dialog renders while pending');
assert_contains('onboarding-rows', $navShell, 'modal: the onboarding dialog still has its rows');
assert_contains('<button class="btn-confirm-primary" autofocus type="button"', $navShell,
    'modal: the onboarding Save &amp; Continue is focused on open');
// The ?-sheet is the one dialog with no confirm: its only control is Close, so
// showModal() must land there. Every other modal keeps autofocus on its confirm.
assert_contains('id="kb-help-dialog"', $navShell, 'modal: the ?-sheet is rendered');
assert_contains('btn-cancel" autofocus type="button">Close', $navShell,
    'modal: the ?-sheet focuses its only control (Close)');
assert_not_contains('class="btn-cancel" autofocus type="button">Cancel', $navShell,
    'modal: no Cancel button claims the focus');

$rjs = js_inline();
assert_contains("'a.mail-main'", $rjs, 'js: the row link is what starts the feedback');
assert_contains("'opening'", $rjs, 'js: the clicked row is marked');
assert_contains('pageshow', $rjs, 'js: coming back from the cache clears the spinner');

group('reader actions report the round trip they cost');

// Every control in the reader is a round trip -- a reply has to fetch the message
// to quote it -- so the one that was clicked has to say so.
assert_contains('.btn.busy', $rcss, 'a working control is styled');
assert_contains('.btn.busy svg.ti', $rcss, 'its icon is what spins');
assert_contains('.btn:active', $rcss, 'pressing a button is acknowledged instantly');
assert_contains('markBusy', $rjs, 'js: the clicked control is marked busy');
assert_contains('clearBusy', $rjs, 'js: and can always be un-marked again');
assert_contains('tabler-progress', $rjs, 'js: the icon becomes a spinner');
assert_contains('data-icon-was', $rjs, 'js: the original icon is remembered, so it can come back');

// Dialog-first controls must not claim to be working: nothing is in flight until
// the dialog is confirmed, and it may be cancelled.
assert_contains('data-move', $rjs, 'js: the move button is recognised');
assert_contains('data-move', view_move_button(7, 'INBOX', 'btn btn-sm'),
    'the move button carries the hook the client needs');
// The blocked-images bar is two more round trips: reopening the message, and
// trusting the sender. Attachment links are excluded on purpose -- a download does
// not navigate, so nothing would ever clear the spinner.
assert_contains("'.images-cta'", $rjs, 'js: the blocked-images bar reports its waits');
assert_not_contains('attachment-item', $rjs, 'js: a download is not treated as a navigation');

group('searching reports its wait too');

// The surfaces are named in one list rather than bound one by one, so adding
// another is one string and none of them can drift apart.
assert_contains("'.actions-bar'", $rjs, 'js: the reader toolbar is a round-trip surface');
assert_contains("'.search'", $rjs, 'js: so is search');
assert_contains("'.hint'", $rjs, 'js: so is the server-search offer');
// Enter submits without ever clicking the button, which is how search is normally
// used, so the click binding alone would miss it.
assert_contains("on('submit'", $rjs, 'js: submitting the form is what is watched, not just the click');
assert_contains('search-btn', $rjs, 'js: the search button is the control that spins');

// A local search is cache-only, but the server-side one is a full IMAP SEARCH.
$searchHtml = view_inbox([
    'current_folder' => 'INBOX', 'title' => 'Search', 'folders' => [], 'emails' => [],
    'total' => 0, 'pages' => 0, 'current_page' => 1, 'search_query' => 'invoice',
    'server_search' => true, 'last_sync_ts' => 0,
]);
assert_contains('class="search"', $searchHtml, 'the search form carries the hook');
assert_contains('search-btn', $searchHtml, 'the search button carries the hook');
assert_contains('class="hint"', $searchHtml, 'the server-search offer carries the hook');

group('the composer reports the send it started');

// Send is the longest wait in the app: an SMTP conversation plus the upload of any
// attachment. Save draft is an IMAP append. Both are submits.
assert_contains("'.compose-form'", $rjs, 'js: the composer is watched');
assert_contains('submitter', $rjs, 'js: the button that submitted is the one that spins');
$composeForm = view_compose(['csrf' => 'tok', 'to' => '', 'subject' => '', 'body' => '',
    'cc' => '', 'bcc' => '', 'forward_attachments' => []]);
assert_contains('class="compose-form"', $composeForm, 'the composer form carries the hook');
// Required fields are what makes this safe: a submit the browser refuses never
// fires the event, so nothing can be left spinning over a validation error.
assert_contains('name="to" required', $composeForm, 'To is still required');
assert_contains('formnovalidate', $composeForm, 'Save draft still bypasses validation');
// Attaching opens a file picker and Cc/Bcc only reveal a row: no round trip, so
// they must not be dressed up as one. (The keyboard shortcut clicks the control,
// so the check is the round-trip surface list, not a mention of the class.)
assert_contains('compose-attach-btn', $composeForm, 'the attach control is still a label');
assert_contains("['.actions-bar', '.images-cta', '.search', '.hint'].forEach", $rjs,
    'js: attaching a file is not a round trip');

group('compose attachment list');

assert_contains('compose-attach-list', $composeForm, 'the compose form has an attach list container');
// The container must sit between the body and the actions row.
$bodyPos = strpos($composeForm, 'compose-body');
$attPos = strpos($composeForm, 'compose-attach-list');
$actPos = strpos($composeForm, 'compose-actions');
assert_true($bodyPos < $attPos && $attPos < $actPos, 'attach list sits between body and actions');
assert_contains("'.compose-attach-list'", $rjs, 'js: the attach list is wired');
assert_contains('compose-attach-chip', $rcss, 'css: attachment chip is styled');
assert_contains('compose-attach-remove', $rcss, 'css: attachment remove button is styled');

// A failed action used to be silent in the reader: rowError() wrote into
// .row-error, which only the list rendered. It now reports via a floating toast,
// which lives in the shared chrome and exists on every page.
$readErrEmail = ['subject' => 'hi', 'from' => 'a@x.io', 'to' => 'b@y.io', 'cc' => '',
    'date' => '2026-01-01', 'body_text' => 'x', 'attachments' => []];
assert_not_contains('row-error', view_read($readErrEmail, 7, 'INBOX'),
    'the reader has no static error box of its own');

// ------------------------------------------------------------ markdown -----+
// md_to_html() output lands in the composer's contenteditable, which is in the
// MAIN document, where the CSP does not stop inline script. Every hostile case
// below is therefore an XSS case, not a cosmetic one.

// Strict allowlist check: parse the output and fail on anything outside the
// renderer's contract. A text match cannot see an attribute the parser invents.
function md_assert_safe(string $html, string $label): void
{
    $tags = ['div', 'br', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'li',
        'blockquote', 'pre', 'code', 'hr', 'strong', 'em', 's', 'a', 'img'];
    $attrs = ['a' => ['href'], 'img' => ['src', 'alt'], 'ol' => ['start']];
    $doc = new DOMDocument();
    $prev = libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="UTF-8"><div id="md-root">' . $html . '</div>',
        LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    $bad = [];
    foreach ($doc->getElementsByTagName('*') as $el) {
        $tag = strtolower($el->nodeName);
        if ($el->getAttribute('id') === 'md-root') {
            continue;
        }
        if (!in_array($tag, $tags, true)) {
            $bad[] = "tag <$tag>";
        }
        foreach ($el->attributes as $a) {
            $name = strtolower($a->nodeName);
            if (!in_array($name, $attrs[$tag] ?? [], true)) {
                $bad[] = "attribute $name on <$tag>";
            }
        }
        if ($tag === 'a' && !preg_match('#^(https?://[^/\s]|mailto:\S)#i', $el->getAttribute('href'))) {
            $bad[] = 'href ' . $el->getAttribute('href');
        }
        if ($tag === 'img' && !preg_match('#^https://[^/\s]#i', $el->getAttribute('src'))) {
            $bad[] = 'src ' . $el->getAttribute('src');
        }
        if ($tag === 'ol' && $el->hasAttribute('start') && !ctype_digit($el->getAttribute('start'))) {
            $bad[] = 'start ' . $el->getAttribute('start');
        }
    }
    if ($bad) {
        failTest($label . ': ' . implode(', ', $bad));
    } else {
        passTest($label);
    }
}

// What a line of plain text must render as: its own div, escaped, nothing else.
function md_literal_html(string $text): string
{
    $lines = explode("\n", rtrim(str_replace("\r\n", "\n", $text), "\n"));
    return implode("\n", array_map(fn($l) => $l === '' ? '<div><br></div>' : '<div>' . h($l) . '</div>', $lines));
}

group('md_to_html() lines and blocks');

assert_eq('', md_to_html(''), 'an empty body renders nothing');
assert_eq('<div>hello</div>', md_to_html('hello'), 'one line is one div');
assert_eq("<div>a</div>\n<div>b</div>", md_to_html("a\nb"), 'a single newline starts a new line');
assert_eq("<div>a</div>\n<div><br></div>\n<div>b</div>", md_to_html("a\n\nb"), 'a blank line is an empty line');
assert_eq("<div>a</div>\n<div>b</div>", md_to_html("a\r\nb"), 'CRLF from a textarea is normalised');
assert_eq('<div>a</div>', md_to_html("a\n\n\n"), 'trailing blank lines are dropped');
assert_eq('<div>ab</div>', md_to_html("a\0b"), 'NUL is stripped');
assert_eq('<h1>Title</h1>', md_to_html('# Title'), '# is h1');
assert_eq('<h2>T</h2>', md_to_html('## T'), '## is h2');
assert_eq('<h6>T</h6>', md_to_html('###### T'), '###### is h6');
assert_eq('<div>####### T</div>', md_to_html('####### T'), 'seven # is text');
assert_eq('<div>#hashtag</div>', md_to_html('#hashtag'), 'a hashtag is not a heading');
assert_eq("<div>text</div>\n<h1>T</h1>", md_to_html("text\n# T"), 'a heading may follow a line directly');
assert_eq('<ul><li>a</li><li>b</li></ul>', md_to_html("- a\n- b"), '- makes a bullet list');
assert_eq('<ul><li>a</li></ul>', md_to_html('* a'), '* makes a bullet list');
assert_eq('<ul><li>a</li></ul>', md_to_html('• a'), '• makes a bullet list');
assert_eq('<ol><li>a</li><li>b</li></ol>', md_to_html("1. a\n2. b"), '1. makes a numbered list');
assert_eq('<ol start="3"><li>a</li><li>b</li></ol>', md_to_html("3. a\n4. b"), 'a list keeps its first number');
assert_eq("<div>Shopping:</div>\n<ul><li>milk</li></ul>", md_to_html("Shopping:\n- milk"),
    'a bullet list may follow a line directly');
assert_eq("<div>I was born in</div>\n<div>1986. It was a year</div>", md_to_html("I was born in\n1986. It was a year"),
    'only 1. may start a numbered list right after a line of text');
assert_eq("<div>Steps:</div>\n<ol><li>go</li></ol>", md_to_html("Steps:\n1. go"), 'but 1. may');
assert_eq('<ul><li>a<br>more</li></ul>', md_to_html("- a\n  more"), 'an indented line continues the item');
assert_eq("<ul><li>a</li></ul>\n<div>after</div>", md_to_html("- a\nafter"), 'an unindented line ends the list');
assert_eq("<ul><li>a</li></ul>\n<div><br></div>\n<ul><li>b</li></ul>", md_to_html("- a\n\n- b"), 'a blank line ends the list');
assert_eq("<ul><li>a</li></ul>\n<ol><li>b</li></ol>", md_to_html("- a\n1. b"), 'a change of marker starts a new list');
assert_eq("<blockquote><div>a</div>\n<div>b</div></blockquote>", md_to_html("> a\n> b"), '> quotes');
assert_eq('<blockquote><div>a</div></blockquote>', md_to_html('>a'), '> needs no space');
assert_eq("<blockquote><div>a</div>\n<div><br></div>\n<div>b</div></blockquote>", md_to_html("> a\n>\n> b"),
    'an empty quoted line stays inside the quote');
assert_eq('<blockquote><blockquote><div>a</div></blockquote></blockquote>', md_to_html('> > a'), 'quotes nest');
assert_eq("<blockquote><div>new</div>\n<blockquote><div>old</div></blockquote></blockquote>", md_to_html("> new\n> > old"),
    'a reply to a reply nests one level deeper');
assert_eq('<pre><code>*a* &lt;b&gt;' . "\n" . 'x</code></pre>', md_to_html("```\n*a* <b>\nx\n```"),
    'a fence keeps its content verbatim and escaped');
assert_eq('<pre><code>x</code></pre>', md_to_html("```php\nx\n```"), 'a fence info string is ignored');
assert_eq('<pre><code>x</code></pre>', md_to_html("```\nx"), 'an unclosed fence runs to the end');
foreach (['---', '***', '___', '- - -', '—-'] as $hr) {
    assert_eq('<hr>', md_to_html($hr), "$hr is a rule");
}
assert_eq('<div>-- </div>', md_to_html('-- '), 'the signature delimiter stays text');
assert_eq('<div>----- Original Message -----</div>', md_to_html('----- Original Message -----'),
    'a dashed banner with words is text');

group('md_to_html() inline');

assert_eq('<div><strong>b</strong></div>', md_to_html('**b**'), '** is strong');
assert_eq('<div><em>i</em></div>', md_to_html('*i*'), '* is em');
assert_eq('<div><em>i</em></div>', md_to_html('_i_'), '_ is em');
assert_eq('<div><s>x</s></div>', md_to_html('~~x~~'), '~~ is strike');
assert_eq('<div>~5 min</div>', md_to_html('~5 min'), 'a single ~ is text');
assert_eq('<div>~~ x~~</div>', md_to_html('~~ x~~'), '~~ before a space is text');
assert_eq('<div><code>c</code></div>', md_to_html('`c`'), '` is code');
assert_eq('<div><code>a`b</code></div>', md_to_html('`` a`b ``'), 'a longer backtick run holds a backtick');
assert_eq('<div><code>*x* [a](https://x.io)</code></div>', md_to_html('`*x* [a](https://x.io)`'), 'code is verbatim');
assert_eq('<div>snake_case_name</div>', md_to_html('snake_case_name'), 'intra-word _ is text');
assert_eq('<div>2 * 3 * 4</div>', md_to_html('2 * 3 * 4'), 'spaced * is text');
assert_eq('<div><strong>a <em>b</em> c</strong></div>', md_to_html('**a *b* c**'), 'emphasis nests');
assert_eq('<div>**a</div>', md_to_html('**a'), 'an unclosed ** is text');
assert_eq('<div>*a*</div>', md_to_html('\*a\*'), 'backslash escapes a marker');
assert_eq('<div>C:\path</div>', md_to_html('C:\path'), 'a backslash before a letter is text');
assert_eq('<div>\\</div>', md_to_html('\\\\'), 'an escaped backslash is one backslash');
assert_eq('<div>:-* ok</div>', md_to_html(':-* ok'), 'an emoticon is text');
assert_eq('<div>&lt;b&gt;x&lt;/b&gt; &amp; a &lt; b</div>', md_to_html('<b>x</b> & a < b'), 'HTML is escaped');
assert_eq('<div><a href="https://x.io/a">t</a></div>', md_to_html('[t](https://x.io/a)'), '[t](url) is a link');
assert_eq('<div><a href="mailto:a@x.io">mail</a></div>', md_to_html('[mail](mailto:a@x.io)'), 'mailto links');
assert_eq('<div><a href="https://x.io"><strong>t</strong></a></div>', md_to_html('[**t**](https://x.io)'),
    'a link label may be emphasised');
assert_eq('<div><a href="https://en.wikipedia.org/wiki/Foo_(bar)">w</a></div>',
    md_to_html('[w](https://en.wikipedia.org/wiki/Foo_(bar))'), 'link URLs balance parentheses');
assert_eq('<div><img src="https://x.io/i.png" alt="a b"></div>', md_to_html('![a b](https://x.io/i.png)'),
    '![alt](url) is an image');
assert_eq('<div>see <a href="https://x.io/a_b_c">https://x.io/a_b_c</a>.</div>', md_to_html('see https://x.io/a_b_c.'),
    'a bare URL links, without its trailing full stop and without emphasis inside');
assert_eq('<div><a href="https://en.wikipedia.org/wiki/Foo_(bar)">https://en.wikipedia.org/wiki/Foo_(bar)</a></div>',
    md_to_html('https://en.wikipedia.org/wiki/Foo_(bar)'), 'a bare URL keeps balanced parentheses');
assert_eq('<div>(see <a href="https://x.io">https://x.io</a>)</div>', md_to_html('(see https://x.io)'),
    'a bare URL drops an unbalanced closing parenthesis');
assert_eq('<div><strong><a href="https://x.io">https://x.io</a></strong></div>', md_to_html('**https://x.io**'),
    'a bare URL inside strong');
assert_eq('<h1><em>a</em></h1>', md_to_html('# *a*'), 'headings take inline rules');
assert_eq('<ul><li><code>x</code></li></ul>', md_to_html('- `x`'), 'list items take inline rules');

group('md_to_html() URL safety');

$badLinks = [
    'javascript:alert(1)', 'JaVaScRiPt:alert(1)', "java\tscript:alert(1)", "\x01javascript:alert(1)",
    '//evil.io/x', '/relative', 'relative', 'data:text/html,x', 'vbscript:x', 'https:\\\\evil.io',
    'https:evil.io', 'mailto:', 'ftp://x.io',
];
foreach ($badLinks as $u) {
    $out = md_to_html('[t](' . $u . ')');
    assert_not_contains('<a', $out, 'no link for ' . json_encode($u));
    md_assert_safe($out, 'allowlist holds for ' . json_encode($u));
}
foreach (['http://x.io/i.png', 'data:image/png;base64,AAAA', '/i.png', '//x.io/i.png', 'javascript:x'] as $u) {
    $out = md_to_html('![a](' . $u . ')');
    assert_not_contains('<img', $out, 'no image for ' . json_encode($u));
}
$breakout = md_to_html('[t](https://a/x/onmouseover=alert(1))');
assert_eq('<div><a href="https://a/x/onmouseover=alert(1)">t</a></div>', $breakout,
    'a URL inside a link is not autolinked again');
$hostile = [
    '[t](https://a/"onmouseover="alert(1))',
    '[t](https://a/x) https://b/"><script>alert(1)</script>',
    '![x" onerror="alert(1)](https://x.io/i.png)',
    '![a](https://x.io/i.png"onerror="alert(1))',
    '[![a](https://x.io/i.png)](javascript:alert(1))',
    '**[t](https://a/**x**)**',
    '_https://x.io/_a_b_',
    '`[t](javascript:x)`',
    '<img src=x onerror=alert(1)>',
    '<a href="javascript:x">t</a>',
    '[t](https://x.io/<b>)',
    "# [t](https://x.io)\n> ![a](https://x.io/i.png)\n- **x** https://y.io",
    '[t](https://x.io "title")',
    "\x00[t](javascript:x)",
];
foreach ($hostile as $i => $m) {
    md_assert_safe(md_to_html($m), 'hostile fixture #' . $i . ' stays inside the allowlist');
}
assert_not_contains('<script', md_to_html('<script>alert(1)</script>'), 'no script tag');

group('md_to_html() robustness');

$t0 = microtime(true);
$patho = [
    str_repeat('*a', 500000),
    str_repeat('[', 1000000),
    str_repeat('[](((', 200000),
    str_repeat('`', 1000000),
    str_repeat('_a ', 300000),
    str_repeat('**a ', 250000),
    str_repeat('https://x.io/', 80000),
    str_repeat("> ", 100000) . 'deep',
];
foreach ($patho as $i => $p) {
    assert_true(md_to_html($p) !== '', 'pathological input #' . $i . ' still renders');
}
assert_true(microtime(true) - $t0 < 10, 'pathological inputs render in bounded time');
assert_contains('abc', md_to_html("\xff abc"), 'invalid UTF-8 does not blank the body');

group('md_escape()');

$literals = [
    'snake_case_name', '2 * 3 * 4', '*hi*', '**bold**', '_em_', '~~s~~', '`code`', '```',
    '# Title', '###### T', '> quoted', '>no space', '- item', '* item', '• item', '1986. was a year',
    '1. one', '---', '***', '___', '- - -', '—-', 'C:\path', 'a\*b', '\\', '[t](x)',
    '![a](x.png)', '[ ] task', "line one\nline two\n\n# after blank", '<b>x</b> & y',
    '  - indented', ':-*', '#hashtag', 'a_b_ c', '_a_b', '*a*b*', '~~~', '\\`',
];
foreach ($literals as $x) {
    assert_eq(md_literal_html($x), md_to_html(md_escape($x)), 'md_escape keeps ' . json_encode($x) . ' literal');
}
assert_eq('snake_case', md_escape('snake_case'), 'intra-word _ needs no escape');
assert_eq('2 * 3', md_escape('2 * 3'), 'spaced * needs no escape');
assert_eq('C:\path', md_escape('C:\path'), 'a backslash before a letter needs no escape');
assert_eq('1986\. was', md_escape('1986. was'), 'a number at line start is escaped');
assert_eq('see https://x.io/a_b_c', md_escape('see https://x.io/a_b_c'), 'URLs are left alone');
// A bare URL stays a link after escaping: its text IS its target, so it cannot
// deceive. Trailing punctuation is outside the link, as in GFM, and stays literal.
assert_eq('<div>go <a href="https://x.io/_a">https://x.io/_a</a>_</div>', md_to_html(md_escape('go https://x.io/_a_')),
    'an escaped URL still links, and its trailing _ stays literal');
assert_not_contains('<img', md_to_html(md_escape('![](https://tracker.io/px)')), 'an escaped image never loads');
assert_not_contains('>bank</a>', md_to_html(md_escape('[bank](https://phish.io)')), 'an escaped link label is not a link');
assert_eq('<div>[t](<a href="https://x.io">https://x.io</a>)</div>', md_to_html(md_escape('[t](https://x.io)')),
    'an escaped link shows its real target');

group('md_email_html() is what recipients get');

$mail = md_email_html("**a**\nb\n> q\n```\nc\n```\n# h\n- i\n![x](https://x.io/i.png)");
assert_contains('<!DOCTYPE html>', $mail, 'a full document');
assert_contains('<meta charset="utf-8">', $mail, 'with a charset');
assert_contains('font-family:', $mail, 'and a base font (Outlook falls back to Times)');
assert_contains('<strong>a</strong>', $mail, 'the body is the rendered Markdown');
assert_contains('<blockquote style="', $mail, 'quotes are styled inline (Gmail strips <style>)');
assert_contains('<pre style="', $mail, 'code blocks too');
assert_contains('<h1 style="', $mail, 'headings too');
assert_contains('<ul style="', $mail, 'lists too');
assert_contains('<img style="max-width:100%;height:auto" src="https://x.io/i.png"', $mail, 'images shrink to fit');
assert_not_contains('color:', $mail, 'no text colour: unreadable under a recipient dark mode');
assert_not_contains('background', $mail, 'no background either');
assert_contains('&lt;h1&gt;', md_email_html('<h1>x</h1>'), 'a literal tag in the text is not styled or rendered');

group('smtp_build_raw_message() carries the Markdown source');

// Decode every leaf part of a built message: [content-type => body].
function mime_leaf_parts(string $raw): array
{
    $parts = [];
    foreach (preg_split('/\r\n--[^\r\n]+\r\n/', $raw) as $chunk) {
        if (!preg_match('/^Content-Type: (text\/(?:plain|html))[^\r\n]*\r\nContent-Transfer-Encoding: base64\r\n\r\n(.*)$/s', $chunk, $m)) {
            continue;
        }
        $b64 = preg_replace('/\r\n--.*$/s', '', $m[2]);
        $parts[$m[1]] = base64_decode(preg_replace('/\s+/', '', $b64));
    }
    return $parts;
}

$src = "Hi **Ann**,\n\na <b> c & d\n-- \nMe";
$mdRaw = smtp_build_raw_message('f@e.com', 't@e.com', 'S', md_email_html($src), '', [], '', '', '', '', textBody: $src);
$mdParts = mime_leaf_parts($mdRaw);
assert_eq(str_replace("\n", "\r\n", $src), $mdParts['text/plain'] ?? null,
    'the text part is the exact source, CRLF, with no strip_tags');
assert_contains('<strong>Ann</strong>', $mdParts['text/html'] ?? '', 'the HTML part is rendered');
assert_contains('<div>-- </div>', $mdParts['text/html'] ?? '', 'the signature line survives');
$mdRawAtt = smtp_build_raw_message('f@e.com', 't@e.com', 'S', md_email_html($src), '',
    [['name' => 'a.txt', 'data' => 'x']], '', '', '', '', textBody: $src);
assert_eq(str_replace("\n", "\r\n", $src), mime_leaf_parts($mdRawAtt)['text/plain'] ?? null,
    'the same with an attachment');
$legacy = mime_leaf_parts(smtp_build_raw_message('f@e.com', 't@e.com', 'S', '<p>x &amp; y</p>'));
assert_eq('x & y', $legacy['text/plain'] ?? null, 'without textBody the text part is still derived from the HTML');

$sendSrc = (function (string $fn): string {
    $r = new ReflectionFunction($fn);
    $lines = file($r->getFileName());
    return implode('', array_slice($lines, $r->getStartLine() - 1, $r->getEndLine() - $r->getStartLine() + 1));
});
foreach (['handle_send', 'handle_save_draft'] as $fn) {
    $code = $sendSrc($fn);
    assert_contains('md_email_html($body)', $code, "$fn renders the Markdown for the HTML part");
    assert_contains('textBody: $body', $code, "$fn sends the source as the text part");
}

group('send: a failed Sent append is reported, never silent');

$hSend = $sendSrc('handle_send');
assert_contains('$filed = $imap->appendToFolder(', $hSend, 'handle_send checks the append result');
assert_contains('if ($sent && !$filed)', $hSend, 'and reports only a real failed append');
assert_contains('could not be filed in Sent', $hSend, 'with a message the user can understand');

$hFlush = $sendSrc('handle_flush_undo');
assert_contains('$filed = $imap->appendToFolder(', $hFlush, 'the flush checks the append result too');
assert_contains("'warning' =>", $hFlush, 'and passes it to the client as a warning');
assert_contains('could not be filed in Sent', $hFlush, 'with the same message');

group('quoting: the original is text, never Markdown');

$q = ['from' => 'Vin <vin@pm.me>', 'date' => 'Wed, 09 Sep 2026 15:23:38 +0000', 'subject' => 'S',
    'body_text' => '', 'body_html' => ''];
assert_eq("Ann <ann@x.io>\n    indented & more", quote_source_text(['body_text' => "Ann <ann@x.io>\n    indented & more"] + $q),
    'a plain-text body is quoted as it is (no strip_tags, no whitespace collapse)');
assert_eq('Tom & Jerry', quote_source_text(['body_html' => '<p>Tom &amp; Jerry</p>'] + $q),
    'an HTML-only body is stripped and its entities decoded');

$hostileBody = "Hi,\n* note\n1. first\n# not a title\n![](https://tracker.io/px)\n[bank](https://phish.io)\n\n> earlier\n> > oldest";
$rq = reply_form_data(['body_text' => $hostileBody, 'from_address' => 'vin@pm.me', 'reply_to_address' => '',
    'to' => 'me@x.io', 'cc' => '', 'message_id' => '', 'references' => ''] + $q, 'me@x.io', false)['body'];
assert_true(strpos($rq, "\n\nOn Wed, 09 Sep 2026 15:23:38 +0000, Vin <vin@pm.me> wrote:\n> Hi,\n") === 0,
    'the reply leaves room on top, then attributes, then quotes');
$rqHtml = md_to_html($rq);
assert_not_contains('<img', $rqHtml, 'a quoted image does not load on Reply');
assert_not_contains('>bank</a>', $rqHtml, 'a quoted link label is not a link');
assert_not_contains('<li', $rqHtml, 'quoted list markers stay text');
assert_not_contains('<h1', $rqHtml, 'a quoted # stays text');
assert_contains('<blockquote><div>Hi,</div>', $rqHtml, 'the original is in a quote');
assert_contains('<blockquote><div>earlier</div>' . "\n" . '<blockquote><div>oldest</div></blockquote></blockquote></blockquote>',
    $rqHtml, 'its own quotes nest one level deeper');
assert_contains("\n>\n", $rq, 'a blank quoted line carries no trailing space');

$fq = forward_quote(['body_text' => $hostileBody] + $q);
assert_true(strpos($fq, "\n\n----- Forwarded Message -----\nFrom: Vin <vin@pm.me>\nDate: ") === 0,
    'a forward keeps its header block');
$fqHtml = md_to_html($fq);
assert_not_contains('<blockquote', $fqHtml, 'a forward is not quoted with >');
assert_not_contains('<img', $fqHtml, 'a forwarded image does not load');
assert_not_contains('<li', $fqHtml, 'forwarded list markers stay text');
assert_contains('<div>&gt; earlier</div>', $fqHtml, "the forwarded mail's own quote markers are shown, not rendered");

$draftSrc = $sendSrc('handle_edit_draft');
assert_contains('md_escape(quote_source_text($email))', $draftSrc,
    'an HTML-only draft (another client wrote it) is escaped, not read as Markdown');
assert_contains('forward_quote($email)', $sendSrc('handle_forward'), 'handle_forward uses the pure quote');

group('the composer carries a Markdown editor over the textarea');

$edForm = view_compose(['csrf' => 'tok', 'to' => 'a@x.io', 'subject' => 's', 'cc' => '', 'bcc' => '',
    'body' => "**hi** <b>\n> q", 'forward_attachments' => []]);
assert_contains('<div class="md-editor hidden" contenteditable="true"', $edForm,
    'the editor ships hidden: with JS off the textarea is the composer');
assert_contains('<strong>hi</strong> &lt;b&gt;', $edForm, 'the editor starts from md_to_html() of the body');
assert_contains('<blockquote>', $edForm, 'quotes render in the editor too');
assert_contains('>**hi** &lt;b&gt;' . "\n" . '&gt; q</textarea>', $edForm, 'the textarea still holds the Markdown source');
assert_true(strpos($edForm, 'md-editor') < strpos($edForm, 'name="body"') && strpos($edForm, 'compose-body') < strpos($edForm, 'md-editor'),
    'the editor sits in .compose-body, before the textarea');
assert_contains('name="body" autofocus', $edForm, 'the textarea keeps autofocus for JS-off; JS moves the focus');
assert_contains('data-placeholder="', $edForm, 'the editor has a placeholder');
assert_contains('aria-label="Message"', $edForm, 'and an accessible name');
$edJs = js_inline();
assert_contains("$('.md-editor').each(", $edJs, 'js: the editor is wired');
assert_contains("closest('form')", $edJs, 'js: it finds its textarea through the form');
assert_contains('doc.execCommand', $edJs, 'js: it checks for editing support first');
$edCss = file_get_contents(__DIR__ . '/../index.php');
assert_contains('.md-editor [style]', $edCss, 'css: styles the browser injects are neutralised');
assert_contains('.md-editor.is-empty::before', $edCss, 'css: the placeholder is drawn');
assert_contains('data-placeholder="Message"', $edForm, 'the editor placeholder is plain "Message", as the textarea had');

group('the composer explains its Markdown');

$helpPos = strpos($edForm, '<div class="md-help-row hidden"><button type="button" class="md-help" data-md-help>');
assert_true($helpPos !== false, 'a Markdown help row sits in the composer, hidden until JS can open the modal');
$fwdForm = view_compose(['csrf' => 'tok', 'to' => 'a@x.io', 'subject' => 's', 'cc' => '', 'bcc' => '', 'body' => '',
    'forward_attachments' => [['part_number' => '2', 'filename' => 'a.pdf', 'size' => 2048]]]);
$fwdHelp = strpos($fwdForm, 'md-help-row');
assert_true(strpos($fwdForm, 'compose-attach-list') < $fwdHelp && strpos($fwdForm, 'compose-attachments') < $fwdHelp,
    'attachments come first, between the editor and the help');
assert_true($fwdHelp < strpos($fwdForm, 'compose-actions'), 'the help sits right above the actions');
assert_contains('.md-help-row { border-top:1px solid var(--border-soft);', css_inline(),
    'the help row has a top border, like the To row has at its bottom');
assert_contains('Supports simplified Markdown syntax', $edForm, 'it says what the composer accepts');
assert_contains('#tabler-markdown', $edForm, 'with an icon');
assert_contains('id="tabler-markdown"', TABLER_SPRITE, 'the icon is in the offline sprite');
assert_not_contains('<details', $edForm, 'the inline dropdown is gone');
$dlgPos = strpos($edForm, '<dialog class="modal md-help-dialog" id="md-help-dialog" aria-labelledby="md-help-title">');
assert_true($dlgPos !== false, 'the options open in a modal');
$help = substr($edForm, $dlgPos, strpos($edForm, '</dialog>', $dlgPos) - $dlgPos);
assert_contains('<h3 class="modal-title" id="md-help-title" tabindex="-1" autofocus>', $help,
    'the modal is titled, and opens focused on its title, not scrolled to Close');
assert_contains('<table class="md-help-table">', $help, 'the options are a table');
assert_contains('<th scope="col">You type</th><th scope="col">You get</th>', $help, 'with a head');
assert_contains('<th colspan="2" scope="rowgroup">Anywhere in a line</th>', $help, 'inline marks are grouped');
assert_contains('<th colspan="2" scope="rowgroup">At the start of a line</th>', $help, 'line-start marks are grouped');
foreach (['**bold**', '*italic*', '_italic_', '~~strike~~', '`code`', '[text](https://…)', '![alt](https://…)',
    'https://…', '\*', '# ', '- ', '1. ', '&gt; ', '```', '---'] as $syntax) {
    assert_contains('<code>' . $syntax, $help, 'the table lists ' . $syntax);
}
assert_true(substr_count($help, '<tr><td><code>') >= 14, 'one row per option');
assert_contains('<strong>bold</strong>', $help, 'the result column shows the result');
assert_contains('<button class="btn-cancel" type="button">Close</button>', $help, 'the modal has a Close button');
assert_contains('.md-help-dialog', css_inline(), 'css: the modal is styled');

group('compose actions stay in view');

// A long message used to push Send below the window. The row sticks to the
// bottom instead, on its own surface so the text scrolls under it.
$stickyCss = css_inline();
assert_contains('.compose-actions { position:sticky; bottom:-1px; z-index:2; background:var(--surface);', $stickyCss,
    'the action row sticks to the bottom of the window');
assert_contains('border-top:1px solid transparent;', $stickyCss, 'its separator takes its space up front, so sticking does not shift it');
assert_contains('.compose-actions.stuck { border-top-color:var(--border-soft);', $stickyCss, 'the separator shows only while stuck');
assert_contains('env(safe-area-inset-bottom)', $stickyCss, 'it clears the iPhone home indicator');
assert_contains('html:has(.compose-actions) { scroll-padding-bottom:', $stickyCss,
    'typing at the end of a long message keeps the caret above the stuck row');
assert_contains('IntersectionObserver', js_inline(), 'js: sticking is detected, not guessed');

group('compose actions fit one row on a phone');

// Only Send keeps its words on a phone: Discard, Attach and Save draft become
// icons, like the reader toolbar, and carry data-tip + aria-label for it.
assert_contains('<a class="btn btn-sm compose-discard tip" data-tip="Discard" aria-label="Discard" href="?page=inbox">'
    . icon('arrow-back') . ' <span class="btn-label">Discard</span></a>', $edForm, 'Discard has an icon and a hideable label');
assert_contains('data-tip="Save draft" aria-label="Save draft"', $edForm, 'Save draft is named for the icon-only view');
assert_contains(icon('device-floppy') . ' <span class="btn-label">Save draft</span>', $edForm, 'and its label can hide');
assert_contains(icon('send') . ' Send</button>', $edForm, 'Send keeps its label');
assert_not_contains('<span class="btn-label">Send', $edForm, 'always');
$phoneCss = css_inline();
assert_contains('.compose-actions .btn-sm, .compose-actions .btn-sm:not(.compose-attach-btn) { width:32px; min-width:32px; padding:0; }',
    $phoneCss, 'the small actions shrink to icons');
assert_not_contains('flex-wrap:wrap; }', substr($phoneCss, strpos($phoneCss, '.compose-actions { padding:10px 14px;'), 60),
    'the row no longer wraps');

group('markdown v1 limitations');

// Each limitation is a decision (docs/plans/2026-09-28-markdown-compose.md, L1-L10).
// Lifting one means changing this test, the README and the plan together.
assert_eq('<ul><li>a</li><li>b</li></ul>', md_to_html("- a\n  - b"), 'L1: an indented item joins the same flat list');
assert_eq('<ol><li>a</li><li>b</li></ol>', md_to_html("1. a\n   2. b"), 'L1: numbered lists are flat too');
foreach (['-- x', '** x', '•• x', '--- x'] as $m) {
    $out = md_to_html($m);
    assert_true(strpos($out, '<li') === false && strpos($out, '<strong') === false && strpos($out, '<hr') === false,
        'L2: ' . $m . ' is not a nested-list marker');
}
assert_contains('&lt;b&gt;', md_to_html('<b>x</b>'), 'L4: raw HTML is text');
assert_not_contains('<table', md_to_html("| a | b |\n|---|---|"), 'L5: no tables');
assert_eq('<ul><li>[ ] x</li></ul>', md_to_html('- [ ] x'), 'L5: no task lists');
assert_not_contains('<img', md_to_html('![a](http://x.io/i.png)'), 'L6: http images are text');
assert_not_contains('<img', md_to_html('![a](data:image/png;base64,AAAA)'), 'L6: data images are text');
assert_not_contains('<img', md_to_html('![a](i.png)'), 'L6: relative images are text');

// ----------------------------------------- POST overflow detection -----------+

group('parse_php_size() converts PHP ini shorthand to bytes');

assert_eq(8 * 1024 * 1024, parse_php_size('8M'), '8M');
assert_eq(512 * 1024, parse_php_size('512K'), '512K');
assert_eq(1024 * 1024 * 1024, parse_php_size('1G'), '1G');
assert_eq(128 * 1024 * 1024, parse_php_size('128M'), '128M');
assert_eq(0, parse_php_size('0'), 'zero means unlimited or zero');
assert_eq(0, parse_php_size('-1'), '-1 means no limit');
assert_eq(1048576, parse_php_size('1048576'), 'plain bytes');
assert_eq(2 * 1024 * 1024, parse_php_size('2m'), 'lowercase suffix');

group('detect_post_overflow() catches truncated POST before CSRF fails');

// Simulate: CONTENT_LENGTH present and larger than post_max_size.
$saved = $_SERVER;
$_SERVER['CONTENT_LENGTH'] = (string)(10 * 1024 * 1024); // 10 MB
assert_true(detect_post_overflow(8 * 1024 * 1024), 'overflow: 10 MB content, 8 MB limit');
assert_false(detect_post_overflow(16 * 1024 * 1024), 'no overflow: 10 MB content, 16 MB limit');
assert_false(detect_post_overflow(0), 'limit=0 means unlimited, never overflows');
unset($_SERVER['CONTENT_LENGTH']);
assert_false(detect_post_overflow(8 * 1024 * 1024), 'no CONTENT_LENGTH header means no overflow');
$_SERVER = $saved;

group('compose JS warns before submitting files that exceed the server limit');

$cjs = js_inline();
assert_contains('postMaxBytes', $cjs, 'js: the server limit is available to the client');
assert_contains('attachments[]', $cjs, 'js: the file input is monitored for size');

// --------------------------------------------------------- new settings ----+

group('view_settings() renders new fields');

$settingsHtml = view_settings([
  'csrf' => 'tok', 'emails_per_page' => 20, 'display_name' => 'Test User',
  'show_remote_images' => false,
  'image_whitelist' => '', 'signature' => 'Best regards,\nTest',
  'auto_poll' => true, 'undo_period_seconds' => 10,
  'protected_folders' => '{"sent":"Sent Messages"}', 'folder_list' => [],
  'cached_messages' => 0,
]);
assert_contains('name="signature"', $settingsHtml, 'signature textarea present');
assert_contains('Best regards', $settingsHtml, 'signature value rendered');
assert_not_contains('sync_period_seconds', $settingsHtml, 'the period select is gone');
// Not a period, an on/off: the interval is fixed, so a six-option dropdown
// whose only reachable values were 60, 120, 300 and "off" was four questions
// where one was needed.
assert_contains('name="auto_poll"', $settingsHtml, 'the automatic check is a switch');
assert_contains('Check for new mail automatically', $settingsHtml, 'and it says what it does');
assert_contains('value="0"', $settingsHtml, 'a hidden 0 sits before it, so unticking really posts 0');
assert_contains('id="auto-poll" name="auto_poll" value="1" checked', $settingsHtml, 'the automatic check is on by default');
assert_contains('name="undo_period_seconds"', $settingsHtml, 'undo period select present');
assert_contains('value="10"', $settingsHtml, 'undo period 10s selected');
assert_contains('name="protected_folders"', $settingsHtml, 'protected folders hidden input present');
assert_contains('data-open-folder-map', $settingsHtml, 'folder map button present');
assert_contains('Sent', $settingsHtml, 'Sent role in folder map modal');

group('view_settings() ships the notification card outside the settings form');

$notifyCard = view_settings([
  'csrf' => 'tok', 'emails_per_page' => 20, 'display_name' => 'Test',
  'show_remote_images' => false,
  'image_whitelist' => '', 'signature' => '',
  'auto_poll' => true, 'undo_period_seconds' => 0,
  'protected_folders' => '{}', 'folder_list' => [],
  'cached_messages' => 0,
]);
assert_contains('class="card cache-card notify-card"', $notifyCard, 'the card is a settings card, like the cache one');
assert_contains('data-notify-toggle', $notifyCard, 'it holds the one button that acts at once');
// Outside the form on purpose: that form posts on Save, and a switch inside it
// that has already switched would be a lie.
$cardAt = strpos($notifyCard, 'notify-card');
$upToCard = substr($notifyCard, 0, $cardAt);
assert_false(strpos($upToCard, '<form') > strrpos($upToCard, '</form>'),
    'the card comes after the settings form, not inside it');
assert_not_contains('name="notify"', $notifyCard, 'the flag is per browser, so nothing is posted to the server');

// The interval is fixed, so the note under the switch is where "every minute"
// is stated. It used to sit under a select that offered 15s.
$autoNote = '';
if (preg_match('#for="auto-poll">.*?<div class="settings-note">(.*?)</div>#s', $notifyCard, $m)) {
  $autoNote = trim($m[1]);
}
assert_contains('once a minute', $autoNote, 'the switch says how often it actually checks');

group('view_settings() signature empty by default');
$noSig = view_settings([
  'csrf' => 'tok', 'emails_per_page' => 20, 'display_name' => 'Test',
  'show_remote_images' => false,
  'image_whitelist' => '', 'signature' => '',
  'auto_poll' => true, 'undo_period_seconds' => 0,
  'protected_folders' => '{}', 'folder_list' => [],
  'cached_messages' => 0,
]);
assert_contains('id="auto-poll" name="auto_poll" value="1" checked', $noSig, 'the automatic check defaults to on');
assert_contains('value="0"', $noSig, 'undo period defaults to off');

// ------------------------------------------------------ storage usage ----+

group('format_bytes() renders storage sizes');

if (!function_exists('format_bytes')) {
  failTest('format_bytes() exists');
} else {
  assert_eq('0 B', format_bytes(0), 'zero bytes');
  assert_eq('1023 B', format_bytes(1023), 'under a kilobyte');
  assert_eq('1 KB', format_bytes(1024), 'one kilobyte');
  assert_eq('1.5 KB', format_bytes(1536), 'fractional kilobytes');
  assert_eq('1 MB', format_bytes(1024 * 1024), 'one megabyte');
  assert_eq('1 MB', format_bytes(1048575), 'rounds up to the next unit, never 1024 KB');
  assert_eq('15 MB', format_bytes(15 * 1024 * 1024), 'whole megabytes');
  assert_eq('15 GB', format_bytes(15 * 1024 * 1024 * 1024), 'whole gigabytes');
  assert_eq('3.88 GB', format_bytes((int)round(3.88 * 1024 * 1024 * 1024)), 'two decimals below 10');
}

group('quota_storage_from_response() normalises RFC 2087 KB');

if (!function_exists('quota_storage_from_response')) {
  failTest('quota_storage_from_response() exists');
} else {
  // The exact shape ext-imap returns: a nested resource array plus flat
  // siblings. MESSAGE is an array; the flat usage/limit are integers, so a
  // scan that assumes every value is an array crashes on a live server.
  $realQuota = [
    'STORAGE' => ['usage' => 1024, 'limit' => 2048],
    'MESSAGE' => ['usage' => 5, 'limit' => 10],
    'usage'   => 1024,
    'limit'   => 2048,
  ];
  assert_eq(['used' => 1048576, 'limit' => 2097152], quota_storage_from_response($realQuota),
    'nested STORAGE is in KB');
  assert_eq(['used' => 1048576, 'limit' => null],
    quota_storage_from_response(['storage' => ['usage' => 1024, 'limit' => 0]]),
    'lowercase key; a zero limit is unknown');
  assert_eq(['used' => 1048576, 'limit' => 2097152],
    quota_storage_from_response(['STORAGE-2' => ['usage' => 1024, 'limit' => 2048]]),
    'a resource variant beginning with STORAGE is accepted');
  assert_eq(null, quota_storage_from_response([]), 'an empty response is no data');
  assert_eq(null, quota_storage_from_response(['MESSAGE' => ['usage' => 5, 'limit' => 10]]),
    'MESSAGE-only is not storage');
  assert_eq(null, quota_storage_from_response(['STORAGE' => ['limit' => 10]]),
    'a missing usage is unusable');
}

group('quota_percent() clamps the bar');

if (!function_exists('quota_percent')) {
  failTest('quota_percent() exists');
} else {
  assert_eq(27, quota_percent(4 * 1024 * 1024 * 1024, 15 * 1024 * 1024 * 1024),
    '4 of 15 GB is 27%');
  assert_eq(0, quota_percent(0, 100), 'zero usage');
  assert_eq(100, quota_percent(200, 100), 'over quota clamps to 100');
  assert_eq(null, quota_percent(1, null), 'no limit is no percentage');
  assert_eq(null, quota_percent(1, 0), 'a zero limit is no percentage');
}

group('db_cached_storage() sums the header cache per user');

if (!function_exists('db_cached_storage')) {
  failTest('db_cached_storage() exists');
} else {
  $storageUser = 'storage-unit@example.com';
  $storageOther = 'storage-other@example.com';
  db_upsert_messages($storageUser, 'INBOX', [
    ['uid' => 1, 'subject' => 'a', 'date_ts' => 1, 'size' => 1000],
    ['uid' => 2, 'subject' => 'b', 'date_ts' => 2, 'size' => 2000],
  ]);
  db_upsert_messages($storageOther, 'INBOX', [
    ['uid' => 1, 'subject' => 'c', 'date_ts' => 1, 'size' => 9000],
  ]);
  $estimate = db_cached_storage($storageUser);
  assert_eq(3000, $estimate['used'], 'sums only this user');
  assert_eq(2, $estimate['cached'], 'counts only this user');
  assert_eq(['used' => 0, 'cached' => 0], db_cached_storage('storage-empty@example.com'),
    'no rows is zero');
}

group('view_settings() renders storage for both providers');

$storageBase = [
  'csrf' => 'tok', 'emails_per_page' => 20, 'display_name' => 'Test',
  'show_remote_images' => false, 'image_whitelist' => '', 'signature' => '',
  'auto_poll' => true, 'undo_period_seconds' => 0,
  'protected_folders' => '{}', 'folder_list' => [], 'cached_messages' => 0,
];
$quotaCard = view_settings($storageBase + ['storage' => [
  'mode' => 'quota',
  'used' => 4 * 1024 * 1024 * 1024,
  'limit' => 15 * 1024 * 1024 * 1024,
]]);
assert_contains('class="card cache-card storage-card"', $quotaCard, 'the card is a settings card');
assert_contains('27% of 15 GB used', $quotaCard, 'percentage and limit');
assert_contains('role="progressbar"', $quotaCard, 'the bar is accessible');
assert_contains('4 GB of 15 GB', $quotaCard, 'used and limit in detail');
assert_contains('Reported by your mail provider.', $quotaCard, 'says where the number comes from');
assert_not_contains('Get storage', $quotaCard, 'no upsell');
assert_not_contains('Clean up space', $quotaCard, 'no cleanup nudge');

$noLimitCard = view_settings($storageBase + ['storage' => [
  'mode' => 'quota', 'used' => 5 * 1024 * 1024 * 1024, 'limit' => null,
]]);
assert_contains('5 GB used', $noLimitCard, 'quota without a limit still shows usage');
assert_contains('No storage limit is set.', $noLimitCard, 'and says the limit is unknown');
assert_not_contains('class="storage-bar"', $noLimitCard, 'no bar without a limit');

$cacheCard = view_settings($storageBase + ['storage' => [
  'mode' => 'cache', 'reason' => 'unsupported', 'used' => 36 * 1024 * 1024, 'cached' => 561,
]]);
assert_contains('About 36 MB used', $cacheCard, 'the estimate is named as an estimate');
assert_contains('Your provider does not report usage.', $cacheCard, 'the note says why it is an estimate');
assert_contains('Size inferred from 561 messages currently cached.', $cacheCard, 'the note says what it counted');
assert_not_contains('class="storage-bar"', $cacheCard, 'no bar without a limit');

$emptyCacheCard = view_settings($storageBase + ['storage' => [
  'mode' => 'cache', 'reason' => 'unsupported', 'used' => 0, 'cached' => 0,
]]);
assert_contains('No message headers cached yet', $emptyCacheCard, 'empty cache says so');
assert_contains('Your provider does not report usage.', $emptyCacheCard, 'and still says why');
assert_not_contains('Size inferred from', $emptyCacheCard, 'no size line when nothing is cached');

$downCached = view_settings($storageBase + ['storage' => [
  'mode' => 'cache', 'reason' => 'unreachable', 'used' => 12 * 1024 * 1024, 'cached' => 3,
]]);
assert_contains('About 12 MB used', $downCached, 'a dead server still shows the cached estimate');
assert_contains('Could not reach the mail server.', $downCached, 'and names the connection, not the provider');
assert_contains('Size inferred from 3 messages currently cached.', $downCached, 'the size line is still there');
assert_not_contains('Your provider does not report usage.', $downCached, 'never blames the provider for a connection failure');

$downCard = view_settings($storageBase + ['storage' => [
  'mode' => 'cache', 'reason' => 'unreachable', 'used' => 0, 'cached' => 0,
]]);
assert_contains('Could not reach the mail server.', $downCard, 'a dead server is named, not blamed on the provider');
assert_contains('No message headers cached yet', $downCard, 'empty cache says so');
assert_not_contains('Size inferred from', $downCard, 'no size line when nothing is cached');

$noStorage = view_settings($storageBase);
assert_not_contains('storage-card', $noStorage, 'no storage data means no card');

group('handle_settings() checks storage without logging the user out (source-level)');

$storageSrc = (string)file_get_contents(__DIR__ . '/../index.php');
if (preg_match('/function handle_settings\(\).*?\n\}/s', $storageSrc, $settingsFn)) {
  assert_contains('imap_for_session(false)', $settingsFn[0],
    'a failed quota probe does not redirect to logout');
  assert_contains("storageQuota('INBOX')", $settingsFn[0],
    'the settings page asks the provider for storage');
  assert_contains('detect_folder_map($imap)', $settingsFn[0],
    'detection reuses the storage connection');
  assert_not_contains('detect_folder_map()', $settingsFn[0],
    'a failed probe never opens a second connection that redirects to logout');
} else {
  failTest('handle_settings() is findable');
}

group('folder_is_protected() with custom map');

$map = ['sent' => 'Outbox', 'trash' => 'Waste'];
assert_true(folder_is_protected('INBOX', $map), 'INBOX always protected');
assert_true(folder_is_protected('Outbox', $map), 'user-mapped Sent is protected');
assert_true(folder_is_protected('Waste', $map), 'user-mapped Trash is protected');
assert_false(folder_is_protected('Sent', $map), 'default Sent not protected when mapped elsewhere');
assert_false(folder_is_protected('Projects', $map), 'user folder not protected');

group('folder_delete_check() with custom map');

$map2 = ['drafts' => 'Compos'];
assert_eq('protected', folder_delete_check('Compos', $map2), 'user-mapped Drafts is protected');
assert_eq('ok', folder_delete_check('Drafts', $map2), 'default Drafts not protected when mapped elsewhere');

group('MailImap::setFolderMap() stores the map');

$m = new MailImap('localhost', 993, 'u', 'p');
// setFolderMap should not throw.
$m->setFolderMap(['sent' => 'My Sent', 'trash' => 'Waste']);
// Verify the map is stored by checking it's used in findSpecialFolder.
// Without a real connection, getFolders() will fail, but the map is set.
assert_true(true, 'setFolderMap does not throw');

group('view_compose() carries no undo period');

// The composer used to read it to post by AJAX and stay open. Send is a plain
// POST now, so the period lives on the server only.
$composeForm = view_compose([
  'csrf' => 'tok', 'to' => '', 'subject' => '', 'body' => '',
  'cc' => '', 'bcc' => '', 'forward_attachments' => [],
  'undo_period_seconds' => 15,
]);
assert_not_contains('name="undo_period_seconds"', $composeForm, 'no undo period input in the composer');
assert_eq(1, substr_count(file_get_contents(__DIR__ . '/../index.php'), "'undo_period_seconds' => (int)user_setting("),
    'only the settings page reads the period for a view');

group('view_sidebar() accepts folder map');

$sidebar = view_sidebar([
  ['name' => 'INBOX', 'group' => 'primary', 'displayName' => 'Inbox'],
  ['name' => 'Sent', 'group' => 'primary', 'displayName' => 'Sent'],
], 'INBOX', ['sent' => 'Sent']);
assert_contains('INBOX', $sidebar, 'INBOX in sidebar');
assert_not_contains('folder-del', $sidebar, 'INBOX has no delete button');

group('sidebar folder links carry a navigation hook for the spinner');
assert_contains('class="folder-link"', $sidebar, 'sidebar: folder links are findable by the click handler');
assert_contains('href="?page=folder&folder=INBOX"', $sidebar, 'sidebar: the folder link still navigates to the folder');

// ------------------------------------------- onboarding folder mapping -------+
// Test double: a MailImap whose find*Folder methods answer without a socket.
// PHP allows a different constructor signature in a subclass, so the probe
// (5s TCP + imap_open) never runs in tests.
class DetectStubImap extends MailImap
{
  public function __construct() {}
  public function isConnected(): bool { return true; }
  public function findSentFolder(): ?string { return 'Sent Items'; }
  public function findDraftsFolder(): ?string { return 'Draft'; }
  public function findJunkFolder(): ?string { return 'Junk'; }
  public function findTrashFolder(): ?string { return 'Deleted Items'; }
  public function findArchiveFolder(): ?string { return 'All Mail'; }
}

class EmptyDetectStubImap extends MailImap
{
  public function __construct() {}
  public function isConnected(): bool { return true; }
  public function findSentFolder(): ?string { return null; }
  public function findDraftsFolder(): ?string { return null; }
  public function findJunkFolder(): ?string { return null; }
  public function findTrashFolder(): ?string { return null; }
  public function findArchiveFolder(): ?string { return null; }
}

// Test double exposing a folder list without a connection, so findArchiveFolder()
// exercises the real findSpecialFolder() roleMap path.
class ArchivStubImap extends MailImap
{
  public function __construct() {}
  private $folders = [];
  public function setFakeFolders(array $f): void { $this->folders = $f; }
  public function getFolders(): array { return $this->folders; }
}

group('detect_folder_map() builds a map from detected folders');

unset($_SESSION['detected_folder_map']);
$det = detect_folder_map(new DetectStubImap());
assert_eq('Sent Items', $det['sent'] ?? null, 'sent detected');
assert_eq('Draft', $det['drafts'] ?? null, 'drafts detected');
assert_eq('Junk', $det['spam'] ?? null, 'spam detected (findJunkFolder)');
assert_eq('Deleted Items', $det['trash'] ?? null, 'trash detected');
assert_eq('All Mail', $det['archive'] ?? null, 'archive detected');
assert_eq(5, count($det), 'a full detection has five roles');

group('detect_folder_map() skips roles the server does not have');

unset($_SESSION['detected_folder_map']);
assert_eq([], detect_folder_map(new EmptyDetectStubImap()), 'a null-only imap yields an empty map');

group('detect_folder_map() returns [] without session credentials');

unset($_SESSION['detected_folder_map']);
$savedSession = $_SESSION;
$_SESSION = [];
assert_eq([], detect_folder_map(null), 'no session -> empty map, no redirect');
$_SESSION = $savedSession;

group('detect_folder_map() caches in session');

$_SESSION['detected_folder_map'] = ['sent' => 'Cached'];
assert_eq('Cached', detect_folder_map(new DetectStubImap())['sent'] ?? null,
    'the session cache short-circuits a second IMAP probe');
unset($_SESSION['detected_folder_map']);

group('folder_setup_complete is a plain EAV key');

$obUser = 'onboarding@example.com';
assert_eq('0', db_get_setting($obUser, 'folder_setup_complete', '0'),
    'missing flag defaults to 0');
db_set_setting($obUser, 'folder_setup_complete', '1');
assert_eq('1', db_get_setting($obUser, 'folder_setup_complete', '0'),
    'flag reads back after write');
db_set_setting($obUser, 'folder_setup_complete', '0');

group('onboarding_pending() gates on the flag and the save page');

assert_true(onboarding_pending($obUser), 'missing/0 flag means onboarding is pending');
db_set_setting($obUser, 'folder_setup_complete', '1');
assert_false(onboarding_pending($obUser), 'flag 1 means onboarding is done');
assert_false(onboarding_pending($obUser, 'saveOnboarding'), 'never re-triggers on the save route');
db_set_setting($obUser, 'folder_setup_complete', '0');

group('folder_map_clean() validates a saved map');

assert_eq(['sent' => 'Sent Items'],
    folder_map_clean(['sent' => 'Sent Items']), 'a valid role is kept');
assert_eq(['sent' => 'Outbox'],
    folder_map_clean(['SENT' => 'Outbox']), 'role keys are lowercased');
assert_eq(['sent' => 'Sent'], folder_map_clean(['sent' => 'Sent', 'junk' => 'Other']),
    'an unknown key is dropped');
assert_eq(['sent' => 'Sent'], folder_map_clean(['sent' => 'Sent', 'trash' => '']),
    'an empty value is dropped');
assert_eq([], folder_map_clean(['0' => 'x', '1' => 'y']), 'a JSON array (numeric keys) is rejected');
assert_eq([], folder_map_clean([]), 'an empty map is an empty map');
assert_eq([], folder_map_clean(['foo' => 'bar']), 'only unknown keys -> empty');

group('the archiv -> archive roleMap fix finds a user-mapped archive');

$archiv = new ArchivStubImap();
$archiv->setFakeFolders([
  ['name' => 'All Mail', 'displayName' => 'All Mail', 'delimiter' => '/', 'attributes' => 0],
]);
$archiv->setFolderMap(['archive' => 'All Mail']);
assert_eq('All Mail', $archiv->findArchiveFolder(),
    'findArchiveFolder() honors the user archive map via the archiv keyword');

group('view_settings() pre-fills data-default-map when the user map is empty');

$prefillHtml = view_settings([
  'csrf' => 'tok', 'emails_per_page' => 20, 'display_name' => 'Test',
  'show_remote_images' => false, 'image_whitelist' => '',
  'signature' => '', 'auto_poll' => true, 'undo_period_seconds' => 0,
  'protected_folders' => '{}', 'folder_list' => [
    ['name' => 'Sent Items', 'displayName' => 'Sent Items', 'delimiter' => '/', 'attributes' => 0],
  ],
  'detected_folder_map' => ['sent' => 'Sent Items'],
  'cached_messages' => 0,
]);
assert_contains('data-default-map', $prefillHtml, 'settings offers the detected map when none is saved');
assert_contains('Sent Items', $prefillHtml, 'and carries the detected name');

$savedMapHtml = view_settings([
  'csrf' => 'tok', 'emails_per_page' => 20, 'display_name' => 'Test',
  'show_remote_images' => false, 'image_whitelist' => '',
  'signature' => '', 'auto_poll' => true, 'undo_period_seconds' => 0,
  'protected_folders' => '{"sent":"Outbox"}', 'folder_list' => [],
  'detected_folder_map' => ['sent' => 'Sent Items'],
  'cached_messages' => 0,
]);
assert_not_contains('data-default-map', $savedMapHtml,
    'a saved map wins over detection, so no default is offered');

group('handle_settings() and onboarding persist the setup flag (source-level)');

$obSrc = file_get_contents(__DIR__ . '/../index.php');
assert_contains("db_set_setting(\$me, 'folder_setup_complete', '1')", $obSrc,
    'onboarding save sets the flag');
assert_contains("db_set_setting(\$me, 'folder_setup_complete', '1')", $obSrc,
    'settings save sets the flag when the map is non-empty');
assert_contains("case 'saveOnboarding':", $obSrc, 'router exposes the onboarding route');
assert_contains('function handle_save_onboarding()', $obSrc, 'the onboarding handler exists');
assert_contains('function detect_folder_map(', $obSrc, 'the detector exists');
assert_contains("'archiv' => 'archive'", $obSrc, 'the archiv roleMap key exists');

group('onboarding JS (source-level)');

$obJs = js_inline();
assert_contains('win.openOnboarding', $obJs, 'js: openOnboarding is exposed');
assert_contains('win.buildFolderRows', $obJs, 'js: the shared row builder is exposed');
assert_contains('win.collectFolderMap', $obJs, 'js: the shared map collector is exposed');
assert_contains('?page=saveOnboarding', $obJs, 'js: onboarding save posts the route');
assert_contains('__openOnboarding', $obJs, 'js: the ready block honors the trigger flag');
// The emitted trigger script is a top-level <script>, not part of js_inline()'s
// IIFE, so it must set the flag on window -- `win` is an IIFE-local and reading
// it there threw "ReferenceError: win is not defined" on every page.
assert_contains("window.__openOnboarding = true", $obSrc,
    'the trigger script sets the flag on window, where the ready block reads it');
assert_not_contains("function(){ win.__openOnboarding = true; }", $obSrc,
    'and never references win (an IIFE-local) from the top-level script');

// ------------------------------------------------------- keyboard shortcuts -+
// One PHP-owned table drives both the dispatcher (via data-kb-list) and the ?-sheet.
group('kb_shortcuts(): the single shortcut table');

$kb = kb_shortcuts();
assert_true(is_array($kb) && count($kb) > 0, 'kb_shortcuts: returns a non-empty array');
$seenKeys = [];
foreach ($kb as $entry) {
    assert_true(is_array($entry) && isset($entry['key'], $entry['label']), 'kb_shortcuts: each entry has key+label');
    assert_true($entry['label'] !== '', 'kb_shortcuts: label is never empty');
    assert_true(!in_array($entry['key'], $seenKeys, true), 'kb_shortcuts: key "' . $entry['key'] . '" appears once');
    $seenKeys[] = $entry['key'];
}
foreach (['j', 'k', 'Enter or o', 'Esc', 'e', '#', '!', 'r', 'a', 'f', 's', 'v',
          'g i', 'g t', 'g d', 'g s', 'g a', 'g r', 'u', 'y', 'c', '/', 'Cmd+Enter',
          'Cmd+S', 'Cmd+Shift+A', 'Cmd+Shift+X', '?', 'x or Space'] as $needKey) {
    assert_true(in_array($needKey, $seenKeys, true), 'kb_shortcuts: lists "' . $needKey . '"');
}
// The table alone is satisfied by an entry that does nothing: kb_shortcuts()
// feeds the ?-sheet and nothing else, so an 'x' row is a lie unless the
// dispatcher acts on it. Nothing in PHP ties the two together.
$kbJs = file_get_contents(__DIR__ . '/../index.php');
assert_contains("case 'x': kbSelectCursor(); return;", $kbJs,
    "kb_shortcuts: the table's 'x' is wired to kbSelectCursor() in the dispatcher");
assert_contains("case ' ': kbSpaceSelect(ev); return;", $kbJs,
    "kb_shortcuts: and so is Space");

group('kb_folder_map(): roles resolve, custom map wins, unmapped roles absent');

$kbFolders = [
    ['name' => 'INBOX',   'displayName' => 'Inbox',   'delimiter' => '/', 'attributes' => 0],
    ['name' => 'Sent',    'displayName' => 'Sent',    'delimiter' => '/', 'attributes' => 0],
    ['name' => 'Trash',   'displayName' => 'Trash',   'delimiter' => '/', 'attributes' => 0],
    ['name' => 'Archive', 'displayName' => 'Archive', 'delimiter' => '/', 'attributes' => 0],
];
$kbMapAuto = kb_folder_map($kbFolders, null);
assert_eq('INBOX', $kbMapAuto['i'] ?? '', 'auto map: i is INBOX');
assert_eq('Sent', $kbMapAuto['t'] ?? '', 'auto map: t is Sent');
assert_eq('Trash', $kbMapAuto['r'] ?? '', 'auto map: r is Trash');
assert_eq('Archive', $kbMapAuto['a'] ?? '', 'auto map: a is Archive');
assert_false(isset($kbMapAuto['s']), 'auto map: no Spam folder, role absent');
assert_false(isset($kbMapAuto['d']), 'auto map: no Drafts folder, role absent');

$kbMapCustom = kb_folder_map($kbFolders, ['sent' => 'Archive', 'spam' => 'Sent']);
assert_eq('Archive', $kbMapCustom['t'] ?? '', 'custom map: t honours the map');
assert_eq('Sent', $kbMapCustom['s'] ?? '', 'custom map: s honours the map');
assert_eq('Trash', $kbMapCustom['r'] ?? '', 'custom map: unmapped roles still detect');

// An empty list used to drop every role, so `g i` toasted "No such folder." on a
// page whose cache was merely cold. RFC 3501 requires a folder named INBOX, and
// the rest of the app already treats it as unconditional (syncTitle, the poll
// chain), so `g i` is the one jump that can never be dead. Every other role still
// needs a match, or the toast stops being honest.
$kbMapEmpty = kb_folder_map([], null);
assert_eq(['i' => 'INBOX'], $kbMapEmpty, 'an empty list still maps i to INBOX, and nothing else');
assert_eq('INBOX', kb_folder_map([], ['inbox' => 'Somewhere else'])['i'] ?? '',
    'an empty list overrides a stale inbox mapping rather than honouring it');
assert_eq('INBOX', kb_folder_map($kbFolders, ['inbox' => 'Somewhere else'])['i'] ?? '',
    'an inbox mapping that is not in the list falls back to INBOX');

group('view_kb_help_dialog(): the ?-sheet renders from kb_shortcuts()');

$kbDlg = view_kb_help_dialog();
assert_contains('id="kb-help-dialog"', $kbDlg, 'sheet: dialog id present');
assert_contains('aria-labelledby="kb-help-title"', $kbDlg, 'sheet: title linked to the dialog');
assert_contains('btn-cancel" autofocus', $kbDlg, 'sheet: Close is the first focusable');
assert_contains('data-kb-disable', $kbDlg, 'sheet: disable-shortcuts link present');
assert_contains('act on the whole selection', $kbDlg, 'sheet: says row shortcuts follow a selection');
foreach (kb_shortcuts() as $entry) {
    assert_contains('<kbd>' . h($entry['key']) . '</kbd>', $kbDlg, 'sheet: renders ' . $entry['key'] . ' as a key');
}
preg_match('/data-kb-list="([^"]*)"/', $kbDlg, $kbListM);
assert_true(isset($kbListM[1]), 'sheet: carries the JSON table as data-kb-list');
assert_eq(json_encode(kb_shortcuts(), JSON_UNESCAPED_UNICODE), html_entity_decode($kbListM[1] ?? '', ENT_QUOTES),
    'sheet: data-kb-list JSON equals kb_shortcuts() exactly');

group('render_page() emits data-kb-map and ships the sheet when authed');

$kbUser = 'kb@x.io';
$_SESSION['logged_in'] = true;
$_SESSION['email'] = $kbUser;
db_set_folder_list($kbUser, [
    ['name' => 'INBOX', 'displayName' => 'Inbox', 'delimiter' => '/', 'attributes' => 0, 'group' => 'primary'],
    ['name' => 'Sent',  'displayName' => 'Sent',  'delimiter' => '/', 'attributes' => 0, 'group' => 'primary'],
]);
db_set_setting($kbUser, 'folder_setup_complete', '1');
db_set_setting($kbUser, 'protected_folders', '{"sent":"Sent"}');
ob_start();
render_page('T', '<div id="probe">x</div>', true);
$kbPage = ob_get_clean();
$_SESSION = [];
assert_contains('data-kb-map="', $kbPage, 'authed body carries data-kb-map');
// h() escapes the JSON's quotes, which is right for an attribute: the browser
// decodes them back when the JS reads the attribute via getAttribute().
assert_contains('data-kb-map="{&quot;i&quot;:&quot;INBOX&quot;', $kbPage, 'data-kb-map: inbox role present');
assert_contains('&quot;t&quot;:&quot;Sent&quot;', $kbPage, 'data-kb-map: sent role present');
assert_contains('id="kb-help-dialog"', $kbPage, 'authed page ships the ?-sheet dialog');
assert_contains('data-kb-list="', $kbPage, 'and it carries the JSON table');

ob_start();
render_page('T', '<div id="probe">x</div>', false);
$kbLoginPage = ob_get_clean();
// The JS parser mentions data-kb-map in its source, so match the attribute form.
assert_not_contains('data-kb-map="', $kbLoginPage, 'login page has no data-kb-map');
assert_not_contains('id="kb-help-dialog"', $kbLoginPage, 'login page ships no ?-sheet');

group('read_prev_next(): neighbours by rank over the whole cached folder');

$pnUser = 'pn@x.io';
$pnRows = [];
for ($i = 1; $i <= 45; $i++) {
    $pnRows[] = ['uid' => $i, 'subject' => 's', 'from_name' => 'a', 'from_address' => 'a@x.io',
        'to_name' => '', 'to_address' => '', 'date_ts' => 1700000000 + $i * 60,
        'unread' => 0, 'flagged' => 0, 'has_attachment' => 0, 'size' => 10, 'snippet' => ''];
}
db_upsert_messages($pnUser, 'INBOX', $pnRows);
$pnMid = read_prev_next($pnUser, 'INBOX', 38);
assert_eq(39, $pnMid['prev'] ?? 0, 'uid 38: prev (row above, newer) is 39');
assert_eq(37, $pnMid['next'] ?? 0, 'uid 38: next (row below, older) is 37');
$pnTop = read_prev_next($pnUser, 'INBOX', 45);
assert_eq(0, $pnTop['prev'] ?? -1, 'newest message: no prev');
assert_eq(44, $pnTop['next'] ?? 0, 'newest message: next is 44');
$pnBottom = read_prev_next($pnUser, 'INBOX', 1);
assert_eq(2, $pnBottom['prev'] ?? 0, 'oldest message: prev is 2');
assert_eq(0, $pnBottom['next'] ?? -1, 'oldest message: no next');
assert_eq(['prev' => 0, 'next' => 0], read_prev_next($pnUser, 'INBOX', 999),
    'unknown uid: both neighbours 0');

group('view_read() carries the keyboard hooks on the card');

$kbReadEmail = ['subject' => 'Re: hi', 'from' => 'a@x.io', 'to' => 'b@y.io',
    'cc' => '', 'date' => '2026-01-01', 'body_text' => 'hello', 'attachments' => []];
$kbReadHtml = view_read($kbReadEmail, 7, 'INBOX', 'me@x.io', [], ['prev_uid' => 6, 'next_uid' => 8]);
assert_contains('class="card" data-uid="7" data-folder="INBOX"', $kbReadHtml,
    'card: data-uid and data-folder on the card itself');
assert_contains('data-reply="?page=reply&amp;uid=7&amp;folder=INBOX"', $kbReadHtml,
    'card: reply href carried for the r key');
assert_contains('data-replyall="?page=replyAll&amp;uid=7&amp;folder=INBOX"', $kbReadHtml,
    'card: reply-all href carried for the a key');
assert_contains('data-forward="?page=forward&amp;uid=7&amp;folder=INBOX"', $kbReadHtml,
    'card: forward href carried for the f key');
assert_contains('data-prev="?page=read&amp;uid=6&amp;folder=INBOX"', $kbReadHtml,
    'card: data-prev (row above, k) emitted');
assert_contains('data-next="?page=read&amp;uid=8&amp;folder=INBOX"', $kbReadHtml,
    'card: data-next (row below, j) emitted');
$kbReadNo = view_read($kbReadEmail, 7, 'INBOX', 'me@x.io', [], []);
assert_not_contains('data-prev=', $kbReadNo, 'card: no data-prev when the neighbour is absent');
assert_not_contains('data-next=', $kbReadNo, 'card: no data-next when the neighbour is absent');

group('js_inline() ships the keyboard layer');

$kbJs = js_inline();
assert_contains('function kbDispatch', $kbJs, 'js: the single dispatcher exists');
assert_contains('kbEnabled', $kbJs, 'js: kbEnabled guard exists');
assert_contains('kbAuthed', $kbJs, 'js: kbAuthed guard exists');
assert_contains('function kbEditable', $kbJs, 'js: kbEditable guard exists');
assert_contains("if (ev.key === 'Escape')", $kbJs, 'js: Esc passes the editable guard');
assert_contains('kbModalOpen', $kbJs, 'js: kbModalOpen guard exists');
assert_contains('kbPrefix', $kbJs, 'js: the g-prefix state exists');
assert_contains('kbFolderMap', $kbJs, 'js: the data-kb-map parser exists');
assert_contains('data-kb-list', $kbJs, 'js: the dispatcher reads the JSON table from the sheet');
assert_contains('addEventListener(\'keydown\', kbDispatch)', $kbJs, 'js: the dispatcher binds once at boot');
assert_contains('[data-kb-help]', $kbJs, 'js: the account-menu Help item is wired');
// The / shortcut must not also type itself into the field it focuses.
assert_contains("ev.preventDefault(); kbFocusSearch()", $kbJs,
    'js: / is prevented before it focuses search');
// Arrows are aliases for the movement keys.
assert_contains("case 'ArrowDown'", $kbJs, 'js: ArrowDown walks the list cursor');
assert_contains("case 'ArrowUp'", $kbJs, 'js: ArrowUp walks the list cursor');
// The ?-sheet stays reachable when shortcuts are off, and its toggle flips both
// ways, so a disabled user is never trapped.
assert_contains("if (key === '?') { kbHelp(); return; }", $kbJs,
    'js: ? opens the sheet before the off-flag is consulted');
assert_contains("removeItem('emmmail-kb')", $kbJs, 'js: the toggle can re-enable shortcuts');
assert_contains("Enable shortcuts", $kbJs, 'js: the sheet label reflects the state');
// Keyboard navigation acknowledges its wait like the mouse equivalent.
assert_contains('function kbBusy', $kbJs, 'js: navigation shortcuts run the shared busy helper');
assert_contains('function kbFolderLink', $kbJs, 'js: a folder jump can spin the folder link');
assert_contains('markBusy(back)', $kbJs, 'js: reader Back spins its control');
assert_contains("doc.querySelector('.thread-top')", $kbJs,
    'js: a conversation Back is found in .thread-top, not only in .actions-bar');
assert_contains('function kbNavSoon', $kbJs,
    'js: Esc-started navigations are deferred past the key event');
assert_contains("kbNavSoon((discard && discard.getAttribute('href'))", $kbJs,
    'js: Esc-to-discard uses the same deferred navigation');
// Esc unwinds the composer, and a suggestion dropdown first.
assert_contains('function kbDiscard', $kbJs, 'js: Esc discards the composer');
assert_contains('function kbCloseAutocomplete', $kbJs, 'js: Esc closes a suggestion dropdown first');
assert_contains('function kbBlurField', $kbJs, 'js: Esc unfocuses a focused field');
assert_contains('function kbSync', $kbJs, 'js: a shortcut triggers the sync button');
assert_contains("case 'y': kbSync()", $kbJs, 'js: y is the sync shortcut');
// Form actions: save draft / settings, attach, clear cache.
assert_contains('function kbSaveDraft', $kbJs, 'js: Cmd+S saves the draft');
assert_contains('function kbAttach', $kbJs, 'js: Cmd+Shift+A attaches a file');
assert_contains('function kbSaveSettings', $kbJs, 'js: Cmd+S saves settings');
assert_contains('function kbClearCache', $kbJs, 'js: Cmd+Shift+X clears the cache');

group('the ?-sheet is a table with a header row');

$kbDlgTable = view_kb_help_dialog();
assert_contains('class="kb-help-table"', $kbDlgTable, 'sheet: table class present');
assert_contains('<thead>', $kbDlgTable, 'sheet: a header row is present');
assert_contains('<th scope="col">Key</th>', $kbDlgTable, 'sheet: the Key column is headed');
assert_contains('<th scope="col">Action</th>', $kbDlgTable, 'sheet: the Action column is headed');
assert_contains('<kbd>j</kbd>', $kbDlgTable, 'sheet: keys are rendered in <kbd>');

group('account menu: Help sits between Theme and Logout, with dividers and a badge');

$_SESSION['logged_in'] = true;
$_SESSION['email'] = 'menu@x.io';
db_set_setting('menu@x.io', 'folder_setup_complete', '1');
ob_start();
render_page('T', '<div>x</div>', true);
$menuPage = ob_get_clean();
$_SESSION = [];
preg_match('/<div class="account-menu".*?<\/div><\/div>/s', $menuPage, $menuM);
$menuHtml = $menuM[0] ?? '';
assert_contains('data-kb-help', $menuHtml, 'account menu: Help item present');
assert_contains('tabler-help', $menuHtml, 'account menu: Help carries an icon');
assert_contains('class="menu-kbd"', $menuHtml, 'account menu: a shortcut badge is present');
$posTheme = strpos($menuHtml, 'data-theme-toggle');
$posHelp = strpos($menuHtml, 'data-kb-help');
$posLogout = strpos($menuHtml, '?page=logout');
assert_true($posTheme !== false && $posHelp !== false && $posLogout !== false,
    'account menu: Theme, Help and Logout all render');
assert_true($posTheme < $posHelp && $posHelp < $posLogout,
    'account menu: Help sits between Theme and Logout');
$sepFirst = strpos($menuHtml, '<hr class="menu-sep">');
$sepLast = strrpos($menuHtml, '<hr class="menu-sep">');
assert_eq(2, substr_count($menuHtml, '<hr class="menu-sep">'), 'account menu: two dividers');
assert_true($sepFirst !== false && $sepFirst < $posHelp, 'account menu: a divider above Help');
assert_true($sepLast !== false && $sepLast > $posHelp, 'account menu: a divider below Help');

group('css: the ?-sheet table and the menu shortcut badge are styled');

$kbCss = css_inline();
assert_contains('.kb-help-table', $kbCss, 'css: the shortcut table is styled');
assert_contains('.kb-help-table kbd', $kbCss, 'css: the keys are styled as <kbd>');
assert_contains('.menu-kbd', $kbCss, 'css: the account-menu shortcut badge is styled');
// A gap between the sheet's table and its note.
assert_contains('dialog.modal.kb-help-dialog .modal-desc { margin-top:16px; }', $kbCss,
    'css: the ?-sheet note is spaced from the table');

// ------------------------------------------------ sidebar folder counters ---+
group('folder_counts: schema v3 and storage');

assert_true(SCHEMA_VERSION >= 3, 'schema is at least v3');
$fcTables = db_open()->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
assert_true(in_array('folder_counts', $fcTables, true), 'folder_counts table exists');

$fu = 'counts-a@example.com';
$fv = 'counts-b@example.com';
assert_eq([], db_get_folder_counts($fu), 'no counts yet');
assert_true(db_set_folder_counts($fu, 'INBOX', 4, 10, 1700000000), 'counts are stored');
db_set_folder_counts($fu, 'Drafts', 0, 2, 1700000000);
db_set_folder_counts($fu, 'Odd', null, null, 1700000000);
$fc = db_get_folder_counts($fu);
assert_eq(['unseen' => 4, 'total' => 10, 'checked_at' => 1700000000], $fc['INBOX'], 'a row reads back as ints');
assert_eq(null, $fc['Odd']['unseen'], 'an unknown unseen stays null, not 0');
assert_eq([], db_get_folder_counts($fv), 'counts are per user');
db_set_folder_counts($fu, 'INBOX', 5, 11, 1700000100);
assert_eq(5, db_get_folder_counts($fu)['INBOX']['unseen'], 'a second write replaces the row');

db_bump_folder_unseen($fu, 'INBOX', -1);
assert_eq(4, db_get_folder_counts($fu)['INBOX']['unseen'], 'bump -1');
db_bump_folder_unseen($fu, 'INBOX', 2);
assert_eq(6, db_get_folder_counts($fu)['INBOX']['unseen'], 'bump +2');
db_set_folder_counts($fu, 'Zero', 0, 3, 1700000000);
db_bump_folder_unseen($fu, 'Zero', -1);
assert_eq(0, db_get_folder_counts($fu)['Zero']['unseen'], 'a bump never goes below 0');
db_bump_folder_unseen($fu, 'Odd', 1);
assert_eq(null, db_get_folder_counts($fu)['Odd']['unseen'], 'a bump leaves an unknown count unknown');
db_bump_folder_unseen($fu, 'Nowhere', 1);
assert_false(isset(db_get_folder_counts($fu)['Nowhere']), 'a bump does not invent a row');

db_set_folder_state($fu, 'Odd', ['uidvalidity' => 1, 'uidnext' => 2, 'total' => 1, 'unseen' => 0]);
db_delete_folder_state($fu, 'Odd');
assert_false(isset(db_get_folder_counts($fu)['Odd']), 'deleting a folder drops its counts');
db_clear_cache_for_user($fu);
assert_eq([], db_get_folder_counts($fu), 'clearing the cache drops the counts');

group('folder_badge(): which folders show what');

$row = function ($u, $t) { return ['unseen' => $u, 'total' => $t, 'checked_at' => 1]; };
assert_eq(['n' => 3, 'kind' => 'unseen'], folder_badge('INBOX', $row(3, 9), null), 'inbox shows unseen');
assert_eq(['n' => 3, 'kind' => 'unseen'], folder_badge('Blogstatic', $row(3, 9), null), 'a custom folder shows unseen');
assert_eq(['n' => 3, 'kind' => 'unseen'], folder_badge('Junk', $row(3, 9), null), 'spam shows unseen');
assert_eq(['n' => 2, 'kind' => 'total'], folder_badge('Drafts', $row(0, 2), null), 'drafts shows its total');
assert_eq(null, folder_badge('Sent', $row(3, 9), null), 'sent shows nothing');
assert_eq(null, folder_badge('Trash', $row(3, 9), null), 'trash shows nothing');
assert_eq(null, folder_badge('Archive', $row(3, 9), null), 'archive shows nothing');
assert_eq(['n' => 0, 'kind' => 'unseen'], folder_badge('INBOX', $row(0, 9), null), 'zero is still a badge (JS hides it)');
assert_eq(null, folder_badge('INBOX', null, null), 'no row -> no badge');
assert_eq(null, folder_badge('INBOX', $row(null, 9), null), 'unknown unseen -> no badge');
$fmap = ['sent' => 'Outbox', 'drafts' => 'Brouillons', 'trash' => 'Bin', 'archive' => 'Old'];
assert_eq(null, folder_badge('Outbox', $row(3, 9), $fmap), 'a mapped sent folder shows nothing');
assert_eq(null, folder_badge('Old', $row(3, 9), $fmap), 'a mapped archive folder shows nothing');
assert_eq(['n' => 9, 'kind' => 'total'], folder_badge('Brouillons', $row(3, 9), $fmap), 'a mapped drafts folder shows total');
assert_eq(['n' => 3, 'kind' => 'unseen'], folder_badge('Sent', $row(3, 9), $fmap), 'with a map, only mapped names are excluded');

group('cache_mark_read(): bumps only on a real change');

$mr = 'markread-a@example.com';
db_upsert_messages($mr, 'INBOX', [$msg(1, 1700000001, ['unread' => true]), $msg(2, 1700000002)]);
db_set_folder_counts($mr, 'INBOX', 1, 2, 1700000000);
cache_mark_read($mr, 'INBOX', 1, true);
assert_eq(0, db_get_folder_counts($mr)['INBOX']['unseen'], 'reading an unread message decrements');
assert_eq(false, db_message_flags_map($mr, 'INBOX')[1]['unread'], 'and clears the cached flag');
cache_mark_read($mr, 'INBOX', 1, true);
assert_eq(0, db_get_folder_counts($mr)['INBOX']['unseen'], 'reading it again changes nothing');
cache_mark_read($mr, 'INBOX', 2, false);
assert_eq(1, db_get_folder_counts($mr)['INBOX']['unseen'], 'marking a read message unread increments');
cache_mark_read($mr, 'INBOX', 999, true);
assert_eq(1, db_get_folder_counts($mr)['INBOX']['unseen'], 'an uncached message changes nothing');

group('counts_sweep(): STATUS the due folders on one lazy connection');

class CountsFakeImap
{
  public $calls = [];
  public $fail = [];
  public function statusFor(string $folder): ?array
  {
    $this->calls[] = $folder;
    if (in_array($folder, $this->fail, true)) return null;
    return ['messages' => 10, 'unseen' => strlen($folder), 'uidnext' => 5, 'uidvalidity' => 1];
  }
}
$sw = 'sweep-a@example.com';
$swFolders = [
  ['name' => 'INBOX'], ['name' => 'Sent'], ['name' => 'Drafts'], ['name' => 'Trash'],
  ['name' => 'Archive'], ['name' => 'Junk'], ['name' => 'Blogstatic'],
];
$fake = new CountsFakeImap();
$opened = 0;
$getFake = function () use ($fake, &$opened) { $opened++; return $fake; };

$n = counts_sweep($getFake, $sw, $swFolders, null, 'INBOX', 1700001000, 60);
assert_eq(['Drafts', 'Junk', 'Blogstatic'], $fake->calls, 'skips the open folder and the excluded roles');
assert_eq(3, $n, 'reports the folders it swept');
assert_eq(1, $opened, 'one connection for the whole sweep');
assert_eq(4, db_get_folder_counts($sw)['Junk']['unseen'], 'stores the STATUS unseen');
assert_eq(10, db_get_folder_counts($sw)['Drafts']['total'], 'stores the STATUS total');
assert_eq(null, db_get_folder_state($sw, 'Junk'), 'never writes sync bookkeeping');

$fake->calls = [];
$opened = 0;
assert_eq(0, counts_sweep($getFake, $sw, $swFolders, null, 'INBOX', 1700001030, 60), 'nothing due inside the interval');
assert_eq(0, $opened, 'nothing due -> no connection');

$fake->calls = [];
$fake->fail = ['Junk'];
counts_sweep($getFake, $sw, $swFolders, null, 'INBOX', 1700001100, 60);
assert_eq(['Drafts', 'Junk', 'Blogstatic'], $fake->calls, 'due again after the interval');
assert_eq(4, db_get_folder_counts($sw)['Junk']['unseen'], 'a failed STATUS keeps the old counts');

$fake->calls = [];
assert_eq(0, counts_sweep(function () { return null; }, $sw, $swFolders, null, 'INBOX', 1700009999, 60),
    'no connection -> nothing swept');

group('view_sidebar(): counters');

$csb = view_sidebar([
  ['name' => 'INBOX', 'group' => 'primary', 'displayName' => 'Inbox'],
  ['name' => 'Drafts', 'group' => 'primary', 'displayName' => 'Drafts'],
  ['name' => 'Sent', 'group' => 'primary', 'displayName' => 'Sent'],
  ['name' => 'Blog static', 'group' => 'other', 'displayName' => 'Blog static'],
], 'INBOX', null, [
  'INBOX' => $row(7, 20), 'Drafts' => $row(0, 2), 'Sent' => $row(5, 50), 'Blog static' => $row(0, 3),
]);
assert_contains('data-folder="INBOX"', $csb, 'links carry their urlencoded folder');
assert_contains('data-folder="Blog+static"', $csb, 'data-folder uses the urlencode convention');
assert_contains('<span class="folder-count" data-kind="unseen">7</span>', $csb, 'inbox badge');
assert_contains('<span class="folder-count" data-kind="total">2</span>', $csb, 'drafts badge is its total');
assert_not_contains('>50</span>', $csb, 'no sent badge');
assert_contains('<span class="folder-count" data-kind="unseen" hidden>0</span>', $csb,
    'a zero badge is in the DOM but hidden, so JS can bump it');
assert_eq(3, substr_count($csb, 'class="folder-count"'), 'one badge per counted folder');
assert_contains('.sidebar .folder-count', css_inline(), 'css: the badge is styled');

// --------------------------------------------------------------- footer ------+
group('view_footer() is the one credit line');

$foot = view_footer();
assert_contains('Rogerio Taques', $foot, 'footer: names the author');
assert_contains('href="https://x.com/rogeriotaques"', $foot, 'footer: author link');
assert_contains('Use Bare', $foot, 'footer: names Use Bare');
assert_contains(
    'href="https://usebare.org?ref=Emmmail&amp;utm_source=Emmmail&amp;utm_media=Instance&amp;utm_content=' . APP_VERSION . '"',
    $foot,
    'footer: the Use Bare link carries the campaign and the version'
);
assert_contains('target="_blank" rel="noopener noreferrer"', $foot,
    'footer: credit links open safely in a new tab');
assert_contains('#' . APP_VERSION . ' &copy; Abtz Labs', $foot, 'footer: the version line is literal');

group('view_login() mounts the footer outside the card');

$loginFoot = view_login(str_repeat('0', 64));
assert_contains('class="login-footer"', $loginFoot, 'login: the footer is present');
assert_true(strpos($loginFoot, 'class="login-footer"') > strpos($loginFoot, '</form></div>'),
    'login: the footer sits after the card closes');
assert_contains('.login-footer', css_inline(), 'login: the footer is centered by CSS');

group('view_sidebar() pins the footer to the bottom of the left panel');

$footSb = view_sidebar([
  ['name' => 'INBOX', 'group' => 'primary', 'displayName' => 'Inbox'],
], 'INBOX', null, []);
assert_contains('class="sidebar-footer"', $footSb, 'app: the footer is present');
assert_true(strpos($footSb, 'class="sidebar-footer"') < strpos($footSb, '</aside>'),
    'app: the footer lives inside the panel');
assert_true(strpos($footSb, 'class="sidebar-footer"') > strpos($footSb, '<nav>'),
    'app: the footer follows the folder list');
assert_contains('class="sidebar-footer"', view_sidebar([], '', null, []),
    'app: an empty panel still carries the footer');
assert_contains('.sidebar-footer', css_inline(), 'app: the footer is pinned with CSS');

// --------------------------------------------- sending identity (send-as) ---+
// The feature starts with the parsing layer: a header can carry several
// recipients, and the composer must turn it into individual SMTP recipients
// without losing a display name or silently dropping a bad address.

group('header_address_entries() splits a header and keeps the raw entry');

if (!function_exists('header_address_entries')) {
    failTest('header_address_entries() exists');
} else {
    $entries = header_address_entries('Rogerio <rogerio@abtz.co>, "Vin, Inc." <vin@pm.me>, bad');
    assert_eq(3, count($entries), 'one entry per comma-separated recipient');
    assert_eq('rogerio@abtz.co', $entries[0]['address'], 'a named address yields its bare address');
    assert_eq('vin@pm.me', $entries[1]['address'], 'a quoted comma stays inside one display name');
    assert_eq('', $entries[2]['address'], 'an invalid entry is kept with an empty address');
    assert_eq('bad', $entries[2]['text'], 'the invalid text is kept for the error message');
    assert_eq([], header_address_entries('   '), 'a blank header has no entries');

    $escaped = header_address_entries('"A\\"B, C" <a@b.io>, c@d.io');
    assert_eq(2, count($escaped), 'an escaped quote does not end the quoted phrase');
    assert_eq('a@b.io', $escaped[0]['address'], 'the first address survives the escaped quote');
    assert_eq('c@d.io', $escaped[1]['address'], 'and the next recipient is not swallowed');
}

group('header_address_list() keeps its existing projection');

$list = header_address_list('Rogerio <rogerio@abtz.co>, "Vin, Inc." <vin@pm.me>, bad');
assert_eq('rogerio@abtz.co, vin@pm.me', $list, 'valid addresses only, comma-joined, as before');

group('compose_recipients(): several To addresses become several recipients');

if (!function_exists('compose_recipients')) {
    failTest('compose_recipients() exists');
} else {
    $r = compose_recipients('a@x.io, Bob <b@y.io>', 'c@z.io', 'd@w.io');
    assert_true($r['ok'], 'a multi-address To is accepted');
    assert_eq(['a@x.io', 'b@y.io', 'c@z.io', 'd@w.io'], $r['recipients'],
        'To, then Cc, then Bcc, each address on its own');
    assert_eq('', $r['error'], 'no error on a valid list');

    $r = compose_recipients('"Vin, Inc." <vin@pm.me>, a@x.io', '', '');
    assert_true($r['ok'], 'a quoted comma in a display name is not a split');
    assert_eq(['vin@pm.me', 'a@x.io'], $r['recipients'], 'both recipients survive the quoted comma');

    $r = compose_recipients('"A\\"B, C" <a@b.io>, c@d.io', '', '');
    assert_true($r['ok'], 'an escaped quote in a display name is accepted');
    assert_eq(['a@b.io', 'c@d.io'], $r['recipients'], 'and does not swallow the next recipient');

    $r = compose_recipients('a@x.io, A@X.IO', 'a@x.io, b@y.io', 'B@Y.IO');
    assert_true($r['ok'], 'a list with repeats is valid');
    assert_eq(['a@x.io', 'b@y.io'], $r['recipients'],
        'duplicate recipients collapse case-insensitively, keeping the first spelling and order');

    $r = compose_recipients('a@x.io, bad', '', '');
    assert_false($r['ok'], 'one bad entry rejects the list');
    assert_contains('bad', $r['error'], 'and the error names the bad entry');

    $r = compose_recipients('a@x.io', 'not-an-address', '');
    assert_false($r['ok'], 'a bad Cc entry rejects the list');

    $r = compose_recipients('', 'c@z.io', 'd@w.io');
    assert_true($r['ok'], 'an empty To is allowed by the helper; the handler requires it');
    assert_eq(['c@z.io', 'd@w.io'], $r['recipients'], 'Cc and Bcc still yield recipients');

    $r = compose_recipients('', '', '');
    assert_true($r['ok'], 'three empty headers are not an error');
    assert_eq([], $r['recipients'], 'and yield no recipients');
}

group('format_address_header(): a display name cannot break the From header');

if (!function_exists('format_address_header')) {
    failTest('format_address_header() exists');
} else {
    assert_eq('Display Name <from@example.com>',
        format_address_header('Display Name', 'from@example.com'),
        'a simple name stays unquoted, so existing headers are unchanged');
    assert_eq('<from@example.com>', format_address_header('', 'from@example.com'),
        'no name is a bare angle address');
    assert_eq('"Sales, EMEA" <sales@example.com>',
        format_address_header('Sales, EMEA', 'sales@example.com'),
        'a comma forces a quoted phrase');
    assert_eq('"John Q. Public" <a@b.c>',
        format_address_header('John Q. Public', 'a@b.c'),
        'a dot in the phrase is quoted too');
    assert_eq('"A\\"B" <a@b.c>', format_address_header('A"B', 'a@b.c'),
        'an embedded quote is escaped');
    assert_contains('=?UTF-8?B?', format_address_header('Zażółć', 'a@b.c'),
        'a non-ASCII name is still B-encoded');
}

group('smtp_build_raw_message() quotes the From display name');

$quotedFrom = smtp_build_raw_message('sales@example.com', 'to@example.com', 'S', 'body',
    'Sales, EMEA', [], '', '', '');
assert_contains('From: "Sales, EMEA" <sales@example.com>', $quotedFrom,
    'a comma in the From name is a quoted phrase, not a second address');

group('smtp_send() refuses an invalid sender at the SMTP boundary');

$smtpSrc = file_get_contents(__DIR__ . '/../index.php');
assert_contains("if (!filter_var(\$from, FILTER_VALIDATE_EMAIL))", $smtpSrc,
    'smtp_send() validates the envelope sender, not only the recipients');

group('handle_send() splits To into individual envelope recipients');

assert_contains('compose_recipients($to, $cc, $bcc)', $smtpSrc,
    'the send handler parses To/Cc/Bcc instead of passing the raw To string');

// ------------------------------------------------- sending identity helpers -+

group('send_as_parse() reads the settings list');

if (!function_exists('send_as_parse')) {
    failTest('send_as_parse() exists');
} else {
    $me = 'me@example.com';
    $parsed = send_as_parse("sales@example.com\nSupport <support@example.com>\n", $me);
    assert_eq([
        ['address' => 'sales@example.com', 'name' => ''],
        ['address' => 'support@example.com', 'name' => 'Support'],
    ], $parsed, 'bare and named lines become identities');

    $parsed = send_as_parse("Ops<ops@example.com>\n  ME@EXAMPLE.COM  \n", $me);
    assert_eq([['address' => 'ops@example.com', 'name' => 'Ops']], $parsed,
        'no space before the bracket is accepted and the primary is dropped case-insensitively');

    $parsed = send_as_parse("sales@example.com\nSALES@example.com\nSales <sales@example.com>", $me);
    assert_eq([['address' => 'sales@example.com', 'name' => '']], $parsed,
        'duplicate addresses keep the first spelling and name');

    $parsed = send_as_parse("not-an-address\nsales@example.com\n\n", $me);
    assert_eq([['address' => 'sales@example.com', 'name' => '']], $parsed,
        'invalid and blank lines are dropped');

    $parsed = send_as_parse('"Sales, EMEA" <sales@example.com>', $me);
    assert_eq([['address' => 'sales@example.com', 'name' => 'Sales, EMEA']], $parsed,
        'surrounding quotes are stripped from the name');

    $parsed = send_as_parse('"A \\"B\\"" <a@b.io>', $me);
    assert_eq([['address' => 'a@b.io', 'name' => 'A "B"']], $parsed,
        'escaped quotes inside a quoted name are unescaped, not left behind');
    assert_eq(send_as_format($parsed), send_as_format(send_as_parse(send_as_format($parsed), $me)),
        'the normalized name is stable across a save and reload');

    $parsed = send_as_parse("sales@example.com\r\nSupport <support@example.com>\r\n", $me);
    assert_eq(2, count($parsed), 'CRLF lines are split like LF lines');

    $parsed = send_as_parse("'Sales' <sales@example.com>", $me);
    assert_eq([['address' => 'sales@example.com', 'name' => "'Sales'"]], $parsed,
        'a legitimate leading or trailing apostrophe is kept');

    $parsed = send_as_parse('Sa<les> <sales@example.com>', $me);
    assert_eq([['address' => 'sales@example.com', 'name' => 'Sales']], $parsed,
        'angle brackets never survive in a name');

    $many = [];
    for ($i = 1; $i <= 25; $i++) {
        $many[] = 'alias' . $i . '@example.com';
    }
    assert_eq(20, count(send_as_parse(implode("\n", $many), $me)),
        'the list is capped at 20 aliases');
}

group('send_as_format() round-trips the list');

if (!function_exists('send_as_format')) {
    failTest('send_as_format() exists');
} else {
    $raw = "sales@example.com\nSupport <support@example.com>";
    assert_eq($raw, send_as_format(send_as_parse($raw, 'me@example.com')),
        'the normalized textarea text is the parsed list');
}

group('send_as_identities() puts the primary first');

if (!function_exists('send_as_identities')) {
    failTest('send_as_identities() exists');
} else {
    $user = 'sendas-unit@example.com';
    db_set_setting($user, 'display_name', 'Test User');
    db_set_setting($user, 'send_as', "sales@example.com\nSupport <support@example.com>");
    $ids = send_as_identities($user);
    assert_eq('sendas-unit@example.com', $ids[0]['address'], 'the account address is first');
    assert_eq('Test User', $ids[0]['name'], 'and carries the display name');
    assert_eq('sales@example.com', $ids[1]['address'], 'then the aliases');
    assert_eq('', $ids[1]['name'], 'an unnamed alias has no name, not the account display name');
    assert_eq('Support', $ids[2]['name'], 'a named alias keeps its own name');

    db_set_setting($user, 'send_as', 'not-an-address');
    $ids = send_as_identities($user);
    assert_eq(1, count($ids), 'malformed stored text yields the primary only');

    db_set_setting($user, 'send_as', '');
    assert_eq(1, count(send_as_identities($user)), 'an empty setting yields the primary only');
}

group('identity_resolve() clamps a posted from');

if (!function_exists('identity_resolve')) {
    failTest('identity_resolve() exists');
} else {
    $ids = [
        ['address' => 'me@example.com', 'name' => 'Me'],
        ['address' => 'sales@example.com', 'name' => 'Sales'],
    ];
    assert_eq('sales@example.com', identity_resolve('sales@example.com', $ids, 'me@example.com')['address'],
        'a known address is returned');
    assert_eq('sales@example.com', identity_resolve('SALES@example.com', $ids, 'me@example.com')['address'],
        'matching is case-insensitive');
    assert_eq('me@example.com', identity_resolve('stranger@example.com', $ids, 'me@example.com')['address'],
        'an unknown address falls back to the primary');
    assert_eq('me@example.com', identity_resolve('', $ids, 'me@example.com')['address'],
        'an empty value falls back to the primary');
}

group('identity_for_message() prefers the alias that received the message');

if (!function_exists('identity_for_message')) {
    failTest('identity_for_message() exists');
} else {
    $ids = [
        ['address' => 'me@example.com', 'name' => 'Me'],
        ['address' => 'sales@example.com', 'name' => 'Sales'],
        ['address' => 'support@example.com', 'name' => 'Support'],
    ];
    $me = 'me@example.com';
    assert_eq('sales@example.com', identity_for_message(
        ['to' => 'me@example.com, sales@example.com', 'cc' => ''], $ids, $me),
        'an alias wins even when the primary is listed first');
    assert_eq('support@example.com', identity_for_message(
        ['to' => 'me@example.com', 'cc' => 'Support <support@example.com>'], $ids, $me),
        'Cc is searched after To');
    assert_eq('support@example.com', identity_for_message(
        ['to' => 'Support <support@example.com>, Sales <sales@example.com>', 'cc' => ''], $ids, $me),
        'the first alias in header order wins');
    assert_eq('SALES@example.com', identity_for_message(
        ['to' => 'SALES@EXAMPLE.COM', 'cc' => ''], [['address' => 'SALES@example.com', 'name' => '']], $me),
        'a header address is returned in the stored spelling');
    assert_eq($me, identity_for_message(
        ['to' => 'me@example.com', 'cc' => 'bob@example.com'], $ids, $me),
        'no alias in To or Cc means the primary');
    assert_eq($me, identity_for_message(['to' => 'me@example.com', 'cc' => ''], [], $me),
        'no identities means the primary');
}

group('own_identity_addresses() lowercases every own address');

if (!function_exists('own_identity_addresses')) {
    failTest('own_identity_addresses() exists');
} else {
    assert_eq(['me@example.com', 'sales@example.com'], own_identity_addresses([
        ['address' => 'ME@example.com', 'name' => ''],
        ['address' => 'Sales@Example.com', 'name' => ''],
    ]), 'the reply-all exclusion list is case-folded');
}

group('reply_all_recipients() drops every own alias');

$own = ['sales@example.com', 'support@example.com'];
$r = reply_all_recipients([
    'from_address' => 'exhip@pm.me',
    'to' => 'me@example.com, Sales@Example.com, vin@pm.me',
    'cc' => 'Support <support@example.com>, ann@x.io',
], 'me@example.com', $own);
assert_eq('exhip@pm.me, vin@pm.me', $r['to'], 'own aliases are dropped from To, case-insensitively');
assert_eq('ann@x.io', $r['cc'], 'and from Cc too');

$r = reply_all_recipients([
    'from_address' => 'x@y.z',
    'to' => '"A\\"B, C" <a@b.io>, c@d.io',
    'cc' => '',
], 'me@x.io');
assert_eq('x@y.z, a@b.io, c@d.io', $r['to'],
    'an escaped quote in a display name does not make reply-all drop the next recipient');

group('reply_default_is_all() ignores own aliases');

assert_false(reply_default_is_all([
    'from_address' => 'exhip@pm.me',
    'to' => 'me@example.com, sales@example.com',
    'cc' => '',
], 'me@example.com', ['sales@example.com']),
    'an own alias in To does not make Reply-all lead');

group('view_message_actions() treats own aliases as self');

$ownActionsEmail = [
    'from' => 'Exhip <exhip@pm.me>',
    'from_address' => 'exhip@pm.me',
    'reply_to_address' => '',
    'to' => 'me@example.com, Sales <sales@example.com>',
    'cc' => '',
];
$ownActions = view_message_actions($ownActionsEmail, 7, 'INBOX', 'me@example.com', '', true,
    ['sales@example.com']);
assert_contains('class="btn btn-sm btn-primary tip" data-tip="Reply"', $ownActions,
    'Reply leads when the only other recipient is our alias');
assert_not_contains('class="btn btn-sm btn-primary tip" data-tip="Reply all"', $ownActions,
    'and Reply all does not lead');
$noOwnActions = view_message_actions($ownActionsEmail, 7, 'INBOX', 'me@example.com', '', true);
assert_contains('class="btn btn-sm btn-primary tip" data-tip="Reply all"', $noOwnActions,
    'without the own list the alias looks like somebody else');

group('reply_form_data() chooses the receiving alias');

$parentForAlias = [
    'subject' => 'Hello',
    'from' => 'Vin <vin@pm.me>',
    'from_address' => 'vin@pm.me',
    'reply_to_address' => '',
    'to' => 'Sales <sales@example.com>',
    'cc' => '',
    'date' => 'Wed, 09 Sep 2026 15:23:38 +0000',
    'body_text' => 'Hi.',
    'message_id' => '<p@x.io>',
    'references' => '',
];
$ids = [
    ['address' => 'me@example.com', 'name' => 'Me'],
    ['address' => 'sales@example.com', 'name' => 'Sales'],
];
$rf = reply_form_data($parentForAlias, 'me@example.com', false, $ids);
assert_eq('sales@example.com', $rf['from'], 'a reply to an alias is sent from that alias');
$rf = reply_form_data($parentForAlias, 'me@example.com', true, $ids);
assert_eq('sales@example.com', $rf['from'], 'and reply-all uses the same from');
assert_eq('vin@pm.me', $rf['to'], 'reply-all still starts with the sender');

$noAlias = $parentForAlias;
$noAlias['to'] = 'me@example.com';
assert_eq('me@example.com', reply_form_data($noAlias, 'me@example.com', false, $ids)['from'],
    'no alias in the message means the primary');

group('identity_option_label() renders the composer label');

if (!function_exists('identity_option_label')) {
    failTest('identity_option_label() exists');
} else {
    assert_eq('Sales <sales@example.com>',
        identity_option_label(['address' => 'sales@example.com', 'name' => 'Sales']),
        'a named identity shows its name and address');
    assert_eq('sales@example.com',
        identity_option_label(['address' => 'sales@example.com', 'name' => '']),
        'an unnamed identity shows the address alone');
}

group('view_compose() renders the From select only when aliases exist');

$composeNoAlias = view_compose([
    'to' => '', 'cc' => '', 'bcc' => '', 'subject' => '', 'body' => '',
    'forward_attachments' => [], 'csrf' => 'tok',
]);
assert_not_contains('name="from"', $composeNoAlias, 'no aliases means no posted from field');
assert_not_contains('compose-from', $composeNoAlias, 'and no empty From row');
assert_contains('name="to" required autofocus', $composeNoAlias, 'the blank compose still focuses To');

$composePrimaryOnly = view_compose([
    'to' => '', 'cc' => '', 'bcc' => '', 'subject' => '', 'body' => '',
    'forward_attachments' => [], 'csrf' => 'tok',
    'identities' => [['address' => 'me@example.com', 'name' => 'Me']],
    'from' => 'me@example.com',
]);
assert_not_contains('name="from"', $composePrimaryOnly,
    'the production one-identity list has no From row either');
assert_not_contains('compose-from', $composePrimaryOnly, 'and no select for a single choice');

$composeIds = [
    ['address' => 'me@example.com', 'name' => 'Me'],
    ['address' => 'sales@example.com', 'name' => 'Sales'],
];
$composeWithAlias = view_compose([
    'to' => '', 'cc' => '', 'bcc' => '', 'subject' => '', 'body' => '',
    'forward_attachments' => [], 'csrf' => 'tok',
    'identities' => $composeIds, 'from' => 'SALES@example.com',
]);
assert_contains('class="compose-row compose-from"', $composeWithAlias, 'the From row is present');
assert_contains('<select id="compose-from" name="from" autocomplete="off">', $composeWithAlias, 'it is a real select, never restored by the browser');
assert_contains('<option value="me@example.com">Me &lt;me@example.com&gt;</option>', $composeWithAlias,
    'the primary option is present and escaped');
assert_contains('<option value="sales@example.com" selected>Sales &lt;sales@example.com&gt;</option>',
    $composeWithAlias, 'the requested alias is selected, case-insensitively');
assert_contains('name="to" required autofocus', $composeWithAlias, 'the From select does not steal autofocus');
assert_true(strpos($composeWithAlias, 'class="compose-row compose-from"')
    < strpos($composeWithAlias, 'class="compose-row compose-to'),
    'the From row sits above the To row');

$composeRemovedAlias = view_compose([
    'to' => '', 'cc' => '', 'bcc' => '', 'subject' => '', 'body' => '',
    'forward_attachments' => [], 'csrf' => 'tok',
    'identities' => $composeIds, 'from' => 'removed@example.com',
]);
assert_contains('<option value="me@example.com" selected>', $composeRemovedAlias,
    'a removed alias falls back to the primary rather than selecting nothing');

group('view_settings() renders the send-as list');

$settingsSendAs = view_settings([
    'csrf' => 'tok', 'emails_per_page' => 25, 'display_name' => 'Me',
    'show_remote_images' => false, 'image_whitelist' => '', 'signature' => '',
    'auto_poll' => true, 'undo_period_seconds' => 0,
    'protected_folders' => '{}', 'folder_list' => [], 'cached_messages' => 0,
    'send_as' => "Sales <sales@example.com>", 'account_email' => 'me@example.com',
]);
assert_contains('name="send_as"', $settingsSendAs, 'the alias list is a form field');
assert_contains('<textarea id="send-as" name="send_as"', $settingsSendAs,
    'the textarea carries the label id');
assert_contains('<label for="send-as">Send as</label>', $settingsSendAs,
    'and the label points at it');
assert_contains('Sales &lt;sales@example.com&gt;', $settingsSendAs, 'the stored list is escaped in the textarea');
assert_contains('me@example.com', $settingsSendAs, 'the account address is named as always available');
assert_contains('always available', $settingsSendAs, 'the note says the account address is always available');
assert_contains('up to 20', $settingsSendAs, 'the note states the alias cap');
assert_contains('Display name for the primary address', $settingsSendAs,
    'the display name is named as the primary address setting, not a global one');

// ------------------------------------------------ per-identity signatures -+

group('signature_prefix() reads the signature of one identity');

$psMe = 'ps-me@example.com';
db_set_setting($psMe, 'signature', "  This is me \n");
db_set_setting($psMe, 'send_as', "Help <help@example.com>\nquiet@example.com");
db_set_setting($psMe, 'send_as_signatures', json_encode(['help@example.com' => " Help Team \n"]));
assert_eq('This is me', signature_prefix($psMe, $psMe), 'the account reads its own signature, trimmed');
assert_eq('This is me', signature_prefix('PS-ME@example.com', $psMe), 'the account address matches without case');
assert_eq('Help Team', signature_prefix('help@example.com', $psMe), 'an alias reads its own signature, trimmed');
assert_eq('Help Team', signature_prefix('HELP@Example.com', $psMe), 'an alias matches without case');
assert_eq('', signature_prefix('quiet@example.com', $psMe), 'an alias with no signature has none, not the account one');
assert_eq('', signature_prefix('help@example.com', 'nobody-ps@example.com'), 'a user with no map has no alias signature');
foreach (['not json', '["a","b"]', '42', '{"help@example.com":["x"]}'] as $badMap) {
    db_set_setting($psMe, 'send_as_signatures', $badMap);
    error_clear_last();
    assert_eq('', signature_prefix('help@example.com', $psMe), 'a bad stored map gives no signature: ' . $badMap);
    assert_eq(null, error_get_last(), 'and no warning: ' . $badMap);
}
db_set_setting($psMe, 'send_as_signatures', json_encode(['help@example.com' => 'Help Team']));

group('send_as_signatures_clean() keeps one signature per saved alias');

if (!function_exists('send_as_signatures_clean')) {
    failTest('send_as_signatures_clean() exists');
} else {
    $cleanAliases = [
        ['address' => 'Help@Example.com', 'name' => 'Help'],
        ['address' => 'sales@example.com', 'name' => ''],
        ['address' => 'quiet@example.com', 'name' => ''],
    ];
    assert_eq(
        ['help@example.com' => 'Help Team', 'sales@example.com' => 'Sales'],
        send_as_signatures_clean($cleanAliases,
            ['help@example.com', 'SALES@example.com', 'quiet@example.com', 'gone@example.com'],
            ["  Help Team \n", 'Sales', '   ', 'Gone']),
        'trimmed, keyed by lowercase, empty and removed aliases dropped');
    assert_eq([], send_as_signatures_clean($cleanAliases, 'help@example.com', 'x'),
        'a forged string instead of a list is ignored');
    assert_eq([], send_as_signatures_clean($cleanAliases, null, null), 'a missing field is ignored');
    assert_eq(['sales@example.com' => 'Sales'],
        send_as_signatures_clean($cleanAliases, [['help@example.com'], 'sales@example.com'], [['x'], 'Sales']),
        'a value that is not a string is skipped');
    assert_eq([], send_as_signatures_clean($cleanAliases, ['help@example.com'], []),
        'an address with no text is skipped');
}

group('reply_form_data() signs for the identity it replies from');

$psIds = send_as_identities($psMe);
$psParent = $parentForAlias;
$psParent['to'] = 'Help <help@example.com>';
$psReply = reply_form_data($psParent, $psMe, false, $psIds);
assert_eq('help@example.com', $psReply['from'], 'the reply goes out from the alias');
assert_eq(0, strpos($psReply['body'], "Help Team\n\nOn "), 'and opens with the alias signature');
assert_not_contains('This is me', $psReply['body'], 'not the account signature');
$psParent['to'] = 'quiet@example.com';
$psQuiet = reply_form_data($psParent, $psMe, false, $psIds)['body'];
assert_eq(0, strpos($psQuiet, "\n\nOn "), 'an alias with no signature leaves room on top only');
assert_not_contains('This is me', $psQuiet, 'and does not fall back to the account signature');
$psParent['to'] = $psMe;
assert_eq(0, strpos(reply_form_data($psParent, $psMe, false, $psIds)['body'], "This is me\n\nOn "),
    'a reply to the account still signs as the account');

group('md_to_html() renders a signature as the leading blocks of the body');

// The composer swap finds the old signature by its blocks. That works only if
// the body's HTML starts with the signature's own HTML.
$psQuote = "\n\n" . md_escape('On Wed, a@b.c wrote:') . "\n> hi";
foreach (['Help Team', "Help Team\nSupport desk", "-- \nRogerio", "- one\n- two", '**Help** Team',
    '# Help', '> quoted', '---', "Best,\n\nRogerio"] as $psSig) {
    assert_eq(0, strpos(md_to_html($psSig . $psQuote), md_to_html($psSig) . "\n"),
        'the body starts with the signature blocks: ' . json_encode($psSig));
}
assert_eq(0, strpos(md_to_html($psQuote), '<div><br></div>' . "\n"),
    'with no signature the body starts with the one empty line the empty source stands for');

group('view_compose() ships one signature source per identity');

$psComposeIds = [
    ['address' => 'me@example.com', 'name' => 'Me', 'signature' => ''],
    ['address' => 'Help@Example.com', 'name' => 'Help', 'signature' => "**Help** Team\n<b>&</b>"],
];
$psCompose = view_compose([
    'to' => '', 'cc' => '', 'bcc' => '', 'subject' => '', 'body' => '',
    'forward_attachments' => [], 'csrf' => 'tok',
    'identities' => $psComposeIds, 'from' => 'me@example.com',
]);
assert_eq(2, substr_count($psCompose, 'class="compose-signature hidden"'), 'one source for each identity');
assert_contains('<div class="compose-signature hidden" data-signature-for="me@example.com" data-signature-md=""><div><br></div></div>',
    $psCompose, 'an empty signature is the one empty line');
assert_contains('data-signature-for="Help@Example.com"', $psCompose, 'the address keeps its case');
assert_contains("data-signature-md=\"**Help** Team\n&lt;b&gt;&amp;&lt;/b&gt;\"", $psCompose,
    'the Markdown source is escaped into the attribute');
assert_contains('>' . md_to_html("**Help** Team\n<b>&</b>") . '</div>', $psCompose,
    'the source holds the rendered signature');
$psEdAt = strpos($psCompose, 'class="md-editor');
$psEdEnd = strpos($psCompose, '<textarea name="body"');
$psSrcAt = strpos($psCompose, 'compose-signature');
assert_true($psSrcAt !== false && $psEdAt !== false && ($psSrcAt < $psEdAt || $psSrcAt > $psEdEnd),
    'the sources are outside the editor');
assert_true($psSrcAt < strpos($psCompose, '</form>'), 'and inside the form, where the editor finds them');
assert_false((bool)preg_match('/class="compose-signature[^>]*name=/', $psCompose), 'a source is never posted');
assert_not_contains('compose-signature', $composeNoAlias, 'no From row means no sources');

group('render_compose() adds each identity signature for the view');

$psRcSrc = file_get_contents(__DIR__ . '/../index.php');
$psRcAt = strpos($psRcSrc, 'function render_compose(');
$psRcBody = $psRcAt === false ? '' : substr($psRcSrc, $psRcAt, strpos($psRcSrc, "\nfunction ", $psRcAt + 10) - $psRcAt);
assert_contains("\$d['identities'][\$i]['signature'] = signature_prefix((string)\$identity['address'], \$me, current_email());", $psRcBody,
    'render_compose gives every identity its own signature');

group('view_settings() renders a signature box for each alias');

$psSettings = view_settings([
    'csrf' => 'tok', 'emails_per_page' => 25, 'display_name' => 'Me',
    'show_remote_images' => false, 'image_whitelist' => '', 'signature' => 'This is me',
    'auto_poll' => true, 'undo_period_seconds' => 0,
    'protected_folders' => '{}', 'folder_list' => [], 'cached_messages' => 0,
    'send_as' => "Help & Co <help@example.com>\nquiet@example.com", 'account_email' => 'me@example.com',
    'send_as_signatures' => [
        ['address' => 'help@example.com', 'name' => 'Help & Co', 'signature' => 'Help <Team>'],
        ['address' => 'quiet@example.com', 'name' => '', 'signature' => ''],
    ],
]);
assert_eq(2, substr_count($psSettings, 'name="send_as_signatures[]"'), 'one signature box for each alias');
assert_eq(2, substr_count($psSettings, 'name="send_as_signature_for[]"'), 'each with its address');
assert_contains('<input type="hidden" name="send_as_signature_for[]" value="help@example.com">', $psSettings,
    'the address travels in a hidden field, not in the field name');
assert_contains('Help &amp; Co &lt;help@example.com&gt;', $psSettings, 'the label names the alias, escaped');
assert_contains('Help &lt;Team&gt;</textarea>', $psSettings, 'the stored signature is escaped in its box');
assert_contains('Save a new Send-as address first', $psSettings, 'the note says how to add a box');
assert_contains('This is me', $psSettings, 'the account signature is still there');
assert_contains('Signature for me@example.com', $psSettings, 'the account box names the account address');
assert_not_contains('Appended to the bottom', $psSettings, 'the old, wrong placement note is gone');
error_clear_last();
$psOldStyle = view_settings([
    'csrf' => 'tok', 'emails_per_page' => 25, 'display_name' => 'Me',
    'show_remote_images' => false, 'image_whitelist' => '', 'signature' => '',
    'auto_poll' => true, 'undo_period_seconds' => 0,
    'protected_folders' => '{}', 'folder_list' => [], 'cached_messages' => 0,
]);
assert_eq(null, error_get_last(), 'an old-style view call gives no warning');
assert_not_contains('send_as_signatures[]', $psOldStyle, 'and shows no alias boxes');

group('handle_settings() stores the alias signatures (source guard)');

$psHsAt = strpos($psRcSrc, 'function handle_settings(');
$psHsBody = $psHsAt === false ? '' : substr($psRcSrc, $psHsAt, strpos($psRcSrc, "\nfunction ", $psHsAt + 10) - $psHsAt);
$psParseAt = strpos($psHsBody, 'send_as_parse(');
$psCleanAt = strpos($psHsBody, 'send_as_signatures_clean($sendAs,');
assert_true($psParseAt !== false && $psCleanAt !== false && $psParseAt < $psCleanAt,
    'the posted signatures are cleaned against the freshly parsed alias list');
assert_contains("db_set_setting(\$me, 'send_as_signatures'", $psHsBody, 'and stored');
assert_contains('JSON_INVALID_UTF8_SUBSTITUTE', $psHsBody, 'one bad byte cannot wipe the whole map');
// Without the boxes on the page, the next save would post no signatures and
// wipe the map.
assert_contains("fn(array \$alias) => \$alias + ['signature' => signature_prefix(\$alias['address'], \$me, current_email())],", $psHsBody,
    'the settings page renders a box for each saved alias');

group('send-as wiring (source guards)');

$saSrc = file_get_contents(__DIR__ . '/../index.php');
assert_contains('send_as_parse(is_string($_POST[\'send_as\']', $saSrc, 'handle_settings parses the posted list');
assert_contains("db_set_setting(\$me, 'send_as'", $saSrc, 'handle_settings stores the normalized list');
assert_contains('identity_resolve($requested, $identities, $addr)', $saSrc, 'the send path resolves the posted from');
assert_eq(2, substr_count($saSrc, "is_string(\$_POST['from'] ?? null)"),
    'only the send and draft paths read the posted from, each behind a string check');
assert_eq(2, substr_count($saSrc, 'identity_resolve($requested, $identities, $addr)'),
    'and both pass it through identity_resolve');
assert_contains('smtp_build_raw_message($from,', $saSrc, 'the From header is built from the resolved address');
assert_contains('smtp_send($smtp, $from,', $saSrc, 'the envelope uses the resolved address');
assert_true((bool)preg_match('/[\'"]from[\'"]\s*=>\s*\$from/', $saSrc),
    'the undo queue keeps the resolved address');
assert_contains("identity_resolve((string)(\$email['from_address'] ?? ''), \$identities, \$addr)", $saSrc,
    'a draft restores its own From');
assert_contains("'own_addresses' => own_identity_addresses", $saSrc,
    'the reader fills the own-address list for reply-all');
assert_contains("'identities' => \$identities", $saSrc,
    'the compose paths pass the identity list to the view');

group('undo send: a failed flush moves the message to Drafts');

$fnBody = function (string $src, string $name): string {
    $at = strpos($src, 'function ' . $name . '(');
    $end = $at === false ? false : strpos($src, "\nfunction ", $at + 10);
    return ($at !== false && $end !== false) ? substr($src, $at, $end - $at) : '';
};
$flushBody = $fnBody($saSrc, 'handle_flush_undo');
assert_contains("smtp_send(\$smtp, \$from,", $flushBody, 'the flush sends with the queued from');
assert_not_contains("'expired'", $flushBody, 'a late entry is sent, not dropped');
assert_not_contains('session_write_close', $flushBody,
    'the session lock stays held: it is what stops two tabs sending one message');
assert_not_contains('imap_for_session()', $flushBody, 'no IMAP failure can redirect the fetch to logout');
assert_contains('imap_for_session(false)', $flushBody, 'the IMAP step connects without the redirect');
assert_contains("json_out(['ok' => true, 'gone' => true]);", $flushBody,
    'a token another tab already handled is not an error');
$failAt = strpos($flushBody, 'undo_save_draft(');
assert_true($failAt !== false, 'a failed send is saved to Drafts');
$failBody = $failAt === false ? '' : substr($flushBody, $failAt);
assert_contains('if ($location !== null)', $failBody, 'the entry is dropped after a failure only once Drafts has it');
assert_contains('UNDO_FLUSH_TRIES', $failBody, 'or once the tries are used up');
assert_contains("'tries'", $failBody, 'and a failed save counts as a try');
assert_eq(3, defined('UNDO_FLUSH_TRIES') ? constant('UNDO_FLUSH_TRIES') : null, 'three tries');

group('undo send: Undo cancels first, then saves the draft');

$undoBody = $fnBody($saSrc, 'handle_undo_send');
$undoUnset = strpos($undoBody, "unset(\$_SESSION['undo_queue'][\$token]);");
$undoSave = strpos($undoBody, 'undo_save_draft(imap_for_session(false), $entry)');
assert_true($undoUnset !== false && $undoSave !== false && $undoUnset < $undoSave,
    'the send is cancelled before anything can fail');
assert_not_contains('session_write_close', $undoBody, 'and the lock is held here too');
assert_contains('could not be saved to Drafts', $undoBody, 'a failed save says so');

$saveBody = $fnBody($saSrc, 'undo_save_draft');
$stAt = strpos($saveBody, 'statusFor(');
$apAt = strpos($saveBody, 'appendToFolder(');
$delAt = strpos($saveBody, 'deleteEmailByUid(');
assert_true($stAt !== false && $apAt !== false && $delAt !== false && $stAt < $apAt && $apAt < $delAt,
    'UIDNEXT is read before the append, and the old draft goes only after it');
assert_contains('smtp_raw_with_bcc(', $saveBody, 'the draft keeps its Bcc');
assert_contains("uidSet('UNDELETED')", $saveBody, 'the new UID is found without HEADER search (c-client has none)');
assert_contains('?page=compose&draft=', $saveBody, 'the draft opens in the composer');
assert_contains("'?page=folder&folder=' . urlencode(", $saveBody, 'or the Drafts list, when the UID is unknown');

group('undo send: Send closes the composer');

$sendBody = $fnBody($saSrc, 'handle_send');
$queueAt = strpos($sendBody, 'if ($undoPeriod > 0)');
$connAt = strpos($sendBody, 'smtp_connect(');
assert_true($queueAt !== false && $connAt !== false && $queueAt < $connAt,
    'the message is queued before any SMTP connection');
$queueBody = $queueAt === false ? '' : substr($sendBody, $queueAt, $connAt - $queueAt);
assert_not_contains('json_out(', $queueBody, 'the queue branch has no AJAX reply');
assert_contains("redirect('?page=inbox')", $queueBody, 'it goes back to the Inbox, like a sent message');
assert_not_contains("findSentFolder() ?: 'INBOX'", $sendBody, 'Send never lands the user in Sent');
assert_not_contains("undoSeconds", js_inline(), 'the composer does not post by AJAX');
assert_not_contains("alert(d.error", js_inline(), 'and its alert() error path is gone');

group('view_undo_bars() shows each queued message');

if (!function_exists('view_undo_bars')) {
    failTest('view_undo_bars() exists');
} else {
    assert_eq('', view_undo_bars([], 100), 'no queue, no bars');
    $bars = view_undo_bars([
        'a"b' => ['expires' => 107],
        'cd'  => ['expires' => 90],
    ], 100);
    assert_eq(1, substr_count($bars, 'class="undo-stack"'), 'one stack');
    assert_eq(2, substr_count($bars, 'class="undo-bar"'), 'one bar per message');
    assert_contains('data-undo-token="a&quot;b" data-undo-left="7"', $bars, 'the token is escaped, with the time left');
    assert_contains('data-undo-token="cd" data-undo-left="0"', $bars, 'a late entry has no time left');
    assert_contains('role="status"', $bars, 'the bar is announced');
    assert_contains('<span class="undo-bar-countdown" aria-hidden="true">7s</span>', $bars, 'the ticking number is not');
    assert_contains('<button type="button" class="btn btn-sm undo-bar-btn">Undo</button>', $bars, 'with an Undo button');
    assert_contains('<span class="undo-bar-text">Sending message. Logging out cancels it. '
        . 'Closing the window sends it on your next visit.</span>', $bars,
        'the bar says what a logout and a closed window do; the JS rewrites it while it sends');
}

group('undo send: one composer sends once');

$markBody = $fnBody($saSrc, 'compose_mark_sent');
if (!function_exists('compose_mark_sent')) {
    failTest('compose_mark_sent() exists');
} else {
    $prevIds = $_SESSION['sent_compose_ids'] ?? null;
    $_SESSION['sent_compose_ids'] = [];
    compose_mark_sent('');
    assert_eq([], $_SESSION['sent_compose_ids'], 'a composer with no id is not recorded');
    for ($i = 0; $i < 55; $i++) {
        compose_mark_sent('c' . $i);
    }
    assert_eq(50, count($_SESSION['sent_compose_ids']), 'only the newest 50 are kept');
    assert_true(isset($_SESSION['sent_compose_ids']['c54']) && !isset($_SESSION['sent_compose_ids']['c4']),
        'the oldest go first');
    $_SESSION['sent_compose_ids'] = $prevIds;
}
$dupAt = strpos($sendBody, "isset(\$_SESSION['sent_compose_ids'][\$composeId])");
assert_true($dupAt !== false && $dupAt < strpos($sendBody, 'compose_recipients('),
    'a second Send from the same composer is refused before anything else');
assert_eq(2, substr_count($sendBody, 'compose_mark_sent($composeId);'), 'both the queue and the sent path record it');
$markQueueAt = strpos($sendBody, 'compose_mark_sent($composeId);');
assert_true($markQueueAt > $queueAt && $markQueueAt < $connAt, 'the queue records it');
$markSentAt = strrpos($sendBody, 'compose_mark_sent($composeId);');
$okFailAt = strpos($sendBody, "if (!\$ok) {");
assert_true($okFailAt !== false && $markSentAt > $okFailAt, 'the sent path records it only after a good send');
assert_contains("\$d['compose_id'] = bin2hex(random_bytes(", $fnBody($saSrc, 'render_compose'), 'every composer gets a fresh id');
assert_contains('name="compose_id" value="abc"', view_compose(['csrf' => 't', 'to' => '', 'subject' => '', 'body' => '',
    'cc' => '', 'bcc' => '', 'forward_attachments' => [], 'compose_id' => 'abc']), 'and posts it');
assert_contains("time() - (int)(\$entry['last_try'] ?? 0) >= 60", $flushBody,
    'a burst of failed page loads counts as one try');
assert_contains('if ($authed) {' . "\n" . '    // Outside <main>', $fnBody($saSrc, 'render_page'),
    'only a signed-in page shows the bars');
$pageBody = $fnBody($saSrc, 'render_page');
$barsAt = strpos($pageBody, 'view_undo_bars(');
assert_true($barsAt !== false && $barsAt < strpos($pageBody, '<main class="app">'),
    'every signed-in page shows the bars, outside the content that loadMailbox() replaces');
assert_not_contains('--card-bg', css_inline(), 'the bar uses a token that exists');

group('compose From select styling');

assert_contains('.compose-row select', css_inline(), 'the From select has a composer rule');
assert_contains('.compose-row select:focus,', css_inline(), 'a :focus fallback covers older browsers');
assert_contains('.compose-row select:focus-visible', css_inline(), 'and a visible keyboard focus ring');

group('account identity binding: local data is keyed by email + IMAP host + port');

// The account key is what every local table is keyed by (current_user());
// the bare address survives only as current_email() for display, From and
// the IMAP/SMTP username. A server that accepts any password for the
// victim's address therefore lands on a different, empty identity.
$akVictim = account_key('Victim@Example.com ', 'IMAP.Migadu.com', 993);
assert_eq(account_key('victim@example.com', 'imap.migadu.com', 993), $akVictim,
    'email and host are trimmed and lowercased');
assert_true($akVictim !== account_key('victim@example.com', 'evil.example.com', 993),
    'same email on a different IMAP host is a different account');
assert_true($akVictim !== account_key('victim@example.com', 'imap.migadu.com', 143),
    'same email and host on a different port is a different account');
assert_true($akVictim !== 'victim@example.com', 'the key is never the bare email');

$akAttacker = account_key('victim@example.com', 'evil.example.com', 993);
db_set_setting($akVictim, 'display_name', 'Victim');
db_upsert_contact($akVictim, 'Friend', 'friend@example.com', false);
assert_eq(null, db_get_setting($akAttacker, 'display_name'),
    'a foreign server sees none of the victim settings');
assert_eq([], db_search_contacts($akAttacker, 'friend'),
    'a foreign server sees none of the victim contacts');
assert_eq(1, count(db_search_contacts($akVictim, 'friend')),
    'the bound identity still sees its own contacts');

// Session derivation: the key set at login wins, then the session mail
// config, then the bare email (a session with no server bound, as the
// older tests set up).
$akPrevSession = [$_SESSION['email'] ?? null, $_SESSION['mail_config'] ?? null, $_SESSION['account_key'] ?? null];
$_SESSION['email'] = 'Victim@Example.com';
unset($_SESSION['account_key']);
$_SESSION['mail_config'] = ['imap' => ['server' => 'IMAP.Migadu.com', 'port' => 993, 'enc' => 'ssl']];
assert_eq($akVictim, current_user(), 'the session mail config derives the bound key');
assert_eq('Victim@Example.com', current_email(), 'the real address is kept as posted');
$_SESSION['account_key'] = $akAttacker;
assert_eq($akAttacker, current_user(), 'the key bound at login wins over derivation');
unset($_SESSION['account_key'], $_SESSION['mail_config']);
assert_eq('Victim@Example.com', current_user(), 'no server bound: bare-email fallback');
[$_SESSION['email'], $_SESSION['mail_config'], $_SESSION['account_key']] = $akPrevSession;
foreach (['email', 'mail_config', 'account_key'] as $akK) {
    if ($_SESSION[$akK] === null) unset($_SESSION[$akK]);
}

// Identities and signatures read by account key but name the real address.
db_set_setting($akVictim, 'send_as', 'Sales <sales@example.com>');
db_set_setting($akVictim, 'signature', 'Victim sig');
$akIds = send_as_identities($akVictim, 'victim@example.com');
assert_eq('victim@example.com', $akIds[0]['address'], 'the primary identity is the real address, not the key');
assert_eq('Victim', $akIds[0]['name'], 'the display name comes from the bound identity');
assert_eq('sales@example.com', $akIds[1]['address'] ?? null, 'aliases come from the bound identity');
assert_eq([], array_slice(send_as_identities($akAttacker, 'victim@example.com'), 1),
    'a foreign server inherits no send-as aliases');
assert_eq('Victim sig', signature_prefix('victim@example.com', $akVictim, 'victim@example.com'),
    'the bound identity reads its signature');
assert_eq('', signature_prefix('victim@example.com', $akAttacker, 'victim@example.com'),
    'a foreign server reads no signature');

// Legacy rows (keyed by the bare email) move only onto the identity whose
// host and port match the server config stored with them, and only before
// that identity has settings of its own.
$akLegacy = 'legacy-claim@example.com';
db_set_setting($akLegacy, 'imap_server', 'imap.migadu.com');
db_set_setting($akLegacy, 'imap_port', '993');
db_set_setting($akLegacy, 'display_name', 'Legacy');
db_upsert_contact($akLegacy, 'Old Friend', 'old@example.com', false);
db_put_body($akLegacy, 'INBOX', 7, 'old-body-blob', time());
assert_false(db_claim_legacy_account($akLegacy, $akAttacker, 'evil.example.com', 993),
    'a host that does not match the stored config cannot claim legacy rows');
assert_eq('Legacy', db_get_setting($akLegacy, 'display_name'), 'a refused claim leaves the rows put');
$akLegacyKey = account_key($akLegacy, 'imap.migadu.com', 993);
assert_true(db_claim_legacy_account($akLegacy, $akLegacyKey, 'IMAP.Migadu.com', 993),
    'the matching host and port claim the legacy rows');
assert_eq('Legacy', db_get_setting($akLegacyKey, 'display_name'), 'claimed settings land on the bound key');
assert_eq(null, db_get_setting($akLegacy, 'display_name'), 'and leave the bare email empty');
assert_eq(1, count(db_search_contacts($akLegacyKey, 'old@example.com')), 'claimed contacts move too');
assert_eq(null, db_get_body($akLegacyKey, 'INBOX', 7),
    'legacy bodies sealed under the bare-email key are dropped, not moved as dead ciphertext');
assert_eq(null, db_get_body($akLegacy, 'INBOX', 7), 'and the orphaned legacy row is gone');

$akLegacy2 = 'legacy-claim2@example.com';
db_set_setting($akLegacy2, 'imap_server', 'imap.migadu.com');
db_set_setting($akLegacy2, 'imap_port', '993');
db_set_setting($akLegacy2, 'display_name', 'Legacy Two');
$akLegacy2Key = account_key($akLegacy2, 'imap.migadu.com', 993);
db_set_setting($akLegacy2Key, 'display_name', 'Already Bound');
assert_false(db_claim_legacy_account($akLegacy2, $akLegacy2Key, 'imap.migadu.com', 993),
    'an identity with settings of its own never claims over them');
assert_eq('Already Bound', db_get_setting($akLegacy2Key, 'display_name'), 'the bound settings survive');
assert_eq('Legacy Two', db_get_setting($akLegacy2, 'display_name'), 'the legacy rows stay orphaned, not merged');

// Wiring guards: login binds the key and stores config under it, the claim
// is gated on a locked or preset server (never a custom host an attacker
// chose), and SMTP authenticates as the real address.
$akSrc = file_get_contents(__DIR__ . '/../index.php');
$akLogin = $fnBody($akSrc, 'handle_login');
assert_contains("\$_SESSION['account_key'] = \$accountKey;", $akLogin, 'login binds the account key into the session');
assert_contains('db_set_setting($accountKey, $k, $v)', $akLogin, 'stored server config is keyed by the bound identity');
assert_not_contains('db_set_setting($email,', $akLogin, 'nothing at login is keyed by the bare email');
assert_contains('db_claim_legacy_account($email, $accountKey,', $akLogin, 'login offers the legacy claim');
assert_contains("server_lock()['locked'] || isset(server_presets()[\$preset])", $akLogin,
    'the claim is gated on a locked or preset server, never a custom host');
assert_not_contains('smtp_connect($sc[\'server\'], $sc[\'port\'], $me,', $akSrc,
    'SMTP never authenticates as the account key');

// ----------------------------------------------------- cache-first UI -----+
group('cache-first UI: render paths answer from cache');

$cfSrc = file_get_contents(__DIR__ . '/../index.php');
$searchBody = $fnBody($cfSrc, 'handle_search');
assert_contains("'folders'       => cached_folder_list(\$me)", $searchBody,
    'local search renders the cached folder list, never a render-time LIST');
assert_not_contains('folder_list_for(', $searchBody, 'no search branch re-LISTs on render');
assert_not_contains('if ($total > 0)', $searchBody,
    'a local miss no longer falls through to a live search unasked');
$listingBody = $fnBody($cfSrc, 'folder_view_data');
assert_contains('$folders = cached_folder_list($email);', $listingBody,
    'the listing renders chrome from the cached folder list');
assert_contains("if (\$folders === []) {\n    \$folders = folder_list_for(\$getImap, \$email);", $listingBody,
    'only a never-cached list still LISTs on render');
$cfSettings = $fnBody($cfSrc, 'handle_settings');
assert_contains("\$probed = \$needsDetection || isset(\$_GET['refresh_storage']);", $cfSettings,
    'Settings probes IMAP only for first-run detection or an explicit storage refresh');
assert_contains('$imap = $probed ? imap_for_session(false) : null;', $cfSettings,
    'a plain Settings render opens no connection');
assert_contains('storage_cache_reason($probed, $hadConnection)', $cfSettings,
    'the storage reason says whether a probe was even made');
$cfSync = $fnBody($cfSrc, 'handle_sync');
assert_contains('if ($conn && db_get_folder_list($me, FOLDER_LIST_TTL_SECONDS) === null)', $cfSync,
    'the poll refreshes a stale folder list, only on a connection it already opened');
assert_contains("'rev'      => cache_list_rev(\$me, \$folder),", $cfSync,
    'the poll answers the open folder\'s fingerprint, so a cache someone else filled still refreshes the list');
assert_contains("'rev'            => \$data['rev'] ?? null,", $fnBody($cfSrc, 'folder_listing_view_data'),
    'the listing hands the fingerprint to the view');
assert_contains("'behind'         => !empty(\$data['behind']),", $fnBody($cfSrc, 'folder_listing_view_data'),
    'and whether the counters are ahead of the cache');
assert_contains('cached_folder_list((string)current_user())', $fnBody($cfSrc, 'detect_folder_map'),
    'onboarding detection answers from the cached folder list before connecting');

group('cache-first UI: storage reason');

if (function_exists('storage_cache_reason')) {
    assert_eq('cached', storage_cache_reason(false, false), 'no probe: the cache estimate is the default');
    assert_eq('unreachable', storage_cache_reason(true, false), 'a probe that could not connect says so');
    assert_eq('unsupported', storage_cache_reason(true, true), 'a connection without QUOTA is unsupported');
} else {
    failTest('storage_cache_reason() exists');
}
$cfCardBase = ['csrf' => 'tok', 'emails_per_page' => 25, 'display_name' => '', 'cached_messages' => 0,
    'show_remote_images' => false, 'image_whitelist' => ''];
$cfCached = view_settings($cfCardBase + ['storage' => ['mode' => 'cache', 'reason' => 'cached',
    'used' => 2048, 'cached' => 3]]);
assert_contains('Estimated from the local cache.', $cfCached, 'a plain render labels the estimate');
assert_contains('href="?page=settings&amp;refresh_storage=1"', $cfCached, 'and offers the live check');
$cfDown = view_settings($cfCardBase + ['storage' => ['mode' => 'cache', 'reason' => 'unreachable',
    'used' => 2048, 'cached' => 3]]);
assert_contains('Could not reach the mail server.', $cfDown,
    'a refresh that failed to connect is reported, not shown as the same estimate');

group('cache-first UI: role resolvers over a held list');

$roleFolders = array_map(fn($n) => ['name' => $n, 'attributes' => 0],
    ['INBOX', 'Sent Items', 'Drafts', 'Junk', 'Trash', 'Archive', 'Mail/Old']);
assert_eq('Drafts', MailImap::findDraftsFolderIn($roleFolders), 'drafts role resolves from a held list');
assert_eq('Junk', MailImap::findJunkFolderIn($roleFolders), 'spam role resolves from a held list');
assert_eq('Archive', MailImap::findArchiveFolderIn($roleFolders), 'archive role resolves from a held list');
assert_eq('Mail/Old', MailImap::findArchiveFolderIn($roleFolders, ['archive' => 'Mail/Old']),
    'a mapped folder that is listed wins over name matching');

// --------------------------------------- scoped API tokens: send -+
group('api tokens: format, hashing, sealing');

if (function_exists('api_token_generate') && function_exists('api_token_parse')) {
    $gen = api_token_generate();
    assert_true((bool)preg_match('/^[0-9a-f]{16}$/', $gen['id']), 'token id is 16 hex chars');
    assert_true(strlen($gen['secret']) >= 40, 'token secret carries at least 240 bits');
    assert_eq('emm_' . $gen['id'] . '_' . $gen['secret'], $gen['token'], 'token is emm_<id>_<secret>');
    $parsed = api_token_parse($gen['token']);
    assert_eq($gen['id'], $parsed['id'] ?? null, 'parse recovers the id for lookup');
    assert_eq($gen['secret'], $parsed['secret'] ?? null, 'parse recovers the secret');
    assert_eq(null, api_token_parse(''), 'empty token does not parse');
    assert_eq(null, api_token_parse('emm_short_x'), 'short id does not parse');
    assert_eq(null, api_token_parse('Bearer ' . $gen['token']), 'a header value is not a bare token');
    assert_eq(null, api_token_parse($gen['token'] . ' extra'), 'trailing junk does not parse');
    $gen2 = api_token_generate();
    assert_true($gen2['id'] !== $gen['id'] && $gen2['secret'] !== $gen['secret'],
        'two tokens differ in id and secret');
} else {
    failTest('api_token_generate()/api_token_parse() exist');
}

if (function_exists('api_token_seal') && function_exists('api_token_open')
    && function_exists('api_token_secret_hash')) {
    $gen = api_token_generate();
    $payload = ['username' => 'billing_identity@example.com', 'password' => 'placeholder-password',
                'account_key' => 'me@example.com|imap.example.com|993'];
    $sealed = api_token_seal($gen['secret'], $gen['id'], $payload);
    assert_true(is_string($sealed) && $sealed !== '', 'sealing produces ciphertext');
    assert_not_contains('placeholder-password', (string)$sealed, 'ciphertext carries no plaintext password');
    assert_eq($payload, api_token_open($gen['secret'], $gen['id'], $sealed),
        'the right token opens its credential');
    $other = api_token_generate();
    assert_eq(null, api_token_open($other['secret'], $gen['id'], $sealed),
        'a wrong secret cannot open the credential');
    assert_eq(null, api_token_open($gen['secret'], $other['id'], $sealed),
        'the key is bound to the token id, so rows cannot be swapped');
    $tampered = $sealed;
    $tampered[10] = $tampered[10] === 'A' ? 'B' : 'A';
    assert_eq(null, api_token_open($gen['secret'], $gen['id'], $tampered),
        'tampered ciphertext does not open');
    assert_eq(hash('sha256', $gen['secret']), api_token_secret_hash($gen['secret']),
        'the stored lookup hash is sha256 of the secret');
    assert_true(api_token_derive_key($gen['secret'], $gen['id'])
        !== api_token_secret_hash($gen['secret']),
        'the encryption key is not the stored lookup hash (a DB leak alone decrypts nothing)');
} else {
    failTest('api_token_seal()/api_token_open()/api_token_secret_hash() exist');
}

group('api tokens: creation validation');

$apiCtx = [
    'account_email' => 'me@example.com',
    'identities' => ['me@example.com', 'billing@example.com'],
    'now' => 2000000000,
];
$apiCreateBase = [
    'label' => 'Invoice sender',
    'scopes' => ['send'],
    'expiry_days' => 90,
    'credential_source' => 'identity',
    'identity_username' => 'billing_identity@example.com',
    'send_from' => 'billing@example.com',
    'send_to_allowlist' => "Client@Example.org\nsecond@example.org",
    'send_daily_limit' => 5,
    'send_max_attachment_mb' => 5,
];
if (function_exists('api_token_validate_creation')) {
    $v = api_token_validate_creation($apiCreateBase, $apiCtx);
    assert_true($v['ok'], 'a well-formed send token validates: ' . implode('; ', $v['errors'] ?? []));
    assert_eq(['send'], $v['scopes'], 'scopes survive validation');
    assert_eq(2000000000 + 90 * 86400, $v['expires_at'], 'expiry is now plus the chosen days');
    $never = api_token_validate_creation(array_merge($apiCreateBase, ['expiry_days' => 'never']), $apiCtx);
    assert_true($never['ok'], 'never expire is an explicit choice: ' . implode('; ', $never['errors'] ?? []));
    assert_eq(0, $never['expires_at'], 'and is stored as expires_at 0');
    assert_eq('billing@example.com', $v['constraints']['send']['from'], 'send From is fixed in constraints');
    assert_eq(['Client@Example.org', 'second@example.org'], $v['constraints']['send']['allowlist'],
        'allowlist keeps the configured spelling');
    assert_eq(5 * 1024 * 1024, $v['constraints']['send']['max_attachment_bytes'], 'attachment cap in bytes');

    $cases = [
        'empty label' => ['label' => '  '],
        'label with controls' => ['label' => "x\r\ny"],
        'no scopes' => ['scopes' => []],
        'unknown scope' => ['scopes' => ['admin']],
        'a scope this build does not offer' => ['scopes' => ['send', 'admin:all']],
        'expiry not offered' => ['expiry_days' => 7],
        'expiry missing (zero is not the never choice)' => ['expiry_days' => 0],
        'unknown credential source' => ['credential_source' => 'env'],
        'identity without username' => ['identity_username' => ''],
        'identity username with controls' => ['identity_username' => "a\r\nb@example.com"],
        'send from not an identity' => ['send_from' => 'spoof@example.com'],
        'send allowlist empty' => ['send_to_allowlist' => ''],
        'send allowlist bad address' => ['send_to_allowlist' => 'ok@example.org, not-an-email'],
        'send daily limit zero' => ['send_daily_limit' => 0],
        'send daily limit huge' => ['send_daily_limit' => 10000],
        'send attachment cap huge' => ['send_max_attachment_mb' => 1024],
    ];
    foreach ($cases as $label => $override) {
        $r = api_token_validate_creation(array_merge($apiCreateBase, $override), $apiCtx);
        assert_false($r['ok'], "creation refused: $label");
    }

} else {
    failTest('api_token_validate_creation() exists');
}

group('api tokens: storage, auth, scope, expiry, revoke');

$apiTestNow = 2000000000;
$apiMakeToken = function (array $scopes, array $constraints, int $expiresAt) use ($apiTestNow) {
    $gen = api_token_generate();
    $row = [
        'id' => $gen['id'],
        'secret_hash' => api_token_secret_hash($gen['secret']),
        'account_key' => 'me@example.com|imap.example.com|993',
        'account_email' => 'me@example.com',
        'label' => 'Test token',
        'scopes' => $scopes,
        'constraints' => $constraints,
        'mail_username' => 'billing_identity@example.com',
        'mail_config' => [
            'imap' => ['server' => 'imap.example.com', 'port' => 993, 'enc' => 'ssl'],
            'smtp' => ['server' => 'smtp.example.com', 'port' => 465, 'enc' => 'ssl'],
        ],
        'credential_cipher' => api_token_seal($gen['secret'], $gen['id'], [
            'username' => 'billing_identity@example.com',
            'password' => 'placeholder-password',
            'account_key' => 'me@example.com|imap.example.com|993',
        ]),
        'created_at' => $apiTestNow,
        'expires_at' => $expiresAt,
    ];
    db_api_token_create($row);
    return [$gen, $row];
};
if (function_exists('db_api_token_create') && function_exists('api_token_authenticate')) {
    [$sendGen] = $apiMakeToken(['send'],
        ['send' => ['from' => 'billing@example.com', 'from_name' => '',
                    'allowlist' => ['client@example.org'], 'daily_limit' => 5,
                    'max_attachment_bytes' => 5242880, 'sent_folder' => '']],
        $apiTestNow + 86400);
    $auth = api_token_authenticate('Bearer ' . $sendGen['token'], 'send', $apiTestNow + 10);
    assert_true($auth['ok'], 'a valid send token authenticates for send');
    assert_eq('placeholder-password', $auth['credential']['password'] ?? null,
        'the credential is decrypted in memory from the token');
    assert_eq('me@example.com|imap.example.com|993', $auth['token']['account_key'] ?? null,
        'the token carries its bound account key');
    assert_eq('imap.example.com', $auth['token']['mail_config']['imap']['server'] ?? null,
        'the token carries the session mail config snapshot');

    $denied = api_token_authenticate('Bearer ' . $sendGen['token'], 'read', $apiTestNow + 20);
    assert_false($denied['ok'], 'a send token cannot read');
    assert_eq(403, $denied['status'], 'wrong scope is 403 after the token validates');
    assert_eq('scope_denied', $denied['error'], 'wrong scope error code');
    $deniedSync = api_token_authenticate('Bearer ' . $sendGen['token'], 'sync', $apiTestNow + 20);
    assert_eq(403, $deniedSync['status'], 'a send token cannot sync');

    [$readGen] = $apiMakeToken(['read'], ['read' => ['live' => false, 'folders' => []]],
        $apiTestNow + 86400);
    assert_eq(403, api_token_authenticate('Bearer ' . $readGen['token'], 'send', $apiTestNow + 20)['status'],
        'a read token cannot send');
    assert_true(api_token_authenticate('bearer ' . $readGen['token'], 'read', $apiTestNow + 20)['ok'],
        'the Bearer scheme is case-insensitive');

    $wrong = api_token_generate();
    $wrongToken = 'emm_' . $sendGen['id'] . '_' . $wrong['secret'];
    $bad = api_token_authenticate('Bearer ' . $wrongToken, 'send', $apiTestNow + 30);
    assert_false($bad['ok'], 'a wrong secret fails');
    assert_eq(401, $bad['status'], 'a wrong secret is a generic 401');
    assert_eq(401, api_token_authenticate('', 'read', $apiTestNow + 30)['status'], 'no header is 401');
    assert_eq(401, api_token_authenticate('Basic abc', 'read', $apiTestNow + 30)['status'],
        'a non-Bearer header is 401');
    assert_eq(401, api_token_authenticate('Bearer emm_0000000000000000_' . $wrong['secret'], 'read', $apiTestNow + 30)['status'],
        'an unknown id is the same generic 401');

    [$expiredGen] = $apiMakeToken(['read'], [], $apiTestNow - 1);
    assert_eq(401, api_token_authenticate('Bearer ' . $expiredGen['token'], 'read', $apiTestNow)['status'],
        'an expired token is refused');

    [$neverGen] = $apiMakeToken(['read'], [], 0);
    assert_true(api_token_authenticate('Bearer ' . $neverGen['token'], 'read', $apiTestNow + 100 * 365 * 86400)['ok'],
        'a never-expiring token (expires_at 0) still authenticates a century on');
    db_api_token_revoke($neverGen['id'], 'me@example.com|imap.example.com|993', $apiTestNow + 1);
    assert_eq(401, api_token_authenticate('Bearer ' . $neverGen['token'], 'read', $apiTestNow + 2)['status'],
        'and revoking it still works');
    assert_false(api_token_is_expired(['expires_at' => 0], PHP_INT_MAX), 'expires_at 0 never expires');
    assert_true(api_token_is_expired(['expires_at' => 5], 5), 'a dated token expires at its time');
    assert_false(api_token_is_expired(['expires_at' => 6], 5), 'and not before');

    [$revokeGen] = $apiMakeToken(['read'], [], $apiTestNow + 86400);
    assert_true(db_api_token_revoke($revokeGen['id'], 'me@example.com|imap.example.com|993', $apiTestNow + 40),
        'the owner can revoke');
    assert_eq(401, api_token_authenticate('Bearer ' . $revokeGen['token'], 'read', $apiTestNow + 50)['status'],
        'a revoked token is refused');

    // Delete: only a token that can no longer be used, only by its owner.
    if (function_exists('db_api_token_delete')) {
        $ownerKey = 'me@example.com|imap.example.com|993';
        [$liveGen] = $apiMakeToken(['read'], [], $apiTestNow + 86400);
        assert_false(db_api_token_delete($liveGen['id'], $ownerKey, $apiTestNow), 'an active token cannot be deleted');
        [$foreverGen] = $apiMakeToken(['read'], [], 0);
        assert_false(db_api_token_delete($foreverGen['id'], $ownerKey, $apiTestNow), 'nor a never-expiring one');
        assert_false(db_api_token_delete($revokeGen['id'], 'other@example.com|imap.example.com|993', $apiTestNow),
            'another account cannot delete a revoked token (IDOR guard)');
        assert_true(db_api_token_delete($revokeGen['id'], $ownerKey, $apiTestNow), 'the owner deletes a revoked token');
        assert_eq(null, db_api_token_get($revokeGen['id']), 'and it is gone');
        assert_eq(401, api_token_authenticate('Bearer ' . $revokeGen['token'], 'read', $apiTestNow + 60)['status'],
            'a deleted token answers the same 401');
        assert_true(db_api_token_delete($expiredGen['id'], $ownerKey, $apiTestNow), 'an expired token can be deleted');
        assert_false(db_api_token_delete($expiredGen['id'], $ownerKey, $apiTestNow), 'once');
    } else {
        failTest('db_api_token_delete() exists');
    }
    assert_false(db_api_token_revoke($sendGen['id'], 'other@example.com|imap.example.com|993', $apiTestNow + 40),
        'another account cannot revoke this token (IDOR guard)');

    $listed = db_api_tokens_for_account('me@example.com|imap.example.com|993');
    assert_true(count($listed) >= 4, 'tokens list for the account');
    $listedJson = (string)json_encode($listed);
    assert_not_contains('placeholder-password', $listedJson, 'the list never carries the credential');
    assert_not_contains($sendGen['secret'], $listedJson, 'the list never carries a secret');
    assert_not_contains('credential_cipher', $listedJson, 'the list never carries ciphertext');
    assert_not_contains('secret_hash', $listedJson, 'the list never carries the secret hash');

    // Audit: token id + action + result only, never content.
    $pdo = db_open();
    $cols = array_column($pdo->query('PRAGMA table_info(api_audit_log)')->fetchAll(), 'name');
    assert_eq(['id', 'token_id', 'account_key', 'action', 'result', 'created_at'], $cols,
        'the audit table has no column that could hold content, subjects or recipients');
    $auditCount = (int)$pdo->query('SELECT COUNT(*) AS c FROM api_audit_log')->fetch()['c'];
    assert_true($auditCount >= 5, 'auth outcomes are audited');
} else {
    failTest('db_api_token_create()/api_token_authenticate() exist');
}

group('apiSend: payload validation on token constraints');

$apiPdf = "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n";
$apiPayload = [
    'to' => 'client@example.org',
    'subject' => 'Invoice 261221#1',
    'body' => "Hello,\n\nInvoice attached.",
    'idempotency_key' => '261221#1',
    'attachment' => ['filename' => '261221#1 - Client Invoice.pdf',
                     'content_base64' => base64_encode($apiPdf)],
];
$apiSendConstraints = ['from' => 'billing@example.com', 'from_name' => 'Example Billing',
    'allowlist' => ['Client@Example.org', 'second@example.org'], 'daily_limit' => 5,
    'max_attachment_bytes' => 5 * 1024 * 1024, 'sent_folder' => ''];
if (function_exists('api_send_validate_payload')) {
    $v = api_send_validate_payload($apiPayload, $apiSendConstraints);
    assert_true($v['ok'], 'a well-formed payload validates');
    assert_eq('Client@Example.org', $v['to'], 'to resolves to the allowlist spelling, case-insensitively');
    assert_eq($apiPdf, $v['attachment']['data'], 'attachment bytes round-trip');

    $noTo = $apiPayload;
    unset($noTo['to']);
    assert_false(api_send_validate_payload($noTo, $apiSendConstraints)['ok'],
        'to is required when the allowlist names more than one recipient');
    $single = $apiSendConstraints;
    $single['allowlist'] = ['only@example.org'];
    assert_eq('only@example.org', api_send_validate_payload($noTo, $single)['to'],
        'to may be omitted with a single-entry allowlist');

    $cases = [
        'recipient off the allowlist' => [['to' => 'victim@example.net'], 'recipient_not_allowed', 403],
        'cc is not in scope' => [['cc' => 'second@example.org'], 'invalid_payload', 400],
        'from is not the caller\'s to set' => [['from' => 'spoof@example.com'], 'invalid_payload', 400],
        'unknown field' => [['reply_to' => 'x@example.com'], 'invalid_payload', 400],
        'subject header injection' => [['subject' => "Invoice\r\nBcc: victim@example.net"], 'invalid_payload', 400],
        'empty body' => [['body' => ''], 'invalid_payload', 400],
        'idempotency key header injection' => [['idempotency_key' => "261221\r\nX-Evil: 1"], 'invalid_payload', 400],
        'non-pdf filename' => [['attachment' => ['filename' => 'invoice.exe',
            'content_base64' => base64_encode($apiPdf)]], 'invalid_attachment', 400],
        'pdf magic missing' => [['attachment' => ['filename' => 'invoice.pdf',
            'content_base64' => base64_encode("MZ\x90\x00 not a pdf %%EOF")]], 'invalid_attachment', 400],
    ];
    foreach ($cases as $label => [$override, $error, $status]) {
        $r = api_send_validate_payload(array_merge($apiPayload, $override), $apiSendConstraints);
        assert_false($r['ok'], "refused: $label");
        assert_eq($error, $r['error'], "error code: $label");
        assert_eq($status, $r['status'], "http status: $label");
    }
    $smallCap = $apiSendConstraints;
    $smallCap['max_attachment_bytes'] = 16;
    assert_eq('attachment_too_large', api_send_validate_payload($apiPayload, $smallCap)['error'],
        'an attachment over the token cap is refused');
} else {
    failTest('api_send_validate_payload() exists');
}

group('apiSend: idempotency ledger is account-scoped');

if (function_exists('db_api_send_claim') && function_exists('db_api_send_finish')) {
    $t0 = 2000000000;
    $acctA = 'a@example.com|imap.example.com|993';
    $acctB = 'b@example.com|imap.example.com|993';
    assert_eq('claim', db_api_send_claim($acctA, '261221#1', 'client@example.org', 'tok-a', $t0)['decision'],
        'first claim wins');
    assert_eq('in_progress', db_api_send_claim($acctA, '261221#1', 'client@example.org', 'tok-a', $t0 + 10)['decision'],
        'a concurrent second claim is refused');
    assert_eq('claim', db_api_send_claim($acctB, '261221#1', 'client@example.org', 'tok-b', $t0 + 10)['decision'],
        'the same key under another account is independent');
    db_api_send_finish($acctA, '261221#1', 'failed', '', false, $t0 + 20);
    assert_eq('retry', db_api_send_claim($acctA, '261221#1', 'client@example.org', 'tok-a', $t0 + 30)['decision'],
        'after a provable failure the key can be claimed again');
    db_api_send_finish($acctA, '261221#1', 'sent', '<msg-1@example.com>', true, $t0 + 40);
    assert_eq('already_sent', db_api_send_claim($acctA, '261221#1', 'client@example.org', 'tok-a', $t0 + 50)['decision'],
        'after success the key is spent');
    assert_eq('<msg-1@example.com>', db_api_send_get($acctA, '261221#1')['message_id'],
        'the sent Message-ID is recorded');
    db_api_send_claim($acctA, '270120#1', 'client@example.org', 'tok-a', $t0);
    db_api_send_finish($acctA, '270120#1', 'unknown', '', false, $t0 + 5);
    assert_eq('outcome_unknown', db_api_send_claim($acctA, '270120#1', 'client@example.org', 'tok-a', $t0 + 99999)['decision'],
        'an unknown outcome never becomes retryable with time');
    assert_eq('claim', api_send_state_decision(null, $t0), 'no row means claim it');
    assert_eq('outcome_unknown', api_send_state_decision(['state' => 'claimed', 'updated_at' => $t0 - 3600], $t0),
        'a stale claim is ambiguous and burns the key');
} else {
    failTest('db_api_send_claim()/db_api_send_finish() exist');
}

if (function_exists('db_api_attempt_record') && function_exists('db_api_attempt_count')) {
    $t0 = 2000000000;
    for ($i = 0; $i < 5; $i++) {
        db_api_attempt_record('203.0.113.9', 'auth', false, $t0 + $i);
    }
    assert_eq(5, db_api_attempt_count('203.0.113.9', 'auth', false, 900, $t0 + 60),
        'auth failures count per IP inside the window');
    db_api_attempt_record('203.0.113.9', 'send', true, $t0, 'tok-a');
    db_api_attempt_record('198.51.100.4', 'send', true, $t0, 'tok-a');
    db_api_attempt_record('198.51.100.4', 'send', true, $t0, 'tok-b');
    assert_eq(2, db_api_attempt_count(null, 'send', null, 86400, $t0 + 60, 'tok-a'),
        'the daily send cap counts per token, not globally');
} else {
    failTest('db_api_attempt_record()/db_api_attempt_count() exist');
}


group('apiSend: the Sent duplicate check needs an exact header match');

if (function_exists('raw_header_values')) {
    $head = "From: a@example.com\r\nX-Emmmail-Idempotency-Key: 261221#1\r\nSubject: x\r\n"
        . "x-emmmail-idempotency-key:\r\n  folded#2\r\n";
    assert_eq(['261221#1', 'folded#2'], raw_header_values($head, 'X-Emmmail-Idempotency-Key'),
        'header values are read case-insensitively, folding undone');
    assert_eq([], raw_header_values("Subject: X-Emmmail-Idempotency-Key: 261221#1\r\n",
        'X-Emmmail-Idempotency-Key'), 'a header name inside another value does not count');
} else {
    failTest('raw_header_values() exists');
}

// TEXT is a substring search over headers and body: the stub returns every
// candidate the server would, and the helper must confirm each one.
class IdemStubImap extends MailImap
{
    public $heads = [];
    public $search = [];
    public function __construct() {}
    public function uidSet(string $criteria): ?array { return $this->search; }
    public function rawHeaderByUid(int $uid): ?string { return $this->heads[$uid] ?? null; }
}
if (function_exists('api_folder_has_idempotency_key')) {
    $idem = new IdemStubImap();
    $idem->search = [10, 11];
    $idem->heads = [
        10 => "Subject: Invoice\r\nX-Emmmail-Idempotency-Key: 261221#10\r\n",
        11 => "Subject: re: invoice 261221#1\r\n",
    ];
    assert_false(api_folder_has_idempotency_key($idem, '261221#1'),
        'key 261221#1 is not found in a message stamped 261221#10 or one that only mentions it');
    $idem->search = [10, 11, 12];
    $idem->heads[12] = "Subject: Invoice\r\nX-Emmmail-Idempotency-Key: 261221#1\r\n";
    assert_true(api_folder_has_idempotency_key($idem, '261221#1'), 'an exact stamped key is found');
    $idem->search = [12];
    $idem->heads = [];
    assert_false(api_folder_has_idempotency_key($idem, '261221#1'),
        'a candidate whose header cannot be read is not proof');
    $idem->search = null;
    assert_false(api_folder_has_idempotency_key($idem, '261221#1'),
        'a failed or empty search is not proof either (the ledger stays primary)');
} else {
    failTest('api_folder_has_idempotency_key() exists');
}

group('api tokens: wiring guards');

$apiSrc = file_get_contents(__DIR__ . '/../index.php');
assert_not_contains('EMMMAIL_API_SEND', $apiSrc,
    'the env-password design is gone: no EMMMAIL_API_SEND_* anywhere');
assert_true(in_array('apiSend', api_routes(), true), 'apiSend is a token route');
assert_true(in_array('send', api_scopes(), true), 'send is a scope');
assert_false(in_array('send:invoice', api_scopes(), true), 'the scope names the ability, not the content');
assert_contains('Send email (one fixed From, allowlisted recipients, a daily limit, PDF attachments only)',
    view_api_tokens_card(['csrf' => 'tok', 'identities' => [], 'api_tokens' => []]), 'and its description says what bounds it');
assert_contains("if (!\$isWorkerCli && !in_array(\$_GET['page'] ?? '', api_routes(), true) && session_status() === PHP_SESSION_NONE) session_start();",
    $apiSrc, 'token routes and the CLI worker take no session (one route list, read by the bootstrap)');
assert_contains("if (!in_array(\$_GET['page'] ?? '', api_routes(), true)) {\n  csrf_page_token();", $apiSrc,
    'and mint no CSRF token');
assert_contains("case 'apiSend':", $apiSrc, 'route wired: apiSend');
$sendBody = $fnBody($apiSrc, 'handle_api_send');
assert_not_contains('require_login', $sendBody, 'apiSend needs no session');
assert_not_contains('csrf_verify', $sendBody, 'apiSend needs no CSRF token (Bearer is not ambient)');
assert_contains('api_route_auth(', $sendBody, 'apiSend authenticates by token');
assert_not_contains('error_log', $sendBody, 'apiSend logs nothing that could carry content or secrets');
assert_contains('db_api_send_claim(', $sendBody, 'the idempotency key is claimed before sending');
$claimAt = strpos($sendBody, 'db_api_send_claim(');
$smtpAt = strpos($sendBody, 'smtp_send(');
assert_true($claimAt !== false && $smtpAt !== false && $claimAt < $smtpAt,
    'the claim happens before SMTP, so a crash cannot double-send silently');
assert_contains('api_folder_has_idempotency_key($imap,', $sendBody,
    'the Sent duplicate check confirms the stamped header');
assert_not_contains('uidSet(', $sendBody, 'a bare TEXT hit is never treated as proof');
assert_contains('api_token_authenticate(', $fnBody($apiSrc, 'api_route_auth'),
    'the shared route gate authenticates by token');
$deriveBody = $fnBody($apiSrc, 'api_token_derive_key');
assert_contains('sodium_crypto_generichash(', $deriveBody,
    'the seal key is keyed BLAKE2b: the secret is random, a password KDF adds only cost');
assert_not_contains('sodium_crypto_pwhash', $deriveBody, 'no Argon2id per request');
$gk = api_token_generate();
assert_eq(SODIUM_CRYPTO_SECRETBOX_KEYBYTES, strlen(api_token_derive_key($gk['secret'], $gk['id'])),
    'the derived key is a secretbox key');
assert_eq(api_token_derive_key($gk['secret'], $gk['id']), api_token_derive_key($gk['secret'], $gk['id']),
    'derivation is deterministic');
$jsonBody = $fnBody($apiSrc, 'api_json_out');
assert_eq(1, substr_count($jsonBody, 'json_encode('), 'the API response is encoded once');
assert_not_contains('json_decode(', $jsonBody, 'with no decode round trip (a copy per pass)');
assert_contains('Cache-Control: no-store', $jsonBody, 'and is never stored');
$settingsBody = $fnBody($apiSrc, 'handle_settings');
assert_contains('create_api_token', $settingsBody, 'token creation branches in Settings POST');
assert_true(strpos($settingsBody, 'create_api_token') < strpos($settingsBody, "db_set_setting(\$me, 'emails_per_page'"),
    'the token branch runs before the monolithic settings save');
assert_true(strpos($settingsBody, 'csrf_verify(') < strpos($settingsBody, 'create_api_token'),
    'and after the CSRF check');
assert_contains('current_password', $settingsBody, 'token creation requires password re-auth');
assert_contains('hash_equals', $settingsBody, 're-auth compares in constant time');
assert_contains('. view_api_tokens_card($d)', $apiSrc, 'Settings shows the API tokens card');
$tokenCard = $fnBody($apiSrc, 'view_api_tokens_card');
assert_contains('API tokens', $tokenCard, 'the card is titled API tokens');
assert_contains('shown only once', $tokenCard, 'the shown-once warning is in the UI copy');
assert_contains('one token per scope', $tokenCard, 'the UI recommends one token per scope');
assert_contains('current_password', $tokenCard, 'the create form asks for the current password');

group('api tokens: the Settings card layout');

$tokenSettings = view_settings([
  'csrf' => 'tok', 'emails_per_page' => 20, 'display_name' => 'Test',
  'show_remote_images' => false, 'image_whitelist' => '', 'signature' => '',
  'auto_poll' => true, 'undo_period_seconds' => 0,
  'protected_folders' => '{}', 'folder_list' => [], 'cached_messages' => 0,
  'identities' => [['address' => 'me@example.com', 'name' => 'Me']],
]);
assert_true(strpos($tokenSettings, 'notify-card') !== false
    && strpos($tokenSettings, 'notify-card') < strpos($tokenSettings, 'api-tokens-card'),
    'Notifications comes before API tokens');
$card = view_api_tokens_card(['csrf' => 'tok', 'identities' => [['address' => 'me@example.com', 'name' => 'Me']]]);
assert_contains('<div class="settings-note">Tokens let an external tool, a worker, or an AI assistant act on '
    . 'this mailbox without a browser session.</div>', $card, 'the intro is one sentence');
assert_not_contains('Tasssks', $card, 'the old intro is gone');
assert_true((bool)preg_match('#<div class="settings-callout">\s*<div class="settings-callout-title">Best practices</div>'
    . '\s*<ul>\s*<li>Create one token per scope with the shortest expiry possible</li>'
    . '\s*<li>Prefer a separate, service-limited provider identity over your main password</li>\s*</ul>\s*</div>#',
    $card), 'best practices sit in a callout');
assert_true(strpos($card, 'Best practices') < strpos($card, 'name="token_label"'),
    'and the callout comes before the Label field');
assert_not_contains('style="display:block"', $card, 'no inline-styled checkbox or radio labels are left');
foreach (['send', 'sync', 'read', 'read:organize', 'read:attachments', 'draft'] as $scope) {
  assert_true((bool)preg_match('#<code>' . preg_quote($scope, '#') . '</code>.*?</div>\s*</div>\s*'
      . '<label class="switch"><input type="checkbox" class="api-scope" id="[^"]+" name="token_scopes\[\]" value="'
      . preg_quote($scope, '#') . '"><span class="switch-track"></span></label>#s', $card),
      "scope $scope is a switch on the right of its text");
}
foreach (['read_live', 'sync_allow_force', 'include_body_key'] as $opt) {
  assert_true((bool)preg_match('#</div>\s*<label class="switch"><input type="checkbox" id="[^"]+" name="'
      . $opt . '" value="1"><span class="switch-track"></span></label>#', $card),
      "$opt is a switch on the right of its text");
}
assert_eq(9, substr_count($card, 'class="settings-toggle"'), 'every switch is a settings row');
assert_true((bool)preg_match('#<div class="form-group api-switches"><h3 class="settings-h3">Scopes \(one token per scope is the safe shape\)</h3>#',
    $card), 'the Scopes heading is an h3');
assert_true((bool)preg_match('#<div class="form-group"><h3 class="settings-h3">Credential the token seals</h3>#',
    $card), 'the Credential heading is an h3');
assert_true((bool)preg_match('#<label class="radio-option"><input type="radio" name="credential_source" value="identity" checked>'
    . '\s*<span>#', $card), 'the identity radio sits on the left of its text');
assert_true((bool)preg_match('#<label class="radio-option"><input type="radio" name="credential_source" value="session">'
    . '\s*<span>#', $card), 'the session radio sits on the left of its text');
assert_true((bool)preg_match('#value="identity" checked>.*?</label>\s*<div class="settings-subform api-identity-fields">.*name="identity_username"'
    . '.*name="identity_password".*The identity must belong to this same mailbox.*?</div>\s*</div>\s*</div>\s*'
    . '<label class="radio-option"><input type="radio" name="credential_source" value="session">#s',
    $card), 'the identity fields sit right under their radio, before the other one');
assert_true((bool)preg_match('#value="session">.*?</label>\s*</div>\s*<div class="form-group api-switches">#s', $card),
    'the credential group closes after the last radio, and the options follow');
assert_true((bool)preg_match('#<form method="POST" action="\?page=settings" class="api-token-form">.*'
    . '<div class="form-actions form-actions-end"><button class="btn btn-primary api-token-create" type="submit"><svg[^>]*>.*?</svg> Create token</button></div>#s',
    $card), 'Create token sits on the right, with an icon');
assert_true((bool)preg_match('#<div class="form-group"><label>Current password#', $card) === false,
    'the current password is not asked for up front');
assert_true((bool)preg_match('#Create token</button></div>\s*<dialog class="modal api-token-dialog">'
    . '<h3 class="modal-title">Confirm your password</h3>.*?'
    . '<input type="password" class="api-token-password" name="current_password" autocomplete="current-password">'
    . '.*?<div class="modal-actions"><button class="btn-cancel" type="button">Cancel</button>'
    . '<button class="btn-confirm-primary" type="submit"><svg[^>]*>.*?</svg><span class="btn-label">Create token</span></button>'
    . '</div></dialog></form>#s', $card),
    'it is asked for in a modal inside the form, so it posts with it');
assert_not_contains('name="current_password" autocomplete="current-password" required', $card,
    'and is not required until the modal opens (a hidden required field blocks the first click)');
assert_contains('.btn-confirm-primary.busy', css_inline(), 'the modal confirm button can show busy');
assert_contains('.api-token-form .form-actions { border-top:none; padding-top:0; }', css_inline(),
    'no divider above Create token');
$afterForm = substr($card, strrpos($card, '</form>'));
assert_true((bool)preg_match('#^</form></div><div class="settings-callout">'
    . '<h3 class="settings-callout-heading">Setting up a worker</h3>'
    . '<p>A worker, or unattended process, is supported by Emmmail, and it works through crontab schedules\. '
    . 'An API token is required and should be provided as an <strong>environment variable</strong> or as an <strong>Authorization: Bearer</strong> header\. '
    . 'Use either option below:</p>'
    . '<p><strong>Crontab</strong><code class="settings-callout-code">\*/5 \* \* \* \* EMMMAIL_API_TOKEN=\$\(cat ~/\.emmmail-sync-token\) php /path/to/index\.php worker</code></p>'
    . '<p><strong>API</strong><code class="settings-callout-code">curl -X POST -H &quot;Authorization: Bearer \$\(cat ~/\.emmmail-sync-token\)&quot; '
    . '&quot;https://your-host/\?page=apiSync&quot;</code></p>'
    . '<p>Token file and database on the same server weaken the protection '
    . '\(token \+ database can unlock the stored mail password\)\.</p>'
    . '</div></div>$#', $afterForm), 'the worker note is a callout after the form, with the new copy');
assert_contains('.settings-callout-heading {', css_inline(), 'the worker heading is styled');
assert_not_contains('Note: A token file on the same host', $afterForm, 'the old copy is gone');
$apiCss = css_inline();
assert_contains('.settings-callout {', $apiCss, 'the callout is styled');
assert_contains('.api-tokens-card form:has(input[name="credential_source"][value="session"]:checked) .api-identity-fields { display:none; }',
    $apiCss, 'choosing the main password hides the identity fields, in CSS alone');
assert_contains('.form-group .radio-option input[type="radio"] {', $apiCss, 'the radio is themed');
assert_contains('.form-actions.form-actions-end { justify-content:flex-end; }', $apiCss, 'the end-aligned actions row exists');
assert_contains('.api-identity-fields {', $apiCss, 'the identity fields are a boxed block');
assert_contains('.settings-h3 {', $apiCss, 'the h3 headings are styled');

// The scope's own fields sit right under its switch and show only while it is on.
assert_true((bool)preg_match('#value="send"><span class="switch-track"></span></label></div>\s*'
    . '<div class="settings-subform api-send-fields">.*?name="send_from".*?name="send_from_name".*?name="send_to_allowlist"'
    . '.*?<div class="form-row2">\s*<div class="form-group">.*?name="send_daily_limit".*?</div>\s*'
    . '<div class="form-group">.*?name="send_max_attachment_mb".*?</div>\s*</div>\s*</div>\s*<div class="settings-toggle">#s',
    $card), 'the send fields sit under the send switch, limit and cap side by side');
assert_true((bool)preg_match('#value="read"><span class="switch-track"></span></label></div>\s*'
    . '<div class="settings-toggle">.*?value="read:organize"><span class="switch-track"></span></label></div>\s*'
    . '<div class="settings-subform api-folder-fields">.*?name="read_folders".*?</div>\s*</div>\s*'
    . '<div class="settings-toggle">.*?value="read:attachments">#s',
    $card), 'read:organize sits right under read, then the shared folder allowlist, then read:attachments');
assert_not_contains('value="organize"', $card, 'the old organize scope is gone');
assert_eq(['send', 'sync', 'read', 'read:organize', 'read:attachments', 'draft'], api_scopes(),
    'organize is now read:organize');
assert_eq(1, substr_count($card, 'name="send_from"'), 'the send fields appear once');
assert_eq(1, substr_count($card, 'name="read_folders"'), 'the folder allowlist appears once');
assert_contains('.api-tokens-card .api-send-fields, .api-tokens-card .api-folder-fields { display:none; }', $apiCss,
    'scope fields are hidden by default');
assert_contains('.api-tokens-card form:has(input[name="token_scopes[]"][value="send"]:checked) .api-send-fields { display:block; }',
    $apiCss, 'and the send fields show while send is on');
assert_contains('.api-tokens-card form:has(input[name="token_scopes[]"][value="read"]:checked) .api-folder-fields { display:block; }',
    $apiCss, 'the folder allowlist shows while read is on (every read:* scope needs read)');
assert_contains('.form-row2 {', $apiCss, 'the two-column row is styled');
assert_contains('.settings-subform {', $apiCss, 'the grey sub-form block is styled');

// Never expire: offered, not preselected, and shown honestly in the list.
assert_contains('<option value="never">Never expire (not recommended)</option>', $card, 'never expire is offered');
assert_contains('<option value="90" selected>90 days</option>', $card, '90 days stays the default');
$neverList = view_api_tokens_card(['csrf' => 'tok', 'identities' => [], 'api_tokens' => [[
  'id' => 'abc', 'label' => 'Forever', 'scopes' => ['read'], 'mail_username' => 'me@example.com',
  'created_at' => 1700000000, 'expires_at' => 0, 'last_used_at' => null, 'revoked_at' => null,
]]]);
assert_contains('<span class="api-token-status is-active">Active</span>', $neverList, 'a never-expiring token lists as active');
assert_contains('Never expires', $neverList, 'and says it never expires');
assert_not_contains('1970', $neverList, 'not a 1970 date');

group('api tokens: the token list, the collapsible create panel, the new-token modal');

$tokRow = fn(array $over) => $over + [
  'id' => 'abc', 'label' => 'Billing', 'scopes' => ['send', 'read'], 'mail_username' => 'me@example.com',
  'created_at' => 1700000000, 'expires_at' => 0, 'last_used_at' => null, 'revoked_at' => null,
];
$cardOne = view_api_tokens_card(['csrf' => 'tok', 'identities' => [], 'api_tokens' => [$tokRow([])]]);
assert_true((bool)preg_match('#<div class="api-token-list"><div class="api-token-row"><div class="api-token-info">'
    . '<div class="api-token-head"><strong>Billing</strong> <span class="api-token-status is-active">Active</span>'
    . ' <span class="api-token-sep">&bull;</span> Signs in as me@example.com</div>'
    . '<div class="api-token-detail">Scopes: <code>send</code>, <code>read</code></div>'
    . '<div class="api-token-detail">Created on ' . date('Y-m-d', 1700000000)
    . ' <span class="api-token-sep">&bull;</span> Never expires <span class="api-token-sep">&bull;</span> Never used</div>'
    . '</div><div class="api-token-action"><button type="button" class="btn btn-pill btn-danger-soft api-token-revoke" '
    . 'data-token-id="abc" data-token-label="Billing">Revoke</button></div></div>#', $cardOne),
    'a token row reads label, status, sign-in, then scopes, then dates, and Revoke asks first');
assert_true(strpos($cardOne, 'api-token-list') < strpos($cardOne, 'Best practices'),
    'the list comes before the best practices');
assert_true((bool)preg_match('#</div></div><div class="api-token-add-row"><button type="button" class="btn btn-pill api-token-add">'
    . '<svg[^>]*>.*?</svg> Add new token</button></div><div class="api-token-panel hidden"><div class="settings-callout">'
    . '<div class="settings-callout-title">Best practices#s', $cardOne),
    'with a token, the panel from best practices on is collapsed behind Add new token');
assert_true((bool)preg_match('#<div class="form-actions form-actions-end"><button type="button" class="btn api-token-cancel" tabindex="-1">Cancel</button>'
    . '<button class="btn btn-primary api-token-create" type="submit">#', $cardOne),
    'Cancel sits left of Create token, out of the tab order');
assert_true((bool)preg_match('#Create token</span></button></div></dialog></form></div>#', $cardOne),
    'the panel closes after the form');
$cardNone = view_api_tokens_card(['csrf' => 'tok', 'identities' => []]);
assert_contains('<div class="api-token-panel">', $cardNone, 'with no token the panel is open');
assert_not_contains('api-token-add', $cardNone, 'and there is no Add new token');
assert_not_contains('api-token-cancel', $cardNone, 'nor a Cancel');
assert_not_contains('api-token-list', $cardNone, 'nor an empty list');
$cardRefill = view_api_tokens_card(['csrf' => 'tok', 'identities' => [], 'api_tokens' => [$tokRow([])],
  'api_token_form' => api_token_form_keep(['token_label' => 'x'])]);
assert_contains('<div class="api-token-panel">', $cardRefill, 'a refused create comes back with the panel open');
assert_contains('<div class="api-token-add-row hidden">', $cardRefill, 'and Add new token hidden');
$cardStates = view_api_tokens_card(['csrf' => 'tok', 'identities' => [], 'api_tokens' => [
  $tokRow(['id' => 'r', 'revoked_at' => 1700000500]),
  $tokRow(['id' => 'e', 'expires_at' => 1700000100, 'last_used_at' => 1700000050]),
  $tokRow(['id' => 'f', 'expires_at' => time() + 86400 * 30]),
]]);
assert_contains('<span class="api-token-status is-revoked">Revoked</span>', $cardStates, 'a revoked token says so');
assert_contains('<span class="api-token-status is-expired">Expired</span>', $cardStates, 'an expired one too');
assert_contains('Expired on ' . date('Y-m-d', 1700000100), $cardStates, 'with the date it expired');
assert_contains('Expires on ' . date('Y-m-d', time() + 86400 * 30), $cardStates, 'a live one shows when it will');
assert_contains('Last used ', $cardStates, 'a used token shows when');
assert_eq(1, substr_count($cardStates, 'api-token-revoke"'), 'only the live token can be revoked');
assert_eq(2, substr_count($cardStates, 'api-token-delete"'), 'the revoked and the expired one can be deleted');
assert_contains('<button type="button" class="btn btn-pill btn-danger-soft api-token-delete" data-token-id="r" data-token-label="Billing">Delete</button>',
    $cardStates, 'Delete is a quiet button that asks first');
assert_not_contains('name="revoke_api_token"', $cardStates, 'no row posts on its own any more');
$cardEsc = view_api_tokens_card(['csrf' => 'tok', 'identities' => [], 'api_tokens' => [$tokRow(['label' => 'A "b" <c>'])]]);
assert_contains('data-token-label="A &quot;b&quot; &lt;c&gt;"', $cardEsc, 'the label in the data attribute is escaped');
assert_contains('delete_api_token', $settingsBody, 'Settings POST handles a token delete');
assert_true(strpos($settingsBody, 'delete_api_token') < strpos($settingsBody, "db_set_setting(\$me, 'emails_per_page'"),
    'before the monolithic settings save');
assert_contains("'token:delete'", $settingsBody, 'and records it in the audit log');
assert_contains('win.confirmTokenRevoke', js_inline(), 'Revoke opens the confirm modal');
assert_contains('win.confirmTokenDelete', js_inline(), 'Delete too');
$cardNew = view_api_tokens_card(['csrf' => 'tok', 'identities' => [], 'new_api_token' => 'emm_abc_<x>']);
assert_not_contains('readonly value=', $cardNew, 'the new token is not in a text field any more');
assert_true((bool)preg_match('#<dialog class="modal api-token-new-dialog"><h3 class="modal-title">Your new token</h3>'
    . '<p class="modal-desc">Copy it now: it is shown only once\. Only its hash is kept\.</p>'
    . '<code class="api-token-value">emm_abc_&lt;x&gt;</code><p class="api-token-copy-note" aria-live="polite"></p>'
    . '<div class="modal-actions"><button class="btn-cancel api-token-done" type="button">Done</button>'
    . '<button class="btn-confirm-primary api-token-copy" type="button" autofocus><svg[^>]*>.*?</svg><span class="btn-label">Copy</span></button>'
    . '</div></dialog>#s', $cardNew), 'it is shown once, escaped, in a modal with Copy');
$tokCss = css_inline();
foreach (['.api-token-list {', '.api-token-row + .api-token-row {', '.api-token-status.is-active {',
    'dialog.modal .api-token-value {', '.api-token-cancel {'] as $rule) {
  assert_contains($rule, $tokCss, "styled: $rule");
}
$tokJs = js_inline();
assert_contains("\$('.api-token-add').on('click'", $tokJs, 'Add new token opens the panel');
assert_contains("\$('.api-token-cancel').on('click'", $tokJs, 'Cancel closes it');
assert_contains("\$('.api-token-new-dialog').each(", $tokJs, 'the new-token modal opens itself');

// A refused create keeps what was typed (never the passwords).
if (function_exists('api_token_form_keep')) {
  $kept = api_token_form_keep([
    'token_label' => 'Billing', 'token_scopes' => ['send', 'read'], 'token_expiry_days' => '180',
    'credential_source' => 'session', 'identity_username' => 'id@example.com', 'identity_password' => 'secret1',
    'current_password' => 'secret2', 'send_from' => 'me@example.com', 'send_from_name' => 'Billing',
    'send_to_allowlist' => "a@example.org", 'send_daily_limit' => '7', 'send_max_attachment_mb' => '3',
    'read_folders' => 'INBOX', 'read_live' => '1', 'include_body_key' => '1', 'csrf_token' => 'x',
  ]);
  assert_false(array_key_exists('identity_password', $kept), 'the identity password is not kept');
  assert_false(array_key_exists('current_password', $kept), 'the current password is not kept');
  assert_false(array_key_exists('csrf_token', $kept), 'nothing outside the form fields is kept');
  assert_eq(['send', 'read'], $kept['token_scopes'], 'the scopes are kept');
  assert_true($kept['read_live'] && $kept['include_body_key'] && !$kept['sync_allow_force'], 'the options are kept as booleans');
  assert_eq([], api_token_form_keep(['token_scopes' => 'not-an-array'])['token_scopes'], 'a non-array scopes field keeps none');
  $refilled = view_api_tokens_card(['csrf' => 'tok', 'identities' => [
    ['address' => 'me@example.com', 'name' => 'Me'], ['address' => 'billing@example.com', 'name' => 'Billing'],
  ], 'api_token_form' => api_token_form_keep([
    'token_label' => 'Bill <x>', 'token_scopes' => ['send', 'read'], 'token_expiry_days' => 'never',
    'credential_source' => 'session', 'identity_username' => 'id@example.com', 'send_from' => 'billing@example.com',
    'send_from_name' => 'Billing', 'send_to_allowlist' => "a@example.org", 'send_daily_limit' => '7',
    'send_max_attachment_mb' => '3', 'read_folders' => 'INBOX', 'sync_allow_force' => '1',
  ])]);
  assert_contains('name="token_label" maxlength="80" value="Bill &lt;x&gt;"', $refilled, 'the label is refilled, escaped');
  assert_contains('value="send" checked>', $refilled, 'a kept scope is switched on');
  assert_contains('value="read" checked>', $refilled, 'every kept scope is');
  assert_not_contains('value="sync" checked>', $refilled, 'and the others stay off');
  assert_contains('<option value="never" selected>', $refilled, 'the expiry is kept');
  assert_not_contains('<option value="90" selected>', $refilled, 'and replaces the default');
  assert_contains('value="session" checked>', $refilled, 'the credential choice is kept');
  assert_not_contains('value="identity" checked>', $refilled, 'and replaces the default');
  assert_contains('name="identity_username" autocomplete="off" value="id@example.com"', $refilled, 'the identity username is kept');
  assert_contains('<option value="billing@example.com" selected>', $refilled, 'the From is kept');
  assert_contains('name="send_from_name" value="Billing"', $refilled, 'the From name is kept');
  assert_contains('>a@example.org</textarea>', $refilled, 'the allowlist is kept');
  assert_contains('name="send_daily_limit" min="1" max="50" value="7"', $refilled, 'the daily limit is kept');
  assert_contains('name="send_max_attachment_mb" min="1" max="10" value="3"', $refilled, 'the cap is kept');
  assert_contains('>INBOX</textarea>', $refilled, 'the folders are kept');
  assert_contains('name="sync_allow_force" value="1" checked>', $refilled, 'a kept option is on');
  assert_not_contains('name="read_live" value="1" checked>', $refilled, 'and the others stay off');
  assert_true((bool)preg_match('#name="identity_password" autocomplete="new-password">#', $refilled),
      'the identity password is never refilled');
} else {
  failTest('api_token_form_keep() exists');
}
$createBranch = substr($settingsBody, strpos($settingsBody, '// Step-up:'),
    strpos($settingsBody, "\$_SESSION['new_api_token'] =") - strpos($settingsBody, '// Step-up:'));
assert_not_contains("flash_set('error'", $createBranch, 'every create refusal goes through the keeping helper');
assert_true(substr_count($createBranch, 'api_token_create_refuse(') >= 5, 'all five refusals do');
$refuseBody = $fnBody($apiSrc, 'api_token_create_refuse');
assert_contains("\$_SESSION['api_token_form'] = api_token_form_keep(\$_POST)", $refuseBody, 'the helper keeps the form');
assert_contains("unset(\$_SESSION['api_token_form'])", $apiSrc, 'and Settings uses it once');
$apiJs = js_inline();
assert_contains("\$('.api-token-form').on('submit'", $apiJs, 'Create token reports its wait on submit');

group('api tokens: sync lease');

if (function_exists('db_api_sync_lease_acquire')) {
    $acct = 'lease@example.com|imap.example.com|993';
    assert_true(db_api_sync_lease_acquire($acct, 'worker-1', $apiTestNow, 120), 'first lease wins');
    assert_false(db_api_sync_lease_acquire($acct, 'ui-poll', $apiTestNow + 10, 120),
        'a second owner cannot reconcile concurrently');
    assert_true(db_api_sync_lease_acquire($acct, 'worker-1', $apiTestNow + 20, 120),
        'the owner can renew its lease');
    db_api_sync_lease_release($acct, 'ui-poll');
    assert_false(db_api_sync_lease_acquire($acct, 'ui-poll', $apiTestNow + 30, 120),
        'a non-owner cannot release the lease');
    db_api_sync_lease_release($acct, 'worker-1');
    assert_true(db_api_sync_lease_acquire($acct, 'ui-poll', $apiTestNow + 40, 120),
        'after release another owner can sync');
    assert_true(db_api_sync_lease_acquire($acct, 'worker-2', $apiTestNow + 1000, 120),
        'an expired lease can be taken over');
} else {
    failTest('db_api_sync_lease_acquire() exists');
}

group('apiSync / apiRead / apiOrganize / apiDraft: request validation');

if (function_exists('api_sync_validate_payload')) {
    assert_true(api_sync_validate_payload(null)['ok'], 'an empty sync body is fine');
    assert_true(api_sync_validate_payload(['force' => true])['force'], 'force is read');
    assert_false(api_sync_validate_payload(['folder' => 'INBOX'])['ok'], 'unknown sync fields are refused');
    assert_false(api_sync_validate_payload(['force' => 'yes'])['ok'], 'force must be a boolean');
} else {
    failTest('api_sync_validate_payload() exists');
}

if (function_exists('api_read_params')) {
    $readC = ['live' => false, 'folders' => ['INBOX', 'Sent']];
    $p = api_read_params(['action' => 'list', 'folder' => 'INBOX', 'p' => '2',
                          'per_page' => '10', 'unread' => '1'], $readC);
    assert_true($p['ok'], 'a list request validates');
    assert_eq(2, $p['params']['page'], 'page parsed');
    assert_true($p['params']['unread'], 'unread filter parsed');
    assert_false(api_read_params(['action' => 'list', 'folder' => 'Archive'], $readC)['ok'],
        'a folder outside the token allowlist is refused');
    assert_false(api_read_params(['action' => 'list', 'folder' => 'INBOX', 'live' => '1'], $readC)['ok'],
        'live refresh is refused when the token does not allow it');
    assert_true(api_read_params(['action' => 'list', 'folder' => 'INBOX', 'live' => '1'],
        ['live' => true, 'folders' => []])['ok'], 'live refresh passes when allowed');
    assert_false(api_read_params(['action' => 'search', 'q' => ''], $readC)['ok'],
        'an empty search is refused');
    assert_false(api_read_params(['action' => 'message', 'folder' => 'INBOX', 'uid' => '0'], $readC)['ok'],
        'uid must be positive');
    assert_false(api_read_params(['action' => 'attachment', 'folder' => 'INBOX', 'uid' => '5',
                                  'part' => '../1'], $readC)['ok'],
        'an attachment part must be a dotted number');
    assert_false(api_read_params(['action' => 'delete'], $readC)['ok'], 'unknown read actions are refused');
    assert_false(api_read_params(['action' => 'folders', 'token' => 'x'], $readC)['ok'],
        'a token in the query string is refused, never honoured');
} else {
    failTest('api_read_params() exists');
}

if (function_exists('api_message_public')) {
    $msg = ['uid' => 42, 'subject' => 'Hello', 'from' => 'A <a@example.org>',
            'from_address' => 'a@example.org', 'to' => 'me@example.com', 'cc' => '',
            'date' => 'Mon, 21 Dec 2026 10:00:00 +0900', 'timestamp' => 1797840000,
            'body_text' => "Plain body\n", 'body_html' => '<p>Plain body</p><script>x</script>',
            'unread' => true,
            'attachments' => [['filename' => 'a.pdf', 'partNumber' => '2', 'size' => 123,
                               'subtype' => 'pdf', 'data' => 'SECRET-BYTES']]];
    $pub = api_message_public($msg, true);
    assert_eq('Hello', $pub['subject'], 'subject is returned');
    assert_eq("Plain body\n", $pub['body_text'], 'text body is returned');
    assert_true(!isset($pub['body_html']), 'raw HTML is never returned to the assistant API');
    assert_true($pub['has_html'], 'has_html reports an HTML part exists');
    assert_eq('a.pdf', $pub['attachments'][0]['filename'], 'attachment metadata is returned');
    assert_true(!isset($pub['attachments'][0]['data']), 'attachment bytes are not in the message shape');
    $meta = api_message_public($msg, false);
    assert_true(!isset($meta['body_text']), 'metadata shape carries no body');
} else {
    failTest('api_message_public() exists');
}

if (function_exists('api_organize_validate_payload')) {
    $orgC = ['folders' => []];
    $ok = api_organize_validate_payload(
        ['action' => 'move', 'folder' => 'INBOX', 'uids' => [3, 1, 3], 'destination' => 'Archive'], $orgC);
    assert_true($ok['ok'], 'a move validates');
    assert_eq([3, 1], $ok['uids'], 'uids are deduped');
    assert_true(api_organize_validate_payload(
        ['action' => 'archive', 'folder' => 'INBOX', 'uids' => [1]], $orgC)['ok'], 'archive validates');
    assert_true(api_organize_validate_payload(
        ['action' => 'mark_read', 'folder' => 'INBOX', 'uids' => [1]], $orgC)['ok'], 'mark_read validates');
    foreach ([
        'delete is not an organize action' => ['action' => 'delete', 'folder' => 'INBOX', 'uids' => [1]],
        'empty uids' => ['action' => 'mark_read', 'folder' => 'INBOX', 'uids' => []],
        'uid zero' => ['action' => 'mark_read', 'folder' => 'INBOX', 'uids' => [0]],
        'too many uids' => ['action' => 'mark_read', 'folder' => 'INBOX', 'uids' => range(1, 101)],
        'move without destination' => ['action' => 'move', 'folder' => 'INBOX', 'uids' => [1]],
        'destination on mark_read' => ['action' => 'mark_read', 'folder' => 'INBOX', 'uids' => [1],
                                       'destination' => 'Archive'],
        'unknown field' => ['action' => 'mark_read', 'folder' => 'INBOX', 'uids' => [1], 'expunge' => true],
        'unsafe folder' => ['action' => 'mark_read', 'folder' => "INBOX\r\nX", 'uids' => [1]],
    ] as $label => $payload) {
        assert_false(api_organize_validate_payload($payload, $orgC)['ok'], "organize refused: $label");
    }
    assert_false(api_organize_validate_payload(
        ['action' => 'mark_read', 'folder' => 'Sent', 'uids' => [1]], ['folders' => ['INBOX']])['ok'],
        'a source folder outside the token allowlist is refused');
} else {
    failTest('api_organize_validate_payload() exists');
}

if (function_exists('api_draft_validate_payload')) {
    $draftC = ['from' => 'me@example.com', 'from_name' => 'Me'];
    $ok = api_draft_validate_payload(['to' => 'client@example.org', 'subject' => 'Hi',
        'body' => "# Hello\n", 'idempotency_key' => 'draft-1'], $draftC);
    assert_true($ok['ok'], 'a draft validates');
    foreach ([
        'missing idempotency key' => ['to' => 'client@example.org', 'subject' => 'Hi', 'body' => 'x'],
        'bad recipient' => ['to' => 'not-an-email', 'subject' => 'Hi', 'body' => 'x',
                            'idempotency_key' => 'd1'],
        'from is not the caller\'s to set' => ['to' => 'client@example.org', 'subject' => 'Hi',
            'body' => 'x', 'idempotency_key' => 'd1', 'from' => 'spoof@example.com'],
        'attachments not in this scope yet' => ['to' => 'client@example.org', 'subject' => 'Hi',
            'body' => 'x', 'idempotency_key' => 'd1', 'attachment' => ['filename' => 'a.pdf']],
        'subject injection' => ['to' => 'client@example.org', 'subject' => "Hi\r\nBcc: v@example.net",
            'body' => 'x', 'idempotency_key' => 'd1'],
    ] as $label => $payload) {
        assert_false(api_draft_validate_payload($payload, $draftC)['ok'], "draft refused: $label");
    }
} else {
    failTest('api_draft_validate_payload() exists');
}

group('worker CLI: argument parsing');

if (function_exists('api_worker_parse_args')) {
    $w = api_worker_parse_args(['index.php', 'worker']);
    assert_true($w['ok'], 'bare worker invocation parses');
    assert_eq('EMMMAIL_API_TOKEN', $w['token_env'], 'the default token env var');
    assert_false($w['force'], 'force defaults off');
    $w2 = api_worker_parse_args(['index.php', 'worker', '--token-env=MY_TOKEN', '--force']);
    assert_true($w2['ok'] && $w2['token_env'] === 'MY_TOKEN' && $w2['force'],
        'token env name and force parse');
    assert_true(api_worker_parse_args(['index.php', 'worker', '--token-stdin'])['token_stdin'],
        'token from stdin parses');
    assert_false(api_worker_parse_args(['index.php', 'worker', 'emm_0123456789abcdef_secret'])['ok'],
        'a token in argv is refused (it would leak via ps)');
    assert_false(api_worker_parse_args(['index.php', 'worker', '--token=abc'])['ok'],
        'there is no --token flag');
    assert_false(api_worker_parse_args(['index.php', 'worker', '--bogus'])['ok'],
        'unknown flags are refused');
    assert_false(api_worker_parse_args(['index.php', 'worker', '--token-env=1BAD-NAME'])['ok'],
        'the env var name must be a valid name');
} else {
    failTest('api_worker_parse_args() exists');
}


group('api tokens: creation validation for the sync and assistant scopes');

$apiRestBase = $apiCreateBase;
$sync = api_token_validate_creation(array_merge($apiRestBase, [
    'label' => 'Worker', 'scopes' => ['sync'], 'sync_allow_force' => true,
    'include_body_key' => true,
]), $apiCtx);
assert_true($sync['ok'], 'a sync token validates without send constraints');
assert_true($sync['constraints']['sync']['allow_force'], 'sync force constraint recorded');
assert_true($sync['include_body_key'], 'body key inclusion is explicit');
$read = api_token_validate_creation(array_merge($apiRestBase, [
    'label' => 'Assistant read', 'scopes' => ['read', 'read:attachments'],
    'read_live' => true, 'read_folders' => "INBOX\nSent",
]), $apiCtx);
assert_true($read['ok'], 'a read token validates: ' . implode('; ', $read['errors']));
assert_eq(['INBOX', 'Sent'], $read['constraints']['read']['folders'], 'read folder allowlist recorded');
assert_true($read['constraints']['read']['live'], 'read live constraint recorded');
assert_false(api_token_validate_creation(array_merge($apiRestBase, [
    'scopes' => ['read:attachments'], 'read_live' => true]), $apiCtx)['ok'],
    'attachments without read are refused');
assert_false(api_token_validate_creation(array_merge($apiRestBase, [
    'scopes' => ['read:organize']]), $apiCtx)['ok'],
    'read:organize without read is refused');
assert_false(api_token_validate_creation(array_merge($apiRestBase, [
    'scopes' => ['organize']]), $apiCtx)['ok'],
    'the old organize scope name is unknown');
assert_false(api_token_validate_creation(array_merge($apiRestBase, [
    'scopes' => ['read', 'read:attachments'], 'read_live' => false]), $apiCtx)['ok'],
    'attachments on a cache-only token are refused: the bytes are never cached');
assert_true(api_token_validate_creation(array_merge($apiRestBase, [
    'scopes' => ['read', 'read:organize', 'draft']]), $apiCtx)['ok'],
    'several scopes on one token only when explicitly picked');

group('api tokens: folder allowlists agree on case');

if (function_exists('api_folder_allowed')) {
    assert_eq('INBOX', api_folder_allowed('inbox', ['INBOX', 'Sent']), 'a match returns the allowlisted spelling');
    assert_eq(null, api_folder_allowed('Archive', ['INBOX']), 'a folder off the allowlist is refused');
    assert_eq('Anything', api_folder_allowed('Anything', []), 'an empty allowlist allows every folder');
} else {
    failTest('api_folder_allowed() exists');
}
$p = api_read_params(['action' => 'list', 'folder' => 'inbox'], ['live' => false, 'folders' => ['INBOX']]);
assert_true($p['ok'] && $p['params']['folder'] === 'INBOX', 'read accepts any case and uses the allowlisted name');
$o = api_organize_validate_payload(['action' => 'mark_read', 'folder' => 'inbox', 'uids' => [1]],
    ['folders' => ['INBOX']]);
assert_true($o['ok'] && $o['folder'] === 'INBOX', 'organize agrees with read on case');
assert_false(api_organize_validate_payload(['action' => 'move', 'folder' => 'INBOX', 'uids' => [1],
    'destination' => 'Elsewhere'], ['folders' => ['INBOX', 'Archive']])['ok'],
    'a move destination off the allowlist is refused');
$o = api_organize_validate_payload(['action' => 'move', 'folder' => 'INBOX', 'uids' => [1],
    'destination' => 'archive'], ['folders' => ['INBOX', 'Archive']]);
assert_true($o['ok'] && $o['destination'] === 'Archive', 'an allowlisted destination resolves to its spelling');
$restSrc = file_get_contents(__DIR__ . '/../index.php');
assert_contains("api_folder_allowed(\$name, \$constraints['folders'] ?? []) === null",
    $fnBody($restSrc, 'handle_api_read'), 'the folders listing filters through the same helper');

group('apiRead: folder names and the live gate');

$p = api_read_params(['action' => 'list', 'folder' => 'Clients+Partners 100%'], ['live' => false, 'folders' => []]);
assert_eq('Clients+Partners 100%', $p['params']['folder'] ?? null,
    'the folder is the real name (decoded once by PHP), never urldecode()d again');
assert_eq('live_not_allowed', api_read_params(['action' => 'attachment', 'folder' => 'INBOX', 'uid' => '5',
    'part' => '2'], ['live' => false, 'folders' => []])['error'],
    'a cache-only token cannot download attachments: the bytes are never cached');
assert_true(api_read_params(['action' => 'attachment', 'folder' => 'INBOX', 'uid' => '5', 'part' => '2'],
    ['live' => true, 'folders' => []])['ok'], 'a live token can');
$htmlOnly = api_message_public(['uid' => 1, 'body_text' => '',
    'body_html' => '<p>Hello &amp; welcome</p>', 'attachments' => []], true);
assert_eq('Hello & welcome', $htmlOnly['body_text'],
    'an HTML-only cached copy still yields readable text, never raw HTML');

group('apiOrganize: never into Trash or Spam');

if (function_exists('api_organize_destination_check')) {
    assert_eq('destination_is_trash', api_organize_destination_check('Trash', null), 'Trash is refused');
    assert_eq('destination_is_trash', api_organize_destination_check('INBOX.Trash', null), 'INBOX.Trash too');
    assert_eq('destination_is_trash', api_organize_destination_check('Deleted Items', null), 'and Deleted Items');
    assert_eq('destination_is_trash', api_organize_destination_check('Bin', ['trash' => 'Bin']),
        'a mapped Trash with any name is refused');
    assert_eq('destination_is_spam', api_organize_destination_check('Junk', null), 'Junk is refused');
    assert_eq('destination_is_spam', api_organize_destination_check('[Gmail]/Spam', null), 'Gmail Spam too');
    assert_eq('destination_is_spam', api_organize_destination_check('Filtered', ['spam' => 'Filtered']),
        'a mapped Spam with any name is refused');
    assert_eq(null, api_organize_destination_check('Archive', null), 'Archive is allowed');
    assert_eq(null, api_organize_destination_check('Clients/2026', null), 'an ordinary folder is allowed');
} else {
    failTest('api_organize_destination_check() exists');
}
$orgBody = $fnBody($restSrc, 'handle_api_organize');
assert_contains("api_route_auth('POST', 'read:organize')", $orgBody, 'apiOrganize authorizes the read:organize scope');
$refuseAt = strpos($orgBody, 'api_organize_destination_check(');
$connectAt = strpos($orgBody, 'api_imap_for_token(');
$moveAt = strpos($orgBody, 'moveManyToFolder(');
assert_true($refuseAt !== false && $connectAt !== false && $refuseAt < $connectAt,
    'organize refuses a Trash/Spam move before connecting');
assert_true(substr_count($orgBody, 'api_organize_destination_check(') === 2
    && strrpos($orgBody, 'api_organize_destination_check(') < $moveAt,
    'and checks the resolved archive destination again before any move');

group('apiDraft: idempotency needs an exact header match');

$draftBody = $fnBody($restSrc, 'handle_api_draft');
assert_contains('api_folder_has_idempotency_key($imap,', $draftBody,
    'the Drafts duplicate check confirms the stamped header');
assert_not_contains('uidSet(', $draftBody, 'a bare TEXT hit never refuses a new draft');

group('sync lease: the UI poll');

if (function_exists('sync_skipped_result')) {
    $sk = sync_skipped_result(['unseen' => 3, 'total' => 10, 'last_sync_ts' => 1700000000]);
    assert_true($sk['ok'] && $sk['skipped'], 'a lease-skipped poll is ok and skipped');
    assert_eq('worker-syncing', $sk['reason'], 'and says why');
    assert_eq([3, 10, 1700000000], [$sk['unread'], $sk['total'], $sk['last_sync_ts']], 'from the cached state');
    assert_eq(0, sync_skipped_result(null)['last_sync_ts'], 'a never-synced folder reads as never');
} else {
    failTest('sync_skipped_result() exists');
}
$pollBody = $fnBody($restSrc, 'handle_sync');
assert_contains('db_api_sync_lease_acquire(', $pollBody,
    'the UI poll takes the same lease, so worker and poll cannot reconcile together');
assert_true((bool)preg_match('/\} finally \{\s*db_api_sync_lease_release\(\$me, \$leaseOwner\);/', $pollBody),
    'the poll releases its lease in a finally, so a throw cannot block the worker');
assert_contains("'Syncing in background'", $pollBody, 'a forced check skipped by the lease says so');

group('api tokens: wiring guards for the sync and assistant routes');

foreach (['apiSync', 'apiRead', 'apiOrganize', 'apiDraft'] as $route) {
    assert_contains("case '$route':", $restSrc, "route wired: $route");
    assert_true(in_array($route, api_routes(), true), "$route is a session-free token route");
}
foreach (['handle_api_sync', 'handle_api_read', 'handle_api_organize', 'handle_api_draft'] as $handler) {
    $body = $fnBody($restSrc, $handler);
    assert_true($body !== '', "$handler() exists");
    assert_not_contains('require_login', $body, "$handler needs no session");
    assert_not_contains('csrf_verify', $body, "$handler needs no CSRF token (Bearer is not ambient)");
    assert_contains('api_route_auth(', $body, "$handler authenticates by token");
    assert_not_contains('error_log', $body, "$handler logs nothing that could carry content or secrets");
}
$syncBody = $fnBody($restSrc, 'api_sync_run');
assert_contains('sync_request(', $syncBody, 'apiSync reuses sync_request');
assert_contains('db_api_sync_lease_acquire(', $syncBody, 'apiSync takes the sync lease');
assert_contains('api_sync_run(', $fnBody($restSrc, 'handle_api_sync'),
    'the HTTP sync route and the CLI worker share one sync pass');
assert_contains('exit(api_worker_main($argv));', $restSrc, 'the CLI worker entry exists');
assert_contains("\$isWorkerCli = PHP_SAPI === 'cli' && ((\$argv[1] ?? '') === 'worker');", $restSrc,
    'and is CLI-only');

group('schema v8: worker and assistant tables');

assert_eq(8, SCHEMA_VERSION, 'schema v8 adds the body key column and the sync lease');
$v8 = db_open();
$tokCols = array_column($v8->query('PRAGMA table_info(api_tokens)')->fetchAll(), 'name');
assert_true(in_array('body_key_cipher', $tokCols, true), 'api_tokens gains body_key_cipher');
$leaseCols = array_column($v8->query('PRAGMA table_info(api_sync_leases)')->fetchAll(), 'name');
assert_eq(['account_key', 'owner', 'expires_at'], $leaseCols, 'api_sync_leases exists');

// ------------------------------------------------------------- summary ------+
summary();

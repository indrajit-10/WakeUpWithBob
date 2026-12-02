<?php
/** Small shared helpers used across pages. */

/** Escape text before printing it into HTML (prevents XSS / broken markup).
 *  ENT_SUBSTITUTE matters: without it htmlspecialchars returns an EMPTY STRING for
 *  any text containing an invalid UTF-8 byte, so one bad byte pasted from Word or a
 *  legacy app would silently blank a whole post or comment. With it, the stray byte
 *  becomes U+FFFD and the rest of the text survives. */
function e(mixed $s): string {
    // Accept mixed on purpose: request values are printed all over the app, and a
    // crafted "?q[]=x" would otherwise make this throw a TypeError and 500 the page.
    // Arrays/objects have no sensible rendering, so they become ''.
    if (is_array($s) || is_object($s)) {
        return '';
    }
    return htmlspecialchars((string) ($s ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** The 123 Greetings logo image, used everywhere the brand appears. $variant sizes it (''|'lg'|'md'). */
function g123_logo(string $variant = ''): string {
    $cls = 'g123-logo' . ($variant !== '' ? ' g123-' . $variant : '');
    return '<img class="' . e($cls) . '" src="' . e(G123_LOGO) . '" alt="123Greetings" loading="lazy">';
}

/** Send the browser to another URL and stop. */
function redirect(string $to): void {
    header('Location: ' . $to);
    exit;
}

/** Turn a (client-supplied) Referer into a safe, same-site redirect target.
 *  Returns the Referer's local path when it points at this site, else the fallback —
 *  so a forged Referer can never bounce a visitor off to another origin. */
function safe_local_redirect(?string $referer, string $fallback = '/'): string {
    if (!is_string($referer) || $referer === '') {
        return $fallback;
    }
    $parts = parse_url($referer);
    if ($parts === false) {
        return $fallback;
    }
    if (isset($parts['host']) && $parts['host'] !== ($_SERVER['HTTP_HOST'] ?? '')) {
        return $fallback;   // points at another host — refuse it
    }
    $path = $parts['path'] ?? '/';
    // must be a plain local path — reject protocol-relative ("//") and "/\" tricks
    if ($path === '' || $path[0] !== '/' || (isset($path[1]) && ($path[1] === '/' || $path[1] === '\\'))) {
        return $fallback;
    }
    return $path
        . (isset($parts['query'])    ? '?' . $parts['query']    : '')
        . (isset($parts['fragment']) ? '#' . $parts['fragment'] : '');
}

/** A random token, generated once per request, that whitelists the handful of inline
 *  <script> blocks we genuinely need (currently only the Google Analytics bootstrap).
 *  A nonce is far safer than 'unsafe-inline': it permits the exact block we tagged
 *  and still blocks any script an attacker manages to inject, because they cannot
 *  guess this value. Echo it as  nonce="<?= e(csp_nonce()) ?>"  on the script tag. */
function csp_nonce(): string {
    static $nonce = null;
    if ($nonce === null) {
        $nonce = base64_encode(random_bytes(16));
    }
    return $nonce;
}

/** Send hardening HTTP headers on every web response (no-op on CLI or once output has begun). */
function send_security_headers(): void {
    if (PHP_SAPI === 'cli' || headers_sent()) {
        return;
    }
    // script-src stays tight: 'self' for our own files, a per-request nonce for the
    // one inline Google Analytics block, and googletagmanager.com for gtag.js. An
    // injected <script> still cannot run — it has neither our origin nor the nonce.
    // connect-src must be listed explicitly (default-src would otherwise block it)
    // so gtag can POST measurements; wildcards cover Google's regional endpoints.
    // Inline styles are limited to a static SVG and background-image URLs, so style
    // keeps 'unsafe-inline'. External images are allowed over https.
    header("Content-Security-Policy: "
        . "default-src 'self'; "
        . "base-uri 'self'; "
        . "object-src 'none'; "
        . "frame-ancestors 'self'; "
        . "form-action 'self'; "
        . "img-src 'self' https: data:; "
        . "style-src 'self' 'unsafe-inline'; "
        . "connect-src 'self' https://*.google-analytics.com https://*.analytics.google.com https://www.googletagmanager.com; "
        . "script-src 'self' 'nonce-" . csp_nonce() . "' https://www.googletagmanager.com");
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
}

/** True when the current request arrived over HTTPS (so cookies can be marked Secure). */
function is_https(): bool {
    if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    if (($_SERVER['SERVER_PORT'] ?? null) == 443) {
        return true;
    }
    // behind a reverse proxy / load balancer that terminates TLS
    return isset($_SERVER['HTTP_X_FORWARDED_PROTO'])
        && strtolower((string) $_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https';
}

/** Start the PHP session once, with hardened cookie flags. Safe to call anywhere (no-op if already started). */
function ensure_session(): void {
    if (session_status() === PHP_SESSION_NONE) {
        // HttpOnly stops JS from reading the session id; SameSite=Lax blunts CSRF;
        // Secure is set automatically once the site is served over HTTPS.
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'httponly' => true,
            'samesite' => 'Lax',
            'secure'   => is_https(),
        ]);
        session_start();
    }
}

/** The CSRF token for this visitor's session (created on first use). */
function csrf_token(): string {
    ensure_session();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

/** A hidden field carrying the token. Put this inside every <form method="post">. */
function csrf_field(): string {
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}

/** Bounce anyone who reaches a POST-only handler with a plain GET (typed URL, bookmark, bot) back home. */
function require_post(): void {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        redirect('/');
    }
}

/** Reject the request unless it carried a matching token. Call at the top of every POST handler. */
function csrf_check(): void {
    ensure_session();
    $sent = $_POST['csrf'] ?? '';
    if (!is_string($sent) || empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $sent)) {
        http_response_code(400);
        exit('Sorry — the security check failed (your session may have expired). Please go back, refresh the page, and try again.');
    }
}

/** Store a one-shot message that survives a single redirect (e.g. "Thanks — sent to Bob"). */
function flash_set(string $message): void {
    ensure_session();
    $_SESSION['flash'] = $message;
}

/** Read and clear the one-shot flash message (or null if there isn't one).
 *  Cached per-request so it can be rendered in more than one place (e.g. the
 *  desktop rail AND the mobile drawer) without the first read clearing it. */
function flash_get(): ?string {
    static $cached = null;
    static $read = false;
    ensure_session();
    if (!$read) {
        $cached = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);
        $read = true;
    }
    return $cached;
}

/** Remember the commenter's name for this browser session so we can prefill it next time. */
function remember_name(string $name): void {
    $name = trim($name);
    if ($name !== '') {
        ensure_session();
        $_SESSION['reader_name'] = $name;
    }
}

/** The name this browser last commented with (empty string if none yet). */
function remembered_name(): string {
    ensure_session();
    return $_SESSION['reader_name'] ?? '';
}

/** Trim and hard-cap free text so a single submission can't bloat the database.
 *  Non-string input (e.g. an array-shaped POST field) is treated as empty rather than crashing. */
function clip(mixed $text, int $max): string {
    if (!is_string($text)) {
        return '';
    }
    $text = trim($text);
    return mb_strlen($text) > $max ? mb_substr($text, 0, $max) : $text;
}

/** Safely read an integer from $_POST — returns 0 for missing or non-scalar (array-shaped) input. */
function post_int(string $key): int {
    $v = $_POST[$key] ?? 0;
    return is_scalar($v) ? (int) $v : 0;
}

/** Return the URL only if it is a well-formed http(s) link, else empty string (blocks javascript:, data:, CSS breakouts). */
function clean_http_url(mixed $url): string {
    if (!is_string($url)) {
        return '';        // array-shaped or missing input is simply "no URL"
    }
    $url = trim($url);
    if ($url === '') {
        return '';
    }
    return (preg_match('#^https?://#i', $url) && filter_var($url, FILTER_VALIDATE_URL)) ? $url : '';
}

/** Percent-encode the handful of characters that could break out of a CSS url('…')
 *  string, so a validated image URL is safe to drop into an inline style attribute.
 *  (FILTER_VALIDATE_URL still lets quotes/parens through, and the HTML parser decodes
 *  entities before the CSS parser sees them, so e() alone is not enough here.) */
function css_url_value(string $url): string {
    return strtr($url, [
        "'"  => '%27', '"'  => '%22', '('  => '%28', ')'  => '%29', '\\' => '%5C',
        ' '  => '%20', "\n" => '%0A', "\r" => '%0D', "\t" => '%09',
        '<'  => '%3C', '>'  => '%3E',
    ]);
}

/** Detect a date inside a search query, for date-aware search.
 *  Returns ['ymd' => 'YYYY-MM-DD'] when a full date (with a year) is given,
 *  ['md' => 'MM-DD'] for a day+month with no year (match that day in ANY year),
 *  or null when the query is not a recognisable date.
 *  Understands: '5 July', '5th July', 'July 5', 'July 5th' (optionally with a
 *  4-digit year) and ISO 'YYYY-MM-DD'. Bare months/numbers are NOT treated as
 *  dates, so ordinary keyword searches are never hijacked. */
function parse_search_date(string $q): ?array {
    $q = trim($q);
    if ($q === '') {
        return null;
    }
    $months = [
        'january' => 1, 'jan' => 1, 'february' => 2, 'feb' => 2, 'march' => 3, 'mar' => 3,
        'april' => 4, 'apr' => 4, 'may' => 5, 'june' => 6, 'jun' => 6, 'july' => 7, 'jul' => 7,
        'august' => 8, 'aug' => 8, 'september' => 9, 'sep' => 9, 'sept' => 9, 'october' => 10,
        'oct' => 10, 'november' => 11, 'nov' => 11, 'december' => 12, 'dec' => 12,
    ];

    // ISO: 2026-07-05
    if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $q, $m)) {
        [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        return checkdate($mo, $d, $y) ? ['ymd' => sprintf('%04d-%02d-%02d', $y, $mo, $d)] : null;
    }

    $monthAlt = implode('|', array_keys($months));
    $mo = 0; $d = 0; $y = null;
    if (preg_match('/^(\d{1,2})(?:st|nd|rd|th)?\s+(' . $monthAlt . ')(?:\s+(\d{4}))?$/i', $q, $m)) {
        // "5 July" / "5th July" / "5 July 2026"
        $d = (int) $m[1]; $mo = $months[strtolower($m[2])]; $y = isset($m[3]) ? (int) $m[3] : null;
    } elseif (preg_match('/^(' . $monthAlt . ')\s+(\d{1,2})(?:st|nd|rd|th)?(?:\s+(\d{4}))?$/i', $q, $m)) {
        // "July 5" / "July 5th" / "July 5 2026"
        $mo = $months[strtolower($m[1])]; $d = (int) $m[2]; $y = isset($m[3]) ? (int) $m[3] : null;
    } else {
        return null;
    }

    if ($y !== null) {
        return checkdate($mo, $d, $y) ? ['ymd' => sprintf('%04d-%02d-%02d', $y, $mo, $d)] : null;
    }
    // no year → match this month/day in any year (leap year validates Feb 29)
    return checkdate($mo, $d, 2000) ? ['md' => sprintf('%02d-%02d', $mo, $d)] : null;
}

/** Read an admin-editable setting from the database (or $default if unset / no DB yet).
 *  Uses the shared $pdo; safe to call before the settings table exists (returns $default). */
function setting_get(string $key, ?string $default = null): ?string {
    global $pdo;
    if (!($pdo instanceof PDO)) {
        return $default;
    }
    try {
        $stmt = $pdo->prepare('SELECT value FROM settings WHERE key = ? LIMIT 1');
        $stmt->execute([$key]);
        $v = $stmt->fetchColumn();
        return $v === false ? $default : (string) $v;
    } catch (\Throwable $e) {
        return $default;   // e.g. an older database without the settings table
    }
}

/** Save an admin-editable setting (insert or update). */
function setting_set(string $key, string $value): void {
    global $pdo;
    if (!($pdo instanceof PDO)) {
        return;
    }
    $pdo->prepare(
        'INSERT INTO settings (key, value) VALUES (?, ?)
         ON CONFLICT(key) DO UPDATE SET value = excluded.value'
    )->execute([$key, $value]);
}

/** The inbox that should receive alerts: the admin-set override if present and valid,
 *  otherwise the ADMIN_EMAIL from config/env. Empty string when nothing is configured. */
function alert_recipient(): string {
    $override = trim((string) setting_get('alert_email', ''));
    if ($override !== '' && filter_var($override, FILTER_VALIDATE_EMAIL)) {
        return $override;
    }
    return defined('ADMIN_EMAIL') ? trim((string) ADMIN_EMAIL) : '';
}

/** Best-effort admin alert email via the Resend API. Never throws and never blocks the
 *  caller: a failure is logged and returns false. The recipient is the admin Settings
 *  override if set, else ADMIN_EMAIL. When MAIL_ENABLED is off or there's no API key, the
 *  message is written to data/mail.log instead of sent, so local development can verify the
 *  flow without a mail provider. */
function send_admin_alert(string $subject, string $html, string $text = ''): bool {
    $to = alert_recipient();
    if ($to === '') {
        return false;
    }
    $from = defined('MAIL_FROM') ? (string) MAIL_FROM : 'alerts@example.com';
    if ($text === '') {
        $text = trim(html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8'));
    }

    $enabled = defined('MAIL_ENABLED') && MAIL_ENABLED;
    $key     = defined('RESEND_API_KEY') ? (string) RESEND_API_KEY : '';

    // Disabled / no key / no curl — log the message instead of sending.
    if (!$enabled || $key === '' || !function_exists('curl_init')) {
        if (defined('DB_PATH')) {
            @file_put_contents(
                dirname(DB_PATH) . '/mail.log',
                '[' . date('c') . "]\nTO: $to\nSUBJECT: $subject\n$text\n" . str_repeat('-', 48) . "\n",
                FILE_APPEND
            );
        }
        return false;
    }

    $ch = curl_init('https://api.resend.com/emails');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode([
            'from' => $from, 'to' => [$to], 'subject' => $subject, 'html' => $html, 'text' => $text,
        ]),
        CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $key, 'Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT        => 8,
    ]);
    $resp = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);

    if ($code < 200 || $code >= 300) {
        error_log('send_admin_alert: Resend failed (HTTP ' . $code . ') ' . ($err !== '' ? $err : (string) $resp));
        return false;
    }
    return true;
}

/** SQL condition for "this post is live to the public".
 *  A post's created_at doubles as its publish time, so a future date = scheduled
 *  (hidden until it arrives) and a past date = backdated into the archive.
 *  SQLite's datetime('now') is UTC, and created_at is stored UTC, so they compare
 *  directly. Use this in EVERY public query — without it, scheduled posts leak. */
function published_sql(string $col = 'created_at'): string {
    return "$col <= datetime('now')";
}

/** SQLite datetime modifier arguments for APP_TIMEZONE, e.g. "'+5 hours','+30 minutes'".
 *  NOTE: SQLite needs each modifier as a SEPARATE argument — a single
 *  '+5 hours 30 minutes' string makes datetime() return NULL. Built from integers
 *  via sprintf, so the result is always a safe literal (never user input). */
function tz_sql_offset(?string $refUtc = null): string {
    $tzName = defined('APP_TIMEZONE') ? APP_TIMEZONE : 'UTC';
    try {
        $ref = new DateTime($refUtc ?? 'now', new DateTimeZone('UTC'));
        $off = (new DateTimeZone($tzName))->getOffset($ref);   // seconds east of UTC
    } catch (\Throwable $e) {
        $off = 0;
    }
    $sign = $off < 0 ? '-' : '+';
    $off  = abs($off);
    return sprintf("'%s%d hours','%s%d minutes'", $sign, intdiv($off, 3600), $sign, intdiv($off % 3600, 60));
}

/** SQL expression shifting a stored-UTC column into APP_TIMEZONE.
 *  PREFER local_day_utc_range()/local_month_utc_range() for grouping and filtering:
 *  this applies ONE offset (taken at $refUtc, or today) to every row, which in a
 *  DST zone is an hour wrong for roughly half the year — enough to file a post in
 *  the wrong month. Kept only for cases where a per-row offset is not needed. */
function local_datetime_sql(string $col, ?string $refUtc = null): string {
    return "datetime($col, " . tz_sql_offset($refUtc) . ")";
}

/** The UTC half-open range [start, end) covering one LOCAL calendar day.
 *  DST-exact, because PHP resolves the offset for that specific date. Compare with
 *  `created_at >= ? AND created_at < ?` — index-friendly and always correct. */
function local_day_utc_range(string $ymd): ?array {
    return local_period_utc_range($ymd . ' 00:00:00', '+1 day');
}

/** The UTC half-open range [start, end) covering one LOCAL month ('YYYY-MM'). */
function local_month_utc_range(string $ym): ?array {
    return local_period_utc_range($ym . '-01 00:00:00', '+1 month');
}

/** Shared worker: a local wall-clock start plus a relative length → UTC bounds. */
function local_period_utc_range(string $localStart, string $length): ?array {
    $tz = defined('APP_TIMEZONE') ? APP_TIMEZONE : 'UTC';
    try {
        $zone  = new DateTimeZone($tz);
        $start = new DateTime($localStart, $zone);
        $end   = (clone $start)->modify($length);
        if ($end <= $start) {
            return null;
        }
        $utc = new DateTimeZone('UTC');
        return [
            (clone $start)->setTimezone($utc)->format('Y-m-d H:i:s'),
            (clone $end)->setTimezone($utc)->format('Y-m-d H:i:s'),
        ];
    } catch (\Throwable $e) {
        return null;
    }
}

/** Group rows by the LOCAL month they fall in, exactly (per-row, DST-safe).
 *  $rows is a list of stored UTC datetime strings. Returns ['YYYY-MM' => count],
 *  newest month first — the shape the archive/report month pickers want. */
function count_by_local_month(array $rows): array {
    $out = [];
    foreach ($rows as $utc) {
        $ym = date('Y-m', db_time((string) $utc));
        $out[$ym] = ($out[$ym] ?? 0) + 1;
    }
    krsort($out);
    return $out;
}

/** Convert an admin-entered local datetime ("2026-07-05T08:00" from an
 *  <input type="datetime-local">) into the 'Y-m-d H:i:s' UTC string the database
 *  stores. Returns null when the input is empty or unparseable, so the caller can
 *  fall back to "now". APP_TIMEZONE decides what the typed time means — without
 *  this conversion an early-morning time would land on the wrong day. */
function local_input_to_utc(mixed $local): ?string {
    if (!is_string($local)) {
        return null;      // array-shaped input = "no date given"
    }
    $local = trim($local);
    if ($local === '') {
        return null;
    }
    // Only accept exactly what <input type="datetime-local"> emits. new DateTime()
    // otherwise honours free text like "+8000 years", "tomorrow" or "now", which put
    // unusable values in created_at: a 5-digit year breaks the TEXT comparison in
    // published_sql() (a "scheduled" post reads as live) and makes SQLite's datetime()
    // return NULL, which crashed the public archive mid-page.
    if (!preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2})?$/', $local)) {
        return null;
    }
    $tz = defined('APP_TIMEZONE') ? APP_TIMEZONE : 'UTC';
    try {
        $dt = new DateTime($local, new DateTimeZone($tz));
    } catch (\Throwable $e) {
        return null;
    }
    $dt->setTimezone(new DateTimeZone('UTC'));
    return $dt->format('Y-m-d H:i:s');
}

/** The reverse: a stored UTC datetime as a local value for a datetime-local input. */
function utc_to_local_input(?string $utc): string {
    $utc = trim((string) $utc);
    if ($utc === '') {
        return '';
    }
    $tz = defined('APP_TIMEZONE') ? APP_TIMEZONE : 'UTC';
    try {
        $dt = new DateTime($utc, new DateTimeZone('UTC'));
    } catch (\Throwable $e) {
        return '';
    }
    $dt->setTimezone(new DateTimeZone($tz));
    return $dt->format('Y-m-d\TH:i');
}

/** True when a stored (UTC) publish time is still in the future — i.e. scheduled. */
function is_scheduled(?string $utc): bool {
    $utc = trim((string) $utc);
    return $utc !== '' && db_time($utc) > time();
}

/** Sentinels used to mark search hits BEFORE escaping. They are control characters,
 *  so htmlspecialchars passes them through untouched and they cannot be confused with
 *  real text (any that somehow appear in the source are stripped first). */
const HL_OPEN  = "\x02";
const HL_CLOSE = "\x03";

/** Wrap every occurrence of $terms in the RAW text with sentinels.
 *  Marking before escaping is what keeps highlighting safe: we never inject markup
 *  into rendered HTML, so searching for "strong", "em" or "quot" can't corrupt a tag
 *  or an entity, and the terms themselves are escaped along with everything else. */
function mark_search_terms(string $text, array $terms): string {
    $text = str_replace([HL_OPEN, HL_CLOSE], '', $text);   // no forging a <mark> from post text
    $clean = [];
    foreach ($terms as $t) {
        $t = trim((string) $t);
        if ($t !== '') {
            $clean[] = $t;
        }
    }
    if (!$clean) {
        return $text;
    }
    // longest first, so "good morning" wins over "good" where both match
    usort($clean, static fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));
    $alt = implode('|', array_map(static fn ($t) => preg_quote($t, '/'), $clean));
    $out = preg_replace('/(' . $alt . ')/iu', HL_OPEN . '$1' . HL_CLOSE, $text);
    return $out ?? $text;     // regex failure (e.g. bad UTF-8) → unhighlighted, never broken
}

/** Turn the sentinels into <mark> once the text is already escaped and formatted. */
function apply_highlight(string $escapedHtml): string {
    return str_replace([HL_OPEN, HL_CLOSE], ['<mark>', '</mark>'], $escapedHtml);
}

/** Escape a short plain string (e.g. a post title) with search hits highlighted. */
function e_highlight(mixed $text, array $terms = []): string {
    if (!$terms || is_array($text) || is_object($text)) {
        return e($text);
    }
    return apply_highlight(e(mark_search_terms((string) $text, $terms)));
}

/** Render an author's post body as safe HTML.
 *
 *  A plain post (no "<" and no [caption]) takes exactly the path it always has —
 *  post_text_to_html(): the text is escaped FIRST with e(), so anything typed is
 *  inert, and only then do **bold** / *italic* / ++underline++ markers become a
 *  fixed set of tags built by us.
 *
 *  A post that contains HTML (WordPress-style snippets: a linked, centred image,
 *  a [caption]…[/caption], …) goes through post_html_render(). The browser never
 *  sees the author's markup: it is parsed, and a NEW document is written from it
 *  holding only the tags and attributes listed in POST_HTML_TAGS, with every link
 *  and image address, class and inline style checked. Text in between gets the
 *  same treatment as a plain post (escaped, then markers, then search hits).
 *
 *  Line breaks are NOT converted here: `white-space:pre-wrap` on .post-body keeps
 *  the author's newlines and blank lines exactly as typed.
 *
 *  Supports  **bold**  __bold__  *italic*  _italic_  ++underline++  — markers must
 *  hug their text (`**like this**`, not `** like this **`) and cannot span lines, so
 *  ordinary prose, maths and snake_case identifiers are left alone. (Markdown has no
 *  underline syntax; ++…++ is our own, matching the admin editor's U button.) */
function format_post_text(?string $text, array $highlight = []): string {
    $raw = (string) $text;
    if (post_has_html($raw)) {
        if (class_exists('DOMDocument')) {
            return post_html_render($raw, $highlight);
        }
        // This server cannot read HTML (no DOM extension): show the words, never the code.
        $raw = post_html_fallback_text($raw);
    }
    return post_text_to_html($raw, $highlight);
}

/** Emphasis markers → tags, applied to text that is ALREADY escaped.
 *  Bold before italic, so ** is never mistaken for a pair of single *. */
const POST_MARKER_RULES = [
    '/\*\*(?!\s)([^*\n]+?)(?<!\s)\*\*/u'                => '<strong>$1</strong>',
    '/(?<![\w_])__(?!\s)([^_\n]+?)(?<!\s)__(?![\w_])/u' => '<strong>$1</strong>',
    '/\+\+(?!\s)([^+\n]+?)(?<!\s)\+\+/u'                => '<u>$1</u>',
    '/(?<![\w*])\*(?!\s)([^*\n]+?)(?<!\s)\*(?![\w*])/u' => '<em>$1</em>',
    '/(?<![\w_])_(?!\s)([^_\n]+?)(?<!\s)_(?![\w_])/u'   => '<em>$1</em>',
];

/** Plain text → safe HTML: escape, then **markers**, then search hits. This is the
 *  whole renderer for a plain post, and it is run on every piece of text between
 *  the tags of an HTML post. */
function post_text_to_html(string $raw, array $highlight = []): string {
    // Mark search hits in the RAW text first; the sentinels survive escaping and only
    // become <mark> at the very end, so highlighting never widens what HTML can appear.
    if ($highlight) {
        $raw = mark_search_terms($raw, $highlight);
    }
    $html = e($raw);                     // escape first — nothing raw survives this
    foreach (POST_MARKER_RULES as $pattern => $replacement) {
        $out = preg_replace($pattern, $replacement, $html);
        if ($out !== null) {             // on a regex failure keep the safe escaped text
            $html = $out;
        }
    }
    return $highlight ? apply_highlight($html) : $html;
}

/** Strip Markdown emphasis markers for plain-text contexts (list labels, email
 *  subjects) so an excerpt never shows stray ** or _ characters. */
function strip_post_markup(?string $text): string {
    $t = (string) $text;
    $out = preg_replace('/(\*\*|__|\+\+|\*|_)/u', '', $t);
    return $out ?? $t;
}

/* ---------------------------------------------------------------------------
 * HTML inside a post body
 *
 * The admin may paste WordPress-style snippets between paragraphs. Only what is
 * listed here can reach a reader; everything else is removed (dangerous tags with
 * their contents) or unwrapped (any other real tag: its text stays, the tag goes).
 * ------------------------------------------------------------------------- */

/** Longest post body the admin may save, in characters. */
const POST_BODY_MAX = 20000;

/** Tags kept => the attributes each may carry on top of class, style and title. */
const POST_HTML_TAGS = [
    'p' => [], 'div' => [], 'span' => [], 'br' => [], 'hr' => [],
    'strong' => [], 'b' => [], 'em' => [], 'i' => [], 'u' => [], 's' => [],
    'small' => [], 'sup' => [], 'sub' => [],
    'h2' => [], 'h3' => [], 'h4' => [],
    'ul' => [], 'ol' => [], 'li' => [], 'blockquote' => [],
    'a' => ['href', 'target', 'rel'],
    'img' => ['src', 'alt', 'width', 'height'],
    'figure' => [], 'figcaption' => [],
];

/** Tags that start on their own line; the line break typed right after one of them
 *  is not drawn again (see post_html_children()). */
const POST_HTML_BLOCKS = ['p', 'div', 'hr', 'h2', 'h3', 'h4', 'ul', 'ol', 'li', 'blockquote', 'figure', 'figcaption'];

/** Removed together with everything inside them. */
const POST_HTML_DROP_PAIRED = [
    'script', 'style', 'iframe', 'object', 'applet', 'noscript', 'noembed', 'noframes', 'template', 'svg', 'math',
    'form', 'button', 'select', 'textarea', 'datalist', 'video', 'audio', 'canvas', 'map', 'title', 'xmp', 'dialog',
];
/** Removed, single tags (no closing tag). */
const POST_HTML_DROP_SINGLE = ['input', 'meta', 'link', 'base', 'embed', 'param', 'source', 'track', 'area', 'frame', 'frameset', 'keygen'];

/** Other real HTML tags: unwrapped — the tag goes, its text stays. A "<" that starts
 *  none of the tags in these lists is ordinary text ("I <3 you", "<grin>"). */
const POST_HTML_UNWRAP = [
    'h1', 'h5', 'h6', 'section', 'article', 'header', 'footer', 'main', 'nav', 'aside', 'address', 'hgroup',
    'table', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th', 'caption', 'colgroup', 'col', 'center', 'font', 'big', 'tt',
    'strike', 'del', 'ins', 'mark', 'code', 'pre', 'kbd', 'samp', 'var', 'abbr', 'acronym', 'cite', 'q', 'dfn',
    'time', 'data', 'label', 'fieldset', 'legend', 'dl', 'dt', 'dd', 'details', 'summary', 'picture', 'bdi', 'bdo',
    'ruby', 'rt', 'rp', 'wbr', 'meter', 'progress', 'menu', 'output', 'optgroup', 'option',
];

/** The only classes kept: WordPress's alignment and caption classes. */
const POST_HTML_CLASSES = ['alignleft', 'aligncenter', 'alignright', 'alignnone', 'wp-caption', 'wp-caption-text'];

/** Inline style properties kept (values are checked too, see post_css_clean()). */
const POST_CSS_PROPS = [
    'text-align', 'color', 'background-color', 'font-size', 'font-weight', 'font-style', 'text-decoration',
    'line-height', 'letter-spacing', 'vertical-align', 'width', 'height', 'display', 'float', 'clear',
    'margin', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left',
    'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left',
    'border', 'border-top', 'border-right', 'border-bottom', 'border-left',
    'border-color', 'border-width', 'border-style', 'border-radius',
];

/** Line breaks and lone spaces between tags travel through the HTML parser as these
 *  private-use characters, because libxml silently drops some whitespace-only text. */
const POST_NL = "\u{E000}";
const POST_SP = "\u{E001}";

/** Does this post body contain HTML (or a [caption] shortcode)? */
function post_has_html(string $raw): bool {
    return str_contains($raw, '<') || stripos($raw, '[caption') !== false;
}

/** Regex alternation of every tag name the parser is allowed to see. */
function post_html_known_re(): string {
    static $re = null;
    return $re ??= implode('|', array_merge(array_keys(POST_HTML_TAGS), POST_HTML_UNWRAP));
}

/** WordPress's [caption …]<a><img></a> Caption text[/caption] → <figure>/<figcaption>.
 *  Only align (one of WordPress's four classes) and a numeric width are taken from
 *  the shortcode; the result is cleaned like any other HTML afterwards. */
function post_caption_shortcodes(string $raw): string {
    $out = preg_replace_callback('#\[caption\b([^\]]*)\](.*?)\[/caption\]#is', static function (array $m): string {
        $attrs = [];
        if (preg_match_all('/([a-z]+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\']+))/i', $m[1], $am, PREG_SET_ORDER)) {
            foreach ($am as $a) {
                $attrs[strtolower($a[1])] = $a[2] !== '' ? $a[2] : (($a[3] ?? '') !== '' ? $a[3] : ($a[4] ?? ''));
            }
        }
        $align = strtolower($attrs['align'] ?? '');
        $align = in_array($align, ['alignleft', 'aligncenter', 'alignright', 'alignnone'], true) ? $align : 'alignnone';
        $width = preg_match('/^\d{1,4}$/', $attrs['width'] ?? '') ? (int) $attrs['width'] : 0;
        // As in WordPress: the image (optionally inside a link) comes first, the
        // caption is the text after it — or an old-style caption="…" attribute.
        $media = $m[2];
        $text  = '';
        if (preg_match('#^\s*((?:<a\s[^>]*>\s*)?<img\s[^>]*>(?:\s*</a>)?)(.*)$#is', $m[2], $cm)) {
            $media = $cm[1];
            $text  = trim($cm[2]);
        }
        if ($text === '' && isset($attrs['caption'])) {
            $text = $attrs['caption'];
        }
        return '<figure class="wp-caption ' . $align . '"' . ($width > 0 ? ' style="width: ' . $width . 'px"' : '') . '>'
            . $media . ($text !== '' ? '<figcaption class="wp-caption-text">' . $text . '</figcaption>' : '')
            . '</figure>';
    }, $raw);
    return $out ?? $raw;
}

/** Turn a post body into ASCII HTML that libxml can parse without surprises.
 *  $report['removed'] collects what was taken out, for the admin form. */
function post_html_prepare(string $raw, array &$report): string {
    $raw = str_replace(["\r\n", "\r", POST_NL, POST_SP], ["\n", "\n", '', ''], $raw);
    $raw = mb_scrub($raw, 'UTF-8');
    // Control characters are never content, and a NUL would end libxml's input early.
    $raw = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $raw) ?? $raw;
    $raw = post_caption_shortcodes($raw);

    // HTML comments (e.g. WordPress block markers) are not content. A comment alone
    // on its line takes the line with it; one standing between blank lines
    // (WordPress's <!--more-->) also takes one of them, so the gap stays one.
    // An unclosed "<!--" is left alone and shown as text below, instead of hiding the rest.
    $raw = preg_replace('/(?:\A|(?<=\n\n))[ \t]*<!--(?:(?!-->)[^\n])*-->[ \t]*(?:\n[ \t]*(?:\n|\z)|\z)/', '', $raw) ?? $raw;
    $raw = preg_replace('/^[ \t]*(?:<!--(?:(?!-->).)*-->[ \t]*)+(?:\n|\z)/m', '', $raw) ?? $raw;
    $raw = preg_replace('/<!--.*?-->/s', '', $raw) ?? $raw;

    // Dangerous tags go WITH their contents — but only complete ones. A lone
    // "<script>" with no closing tag is turned into visible text below, so it can
    // never swallow the rest of the post.
    $raw = preg_replace_callback('#<(' . implode('|', POST_HTML_DROP_PAIRED) . ')(?=[\s/>])[^>]*>.*?</\1\s*>#is',
        static function (array $m) use (&$report): string {
            $report['removed'][] = 'the <' . strtolower($m[1]) . '> tag and everything inside it';
            return '';
        }, $raw) ?? $raw;
    $raw = preg_replace_callback('#<(' . implode('|', POST_HTML_DROP_SINGLE) . ')(?=[\s/>])[^<>]*>#i',
        static function (array $m) use (&$report): string {
            $report['removed'][] = 'the <' . strtolower($m[1]) . '> tag';
            return '';
        }, $raw) ?? $raw;

    // Snippets that passed through Word or Google Docs come back with curly quotes
    // around attribute values (href=“…”), which would break every link and image.
    $raw = preg_replace_callback('#<[a-z][^<>]*>#i', static function (array $m): string {
        $tag = preg_replace('/=(\s*)[“”„]([^“”„"<>]*)[“”]/u', '=$1"$2"', $m[0]) ?? $m[0];
        return preg_replace("/=(\\s*)[‘’]([^‘’'<>]*)[‘’]/u", "=\$1'\$2'", $tag) ?? $tag;
    }, $raw) ?? $raw;

    // A "<" or ">" inside a quoted attribute value (alt="Bob <3 coffee") is part of
    // the value, not a tag: encode it, so the tag around it still counts as complete.
    $raw = preg_replace_callback('#<(?:' . post_html_known_re() . ')(?=[\s/>])(?:[^<>"\'=]|=\s*"[^"]*"|=\s*\'[^\']*\'|=)*>#i',
        static fn (array $m): string => preg_replace_callback('/=\s*(?:"[^"]*"|\'[^\']*\')/',
            static fn (array $v): string => strtr($v[0], ['<' => '&lt;', '>' => '&gt;']), $m[0]) ?? $m[0],
        $raw) ?? $raw;

    // Every "<" that does not start a complete, known tag is plain text.
    $raw = preg_replace('#<(?!/?(?:' . post_html_known_re() . ')(?=[\s/>])[^<>]*>)#i', '&lt;', $raw)
        ?? str_replace('<', '&lt;', $raw);

    // Keep the author's line breaks, and a lone space between two tags, out of
    // libxml's reach (it drops some whitespace-only text). Tags themselves untouched.
    $raw = preg_replace_callback('#(<[^<>]*>)|([^<]+)#', static function (array $m): string {
        if (($m[1] ?? '') !== '') {
            return $m[1];
        }
        $t = str_replace("\n", POST_NL, $m[2]);
        return (trim($t, " \t") === '') ? POST_SP . substr($t, 1) : $t;
    }, $raw) ?? $raw;

    // libxml reads bytes, not UTF-8: give it pure ASCII, every other character as
    // a numeric reference, so no encoding guess can garble a quote or an emoji.
    return mb_encode_numericentity($raw, [0x80, 0x10FFFF, 0, 0x1FFFFF], 'UTF-8');
}

/** Parse prepared ASCII HTML; returns the <body> element, or null.
 *  $tooDeep is set when tags were nested so deeply that libxml stopped reading. */
function post_html_parse(string $ascii, ?bool &$tooDeep = null): ?DOMElement {
    $doc  = new DOMDocument();
    $prev = libxml_use_internal_errors(true);    // HTML5 tags like <figure> are "invalid" to libxml: no log noise
    $ok   = $doc->loadHTML('<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8">'
        . '</head><body>' . $ascii . '</body></html>', LIBXML_NONET);
    $tooDeep = false;
    foreach (libxml_get_errors() as $err) {
        if (stripos($err->message, 'depth') !== false) {
            $tooDeep = true;
        }
    }
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    $body = $ok ? $doc->getElementsByTagName('body')->item(0) : null;
    return $body instanceof DOMElement ? $body : null;
}

/** HTML post body → safe HTML. $report gets 'no_alt' (image addresses without alt
 *  text) and 'removed' (what the cleaner took out), for the admin form. */
function post_html_render(string $raw, array $highlight = [], ?array &$report = null): string {
    $report = ['no_alt' => [], 'removed' => [], 'too_deep' => false];
    $body = post_html_parse(post_html_prepare($raw, $report), $report['too_deep']);
    if ($body === null) {
        return post_text_to_html(post_html_fallback_text($raw), $highlight);
    }
    return post_html_children($body, $highlight, $report, false);
}

/** Does this element sit on its own line on the page? */
function post_html_is_block(DOMNode $n): bool {
    if (!$n instanceof DOMElement) {
        return false;
    }
    $tag = strtolower($n->nodeName);
    if ($tag === 'br' || in_array($tag, POST_HTML_BLOCKS, true)) {
        return true;
    }
    if ($tag === 'img') {                         // WordPress's aligned images are blocks or floats
        return (bool) array_intersect(post_html_classes($n->getAttribute('class')), ['alignleft', 'aligncenter', 'alignright']);
    }
    if ($tag === 'a') {                           // …and so is a link around one
        $only = null;
        foreach ($n->childNodes as $c) {
            if ($c instanceof DOMElement) {
                if ($only !== null) {
                    return false;
                }
                $only = $c;
            } elseif ($c->nodeType === XML_TEXT_NODE && trim(strtr($c->nodeValue, [POST_NL => '', POST_SP => ''])) !== '') {
                return false;
            }
        }
        return $only !== null && post_html_is_block($only);
    }
    return false;
}

/** Is this a left- or right-aligned picture (an img or figure, or a link around one)? */
function post_html_is_float(DOMNode $n): bool {
    if (!$n instanceof DOMElement) {
        return false;
    }
    $tag = strtolower($n->nodeName);
    if ($tag === 'img' || $tag === 'figure') {
        return (bool) array_intersect(post_html_classes($n->getAttribute('class')), ['alignleft', 'alignright']);
    }
    if ($tag === 'a') {
        $only = null;
        foreach ($n->childNodes as $c) {
            if ($c instanceof DOMElement) {
                if ($only !== null) {
                    return false;
                }
                $only = $c;
            }
        }
        return $only !== null && post_html_is_float($only);
    }
    return false;
}

/** Does this element contain a block (so a <p> around it would be split by the browser)? */
function post_html_has_block(DOMElement $el): bool {
    foreach ($el->getElementsByTagName('*') as $d) {
        if (in_array(strtolower($d->nodeName), POST_HTML_BLOCKS, true)) {
            return true;
        }
    }
    return false;
}

/** Serialise an element's children. Text is rendered like a plain post; elements
 *  go through post_html_element(). Also fixes the spacing around blocks:
 *   - the line break typed right after a block (or <br>) is not drawn again, so a
 *     snippet with a blank line above and below gets the same gap on both sides;
 *   - inside a block, one line break just after the opening tag and one just
 *     before the closing tag are dropped, and whitespace-only lines there go;
 *   - whitespace between list items, and between an image and its caption, goes. */
function post_html_children(DOMNode $parent, array $highlight, array &$report, bool $inLink): string {
    $kids  = [];
    foreach ($parent->childNodes as $c) {
        $kids[] = $c;
    }
    $ptag  = strtolower($parent->nodeName);
    $box   = in_array($ptag, POST_HTML_BLOCKS, true) || $ptag === 'a';
    $list  = in_array($ptag, ['ul', 'ol', 'figure'], true);   // only items / image + caption: whitespace between them goes
    $last  = count($kids) - 1;
    $out   = '';
    foreach ($kids as $i => $n) {
        if ($n->nodeType === XML_TEXT_NODE) {
            $t = strtr($n->nodeValue, [POST_NL => "\n", POST_SP => ' ']);
            if ($i > 0 && post_html_is_block($kids[$i - 1])) {
                // After a block: its line break, or the spaces before text on the same line.
                // After a left/right picture with a blank line (or nothing) above it: all of
                // it, so the text beside the picture starts level with its top.
                $before = $i > 1 ? $kids[$i - 2] : null;
                $clear  = post_html_is_float($kids[$i - 1]) && ($before === null || ($before->nodeType === XML_TEXT_NODE
                    && preg_match('/\n[ \t]*\n[ \t]*$/', strtr($before->nodeValue, [POST_NL => "\n", POST_SP => ' ']))));
                $t = preg_replace($clear ? '/^\s+/' : '/^(?:[ \t]*\n|[ \t]+)/', '', $t, 1) ?? $t;
            }
            if ($box) {
                if ($i === 0) {
                    $t = preg_replace('/^[ \t]*\n/', '', $t, 1) ?? $t;
                }
                if ($i === $last) {
                    $t = preg_replace('/\n[ \t]*$/', '', $t, 1) ?? $t;
                }
                if (trim($t) === '' && ($i === 0 || $i === $last)) {
                    continue;
                }
            }
            if ($ptag === 'figcaption') {
                $t = $i === 0 ? ltrim($t) : $t;
                $t = $i === $last ? rtrim($t) : $t;
            }
            if ($t === '' || ($list && trim($t) === '')) {
                continue;
            }
            $out .= post_text_to_html($t, $highlight);
        } elseif ($n instanceof DOMElement) {
            $out .= post_html_element($n, $highlight, $report, $inLink);
        }
        // comments, CDATA (the inside of <style>/<script>), processing instructions: never output
    }
    return $out;
}

/** One element → safe HTML (or its children only, or nothing). */
function post_html_element(DOMElement $el, array $highlight, array &$report, bool $inLink): string {
    $tag = strtolower($el->nodeName);
    if (in_array($tag, POST_HTML_DROP_PAIRED, true) || in_array($tag, POST_HTML_DROP_SINGLE, true)) {
        $report['removed'][] = 'the <' . $tag . '> tag';
        return '';
    }
    // Written out as they stand, these would be re-nested by the browser in a way
    // that can close the post's own wrapper early and pull the sidebar and the
    // rest of the feed out of the page: an <li> not directly in a list, and a
    // heading inside a heading. Their text is kept, the tag goes.
    $parentTag = $el->parentNode instanceof DOMElement ? strtolower($el->parentNode->nodeName) : '';
    $misplaced = ($tag === 'li' && $parentTag !== 'ul' && $parentTag !== 'ol')
        || (in_array($tag, ['h2', 'h3', 'h4'], true) && post_html_in_heading($el));
    if (!isset(POST_HTML_TAGS[$tag]) || ($tag === 'a' && $inLink) || $misplaced) {   // a link inside a link: keep its text
        if ($tag !== 'a') {
            $report['removed'][] = 'the <' . $tag . '> tag' . ($misplaced ? ' where it cannot go' : '') . ' (its text is kept)';
        }
        return post_html_children($el, $highlight, $report, $inLink);
    }

    $attrs = '';
    if ($tag === 'a') {
        $href = post_html_url($el->getAttribute('href'), false);
        if ($href === null) {                     // no usable address: the words stay, the link goes
            if (trim($el->getAttribute('href')) !== '') {
                $report['removed'][] = 'a link whose address is not allowed (' . mb_strimwidth($el->getAttribute('href'), 0, 80, '…') . ')';
            }
            return post_html_children($el, $highlight, $report, $inLink);
        }
        $attrs .= ' href="' . e($href) . '"';
        $rel = array_intersect(
            preg_split('/\s+/', strtolower(trim($el->getAttribute('rel'))), -1, PREG_SPLIT_NO_EMPTY) ?: [],
            ['noopener', 'nofollow', 'sponsored', 'ugc']   // never noreferrer: 123greetings.com must see the visit came from here
        );
        if (strtolower(trim($el->getAttribute('target'))) === '_blank') {
            $attrs .= ' target="_blank"';
            $rel[] = 'noopener';                  // the new tab must not be able to steer this one
        }
        if ($rel) {
            $attrs .= ' rel="' . e(implode(' ', array_unique($rel))) . '"';
        }
    } elseif ($tag === 'img') {
        $src = post_html_url($el->getAttribute('src'), true);
        if ($src === null) {
            $report['removed'][] = 'an image whose address does not start with https:// (' . mb_strimwidth($el->getAttribute('src'), 0, 80, '…') . ')';
            return '';
        }
        $alt = trim(post_html_attr($el, 'alt'));
        if ($alt === '') {
            $report['no_alt'][] = $src;
        }
        $attrs .= ' src="' . e($src) . '" alt="' . e($alt) . '"';
        foreach (['width', 'height'] as $dim) {
            $v = trim($el->getAttribute($dim));
            if (preg_match('/^\d{1,4}$/', $v)) {
                $attrs .= ' ' . $dim . '="' . $v . '"';
            }
        }
        $attrs .= ' loading="lazy" decoding="async"';
    }

    $classes = post_html_classes($el->getAttribute('class'));
    if ($classes) {
        $attrs .= ' class="' . e(implode(' ', $classes)) . '"';
    }
    $style = post_css_clean($el->getAttribute('style'));
    if ($style !== '') {
        $attrs .= ' style="' . e($style) . '"';
    }
    $title = trim(post_html_attr($el, 'title'));
    if ($title !== '') {
        $attrs .= ' title="' . e(mb_substr($title, 0, 300)) . '"';
    }

    if ($tag === 'img' || $tag === 'br' || $tag === 'hr') {
        return '<' . $tag . $attrs . '>';
    }
    // A <p> holding a block would be split in two by the browser; write it as a <div>.
    $out   = ($tag === 'p' && post_html_has_block($el)) ? 'div' : $tag;
    $inner = post_html_children($el, $highlight, $report, $inLink || $tag === 'a');
    if ($inner === '' && $tag === 'figcaption') {
        return '';                                // nothing left to caption
    }
    return '<' . $out . $attrs . '>' . $inner . '</' . $out . '>';
}

/** Is this element inside an h2–h4? */
function post_html_in_heading(DOMElement $el): bool {
    for ($n = $el->parentNode; $n instanceof DOMElement; $n = $n->parentNode) {
        if (in_array(strtolower($n->nodeName), ['h2', 'h3', 'h4'], true)) {
            return true;
        }
    }
    return false;
}

/** An attribute's text, with the parser's private line-break characters undone. */
function post_html_attr(DOMElement $el, string $name): string {
    return strtr($el->getAttribute($name), [POST_NL => ' ', POST_SP => ' ']);
}

/** Keep only WordPress's alignment / caption classes. */
function post_html_classes(string $class): array {
    $keep = [];
    foreach (preg_split('/\s+/', strtolower($class), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $c) {
        if (in_array($c, POST_HTML_CLASSES, true)) {
            $keep[$c] = $c;
        }
    }
    return array_values($keep);
}

/** A link or image address, or null if it may not be used.
 *  Links: https://, http://, mailto:, a path on this site (/…) or #anchor.
 *  Images: https:// or a path on this site (the site's security rules block http:// images). */
function post_html_url(string $url, bool $image): ?string {
    $u = str_replace(["\t", "\n", "\r", POST_NL, POST_SP], '', $url);   // browsers ignore these inside URLs too
    $u = trim($u, "\x00..\x20");
    if ($u === '' || preg_match('/[\x00-\x1F\x7F]/', $u)) {
        return null;
    }
    $u = str_replace(' ', '%20', $u);
    if (preg_match('#^/(?![/\\\\])#', $u) || preg_match('#^https://[^/\\\\\s]#i', $u)) {
        return $u;
    }
    if (!$image && (preg_match('#^http://[^/\\\\\s]#i', $u) || preg_match('#^mailto:[^\s]+$#i', $u) || preg_match('/^#[\w-]*$/', $u))) {
        return $u;
    }
    return null;
}

/** Keep only harmless inline styles: listed properties with plain values (words,
 *  numbers, units, #colours, rgb()). No url(), no expression(), no position,
 *  no !important, no negative margins. Anything else is dropped. */
function post_css_clean(string $css): string {
    $css = strtr($css, [POST_NL => ' ', POST_SP => ' ']);
    if ($css === '' || str_contains($css, '\\') || str_contains($css, '/*')) {
        return '';
    }
    $keep = [];
    foreach (explode(';', $css) as $decl) {
        if (!str_contains($decl, ':')) {
            continue;
        }
        [$prop, $value] = array_map('trim', explode(':', $decl, 2));
        $prop = strtolower($prop);
        if (!in_array($prop, POST_CSS_PROPS, true) || $value === '' || mb_strlen($value) > 100) {
            continue;
        }
        if (!preg_match('/^(?:[a-z0-9#.%\s,-]|rgba?\(\s*[0-9.%,\s]+\))+$/i', $value)) {
            continue;
        }
        if (str_starts_with($prop, 'margin') && preg_match('/(^|\s)-/', $value)) {
            continue;
        }
        if ($prop === 'display' && !in_array(strtolower($value), ['block', 'inline', 'inline-block', 'none'], true)) {
            continue;
        }
        if ($prop === 'float' && !in_array(strtolower($value), ['left', 'right', 'none'], true)) {
            continue;
        }
        $keep[$prop] = $prop . ': ' . $value;
    }
    return implode('; ', $keep);
}

/** Text of an HTML post body without the HTML, for places that cannot show HTML.
 *  Blocks and <br> become line breaks. Images (and, unless $withCaptions, their
 *  captions) are left out; markers are left in. */
function post_visible_text(string $raw, bool $withCaptions = false): string {
    if (!post_has_html($raw)) {
        return $raw;
    }
    if (!$withCaptions) {
        $raw = preg_replace('#\[caption\b[^\]]*\].*?\[/caption\]#is', "\n", $raw) ?? $raw;
    }
    if (class_exists('DOMDocument')) {
        $report = ['no_alt' => [], 'removed' => []];
        $body = post_html_parse(post_html_prepare($raw, $report));
        if ($body !== null) {
            return post_html_text($body, $withCaptions);
        }
    }
    return post_html_fallback_text($raw);
}

function post_html_text(DOMNode $node, bool $withCaptions): string {
    $out = '';
    foreach ($node->childNodes as $n) {
        if ($n->nodeType === XML_TEXT_NODE) {
            $out .= strtr($n->nodeValue, [POST_NL => "\n", POST_SP => ' ']);
            continue;
        }
        if (!$n instanceof DOMElement) {
            continue;
        }
        $tag = strtolower($n->nodeName);
        if ($tag === 'img' || in_array($tag, POST_HTML_DROP_PAIRED, true) || in_array($tag, POST_HTML_DROP_SINGLE, true)
            || (!$withCaptions && ($tag === 'figure' || $tag === 'figcaption'))) {
            continue;
        }
        $block = $tag === 'br' || in_array($tag, POST_HTML_BLOCKS, true);
        $out  .= ($block ? "\n" : '') . post_html_text($n, $withCaptions) . ($block ? "\n" : '');
    }
    return $out;
}

/** Plain text of a post for labels, share text and email subjects. */
function post_plain_text(?string $text): string {
    return strip_post_markup(post_visible_text((string) $text));
}

/** Without the DOM extension: drop the known tags by pattern, keep the words. */
function post_html_fallback_text(string $raw): string {
    $t = str_replace(["\r\n", "\r"], "\n", $raw);
    $t = preg_replace('#\[caption\b[^\]]*\](.*?)\[/caption\]#is', '$1', $t) ?? $t;
    $t = preg_replace('/<!--.*?-->/s', '', $t) ?? $t;
    $t = preg_replace('#<(' . implode('|', POST_HTML_DROP_PAIRED) . ')(?=[\s/>])[^>]*>.*?</\1\s*>#is', '', $t) ?? $t;
    $all = post_html_known_re() . '|' . implode('|', POST_HTML_DROP_SINGLE);
    $t = preg_replace('#</?(?:' . $all . ')(?=[\s/>])[^<>]*>#i', '', $t) ?? $t;
    $t = html_entity_decode($t, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return preg_replace("/\n[ \t]*(?:\n[ \t]*){2,}/", "\n\n", $t) ?? $t;   // where images were: one blank line, not several
}

/** What the admin should hear about a post body before it is saved.
 *  'errors' block the save (an image without alt text; HTML on a server that
 *  cannot show it); 'notes' are shown after saving (what the cleaner removed,
 *  tags that were opened but not closed). */
function post_body_check(string $body): array {
    $out = ['errors' => [], 'notes' => []];
    if (!post_has_html($body)) {
        return $out;
    }
    if (!class_exists('DOMDocument')) {
        $out['errors'][] = 'This server cannot show HTML in posts (PHP’s DOM extension is not installed), so readers would only see the words. Remove the HTML, or ask the hosting company to enable PHP’s DOM extension.';
        return $out;
    }
    $report = null;
    post_html_render($body, [], $report);
    if ($report['too_deep']) {
        $out['errors'][] = 'The HTML has too many tags inside one another, and the end of the post would be lost. Remove some of the nested tags.';
    }
    foreach (array_unique($report['no_alt']) as $src) {
        $out['errors'][] = 'An image has no alt text. Describe the picture in alt="…" (for example alt="White cat with a guitar"): ' . $src;
    }
    foreach (array_unique($report['removed']) as $what) {
        $out['notes'][] = 'Removed ' . $what . '.';
    }
    foreach (['a', 'div', 'p', 'span', 'strong', 'b', 'em', 'i', 'u', 's', 'small', 'sup', 'sub', 'h2', 'h3', 'h4',
              'ul', 'ol', 'li', 'blockquote', 'figure', 'figcaption'] as $t) {
        $open  = preg_match_all('#<' . $t . '(?=[\s>])#i', $body);
        $close = preg_match_all('#</' . $t . '\s*>#i', $body);
        if ($open !== $close) {
            $out['notes'][] = 'Check the HTML: <' . $t . '> is opened ' . $open . ' time' . ($open === 1 ? '' : 's')
                . ' but closed ' . $close . ' time' . ($close === 1 ? '' : 's') . '.';
        }
    }
    return $out;
}

/** A display label for a post whose title is optional.
 *  Titles are not required — a morning can be just a piece of writing — but list
 *  views (archive, admin history, moderation headers) still need something
 *  clickable to show. Falls back to a short excerpt of the body, then to the
 *  permanent post number. Returns plain text; escape it at the point of output. */
function post_label(?string $title, ?string $body = null, int|string|null $postNumber = null, int $max = 70): string {
    $title = trim((string) $title);
    if ($title !== '') {
        return $title;
    }
    // No title — use the opening of the post itself, collapsed onto one line
    // (any HTML and **bold** / _italic_ markers removed, since this is plain text).
    $body = trim(post_plain_text($body));
    if ($body !== '') {
        $oneLine = trim((string) preg_replace('/\s+/u', ' ', $body));
        if ($oneLine !== '') {
            return mb_strimwidth($oneLine, 0, $max, '…');
        }
    }
    $n = (int) $postNumber;
    return $n > 0 ? 'Morning #' . $n : 'Untitled morning';
}

/** Parse a stored datetime (SQLite writes UTC) into an absolute Unix timestamp.
 *  Interpreting it as UTC — not the server's local zone — keeps "X ago" honest
 *  regardless of where the server runs. */
function db_time(string $datetime): int {
    $ts = strtotime($datetime . ' UTC');
    if ($ts === false) {
        $ts = strtotime($datetime);   // fall back for any non-standard stored value
    }
    return $ts !== false ? $ts : time();
}

/** Friendly "3 hr. ago" style timestamp from a stored (UTC) datetime string. */
function time_ago(string $datetime): string {
    $ts   = db_time($datetime);
    $diff = time() - $ts;
    if ($diff < 0)      $diff = 0;             // tiny clock skew → "just now", never "in the future"
    if ($diff < 60)     return 'just now';
    if ($diff < 3600)   return floor($diff / 60)   . ' min. ago';
    if ($diff < 86400)  return floor($diff / 3600) . ' hr. ago';
    if ($diff < 172800) return '1 day ago';
    if ($diff < 604800) return floor($diff / 86400) . ' days ago';
    return date('M j', $ts);
}

/** Exact, human-readable timestamp (in APP_TIMEZONE) from a stored UTC datetime,
 *  e.g. "Jul 24, 2026 · 2:05 PM". Used where an absolute time matters (moderation). */
function fmt_datetime(string $datetime): string {
    return date('M j, Y · g:i a', db_time($datetime));
}

/** Absolute, shareable URL for one post.
 *  SITE_URL is the source of truth — it is what the alert emails already use.
 *  But a blank constant must not silently yield "/question.php?id=7": that would
 *  paste into WhatsApp as a dead link, and nobody would report it. Fall back to
 *  the request host so the worst case is an unexpected domain, not a broken one. */
function share_link(int $questionId): string {
    $base = defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : '';
    if ($base === '') {
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
        $host  = (string) ($_SERVER['HTTP_HOST'] ?? '');
        $base  = $host !== '' ? ($https ? 'https://' : 'http://') . $host : '';
    }
    return $base . '/question.php?id=' . $questionId;
}

/** The text a reader shares — title, one-line excerpt, link:
 *
 *      What does it mean to be human?
 *      Some mornings the answer begins with a birthday. Some mornings with an…
 *      https://human.123greetings.com/question.php?id=25
 *
 *  An untitled post uses its own opening as the first line, so the excerpt is
 *  dropped — otherwise the same sentence would appear twice. */
function share_text(array $q): string {
    $lines = [];
    $title = trim((string) ($q['title'] ?? ''));

    if ($title !== '') {
        $lines[] = $title;
        // Plain text: drop any HTML and **bold**/_italic_ markers, flatten newlines to spaces.
        $body = trim((string) preg_replace('/\s+/u', ' ', post_plain_text($q['body'] ?? '')));
        if ($body !== '') {
            if (mb_strlen($body) > 120) {
                $cut = mb_substr($body, 0, 120);
                $sp  = mb_strrpos($cut, ' ');            // cut on a word, never mid-word
                if ($sp !== false && $sp > 60) { $cut = mb_substr($cut, 0, $sp); }
                $body = rtrim($cut, " ,.;:—-") . '…';
            }
            $lines[] = $body;
        }
    } else {
        $lines[] = post_label(null, $q['body'] ?? '', $q['post_number'] ?? null);
    }

    $lines[] = share_link((int) ($q['id'] ?? 0));
    return implode("\n", $lines);
}

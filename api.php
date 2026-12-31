<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
set_time_limit(60);

const UA = 'FreeLLMsTxtGenerator/1.0 (+https://freellmstxtgenerator.com)';
const MAX_BYTES = 2000000;
const MAX_PAGES = 40;
const MAX_FULL_PAGES = 20;
const MAX_PAGE_CHARS = 12000;
const MAX_LINK_CHECKS = 30;
const RATE_LIMIT = 20;      // requests
const RATE_WINDOW = 600;    // seconds

function fail(string $msg, int $code = 400): void {
    http_response_code($code);
    echo json_encode(['error' => $msg]);
    exit;
}

function rate_limit(): void {
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'cli';
    // behind a reverse proxy on a private network, the proxy appends the real visitor IP last
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE) && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $parts = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
        $ip = trim(end($parts));
    }
    $file = sys_get_temp_dir() . '/llmsgen_' . hash('sha256', $ip);
    $fh = @fopen($file, 'c+');
    if (!$fh) return;
    flock($fh, LOCK_EX);
    $now = time();
    $hits = array_filter((array) json_decode((string) stream_get_contents($fh), true), fn($t) => $t > $now - RATE_WINDOW);
    $over = count($hits) >= RATE_LIMIT;
    if (!$over) $hits[] = $now;
    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, json_encode(array_values($hits)));
    fclose($fh);
    if ($over) fail('Too many requests. Please try again in a few minutes.', 429);
}

/* ---------- safe fetching: public hosts only ---------- */

function public_ip(string $ip): bool {
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return false;
    $n = ip2long($ip);
    // carrier-grade NAT and multicast
    return !(($n & 0xFFC00000) === ip2long('100.64.0.0') || ($n & 0xF0000000) === ip2long('224.0.0.0'));
}

function make_handle(string $url) {
    $p = parse_url($url);
    if (!$p || empty($p['host']) || !in_array(strtolower($p['scheme'] ?? ''), ['http', 'https'], true)) return null;
    if (isset($p['user']) || isset($p['pass'])) return null;
    $port = $p['port'] ?? (strtolower($p['scheme']) === 'https' ? 443 : 80);
    if ($port !== 80 && $port !== 443) return null;
    $host = strtolower($p['host']);
    $ips = gethostbynamel($host);
    if (!$ips) return null;
    foreach ($ips as $ip) if (!public_ip($ip)) return null;

    $ch = curl_init($url);
    $buf = new stdClass();
    $buf->body = '';
    $buf->links = [];
    curl_setopt_array($ch, [
        CURLOPT_HEADERFUNCTION => function ($c, $line) use ($buf) {
            if (stripos($line, 'link:') === 0 && count($buf->links) < 20) $buf->links[] = trim(substr($line, 5));
            return strlen($line);
        },
        CURLOPT_RESOLVE => ["$host:$port:{$ips[0]}"],
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_USERAGENT => UA,
        CURLOPT_ENCODING => '',
        CURLOPT_PROXY => '',
        CURLOPT_WRITEFUNCTION => function ($c, $chunk) use ($buf) {
            if (strlen($buf->body) + strlen($chunk) > MAX_BYTES) return 0;
            $buf->body .= $chunk;
            return strlen($chunk);
        },
    ]);
    return [$ch, $buf];
}

/** Fetch many URLs in parallel, following up to 3 redirects with the same checks. */
function fetch_many(array $urls): array {
    $out = [];
    $pending = [];
    foreach ($urls as $u) $pending[$u] = $u;
    for ($hop = 0; $hop < 4 && $pending; $hop++) {
        $next = [];
        foreach (array_chunk($pending, 8, true) as $batch) {
            $mh = curl_multi_init();
            $handles = [];
            foreach ($batch as $orig => $u) {
                $h = make_handle($u);
                if (!$h) { $out[$orig] = ['status' => 0, 'body' => '', 'type' => '', 'url' => $u, 'links' => []]; continue; }
                curl_multi_add_handle($mh, $h[0]);
                $handles[$orig] = [$h[0], $h[1], $u];
            }
            do {
                curl_multi_exec($mh, $running);
                if ($running) curl_multi_select($mh, 1.0);
            } while ($running);
            foreach ($handles as $orig => [$ch, $buf, $u]) {
                $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                $redirect = (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL);
                if ($status >= 300 && $status < 400 && $redirect !== '') {
                    $next[$orig] = $redirect;
                } else {
                    $out[$orig] = ['status' => $status, 'body' => $buf->body, 'type' => (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE), 'url' => $u, 'links' => $buf->links];
                }
                curl_multi_remove_handle($mh, $ch);
            }
            curl_multi_close($mh);
        }
        $pending = $next;
    }
    foreach ($pending as $orig => $u) $out[$orig] = ['status' => 0, 'body' => '', 'type' => '', 'url' => $u, 'links' => []];
    return $out;
}

function fetch_one(string $url): array { return fetch_many([$url])[$url]; }

/* ---------- helpers ---------- */

function normalise(string $u): ?string {
    $u = trim($u);
    if ($u === '' || strlen($u) > 500 || preg_match('/\s/', $u)) return null;
    if (!preg_match('~^https?://~i', $u)) $u = 'https://' . $u;
    $p = parse_url($u);
    if (!$p || empty($p['host']) || strpos($p['host'], '.') === false) return null;
    return $u;
}

function origin(string $u): string {
    $p = parse_url($u);
    return $p['scheme'] . '://' . $p['host'];
}

function same_site(string $u, string $base): bool {
    $strip = fn($x) => preg_replace('/^www\./', '', strtolower((string) parse_url($x, PHP_URL_HOST)));
    return $strip($u) !== '' && $strip($u) === $strip($base);
}

function is_junk(string $u): bool {
    $path = strtolower((string) parse_url($u, PHP_URL_PATH));
    if (preg_match('~\.(jpe?g|png|gif|webp|svg|pdf|zip|mp4|mp3|css|js|xml|json|ico|woff2?)$~', $path)) return true;
    return (bool) preg_match('~/(login|log-in|signin|sign-in|signup|sign-up|register|cart|checkout|account|my-account|wp-admin|wp-login|search|tag|author|feed|page/\d+)(/|$|\.php)~', $path);
}

function section_of(string $u): string {
    $path = strtolower((string) parse_url($u, PHP_URL_PATH));
    if (preg_match('~/(docs?|documentation|help|guides?|api|kb|support)(/|$)~', $path)) return 'Docs';
    if (preg_match('~/(blogs?|news|articles?|insights)(/|$)~', $path)) return 'Blog';
    if (preg_match('~/(privacy|terms|legal|cookie|refund|disclaimer)~', $path)) return 'Optional';
    if (preg_match('~/(products?|features?|services?|solutions?|shop|collections?|categor(y|ies))(/|$)~', $path)) return 'Products and services';
    return 'Main pages';
}

function sitemap_locs(string $xml): array {
    if (substr($xml, 0, 2) === "\x1f\x8b") $xml = (string) @gzdecode($xml, MAX_BYTES * 4);
    preg_match_all('~<loc>\s*(?:<!\[CDATA\[)?\s*(.*?)\s*(?:\]\]>)?\s*</loc>~is', $xml, $m);
    $locs = array_map(fn($x) => html_entity_decode($x, ENT_QUOTES | ENT_XML1), array_slice($m[1], 0, 2000));
    return ['index' => stripos($xml, '<sitemapindex') !== false, 'locs' => $locs];
}

function read_sitemaps(array $candidates): array {
    $pages = [];
    foreach ($candidates as $sm) {
        $r = fetch_one($sm);
        if ($r['status'] !== 200) continue;
        $parsed = sitemap_locs($r['body']);
        if ($parsed['index']) {
            foreach (fetch_many(array_slice($parsed['locs'], 0, 6)) as $child) {
                if ($child['status'] !== 200) continue;
                $pages = array_merge($pages, array_slice(sitemap_locs($child['body'])['locs'], 0, 60));
            }
        } else {
            $pages = array_merge($pages, $parsed['locs']);
        }
        if ($pages) break;
    }
    return $pages;
}

function clean(string $s, int $max): string {
    if (!mb_check_encoding($s, 'UTF-8')) $s = mb_convert_encoding($s, 'UTF-8', 'ISO-8859-1');
    $s = html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $s = trim((string) preg_replace('/\s+/u', ' ', strip_tags($s)));
    $s = str_replace(['[', ']'], ['(', ')'], $s);
    return mb_strlen($s) > $max ? rtrim(mb_substr($s, 0, $max - 1)) . '…' : $s;
}

function meta_of(string $html): array {
    $title = preg_match('~<title[^>]*>(.*?)</title>~is', $html, $m) ? $m[1] : '';
    $desc = '';
    $siteName = '';
    preg_match_all('~<meta\b[^>]*>~i', $html, $tags);
    foreach ($tags[0] as $tag) {
        if (!preg_match('~\b(?:name|property)\s*=\s*["\']([^"\']+)["\']~i', $tag, $k)) continue;
        if (!preg_match('~\bcontent\s*=\s*(["\'])(.*?)\1~is', $tag, $v)) continue;
        $key = strtolower($k[1]);
        if ($key === 'description' || ($key === 'og:description' && $desc === '')) $desc = $v[2];
        if ($key === 'og:site_name') $siteName = $v[2];
    }
    return ['title' => clean($title, 90), 'desc' => clean($desc, 160), 'site' => clean($siteName, 60)];
}

function home_links(string $html, string $base): array {
    preg_match_all('~<a\b[^>]*\bhref\s*=\s*["\']([^"\'#]+)~i', $html, $m);
    $out = [];
    foreach ($m[1] as $href) {
        $href = html_entity_decode(trim($href), ENT_QUOTES | ENT_HTML5);
        if (strpos($href, '//') === 0) $href = 'https:' . $href;
        elseif (preg_match('~^https?://~i', $href)) {}
        elseif (preg_match('~^[a-z][a-z0-9+.-]*:~i', $href)) continue;
        else $href = origin($base) . '/' . ltrim($href, './');
        $out[] = $href;
    }
    return $out;
}

/* ---------- actions ---------- */

function generate(array $in): array {
    $mode = $in['mode'] ?? 'url';
    $raw = (string) ($in['value'] ?? '');
    if ($mode === 'list') {
        $pages = array_values(array_filter(array_map('normalise', preg_split('/[\s,]+/', $raw, -1, PREG_SPLIT_NO_EMPTY))));
        if (!$pages) fail('Please paste at least one valid URL.');
        $first = $pages[0];
    } else {
        $first = normalise($raw);
        if (!$first) fail('Please enter a valid website address.');
    }
    $root = origin($first);
    $home = fetch_one($root . '/');
    if ($home['status'] !== 200 && $mode === 'url') {
        fail($home['status'] ? "The website returned HTTP {$home['status']}. It may be blocking automated requests." : 'Could not reach that website.');
    }
    if ($home['status'] === 200) $root = origin($home['url']);
    $homeMeta = meta_of($home['status'] === 200 ? $home['body'] : '');

    if ($mode === 'sitemap') {
        $pages = read_sitemaps([$first]);
        if (!$pages) fail('No URLs found in that sitemap.');
    } elseif ($mode === 'url') {
        $candidates = [];
        $robots = fetch_one($root . '/robots.txt');
        if ($robots['status'] === 200 && preg_match_all('~^\s*sitemap:\s*(\S+)~im', $robots['body'], $m)) $candidates = array_slice($m[1], 0, 3);
        array_push($candidates, $root . '/sitemap.xml', $root . '/sitemap_index.xml', $root . '/wp-sitemap.xml');
        $pages = array_merge(home_links($home['body'], $root), read_sitemaps(array_unique($candidates)));
    }

    $want = ['Docs' => !empty($in['docs']), 'Blog' => !empty($in['blog']), 'Optional' => !empty($in['legal'])];
    $seen = [];
    $buckets = [];
    foreach ($pages as $u) {
        $u = preg_replace('/[#?].*$/', '', trim($u));
        if (!preg_match('~^https?://~i', $u) || preg_match('/[\s()<>]/', $u)) continue;
        if ($mode !== 'list' && (!same_site($u, $root) || is_junk($u))) continue;
        $key = rtrim((string) preg_replace('~^https?://(www\.)?~i', '', $u), '/');
        if (isset($seen[$key]) || ($mode !== 'list' && rtrim((string) parse_url($u, PHP_URL_PATH), '/') === '')) continue;
        $section = section_of($u);
        if ($mode !== 'list' && isset($want[$section]) && !$want[$section]) continue;
        $seen[$key] = true;
        $buckets[$section][] = $u;
    }
    // short paths first, then take from each section in turn
    foreach ($buckets as &$b) usort($b, fn($a, $c) => [substr_count($a, '/'), strlen($a)] <=> [substr_count($c, '/'), strlen($c)]);
    unset($b);
    $chosen = [];
    for ($i = 0; count($chosen) < MAX_PAGES; $i++) {
        $added = false;
        foreach ($buckets as $b) if (isset($b[$i]) && count($chosen) < MAX_PAGES) { $chosen[] = $b[$i]; $added = true; }
        if (!$added) break;
    }

    $full = !empty($in['full']);
    if ($full) $chosen = array_slice($chosen, 0, max(1, min(MAX_FULL_PAGES, (int) ($in['max'] ?? MAX_FULL_PAGES))));
    $fetched = fetch_many($chosen);
    if ($full) return full_text($chosen, $fetched, $home, $homeMeta, $root, $mode);
    $sections = [];
    $weak = 0;
    $count = 0;
    foreach ($chosen as $u) {
        $r = $fetched[$u];
        if ($r['status'] !== 200 || stripos($r['type'], 'text/html') === false) continue;
        $m = meta_of($r['body']);
        $title = $m['title'] !== '' ? $m['title'] : clean(ucwords(str_replace(['-', '_'], ' ', basename((string) parse_url($u, PHP_URL_PATH)))), 90);
        if ($title === '') $title = 'Page';
        if (mb_strlen($m['desc']) < 30) $weak++;
        $sections[section_of($u)][] = "- [$title]($u)" . ($m['desc'] !== '' ? ": {$m['desc']}" : '');
        $count++;
    }
    if (!$count && $home['status'] !== 200) fail('None of those pages could be read.');

    $name = $homeMeta['site'] ?: clean((string) preg_split('/\s+[|\-–—:]\s+/u', $homeMeta['title'])[0], 60);
    if ($name === '') $name = preg_replace('/^www\./', '', (string) parse_url($root, PHP_URL_HOST));
    $txt = "# $name\n\n> " . ($homeMeta['desc'] ?: 'Add a one-line summary of your website here.') . "\n";
    $sections['Main pages'] = array_merge(["- [Home]($root/)" . ($homeMeta['desc'] ? ": {$homeMeta['desc']}" : '')], $sections['Main pages'] ?? []);
    foreach (['Main pages', 'Products and services', 'Docs', 'Blog', 'Optional'] as $s) {
        if (!empty($sections[$s])) $txt .= "\n## $s\n" . implode("\n", $sections[$s]) . "\n";
    }
    return ['text' => $txt, 'pages' => $count + 1, 'weak' => $weak];
}

function validate(array $in): array {
    $pasted = $in['content'] ?? null;
    if (is_string($pasted) && trim($pasted) !== '') {
        $body = preg_replace('/^\xEF\xBB\xBF/', '', $pasted);
    } else {
        $url = normalise((string) ($in['value'] ?? ''));
        if (!$url) fail('Please enter a valid URL.');
        if (rtrim((string) parse_url($url, PHP_URL_PATH), '/') === '') $url = rtrim($url, '/') . '/llms.txt';
        $r = fetch_one($url);
        if ($r['status'] !== 200) fail($r['status'] ? "The file returned HTTP {$r['status']}." : 'Could not reach that address.');
        $body = preg_replace('/^\xEF\xBB\xBF/', '', $r['body']);
    }
    $checks = [];
    $add = function (string $level, string $msg) use (&$checks) { $checks[] = ['level' => $level, 'msg' => $msg]; };

    if (preg_match('/^\s*<(!doctype|html)/i', $body)) {
        $add('fail', 'This address returns an HTML page, not a text file');
        return ['checks' => $checks];
    }
    preg_match('/^\s*# \S/', $body) ? $add('pass', 'File starts with an H1 site name') : $add('fail', 'File should start with "# Site name"');
    preg_match('/^> \S/m', $body) ? $add('pass', 'Summary blockquote found') : $add('warn', 'No "> summary" line found');
    preg_match('/^## \S/m', $body) ? $add('pass', 'H2 sections found') : $add('warn', 'No "## Section" headings found');

    preg_match_all('/^\s*[-*]\s*\[([^\]]*)\]\((\S+?)\)(.*)$/m', $body, $links, PREG_SET_ORDER);
    if (!$links) { $add('fail', 'No Markdown links found'); return ['checks' => $checks]; }
    $add('pass', count($links) . ' links found');
    $bare = count(array_filter($links, fn($l) => !preg_match('/^\s*:\s*\S/', $l[3])));
    if ($bare) $add('warn', "$bare link(s) have no description");

    $targets = [];
    foreach ($links as $l) if (preg_match('~^https?://~i', $l[2])) $targets[$l[2]] = true;
    $targets = array_slice(array_keys($targets), 0, MAX_LINK_CHECKS);
    $broken = [];
    $unknown = 0;
    foreach (fetch_many($targets) as $u => $res) {
        if (in_array($res['status'], [404, 410], true) || $res['status'] >= 500) $broken[] = "$u ({$res['status']})";
        elseif ($res['status'] !== 200) $unknown++;
    }
    foreach (array_slice($broken, 0, 8) as $b) $add('fail', "Broken link: $b");
    if ($unknown) $add('warn', "$unknown link(s) could not be checked");
    if ($targets && !$broken) $add('pass', 'No broken links among ' . count($targets) . ' checked');
    return ['checks' => $checks];
}

/* ---------- llms-full.txt ---------- */

function page_markdown(string $html): string {
    if (!mb_check_encoding($html, 'UTF-8')) $html = mb_convert_encoding($html, 'UTF-8', 'ISO-8859-1');
    $doc = new DOMDocument();
    if (!@$doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) return '';
    $xp = new DOMXPath($doc);
    foreach (iterator_to_array($xp->query('//script|//style|//noscript|//nav|//header|//footer|//aside|//form|//svg|//iframe|//template')) as $n) {
        $n->parentNode?->removeChild($n);
    }
    $root = $xp->query('//main')->item(0) ?? $xp->query('//article')->item(0) ?? $xp->query('//body')->item(0);
    if (!$root) return '';
    $out = [];
    $length = 0;
    foreach ($xp->query('.//h1|.//h2|.//h3|.//h4|.//p[not(ancestor::li)]|.//li|.//pre|.//tr', $root) as $n) {
        $raw = $n->textContent;
        $text = $n->nodeName === 'pre' ? trim($raw) : trim((string) preg_replace('/\s+/u', ' ', $raw));
        if ($text === '') continue;
        $line = match ($n->nodeName) {
            'h1', 'h2' => "### $text",
            'h3', 'h4' => "#### $text",
            'li' => "- $text",
            'pre' => "```\n$text\n```",
            default => $text,
        };
        $length += mb_strlen($line);
        if ($length > MAX_PAGE_CHARS) { $out[] = '…'; break; }
        $out[] = $line;
    }
    return implode("\n\n", $out);
}

function full_text(array $chosen, array $fetched, array $home, array $homeMeta, string $root, string $mode): array {
    if ($mode !== 'list' && $home['status'] === 200) {
        array_unshift($chosen, $root . '/');
        $fetched[$root . '/'] = $home;
    }
    $name = $homeMeta['site'] ?: preg_replace('/^www\./', '', (string) parse_url($root, PHP_URL_HOST));
    $txt = "# $name\n\n> " . ($homeMeta['desc'] ?: 'Add a one-line summary of your website here.') . "\n";
    $count = 0;
    $weak = 0;
    foreach ($chosen as $u) {
        $r = $fetched[$u];
        if ($r['status'] !== 200 || stripos($r['type'], 'text/html') === false) continue;
        $body = page_markdown($r['body']);
        if (mb_strlen($body) < 100) $weak++;
        if ($body === '') continue;
        $m = meta_of($r['body']);
        $txt .= "\n---\n\n## " . ($m['title'] ?: $u) . "\n\nSource: $u\n\n$body\n";
        $count++;
    }
    if (!$count) fail('No readable text was found. Pages that are built only with JavaScript cannot be read.');
    return ['text' => $txt, 'pages' => $count, 'weak' => $weak];
}

/* ---------- robots.txt tester ---------- */

function robots_groups(string $body): array {
    $groups = [];
    $agents = [];
    $inRules = false;
    foreach (preg_split('/\r\n|\r|\n/', $body) as $i => $line) {
        $line = trim((string) preg_replace('/#.*$/', '', $line));
        if (!preg_match('/^([a-z-]+)\s*:\s*(.*)$/i', $line, $m)) continue;
        $key = strtolower($m[1]);
        if ($key === 'user-agent') {
            if ($inRules) { $agents = []; $inRules = false; }
            $agent = strtolower($m[2]);
            $agents[] = $agent;
            $groups[$agent] ??= [];
        } elseif ($key === 'allow' || $key === 'disallow') {
            $inRules = true;
            if ($m[2] === '') continue;
            foreach ($agents as $a) $groups[$a][] = [$key, $m[2], $i + 1];
        }
    }
    return $groups;
}

/** RFC 9309: the longest matching rule wins, Allow wins a tie. */
function robots_verdict(array $rules, string $path): array {
    $best = null;
    foreach ($rules as [$type, $pattern, $line]) {
        $pattern = (string) preg_replace('/\*{2,}/', '*', substr($pattern, 0, 300));
        if (substr_count($pattern, '*') > 8) continue;
        $end = substr($pattern, -1) === '$';
        $re = '~^' . str_replace('\*', '.*', preg_quote($end ? substr($pattern, 0, -1) : $pattern, '~')) . ($end ? '$' : '') . '~';
        if (!preg_match($re, $path)) continue;
        $len = strlen($pattern);
        if (!$best || $len > $best[0] || ($len === $best[0] && $type === 'allow')) $best = [$len, $type, $pattern, $line];
    }
    if (!$best) return ['allowed' => true, 'rule' => 'no matching rule'];
    return ['allowed' => $best[1] === 'allow', 'rule' => ucfirst($best[1]) . ': ' . $best[2] . " (line {$best[3]})"];
}

function robots_test(array $in): array {
    $url = normalise((string) ($in['value'] ?? ''));
    if (!$url) fail('Please enter a valid URL.');
    $p = parse_url($url);
    $path = ($p['path'] ?? '/') . (isset($p['query']) ? '?' . $p['query'] : '');
    $pasted = $in['content'] ?? null;
    $r = is_string($pasted) && trim($pasted) !== '' ? ['status' => 200, 'body' => $pasted] : fetch_one(origin($url) . '/robots.txt');
    if ($r['status'] === 0) fail('Could not reach that website.');
    if ($r['status'] >= 500) fail("robots.txt returned HTTP {$r['status']}. Crawlers may treat the whole site as blocked.");
    if ($r['status'] === 429 || $r['status'] === 403) fail("robots.txt returned HTTP {$r['status']} to this tool, so it could not be tested.");
    $found = $r['status'] === 200 && !preg_match('/^\s*</', $r['body']);
    $groups = $found ? robots_groups(substr($r['body'], 0, 500000)) : [];
    $rows = [];
    $bots = ['Googlebot', 'Bingbot', 'GPTBot', 'OAI-SearchBot', 'ChatGPT-User', 'ClaudeBot', 'Claude-SearchBot', 'Claude-User', 'PerplexityBot', 'Google-Extended', 'CCBot'];
    $one = $in['bot'] ?? null;
    if (is_string($one) && preg_match('/^[A-Za-z][A-Za-z0-9 ._-]{1,40}$/', $one)) $bots = [$one];
    foreach ($bots as $bot) {
        $key = strtolower($bot);
        $group = isset($groups[$key]) ? $key : (isset($groups['*']) ? '*' : null);
        $v = robots_verdict($group === null ? [] : $groups[$group], $path);
        $rows[] = ['level' => $v['allowed'] ? 'pass' : 'fail', 'label' => $v['allowed'] ? 'Allowed' : 'Blocked',
                   'msg' => "$bot · " . ($group === null ? 'no group applies' : "group \"$group\"") . " · {$v['rule']}"];
    }
    array_unshift($rows, ['level' => $found ? 'pass' : 'warn', 'label' => $found ? 'Found' : 'Missing',
        'msg' => $found ? "robots.txt read. Path tested: $path" : "No robots.txt file (HTTP {$r['status']}), so crawlers may access everything"]);
    return ['checks' => $rows];
}

/* ---------- llms.txt discovery checker (link relations) ---------- */

function link_relations(array $page): array {
    $found = [];
    foreach ($page['links'] as $header) {
        preg_match_all('~<([^>]*)>\s*((?:;\s*[^;,]+)*)~', $header, $m, PREG_SET_ORDER);
        foreach ($m as $l) {
            $rel = preg_match('~\brel\s*=\s*"?([^";]+)~i', $l[2], $x) ? strtolower(trim($x[1])) : '';
            $type = preg_match('~\btype\s*=\s*"?([^";]+)~i', $l[2], $x) ? strtolower(trim($x[1])) : '';
            $found[] = ['rel' => $rel, 'type' => $type, 'href' => $l[1], 'where' => 'Link header'];
        }
    }
    preg_match_all('~<link\b[^>]*>~i', $page['body'], $tags);
    foreach ($tags[0] as $tag) {
        $attr = fn(string $n) => preg_match('~\b' . $n . '\s*=\s*["\']([^"\']*)["\']~i', $tag, $x) ? $x[1] : '';
        $found[] = ['rel' => strtolower($attr('rel')), 'type' => strtolower($attr('type')), 'href' => html_entity_decode($attr('href')), 'where' => 'HTML <link>'];
    }
    return $found;
}

function absolute(string $href, string $page): string {
    if (preg_match('~^https?://~i', $href)) return $href;
    if (strpos($href, '//') === 0) return 'https:' . $href;
    if (strpos($href, '/') === 0) return origin($page) . $href;
    $path = (string) parse_url($page, PHP_URL_PATH);
    return origin($page) . substr($path, 0, (int) strrpos($path, '/')) . '/' . $href;
}

function discovery(array $in): array {
    $url = normalise((string) ($in['value'] ?? ''));
    if (!$url) fail('Please enter a valid page URL.');
    $page = fetch_one($url);
    if ($page['status'] !== 200) fail($page['status'] ? "The page returned HTTP {$page['status']}." : 'Could not reach that page.');
    $url = $page['url'];
    $rows = [];
    $add = function (string $level, string $msg) use (&$rows) { $rows[] = ['level' => $level, 'msg' => $msg]; };
    $is_text = fn(array $r) => $r['status'] === 200 && !preg_match('/^\s*<(!doctype|html)/i', $r['body']);

    $root = fetch_one(origin($url) . '/llms.txt');
    $is_text($root) ? $add('pass', 'llms.txt found at the site root') : $add('fail', 'No llms.txt text file at the site root');

    $links = link_relations($page);
    $described = array_values(array_filter($links, fn($l) => $l['rel'] === 'describedby' && stripos($l['href'], 'llms') !== false));
    $alternate = array_values(array_filter($links, fn($l) => $l['rel'] === 'alternate' && $l['type'] === 'text/markdown'));

    if ($described) {
        $target = absolute($described[0]['href'], $url);
        $add('pass', "rel=\"describedby\" found in {$described[0]['where']}: $target");
        if (!$is_text(fetch_one($target))) $add('fail', 'The describedby target does not return a text file');
    } else {
        $add('warn', 'No rel="describedby" link pointing to llms.txt');
    }
    if ($alternate) {
        $target = absolute($alternate[0]['href'], $url);
        $add('pass', "rel=\"alternate\" type=\"text/markdown\" found in {$alternate[0]['where']}: $target");
        if (!$is_text(fetch_one($target))) $add('fail', 'The Markdown target does not return a text file');
    } else {
        $add('warn', 'No rel="alternate" type="text/markdown" link for this page');
    }
    return ['checks' => $rows];
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') fail('POST only.', 405);
// JSON content type only, so other sites cannot call this from a visitor's browser
if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) fail('Invalid request.', 415);
$in = json_decode((string) file_get_contents('php://input', false, null, 0, 600000), true);
if (!is_array($in) || !is_string($in['value'] ?? null)) fail('Invalid request.');
if (is_string($in['content'] ?? null) && strlen($in['content']) > 200000) fail('That text is too large (limit 200 KB).');
rate_limit();

$result = match ($in['action'] ?? '') {
    'generate' => generate($in),
    'validate' => validate($in),
    'robots' => robots_test($in),
    'discovery' => discovery($in),
    default => fail('Unknown action.'),
};
echo json_encode($result, JSON_INVALID_UTF8_SUBSTITUTE);

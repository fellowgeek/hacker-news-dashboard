<?php
declare(strict_types=1);

namespace Broadsheet;

use PDO;

final class Edition
{
    public function __construct(private Store $store, private Http $http) {}

    public function refresh(string $feed): ?array
    {
        if (!in_array($feed, ['top', 'new'], true)) {
            throw new \InvalidArgumentException('Unknown feed');
        }
        $previous = $this->store->edition($feed);
        if ($previous && $previous['rankedAt'] > time() - 59) {
            return $previous;
        }
        // One writer also coalesces preview and image work shared by the two feeds.
        $lock = fopen($this->store->directory . '/refresh.lock', 'c');
        if (!$lock) {
            throw new \RuntimeException('Cannot open edition lock');
        }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                return $this->store->edition($feed);
            }
            $previous = $this->store->edition($feed);
            $attempt = $this->store->one('SELECT stamp FROM attempts WHERE feed=?', [$feed]);
            if (($previous && $previous['rankedAt'] > time() - 59) || ($attempt && $attempt['stamp'] > time() - 12)) {
                return $previous;
            }
            $now = time();
            $this->store->write('INSERT OR REPLACE INTO attempts VALUES (?,?)', [$feed, $now]);
            $stories = $this->rankedStories($feed);
            if (!$stories) {
                return $previous;
            }
            if (!$previous) {
                $this->store->publish($feed, $now, $stories);
            }
            $enriched = $this->enrich($stories);
            $edition = $this->store->publish($feed, $now, $enriched);
            $this->store->prune();
            return $edition;
        } finally {
            fclose($lock);
        }
    }

    private function rankedStories(string $feed): array
    {
        $origin = 'https://hacker-news.firebaseio.com/v0/';
        $reply = $this->http->fetch([$origin . $feed . 'stories.json'], 'json')[0];
        $ids = json_decode($reply['body'] ?? '', true);
        if (!is_array($ids) || !$ids) {
            throw new \RuntimeException('Hacker News ranking is unavailable');
        }
        $stories = [];
        foreach (array_chunk(array_unique(array_filter($ids, 'is_int')), 12) as $batch) {
            $urls = [];
            foreach ($batch as $id) {
                $urls[$id] = $origin . 'item/' . $id . '.json';
            }
            foreach ($this->http->fetch($urls, 'json') as $id => $page) {
                if ($page === null) {
                    throw new \RuntimeException('Hacker News items are unavailable');
                }
                $item = json_decode($page['body'], true, flags: JSON_THROW_ON_ERROR);
                if (!is_array($item) || ($item['type'] ?? '') !== 'story' || !empty($item['dead']) || !empty($item['deleted']) || !trim($item['title'] ?? '')) {
                    continue;
                }
                $discussion = 'https://news.ycombinator.com/item?id=' . $id;
                $article = webUrl($item['url'] ?? '');
                $stories[] = ['id' => $id, 'rank' => count($stories) + 1,
                    'title' => html_entity_decode(trim($item['title']), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                    'time' => $item['time'] ?? null, 'score' => $item['score'] ?? null, 'articleUrl' => $article,
                    'discussionUrl' => $discussion, 'excerpt' => $article ? null : (mb_substr(plainText($item['text'] ?? ''), 0, 1200) ?: null),
                    'preview' => null];
                if (count($stories) === 7) {
                    return $stories;
                }
            }
        }
        return $stories;
    }

    private function enrich(array $stories): array
    {
        $previews = [];
        $missing = [];
        $titles = [];
        foreach ($stories as $story) {
            $url = $story['articleUrl'];
            if (!$url || isset($titles[$url])) {
                continue;
            }
            $titles[$url] = $story['title'];
            $cached = $this->store->preview($url);
            if ($cached !== null) {
                $previews[$url] = $cached['value'];
            } else {
                $missing[$url] = $url;
            }
        }
        foreach ($this->http->fetch($missing, 'html') as $url => $page) {
            $preview = $page ? readPreview($page, $titles[$url]) : null;
            $this->store->savePreview($url, $preview);
            $previews[$url] = $preview;
        }
        foreach ($stories as $i => &$story) {
            $url = $story['articleUrl'];
            $preview = $previews[$url ?? ''] ?? null;
            if (!$preview) {
                continue;
            }
            if ($preview['description'] && $this->store->repeated($url, '$.description', $preview['description'])) {
                $preview['description'] = null;
            }
            $image = $preview['image'];
            if ($image && $this->store->repeated($url, '$.image.url', $image['url'])) {
                $image = null;
            }
            $preview['image'] = $i === 0 && $image ? $this->leadImage($image) : $image;
            $story['preview'] = $preview;
        }
        unset($story);
        return $stories;
    }

    private function leadImage(array $image): ?array
    {
        $id = hash('sha256', $image['url']);
        $cached = $this->store->image($id);
        if (!$cached || $cached['expires'] <= time()) {
            $page = $this->http->fetch([$image['url']], 'image')[0];
            $info = $page ? @getimagesizefromstring($page['body']) : false;
            if (!$info || !in_array($info['mime'], ['image/jpeg', 'image/png', 'image/webp'], true)
                || $info[0] < 200 || $info[1] < 100 || $info[0] * $info[1] > 24000000) {
                if (!empty($cached['mime'])) {
                    // Keep the last usable copy while the publisher is unavailable.
                    $this->store->write('UPDATE images SET expires=? WHERE id=?', [time() + 900, $id]);
                } else {
                    $this->store->saveImage($id, null, null);
                    return null;
                }
            } else {
                $this->store->saveImage($id, $page['body'], $info);
                $cached = ['mime' => $info['mime'], 'width' => $info[0], 'height' => $info[1]];
            }
        }
        if (empty($cached['mime'])) {
            return null;
        }
        return ['cacheId' => $id,
            'width' => (int) $cached['width'], 'height' => (int) $cached['height'], 'alt' => $image['alt']];
    }
}

final class Store
{
    public readonly PDO $db;
    public readonly string $directory;

    public function __construct()
    {
        $this->directory = getenv('HN_CACHE_DIR') ?: sys_get_temp_dir() . '/hn-broadsheet-' . substr(hash('sha256', __DIR__), 0, 16);
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            throw new \RuntimeException('Cannot create edition cache');
        }
        $this->db = new PDO('sqlite:' . $this->directory . '/editions.sqlite', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->db->exec('PRAGMA busy_timeout=3000');
        $this->db->exec('PRAGMA journal_mode=WAL');
        $this->db->exec('CREATE TABLE IF NOT EXISTS editions (feed TEXT PRIMARY KEY, checked INTEGER, body TEXT, image_id TEXT);
            CREATE TABLE IF NOT EXISTS attempts (feed TEXT PRIMARY KEY, stamp INTEGER);
            CREATE TABLE IF NOT EXISTS previews (url TEXT PRIMARY KEY, host TEXT, body TEXT, expires INTEGER);
            CREATE INDEX IF NOT EXISTS preview_host ON previews(host);
            CREATE TABLE IF NOT EXISTS images (id TEXT PRIMARY KEY, body BLOB, mime TEXT, width INTEGER, height INTEGER, expires INTEGER)');
    }

    public function one(string $sql, array $args): ?array
    {
        $query = $this->db->prepare($sql);
        $query->execute($args);
        return $query->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function write(string $sql, array $args): void
    {
        $this->db->prepare($sql)->execute($args);
    }

    public function edition(string $feed): ?array
    {
        $row = $this->one('SELECT body FROM editions WHERE feed=?', [$feed]);
        return $row ? json_decode($row['body'], true, flags: JSON_THROW_ON_ERROR) : null;
    }

    public function publish(string $feed, int $checked, array $stories): array
    {
        $body = ['version' => 1, 'feed' => $feed, 'rankedAt' => $checked, 'stories' => $stories,
            'revision' => substr(hash('sha256', json_encode($stories, JSON_THROW_ON_ERROR)), 0, 20)];
        $imageId = $stories[0]['preview']['image']['cacheId'] ?? null;
        $this->write('INSERT OR REPLACE INTO editions VALUES (?,?,?,?)', [$feed, $checked, json_encode($body, JSON_THROW_ON_ERROR), $imageId]);
        return $body;
    }

    public function preview(string $url): ?array
    {
        $row = $this->one('SELECT body FROM previews WHERE url=? AND expires>?', [$url, time()]);
        return $row ? ['value' => json_decode($row['body'], true)] : null;
    }

    public function savePreview(string $url, ?array $preview): void
    {
        $this->write('INSERT OR REPLACE INTO previews VALUES (?,?,?,?)', [$url, parse_url($url, PHP_URL_HOST),
            json_encode($preview, JSON_THROW_ON_ERROR), time() + ($preview === null ? 900 : 43200)]);
    }

    public function repeated(string $url, string $field, string $value): bool
    {
        return (bool) $this->one('SELECT 1 FROM previews WHERE host=? AND url<>? AND expires>? AND json_extract(body,?)=? LIMIT 1',
            [parse_url($url, PHP_URL_HOST), $url, time(), $field, $value]);
    }

    public function image(string $id, bool $bytes = false): ?array
    {
        $columns = $bytes ? 'body,mime,width,height,expires' : 'mime,width,height,expires';
        return $this->one("SELECT $columns FROM images WHERE id=?", [$id]);
    }

    public function saveImage(string $id, ?string $bytes, ?array $info): void
    {
        $query = $this->db->prepare('INSERT OR REPLACE INTO images VALUES (?,?,?,?,?,?)');
        $query->bindValue(1, $id);
        $query->bindValue(2, $bytes, $bytes === null ? PDO::PARAM_NULL : PDO::PARAM_LOB);
        $query->bindValue(3, $info['mime'] ?? null);
        $query->bindValue(4, $info[0] ?? null);
        $query->bindValue(5, $info[1] ?? null);
        $query->bindValue(6, time() + ($info ? 43200 : 900));
        $query->execute();
    }

    public function prune(): void
    {
        $this->write('DELETE FROM previews WHERE expires<?', [time() - 86400]);
        $this->write('DELETE FROM images WHERE expires<? AND id NOT IN (SELECT image_id FROM editions WHERE image_id IS NOT NULL)', [time() - 86400]);
    }
}

function plainText(string $text): string
{
    $text = preg_replace('~</?(?:p|br|div|li)\b[^>]*>~i', ' ', $text);
    return trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
}

function readPreview(array $page, string $headline): ?array
{
    if (!in_array($page['type'], ['text/html', 'application/xhtml+xml'], true) || trim($page['body']) === '') {
        return null;
    }
    try {
        $document = \Dom\HTMLDocument::createFromString($page['body'], LIBXML_NOERROR);
    } catch (\ValueError | \DOMException) {
        return null;
    }
    $head = $document->getElementsByTagName('head')->item(0);
    if (!$head) {
        return null;
    }
    $base = webUrl($head->getElementsByTagName('base')->item(0)?->getAttribute('href') ?? '', $page['url']) ?? $page['url'];
    $fields = [];
    $images = [];
    foreach ($head->getElementsByTagName('meta') as $meta) {
        $key = strtolower(trim($meta->getAttribute('property') ?: ($meta->getAttribute('name') ?? '')));
        $value = trim($meta->getAttribute('content') ?? '');
        if ($key !== '' && $value !== '') {
            $fields[$key] ??= $value;
            if ($key === 'og:image' || $key === 'og:image:url') {
                $images[] = ['url' => $value];
            } elseif (str_starts_with($key, 'og:image:')) {
                if (!$images && $key === 'og:image:secure_url') {
                    $images[] = ['url' => $value];
                }
                if ($images) {
                    $images[array_key_last($images)][substr($key, 9)] = $value;
                }
            }
        }
    }
    $title = plainText($fields['og:title'] ?? $fields['twitter:title'] ?? $head->getElementsByTagName('title')->item(0)?->textContent ?? '');
    $site = plainText($fields['og:site_name'] ?? '');
    $description = null;
    foreach (['og:description', 'twitter:description', 'description'] as $key) {
        $candidate = plainText($fields[$key] ?? '');
        if (mb_strlen($candidate) < 22 || in_array(mb_strtolower($candidate), array_map('mb_strtolower', [$title, $headline, $site]), true)
            || preg_match('/^(?:sign (?:up|in)|subscribe to|enable javascript|accept (?:all )?cookies|software (?:engineer|developer)\b|access denied)/iu', $candidate)) {
            continue;
        }
        $description = mb_substr($candidate, 0, 1200);
        break;
    }
    $canonical = webUrl($fields['og:url'] ?? '', $base);
    foreach ($head->getElementsByTagName('link') as $link) {
        if (!$canonical && in_array('canonical', preg_split('/\s+/', strtolower($link->getAttribute('rel') ?? '')), true)) {
            $canonical = webUrl($link->getAttribute('href') ?? '', $base);
        }
    }
    $image = null;
    if (isset($fields['twitter:image']) || isset($fields['twitter:image:src'])) {
        $images[] = ['url' => $fields['twitter:image'] ?? $fields['twitter:image:src'], 'alt' => $fields['twitter:image:alt'] ?? ''];
    }
    foreach ($images as $candidate) {
        $url = webUrl($candidate['secure_url'] ?? '', $base) ?? webUrl($candidate['url'], $base);
        if (!$url || preg_match('~(?:^|[/_.-])(?:logo|favicon|avatar|placeholder)(?:[/_.-]|$)~i', parse_url($url, PHP_URL_PATH) ?? '')) {
            continue;
        }
        $width = (int) ($candidate['width'] ?? 0);
        $height = (int) ($candidate['height'] ?? 0);
        if (($width && $width < 200) || ($height && $height < 100)) {
            continue;
        }
        $image = ['url' => $url, 'width' => $width ?: null, 'height' => $height ?: null,
            'alt' => mb_substr(plainText($candidate['alt'] ?? ''), 0, 300)];
        break;
    }
    return ['title' => mb_substr($title, 0, 500) ?: null, 'siteName' => mb_substr($site, 0, 120) ?: null,
        'description' => $description, 'finalUrl' => $page['url'], 'canonicalUrl' => $canonical, 'image' => $image];
}

/** Resolve document, canonical and redirect references against the final document URL. */
function webUrl(string $reference, string $base = ''): ?string
{
    $reference = trim(explode('#', $reference, 2)[0]);
    if ($reference === '' || preg_match('/[\x00-\x20\x7f\\\\]/', $reference)) {
        return null;
    }
    if (!preg_match('~^[a-z][a-z0-9+.-]*:~i', $reference)) {
        $parent = parse_url($base);
        if (!is_array($parent) || !isset($parent['scheme'], $parent['host'])) {
            return null;
        }
        $origin = $parent['scheme'] . '://' . $parent['host'] . (isset($parent['port']) ? ':' . $parent['port'] : '');
        $path = $parent['path'] ?? '/';
        if (str_starts_with($reference, '//')) {
            $reference = $parent['scheme'] . ':' . $reference;
        } elseif ($reference[0] === '?') {
            $reference = $origin . $path . $reference;
        } else {
            $reference = $origin . ($reference[0] === '/' ? '' : substr($path, 0, (int) strrpos($path, '/') + 1)) . $reference;
        }
    }
    $parts = parse_url($reference);
    if (!is_array($parts) || !isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])
        || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
        || (isset($parts['port']) && !in_array($parts['port'], [80, 443], true))) {
        return null;
    }
    $host = strtolower(rtrim($parts['host'], '.'));
    $ip = trim($host, '[]');
    if (!filter_var($ip, FILTER_VALIDATE_IP) && (!str_contains($host, '.') || !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME))) {
        return null;
    }
    $segments = [];
    $path = $parts['path'] ?? '/';
    foreach (explode('/', substr($path, 1)) as $segment) {
        if ($segment === '..') {
            array_pop($segments);
        } elseif ($segment !== '.') {
            $segments[] = $segment;
        }
    }
    if (str_ends_with($path, '/.') || str_ends_with($path, '/..')) {
        $segments[] = '';
    }
    return strtolower($parts['scheme']) . '://' . $host . (isset($parts['port']) ? ':' . $parts['port'] : '')
        . '/' . implode('/', $segments) . (isset($parts['query']) ? '?' . $parts['query'] : '');
}

class Http
{
    private array $addresses = [];
    private ?int $deadline = null;

    private function publicAddress(string $host): ?string
    {
        $host = trim($host, '[]');
        if (array_key_exists($host, $this->addresses)) {
            return $this->addresses[$host];
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $addresses = [$host];
        } else {
            $records = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];
            $addresses = array_values(array_filter(array_map(static fn($r) => $r['ip'] ?? $r['ipv6'] ?? null, $records)));
        }
        foreach ($addresses as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)
                || preg_match('/^(?:::ffff:|64:ff9b:|2002:)/i', $ip)) {
                return $this->addresses[$host] = null;
            }
        }
        return $this->addresses[$host] = ($addresses[0] ?? null);
    }

    /** Bounded GETs. Publisher DNS is checked and pinned again on each redirect. */
    public function fetch(array $urls, string $kind): array
    {
        // Share the request budget across rankings, publisher previews and the lead image.
        $this->deadline ??= hrtime(true) + 15_000_000_000;
        $results = array_fill_keys(array_keys($urls), null);
        foreach (array_chunk($urls, 4, true) as $batch) {
            $pending = $batch;
            for ($hop = 0; $pending && $hop <= 3; $hop++) {
                if (hrtime(true) >= $this->deadline) {
                    return $results;
                }
                $following = [];
                $multi = curl_multi_init();
                $transfers = [];
                foreach ($pending as $key => $url) {
                    $url = webUrl($url);
                    if (!$url) {
                        continue;
                    }
                    $transfer = $this->transfer($url, $kind);
                    if ($transfer) {
                        $transfers[$key] = $transfer;
                        curl_multi_add_handle($multi, $transfer->handle);
                    }
                }
                do {
                    $status = curl_multi_exec($multi, $active);
                    if ($active && $status === CURLM_OK && curl_multi_select($multi, 0.25) === -1) {
                        usleep(1000);
                    }
                } while ($active && $status === CURLM_OK);
                $errors = [];
                while ($message = curl_multi_info_read($multi)) {
                    $errors[spl_object_id($message['handle'])] = $message['result'];
                }
                foreach ($transfers as $key => $t) {
                    $code = curl_getinfo($t->handle, CURLINFO_RESPONSE_CODE);
                    $error = $errors[spl_object_id($t->handle)] ?? CURLE_FAILED_INIT;
                    if (in_array($code, [301, 302, 303, 307, 308], true) && $t->location !== '') {
                        $target = webUrl($t->location, $t->url);
                        if ($target) {
                            $following[$key] = $target;
                        }
                    } elseif ($code >= 200 && $code < 300 && ($error === CURLE_OK || ($t->enough && $error === CURLE_WRITE_ERROR))) {
                        $results[$key] = ['url' => $t->url, 'body' => $t->body, 'type' => strtolower(explode(';', curl_getinfo($t->handle, CURLINFO_CONTENT_TYPE) ?: '')[0])];
                    }
                    curl_multi_remove_handle($multi, $t->handle);
                }
                unset($transfers, $multi);
                $pending = $following;
            }
        }
        return $results;
    }

    private function transfer(string $url, string $kind): ?object
    {
        if (hrtime(true) >= $this->deadline) {
            return null;
        }
        $host = parse_url($url, PHP_URL_HOST);
        $port = parse_url($url, PHP_URL_PORT) ?: (str_starts_with($url, 'https:') ? 443 : 80);
        $ip = $this->publicAddress($host);
        $remainingMs = (int) (($this->deadline - hrtime(true)) / 1_000_000);
        if ($ip === null || $remainingMs <= 0) {
            return null;
        }
        $limit = match ($kind) { 'html' => 262144, 'image' => 4194304, default => 1048576 };
        $handle = curl_init($url);
        $t = (object) ['handle' => $handle, 'url' => $url, 'body' => '', 'location' => '', 'enough' => false];
        curl_setopt_array($handle, [
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_PROXY => '', CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT_MS => 1800, CURLOPT_TIMEOUT_MS => min(4200, $remainingMs), CURLOPT_NOSIGNAL => true,
            CURLOPT_USERAGENT => 'HackerNewsBroadsheet/1.0 (article previews)', CURLOPT_ENCODING => '',
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use ($t): int {
                if (stripos($line, 'location:') === 0) {
                    $t->location = trim(substr($line, 9));
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use ($t, $kind, $limit): int {
                $remaining = $limit - strlen($t->body);
                $t->body .= substr($chunk, 0, $remaining);
                if ($kind === 'html' && (stripos($t->body, '</head>') !== false || strlen($chunk) >= $remaining)) {
                    $t->enough = true;
                    return 0;
                }
                return strlen($chunk) > $remaining ? 0 : strlen($chunk);
            },
        ]);
        if (!filter_var(trim($host, '[]'), FILTER_VALIDATE_IP)) {
            $pinned = str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
            curl_setopt($handle, CURLOPT_RESOLVE, ["$host:$port:$pinned"]);
        }
        return $t;
    }
}

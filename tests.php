<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/edition.php';
use Broadsheet\{Edition, Http, Store};
use function Broadsheet\{readPreview, webUrl, plainText};

// A deterministic upstream lets the same fixture exercise ranking, caching and outage recovery.
final class FixtureHttp extends Http
{
    public int $publishers = 0;
    public bool $unavailable = false;

    public function fetch(array $urls, string $kind): array
    {
        $responses = [];
        foreach ($urls as $key => $url) {
            if ($kind === 'html') {
                $this->publishers++;
                $responses[$key] = ['url' => $url, 'type' => 'text/html', 'body' => '<head><meta property="og:title" content="Publisher title"></head>'];
                continue;
            }
            if (str_ends_with($url, 'stories.json')) {
                $responses[$key] = $this->unavailable ? null : ['body' => json_encode(range(1, 18))];
                continue;
            }
            $id = (int) basename($url, '.json');
            $item = match (true) {
                $id <= 5 => ['type' => 'job', 'title' => 'Hiring'],
                $id === 6 => null,
                $id === 7 => ['type' => 'story', 'dead' => true, 'title' => 'Dead'],
                $id === 8 => ['type' => 'story', 'deleted' => true, 'title' => 'Deleted'],
                $id === 9 => ['type' => 'story', 'title' => 'Ask HN: Questions?', 'text' => '<p>Ask &amp; answer.</p>'],
                default => ['type' => 'story', 'title' => "Story $id", 'url' => 'https://example.org/shared', 'score' => 0],
            };
            $responses[$key] = ['body' => json_encode($item)];
        }
        return $responses;
    }
}

$dir = sys_get_temp_dir() . '/broadsheet-test-' . bin2hex(random_bytes(6));
putenv('HN_CACHE_DIR=' . $dir);
try {
    $store = new Store();
    $transport = new FixtureHttp();
    $service = new Edition($store, $transport);
    $first = $service->refresh('top');
    if (array_column($first['stories'], 'id') !== range(9, 15) || array_column($first['stories'], 'rank') !== range(1, 7)) {
        throw new RuntimeException('Ranking did not backfill in HN order');
    }
    if ($first['stories'][0]['excerpt'] !== 'Ask & answer.' || $first['stories'][1]['preview']['title'] !== 'Publisher title' || $first['stories'][1]['score'] !== 0) {
        throw new RuntimeException('Normalized story fields are incorrect');
    }
    $second = $service->refresh('top');
    $service->refresh('new');
    if ($first !== $second || $transport->publishers !== 1) {
        throw new RuntimeException('A duplicate URL was fetched again');
    }
    $saved = $store->publish('top', time() - 300, $first['stories']);
    $store->write('DELETE FROM attempts WHERE feed=?', ['top']);
    $transport->unavailable = true;
    try {
        $service->refresh('top');
        throw new LogicException('A missing upstream ranking must fail');
    } catch (RuntimeException $expected) {
        if ($store->edition('top') !== $saved) {
            throw new LogicException('An outage replaced the saved edition');
        }
    }
    echo "Edition ranking, caching and outage fixtures passed.\n";
} finally {
    unset($service, $store);
    foreach (glob($dir . '/*') ?: [] as $file) unlink($file);
    if (is_dir($dir)) rmdir($dir);
}

function check(mixed $actual, mixed $expected, string $label): void
{
    if ($actual !== $expected) {
        throw new RuntimeException("Failed: $label; got " . var_export($actual, true));
    }
}

$html = <<<'HTML'
<!doctype html><html><head><base href="../assets/"><meta charset="utf-8">
<title>HTML title</title><meta property="og:title" content="Publisher &amp; title">
<meta property="og:description" content="Publisher &amp; title">
<meta name="twitter:description" content="A useful, article-specific description of this project.">
<meta property="og:image" content="logo.png"><meta property="og:image:width" content="50">
<meta property="og:image" content="./chart.png"><meta property="og:image:width" content="800">
<meta property="og:image:alt" content="A chart of measured performance">
<link rel="canonical" href="/read/article"></head><body>Unrelated article text</body></html>
HTML;
$page = ['url' => 'https://example.org/news/today/article', 'body' => $html, 'type' => 'text/html'];
$p = readPreview($page, 'HN headline');
check($p['title'], 'Publisher & title', 'publisher title');
check($p['description'], 'A useful, article-specific description of this project.', 'fallback after duplicate description');
check($p['canonicalUrl'], 'https://example.org/read/article', 'canonical URL');
check($p['image']['url'], 'https://example.org/news/assets/chart.png', 'second image and relative base');
check($p['image']['width'], 800, 'image-specific dimensions');
check($p['image']['alt'], 'A chart of measured performance', 'image-specific alt text');
check(readPreview(array_merge($page, ['type' => 'application/pdf']), 'HN'), null, 'non-HTML article');
$page['body'] = '<html><head><title>A Perfect SimCity</title><meta name="description" content="Software Engineer"></head></html>';
check(readPreview($page, 'A Perfect SimCity')['description'], null, 'generic bio omitted');
check(plainText('<p>A question &amp; an answer.</p><p>Another paragraph.</p>'), 'A question & an answer. Another paragraph.', 'HN text post excerpt');
check(webUrl('?edition=top', 'https://example.org/path/file?old=yes'), 'https://example.org/path/file?edition=top', 'query-only relative URL');
check(webUrl('mailto:news@example.org'), null, 'web URL scheme');
check(webUrl('https://user@example.org/private'), null, 'credential-bearing URL');
echo "Publisher preview fixtures passed.\n";

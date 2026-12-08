<?php
declare(strict_types=1);

use Broadsheet\{Edition, Http, Store};

if (!empty($_SERVER['PATH_INFO'])) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/edition.php';

header('X-Content-Type-Options: nosniff');

if (isset($_GET['image'])) {
    $id = $_GET['image'];
    if (!is_string($id) || !preg_match('/\A[a-f0-9]{64}\z/', $id)) {
        http_response_code(404);
        exit;
    }
    try {
        $image = (new Store())->image($id, true);
    } catch (Throwable $error) {
        error_log('Hacker News image: ' . $error->getMessage());
        http_response_code(503);
        exit;
    }
    if (empty($image['mime'])) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: ' . $image['mime']);
    header('Cache-Control: public, max-age=3600');
    echo $image['body'];
    exit;
}

$theme = match ($_GET['theme'] ?? '') {
    'popart-comic' => 'comic',
    'clouds' => 'clouds',
    default => 'newspaper',
};
$editionRequest = $theme === 'clouds' && ($_GET['format'] ?? '') === 'edition';
$feed = ($_GET['feed'] ?? '') === 'new' ? 'new' : 'top';
$qr = ($_GET['qr'] ?? '') === 'lead';
$large = ($_GET['type'] ?? '') === 'large';
$edition = null;

header('Content-Type: ' . ($editionRequest ? 'application/json' : 'text/html') . '; charset=utf-8');
header('Cache-Control: no-store');
try {
    $store = new Store();
    $edition = (new Edition($store, new Http()))->refresh($feed);
} catch (Throwable $error) {
    error_log('Hacker News edition: ' . $error->getMessage());
    try {
        $edition = isset($store) ? $store->edition($feed) : null;
    } catch (Throwable $cacheError) {
        error_log('Hacker News cache: ' . $cacheError->getMessage());
    }
}

$data = json_encode($edition, JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
if ($editionRequest) {
    echo $data;
    exit;
}
$title = match ($theme) {
    'comic' => 'Comic edition',
    'clouds' => 'Clouds',
    default => $feed === 'new' ? 'New stories' : 'Top stories',
};

function assetUrl(string $path): string
{
    // The page is refreshed every minute, but browsers and Cloudflare cache its assets.
    return $path . '?v=' . substr(hash_file('sha256', __DIR__ . '/' . $path), 0, 16);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
<?php if ($theme !== 'clouds'): ?>
  <meta http-equiv="refresh" content="60">
<?php endif; ?>
  <title>Hacker News · <?= $title ?></title>
  <link rel="stylesheet" href="<?= assetUrl('assets/css/styles-' . $theme . '.css') ?>">
<?php if ($qr || $theme === 'clouds'): ?>
  <script defer src="<?= assetUrl('assets/vendor/qrcode.min.js') ?>"></script>
<?php endif; ?>
  <script defer src="<?= assetUrl('assets/js/edition-view.js') ?>"></script>
  <script defer src="<?= assetUrl('assets/js/' . $theme . '.js') ?>"></script>
</head>
<body>
  <main id="dashboard" data-feed="<?= $feed ?>" data-qr="<?= (int) $qr ?>" data-large="<?= (int) $large ?>"></main>
  <script type="application/json" id="edition"><?= $data ?></script>
  <noscript>Enable JavaScript to display Hacker News stories.</noscript>
</body>
</html>

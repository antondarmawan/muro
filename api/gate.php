<?php
/* Penjaga aplikasi: muro.html, app.js dan data/* hanya dikirim ke pengguna yang sudah login & bayar.
 * .htaccess mengarahkan permintaan file-file itu ke sini.
 */
declare(strict_types=1);
require __DIR__ . '/_lib.php';
require_once __DIR__ . '/_geo.php';

$f = is_string($_GET['f'] ?? null) ? $_GET['f'] : '';
if (!preg_match('#^(muro\.html|app\.js|data/[A-Za-z0-9_-]+\.(js|json))$#', $f)) { http_response_code(404); exit; }
$path = dirname(__DIR__) . '/' . $f;
if (!is_file($path)) { http_response_code(404); exit; }

if (!session_user()) {
    header('Cache-Control: no-store');
    if ($f === 'muro.html') redirect('/?next=/muro.html#masuk');
    http_response_code(401);
    exit;
}

$isHtml = str_ends_with($f, '.html');

// Anti-salin: app.js & data/* hanya boleh dimuat oleh muro.html di situs ini.
//  - dibuka langsung di tab browser (mis. ketik usemuro.my.id/app.js) → kembali ke aplikasi
//  - dimuat dari situs lain (hotlink / situs tiruan) → ditolak
if (!$isHtml) {
    $dest = strtolower((string)($_SERVER['HTTP_SEC_FETCH_DEST'] ?? ''));
    $site = strtolower((string)($_SERVER['HTTP_SEC_FETCH_SITE'] ?? ''));
    if ($dest === 'document' || $dest === 'iframe') { header('Cache-Control: no-store'); redirect('/muro.html'); }
    if ($site === 'cross-site' || $site === 'same-site') { header('Cache-Control: no-store'); http_response_code(403); exit; }
}
$type = $isHtml ? 'text/html; charset=utf-8' : (str_ends_with($f, '.json') ? 'application/json' : 'text/javascript; charset=utf-8');
$mtime = filemtime($path);
$country = $isHtml ? visitor_country() : '';
if ($isHtml) {   // HTML dianggap berubah bila salah satu file yang dimuatnya berubah
    foreach (['app.js', 'styles.css', 'data/quran.js'] as $dep) if (is_file(dirname(__DIR__) . '/' . $dep)) $mtime = max($mtime, filemtime(dirname(__DIR__) . '/' . $dep));
}
$etag = '"' . dechex($mtime) . '-' . dechex(filesize($path)) . ($isHtml ? '-' . ($country ?: 'na') . '-' . price($country) : '') . '"';

header('Content-Type: ' . $type);
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, ' . ($isHtml ? 'no-cache' : 'max-age=3600'));
header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
header('ETag: ' . $etag);
header('Vary: Cookie' . ($isHtml ? '' : ', Sec-Fetch-Dest, Sec-Fetch-Site'));
if (trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) { http_response_code(304); exit; }

if (!ini_get('zlib.output_compression') && str_contains((string)($_SERVER['HTTP_ACCEPT_ENCODING'] ?? ''), 'gzip')) ob_start('ob_gzhandler');
if ($isHtml) echo asset_versions(inject_price(inject_country((string)file_get_contents($path), $country), $country));
else readfile($path);

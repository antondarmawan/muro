<?php
/* Halaman publik (landing, versi gratis, legal) dikirim lewat sini supaya
 * negara pengunjung bisa disisipkan → bahasa awal ID untuk Indonesia, EN untuk luar negeri.
 * .htaccess mengarahkan permintaan halaman-halaman itu ke sini.
 */
declare(strict_types=1);
require_once __DIR__ . '/_geo.php';
require __DIR__ . '/_lib.php';
header_remove('X-Robots-Tag');   // _lib.php menandai /api noindex; halaman publik ini tetap boleh diindeks

$f = is_string($_GET['f'] ?? null) && $_GET['f'] !== '' ? $_GET['f'] : 'index.html';
if (!in_array($f, ['index.html', 'muro-free.html', 'privasi.html', 'syarat.html'], true)) { http_response_code(404); exit; }
$path = dirname(__DIR__) . '/' . $f;
if (!is_file($path)) { http_response_code(404); exit; }

// Kembali dari halaman bayar Midtrans (?bayar=<order_id>, atau ?order_id=… dari Redirect URL di dashboard):
// cek status langsung ke Midtrans (tidak menunggu notifikasi), lalu tampilkan hasilnya di landing page
// (?bayar_status=paid|pending|failed, dibaca login.js).
$ORDER_RE = '/^MURO-[0-9]{12}-[0-9a-f]{6}$/';
$back = is_string($_GET['bayar'] ?? null) ? $_GET['bayar']
    : (is_string($_GET['order_id'] ?? null) && preg_match($ORDER_RE, $_GET['order_id']) ? $_GET['order_id'] : null);
if ($f === 'index.html' && $back !== null) {
    $res = 'pending';
    if (preg_match($ORDER_RE, $back)) {
        try {
            $o = order_get($back);
            if ($o) $res = match (pay_sync($o)) { 'paid' => 'paid', 'pending' => 'pending', default => 'failed' };
        } catch (Throwable $e) {
            mlog('MURO kembali dari Midtrans: ' . $e->getMessage());   // notifikasi tetap akan memproses
        }
    }
    redirect('/?bayar_status=' . $res);
}

// Member yang masih login (sesi < 10 hari) & membuka landing page → langsung ke aplikasi.
// Kecuali landing dibuka untuk keperluan lain: kembali dari Midtrans, link reset/login dari email,
// login Google gagal, atau ?next=… (diarahkan oleh aplikasi). ?lang=… ikut dibawa.
if ($f === 'index.html' && isset($_COOKIE[SESSION_COOKIE])) {
    $extra = array_diff(array_keys($_GET), ['f', 'lang']);
    if (!$extra && session_user()) {
        header('Cache-Control: no-store');
        $lang = $_GET['lang'] ?? '';
        redirect('/muro.html' . (in_array($lang, ['id', 'en'], true) ? '?lang=' . $lang : ''));
    }
}

$country = visitor_country();
$mtime = filemtime($path);
$etag = '"' . dechex($mtime) . '-' . dechex(filesize($path)) . '-' . ($country ?: 'na') . '-' . price($country) . '"';

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: private, no-cache');
header('Vary: Cookie');
header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
header('ETag: ' . $etag);
if (trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) { http_response_code(304); exit; }

if (!ini_get('zlib.output_compression') && str_contains((string)($_SERVER['HTTP_ACCEPT_ENCODING'] ?? ''), 'gzip')) ob_start('ob_gzhandler');
$html = asset_versions(inject_price(inject_country((string)file_get_contents($path), $country), $country));
// Versi Inggris (?lang=en) adalah alamat tersendiri: canonical & og:url menunjuk ke dirinya sendiri.
if (($_GET['lang'] ?? '') === 'en') {
    $html = (string)preg_replace('#(<link rel="canonical" href="|<meta property="og:url" content=")(https://[^"?]+)"#', '$1$2?lang=en"', $html);
}
echo $html;

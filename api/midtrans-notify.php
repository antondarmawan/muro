<?php
/* POST /api/midtrans/notify — dipanggil server Midtrans setiap status pembayaran berubah.
 * Isi di Dashboard Midtrans → Settings → Payment → Notification URL:
 *   https://domainanda.com/api/midtrans/notify
 *
 * 1) Tanda tangan notifikasi diperiksa: sha512(order_id + status_code + gross_amount + Signature Secret Key); bila tidak cocok, dicatat.
 *    Sejak 28 Okt 2026 Midtrans memakai "Signature Secret Key" (Settings → Access Keys), BUKAN server key.
 *    midtrans_signature_key_old (opsional) dipakai sementara setelah key di-Regenerate.
 * 2) Status lunas SELALU ditanyakan langsung ke API Midtrans (pay_sync di _lib.php), bukan dari isi notifikasi,
 *    jadi notifikasi palsu paling jauh hanya memicu pengecekan status pesanan yang memang ada.
 * Jawaban selain 2xx membuat Midtrans mengirim ulang notifikasi.
 */
declare(strict_types=1);
require __DIR__ . '/_lib.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') json_out(405);
rate_limit('notify', 120, 600);
$body = (string)file_get_contents('php://input', false, null, 0, 100000);
$n = json_decode($body, true);
if (!is_array($n) || !is_string($n['order_id'] ?? null)) {
    mlog('MURO notify: isi notifikasi tidak terbaca (bukan JSON / tanpa order_id): ' . substr($body, 0, 200));
    json_out(200, ['ignored' => 'bad_body']);
}
$isOrder = (bool)preg_match('/^MURO-[0-9]{12}-[0-9a-f]{6}$/', $n['order_id']);

// Tanda tangan dihitung dari teks asli di body (json_decode bisa mengubah angka "49999.00" menjadi 49999).
$raw = function (string $k) use ($body, $n): string {
    return preg_match('/"' . $k . '"\s*:\s*"?([^",}\s]*)"?/', $body, $m) ? $m[1] : (string)($n[$k] ?? '');
};
// Signature Secret Key (baru & lama); bila belum diisi, server key (akun lama: nilainya sama)
$keys = array_values(array_filter(array_unique(array_map(fn($k) => trim((string)cfg($k)),
    ['midtrans_signature_key', 'midtrans_signature_key_old']))));
if (!$keys) $keys = [trim((string)cfg('midtrans_server_key'))];
$got = strtolower((string)($n['signature_key'] ?? ''));
$sigOk = false;
foreach ($keys as $key) {
    foreach ([[$raw('status_code'), $raw('gross_amount')], [(string)($n['status_code'] ?? ''), (string)($n['gross_amount'] ?? '')]] as [$sc, $ga]) {
        $sigOk = $sigOk || hash_equals(hash('sha512', $n['order_id'] . $sc . $ga . $key), $got);
    }
}
if (!$sigOk) {
    // Detail untuk mencari penyebab (tanpa server key)
    mlog('MURO notify: signature tidak cocok untuk ' . substr($n['order_id'], 0, 64)
        . (cfg('midtrans_signature_key') ? '' : ' | midtrans_signature_key BELUM DIISI di config.php')
        . ' | status_code=' . var_export($n['status_code'] ?? null, true) . ' raw=' . $raw('status_code')
        . ' | gross_amount=' . var_export($n['gross_amount'] ?? null, true) . ' raw=' . $raw('gross_amount')
        . ' | sig=' . substr($got, 0, 12) . '… (' . strlen($got) . ' char) | merchant=' . substr((string)($n['merchant_id'] ?? '-'), 0, 20)
        . ($isOrder ? ' → tetap dicek langsung ke API Midtrans' : ' → diabaikan'));
    // Pesanan MURO yang ada tetap dicek ke API Midtrans (status resmi; isi notifikasi tidak dipercaya).
    // Selain itu (mis. tes dashboard) cukup dijawab 200 supaya Midtrans tidak menganggap gagal.
    if (!$isOrder) json_out(200, ['ignored' => 'signature']);
}

try {
    $order = $isOrder ? order_get($n['order_id']) : null;
    if (!$order) {
        mlog('MURO notify: pesanan ' . substr($n['order_id'], 0, 64) . ' tidak ditemukan (diabaikan)');
        json_out(200, ['ignored' => true]); // mis. tes notifikasi dari dashboard
    }
    $st = pay_sync($order, true);
    json_out(200, ['ok' => true, 'status' => $st]);
} catch (Throwable $e) {
    mlog('MURO notify: ' . $e->getMessage());
    json_out(500, ['error' => 'server']); // Midtrans akan mengirim ulang
}

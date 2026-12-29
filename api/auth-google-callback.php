<?php
/* GET /api/auth/google/callback?code=…  (Google atau Supabase mengarahkan ke sini setelah login)
 *   Sudah bayar  → pasang sesi, buka aplikasi
 *   Belum bayar  → buat pesanan, buka halaman bayar Midtrans
 */
declare(strict_types=1);
require __DIR__ . '/_lib.php';

$st = unpack_signed('oauth', $_COOKIE['muro_oauth'] ?? null);
set_cookie('muro_oauth', '', time() - 3600, '/api/');
$fail = '/?google=gagal' . (($st['l'] ?? 'id') === 'en' ? '&lang=en' : '') . '#masuk';
$code = $_GET['code'] ?? '';
if (!$st) {
    mlog('MURO google: cookie muro_oauth hilang/kedaluwarsa (mulai lagi dari tombol Google, jangan dari tab lama)');
    redirect($fail);
}
if (!is_string($code) || $code === '') {
    // Google/Supabase mengirim ?error=… jika login dibatalkan atau gagal
    $err = substr(trim((string)($_GET['error'] ?? '') . ' ' . (string)($_GET['error_code'] ?? '') . ' ' . (string)($_GET['error_description'] ?? '')), 0, 300);
    mlog('MURO google: tidak ada ?code. ' . ($err !== '' ? "Pesan: $err" : 'Query: ' . substr((string)($_SERVER['QUERY_STRING'] ?? ''), 0, 200)));
    redirect($fail);
}

try {
    $uid = null;
    $sub = '';
    if (($st['m'] ?? 's') === 'g') {
        // ---- Langsung ke Google ----
        if (!hash_equals((string)($st['s'] ?? ''), (string)($_GET['state'] ?? ''))) {
            mlog('MURO google: state tidak cocok (link login lama atau dari tab lain)');
            redirect($fail);
        }
        $t = http('POST', 'https://oauth2.googleapis.com/token', [
            'Content-Type: application/x-www-form-urlencoded', 'Accept: application/json',
        ], http_build_query([
            'code' => $code,
            'client_id' => cfg('google_client_id'),
            'client_secret' => cfg('google_client_secret'),
            'redirect_uri' => site_url('/api/auth/google/callback'),
            'grant_type' => 'authorization_code',
            'code_verifier' => $st['v'],
        ]));
        $at = $t['data']['access_token'] ?? null;
        if ($t['status'] !== 200 || !is_string($at)) {
            $e = $t['data']['error'] ?? '';
            mlog('MURO google: tukar kode ke Google gagal HTTP ' . $t['status'] . ' ' . (is_string($e) ? $e : '') . ' ' . substr((string)($t['data']['error_description'] ?? ''), 0, 200));
            redirect($fail);
        }
        $u = http('GET', 'https://openidconnect.googleapis.com/v1/userinfo', ['Authorization: Bearer ' . $at, 'Accept: application/json']);
        $gi = $u['data'];
        if ($u['status'] !== 200 || !is_array($gi) || !is_string($gi['email'] ?? null) || ($gi['email_verified'] ?? false) !== true) {
            mlog('MURO google: data akun Google tidak lengkap / email belum terverifikasi (HTTP ' . $u['status'] . ')');
            redirect($fail);
        }
        $email = strtolower($gi['email']);
        $name = mb_substr(trim((string)($gi['name'] ?? '')), 0, 80);
        $sub = (string)($gi['sub'] ?? '');
    } else {
        // ---- Lewat Supabase ----
        $r = sb('POST', '/auth/v1/token?grant_type=pkce', ['auth_code' => $code, 'code_verifier' => $st['v']], [], false);
        $user = $r['data']['user'] ?? null;
        if ($r['status'] !== 200 || !is_array($user) || !is_string($user['email'] ?? null)) {
            mlog('MURO google: tukar kode gagal HTTP ' . $r['status'] . ' ' . substr((string)$r['raw'], 0, 300));
            redirect($fail);
        }
        $email = strtolower($user['email']);
        $uid = (string)$user['id'];
        $meta = is_array($user['user_metadata'] ?? null) ? $user['user_metadata'] : [];
        $name = mb_substr(trim((string)($meta['full_name'] ?? $meta['name'] ?? '')), 0, 80);
    }

    $m = member_get($email);
    $uid = $uid ?: ($m['user_id'] ?? null);
    $row = ['email' => $email];
    if ($uid) $row['user_id'] = $uid;
    if (!$m) $row['lang'] = $st['l'];
    if ($name !== '' && empty($m['name'])) $row['name'] = $name;
    member_upsert($row);

    if ($m && $m['paid']) {
        session_begin($uid ?: 'google:' . $sub, $email);
        redirect($st['n']);
    }
    redirect(create_payment($email, $name !== '' ? $name : (string)($m['name'] ?? '')));
} catch (Throwable $e) {
    mlog('MURO google: ' . $e->getMessage());
    redirect($fail);
}

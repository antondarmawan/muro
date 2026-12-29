<?php
/* MURO — fungsi bersama untuk semua endpoint /api (PHP 8.1+).
 * File ini tidak bisa dibuka langsung dari browser (diblokir oleh .htaccess).
 */
declare(strict_types=1);

// Respons /api (dan aplikasi berbayar lewat gate.php) tidak untuk dimasukkan ke mesin pencari
if (!headers_sent()) header('X-Robots-Tag: noindex, nofollow');

/* ---------- Konfigurasi ---------- */

function config_path(): string {
    static $path = null;
    if ($path !== null) return $path;
    // 1) Di luar public_html (paling aman):  /home/<user>/muro-private/config.php
    // 2) Di dalam folder app:                 app/private/config.php  (diblokir .htaccess)
    $candidates = [
        dirname(rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/')) . '/muro-private/config.php',
        __DIR__ . '/../private/config.php',
    ];
    foreach ($candidates as $p) {
        if ($p !== '/muro-private/config.php' && is_file($p)) return $path = $p;
    }
    error_log('MURO: config.php tidak ditemukan');
    http_response_code(500);
    exit;
}

function cfg(string $key): mixed {
    static $c = null;
    if ($c === null) {
        $c = require config_path();
        if (!is_array($c)) { http_response_code(500); exit; }
    }
    return $c[$key] ?? null;
}

function private_dir(): string { return dirname(config_path()); }

/** Catat error ke log PHP dan ke private/muro-error.log (bisa dibuka lewat File Manager). */
function mlog(string $msg): void {
    error_log($msg);
    @file_put_contents(private_dir() . '/muro-error.log', gmdate('Y-m-d H:i:s') . " UTC  $msg\n", FILE_APPEND | LOCK_EX);
}
require_once __DIR__ . '/_geo.php';

/* ---------- Harga (berbeda untuk Indonesia & luar negeri) ----------
 * Indonesia (atau negara tidak diketahui): 'price' Rupiah.
 * Luar negeri: tampil 'price_intl_usd' dolar AS, tetapi ditagih dalam Rupiah karena Midtrans hanya
 * menagih Rupiah (bank pembeli yang mengonversi ke mata uangnya). Nominal Rupiahnya:
 *   otomatis = price_intl_usd × kurs USD→IDR hari ini × (1 + fx_margin), dibulatkan ke atas ke Rp 500;
 *   cadangan = price_intl_idr, dipakai bila kurs belum pernah berhasil diambil atau fx_auto = false.
 * Negara dicek dari IP pengunjung (visitor_country di _geo.php), juga saat checkout.
 */
function price_info(?string $country = null): array {
    $country ??= visitor_country();
    $usd = round((float)(cfg('price_intl_usd') ?: 0), 2);
    if ($country === 'ZZ' && $usd > 0) {
        $rate = cfg('fx_auto') === false ? null : fx_usd_idr();
        $idr = $rate !== null
            ? (int)(ceil($usd * $rate * (1 + (float)(cfg('fx_margin') ?? 0.01)) / 500) * 500)
            : (int)(cfg('price_intl_idr') ?: 0);
        if ($idr > 0) return ['idr' => $idr, 'usd' => $usd];
    }
    return ['idr' => (int)(cfg('price') ?: 49999), 'usd' => null];
}

/** Kurs USD→IDR. Diambil paling sering 2× sehari dan disimpan di private/fx-usd-idr.json (bisa dilihat
 *  lewat File Manager). Hanya meminta kurs; tidak ada data pengunjung yang dikirim. */
function fx_usd_idr(): ?float {
    static $rate = false;
    if ($rate !== false) return $rate;
    $file = private_dir() . '/fx-usd-idr.json';
    $c = is_file($file) ? json_decode((string)@file_get_contents($file), true) : null;
    $c = is_array($c) ? $c : [];
    $saved = fx_ok($c['rate'] ?? null) ? (float)$c['rate'] : null;
    if ($saved !== null && time() - (int)($c['at'] ?? 0) < 12 * 3600) return $rate = $saved;   // masih segar
    if (time() - (int)($c['tried'] ?? 0) < 3600) return $rate = $saved;   // baru gagal: coba lagi sejam kemudian
    $new = fx_fetch();
    $c = $new !== null ? ['rate' => $new, 'at' => time(), 'tried' => time(), 'date' => gmdate('Y-m-d H:i') . ' UTC']
                       : ['tried' => time()] + $c;
    @file_put_contents($file, json_encode($c), LOCK_EX);
    if ($new === null) mlog('MURO kurs: gagal mengambil kurs USD→IDR, memakai ' . ($saved !== null ? "kurs tersimpan $saved" : 'price_intl_idr'));
    return $rate = $new ?? $saved;
}
function fx_fetch(): ?float {
    // Dua sumber gratis tanpa API key: Frankfurter (kurs Bank Sentral Eropa), lalu ExchangeRate-API.
    foreach (['https://api.frankfurter.app/latest?from=USD&to=IDR', 'https://open.er-api.com/v6/latest/USD'] as $url) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3,
            CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 5, CURLOPT_USERAGENT => 'MURO']);
        $raw = curl_exec($ch);
        $ok = $raw !== false && (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE) === 200;
        curl_close($ch);
        $r = $ok ? (json_decode((string)$raw, true)['rates']['IDR'] ?? null) : null;
        if (fx_ok($r)) return round((float)$r, 2);
    }
    return null;
}
/** Kurs dianggap wajar hanya di antara fx_min–fx_max, supaya angka aneh dari sumber yang error tidak dipakai. */
function fx_ok(mixed $r): bool {
    return is_numeric($r) && (float)$r >= (float)(cfg('fx_min') ?: 12000) && (float)$r <= (float)(cfg('fx_max') ?: 30000);
}
function price(?string $country = null): int { return price_info($country)['idr']; }

/** Sisipkan <meta name="muro-price"> setelah <head>: dibaca i18n.js & app.js untuk menampilkan harga. */
function inject_price(string $html, string $country): string {
    $p = price_info($country);
    $tag = '<meta name="muro-price" content="' . $p['idr'] . '"' . ($p['usd'] ? ' data-usd="' . number_format($p['usd'], 2, '.', '') . '"' : '') . ' />';
    $pos = stripos($html, '<head>');
    return $pos === false ? $html : substr($html, 0, $pos + 6) . "\n  " . $tag . substr($html, $pos + 6);
}
function now_iso(): string { return gmdate('Y-m-d\TH:i:s\Z'); }

function site_url(string $path = ''): string { return rtrim((string)cfg('site_url'), '/') . $path; }
function site_origin(): string {
    $u = parse_url((string)cfg('site_url'));
    return ($u['scheme'] ?? 'https') . '://' . ($u['host'] ?? '') . (isset($u['port']) ? ':' . $u['port'] : '');
}

/* ---------- Request & response ---------- */

function json_out(int $status, array $data = []): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data ?: new stdClass(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function redirect(string $url): never {
    header('Cache-Control: no-store');
    header('Location: ' . $url, true, 302);
    exit;
}

/** Body JSON dari form di landing page. Menolak request dari situs lain. */
function read_json_post(): array {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') json_out(405, ['error' => 'method']);
    if (stripos((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') !== 0) json_out(415, ['error' => 'content_type']);
    $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($origin !== '' && rtrim($origin, '/') !== site_origin()) json_out(403, ['error' => 'origin']);
    $raw = file_get_contents('php://input', false, null, 0, 20000);
    $d = json_decode($raw ?: '', true);
    return is_array($d) ? $d : [];
}

function str_in(array $d, string $k, int $max = 200): string {
    $v = $d[$k] ?? '';
    return is_string($v) ? mb_substr(trim($v), 0, $max) : '';
}
function valid_email(string $e): bool {
    return strlen($e) <= 254 && filter_var($e, FILTER_VALIDATE_EMAIL) !== false;
}
function clean_lang(mixed $l): string { return $l === 'en' ? 'en' : 'id'; }
/** Hanya path di situs ini (mencegah redirect ke situs lain). */
function safe_next(mixed $n): string {
    $n = is_string($n) ? $n : '';
    return (str_starts_with($n, '/') && !str_starts_with($n, '//') && !str_contains($n, '\\')) ? $n : '/muro.html';
}

/* ---------- Pembatas percobaan (per IP) ---------- */

/** true jika batas sudah terlewati. */
function rate_hit(string $key, int $max, int $window): bool {
    $dir = private_dir() . '/ratelimit';
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    $fh = @fopen($dir . '/' . hash('sha256', $key) . '.json', 'c+');
    if (!$fh) return false;
    flock($fh, LOCK_EX);
    $now = time();
    $hits = json_decode(stream_get_contents($fh) ?: '[]', true);
    $hits = array_values(array_filter(is_array($hits) ? $hits : [], fn($t) => is_int($t) && $t > $now - $window));
    $over = count($hits) >= $max;
    if (!$over) $hits[] = $now;
    ftruncate($fh, 0); rewind($fh); fwrite($fh, json_encode($hits));
    flock($fh, LOCK_UN); fclose($fh);
    return $over;
}
function rate_limit(string $bucket, int $max, int $window): void {
    if (rate_hit($bucket . '|' . ($_SERVER['REMOTE_ADDR'] ?? '?'), $max, $window)) json_out(429, ['error' => 'rate']);
}

/* ---------- HTTP ---------- */

function http(string $method, string $url, array $headers = [], mixed $body = null): array {
    $ch = curl_init($url);
    if ($body !== null && !is_string($body)) {
        $body = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $headers[] = 'Content-Type: application/json';
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 25,
    ]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    $raw = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($raw === false) {
        mlog("MURO http $method " . strtok($url, '?') . " gagal: $err");
        return ['status' => 0, 'data' => null, 'raw' => ''];
    }
    return ['status' => $status, 'data' => json_decode($raw, true), 'raw' => $raw];
}

/* ---------- Supabase ---------- */

/** $secret = true memakai secret key (akses penuh, hanya di server). */
function sb(string $method, string $path, mixed $body = null, array $extra = [], bool $secret = true): array {
    $key = (string)cfg($secret ? 'supabase_secret_key' : 'supabase_publishable_key');
    $h = ['apikey: ' . $key, 'Accept: application/json'];
    if (str_starts_with($key, 'eyJ')) $h[] = 'Authorization: Bearer ' . $key; // key format lama (JWT)
    return http($method, rtrim((string)cfg('supabase_url'), '/') . $path, array_merge($h, $extra), $body);
}

function db_fail(string $what, array $r): never {
    throw new RuntimeException("Supabase $what: HTTP {$r['status']} " . substr((string)$r['raw'], 0, 300));
}

function member_get(string $email): ?array {
    $r = sb('GET', '/rest/v1/members?select=*&email=eq.' . rawurlencode($email));
    if ($r['status'] !== 200 || !is_array($r['data'])) db_fail('member_get', $r);
    return $r['data'][0] ?? null;
}
/** Tambah anggota baru atau perbarui kolom yang dikirim saja. */
function member_upsert(array $row): void {
    $r = sb('POST', '/rest/v1/members?on_conflict=email', [$row], ['Prefer: resolution=merge-duplicates,return=minimal']);
    if ($r['status'] >= 300 || $r['status'] === 0) db_fail('member_upsert', $r);
}
/** Ubah baris yang cocok; mengembalikan baris yang berubah (kosong = tidak ada yang cocok). */
function db_patch(string $table, string $filter, array $patch): array {
    $r = sb('PATCH', "/rest/v1/$table?$filter", $patch, ['Prefer: return=representation']);
    if ($r['status'] !== 200 || !is_array($r['data'])) db_fail("patch $table", $r);
    return $r['data'];
}
function order_insert(array $row): void {
    $r = sb('POST', '/rest/v1/orders', $row, ['Prefer: return=minimal']);
    if ($r['status'] >= 300 || $r['status'] === 0) db_fail('order_insert', $r);
}
function order_get(string $id): ?array {
    $r = sb('GET', '/rest/v1/orders?select=*&order_id=eq.' . rawurlencode($id));
    if ($r['status'] !== 200 || !is_array($r['data'])) db_fail('order_get', $r);
    return $r['data'][0] ?? null;
}

/** ID akun Supabase Auth untuk email ini (lewat fungsi muro_user_id di database). */
function auth_user_id(string $email): ?string {
    $r = sb('POST', '/rest/v1/rpc/muro_user_id', ['p_email' => $email]);
    if ($r['status'] !== 200) db_fail('muro_user_id', $r);
    return is_string($r['data']) && $r['data'] !== '' ? $r['data'] : null;
}

/** Buat akun (atau ganti password akun yang sudah ada). Mengembalikan user id. */
function auth_set_password(string $email, string $name, string $password, ?string $uid): string {
    $uid = $uid ?: auth_user_id($email);
    if ($uid) {
        $r = sb('PUT', '/auth/v1/admin/users/' . rawurlencode($uid), ['password' => $password, 'email_confirm' => true]);
        if ($r['status'] !== 200) db_fail('auth update', $r);
        return $uid;
    }
    $r = sb('POST', '/auth/v1/admin/users', [
        'email' => $email, 'password' => $password, 'email_confirm' => true,
        'user_metadata' => ['full_name' => $name],
    ]);
    $id = $r['data']['id'] ?? ($r['data']['user']['id'] ?? null);
    if (!in_array($r['status'], [200, 201], true) || !is_string($id)) db_fail('auth create', $r);
    return $id;
}

function gen_password(int $len = 10): string {
    $abc = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // tanpa huruf yang mirip (l, 1, O, 0)
    $p = '';
    for ($i = 0; $i < $len; $i++) $p .= $abc[random_int(0, strlen($abc) - 1)];
    return $p;
}

/* ---------- Midtrans (Snap, mode redirect) ----------
 * Dokumentasi: https://docs.midtrans.com/reference/backend-integration
 * Sandbox: app/api.sandbox.midtrans.com · Production: app/api.midtrans.com
 * Server key: Dashboard Midtrans → Settings → Access Keys (Sandbox diawali "SB-Mid-server-").
 */

function mt_url(string $kind): string {
    $prod = (bool)cfg('midtrans_production');
    return $kind === 'snap'
        ? ($prod ? 'https://app.midtrans.com' : 'https://app.sandbox.midtrans.com')
        : ($prod ? 'https://api.midtrans.com' : 'https://api.sandbox.midtrans.com');
}
function mt_headers(): array {
    return ['Accept: application/json', 'Authorization: Basic ' . base64_encode(trim((string)cfg('midtrans_server_key')) . ':')];
}

/** Buat pesanan baru dan kembalikan alamat halaman bayar Midtrans (Snap redirect_url). */
function create_payment(string $email, string $name): string {
    $orderId = 'MURO-' . gmdate('ymdHis') . '-' . bin2hex(random_bytes(3));
    $p = price_info();   // harga sesuai negara pembeli (dicek ulang di server, bukan dari browser)
    $intl = $p['usd'] !== null;
    order_insert(['order_id' => $orderId, 'email' => $email, 'amount' => $p['idr'], 'status' => 'pending']);
    $body = [
        'transaction_details' => ['order_id' => $orderId, 'gross_amount' => $p['idr']],
        'item_details' => [[
            'id' => 'muro-akses', 'price' => $p['idr'], 'quantity' => 1,
            'name' => $intl ? 'MURO - Full Access (US$' . number_format($p['usd'], 2) . ')' : 'MURO - Akses Penuh',
        ]],
        'customer_details' => ['first_name' => mb_substr($name ?: 'Pengguna MURO', 0, 50), 'email' => $email],
        'credit_card' => ['secure' => true],
        // Midtrans menambahkan &order_id=…&transaction_status=… ke alamat ini
        'callbacks' => ['finish' => site_url('/?bayar=' . rawurlencode($orderId))],
        'expiry' => ['unit' => 'hours', 'duration' => 24],
    ];
    $only = cfg('midtrans_enabled_payments');
    if (is_array($only) && $only) $body['enabled_payments'] = array_values(array_map('strval', $only));
    $r = http('POST', mt_url('snap') . '/snap/v1/transactions', mt_headers(), $body);
    $url = $r['data']['redirect_url'] ?? null;
    if (!in_array($r['status'], [200, 201], true) || !is_string($url) || !str_starts_with($url, 'https://')) {
        throw new RuntimeException('Midtrans Snap: HTTP ' . $r['status'] . ' ' . substr((string)$r['raw'], 0, 300));
    }
    return $url;
}

/** Status resmi transaksi langsung dari API Midtrans. null = belum ada transaksi (pembeli belum memilih metode bayar). */
function midtrans_status(string $orderId): ?array {
    $r = http('GET', mt_url('api') . '/v2/' . rawurlencode($orderId) . '/status', mt_headers());
    $code = is_array($r['data']) ? (string)($r['data']['status_code'] ?? '') : '';
    if ($r['status'] === 404 || $code === '404') return null;
    if ($r['status'] !== 200 || !is_array($r['data']) || !isset($r['data']['transaction_status'])) {
        throw new RuntimeException('Midtrans cek status gagal HTTP ' . $r['status'] . '/' . $code . ' ' . substr((string)$r['raw'], 0, 200));
    }
    return $r['data'];
}

/** Cocokkan status pesanan dengan status resmi di Midtrans (bukan dari isi notifikasi/URL).
 *  Mengembalikan 'paid' | 'pending' | status lain. Melempar error bila Midtrans tidak bisa dihubungi.
 *  $force = true: pesanan yang sudah lunas tetap dicek (untuk mencatat refund/chargeback dari notifikasi). */
function pay_sync(array $order, bool $force = false): string {
    $cur = (string)($order['status'] ?? '');
    if ($cur === 'paid' && !$force) return 'paid';
    if (!in_array($cur, ['pending', 'paid'], true)) return $cur;   // expire/cancel/refund/… sudah final
    $st = midtrans_status($order['order_id']);
    if ($st === null) return $cur;
    $ts = strtolower((string)($st['transaction_status'] ?? ''));
    $fraud = strtolower((string)($st['fraud_status'] ?? 'accept'));
    $amountOk = (int)round((float)($st['gross_amount'] ?? 0)) === (int)$order['amount'];
    $id = 'order_id=eq.' . rawurlencode($order['order_id']);

    if ($ts === 'settlement' || ($ts === 'capture' && $fraud === 'accept')) {
        if (!$amountOk) {
            mlog("MURO Midtrans: nominal {$order['order_id']} tidak sama dengan harga (" . ($st['gross_amount'] ?? '?') . ')');
            return 'pending';
        }
        db_patch('orders', $id . '&status=neq.paid', ['status' => 'paid', 'paid_at' => now_iso(),
            'payment_type' => is_string($st['payment_type'] ?? null) ? $st['payment_type'] : null]);
        activate_member($order['email']);
        return 'paid';
    }
    if (in_array($ts, ['deny', 'cancel', 'expire', 'failure'], true)) {
        db_patch('orders', $id . '&status=eq.pending', ['status' => $ts]);
        return $ts;
    }
    if (in_array($ts, ['refund', 'partial_refund', 'chargeback', 'partial_chargeback'], true)) {
        db_patch('orders', $id, ['status' => $ts]);
        mlog("MURO: order {$order['order_id']} ({$order['email']}) berstatus $ts. Akses TIDAK dicabut otomatis, cek manual di Supabase");
        return $ts;
    }
    return $cur;   // pending / authorize / capture+challenge
}


/* ---------- Tanda tangan & sesi login ---------- */

function b64u(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function b64u_dec(string $s): string|false {
    $s = strtr($s, '-_', '+/');
    return base64_decode($s . str_repeat('=', (4 - strlen($s) % 4) % 4), true);
}
function sign(string $data): string { return b64u(hash_hmac('sha256', $data, (string)cfg('app_secret'), true)); }

function set_cookie(string $name, string $value, int $expires, string $path = '/'): void {
    setcookie($name, $value, ['expires' => $expires, 'path' => $path, 'secure' => true, 'httponly' => true, 'samesite' => 'Lax']);
}

/** Paket data bertanda tangan: "data.tanda-tangan". */
function pack_signed(string $purpose, array $data): string {
    $p = b64u(json_encode($data, JSON_UNESCAPED_SLASHES));
    return $p . '.' . sign($purpose . '|' . $p);
}
function unpack_signed(string $purpose, mixed $token): ?array {
    if (!is_string($token) || substr_count($token, '.') !== 1) return null;
    [$p, $s] = explode('.', $token);
    if (!hash_equals(sign($purpose . '|' . $p), $s)) return null;
    $d = json_decode((string)b64u_dec($p), true);
    if (!is_array($d) || ($d['x'] ?? 0) < time()) return null;
    return $d;
}

/** Tambahkan ?v=<waktu ubah file> ke setiap CSS/JS lokal di HTML, supaya browser langsung
 *  mengambil versi baru setelah file diunggah ulang (tidak tertahan cache 1 jam / 1 hari). */
function asset_versions(string $html): string {
    $root = dirname(__DIR__);
    return (string)preg_replace_callback('#\b(src|href)="(/?[A-Za-z0-9_\-/]+\.(?:js|css))"#', function (array $m) use ($root): string {
        $file = $root . '/' . ltrim($m[2], '/');
        return is_file($file) ? $m[1] . '="' . $m[2] . '?v=' . filemtime($file) . '"' : $m[0];
    }, $html);
}

const SESSION_COOKIE = 'muro_sess';
const SESSION_DAYS = 10;   // otomatis keluar 10 hari setelah masuk (tidak diperpanjang saat dipakai)

function session_begin(string $uid, string $email): void {
    $now = time();
    $exp = $now + SESSION_DAYS * 86400;
    set_cookie(SESSION_COOKIE, pack_signed('sess', ['u' => $uid, 'e' => $email, 'i' => $now, 'x' => $exp]), $exp);
}
function session_user(): ?array {
    $s = unpack_signed('sess', $_COOKIE[SESSION_COOKIE] ?? null);
    if (!$s) return null;
    // Sesi lama (sebelum aturan 10 hari) berlaku 30 hari dan belum punya 'i': waktu masuknya = x − 30 hari
    $issued = (int)($s['i'] ?? ((int)$s['x'] - 30 * 86400));
    if ($issued + SESSION_DAYS * 86400 < time()) return null;
    return $s;
}
function session_end(): void { set_cookie(SESSION_COOKIE, '', time() - 3600); }

/* ---------- Aktivasi setelah bayar ---------- */

/** Tandai anggota sudah bayar, buat password, kirim email. Aman dipanggil dua kali. */
function activate_member(string $email): void {
    // Klaim atomik: hanya satu proses yang mengubah paid=false → true
    $rows = db_patch('members', 'email=eq.' . rawurlencode($email) . '&paid=is.false', ['paid' => true, 'paid_at' => now_iso()]);
    if (!$rows) return; // sudah aktif sebelumnya
    $m = $rows[0];
    $password = gen_password();
    try {
        $uid = auth_set_password($email, (string)($m['name'] ?? ''), $password, $m['user_id'] ?? null);
        db_patch('members', 'email=eq.' . rawurlencode($email), ['user_id' => $uid, 'pw_changed_at' => now_iso()]);
    } catch (Throwable $e) {
        // Batalkan klaim supaya notifikasi / cek status Midtrans berikutnya mencoba lagi
        db_patch('members', 'email=eq.' . rawurlencode($email), ['paid' => false, 'paid_at' => null]);
        throw $e;
    }
    if (!send_mail($email, ...mail_password(clean_lang($m['lang'] ?? 'id'), (string)($m['name'] ?? ''), $email, $password, false))) {
        mlog("MURO: email password gagal dikirim ke anggota yang baru membayar (order sudah lunas)");
    }
}

/* ---------- Email ---------- */

/** Kirim email. Urutan: Resend (jika ada API key) → SMTP email hosting (jika ada smtp_pass) → mail().
 *  Tidak pernah melempar error: gagal = false + catatan di log. */
function send_mail(string $to, string $subject, string $html, string $text): bool {
    try {
        $from = (string)cfg('mail_from');
        $fromName = (string)(cfg('mail_from_name') ?: 'MURO');
        $key = (string)cfg('resend_api_key');
        if ($key !== '') {
            $r = http('POST', 'https://api.resend.com/emails', ['Authorization: Bearer ' . $key], [
                'from' => "$fromName <$from>", 'to' => [$to], 'subject' => $subject, 'html' => $html, 'text' => $text,
            ]);
            if ($r['status'] !== 200) mlog('MURO Resend: HTTP ' . $r['status'] . ' ' . substr((string)$r['raw'], 0, 300));
            return $r['status'] === 200;
        }

        $boundary = 'muro_' . bin2hex(random_bytes(8));
        $subj = '=?UTF-8?B?' . base64_encode($subject) . '?=';
        $headers = [
            'MIME-Version: 1.0',
            'From: =?UTF-8?B?' . base64_encode($fromName) . "?= <$from>",
            'Reply-To: ' . $from,
            "Content-Type: multipart/alternative; boundary=\"$boundary\"",
        ];
        $body = "--$boundary\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($text))
            . "--$boundary\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($html)) . "--$boundary--\r\n";

        if ((string)cfg('smtp_pass') !== '') {
            $host = parse_url(site_url(), PHP_URL_HOST) ?: 'localhost';
            $msg = implode("\r\n", array_merge([
                'Date: ' . date('r'),
                'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . $host . '>',
                "To: <$to>",
                "Subject: $subj",
            ], $headers)) . "\r\n\r\n" . $body;
            return smtp_send($from, $to, $msg);
        }
        if (function_exists('mail')) {
            return mail($to, $subj, $body, implode("\r\n", $headers), '-f' . $from);
        }
        mlog('MURO email: fungsi mail() dimatikan hosting. Isi smtp_pass di config.php (password akun email ' . $from . ')');
        return false;
    } catch (Throwable $e) {
        mlog('MURO email: ' . $e->getMessage());
        return false;
    }
}

/** Kirim lewat SMTP akun email cPanel (mis. noreply@domain). Port 465 = SSL, 587 = STARTTLS. */
function smtp_send(string $from, string $to, string $msg): bool {
    $siteHost = (string)(parse_url(site_url(), PHP_URL_HOST) ?: 'localhost');
    $host = (string)(cfg('smtp_host') ?: 'mail.' . $siteHost);
    $port = (int)(cfg('smtp_port') ?: 465);
    $user = (string)(cfg('smtp_user') ?: $from);
    $verify = cfg('smtp_verify') !== false;
    $ctx = stream_context_create(['ssl' => [
        'verify_peer' => $verify, 'verify_peer_name' => $verify, 'allow_self_signed' => !$verify, 'peer_name' => $host,
    ]]);
    $fp = @stream_socket_client(($port === 465 ? 'ssl://' : 'tcp://') . "$host:$port", $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) {
        mlog("MURO smtp: tidak bisa terhubung ke $host:$port ($errstr). Coba smtp_verify => false, atau smtp_host => 'localhost'");
        return false;
    }
    stream_set_timeout($fp, 20);
    $read = function () use ($fp): string {
        $out = '';
        while (($line = fgets($fp, 2048)) !== false) {
            $out .= $line;
            if (strlen($line) < 4 || $line[3] === ' ') break;
        }
        return $out;
    };
    // $label dipakai di pesan error supaya password tidak pernah masuk log
    $cmd = function (?string $line, array $ok, string $label) use ($fp, $read): string {
        if ($line !== null) fwrite($fp, $line . "\r\n");
        $r = $read();
        if (!in_array((int)substr($r, 0, 3), $ok, true)) throw new RuntimeException("SMTP $label ditolak: " . trim(substr($r, 0, 200)));
        return $r;
    };
    try {
        $cmd(null, [220], 'sambungan');
        $ehlo = $cmd('EHLO ' . $siteHost, [250], 'EHLO');
        if ($port !== 465 && str_contains($ehlo, 'STARTTLS')) {
            $cmd('STARTTLS', [220], 'STARTTLS');
            if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) throw new RuntimeException('SMTP STARTTLS gagal');
            $cmd('EHLO ' . $siteHost, [250], 'EHLO');
        }
        $cmd('AUTH LOGIN', [334], 'AUTH');
        $cmd(base64_encode($user), [334], 'username');
        $cmd(base64_encode((string)cfg('smtp_pass')), [235], 'login (cek smtp_user / smtp_pass)');
        $cmd("MAIL FROM:<$from>", [250], 'MAIL FROM');
        $cmd("RCPT TO:<$to>", [250, 251], 'RCPT TO');
        $cmd('DATA', [354], 'DATA');
        $cmd(preg_replace('/^\./m', '..', $msg) . "\r\n.", [250], 'kirim pesan');
        @fwrite($fp, "QUIT\r\n");
        fclose($fp);
        return true;
    } catch (Throwable $e) {
        mlog('MURO ' . $e->getMessage());
        @fclose($fp);
        return false;
    }
}

function mail_layout(string $lang, string $inner): string {
    return '<!DOCTYPE html><html lang="' . $lang . '"><body style="margin:0;background:#FBF4EA;font-family:Arial,Helvetica,sans-serif;color:#2B2140">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" style="padding:28px 14px">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:480px;background:#ffffff;border-radius:22px;overflow:hidden">'
        . '<tr><td style="background:linear-gradient(135deg,#FF6FA8,#8B5CF6);background-color:#B866D6;padding:22px 26px;color:#fff;font-size:22px;font-weight:bold;letter-spacing:1px">🚀 MURO</td></tr>'
        . '<tr><td style="padding:26px;font-size:15px;line-height:1.6">' . $inner . '</td></tr>'
        . '</table></td></tr></table></body></html>';
}
function mail_button(string $url, string $label): string {
    return '<p style="margin:22px 0"><a href="' . htmlspecialchars($url) . '" style="background:#F4C247;color:#2B2140;text-decoration:none;font-weight:bold;padding:13px 22px;border-radius:999px;display:inline-block">'
        . htmlspecialchars($label) . '</a></p>';
}

/** Email berisi password. Mengembalikan [subject, html, text]. */
function mail_password(string $lang, string $name, string $email, string $password, bool $isReset): array {
    $login = site_url('/?email=' . rawurlencode($email) . ($lang === 'en' ? '&lang=en' : '') . '#masuk');
    $n = htmlspecialchars($name !== '' ? $name : ($lang === 'en' ? 'there' : 'Ayah/Bunda'));
    $pw = '<p style="font-size:13px;color:#7A6F8C;margin:16px 0 4px">Email</p><p style="margin:0;font-weight:bold">' . htmlspecialchars($email) . '</p>'
        . '<p style="font-size:13px;color:#7A6F8C;margin:14px 0 4px">Password</p>'
        . '<p style="margin:0;font-family:Consolas,Menlo,monospace;font-size:22px;font-weight:bold;letter-spacing:2px;background:#FBF4EA;padding:10px 14px;border-radius:12px;display:inline-block">' . htmlspecialchars($password) . '</p>';
    if ($lang === 'en') {
        $subject = $isReset ? 'Your new MURO password' : 'Welcome to MURO! Here is your password';
        $intro = $isReset ? 'Here is your new password for MURO.' : 'Thank you for your payment! Your MURO access is now active. Use the details below to log in.';
        $html = mail_layout('en', "<p>Hi $n,</p><p>$intro</p>$pw" . mail_button($login, 'Log in to MURO')
            . '<p style="font-size:13px;color:#7A6F8C">Keep this password safe. Forgot it later? Use "Forgot password" on the login page.</p>');
        $text = "Hi " . ($name ?: 'there') . ",\n\n$intro\n\nEmail: $email\nPassword: $password\n\nLog in: $login\n";
    } else {
        $subject = $isReset ? 'Password baru MURO kamu' : 'Selamat datang di MURO! Ini password kamu';
        $intro = $isReset ? 'Ini password baru untuk masuk ke MURO.' : 'Terima kasih, pembayaranmu sudah kami terima dan akses MURO sudah aktif. Gunakan data di bawah ini untuk masuk.';
        $html = mail_layout('id', "<p>Halo $n,</p><p>$intro</p>$pw" . mail_button($login, 'Masuk ke MURO')
            . '<p style="font-size:13px;color:#7A6F8C">Simpan password ini baik-baik. Kalau lupa, pakai "Lupa password" di halaman masuk.</p>');
        $text = "Halo " . ($name ?: 'Ayah/Bunda') . ",\n\n$intro\n\nEmail: $email\nPassword: $password\n\nMasuk: $login\n";
    }
    return [$subject, $html, $text];
}

/** Email berisi link untuk membuat password baru. */
function mail_reset_link(string $lang, string $name, string $link): array {
    if ($lang === 'en') {
        $subject = 'Create a new MURO password';
        $html = mail_layout('en', '<p>Hi ' . htmlspecialchars($name ?: 'there') . ',</p><p>Someone (hopefully you) asked for a new MURO password. Click the button below and we will email you a new one. The link is valid for 1 hour.</p>'
            . mail_button($link, 'Send me a new password') . '<p style="font-size:13px;color:#7A6F8C">Didn\'t ask for this? Just ignore this email. Your password stays the same.</p>');
        $text = "Someone asked for a new MURO password. Open this link (valid for 1 hour) to get one:\n$link\n\nDidn't ask? Ignore this email.";
    } else {
        $subject = 'Buat password baru MURO';
        $html = mail_layout('id', '<p>Halo ' . htmlspecialchars($name ?: 'Ayah/Bunda') . ',</p><p>Ada permintaan password baru untuk akun MURO kamu. Klik tombol di bawah, lalu kami kirim password baru ke email ini. Link berlaku 1 jam.</p>'
            . mail_button($link, 'Kirim password baru') . '<p style="font-size:13px;color:#7A6F8C">Tidak merasa meminta? Abaikan saja email ini. Password kamu tidak berubah.</p>');
        $text = "Ada permintaan password baru untuk akun MURO kamu. Buka link ini (berlaku 1 jam):\n$link\n\nTidak merasa meminta? Abaikan email ini.";
    }
    return [$subject, $html, $text];
}

/** Token reset: email + kedaluwarsa, ditandatangani bersama waktu ganti password terakhir (jadi hanya bisa dipakai sekali). */
function reset_token(string $email, ?string $pwChangedAt): string {
    $exp = time() + 3600;
    $p = b64u(json_encode(['e' => $email, 'x' => $exp]));
    return $p . '.' . sign('reset|' . $p . '|' . ($pwChangedAt ?? ''));
}
/** Mengembalikan [email, member] jika token sah, atau null. */
function reset_check(mixed $token): ?array {
    if (!is_string($token) || substr_count($token, '.') !== 1) return null;
    [$p, $s] = explode('.', $token);
    $d = json_decode((string)b64u_dec($p), true);
    if (!is_array($d) || !is_string($d['e'] ?? null) || ($d['x'] ?? 0) < time()) return null;
    $m = member_get($d['e']);
    if (!$m || !$m['paid']) return null;
    if (!hash_equals(sign('reset|' . $p . '|' . ($m['pw_changed_at'] ?? '')), $s)) return null;
    return [$d['e'], $m];
}

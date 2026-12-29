<?php
/* POST /api/lupa-password  { email, lang }
 * Selalu 200 (supaya orang tidak bisa menebak email mana yang terdaftar).
 * Jika email sudah bayar: kirim link (berlaku 1 jam) untuk membuat password baru.
 */
declare(strict_types=1);
require __DIR__ . '/_lib.php';

$d = read_json_post();
rate_limit('lupa', 5, 900);

$email = strtolower(str_in($d, 'email', 254));
$lang = clean_lang($d['lang'] ?? 'id');
if (!valid_email($email)) json_out(200, ['ok' => true]);

try {
    // Maksimal 3 email reset per jam untuk satu alamat email
    if (!rate_hit('lupa-email|' . $email, 3, 3600)) {
        $m = member_get($email);
        if ($m && $m['paid']) {
            $link = site_url('/api/reset?t=' . rawurlencode(reset_token($email, $m['pw_changed_at'] ?? null)));
            send_mail($email, ...mail_reset_link($lang, (string)($m['name'] ?? ''), $link));
        }
    }
    json_out(200, ['ok' => true]);
} catch (Throwable $e) {
    mlog('MURO lupa-password: ' . $e->getMessage());
    json_out(500, ['error' => 'server']);
}

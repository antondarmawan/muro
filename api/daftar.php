<?php
/* POST /api/daftar  { name, email, lang }
 *   200 { payment_url }  → frontend membuka halaman bayar Midtrans
 *   409                  → email ini sudah bayar (arahkan ke Masuk)
 *   400 / 429 / 500
 */
declare(strict_types=1);
require __DIR__ . '/_lib.php';

$d = read_json_post();
rate_limit('daftar', 10, 3600);

$name = str_in($d, 'name', 80);
$email = strtolower(str_in($d, 'email', 254));
$lang = clean_lang($d['lang'] ?? 'id');
if ($name === '' || !valid_email($email)) json_out(400, ['error' => 'bad_input']);

try {
    $m = member_get($email);
    if ($m && $m['paid']) json_out(409, ['error' => 'already']);
    member_upsert(['email' => $email, 'name' => $name, 'lang' => $lang]);
    json_out(200, ['payment_url' => create_payment($email, $name)]);
} catch (Throwable $e) {
    mlog('MURO daftar: ' . $e->getMessage());
    json_out(500, ['error' => 'server']);
}

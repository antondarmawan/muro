<?php
/* POST /api/login  { email, password }
 *   200 → memasang cookie sesi (30 hari)
 *   401 email/password salah · 402 belum bayar · 429 · 500
 */
declare(strict_types=1);
require __DIR__ . '/_lib.php';

$d = read_json_post();
rate_limit('login', 10, 600);

$email = strtolower(str_in($d, 'email', 254));
$password = is_string($d['password'] ?? null) ? substr($d['password'], 0, 200) : '';
if (!valid_email($email) || $password === '') json_out(401, ['error' => 'wrong']);

try {
    // Supabase Auth yang memeriksa password
    $r = sb('POST', '/auth/v1/token?grant_type=password', ['email' => $email, 'password' => $password], [], false);
    if ($r['status'] === 429) json_out(429, ['error' => 'rate']);
    if (in_array($r['status'], [400, 401, 422], true)) json_out(401, ['error' => 'wrong']);
    $uid = $r['data']['user']['id'] ?? null;
    if ($r['status'] !== 200 || !is_string($uid)) db_fail('login', $r);

    $m = member_get($email);
    if (!$m || !$m['paid']) json_out(402, ['error' => 'unpaid']);
    if (($m['user_id'] ?? null) !== $uid) db_patch('members', 'email=eq.' . rawurlencode($email), ['user_id' => $uid]);

    session_begin($uid, $email);
    json_out(200, ['ok' => true]);
} catch (Throwable $e) {
    mlog('MURO login: ' . $e->getMessage());
    json_out(500, ['error' => 'server']);
}

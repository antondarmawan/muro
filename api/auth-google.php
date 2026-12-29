<?php
/* GET /api/auth/google?intent=signup|login&lang=id|en[&next=/…]
 * Mengarahkan ke login Google.
 *   - Jika google_client_id & google_client_secret diisi di config.php: langsung ke Google
 *     (layar Google menampilkan "usemuro.my.id" / nama aplikasi, bukan alamat Supabase).
 *   - Jika kosong: lewat Supabase seperti sebelumnya.
 * Keduanya memakai PKCE; kode ditukar di server.
 */
declare(strict_types=1);
require __DIR__ . '/_lib.php';

$direct = (string)cfg('google_client_id') !== '' && (string)cfg('google_client_secret') !== '';
$verifier = b64u(random_bytes(48));
$challenge = b64u(hash('sha256', $verifier, true));
$state = b64u(random_bytes(18));
$exp = time() + 600;
set_cookie('muro_oauth', pack_signed('oauth', [
    'm' => $direct ? 'g' : 's',
    'v' => $verifier,
    's' => $state,
    'i' => ($_GET['intent'] ?? '') === 'login' ? 'login' : 'signup',
    'l' => clean_lang($_GET['lang'] ?? 'id'),
    'n' => safe_next($_GET['next'] ?? '/muro.html'),
    'x' => $exp,
]), $exp, '/api/');

if ($direct) {
    redirect('https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
        'client_id' => cfg('google_client_id'),
        'redirect_uri' => site_url('/api/auth/google/callback'),
        'response_type' => 'code',
        'scope' => 'openid email profile',
        'state' => $state,
        'code_challenge' => $challenge,
        'code_challenge_method' => 'S256',
        'prompt' => 'select_account',
    ]));
}

redirect(rtrim((string)cfg('supabase_url'), '/') . '/auth/v1/authorize?' . http_build_query([
    'provider' => 'google',
    'redirect_to' => site_url('/api/auth/google/callback'),
    'code_challenge' => $challenge,
    'code_challenge_method' => 's256',
]));

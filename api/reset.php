<?php
/* GET  /api/reset?t=…  → halaman konfirmasi (supaya pemindai link di email tidak langsung memakai link)
 * POST /api/reset      → buat password baru, kirim ke email, kembali ke halaman Masuk
 */
declare(strict_types=1);
require __DIR__ . '/_lib.php';

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
$token = $_SERVER['REQUEST_METHOD'] === 'POST' ? ($_POST['t'] ?? '') : ($_GET['t'] ?? '');

try {
    $ok = reset_check($token);
} catch (Throwable $e) {
    mlog('MURO reset: ' . $e->getMessage());
    http_response_code(500);
    exit('Server error');
}
if (!$ok) redirect('/?reset=invalid#masuk');
[$email, $m] = $ok;
$lang = clean_lang($m['lang'] ?? 'id');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $password = gen_password();
        $uid = auth_set_password($email, (string)($m['name'] ?? ''), $password, $m['user_id'] ?? null);
        db_patch('members', 'email=eq.' . rawurlencode($email), ['user_id' => $uid, 'pw_changed_at' => now_iso()]);
        send_mail($email, ...mail_password($lang, (string)($m['name'] ?? ''), $email, $password, true));
    } catch (Throwable $e) {
        mlog('MURO reset: ' . $e->getMessage());
        http_response_code(500);
        exit('Server error');
    }
    redirect('/?reset=ok&email=' . rawurlencode($email) . ($lang === 'en' ? '&lang=en' : '') . '#masuk');
}

$tx = $lang === 'en'
    ? ['Create a new password', 'We will email a new MURO password to', 'Send new password']
    : ['Buat password baru', 'Kami akan mengirim password baru MURO ke', 'Kirim password baru'];
?><!DOCTYPE html>
<html lang="<?= $lang ?>">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">
<title>MURO — <?= htmlspecialchars($tx[0]) ?></title>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@500;700;800&display=swap">
<style>
  body{margin:0;min-height:100dvh;display:grid;place-items:center;padding:20px;font-family:'Plus Jakarta Sans',system-ui,sans-serif;color:#2B2140;
       background:radial-gradient(120% 90% at 20% 10%,#FF6FA8 0%,#8B5CF6 55%,#3B2A7A 100%)}
  .card{background:#fff;border-radius:28px;padding:30px 26px;max-width:400px;width:100%;text-align:center;box-shadow:0 20px 60px #0004}
  .logo{font-weight:800;font-size:22px;letter-spacing:1px;margin-bottom:14px}
  h1{font-size:22px;margin:0 0 8px} p{color:#6B6280;margin:0 0 22px;line-height:1.55;word-break:break-word}
  button{width:100%;border:0;border-radius:999px;padding:15px;font:800 16px 'Plus Jakarta Sans',sans-serif;background:#F4C247;color:#2B2140;cursor:pointer}
  button:disabled{opacity:.6}
</style>
</head>
<body>
  <form class="card" method="post" action="/api/reset" onsubmit="this.querySelector('button').disabled=true">
    <div class="logo">🚀 MURO</div>
    <h1><?= htmlspecialchars($tx[0]) ?></h1>
    <p><?= htmlspecialchars($tx[1]) ?> <b><?= htmlspecialchars($email) ?></b>.</p>
    <input type="hidden" name="t" value="<?= htmlspecialchars((string)$token) ?>">
    <button type="submit"><?= htmlspecialchars($tx[2]) ?></button>
  </form>
</body>
</html>

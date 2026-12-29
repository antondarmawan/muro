<?php
/* GET /api/logout → hapus sesi, kembali ke landing page */
declare(strict_types=1);
require __DIR__ . '/_lib.php';

session_end();
// Kembali ke landing page, tab Masuk terbuka. Bahasa terakhir ikut dibawa.
redirect(($_GET['lang'] ?? '') === 'en' ? '/?lang=en#masuk' : '/#masuk');

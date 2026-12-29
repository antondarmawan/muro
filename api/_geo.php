<?php
/* MURO — tebak negara pengunjung untuk memilih bahasa awal (ID / EN).
 * Tidak memanggil layanan luar: IP dicocokkan dengan daftar blok IP Indonesia
 * di _geo-id.php (dibuat oleh deploy/build-geo-id.js dari data APNIC).
 * File ini tidak bisa dibuka langsung dari browser (diblokir oleh .htaccess).
 */
declare(strict_types=1);

/** 'ID' = Indonesia, 'ZZ' = luar Indonesia, '' = tidak diketahui (browser yang menebak sendiri). */
function visitor_country(): string {
    // Mesin pencari & pratinjau tautan: selalu versi Indonesia (bahasa utama situs).
    // Versi Inggris punya alamat sendiri (?lang=en) yang ditandai hreflang, jadi tetap terindeks.
    $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
    if ($ua !== '' && preg_match('/bot\b|bot\/|crawler|spider|slurp|facebookexternalhit|whatsapp|telegram|lighthouse/i', $ua)) return 'ID';
    // Jika suatu saat situs di belakang Cloudflare/Vercel/mod_geoip, pakai info negaranya.
    foreach (['HTTP_CF_IPCOUNTRY', 'HTTP_X_VERCEL_IP_COUNTRY', 'GEOIP_COUNTRY_CODE'] as $h) {
        $c = strtoupper(trim((string)($_SERVER[$h] ?? '')));
        if (preg_match('/^[A-Z]{2}$/', $c) && $c !== 'XX' && $c !== 'T1') return $c === 'ID' ? 'ID' : 'ZZ';
    }
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return '';
    return ip_in_indonesia($ip) ? 'ID' : 'ZZ';
}

function ip_in_indonesia(string $ip): bool {
    $bin = @inet_pton($ip);
    if ($bin === false) return false;
    // IPv4 yang dibungkus IPv6 (::ffff:1.2.3.4)
    if (strlen($bin) === 16 && substr($bin, 0, 12) === "\0\0\0\0\0\0\0\0\0\0\xff\xff") $bin = substr($bin, 12);
    static $db = null;
    if ($db === null) {
        $file = __DIR__ . '/_geo-id.php';
        $db = is_file($file) ? require $file : ['v4' => '', 'v6' => ''];
    }
    $is4 = strlen($bin) === 4;
    $hay = $is4 ? $db['v4'] : $db['v6'];
    $w = $is4 ? 8 : 32;               // lebar satu alamat (hex)
    $rec = $w * 2;                     // satu blok = awal + akhir
    $key = bin2hex($bin);
    $lo = 0;
    $hi = intdiv(strlen($hay), $rec) - 1;
    while ($lo <= $hi) {               // cari biner; hex lebar tetap bisa dibandingkan sebagai teks
        $mid = ($lo + $hi) >> 1;
        $start = substr($hay, $mid * $rec, $w);
        if (strcmp($key, $start) < 0) { $hi = $mid - 1; continue; }
        if (strcmp($key, substr($hay, $mid * $rec + $w, $w)) <= 0) return true;
        $lo = $mid + 1;
    }
    return false;
}

/** Sisipkan <meta name="muro-country"> tepat setelah <head>, dibaca oleh i18n.js / legal.js / app.js. */
function inject_country(string $html, string $country): string {
    if ($country === '') return $html;
    $pos = stripos($html, '<head>');
    if ($pos === false) return $html;
    $pos += 6;
    return substr($html, 0, $pos) . "\n  <meta name=\"muro-country\" content=\"{$country}\" />" . substr($html, $pos);
}

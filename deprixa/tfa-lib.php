<?php
// Verifikasi dua langkah (2FA) dengan kode 6 digit dari aplikasi authenticator
// (Google Authenticator, Microsoft Authenticator, dll). Standar TOTP: kode berganti tiap 30 detik.
// scope 'admin' = akun manager_admin (uname = username), scope 'cust' = akun portal (uname = id customer_users).

if (!defined('TFA_ISSUER')) { define('TFA_ISSUER', 'ALI Cargo'); }

function tfa_ensure_table() {
    global $dbConn;
    static $done = false;
    if ($done) { return; }
    $done = true;
    $sqlite = $dbConn->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    $idcol = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'INT AUTO_INCREMENT PRIMARY KEY';
    $dbConn->exec("CREATE TABLE IF NOT EXISTS tfa_secrets (
        id $idcol, scope VARCHAR(10) NOT NULL, uname VARCHAR(190) NOT NULL, secret VARCHAR(64) NOT NULL,
        last_step INT NOT NULL DEFAULT 0, recovery TEXT, created_at VARCHAR(19) NOT NULL)");
    try { $dbConn->exec("CREATE UNIQUE INDEX idx_tfa_user ON tfa_secrets (scope, uname)"); } catch (Exception $e) { /* sudah ada */ }
}

function tfa_b32_encode($bin) {
    $a = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'; $bits = ''; $out = '';
    foreach (str_split($bin) as $c) { $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT); }
    foreach (str_split($bits, 5) as $chunk) { $out .= $a[bindec(str_pad($chunk, 5, '0'))]; }
    return $out;
}
function tfa_b32_decode($s) {
    $a = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'; $bits = ''; $out = '';
    $s = strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $s));
    foreach (str_split($s) as $c) { $bits .= str_pad(decbin(strpos($a, $c)), 5, '0', STR_PAD_LEFT); }
    foreach (str_split($bits, 8) as $byte) { if (strlen($byte) === 8) { $out .= chr(bindec($byte)); } }
    return $out;
}
function tfa_new_secret() { return tfa_b32_encode(random_bytes(20)); }

function tfa_code($secret, $step) {
    $h = hash_hmac('sha1', pack('N*', 0) . pack('N*', $step), tfa_b32_decode($secret), true);
    $o = ord($h[19]) & 0xf;
    $n = ((ord($h[$o]) & 0x7f) << 24) | (ord($h[$o + 1]) << 16) | (ord($h[$o + 2]) << 8) | ord($h[$o + 3]);
    return str_pad((string)($n % 1000000), 6, '0', STR_PAD_LEFT);
}

// Cocokkan kode. Toleransi 1 langkah (±30 detik) untuk jam HP yang sedikit meleset.
// $lastStep mencegah kode yang sama dipakai dua kali. Mengembalikan langkah yang cocok, atau false.
function tfa_check($secret, $code, $lastStep = 0) {
    $code = preg_replace('/\D/', '', (string)$code);
    if (strlen($code) !== 6) { return false; }
    $now = (int)floor(time() / 30);
    for ($i = -1; $i <= 1; $i++) {
        $st = $now + $i;
        if ($st > $lastStep && hash_equals(tfa_code($secret, $st), $code)) { return $st; }
    }
    return false;
}

function tfa_get($scope, $uname) {
    tfa_ensure_table();
    return dbFetchAssoc(dbQuery("SELECT * FROM tfa_secrets WHERE scope = ? AND uname = ?", [$scope, (string)$uname]));
}
function tfa_delete($scope, $uname) {
    tfa_ensure_table();
    dbQuery("DELETE FROM tfa_secrets WHERE scope = ? AND uname = ?", [$scope, (string)$uname]);
}

// Kode cadangan: 8 kode sekali pakai untuk kalau HP hilang. Disimpan dalam bentuk hash.
function tfa_new_recovery() {
    $plain = [];
    for ($i = 0; $i < 8; $i++) { $h = strtoupper(bin2hex(random_bytes(4))); $plain[] = substr($h, 0, 4) . '-' . substr($h, 4, 4); }
    return $plain;
}
function tfa_hash_recovery($plain) { return json_encode(array_map(function ($c) { return hash('sha256', $c); }, $plain)); }

function tfa_save($scope, $uname, $secret, $step, $recoveryPlain) {
    tfa_delete($scope, $uname);
    dbQuery("INSERT INTO tfa_secrets (scope, uname, secret, last_step, recovery, created_at) VALUES (?, ?, ?, ?, ?, ?)",
        [$scope, (string)$uname, $secret, (int)$step, tfa_hash_recovery($recoveryPlain), date('Y-m-d H:i:s')]);
}
function tfa_set_recovery($scope, $uname, $recoveryPlain) {
    dbQuery("UPDATE tfa_secrets SET recovery = ? WHERE scope = ? AND uname = ?", [tfa_hash_recovery($recoveryPlain), $scope, (string)$uname]);
}
function tfa_recovery_left($row) { return count(json_decode((string)($row['recovery'] ?? '[]'), true) ?: []); }

// Coba kode authenticator, lalu kode cadangan. Mengembalikan 'totp', 'recovery', atau false.
function tfa_verify_row($row, $input) {
    $st = tfa_check($row['secret'], $input, (int)$row['last_step']);
    if ($st !== false) {
        dbQuery("UPDATE tfa_secrets SET last_step = ? WHERE id = ?", [$st, (int)$row['id']]);
        return 'totp';
    }
    $rc = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)$input));
    if (strlen($rc) === 8) {
        $rc = substr($rc, 0, 4) . '-' . substr($rc, 4, 4);
        $list = json_decode((string)$row['recovery'], true) ?: [];
        $h = hash('sha256', $rc);
        $i = array_search($h, $list, true);
        if ($i !== false) {
            array_splice($list, $i, 1);
            dbQuery("UPDATE tfa_secrets SET recovery = ? WHERE id = ?", [json_encode(array_values($list)), (int)$row['id']]);
            return 'recovery';
        }
    }
    return false;
}

function tfa_uri($secret, $account) {
    return 'otpauth://totp/' . rawurlencode(TFA_ISSUER . ':' . $account) . '?secret=' . $secret . '&issuer=' . rawurlencode(TFA_ISSUER) . '&digits=6&period=30';
}
function tfa_pretty($secret) { return trim(chunk_split($secret, 4, ' ')); }

// Kotak QR + kunci manual. $jsPath = alamat qrcode.js. Dipakai halaman admin dan portal.
function tfa_qr_block($secret, $account, $jsPath) {
    $uri = tfa_uri($secret, $account);
    $h = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
    return '<div class="tfa-qr" id="tfa-qr" data-uri="' . $h($uri) . '"></div>'
        . '<p style="font-size:13px;color:#5b6570;margin:8px 0 4px">Tidak bisa scan? Masukkan kunci ini secara manual di aplikasi (jenis: berbasis waktu):</p>'
        . '<div style="font-family:monospace;font-size:15px;background:#f2f4f7;border-radius:8px;padding:8px 10px;word-break:break-all">' . $h(tfa_pretty($secret)) . '</div>'
        . '<script src="' . $h($jsPath) . '"></script>'
        . '<script>(function(){var el=document.getElementById("tfa-qr");var q=qrcode(0,"M");q.addData(el.getAttribute("data-uri"));q.make();el.innerHTML=q.createSvgTag({cellSize:5,margin:2,scalable:true});})();</script>';
}

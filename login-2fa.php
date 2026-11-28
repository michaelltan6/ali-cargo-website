<?php
// Langkah kedua login admin: kode dari aplikasi authenticator, atau pemasangan 2FA untuk pertama kali.
if (session_status() === PHP_SESSION_NONE) { session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>!empty($_SERVER['HTTPS']),'httponly'=>true,'samesite'=>'Lax']); ini_set('session.use_strict_mode', '1'); session_start(); }
error_reporting(E_ERROR | E_PARSE);
ini_set('display_errors', 0);
require_once __DIR__ . '/deprixa/library.php';
header('X-Frame-Options: DENY');
header('Cache-Control: no-store');

function tf_back() { unset($_SESSION['tfa_pending'], $_SESSION['tfa_setup_secret']); header('Location: /login.php'); exit; }
function tf_e($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }

$p = $_SESSION['tfa_pending'] ?? null;
if (!is_array($p) || time() - (int)$p['t'] > 600) { tf_back(); }
$row = dbFetchAssoc(dbQuery("SELECT pwd FROM manager_admin WHERE name = ?", [$p['u']]));
if (!$row || !hash_equals(ali_pwd_fp($row['pwd']), (string)$p['fp'])) { tf_back(); }
if (empty($_SESSION['tf_csrf'])) { $_SESSION['tf_csrf'] = bin2hex(random_bytes(16)); }

$user = $p['u'];
$tf = tfa_get('admin', $user);
$key = 'tfa:' . $user;
$err = ''; $codes = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['tf_csrf'], (string)($_POST['csrf'] ?? ''))) { $err = 'Sesi kedaluwarsa. Muat ulang halaman.'; }
    elseif (($_POST['do'] ?? '') === 'cancel') { tf_back(); }
    elseif (ali_login_blocked($key)) { $err = 'Terlalu banyak kode salah. Coba lagi dalam 15 menit.'; }
    elseif ($tf) {
        $how = tfa_verify_row($tf, $_POST['code'] ?? '');
        if ($how) {
            ali_login_clear($key);
            ali_finish_admin_login($user, $p['fp']);
            if ($how === 'recovery') { $_SESSION['tfa_notice'] = 'Anda masuk memakai kode cadangan. Kalau HP hilang, minta owner mereset 2FA. Sisa kode cadangan: ' . tfa_recovery_left(tfa_get('admin', $user)) . '.'; }
            header('Location: ' . ($how === 'recovery' ? '/deprixa/keamanan-2fa.php' : '/deprixa/admin.php'));
            exit;
        }
        ali_login_fail($key);
        $err = 'Kode salah atau sudah kedaluwarsa.';
    } else {
        $sec = (string)($_SESSION['tfa_setup_secret'] ?? '');
        $st = $sec !== '' ? tfa_check($sec, $_POST['code'] ?? '') : false;
        if ($st !== false) {
            $codes = tfa_new_recovery();
            tfa_save('admin', $user, $sec, $st, $codes);
            ali_login_clear($key);
            ali_finish_admin_login($user, $p['fp']);
        } else {
            ali_login_fail($key);
            $err = 'Kode belum cocok. Pastikan jam di HP sudah otomatis, lalu masukkan kode yang sedang tampil.';
        }
    }
}
if (!$tf && !$codes && empty($_SESSION['tfa_setup_secret'])) { $_SESSION['tfa_setup_secret'] = tfa_new_secret(); }
$csrf = $_SESSION['tf_csrf'];
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Verifikasi dua langkah · ALI Cargo</title>
<link rel="icon" type="image/png" href="/logoAli.png">
<style>
body { margin:0; font-family:-apple-system,"Segoe UI",Roboto,Arial,sans-serif; background:#f4f6f8; color:#1f2933; display:flex; justify-content:center; padding:30px 16px; }
.box { background:#fff; border-radius:14px; padding:26px; max-width:440px; width:100%; box-shadow:0 4px 18px rgba(20,30,40,.08); }
.box img.logo { height:40px; }
h1 { font-size:21px; margin:14px 0 6px; }
p { line-height:1.5; }
.muted { color:#5b6570; font-size:14px; }
ol { padding-left:20px; line-height:1.6; font-size:14px; }
input.code { width:100%; box-sizing:border-box; font-size:24px; letter-spacing:6px; text-align:center; padding:12px; border:1px solid #d5dbe1; border-radius:10px; margin-top:6px; }
.btn { display:block; width:100%; border:0; background:#e11d27; color:#fff; font-weight:700; font-size:15px; padding:12px; border-radius:10px; cursor:pointer; margin-top:14px; text-align:center; text-decoration:none; }
.link { background:none; border:0; color:#c8151f; cursor:pointer; font-size:14px; padding:0; margin-top:14px; }
.err { background:#fde8e9; color:#a3121a; padding:10px 12px; border-radius:9px; font-size:14px; margin:12px 0; }
.tfa-qr { width:200px; margin:12px auto; }
.codes { display:grid; grid-template-columns:1fr 1fr; gap:8px; font-family:monospace; font-size:17px; background:#0f1720; color:#7ee787; padding:14px; border-radius:10px; margin:12px 0; text-align:center; }
.warn { background:#fff6dd; border:1px solid #f1d48a; border-radius:9px; padding:10px 12px; font-size:13px; }
</style>
</head>
<body>
<div class="box">
<img class="logo" src="/logoAli.png" alt="">
<?php if ($codes) { ?>
    <h1>2FA aktif</h1>
    <p class="muted">Simpan kode cadangan di bawah. Masing-masing bisa dipakai sekali untuk login kalau HP hilang atau aplikasinya terhapus.</p>
    <div class="codes"><?php foreach ($codes as $c) { echo '<span>' . tf_e($c) . '</span>'; } ?></div>
    <p class="warn"><b>Kode ini hanya tampil sekali.</b> Foto atau tulis, lalu simpan di tempat aman yang terpisah dari HP.</p>
    <a class="btn" href="/deprixa/admin.php">Saya sudah menyimpannya, lanjut</a>
<?php } elseif ($tf) { ?>
    <h1>Masukkan kode verifikasi</h1>
    <p class="muted">Buka aplikasi authenticator di HP, lalu masukkan 6 digit kode untuk <b>ALI Cargo (<?php echo tf_e($user); ?>)</b>.</p>
    <?php if ($err) { ?><div class="err"><?php echo tf_e($err); ?></div><?php } ?>
    <form method="post">
        <input type="hidden" name="csrf" value="<?php echo tf_e($csrf); ?>">
        <input class="code" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="9" placeholder="000000" required autofocus>
        <button class="btn" type="submit">Verifikasi</button>
    </form>
    <p class="muted" style="font-size:13px;margin-top:14px">HP hilang? Masukkan salah satu kode cadangan (format XXXX-XXXX) di kotak yang sama.</p>
    <form method="post"><input type="hidden" name="csrf" value="<?php echo tf_e($csrf); ?>"><button class="link" name="do" value="cancel">Batal, kembali ke login</button></form>
<?php } else { ?>
    <h1>Pasang verifikasi dua langkah</h1>
    <p class="muted">Mulai sekarang login admin butuh kode dari HP selain password. Cukup dipasang sekali.</p>
    <ol>
        <li>Install <b>Google Authenticator</b> atau <b>Microsoft Authenticator</b> di HP (gratis).</li>
        <li>Di aplikasi, pilih tambah akun lalu <b>scan QR</b> di bawah.</li>
        <li>Masukkan 6 digit kode yang muncul di aplikasi.</li>
    </ol>
    <?php echo tfa_qr_block($_SESSION['tfa_setup_secret'], $user, '/deprixa/assets/js/qrcode.js'); ?>
    <?php if ($err) { ?><div class="err"><?php echo tf_e($err); ?></div><?php } ?>
    <form method="post">
        <input type="hidden" name="csrf" value="<?php echo tf_e($csrf); ?>">
        <input class="code" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="7" placeholder="000000" required>
        <button class="btn" type="submit">Aktifkan dan masuk</button>
    </form>
    <form method="post"><input type="hidden" name="csrf" value="<?php echo tf_e($csrf); ?>"><button class="link" name="do" value="cancel">Batal, kembali ke login</button></form>
<?php } ?>
</div>
</body>
</html>

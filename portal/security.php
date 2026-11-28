<?php
require_once __DIR__ . '/../deprixa/portal-lib.php';
$u = pt_require();
$uid = (int)$u['id'];
$tf = tfa_get('cust', $uid);
$err = ''; $ok = isset($_GET['used']) ? 'Anda masuk memakai kode cadangan. Sisa kode cadangan: ' . ($tf ? tfa_recovery_left($tf) : 0) . '.' : ''; $codes = null;
$key = 'tfa-cust:' . $uid;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $do = (string)($_POST['do'] ?? '');
    if (!pt_csrf_ok()) { $err = 'Sesi kedaluwarsa. Muat ulang halaman.'; }
    elseif (ali_login_blocked($key)) { $err = 'Terlalu banyak percobaan. Coba lagi dalam 15 menit.'; }
    elseif ($do === 'enable' && !$tf) {
        $sec = (string)($_SESSION['pt_tfa_secret'] ?? '');
        $st = $sec !== '' ? tfa_check($sec, $_POST['code'] ?? '') : false;
        if ($st === false) { ali_login_fail($key); $err = 'Kode belum cocok. Pastikan jam di HP otomatis, lalu masukkan kode yang sedang tampil.'; }
        else { $codes = tfa_new_recovery(); tfa_save('cust', $uid, $sec, $st, $codes); unset($_SESSION['pt_tfa_secret']); $tf = tfa_get('cust', $uid); $ok = 'Verifikasi dua langkah aktif.'; }
    } elseif ($do === 'disable' && $tf) {
        if (!password_verify((string)($_POST['password'] ?? ''), $u['pwd'])) { ali_login_fail($key); $err = 'Password salah.'; }
        elseif (!tfa_verify_row($tf, $_POST['code'] ?? '')) { ali_login_fail($key); $err = 'Kode authenticator salah.'; }
        else { tfa_delete('cust', $uid); $tf = null; $ok = 'Verifikasi dua langkah dimatikan.'; }
    } elseif ($do === 'recovery' && $tf) {
        if (tfa_check($tf['secret'], $_POST['code'] ?? '', (int)$tf['last_step']) === false) { ali_login_fail($key); $err = 'Kode authenticator salah.'; }
        else { $codes = tfa_new_recovery(); tfa_set_recovery('cust', $uid, $codes); $tf = tfa_get('cust', $uid); $ok = 'Kode cadangan baru dibuat. Kode lama tidak berlaku lagi.'; }
    }
}
if (!$tf && empty($_SESSION['pt_tfa_secret'])) { $_SESSION['pt_tfa_secret'] = tfa_new_secret(); }
$csrf = pt_csrf();
pt_head('Keamanan akun', $u);
?>
<p class="pt-small"><a href="/portal/">&larr; Semua pengiriman</a></p>
<h1>Keamanan akun</h1>
<?php if ($err) { ?><div class="pt-alert err"><?php echo pt_e($err); ?></div><?php } ?>
<?php if ($ok) { ?><div class="pt-alert ok"><?php echo pt_e($ok); ?></div><?php } ?>

<section class="pt-card" style="max-width:560px">
    <h2>Verifikasi dua langkah (opsional)</h2>
    <?php if ($codes) { ?>
        <p>Simpan kode cadangan ini. Masing-masing bisa dipakai sekali untuk masuk kalau HP hilang.</p>
        <div class="pt-codes"><?php foreach ($codes as $c) { echo '<span>' . pt_e($c) . '</span>'; } ?></div>
        <p class="pt-small"><b>Hanya tampil sekali.</b> Simpan di tempat aman, terpisah dari HP.</p>
    <?php } elseif ($tf) { ?>
        <p><span class="pt-pill ok">Aktif</span> Saat login, Anda diminta kode dari aplikasi authenticator. Sisa kode cadangan: <b><?php echo tfa_recovery_left($tf); ?></b>.</p>
        <form method="post" class="pt-inline">
            <input type="hidden" name="csrf" value="<?php echo pt_e($csrf); ?>"><input type="hidden" name="do" value="recovery">
            <input type="text" name="code" class="pt-code sm" inputmode="numeric" maxlength="7" placeholder="kode 6 digit" required>
            <button class="pt-btn gray" type="submit">Buat kode cadangan baru</button>
        </form>
        <details style="margin-top:16px"><summary class="pt-small">Matikan verifikasi dua langkah</summary>
            <form method="post" class="pt-inline" style="margin-top:10px">
                <input type="hidden" name="csrf" value="<?php echo pt_e($csrf); ?>"><input type="hidden" name="do" value="disable">
                <input type="password" name="password" placeholder="password" autocomplete="current-password" required>
                <input type="text" name="code" class="pt-code sm" inputmode="numeric" maxlength="9" placeholder="kode" required>
                <button class="pt-btn gray" type="submit">Matikan</button>
            </form></details>
    <?php } else { ?>
        <p>Tambahkan lapisan pengaman: selain password, login juga butuh kode 6 digit dari HP Anda.</p>
        <ol class="pt-small" style="line-height:1.7">
            <li>Install <b>Google Authenticator</b> atau <b>Microsoft Authenticator</b> di HP.</li>
            <li>Tambah akun, lalu scan QR di bawah.</li>
            <li>Masukkan 6 digit kode yang muncul.</li>
        </ol>
        <?php echo tfa_qr_block($_SESSION['pt_tfa_secret'], $u['username'], '/deprixa/assets/js/qrcode.js'); ?>
        <form method="post" class="pt-inline" style="margin-top:12px">
            <input type="hidden" name="csrf" value="<?php echo pt_e($csrf); ?>"><input type="hidden" name="do" value="enable">
            <input type="text" name="code" class="pt-code sm" inputmode="numeric" maxlength="7" placeholder="000000" required>
            <button class="pt-btn" type="submit">Aktifkan</button>
        </form>
    <?php } ?>
</section>
<?php pt_foot(); ?>

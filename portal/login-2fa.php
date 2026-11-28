<?php
require_once __DIR__ . '/../deprixa/portal-lib.php';
pt_ensure_table();
$p = $_SESSION['pt_pending'] ?? null;
$back = function () { unset($_SESSION['pt_pending']); header('Location: /portal/login.php'); exit; };
if (!is_array($p) || time() - (int)$p['t'] > 600) { $back(); }
$r = dbFetchAssoc(dbQuery("SELECT * FROM customer_users WHERE id = ? AND active = 1", [(int)$p['id']]));
if (!$r || !hash_equals(ali_pwd_fp($r['pwd']), (string)$p['fp'])) { $back(); }
$tf = tfa_get('cust', $r['id']);
if (!$tf) { pt_finish_login($r); header('Location: /portal/'); exit; }

$err = '';
$key = 'tfa-cust:' . $r['id'];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!pt_csrf_ok()) { $err = 'Sesi kedaluwarsa. Muat ulang halaman.'; }
    elseif (($_POST['do'] ?? '') === 'cancel') { $back(); }
    elseif (ali_login_blocked($key)) { $err = 'Terlalu banyak kode salah. Coba lagi dalam 15 menit.'; }
    elseif ($how = tfa_verify_row($tf, $_POST['code'] ?? '')) {
        ali_login_clear($key);
        pt_finish_login($r);
        header('Location: ' . ((int)$r['must_change'] === 1 ? '/portal/password.php' : ($how === 'recovery' ? '/portal/security.php?used=1' : '/portal/')));
        exit;
    } else { ali_login_fail($key); $err = 'Kode salah atau sudah kedaluwarsa.'; }
}
pt_head('Verifikasi');
?>
<section class="pt-login">
    <h1>Masukkan kode verifikasi</h1>
    <p class="pt-muted">Buka aplikasi authenticator di HP, lalu masukkan 6 digit kode untuk <b>ALI Cargo (<?php echo pt_e($r['username']); ?>)</b>.</p>
    <?php if ($err) { ?><div class="pt-alert err"><?php echo pt_e($err); ?></div><?php } ?>
    <form method="post">
        <input type="hidden" name="csrf" value="<?php echo pt_e(pt_csrf()); ?>">
        <input type="text" name="code" class="pt-code" inputmode="numeric" autocomplete="one-time-code" maxlength="9" placeholder="000000" required autofocus>
        <button type="submit" class="pt-btn">Verifikasi</button>
    </form>
    <p class="pt-muted pt-small">HP hilang? Masukkan kode cadangan (XXXX-XXXX) di kotak yang sama, atau hubungi admin ALI Cargo untuk reset.</p>
    <form method="post"><input type="hidden" name="csrf" value="<?php echo pt_e(pt_csrf()); ?>"><button class="pt-link" name="do" value="cancel">Batal</button></form>
</section>
<?php pt_foot(); ?>

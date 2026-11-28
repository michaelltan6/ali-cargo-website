<?php
// Verifikasi dua langkah: kode cadangan milik sendiri, dan (khusus owner) reset 2FA akun admin lain.
require_once __DIR__ . '/report-lib.php';
rp_boot(false);
tfa_ensure_table();
$me = (string)$_SESSION['user_name'];
$owner = ali_is_owner();
if (empty($_SESSION['tf2_csrf'])) { $_SESSION['tf2_csrf'] = bin2hex(random_bytes(16)); }
$csrf = $_SESSION['tf2_csrf'];
$msg = (string)($_SESSION['tfa_notice'] ?? ''); unset($_SESSION['tfa_notice']); $err = ''; $codes = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $do = (string)($_POST['do'] ?? '');
    if (!sameOriginOk() || !hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) { $err = 'Permintaan ditolak. Muat ulang halaman.'; }
    elseif ($do === 'recovery') {
        $row = tfa_get('admin', $me);
        if (!$row) { $err = '2FA belum terpasang.'; }
        elseif (ali_login_blocked('tfa:' . $me)) { $err = 'Terlalu banyak kode salah. Coba lagi dalam 15 menit.'; }
        elseif (tfa_check($row['secret'], $_POST['code'] ?? '', (int)$row['last_step']) === false) { ali_login_fail('tfa:' . $me); $err = 'Kode authenticator salah.'; }
        else { $codes = tfa_new_recovery(); tfa_set_recovery('admin', $me, $codes); $msg = 'Kode cadangan baru dibuat. Kode lama tidak berlaku lagi.'; }
    } elseif ($do === 'reset' && $owner) {
        $u = (string)($_POST['u'] ?? '');
        if (strcasecmp($u, $me) === 0) { $err = 'Untuk akun sendiri, minta bantuan lewat database (lihat catatan di bawah).'; }
        else { tfa_delete('admin', $u); $msg = '2FA untuk ' . $u . ' direset. Saat login berikutnya dia akan diminta memasang ulang.'; }
    }
}
$mine = tfa_get('admin', $me);
$admins = [];
if ($owner) {
    $st = dbQuery("SELECT m.name, m.name_parson, t.created_at FROM manager_admin m LEFT JOIN tfa_secrets t ON t.scope = 'admin' AND t.uname = m.name ORDER BY m.name");
    while ($r = dbFetchAssoc($st)) { $admins[] = $r; }
}
rp_start('Verifikasi dua langkah', 'shield', 'Keamanan login');
?>
<style>
.tf-card { background:#fff; border:1px solid #e6eaee; border-radius:12px; padding:18px 20px; margin-bottom:16px; max-width:860px; }
.tf-card h4 { margin:0 0 10px; font-size:17px; font-weight:800; }
.tf-btn { border:0; background:#e11d27; color:#fff; font-weight:700; border-radius:8px; padding:9px 14px; cursor:pointer; font-size:13px; }
.tf-btn.gray { background:#eef1f4; color:#222; }
.tf-in { border:1px solid #d5dbe1; border-radius:8px; padding:9px 11px; font-size:16px; letter-spacing:3px; width:140px; }
.tf-ok { background:#e5f6ec; border:1px solid #b9e3cb; border-radius:8px; padding:10px 12px; margin-bottom:14px; max-width:860px; }
.tf-err { background:#fde8e9; border:1px solid #f1c5c8; border-radius:8px; padding:10px 12px; margin-bottom:14px; max-width:860px; }
.tf-codes { display:grid; grid-template-columns:repeat(4, 1fr); gap:8px; font-family:monospace; font-size:16px; background:#0f1720; color:#7ee787; padding:14px; border-radius:10px; margin:10px 0; text-align:center; }
.tf-table { width:100%; border-collapse:collapse; font-size:14px; }
.tf-table th, .tf-table td { text-align:left; padding:9px 8px; border-bottom:1px solid #eef1f4; }
.tf-pill { font-size:12px; font-weight:700; padding:2px 9px; border-radius:10px; }
.tf-pill.on { background:#dff3e9; color:#17794f; } .tf-pill.off { background:#fdf2dc; color:#a86a00; }
@media (max-width:600px) { .tf-codes { grid-template-columns:1fr 1fr; } }
</style>
<?php if ($msg) { ?><div class="tf-ok"><?php echo rp_e($msg); ?></div><?php } ?>
<?php if ($err) { ?><div class="tf-err"><?php echo rp_e($err); ?></div><?php } ?>

<div class="tf-card">
    <h4>Akun saya (<?php echo rp_e($me); ?>)</h4>
    <?php if ($mine) { ?>
    <p>2FA aktif sejak <?php echo rp_e(substr((string)$mine['created_at'], 0, 10)); ?>. Sisa kode cadangan: <b><?php echo tfa_recovery_left($mine); ?></b> dari 8.</p>
    <?php if ($codes) { ?>
        <div class="tf-codes"><?php foreach ($codes as $c) { echo '<span>' . rp_e($c) . '</span>'; } ?></div>
        <p style="font-size:13px;color:#a86a00"><b>Hanya tampil sekali.</b> Simpan di tempat aman, terpisah dari HP.</p>
    <?php } else { ?>
    <form method="post" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
        <input type="hidden" name="csrf" value="<?php echo rp_e($csrf); ?>"><input type="hidden" name="do" value="recovery">
        <input class="tf-in" name="code" inputmode="numeric" maxlength="7" placeholder="kode 6 digit" required>
        <button class="tf-btn gray" type="submit">Buat kode cadangan baru</button>
    </form>
    <p style="font-size:13px;color:#6b7681;margin:8px 0 0">Pakai ini kalau kode cadangan hilang atau hampir habis. Masukkan kode yang sedang tampil di aplikasi authenticator.</p>
    <?php } ?>
    <?php } else { ?><p>2FA belum terpasang. Keluar lalu login lagi untuk memasangnya.</p><?php } ?>
</div>

<?php if ($owner) { ?>
<div class="tf-card">
    <h4>Semua akun admin</h4>
    <p style="font-size:13px;color:#6b7681">Kalau karyawan ganti atau kehilangan HP, klik Reset. Saat login berikutnya dia diminta scan QR baru.</p>
    <div style="overflow-x:auto"><table class="tf-table">
        <thead><tr><th>Username</th><th>Nama</th><th>2FA</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($admins as $a) { ?>
        <tr>
            <td><code><?php echo rp_e($a['name']); ?></code></td>
            <td><?php echo rp_e($a['name_parson']); ?></td>
            <td><?php echo $a['created_at'] ? '<span class="tf-pill on">Aktif</span>' : '<span class="tf-pill off">Belum dipasang</span>'; ?></td>
            <td><?php if ($a['created_at'] && strcasecmp($a['name'], $me) !== 0) { ?>
                <form method="post" onsubmit="return confirm('Reset 2FA untuk <?php echo rp_e($a['name']); ?>?')">
                    <input type="hidden" name="csrf" value="<?php echo rp_e($csrf); ?>"><input type="hidden" name="do" value="reset"><input type="hidden" name="u" value="<?php echo rp_e($a['name']); ?>">
                    <button class="tf-btn gray" type="submit">Reset</button>
                </form><?php } ?></td>
        </tr>
        <?php } ?>
        </tbody>
    </table></div>
    <p style="font-size:13px;color:#6b7681;margin-top:12px">Darurat untuk akun owner (HP dan kode cadangan sama-sama hilang): di phpMyAdmin, hapus baris di tabel <code>tfa_secrets</code> dengan uname <code><?php echo rp_e($me); ?></code>, lalu login dan pasang ulang.</p>
</div>
<?php } ?>
<?php rp_end(''); ?>

<?php
// Kelola akun login Portal Customer. Hanya untuk akun owner.
require_once __DIR__ . '/report-lib.php';
require_once __DIR__ . '/portal-lib.php';
rp_boot(false);
if (!ali_is_owner()) { header('Location: admin.php'); exit; }
cp_ensure_table();
pt_ensure_table();
courier_columns_ready();

if (empty($_SESSION['ca_csrf'])) { $_SESSION['ca_csrf'] = bin2hex(random_bytes(16)); }
$csrf = $_SESSION['ca_csrf'];
$msg = ''; $err = ''; $shown = null; $old = ['customer_id' => 0, 'username' => '', 'full_name' => '', 'email' => ''];   // $shown = [username, password sementara]

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!sameOriginOk() || !hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
        $err = 'Permintaan ditolak. Muat ulang halaman lalu coba lagi.';
    } else {
        $act = (string)($_POST['do'] ?? '');
        $id = (int)($_POST['id'] ?? 0);
        if ($act === 'create') {
            $old = ['customer_id' => (int)($_POST['customer_id'] ?? 0), 'username' => (string)($_POST['username'] ?? ''), 'full_name' => (string)($_POST['full_name'] ?? ''), 'email' => (string)($_POST['email'] ?? '')];
            $cid = (int)($_POST['customer_id'] ?? 0);
            $un = strtolower(trim((string)($_POST['username'] ?? '')));
            $name = cp_clean($_POST['full_name'] ?? '', 120);
            $mail = cp_clean($_POST['email'] ?? '', 190);
            $cu = $cid > 0 ? dbFetchAssoc(dbQuery("SELECT id, company_name FROM customer_profile WHERE id = ?", [$cid])) : null;
            if (!$cu) { $err = 'Pilih perusahaan customer dulu.'; }
            elseif (!pt_valid_username($un)) { $err = 'Username 3–40 karakter: huruf kecil, angka, titik, strip, atau garis bawah.'; }
            elseif (dbFetchAssoc(dbQuery("SELECT id FROM customer_users WHERE username = ?", [$un]))) { $err = 'Username "' . $un . '" sudah dipakai.'; }
            elseif ($mail !== '' && !filter_var($mail, FILTER_VALIDATE_EMAIL)) { $err = 'Format email tidak valid.'; }
            else {
                $tmp = pt_temp_password();
                dbQuery("INSERT INTO customer_users (customer_id, username, full_name, email, pwd, active, must_change, created_at, created_by) VALUES (?, ?, ?, ?, ?, 1, 1, ?, ?)",
                    [$cid, $un, $name, $mail, password_hash($tmp, PASSWORD_BCRYPT), date('Y-m-d H:i:s'), (string)$_SESSION['user_name']]);
                $shown = [$un, $tmp];
                $old = ['customer_id' => 0, 'username' => '', 'full_name' => '', 'email' => ''];
                $msg = 'Akun untuk ' . $cu['company_name'] . ' sudah dibuat.';
            }
        } elseif ($act === 'reset' && $id > 0) {
            $r = dbFetchAssoc(dbQuery("SELECT username FROM customer_users WHERE id = ?", [$id]));
            if ($r) {
                $tmp = pt_temp_password();
                dbQuery("UPDATE customer_users SET pwd = ?, must_change = 1 WHERE id = ?", [password_hash($tmp, PASSWORD_BCRYPT), $id]);
                $shown = [$r['username'], $tmp];
                $msg = 'Password direset. Login lama otomatis keluar.';
            }
        } elseif (($act === 'off' || $act === 'on') && $id > 0) {
            dbQuery("UPDATE customer_users SET active = ? WHERE id = ?", [$act === 'on' ? 1 : 0, $id]);
            $msg = $act === 'on' ? 'Akun diaktifkan lagi.' : 'Akun dimatikan. Customer langsung tidak bisa masuk.';
        } elseif ($act === 'tfa' && $id > 0) {
            tfa_delete('cust', $id);
            $msg = 'Verifikasi dua langkah untuk akun ini dimatikan. Customer bisa login dengan password saja, lalu memasang ulang di menu Keamanan.';
        } elseif ($act === 'delete' && $id > 0) {
            tfa_delete('cust', $id);
            dbQuery("DELETE FROM customer_users WHERE id = ?", [$id]);
            $msg = 'Akun dihapus.';
        }
    }
}

$customers = []; $st = dbQuery("SELECT c.id, c.company_name, c.code, (SELECT COUNT(*) FROM courier k WHERE k.customer_id = c.id) AS n FROM customer_profile c ORDER BY c.company_name");
while ($r = dbFetchAssoc($st)) { $customers[] = $r; }
tfa_ensure_table();
$users = []; $st = dbQuery("SELECT u.*, (SELECT COUNT(*) FROM tfa_secrets t WHERE t.scope = 'cust' AND t.uname = CAST(u.id AS CHAR)) AS tfa, c.company_name, (SELECT COUNT(*) FROM courier k WHERE k.customer_id = u.customer_id) AS n FROM customer_users u LEFT JOIN customer_profile c ON c.id = u.customer_id ORDER BY c.company_name, u.username");
while ($r = dbFetchAssoc($st)) { $users[] = $r; }
// kelompokkan per perusahaan dan hitung ringkasan
$groups = []; $sum = ['all' => 0, 'active' => 0, 'wait' => 0, 'off' => 0];
foreach ($users as $u) {
    $k = (int)$u['customer_id'];
    if (!isset($groups[$k])) { $groups[$k] = ['name' => $u['company_name'] ?? '(perusahaan dihapus)', 'n' => (int)$u['n'], 'users' => []]; }
    $groups[$k]['users'][] = $u;
    $sum['all']++;
    if (!$u['active']) { $sum['off']++; } elseif ($u['must_change']) { $sum['wait']++; } else { $sum['active']++; }
}
function ca_when($v) {
    $v = trim((string)$v);
    if ($v === '') { return ''; }
    $t = strtotime($v); if (!$t) { return $v; }
    $bln = ['', 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
    return date('j', $t) . ' ' . $bln[(int)date('n', $t)] . ' ' . date('Y', $t) . ', ' . date('H.i', $t);
}
function ca_initials($name, $user) {
    $src = trim((string)$name) !== '' ? $name : $user;
    $parts = preg_split('/[\s._-]+/', trim($src), -1, PREG_SPLIT_NO_EMPTY);
    $i = strtoupper(substr($parts[0] ?? '?', 0, 1) . (isset($parts[1]) ? substr($parts[1], 0, 1) : ''));
    return $i !== '' ? $i : '?';
}
$portal = 'https://' . ($_SERVER['HTTP_HOST'] ?? 'www.anekalintasindcargo.com') . '/portal/';

rp_start('Akun Portal Customer', 'user-circle', 'Khusus owner');
?>
<style>
.ca { width: 100%; }
.ca * { box-sizing: border-box; }
.ca-note { display: flex; gap: 10px; align-items: flex-start; border-radius: 10px; padding: 12px 14px; margin-bottom: 16px; font-size: 14px; }
.ca-note.ok { background: #e7f6ee; color: #145c3c; border: 1px solid #c3e7d3; }
.ca-note.err { background: #fde8e9; color: #9b111a; border: 1px solid #f5c6c9; }
.ca-stats { display: grid; grid-template-columns: repeat(4, 1fr); gap: 12px; margin-bottom: 16px; }
.ca-stat { background: #fff; border: 1px solid #e6eaee; border-radius: 12px; padding: 14px 16px; }
.ca-stat span { display: block; font-size: 12px; font-weight: 600; color: #6b7681; text-transform: uppercase; letter-spacing: .04em; }
.ca-stat b { font-size: 26px; color: #1f2933; line-height: 1.3; }
.ca-stat.warn b { color: #a86a00; }
.ca-card { background: #fff; border: 1px solid #e6eaee; border-radius: 14px; padding: 22px 24px; margin-bottom: 18px; }
.ca-card-h { display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; margin-bottom: 16px; }
.ca-card-h h4 { margin: 0; font-size: 17px; font-weight: 800; color: #1f2933; }
.ca-card-h p { margin: 2px 0 0; font-size: 13px; color: #6b7681; }
.ca-form { display: grid; grid-template-columns: 1.3fr 1fr; gap: 14px 18px; }
.ca-f label { display: block; font-size: 13px; font-weight: 700; color: #3d4852; margin-bottom: 6px; }
.ca-f label small { font-weight: 500; color: #8a949e; }
.ca-f input, .ca-f select { width: 100%; height: 42px; border: 1px solid #d5dbe1; border-radius: 9px; padding: 0 12px; font-size: 14px; background: #fff; color: #1f2933; }
.ca-f input:focus, .ca-f select:focus { outline: none; border-color: #e11d27; box-shadow: 0 0 0 3px rgba(225,29,39,.12); }
.ca-f .hint { font-size: 12px; color: #8a949e; margin-top: 5px; }
.ca-form-foot { grid-column: 1 / -1; display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; padding-top: 4px; }
.ca-form-foot p { margin: 0; font-size: 13px; color: #6b7681; max-width: 640px; }
.ca-btn { display: inline-flex; align-items: center; gap: 6px; height: 40px; border: 0; border-radius: 9px; padding: 0 18px; font-size: 14px; font-weight: 700; cursor: pointer; background: #e11d27; color: #fff; text-decoration: none; }
.ca-btn:hover { background: #c8151f; color: #fff; }
.ca-btn.ghost { background: #f1f3f6; color: #1f2933; }
.ca-btn.ghost:hover { background: #e5e9ee; color: #1f2933; }
.ca-link { display: inline-flex; align-items: center; gap: 8px; background: #f5f7f9; border: 1px solid #e6eaee; border-radius: 9px; padding: 6px 6px 6px 12px; font-size: 13px; color: #3d4852; }
.ca-link code { background: none; color: #1f2933; font-size: 13px; padding: 0; word-break: break-all; }
.ca-link button { height: 28px; padding: 0 10px; font-size: 12px; }
.ca-cred { display: grid; grid-template-columns: 1fr auto; gap: 16px; align-items: start; }
.ca-cred dl { display: grid; grid-template-columns: 150px 1fr; gap: 8px 12px; margin: 0; font-size: 14px; }
.ca-cred dt { color: #6b7681; font-weight: 600; }
.ca-cred dd { margin: 0; font-family: Consolas, Menlo, monospace; font-size: 15px; color: #1f2933; word-break: break-all; }
.ca-cred .pw { background: #fff6dd; border-radius: 6px; padding: 2px 8px; display: inline-block; font-weight: 700; letter-spacing: .03em; }
.ca-warn { margin: 14px 0 0; font-size: 13px; color: #7a5300; background: #fffaf0; border: 1px solid #f3dfae; border-radius: 9px; padding: 10px 12px; }
.ca-search { height: 38px; width: 260px; max-width: 100%; border: 1px solid #d5dbe1; border-radius: 9px; padding: 0 12px; font-size: 14px; }
.ca-group { border: 1px solid #e6eaee; border-radius: 12px; overflow: visible; margin-top: 14px; }
.ca-group-h { display: flex; justify-content: space-between; align-items: center; gap: 10px; padding: 12px 16px; background: #f8fafb; border-bottom: 1px solid #e6eaee; border-radius: 12px 12px 0 0; }
.ca-group-h b { font-size: 15px; color: #1f2933; }
.ca-group-h span { font-size: 12px; color: #6b7681; }
.ca-row { display: grid; grid-template-columns: minmax(220px, 1.6fr) 150px minmax(150px, 1fr) 110px; gap: 14px; align-items: center; padding: 12px 16px; border-bottom: 1px solid #f0f2f5; }
.ca-row:last-child { border-bottom: 0; }
.ca-who { display: flex; align-items: center; gap: 12px; min-width: 0; }
.ca-av { flex: 0 0 38px; width: 38px; height: 38px; border-radius: 50%; background: #fde8e9; color: #c8151f; font-weight: 800; font-size: 14px; display: flex; align-items: center; justify-content: center; }
.ca-row.off .ca-av { background: #eef1f4; color: #8a949e; }
.ca-who-t { min-width: 0; }
.ca-who-t b { display: block; font-size: 14px; color: #1f2933; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.ca-who-t span { display: block; font-size: 12px; color: #6b7681; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.ca-who-t code { background: none; padding: 0; color: #4a5560; font-size: 12px; }
.ca-pills { display: flex; flex-wrap: wrap; gap: 4px; }
.ca-pill { display: inline-block; font-size: 12px; font-weight: 700; padding: 3px 10px; border-radius: 20px; white-space: nowrap; }
.ca-pill.on { background: #dff3e9; color: #17794f; }
.ca-pill.off { background: #eef1f4; color: #6b7681; }
.ca-pill.wait { background: #fdf2dc; color: #a86a00; }
.ca-pill.tfa { background: #e5edff; color: #2c55b5; }
.ca-last { font-size: 13px; color: #3d4852; }
.ca-last small { display: block; font-size: 11px; color: #8a949e; text-transform: uppercase; letter-spacing: .04em; font-weight: 700; }
.ca-last .never { color: #9aa4ae; }
.ca-menu { position: relative; justify-self: end; }
.ca-menu summary { list-style: none; height: 34px; padding: 0 12px; border: 1px solid #d5dbe1; border-radius: 8px; display: inline-flex; align-items: center; gap: 6px; cursor: pointer; font-size: 13px; font-weight: 700; color: #1f2933; background: #fff; user-select: none; }
.ca-menu summary::-webkit-details-marker { display: none; }
.ca-menu[open] summary { border-color: #1f2933; }
.ca-menu-list { position: absolute; right: 0; top: 40px; z-index: 30; width: 210px; background: #fff; border: 1px solid #e6eaee; border-radius: 10px; box-shadow: 0 12px 30px rgba(20,30,40,.16); padding: 6px; }
.ca-menu-list form { margin: 0; }
.ca-menu-list button { width: 100%; text-align: left; border: 0; background: none; padding: 9px 10px; border-radius: 7px; font-size: 13px; color: #1f2933; cursor: pointer; }
.ca-menu-list button:hover { background: #f3f5f7; }
.ca-menu-list button.danger { color: #c8151f; }
.ca-menu-list hr { margin: 4px 0; border: 0; border-top: 1px solid #f0f2f5; }
.ca-empty { text-align: center; padding: 30px 10px; color: #6b7681; }
.ca-empty b { display: block; color: #1f2933; font-size: 15px; margin-bottom: 4px; }
@media (max-width: 900px) {
  .ca-stats { grid-template-columns: repeat(2, 1fr); }
  .ca-form { grid-template-columns: 1fr; }
  .ca-row { grid-template-columns: 1fr auto; }
  .ca-row .ca-pills { grid-column: 1; }
  .ca-row .ca-last { grid-column: 1; }
  .ca-row .ca-menu { grid-column: 2; grid-row: 1; }
  .ca-cred { grid-template-columns: 1fr; }
  .ca-link { width: 100%; flex-wrap: wrap; }
  .ca-search { width: 100%; }
  .ca-cred dl { grid-template-columns: 1fr; gap: 2px; }
  .ca-cred dd { margin-bottom: 8px; }
}
</style>

<div class="ca">
<?php if ($msg) { ?><div class="ca-note ok"><i class="fa fa-check-circle"></i><span><?php echo rp_e($msg); ?></span></div><?php } ?>
<?php if ($err) { ?><div class="ca-note err"><i class="fa fa-exclamation-circle"></i><span><?php echo rp_e($err); ?></span></div><?php } ?>

<?php if ($shown) { $txt = "Portal Customer ALI Cargo\n" . $portal . "\nUsername: " . $shown[0] . "\nPassword sementara: " . $shown[1]; ?>
<div class="ca-card" style="border-color:#f3dfae">
    <div class="ca-card-h"><div><h4>Data login untuk dikirim ke customer</h4><p>Kirim lewat WhatsApp atau email ke orang yang bersangkutan.</p></div></div>
    <div class="ca-cred">
        <dl>
            <dt>Alamat portal</dt><dd><?php echo rp_e($portal); ?></dd>
            <dt>Username</dt><dd><?php echo rp_e($shown[0]); ?></dd>
            <dt>Password sementara</dt><dd><span class="pw"><?php echo rp_e($shown[1]); ?></span></dd>
        </dl>
        <button class="ca-btn" type="button" data-copy="<?php echo rp_e($txt); ?>"><i class="fa fa-clipboard"></i> Salin semua</button>
    </div>
    <p class="ca-warn"><b>Password sementara hanya tampil sekali.</b> Customer wajib menggantinya saat login pertama. Kalau hilang, pilih "Reset password" di daftar akun.</p>
</div>
<?php } ?>

<div class="ca-stats">
    <div class="ca-stat"><span>Total akun</span><b><?php echo $sum['all']; ?></b></div>
    <div class="ca-stat"><span>Aktif</span><b><?php echo $sum['active']; ?></b></div>
    <div class="ca-stat warn"><span>Belum ganti password</span><b><?php echo $sum['wait']; ?></b></div>
    <div class="ca-stat"><span>Dimatikan</span><b><?php echo $sum['off']; ?></b></div>
</div>

<div class="ca-card">
    <div class="ca-card-h">
        <div><h4>Buat akun baru</h4><p>Satu perusahaan boleh punya beberapa akun, misalnya per cabang atau per bagian.</p></div>
        <div class="ca-link"><span>Portal:</span><code><?php echo rp_e($portal); ?></code><button class="ca-btn ghost" type="button" data-copy="<?php echo rp_e($portal); ?>">Salin</button></div>
    </div>
    <form method="post" class="ca-form" autocomplete="off">
        <input type="hidden" name="csrf" value="<?php echo rp_e($csrf); ?>"><input type="hidden" name="do" value="create">
        <div class="ca-f">
            <label>Perusahaan</label>
            <select name="customer_id" required>
                <option value="">Pilih perusahaan customer</option>
                <?php foreach ($customers as $c) { ?><option value="<?php echo (int)$c['id']; ?>"<?php echo (int)$c['id'] === $old['customer_id'] ? ' selected' : ''; ?>><?php echo rp_e($c['company_name'] . ($c['code'] !== '' ? ' (' . $c['code'] . ')' : '') . ' · ' . (int)$c['n'] . ' pengiriman'); ?></option><?php } ?>
            </select>
            <div class="hint">Hanya pengiriman yang tertaut ke perusahaan ini yang terlihat di portal.</div>
        </div>
        <div class="ca-f">
            <label>Username</label>
            <input type="text" name="username" maxlength="40" pattern="[a-z0-9._\-]{3,40}" placeholder="contoh: gramedia.gudang" value="<?php echo rp_e($old['username']); ?>" required>
            <div class="hint">Huruf kecil, angka, titik, atau strip. 3–40 karakter.</div>
        </div>
        <div class="ca-f">
            <label>Nama pengguna <small>(opsional)</small></label>
            <input type="text" name="full_name" maxlength="120" placeholder="Nama staf atau bagian" value="<?php echo rp_e($old['full_name']); ?>">
        </div>
        <div class="ca-f">
            <label>Email <small>(opsional)</small></label>
            <input type="email" name="email" maxlength="190" placeholder="nama@perusahaan.com" value="<?php echo rp_e($old['email']); ?>">
        </div>
        <div class="ca-form-foot">
            <p>Password sementara dibuat otomatis dan wajib diganti customer saat login pertama.</p>
            <button class="ca-btn" type="submit"><i class="fa fa-plus"></i> Buat akun</button>
        </div>
    </form>
</div>

<div class="ca-card">
    <div class="ca-card-h">
        <div><h4>Daftar akun</h4><p><?php echo $sum['all']; ?> akun dari <?php echo count($groups); ?> perusahaan</p></div>
        <?php if ($users) { ?><input type="search" class="ca-search" id="ca-q" placeholder="Cari nama, username, perusahaan"><?php } ?>
    </div>
    <?php if (!$users) { ?>
    <div class="ca-empty"><b>Belum ada akun customer</b>Buat akun pertama lewat form di atas.</div>
    <?php } ?>
    <?php foreach ($groups as $g) { ?>
    <div class="ca-group">
        <div class="ca-group-h"><b><?php echo rp_e($g['name']); ?></b><span><?php echo count($g['users']); ?> akun · <?php echo (int)$g['n']; ?> pengiriman terhubung</span></div>
        <?php foreach ($g['users'] as $u) {
            $state = !$u['active'] ? 'off' : ($u['must_change'] ? 'wait' : 'on');
            $label = ['off' => 'Dimatikan', 'wait' => 'Belum ganti password', 'on' => 'Aktif'][$state];
            $hay = strtolower($g['name'] . ' ' . $u['username'] . ' ' . $u['full_name'] . ' ' . $u['email']); ?>
        <div class="ca-row<?php echo $state === 'off' ? ' off' : ''; ?>" data-q="<?php echo rp_e($hay); ?>">
            <div class="ca-who">
                <div class="ca-av"><?php echo rp_e(ca_initials($u['full_name'], $u['username'])); ?></div>
                <div class="ca-who-t">
                    <b><?php echo rp_e($u['full_name'] !== '' ? $u['full_name'] : $u['username']); ?></b>
                    <span><code><?php echo rp_e($u['username']); ?></code><?php echo $u['email'] !== '' ? ' · ' . rp_e($u['email']) : ''; ?></span>
                </div>
            </div>
            <div class="ca-pills"><span class="ca-pill <?php echo $state; ?>"><?php echo $label; ?></span><?php if ($u['tfa']) { ?><span class="ca-pill tfa">2FA</span><?php } ?></div>
            <div class="ca-last"><small>Login terakhir</small><?php echo $u['last_login'] ? rp_e(ca_when($u['last_login'])) : '<span class="never">Belum pernah</span>'; ?></div>
            <details class="ca-menu">
                <summary>Kelola <i class="fa fa-angle-down"></i></summary>
                <div class="ca-menu-list">
                    <?php
                    $acts = [['reset', 'Reset password', '', 'Buat password sementara baru untuk ' . $u['username'] . '? Login yang sedang aktif akan keluar.']];
                    if ($u['tfa']) { $acts[] = ['tfa', 'Matikan 2FA (HP hilang)', '', 'Matikan verifikasi dua langkah untuk ' . $u['username'] . '?']; }
                    $acts[] = [$u['active'] ? 'off' : 'on', $u['active'] ? 'Matikan akun' : 'Aktifkan lagi', '', $u['active'] ? 'Matikan akun ' . $u['username'] . '? Customer langsung tidak bisa masuk.' : ''];
                    $acts[] = ['hr'];
                    $acts[] = ['delete', 'Hapus akun', 'danger', 'Hapus akun ' . $u['username'] . ' secara permanen?'];
                    foreach ($acts as $a) {
                        if ($a[0] === 'hr') { echo '<hr>'; continue; } ?>
                    <form method="post"<?php echo $a[3] !== '' ? ' data-confirm="' . rp_e($a[3]) . '"' : ''; ?>>
                        <input type="hidden" name="csrf" value="<?php echo rp_e($csrf); ?>"><input type="hidden" name="id" value="<?php echo (int)$u['id']; ?>"><input type="hidden" name="do" value="<?php echo $a[0]; ?>">
                        <button type="submit" class="<?php echo $a[2]; ?>"><?php echo rp_e($a[1]); ?></button>
                    </form>
                    <?php } ?>
                </div>
            </details>
        </div>
        <?php } ?>
    </div>
    <?php } ?>
</div>
</div>
<?php
$js = <<<'JS'
$(document).on('click', '[data-copy]', function () {
    var b = $(this), t = b.attr('data-copy'), old = b.html();
    var done = function () { b.html('<i class="fa fa-check"></i> Tersalin'); setTimeout(function () { b.html(old); }, 1800); };
    if (navigator.clipboard) { navigator.clipboard.writeText(t).then(done); } else { var x = $('<textarea>').val(t).appendTo('body').select(); document.execCommand('copy'); x.remove(); done(); }
});
$(document).on('submit', 'form[data-confirm]', function (e) { if (!confirm($(this).attr('data-confirm'))) { e.preventDefault(); } });
// tutup menu Kelola lain saat satu dibuka, dan saat klik di luar
$(document).on('toggle', '.ca-menu', function () { if (this.open) { $('.ca-menu').not(this).removeAttr('open'); } });
document.querySelectorAll('.ca-menu').forEach(function (d) { d.addEventListener('toggle', function () { if (d.open) { document.querySelectorAll('.ca-menu').forEach(function (o) { if (o !== d) { o.removeAttribute('open'); } }); } }); });
$(document).on('click', function (e) { if (!$(e.target).closest('.ca-menu').length) { $('.ca-menu').removeAttr('open'); } });
$('#ca-q').on('input', function () {
    var q = $.trim($(this).val()).toLowerCase();
    $('.ca-row').each(function () { $(this).toggle(!q || $(this).attr('data-q').indexOf(q) !== -1); });
    $('.ca-group').each(function () { $(this).toggle($(this).find('.ca-row:visible').length > 0); });
});
JS;
rp_end($js);

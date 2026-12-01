<?php
// Catatan dan tugas (Kanban) untuk admin dan pegawai.
// Dua papan: 'personal' (milik satu akun, hanya dia yang lihat) dan 'company' (dipakai bersama).
// Tabel dibuat otomatis. Kartu yang selesai dipindah ke arsip tiap awal minggu (Senin).

function kb_ensure_tables() {
    global $dbConn;
    static $done = false;
    if ($done) { return; }
    $done = true;
    $sqlite = $dbConn->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    $idcol = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'INT AUTO_INCREMENT PRIMARY KEY';
    $dbConn->exec("CREATE TABLE IF NOT EXISTS kb_columns (
        id $idcol, scope VARCHAR(10) NOT NULL, owner VARCHAR(100) NOT NULL DEFAULT '',
        name VARCHAR(60) NOT NULL, position INT NOT NULL DEFAULT 0, is_done INT NOT NULL DEFAULT 0,
        color VARCHAR(7) NOT NULL DEFAULT '#8a949e')");
    $dbConn->exec("CREATE TABLE IF NOT EXISTS kb_cards (
        id $idcol, scope VARCHAR(10) NOT NULL, owner VARCHAR(100) NOT NULL DEFAULT '',
        column_id INT NOT NULL, title VARCHAR(200) NOT NULL, notes TEXT, priority VARCHAR(6) NOT NULL DEFAULT 'sedang',
        due_date VARCHAR(10) DEFAULT NULL, assignee VARCHAR(100) NOT NULL DEFAULT '', created_by VARCHAR(100) NOT NULL DEFAULT '',
        position INT NOT NULL DEFAULT 0, created_at VARCHAR(19) NOT NULL, updated_at VARCHAR(19) NOT NULL,
        finished_at VARCHAR(19) DEFAULT NULL, archived_at VARCHAR(19) DEFAULT NULL)");
    $dbConn->exec("CREATE TABLE IF NOT EXISTS kb_files (
        id $idcol, card_id INT NOT NULL, scope VARCHAR(10) NOT NULL, owner VARCHAR(100) NOT NULL DEFAULT '',
        orig_name VARCHAR(150) NOT NULL, stored_name VARCHAR(64) NOT NULL, mime VARCHAR(100) NOT NULL,
        size INT NOT NULL DEFAULT 0, created_by VARCHAR(100) NOT NULL DEFAULT '', created_at VARCHAR(19) NOT NULL)");
}

// ---- lampiran ----
define('KB_MAX_BYTES', 5 * 1024 * 1024);
define('KB_MAX_FILES', 5);
define('KB_KEEP_DAYS', 90);   // lampiran kartu arsip dihapus setelah sekian hari

// Hanya jenis ini yang boleh. Isi file dicek dengan finfo, bukan dari namanya.
function kb_allowed() {
    return array(
        'jpg' => array('image/jpeg'), 'jpeg' => array('image/jpeg'), 'png' => array('image/png'), 'webp' => array('image/webp'),
        'pdf' => array('application/pdf'), 'txt' => array('text/plain'), 'csv' => array('text/plain', 'text/csv', 'application/csv'),
        'xlsx' => array('application/vnd.openxml-formats-package', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'),
        'docx' => array('application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'),
    );
}
function kb_is_image($mime) { return in_array($mime, array('image/jpeg', 'image/png', 'image/webp'), true); }

// Folder penyimpanan, diblokir total dari akses langsung lewat URL.
function kb_dir() {
    $d = __DIR__ . '/kb-files';
    if (!is_dir($d)) { @mkdir($d, 0750, true); }
    $h = $d . '/.htaccess';
    if (!is_file($h)) { @file_put_contents($h, "Require all denied\n<IfModule !mod_authz_core.c>\nOrder deny,allow\nDeny from all\n</IfModule>\n"); }
    if (!is_file($d . '/index.html')) { @file_put_contents($d . '/index.html', ''); }
    return $d;
}

// Hapus file fisik dan barisnya untuk daftar id kartu.
function kb_remove_files($cardIds) {
    $cardIds = array_values(array_filter(array_map('intval', (array)$cardIds)));
    if (!$cardIds) { return; }
    $in = implode(',', $cardIds);
    $st = dbQuery("SELECT id, stored_name FROM kb_files WHERE card_id IN ($in) AND scope <> 'faq'");
    while ($r = dbFetchAssoc($st)) {
        $f = kb_dir() . '/' . basename((string)$r['stored_name']);
        if (is_file($f)) { @unlink($f); }
    }
    dbQuery("DELETE FROM kb_files WHERE card_id IN ($in) AND scope <> 'faq'");
}

// Cek dan simpan satu file upload. Mengembalikan [orig, stored, mime, size] atau string pesan error.
function kb_store_upload($f) {
    if (!$f || !is_uploaded_file($f['tmp_name'] ?? '')) {
        $e = (int)($f['error'] ?? 0);
        return ($e === UPLOAD_ERR_INI_SIZE || $e === UPLOAD_ERR_FORM_SIZE) ? 'File terlalu besar untuk server.' : 'File tidak terkirim.';
    }
    if ((int)$f['error'] !== UPLOAD_ERR_OK) { return 'Upload gagal (kode ' . (int)$f['error'] . ').'; }
    if ($f['size'] <= 0) { return 'File kosong.'; }
    if ($f['size'] > KB_MAX_BYTES) { return 'Ukuran file maksimal 5 MB.'; }
    $orig = str_replace(['\\', '/'], '_', kb_clean($f['name'] ?? 'file', 120));
    $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
    $allowed = kb_allowed();
    if (!isset($allowed[$ext])) { return 'Jenis file tidak diizinkan. Boleh: jpg, png, webp, pdf, xlsx, docx, csv, txt.'; }
    $fi = new finfo(FILEINFO_MIME_TYPE);
    $mime = (string)$fi->file($f['tmp_name']);
    if (!in_array($mime, $allowed[$ext], true)) { return 'Isi file tidak sesuai dengan jenisnya.'; }
    if ($mime === 'application/zip' || $mime === 'application/vnd.openxml-formats-package') {
        $mime = $ext === 'xlsx' ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' : 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
    }
    if ($ext === 'csv') { $mime = 'text/csv'; }
    $stored = bin2hex(random_bytes(16));
    if (!@move_uploaded_file($f['tmp_name'], kb_dir() . '/' . $stored)) { return 'Gagal menyimpan file di server.'; }
    @chmod(kb_dir() . '/' . $stored, 0640);
    return [$orig, $stored, $mime, (int)$f['size']];
}

// ---- FAQ kantor: catatan penting yang disimpan permanen, dibaca semua admin ----
// Lampiran FAQ disimpan di kb_files dengan scope 'faq' dan card_id = id FAQ.
define('FAQ_MAX_FILES', 10);

function faq_ensure_table() {
    global $dbConn;
    static $done = false;
    if ($done) { return; }
    $done = true;
    kb_ensure_tables();
    $sqlite = $dbConn->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    $idcol = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'INT AUTO_INCREMENT PRIMARY KEY';
    $dbConn->exec("CREATE TABLE IF NOT EXISTS kb_faq (
        id $idcol, question VARCHAR(250) NOT NULL, answer TEXT, category VARCHAR(60) NOT NULL DEFAULT 'Umum',
        source_card INT NOT NULL DEFAULT 0, source_title VARCHAR(200) NOT NULL DEFAULT '',
        created_by VARCHAR(100) NOT NULL DEFAULT '', updated_by VARCHAR(100) NOT NULL DEFAULT '',
        created_at VARCHAR(19) NOT NULL, updated_at VARCHAR(19) NOT NULL)");
}

function faq_remove_files($faqId, $fileId = 0) {
    $sql = "SELECT id, stored_name FROM kb_files WHERE scope = 'faq' AND card_id = ?"; $p = [(int)$faqId];
    if ($fileId > 0) { $sql .= " AND id = ?"; $p[] = (int)$fileId; }
    $st = dbQuery($sql, $p);
    while ($r = dbFetchAssoc($st)) {
        $f = kb_dir() . '/' . basename((string)$r['stored_name']);
        if (is_file($f)) { @unlink($f); }
        dbQuery("DELETE FROM kb_files WHERE id = ?", [(int)$r['id']]);
    }
}

// Salin lampiran kartu ke FAQ (file fisik digandakan, jadi aman walau kartunya nanti dihapus atau diarsipkan).
function faq_copy_card_files($cardId, $faqId, $me) {
    $n = 0;
    $st = dbQuery("SELECT * FROM kb_files WHERE card_id = ? AND scope <> 'faq' ORDER BY id", [(int)$cardId]);
    while ($r = dbFetchAssoc($st)) {
        if ($n >= FAQ_MAX_FILES) { break; }
        $src = kb_dir() . '/' . basename((string)$r['stored_name']);
        if (!is_file($src)) { continue; }
        $new = bin2hex(random_bytes(16));
        if (!@copy($src, kb_dir() . '/' . $new)) { continue; }
        @chmod(kb_dir() . '/' . $new, 0640);
        dbQuery("INSERT INTO kb_files (card_id, scope, owner, orig_name, stored_name, mime, size, created_by, created_at) VALUES (?, 'faq', '', ?, ?, ?, ?, ?, ?)",
            [(int)$faqId, $r['orig_name'], $new, $r['mime'], (int)$r['size'], $me, kb_now()]);
        $n++;
    }
    return $n;
}

function faq_categories() {
    $out = [];
    $st = dbQuery("SELECT category, COUNT(*) AS n FROM kb_faq GROUP BY category ORDER BY category");
    while ($r = dbFetchAssoc($st)) { $out[] = ['name' => $r['category'], 'n' => (int)$r['n']]; }
    return $out;
}

function kb_files_of($scope, $owner) {
    $map = array();
    $st = dbQuery("SELECT id, card_id, orig_name, mime, size FROM kb_files WHERE scope = ? AND owner = ? ORDER BY id", [$scope, $owner]);
    while ($r = dbFetchAssoc($st)) {
        $map[(int)$r['card_id']][] = array('id' => (int)$r['id'], 'name' => $r['orig_name'], 'mime' => $r['mime'], 'size' => (int)$r['size'], 'image' => kb_is_image($r['mime']));
    }
    return $map;
}
function kb_used($scope, $owner) {
    $r = dbFetchAssoc(dbQuery("SELECT COALESCE(SUM(size),0) AS s FROM kb_files WHERE scope = ? AND owner = ?", [$scope, $owner]));
    return (int)($r['s'] ?? 0);
}

function kb_now() { return date('Y-m-d H:i:s'); }

// Senin minggu ini, jam 00:00. Kartu selesai sebelum waktu ini masuk arsip.
function kb_week_start() { return date('Y-m-d 00:00:00', strtotime('monday this week')); }

function kb_colors() { return array('#8a949e', '#3b82f6', '#f59e0b', '#22a06b', '#e11d27', '#8b5cf6'); }

// Cek papan yang diminta. Papan pribadi selalu milik akun yang sedang login.
function kb_owner($scope) {
    if ($scope === 'company') { return ''; }
    return (string)($_SESSION['user_name'] ?? '');
}
function kb_scope_valid($scope) { return $scope === 'personal' || $scope === 'company'; }

// Papan baru langsung punya empat kolom awal.
function kb_ensure_defaults($scope, $owner) {
    $r = dbFetchAssoc(dbQuery("SELECT COUNT(*) AS c FROM kb_columns WHERE scope = ? AND owner = ?", [$scope, $owner]));
    if ((int)($r['c'] ?? 0) > 0) { return; }
    $defs = array(
        array('Belum dimulai', 0, '#8a949e'),
        array('Sedang dikerjakan', 0, '#3b82f6'),
        array('Ditunda', 0, '#f59e0b'),
        array('Selesai', 1, '#22a06b'),
    );
    foreach ($defs as $i => $d) {
        dbQuery("INSERT INTO kb_columns (scope, owner, name, position, is_done, color) VALUES (?, ?, ?, ?, ?, ?)", [$scope, $owner, $d[0], $i, $d[1], $d[2]]);
    }
}

// Pindahkan kartu selesai dari minggu-minggu lalu ke arsip.
function kb_archive_sweep($scope, $owner) {
    dbQuery("UPDATE kb_cards SET archived_at = ? WHERE scope = ? AND owner = ? AND archived_at IS NULL AND finished_at IS NOT NULL AND finished_at < ?
             AND column_id IN (SELECT id FROM kb_columns WHERE scope = ? AND owner = ? AND is_done = 1)",
        [kb_now(), $scope, $owner, kb_week_start(), $scope, $owner]);
}

// Lampiran kartu arsip yang sudah lewat masa simpan dihapus. Kartunya tetap ada.
function kb_purge_old($scope, $owner) {
    $cut = date('Y-m-d H:i:s', time() - KB_KEEP_DAYS * 86400);
    $ids = array();
    $st = dbQuery("SELECT c.id FROM kb_cards c WHERE c.scope = ? AND c.owner = ? AND c.archived_at IS NOT NULL AND c.archived_at < ? AND EXISTS (SELECT 1 FROM kb_files f WHERE f.card_id = c.id)", [$scope, $owner, $cut]);
    while ($r = dbFetchAssoc($st)) { $ids[] = (int)$r['id']; }
    kb_remove_files($ids);
}

function kb_clean($v, $max) {
    $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', ' ', (string)$v);
    $v = trim($v);
    return function_exists('mb_substr') ? mb_substr($v, 0, $max) : substr($v, 0, $max);
}

function kb_date($v) {
    $v = trim((string)$v);
    if ($v === '') { return null; }
    $d = DateTime::createFromFormat('Y-m-d', $v);
    return ($d && $d->format('Y-m-d') === $v) ? $v : false;
}

// Daftar nama akun untuk pilihan "penanggung jawab" di papan perusahaan.
function kb_people() {
    $out = array();
    try {
        $st = dbQuery("SELECT name FROM manager_admin ORDER BY name");
        while ($r = dbFetchAssoc($st)) { $out[] = (string)$r['name']; }
    } catch (Exception $e) {}
    return $out;
}

function kb_column_row($id, $scope, $owner) {
    return dbFetchAssoc(dbQuery("SELECT * FROM kb_columns WHERE id = ? AND scope = ? AND owner = ?", [(int)$id, $scope, $owner]));
}
function kb_card_row($id, $scope, $owner) {
    return dbFetchAssoc(dbQuery("SELECT * FROM kb_cards WHERE id = ? AND scope = ? AND owner = ?", [(int)$id, $scope, $owner]));
}

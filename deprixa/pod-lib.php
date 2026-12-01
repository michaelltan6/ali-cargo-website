<?php
// Foto surat jalan / bukti pengiriman (POD). Diupload tim admin, bisa dilihat customer pemilik pengiriman di portal.
require_once __DIR__ . '/catatan-lib.php';   // kb_store_upload, kb_allowed, kb_is_image

define('POD_MAX_FILES', 10);

function pod_ensure_table() {
    global $dbConn;
    static $done = false;
    if ($done) { return; }
    $done = true;
    $sqlite = $dbConn->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    $idcol = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'INT AUTO_INCREMENT PRIMARY KEY';
    $dbConn->exec("CREATE TABLE IF NOT EXISTS courier_pod (
        id $idcol, cid INT NOT NULL, orig_name VARCHAR(150) NOT NULL, stored_name VARCHAR(64) NOT NULL,
        mime VARCHAR(100) NOT NULL, size INT NOT NULL DEFAULT 0, created_by VARCHAR(100) NOT NULL DEFAULT '', created_at VARCHAR(19) NOT NULL)");
    try { $dbConn->exec("CREATE INDEX idx_pod_cid ON courier_pod (cid)"); } catch (Exception $e) { /* sudah ada */ }
}

// Disimpan di folder yang sama dengan lampiran Catatan (sudah dikunci dari akses URL langsung).
function pod_path($stored) { return kb_dir() . '/' . basename((string)$stored); }

function pod_list($cid) {
    pod_ensure_table();
    $out = [];
    $st = dbQuery("SELECT id, orig_name, mime, size, created_by, created_at FROM courier_pod WHERE cid = ? ORDER BY id", [(int)$cid]);
    while ($r = dbFetchAssoc($st)) {
        $out[] = ['id' => (int)$r['id'], 'name' => $r['orig_name'], 'size' => (int)$r['size'], 'image' => kb_is_image($r['mime']), 'by' => $r['created_by'], 'at' => $r['created_at']];
    }
    return $out;
}

// Jumlah POD per pengiriman untuk daftar id (dipakai di daftar portal).
function pod_counts($cids) {
    pod_ensure_table();
    $cids = array_values(array_filter(array_map('intval', (array)$cids)));
    if (!$cids) { return []; }
    $out = [];
    $st = dbQuery("SELECT cid, COUNT(*) AS n FROM courier_pod WHERE cid IN (" . implode(',', $cids) . ") GROUP BY cid");
    while ($r = dbFetchAssoc($st)) { $out[(int)$r['cid']] = (int)$r['n']; }
    return $out;
}

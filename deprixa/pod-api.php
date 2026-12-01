<?php
// Upload dan hapus foto surat jalan (POD) untuk satu pengiriman. Hanya admin yang login.
ob_start();
if (session_status() === PHP_SESSION_NONE) { session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>!empty($_SERVER['HTTPS']),'httponly'=>true,'samesite'=>'Lax']); ini_set('session.use_strict_mode', '1'); session_start(); }
require_once('database.php');
require_once('library.php');
require_once('pod-lib.php');
requireAdmin(true);
header('Content-Type: application/json; charset=utf-8');
ob_clean();

function pod_fail($m, $code = 200) { http_response_code($code); echo json_encode(['success' => false, 'message' => $m]); exit; }
function pod_ok($extra = []) { echo json_encode(array_merge(['success' => true], $extra)); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { pod_fail('Metode tidak diizinkan.', 405); }
if (!sameOriginOk()) { pod_fail('Permintaan ditolak.', 403); }

try {
    pod_ensure_table();
    $me = (string)($_SESSION['user_name'] ?? '');
    $act = (string)($_POST['action'] ?? '');
    $cid = (int)($_POST['cid'] ?? 0);
    $c = dbFetchAssoc(dbQuery("SELECT cid, officename FROM courier WHERE cid = ?", [$cid]));
    if (!$c) { pod_fail('Pengiriman tidak ditemukan.'); }
    // pegawai hanya boleh mengurus pengiriman miliknya, sama seperti ubah status
    if (($_SESSION['user_type'] ?? '') === 'Employee' && (string)$c['officename'] !== $me) { pod_fail('Pengiriman ini bukan milik akun Anda.'); }

    if ($act === 'list') { pod_ok(['files' => pod_list($cid)]); }

    if ($act === 'upload') {
        $n = dbFetchAssoc(dbQuery("SELECT COUNT(*) AS n FROM courier_pod WHERE cid = ?", [$cid]));
        if ((int)($n['n'] ?? 0) >= POD_MAX_FILES) { pod_fail('Maksimal ' . POD_MAX_FILES . ' file per pengiriman.'); }
        $up = kb_store_upload($_FILES['file'] ?? null);
        if (!is_array($up)) { pod_fail($up); }
        if (!kb_is_image($up[2]) && $up[2] !== 'application/pdf') {
            @unlink(pod_path($up[1]));
            pod_fail('Surat jalan harus berupa foto (jpg, png, webp) atau PDF.');
        }
        dbQuery("INSERT INTO courier_pod (cid, orig_name, stored_name, mime, size, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)",
            [$cid, $up[0], $up[1], $up[2], $up[3], $me, date('Y-m-d H:i:s')]);
        pod_ok(['files' => pod_list($cid)]);
    }

    if ($act === 'delete') {
        $f = dbFetchAssoc(dbQuery("SELECT id, stored_name FROM courier_pod WHERE id = ? AND cid = ?", [(int)($_POST['id'] ?? 0), $cid]));
        if (!$f) { pod_fail('File tidak ditemukan.'); }
        $p = pod_path($f['stored_name']);
        if (is_file($p)) { @unlink($p); }
        dbQuery("DELETE FROM courier_pod WHERE id = ?", [(int)$f['id']]);
        pod_ok(['files' => pod_list($cid)]);
    }

    pod_fail('Aksi tidak dikenal.');
} catch (Exception $e) {
    error_log('pod-api: ' . $e->getMessage());
    pod_fail('Terjadi kesalahan di server.', 500);
}

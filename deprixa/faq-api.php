<?php
// Aksi FAQ kantor. Semua admin dan pegawai yang login boleh membaca, menambah, dan mengubah.
// Hapus hanya oleh pembuatnya atau owner.
ob_start();
if (session_status() === PHP_SESSION_NONE) { session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>!empty($_SERVER['HTTPS']),'httponly'=>true,'samesite'=>'Lax']); ini_set('session.use_strict_mode', '1'); session_start(); }
require_once('database.php');
require_once('library.php');
require_once('catatan-lib.php');
requireAdmin(true);
header('Content-Type: application/json; charset=utf-8');
ob_clean();

function fq_fail($m, $code = 200) { http_response_code($code); echo json_encode(['success' => false, 'message' => $m]); exit; }
function fq_ok($extra = []) { echo json_encode(array_merge(['success' => true], $extra)); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { fq_fail('Metode tidak diizinkan.', 405); }
if (!sameOriginOk()) { fq_fail('Permintaan ditolak.', 403); }

try {
    faq_ensure_table();
    $me = (string)($_SESSION['user_name'] ?? '');
    $act = (string)($_POST['action'] ?? '');
    $row = function ($id) { return dbFetchAssoc(dbQuery("SELECT * FROM kb_faq WHERE id = ?", [(int)$id])); };
    $canDelete = function ($r) use ($me) { return ali_is_owner() || strcasecmp((string)$r['created_by'], $me) === 0; };

    switch ($act) {
    case 'list': {
        $q = trim(kb_clean($_POST['q'] ?? '', 80));
        $cat = kb_clean($_POST['category'] ?? '', 60);
        $where = '1=1'; $p = [];
        if ($cat !== '') { $where .= ' AND category = ?'; $p[] = $cat; }
        foreach (preg_split('/\s+/', $q, -1, PREG_SPLIT_NO_EMPTY) as $w) {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $w) . '%';
            $where .= ' AND (question LIKE ? OR answer LIKE ? OR category LIKE ? OR source_title LIKE ?)';
            array_push($p, $like, $like, $like, $like);
        }
        $items = []; $ids = [];
        $st = dbQuery("SELECT * FROM kb_faq WHERE $where ORDER BY updated_at DESC, id DESC LIMIT 300", $p);
        while ($r = dbFetchAssoc($st)) { $r['id'] = (int)$r['id']; $r['files'] = []; $r['can_delete'] = $canDelete($r); $items[$r['id']] = $r; $ids[] = $r['id']; }
        if ($ids) {
            $st = dbQuery("SELECT id, card_id, orig_name, mime, size FROM kb_files WHERE scope = 'faq' AND card_id IN (" . implode(',', $ids) . ") ORDER BY id");
            while ($f = dbFetchAssoc($st)) {
                $items[(int)$f['card_id']]['files'][] = ['id' => (int)$f['id'], 'name' => $f['orig_name'], 'size' => (int)$f['size'], 'image' => kb_is_image($f['mime'])];
            }
        }
        $total = (int)(dbFetchAssoc(dbQuery("SELECT COUNT(*) AS n FROM kb_faq"))['n'] ?? 0);
        fq_ok(['items' => array_values($items), 'categories' => faq_categories(), 'total' => $total]);
    }

    case 'save': {
        $id = (int)($_POST['id'] ?? 0);
        $q = kb_clean($_POST['question'] ?? '', 250);
        if ($q === '') { fq_fail('Judul / pertanyaan wajib diisi.'); }
        $ans = kb_clean($_POST['answer'] ?? '', 20000);
        $cat = kb_clean($_POST['category'] ?? '', 60); if ($cat === '') { $cat = 'Umum'; }
        $now = kb_now();
        if ($id > 0) {
            if (!$row($id)) { fq_fail('FAQ tidak ditemukan.'); }
            dbQuery("UPDATE kb_faq SET question = ?, answer = ?, category = ?, updated_by = ?, updated_at = ? WHERE id = ?", [$q, $ans, $cat, $me, $now, $id]);
        } else {
            dbQuery("INSERT INTO kb_faq (question, answer, category, created_by, updated_by, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)", [$q, $ans, $cat, $me, $me, $now, $now]);
            global $dbConn; $id = (int)$dbConn->lastInsertId();
        }
        fq_ok(['id' => $id]);
    }

    case 'delete': {
        $r = $row($_POST['id'] ?? 0);
        if (!$r) { fq_fail('FAQ tidak ditemukan.'); }
        if (!$canDelete($r)) { fq_fail('Hanya pembuatnya atau owner yang boleh menghapus.'); }
        faq_remove_files((int)$r['id']);
        dbQuery("DELETE FROM kb_faq WHERE id = ?", [(int)$r['id']]);
        fq_ok();
    }

    case 'file_upload': {
        $id = (int)($_POST['faq_id'] ?? 0);
        if (!$row($id)) { fq_fail('FAQ tidak ditemukan.'); }
        $c = dbFetchAssoc(dbQuery("SELECT COUNT(*) AS c FROM kb_files WHERE scope = 'faq' AND card_id = ?", [$id]));
        if ((int)($c['c'] ?? 0) >= FAQ_MAX_FILES) { fq_fail('Maksimal ' . FAQ_MAX_FILES . ' lampiran per FAQ.'); }
        $up = kb_store_upload($_FILES['file'] ?? null);
        if (!is_array($up)) { fq_fail($up); }
        dbQuery("INSERT INTO kb_files (card_id, scope, owner, orig_name, stored_name, mime, size, created_by, created_at) VALUES (?, 'faq', '', ?, ?, ?, ?, ?, ?)",
            [$id, $up[0], $up[1], $up[2], $up[3], $me, kb_now()]);
        dbQuery("UPDATE kb_faq SET updated_by = ?, updated_at = ? WHERE id = ?", [$me, kb_now(), $id]);
        fq_ok();
    }

    case 'file_delete': {
        $f = dbFetchAssoc(dbQuery("SELECT id, card_id FROM kb_files WHERE id = ? AND scope = 'faq'", [(int)($_POST['id'] ?? 0)]));
        if (!$f) { fq_fail('Lampiran tidak ditemukan.'); }
        faq_remove_files((int)$f['card_id'], (int)$f['id']);
        fq_ok();
    }

    default:
        fq_fail('Aksi tidak dikenal.');
    }
} catch (Exception $e) {
    error_log('faq-api: ' . $e->getMessage());
    fq_fail('Terjadi kesalahan di server.', 500);
}

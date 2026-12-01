<?php
// Kirim foto surat jalan. Boleh dibuka admin yang login, atau customer portal pemilik pengiriman itu.
require_once __DIR__ . '/portal-lib.php';
require_once __DIR__ . '/pod-lib.php';
pod_ensure_table();
$r = dbFetchAssoc(dbQuery("SELECT p.*, c.customer_id FROM courier_pod p JOIN courier c ON c.cid = p.cid WHERE p.id = ?", [(int)($_GET['id'] ?? 0)]));
$allowed = false;
if ($r) {
    if (isUser()) { $allowed = true; }
    else { $u = pt_user(); $allowed = $u && (int)$u['customer_id'] > 0 && (int)$u['customer_id'] === (int)$r['customer_id'] && (int)$u['must_change'] === 0; }
}
if (!$allowed) { http_response_code(404); exit('Tidak ditemukan.'); }
$path = pod_path($r['stored_name']);
if (!is_file($path)) { http_response_code(404); exit('File sudah dihapus.'); }
$inline = isset($_GET['v']) && kb_is_image($r['mime']);
$name = preg_replace('/[^A-Za-z0-9._ -]/', '_', (string)$r['orig_name']);
while (ob_get_level()) { ob_end_clean(); }
header('Content-Type: ' . $r['mime']);
header('Content-Length: ' . filesize($path));
header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $name . '"');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; sandbox");
header('Cache-Control: private, max-age=300');
readfile($path);

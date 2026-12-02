<?php
// Simpan / tes / hapus link kapal untuk satu pengiriman. Hanya admin.
ob_start();
if (session_status() === PHP_SESSION_NONE) { session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>!empty($_SERVER['HTTPS']),'httponly'=>true,'samesite'=>'Lax']); ini_set('session.use_strict_mode', '1'); session_start(); }
require_once('database.php');
require_once('library.php');
require_once('vessel-lib.php');
requireAdmin(true);
header('Content-Type: application/json; charset=utf-8');
ob_clean();
function vs_fail($m, $c = 200) { http_response_code($c); echo json_encode(['success' => false, 'message' => $m]); exit; }
function vs_ok($x = []) { echo json_encode(array_merge(['success' => true], $x), JSON_UNESCAPED_UNICODE); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { vs_fail('Metode tidak diizinkan.', 405); }
if (!sameOriginOk()) { vs_fail('Permintaan ditolak.', 403); }
try {
    vs_ensure_table();
    $cid = (int)($_POST['cid'] ?? 0);
    if (!dbFetchAssoc(dbQuery("SELECT cid FROM courier WHERE cid = ?", [$cid]))) { vs_fail('Pengiriman tidak ditemukan.'); }
    $act = (string)($_POST['action'] ?? '');
    $me = (string)($_SESSION['user_name'] ?? '');
    $view = function ($v) { return $v ? ['data' => $v['data'], 'fetched' => $v['fetched_at'], 'ago' => vs_ago($v['fetched_at']), 'error' => $v['error'], 'url' => $v['url'], 'mmsi' => $v['mmsi'], 'imo' => $v['imo'], 'arrived_at' => $v['arrived_at'], 'arrived_port' => $v['arrived_port'], 'dest' => $v['dest']] : null; };

    if ($act === 'get') { vs_ok(['vessel' => $view(vs_row($cid) ? vs_get($cid) : null)]); }

    if ($act === 'save') {
        $p = vs_parse_input($_POST['input'] ?? '');
        if ($p['url'] === '' && $p['mmsi'] === '' && $p['imo'] === '') { vs_fail('Link tidak dikenali. Tempel link MyShipTracking, VesselFinder, atau MarineTraffic, atau nomor MMSI (9 digit) / IMO (7 digit).'); }
        if ($p['mmsi'] === '' && $p['imo'] === '' && stripos($p['url'], '/vessels/') === false) { vs_fail('Nomor MMSI/IMO tidak ditemukan di link ini. Buka halaman detail kapal (bukan peta), lalu salin link-nya, atau tempel nomor MMSI langsung.'); }
        list($d, $src, $err, $debug) = vs_fetch_now($p);
        $now = date('Y-m-d H:i:s');
        dbQuery("DELETE FROM courier_vessel WHERE cid = ?", [$cid]);
        dbQuery("INSERT INTO courier_vessel (cid, url, mmsi, imo, data, fetched_at, tried_at, error, updated_by, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
            [$cid, $p['url'], $p['mmsi'], $p['imo'], $d ? json_encode($d, JSON_UNESCAPED_UNICODE) : null, $d ? $now : null, $now, $d ? '' : mb_substr($err, 0, 250), $me, $now]);
        if ($d) {
            $c = dbFetchAssoc(dbQuery("SELECT pickup_time FROM courier WHERE cid = ?", [$cid]));
            $arr = vs_arrival($d, (string)($c['pickup_time'] ?? ''));
            if ($arr) { dbQuery("UPDATE courier_vessel SET arrived_at = ?, arrived_port = ? WHERE cid = ?", [mb_substr($arr['ata'], 0, 30), mb_substr($arr['port'], 0, 80), $cid]); }
        }
        vs_ok(['vessel' => $view(vs_get($cid)), 'read' => (bool)$d, 'message' => $d ? '' : $err, 'debug' => $debug]);
    }

    if ($act === 'refresh') {
        if (!vs_row($cid)) { vs_fail('Belum ada link kapal.'); }
        $v = vs_get($cid, true);
        vs_ok(['vessel' => $view($v), 'read' => $v['error'] === '', 'message' => $v['error']]);
    }

    if ($act === 'resume') {
        // status "tiba" salah terdeteksi: pantau lagi
        dbQuery("UPDATE courier_vessel SET arrived_at = NULL, arrived_port = '' WHERE cid = ?", [$cid]);
        $v = vs_get($cid, true);
        vs_ok(['vessel' => $view($v)]);
    }

    if ($act === 'remove') { dbQuery("DELETE FROM courier_vessel WHERE cid = ?", [$cid]); vs_ok(); }

    vs_fail('Aksi tidak dikenal.');
} catch (Exception $e) {
    error_log('vessel-api: ' . $e->getMessage());
    vs_fail('Terjadi kesalahan di server.', 500);
}

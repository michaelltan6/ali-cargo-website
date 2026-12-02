<?php
// Posisi kapal untuk pengiriman laut.
// Admin menempelkan link kapal (MyShipTracking / VesselFinder / MarineTraffic) atau nomor MMSI / IMO.
// Server membaca halaman publik kapal itu, mengambil data penting, dan menyimpannya (cache).
// Halaman tracking kita menampilkan data itu dengan tampilan sendiri, tanpa embed.

define('VS_TTL', 2 * 3600);        // data dianggap segar 2 jam
define('VS_RETRY_FAIL', 1800);     // setelah gagal, coba lagi paling cepat 30 menit
define('VS_HOSTS', 'myshiptracking.com,vesselfinder.com,marinetraffic.com');

function vs_ensure_table() {
    global $dbConn;
    static $done = false;
    if ($done) { return; }
    $done = true;
    $dbConn->exec("CREATE TABLE IF NOT EXISTS courier_vessel (
        cid INT NOT NULL PRIMARY KEY, url VARCHAR(500) NOT NULL DEFAULT '', mmsi VARCHAR(12) NOT NULL DEFAULT '', imo VARCHAR(10) NOT NULL DEFAULT '',
        data TEXT, fetched_at VARCHAR(19) DEFAULT NULL, tried_at VARCHAR(19) DEFAULT NULL, error VARCHAR(250) NOT NULL DEFAULT '',
        updated_by VARCHAR(100) NOT NULL DEFAULT '', updated_at VARCHAR(19) NOT NULL DEFAULT '')");
    foreach (["arrived_at VARCHAR(30) DEFAULT NULL", "arrived_port VARCHAR(80) NOT NULL DEFAULT ''"] as $col) {
        try { $dbConn->exec("ALTER TABLE courier_vessel ADD COLUMN $col"); } catch (Exception $e) { /* sudah ada */ }
    }
}

// ---- deteksi kapal sudah tiba di kota tujuan pengiriman ----
// Kode pelabuhan (UN/LOCODE) dan nama pelabuhan yang melayani kota tujuan.
function vs_port_alias() {
    return [
        'JAKARTA' => ['IDJKT', 'TANJUNG PRIOK', 'TG PRIOK'], 'SURABAYA' => ['IDSUB', 'TANJUNG PERAK', 'TG PERAK'], 'SEMARANG' => ['IDSRG', 'TANJUNG EMAS'],
        'MEDAN' => ['IDBLW', 'BELAWAN'], 'MAKASSAR' => ['IDMAK', 'UJUNG PANDANG', 'SOEKARNO HATTA'], 'BALIKPAPAN' => ['IDBPN', 'SEMAYANG', 'KARIANGAU'],
        'SAMARINDA' => ['IDSRI', 'PALARAN'], 'BANJARMASIN' => ['IDBDJ', 'TRISAKTI'], 'PONTIANAK' => ['IDPNK', 'DWIKORA', 'KIJING'],
        'MANADO' => ['IDMDC', 'IDBIT', 'BITUNG'], 'BITUNG' => ['IDBIT'], 'PALU' => ['IDPLW', 'PANTOLOAN'], 'KENDARI' => ['IDKDI', 'BUNGKUTOKO'],
        'AMBON' => ['IDAMQ', 'YOS SUDARSO'], 'TERNATE' => ['IDTTE', 'AHMAD YANI'], 'SORONG' => ['IDSOQ'], 'JAYAPURA' => ['IDDJJ'],
        'MERAUKE' => ['IDMKQ'], 'TIMIKA' => ['IDTIM', 'AMAMAPARE', 'POMAKO'], 'MANOKWARI' => ['IDMKW'], 'BIAK' => ['IDBIK'],
        'KUPANG' => ['IDKOE', 'TENAU'], 'ENDE' => ['IDENE'], 'MAUMERE' => ['IDMOF', 'LORENS SAY'], 'BIMA' => ['IDBMU'], 'SUMBAWA' => ['IDSWQ', 'BADAS'],
        'MATARAM' => ['IDAMI', 'LEMBAR'], 'DENPASAR' => ['IDBOA', 'BENOA'], 'TARAKAN' => ['IDTRK', 'MALUNDUNG'], 'BERAU' => ['IDBEJ', 'TANJUNG REDEB'],
        'SAMPIT' => ['IDSMQ'], 'PANGKALAN BUN' => ['IDPKN', 'KUMAI'], 'KETAPANG' => ['IDKTG'], 'BATAM' => ['IDBTH', 'BATU AMPAR'],
        'PANGKAL PINANG' => ['IDPGK', 'PANGKAL BALAM'], 'BELITUNG' => ['IDTJQ', 'TANJUNG PANDAN'], 'PADANG' => ['IDPDG', 'TELUK BAYUR'],
        'PALEMBANG' => ['IDPLM', 'BOOM BARU'], 'PEKANBARU' => ['IDPKU', 'IDDUM', 'DUMAI'], 'DUMAI' => ['IDDUM'], 'GORONTALO' => ['IDGTO'],
        'LUWUK' => ['IDLUW'], 'TOLITOLI' => ['IDTLI'], 'BAU BAU' => ['IDBUW', 'BAUBAU'], 'TUAL' => ['IDTUA'], 'SAUMLAKI' => ['IDSXK'], 'NABIRE' => ['IDNBX'],
        'FAKFAK' => ['IDFKQ', 'FAK FAK'], 'SERUI' => ['IDZRI'], 'LABUAN BAJO' => ['IDLBJ'], 'WAINGAPU' => ['IDWGP'], 'TANJUNG PINANG' => ['IDTNJ', 'SRI BINTAN'],
    ];
}
function vs_norm($t) { return trim(preg_replace('/\s+/', ' ', preg_replace('/[^A-Z0-9 ]/', ' ', strtoupper((string)$t)))); }

// Apakah teks pelabuhan dari AIS sama dengan kota tujuan kita?
function vs_port_match($portText, $destCity) {
    $p = vs_norm($portText); $c = vs_norm($destCity);
    if ($p === '' || $c === '') { return false; }
    $c = trim(preg_replace('/^(KOTA|KAB|KABUPATEN)\s+/', '', $c));
    $pc = str_replace(' ', '', $p);
    if (strpos($p, $c) !== false || (strlen($p) >= 4 && strpos($c, $p) !== false)) { return true; }
    foreach (vs_port_alias() as $city => $aliases) {
        if (strpos($c, $city) === false) { continue; }
        foreach ($aliases as $a) {
            $an = vs_norm($a);
            if (strpos($p, $an) !== false || strpos($pc, str_replace(' ', '', $an)) !== false) { return true; }
        }
    }
    return false;
}

// Kapal dianggap tiba kalau pelabuhan saat ini = kota tujuan, atau status sandar/labuh dengan tujuan AIS = kota tujuan.
function vs_arrival($d, $destCity) {
    $docked = preg_match('/moored|at anchor|anchored|in port|berth|sandar|labuh/i', (string)($d['status'] ?? '')) || !empty($d['current_port']);
    $port = '';
    if (!empty($d['current_port']) && vs_port_match($d['current_port'], $destCity)) { $port = $d['current_port']; }
    elseif ($docked && !empty($d['destination']) && vs_port_match($d['destination'], $destCity) && preg_match('/moored|at anchor|anchored|in port|berth/i', (string)($d['status'] ?? ''))) { $port = $d['destination']; }
    if ($port === '') { return null; }
    $ata = $d['ata'] ?? ($d['updated'] ?? '');
    if (preg_match('/^ID ?[A-Z]{3}$/', vs_norm($port))) { $port = ucwords(strtolower(trim($destCity))); }
    if ($ata === '') { $ata = (new DateTime('now', new DateTimeZone('Asia/Jakarta')))->format('Y-m-d H:i') . ' WIB'; }
    return ['port' => $port, 'ata' => $ata];
}

// Ambil MMSI / IMO dari link atau angka yang ditempel admin.
function vs_parse_input($in) {
    $in = trim((string)$in);
    $out = ['url' => '', 'mmsi' => '', 'imo' => '', 'host' => ''];
    if ($in === '') { return $out; }
    if (preg_match('/^\d{9}$/', $in)) { $out['mmsi'] = $in; return $out; }
    if (preg_match('/^(?:IMO\s*)?(\d{7})$/i', $in, $m)) { $out['imo'] = $m[1]; return $out; }
    if (!preg_match('#^https?://#i', $in)) { $in = 'https://' . $in; }
    $p = parse_url($in);
    $host = strtolower(preg_replace('/^www\./', '', (string)($p['host'] ?? '')));
    if (!vs_host_ok($host)) { return $out; }
    $out['url'] = $in; $out['host'] = $host;
    $s = urldecode($in);
    if (preg_match('/mmsi[=:\-\/](\d{9})/i', $s, $m)) { $out['mmsi'] = $m[1]; }
    if (preg_match('/imo[=:\-\/](\d{7})\b/i', $s, $m)) { $out['imo'] = $m[1]; }
    if ($out['mmsi'] === '' && $out['imo'] === '' && preg_match('#/details/(\d{7}|\d{9})\b#', $s, $m)) {
        $out[strlen($m[1]) === 9 ? 'mmsi' : 'imo'] = $m[1];
    }
    return $out;
}
function vs_host_ok($host) {
    $host = strtolower(preg_replace('/^www\./', '', (string)$host));
    foreach (explode(',', VS_HOSTS) as $h) { if ($host === $h || substr($host, -strlen('.' . $h)) === '.' . $h) { return true; } }
    return false;
}

// Halaman yang dicoba, berurutan. Halaman peta (?mmsi=) dilewati karena isinya dimuat JavaScript.
function vs_candidates($v) {
    $c = [];
    if ($v['url'] !== '' && $v['host'] !== 'marinetraffic.com' && stripos($v['url'], '/vessels/') !== false) { $c[] = $v['url']; }
    if ($v['mmsi'] !== '') { $c[] = 'https://www.myshiptracking.com/vessels/mmsi-' . $v['mmsi'] . ($v['imo'] !== '' ? '-imo-' . $v['imo'] : ''); }
    if ($v['imo'] !== '') { $c[] = 'https://www.vesselfinder.com/vessels/details/' . $v['imo']; }
    if ($v['mmsi'] !== '') { $c[] = 'https://www.vesselfinder.com/vessels/details/' . $v['mmsi']; }
    return array_values(array_unique($c));
}

function vs_http_get($url, &$err) {
    $err = '';
    if (!function_exists('curl_init')) { $err = 'cURL tidak tersedia di server.'; return ''; }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3,
        CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 9, CURLOPT_ENCODING => '',
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0 Safari/537.36',
        CURLOPT_HTTPHEADER => ['Accept: text/html,application/xhtml+xml', 'Accept-Language: en-US,en;q=0.8'],
    ]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $final = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
    if ($body === false) { $err = 'Gagal terhubung: ' . curl_error($ch); }
    elseif ($code >= 400) { $err = 'Halaman membalas kode ' . $code . ($code == 403 || $code == 429 ? ' (kemungkinan diblokir sebagai bot)' : ''); $body = ''; }
    elseif (!vs_host_ok(parse_url($final, PHP_URL_HOST))) { $err = 'Dialihkan ke situs lain.'; $body = ''; }
    curl_close($ch);
    return (string)$body;
}

function vs_clean($t) {
    $t = html_entity_decode(strip_tags((string)$t), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $t = trim(preg_replace('/\s+/u', ' ', $t));
    return in_array(strtolower($t), ['', '-', '--', 'n/a', 'na', 'unknown', 'not available'], true) ? '' : $t;
}

// Ubah HTML jadi pasangan label => nilai. Membaca baris tabel, dt/dd, dan teks "Label: nilai" / label lalu nilai di baris berikutnya.
function vs_pairs($html) {
    $pairs = [];
    $h = preg_replace('#<(script|style|noscript|svg)\b[^>]*>.*?</\1>#is', ' ', $html);
    if (preg_match_all('#<tr\b[^>]*>(.*?)</tr>#is', $h, $rows)) {
        foreach ($rows[1] as $r) {
            if (preg_match_all('#<t[hd]\b[^>]*>(.*?)</t[hd]>#is', $r, $c) && count($c[1]) >= 2) {
                $k = vs_clean($c[1][0]); $v = vs_clean($c[1][1]);
                if ($k !== '' && $v !== '' && strlen($k) < 50) { $pairs[strtolower(rtrim($k, ':'))] = $v; }
            }
        }
    }
    if (preg_match_all('#<dt\b[^>]*>(.*?)</dt>\s*<dd\b[^>]*>(.*?)</dd>#is', $h, $m, PREG_SET_ORDER)) {
        foreach ($m as $x) { $k = vs_clean($x[1]); $v = vs_clean($x[2]); if ($k !== '' && $v !== '') { $pairs[strtolower(rtrim($k, ':'))] = $v; } }
    }
    // teks per baris
    $t = preg_replace('#<(br|/p|/div|/li|/h\d|/span|/td|/th|/tr|/dt|/dd|/label|/strong|/b)\b[^>]*>#i', "\n", $h);
    $lines = array_values(array_filter(array_map('vs_clean', explode("\n", strip_tags($t))), 'strlen'));
    $known = vs_label_words();
    for ($i = 0; $i < count($lines); $i++) {
        $ln = $lines[$i];
        if (preg_match('/^([A-Za-z][A-Za-z \/\.\(\)]{1,40}):\s*(.+)$/u', $ln, $m)) {
            $k = strtolower(trim($m[1])); if (!isset($pairs[$k])) { $pairs[$k] = trim($m[2]); }
            continue;
        }
        $k = strtolower(rtrim($ln, ':'));
        if (in_array($k, $known, true) && isset($lines[$i + 1]) && !in_array(strtolower(rtrim($lines[$i + 1], ':')), $known, true) && !isset($pairs[$k])) {
            $pairs[$k] = $lines[$i + 1];
        }
    }
    return $pairs;
}

function vs_label_map() {
    return [
        'name' => ['vessel name', 'ship name', 'name'],
        'mmsi' => ['mmsi'], 'imo' => ['imo', 'imo number', 'imo / mmsi'],
        'type' => ['ship type', 'vessel type', 'type', 'ais type'],
        'flag' => ['flag'],
        'status' => ['navigational status', 'navigation status', 'nav status', 'status'],
        'destination' => ['destination', 'reported destination'],
        'eta' => ['eta', 'reported eta', 'estimated time of arrival', 'predicted eta', 'eta (utc)'],
        'speed' => ['speed', 'speed (knots)', 'sog'],
        'course' => ['course', 'cog'],
        'course_speed' => ['course / speed', 'speed / course', 'course/speed', 'speed/course'],
        'lat' => ['latitude', 'lat'], 'lon' => ['longitude', 'lon', 'lng'],
        'position' => ['position', 'coordinates', 'latitude / longitude', 'lat / lon'],
        'current_port' => ['current port', 'port', 'in port'],
        'last_port' => ['last port', 'previous port', 'departure port', 'last port of call', 'from'],
        'ata' => ['ata', 'arrived', 'arrival', 'actual time of arrival', 'ata (utc)', 'arrival time'],
        'atd' => ['atd', 'departure', 'departed', 'actual time of departure', 'atd (utc)'],
        'updated' => ['position received', 'last position', 'last report', 'last update', 'last seen', 'received', 'position update'],
    ];
}
function vs_label_words() { $w = []; foreach (vs_label_map() as $ls) { $w = array_merge($w, $ls); } return $w; }

function vs_extract($html) {
    $d = [];
    $pairs = vs_pairs($html);
    foreach (vs_label_map() as $f => $labels) {
        foreach ($labels as $l) { if (isset($pairs[$l]) && $pairs[$l] !== '') { $d[$f] = mb_substr($pairs[$l], 0, 120); break; } }
    }
    if (preg_match('#<h1\b[^>]*>(.*?)</h1>#is', $html, $m) && ($t = vs_clean($m[1])) !== '') { $d['name'] = $d['name'] ?? $t; }
    if (empty($d['name']) && preg_match('#<meta[^>]+property=["\']og:title["\'][^>]+content=["\']([^"\']+)#i', $html, $m)) { $d['name'] = vs_clean(preg_replace('/\s*[-|].*$/', '', $m[1])); }
    if (preg_match('#<meta[^>]+name=["\']description["\'][^>]+content=["\']([^"\']{20,600})#i', $html, $m)) { $d['summary'] = vs_clean($m[1]); }
    if (!empty($d['course_speed']) && empty($d['speed'])) {
        if (preg_match('/([\d.]+)\s*kn/i', $d['course_speed'], $m)) { $d['speed'] = $m[1] . ' kn'; }
        if (preg_match('/([\d.]+)\s*°/u', $d['course_speed'], $m)) { $d['course'] = $m[1] . '°'; }
    }
    if (empty($d['position']) && !empty($d['lat']) && !empty($d['lon'])) { $d['position'] = $d['lat'] . ', ' . $d['lon']; }
    unset($d['lat'], $d['lon'], $d['course_speed']);
    if (!empty($d['name'])) { $d['name'] = preg_replace('/^(vessel|ship)\s*:\s*/i', '', $d['name']); }
    return [$d, $pairs];
}

// Data dianggap cukup kalau ada nama kapal dan minimal satu info perjalanan.
function vs_useful($d) {
    if (empty($d['name'])) { return false; }
    foreach (['destination', 'eta', 'position', 'speed', 'status', 'current_port', 'last_port', 'updated', 'summary'] as $k) { if (!empty($d[$k])) { return true; } }
    return false;
}

// Baca dari internet sekarang. Mengembalikan [data, sumber, error, debug].
function vs_fetch_now($v) {
    $errs = []; $debug = [];
    foreach (vs_candidates($v) as $url) {
        $html = vs_http_get($url, $e);
        if ($e !== '') { $errs[] = parse_url($url, PHP_URL_HOST) . ': ' . $e; continue; }
        list($d, $pairs) = vs_extract($html);
        $debug[] = ['url' => $url, 'bytes' => strlen($html), 'labels' => array_slice($pairs, 0, 40, true), 'data' => $d];
        if (vs_useful($d)) {
            $host = strtolower(preg_replace('/^www\./', '', parse_url($url, PHP_URL_HOST)));
            $d['source'] = $host === 'vesselfinder.com' ? 'VesselFinder' : 'MyShipTracking';
            $d['source_url'] = $url;
            return [$d, $url, '', $debug];
        }
        $errs[] = parse_url($url, PHP_URL_HOST) . ': halaman terbuka tapi data kapal tidak terbaca';
    }
    if (!vs_candidates($v)) { $errs[] = 'Link tidak dikenali. Tempel link MyShipTracking, VesselFinder, atau nomor MMSI (9 digit) / IMO (7 digit).'; }
    return [null, '', implode(' · ', $errs), $debug];
}

function vs_row($cid) {
    vs_ensure_table();
    return dbFetchAssoc(dbQuery("SELECT * FROM courier_vessel WHERE cid = ?", [(int)$cid]));
}

// Data kapal untuk ditampilkan. Diperbarui otomatis kalau sudah lewat 2 jam.
function vs_get($cid, $force = false, $destCity = null) {
    $r = vs_row($cid);
    if (!$r) { return null; }
    if ($destCity === null) { $c = dbFetchAssoc(dbQuery("SELECT pickup_time FROM courier WHERE cid = ?", [(int)$cid])); $destCity = (string)($c['pickup_time'] ?? ''); }
    if (!empty($r['arrived_at'])) { $force = false; }
    $now = time();
    $stale = !$r['fetched_at'] || $now - strtotime($r['fetched_at']) > VS_TTL;
    $cool = $r['tried_at'] && $now - strtotime($r['tried_at']) < VS_RETRY_FAIL;
    if (empty($r['arrived_at']) && ($force || ($stale && !$cool))) {
        dbQuery("UPDATE courier_vessel SET tried_at = ? WHERE cid = ?", [date('Y-m-d H:i:s'), (int)$cid]);
        list($d, $src, $err) = vs_fetch_now(['url' => $r['url'], 'mmsi' => $r['mmsi'], 'imo' => $r['imo'], 'host' => strtolower(preg_replace('/^www\./', '', (string)parse_url($r['url'], PHP_URL_HOST)))]);
        if ($d) {
            dbQuery("UPDATE courier_vessel SET data = ?, fetched_at = ?, error = '' WHERE cid = ?", [json_encode($d, JSON_UNESCAPED_UNICODE), date('Y-m-d H:i:s'), (int)$cid]);
            // kapal sudah tiba di kota tujuan: berhenti memantau
            $arr = vs_arrival($d, $destCity);
            if ($arr) { dbQuery("UPDATE courier_vessel SET arrived_at = ?, arrived_port = ? WHERE cid = ?", [mb_substr($arr['ata'], 0, 30), mb_substr($arr['port'], 0, 80), (int)$cid]); }
        } else {
            dbQuery("UPDATE courier_vessel SET error = ? WHERE cid = ?", [mb_substr($err, 0, 250), (int)$cid]);
        }
        $r = vs_row($cid);
    }
    $d = json_decode((string)$r['data'], true) ?: [];
    return ['data' => $d, 'fetched_at' => $r['fetched_at'], 'error' => $r['error'], 'url' => $r['url'], 'mmsi' => $r['mmsi'], 'imo' => $r['imo'],
        'arrived_at' => $r['arrived_at'] ?? null, 'arrived_port' => $r['arrived_port'] ?? '', 'dest' => $destCity];
}

function vs_ago($ts) {
    if (!$ts) { return ''; }
    $s = time() - strtotime($ts);
    if ($s < 3600) { return max(1, (int)floor($s / 60)) . ' menit lalu'; }
    if ($s < 86400) { return (int)floor($s / 3600) . ' jam lalu'; }
    return (int)floor($s / 86400) . ' hari lalu';
}

// Rapikan teks dari situs AIS (bahasa Inggris, UTC) jadi bahasa Indonesia, WIB.
function vs_nice($k, $v) {
    $v = trim((string)$v);
    if ($v === '') { return ''; }
    if ($k === 'status') {
        $m = ['under way' => 'Berlayar', 'underway' => 'Berlayar', 'moored' => 'Sandar', 'at anchor' => 'Berlabuh (jangkar)', 'anchored' => 'Berlabuh (jangkar)', 'not under command' => 'Tidak bermanuver', 'restricted manoeuvrability' => 'Manuver terbatas', 'aground' => 'Kandas'];
        foreach ($m as $en => $id) { if (stripos($v, $en) === 0) { return $id; } }
        return $v;
    }
    if ($k === 'port') { return preg_replace('/,\s*Indonesia$/i', '', $v); }
    if ($k === 'ago') {
        if (preg_match('/(\d+)\s*(min|minute|hour|day)s?\s*ago/i', $v, $m)) {
            $u = ['min' => 'menit', 'minute' => 'menit', 'hour' => 'jam', 'day' => 'hari'][strtolower($m[2])];
            return $m[1] . ' ' . $u . ' lalu';
        }
        return $v;
    }
    if ($k === 'time') {
        $v = trim(preg_replace('/\(.*?\)/', '', $v));
        $utc = stripos($v, 'UTC') !== false;
        $raw = trim(str_ireplace('UTC', '', $v));
        if (!preg_match('/\d{4}/', $raw)) { $raw .= ' ' . date('Y'); $raw = preg_replace('/^(\w+ \d+),\s*(\d{1,2}:\d{2}) (\d{4})$/', '$1 $3 $2', $raw); }
        try {
            $dt = new DateTime($raw, new DateTimeZone('UTC'));
            if ($utc) { $dt->setTimezone(new DateTimeZone('Asia/Jakarta')); }
            $b = ['', 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
            return (int)$dt->format('j') . ' ' . $b[(int)$dt->format('n')] . ', ' . $dt->format('H:i') . ($utc ? ' WIB' : '');
        } catch (Throwable $e) { return $v; }
    }
    return $v;
}

// Kartu tampilan untuk halaman publik dan portal. $h = fungsi escape.
function vs_card_html($v, $h, $cls = 'vs') {
    if (!$v || empty($v['data']['name'])) { return ''; }
    $d = $v['data'];
    $rows = [
        'Status' => vs_nice('status', $d['status'] ?? ''), 'Tujuan' => vs_nice('port', $d['destination'] ?? ''), 'ETA kapal' => vs_nice('time', $d['eta'] ?? ''),
        'Pelabuhan saat ini' => vs_nice('port', $d['current_port'] ?? ''), 'Pelabuhan terakhir' => vs_nice('port', $d['last_port'] ?? ''), 'Berangkat' => vs_nice('time', $d['atd'] ?? ''),
        'Kecepatan' => trim(($d['speed'] ?? '') . (!empty($d['course']) ? ' · arah ' . $d['course'] : '')), 'Posisi' => $d['position'] ?? '',
        'Posisi dilaporkan' => vs_nice('ago', $d['updated'] ?? ''),
    ];
    $o = '<div class="' . $cls . '"><div class="' . $cls . '-head"><div><span class="' . $cls . '-lbl">Kapal</span><b>' . $h($d['name']) . '</b>';
    $meta = array_filter([$d['type'] ?? '', !empty($d['flag']) ? 'Bendera ' . $d['flag'] : '', !empty($v['mmsi']) ? 'MMSI ' . $v['mmsi'] : (!empty($d['mmsi']) ? 'MMSI ' . $d['mmsi'] : '')]);
    if ($meta) { $o .= '<small>' . $h(implode(' · ', $meta)) . '</small>'; }
    $o .= '</div></div>';
    if (!empty($v['arrived_at'])) {
        $o .= '<div class="' . $cls . '-arr"><b>&#10003; Kapal sudah tiba di ' . $h($v['arrived_port'] ?: $v['dest']) . '</b><span>ATA: ' . $h($v['arrived_at']) . '</span></div>';
        $o .= '</div>';
        return $o;
    }
    $o .= '<div class="' . $cls . '-grid">';
    $any = false;
    foreach ($rows as $k => $val) { if (trim((string)$val) !== '') { $any = true; $o .= '<div><span class="' . $cls . '-lbl">' . $h($k) . '</span><b>' . $h($val) . '</b></div>'; } }
    $o .= '</div>';
    if (!$any && !empty($d['summary'])) { $o .= '<p class="' . $cls . '-sum">' . $h($d['summary']) . '</p>'; }
    $o .= '</div>';
    return $o;
}

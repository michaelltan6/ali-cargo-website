<?php
// Progress perjalanan berdasarkan tanggal berangkat (ETD) dan estimasi tiba (ETA).
// Dipakai di halaman tracking publik dan Portal Customer.

function tp_day($v) {
    $v = trim((string)$v);
    if ($v === '' || strpos($v, '0000') === 0) { return null; }
    $t = strtotime(substr($v, 0, 10));
    return $t ?: null;
}

// Mengembalikan null kalau ETD/ETA belum lengkap. $arrived = kapal sudah tiba (opsional).
function trip_progress($etd, $eta, $delivered, $deliveredDate = '', $arrived = false) {
    $s = tp_day($etd); $e = tp_day($eta);
    if (!$s || !$e) { return null; }
    if ($e < $s) { $e = $s; }
    $today = strtotime((new DateTime('now', new DateTimeZone('Asia/Jakarta')))->format('Y-m-d'));
    $total = max(1, (int)round(($e - $s) / 86400));
    $dayN = (int)floor(($today - $s) / 86400);   // 0 = hari berangkat
    $out = ['etd' => $s, 'eta' => $e, 'total' => $total];
    if ($delivered) {
        $d = tp_day($deliveredDate);
        $late = $d ? (int)round(($d - $e) / 86400) : 0;
        return $out + ['pct' => 100, 'state' => 'done', 'label' => 'Sudah diterima',
            'sub' => $d ? ($late > 0 ? 'Tiba ' . $late . ' hari setelah ETA' : ($late < 0 ? 'Tiba ' . abs($late) . ' hari lebih cepat dari ETA' : 'Tiba tepat sesuai ETA')) : ''];
    }
    if ($today < $s) {
        $n = (int)round(($s - $today) / 86400);
        return $out + ['pct' => 0, 'state' => 'wait', 'label' => 'Menunggu keberangkatan', 'sub' => $n === 1 ? 'Berangkat besok' : 'Berangkat ' . $n . ' hari lagi'];
    }
    if ($today > $e) {
        $n = (int)round(($today - $e) / 86400);
        return $out + ['pct' => 100, 'state' => 'late', 'label' => $arrived ? 'Kapal sudah tiba, menunggu bongkar dan antar' : 'Melewati ETA ' . $n . ' hari',
            'sub' => $arrived ? '' : 'Tim kami sedang memantau. Riwayat di bawah diperbarui saat ada perkembangan.'];
    }
    $left = (int)round(($e - $today) / 86400);
    $pct = (int)round(min(100, max(0, ($today - $s) / ($e - $s ?: 1) * 100)));
    if ($arrived) { $pct = max($pct, 90); }
    return $out + ['pct' => $pct, 'state' => 'go',
        'label' => $arrived ? 'Kapal sudah tiba di pelabuhan tujuan' : ($left === 0 ? 'Estimasi tiba hari ini' : 'Dalam perjalanan, hari ke-' . ($dayN + 1) . ' dari ' . ($total + 1)),
        'sub' => $arrived ? 'Menunggu bongkar muat dan pengantaran ke penerima' : ($left === 0 ? '' : 'Sisa sekitar ' . $left . ' hari menuju ETA')];
}

function tp_date($t) {
    $b = ['', 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
    return date('j', $t) . ' ' . $b[(int)date('n', $t)] . ' ' . date('Y', $t);
}

// HTML bar. $p dari trip_progress, $h fungsi escape, $c awalan kelas CSS.
function trip_progress_html($p, $h, $c = 'tp', $from = '', $to = '') {
    if (!$p) { return ''; }
    return '<div class="' . $c . ' ' . $c . '-' . $p['state'] . '">'
        . '<div class="' . $c . '-top"><b>' . $h($p['label']) . '</b><span>' . (int)$p['pct'] . '%</span></div>'
        . '<div class="' . $c . '-bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' . (int)$p['pct'] . '"><i style="width:' . (int)$p['pct'] . '%"></i></div>'
        . '<div class="' . $c . '-ends"><div><small>Berangkat' . ($from !== '' ? ' · ' . $h($from) : '') . '</small>' . $h(tp_date($p['etd'])) . '</div>'
        . '<div><small>ETA' . ($to !== '' ? ' · ' . $h($to) : '') . '</small>' . $h(tp_date($p['eta'])) . '</div></div>'
        . ($p['sub'] !== '' ? '<p class="' . $c . '-sub">' . $h($p['sub']) . '</p>' : '')
        . '</div>';
}

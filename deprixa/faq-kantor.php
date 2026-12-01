<?php
// FAQ kantor: kumpulan detail penting yang sering dipakai ulang. Bisa diisi manual atau dari kartu Catatan.
require_once __DIR__ . '/report-lib.php';
require_once __DIR__ . '/catatan-lib.php';
rp_boot(false);
faq_ensure_table();
rp_start('FAQ Kantor', 'book', 'Catatan penting yang perlu diingat bersama');
?>
<div class="fq-top">
    <input type="search" id="fq-q" class="fq-search" placeholder="Cari: rute, vendor, harga, prosedur, nomor kontak...">
    <button type="button" class="kb-btn kb-btn-main" id="fq-add">+ Tambah FAQ</button>
</div>
<div class="fq-cats" id="fq-cats"></div>
<p class="kb-hint" id="fq-info"></p>
<div id="fq-list" class="fq-list"></div>

<div class="kb-modal" id="fq-modal" style="display:none">
    <div class="kb-modal-box">
        <h4 id="fq-h">FAQ</h4>
        <label>Judul / pertanyaan</label>
        <input type="text" id="fq-question" maxlength="250" placeholder="Contoh: Prosedur kirim barang ke Kalimantan via kapal">
        <label>Kategori</label>
        <input type="text" id="fq-category" maxlength="60" list="fq-catlist" placeholder="Contoh: Vendor, Rute, Prosedur, Harga">
        <datalist id="fq-catlist"></datalist>
        <label>Isi / jawaban</label>
        <textarea id="fq-answer" rows="9" maxlength="20000" placeholder="Tulis detail penting: langkah, nomor kontak, syarat, link..."></textarea>
        <label>Lampiran <span class="kb-sub">(maks 10 file, 5 MB per file)</span></label>
        <div id="fq-files" class="kb-files"></div>
        <input type="file" id="fq-file" multiple accept=".jpg,.jpeg,.png,.webp,.pdf,.xlsx,.docx,.csv,.txt,image/*">
        <div class="kb-modal-btns">
            <button type="button" class="kb-btn kb-danger" id="fq-del">Hapus</button>
            <span class="kb-spacer"></span>
            <button type="button" class="kb-btn" id="fq-cancel">Batal</button>
            <button type="button" class="kb-btn kb-btn-main" id="fq-save">Simpan</button>
        </div>
    </div>
</div>
<div class="kb-lb" id="kb-lb" style="display:none"><img id="kb-lb-img" alt=""></div>
<?php
$js = <<<'JS'
var FQ = { items: [], cats: [], cat: '', edit: null, pending: [], open: {} };
function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
function fmtSize(b) { return b >= 1048576 ? (b / 1048576).toFixed(1).replace('.', ',') + ' MB' : Math.max(1, Math.round(b / 1024)) + ' KB'; }
function fmtDate(s) { if (!s) { return ''; } var d = new Date(String(s).replace(' ', 'T')); return d.toLocaleDateString('id-ID', { day: 'numeric', month: 'short', year: 'numeric' }); }
// Teks aman: escape dulu, lalu link http(s) dijadikan bisa diklik
function rich(s) { return esc(s).replace(/(https?:\/\/[^\s<]+)/g, '<a href="$1" target="_blank" rel="noopener noreferrer">$1</a>'); }
function api(data, ok, isForm) {
    var body, headers = {};
    if (isForm) { body = data; } else { body = new URLSearchParams(data).toString(); headers['Content-Type'] = 'application/x-www-form-urlencoded'; }
    return fetch('faq-api.php', { method: 'POST', credentials: 'same-origin', headers: headers, body: body })
        .then(function (r) { return r.json(); })
        .then(function (res) { if (res && res.success) { if (ok) { ok(res); } } else { rpNotify({ icon: 'error', title: 'Gagal', text: res ? res.message : 'Tidak ada respons' }); } return res; })
        .catch(function () { rpNotify({ icon: 'error', title: 'Gagal menghubungi server' }); });
}
var timer = null;
function load() {
    api({ action: 'list', q: $('#fq-q').val(), category: FQ.cat }, function (res) { FQ.items = res.items; FQ.cats = res.categories; FQ.total = res.total; render(); });
}
function render() {
    var c = '<button type="button" class="fq-chip' + (FQ.cat === '' ? ' on' : '') + '" data-cat="">Semua <span>' + FQ.total + '</span></button>';
    FQ.cats.forEach(function (x) { c += '<button type="button" class="fq-chip' + (FQ.cat === x.name ? ' on' : '') + '" data-cat="' + esc(x.name) + '">' + esc(x.name) + ' <span>' + x.n + '</span></button>'; });
    $('#fq-cats').html(c);
    $('#fq-catlist').html(FQ.cats.map(function (x) { return '<option value="' + esc(x.name) + '">'; }).join(''));
    var q = $.trim($('#fq-q').val());
    $('#fq-info').text(q || FQ.cat ? FQ.items.length + ' hasil' : (FQ.total ? 'Klik judul untuk membuka isinya.' : ''));
    if (!FQ.items.length) {
        $('#fq-list').html('<div class="kb-empty">' + (FQ.total ? 'Tidak ada yang cocok.' : 'Belum ada FAQ. Klik "+ Tambah FAQ", atau buka kartu di Catatan lalu pilih "Simpan ke FAQ".') + '</div>');
        return;
    }
    var h = '';
    FQ.items.forEach(function (it) {
        var pics = it.files.filter(function (f) { return f.image; }), docs = it.files.filter(function (f) { return !f.image; });
        h += '<article class="fq-item' + (FQ.open[it.id] ? ' open' : '') + '" data-id="' + it.id + '">' +
            '<button type="button" class="fq-q"><span class="fq-cat">' + esc(it.category) + '</span><b>' + esc(it.question) + '</b>' +
            (it.files.length ? '<span class="fq-clip">&#128206; ' + it.files.length + '</span>' : '') + '<span class="fq-arrow">&#9662;</span></button>' +
            '<div class="fq-a">' + (it.answer ? '<div class="fq-text">' + rich(it.answer) + '</div>' : '<p class="kb-sub">Belum ada isi.</p>');
        if (pics.length) {
            h += '<div class="kb-gallery">';
            pics.forEach(function (f) { h += '<figure class="kb-g"><img loading="lazy" alt="" data-big="catatan-file.php?id=' + f.id + '&v=1" src="catatan-file.php?id=' + f.id + '&v=1"><figcaption>' + esc(f.name) + '</figcaption></figure>'; });
            h += '</div>';
        }
        docs.forEach(function (f) { h += '<div class="kb-file"><span class="kb-file-ic">&#128196;</span><a class="kb-file-n" href="catatan-file.php?id=' + f.id + '">' + esc(f.name) + '</a><span class="kb-sub">' + fmtSize(f.size) + '</span></div>'; });
        h += '<div class="fq-meta">Dibuat ' + esc(it.created_by) + ', ' + fmtDate(it.created_at) +
            (it.updated_at !== it.created_at ? ' · diubah ' + esc(it.updated_by) + ', ' + fmtDate(it.updated_at) : '') +
            (it.source_title ? ' · dari kartu Catatan "' + esc(it.source_title) + '"' : '') +
            '<span class="kb-spacer"></span><button type="button" class="kb-btn" data-edit="' + it.id + '">Ubah</button></div></div></article>';
    });
    $('#fq-list').html(h);
}
$('#fq-q').on('input', function () { clearTimeout(timer); timer = setTimeout(load, 250); });
$('#fq-cats').on('click', '.fq-chip', function () { FQ.cat = String($(this).data('cat')); load(); });
$('#fq-list').on('click', '.fq-q', function () { var a = $(this).closest('.fq-item'), id = +a.data('id'); FQ.open[id] = !FQ.open[id]; a.toggleClass('open', !!FQ.open[id]); });
$('#fq-list').on('click', '.kb-g img', function () { $('#kb-lb-img').attr('src', $(this).data('big')); $('#kb-lb').css('display', 'flex'); });
$('#kb-lb').on('click', function () { $(this).hide(); });
/* ---- tambah / ubah ---- */
function openEdit(it) {
    FQ.edit = it || null; FQ.pending = [];
    $('#fq-h').text(it ? 'Ubah FAQ' : 'FAQ baru');
    $('#fq-question').val(it ? it.question : ''); $('#fq-answer').val(it ? it.answer : ''); $('#fq-category').val(it ? it.category : (FQ.cat || ''));
    $('#fq-del').toggle(!!(it && it.can_delete)); drawFiles();
    $('#fq-modal').css('display', 'flex'); setTimeout(function () { $('#fq-question').focus(); }, 30);
}
function drawFiles() {
    var h = '';
    (FQ.edit ? FQ.edit.files : []).forEach(function (f) { h += '<div class="kb-file"><span class="kb-file-ic">' + (f.image ? '&#128247;' : '&#128196;') + '</span><span class="kb-file-n">' + esc(f.name) + '</span><span class="kb-sub">' + fmtSize(f.size) + '</span><button type="button" class="kb-ic" data-fdel="' + f.id + '" title="Hapus">&#10005;</button></div>'; });
    FQ.pending.forEach(function (f, i) { h += '<div class="kb-file kb-new"><span class="kb-file-ic">&#128206;</span><span class="kb-file-n">' + esc(f.name) + '</span><span class="kb-sub">' + fmtSize(f.size) + ' &middot; belum diunggah</span><button type="button" class="kb-ic" data-pdel="' + i + '">&#10005;</button></div>'; });
    $('#fq-files').html(h);
}
$('#fq-add').on('click', function () { openEdit(null); });
$('#fq-list').on('click', '[data-edit]', function (e) { e.stopPropagation(); var id = +$(this).data('edit'); openEdit(FQ.items.filter(function (x) { return x.id === id; })[0]); });
$('#fq-cancel').on('click', function () { $('#fq-modal').hide(); });
$('#fq-modal').on('mousedown', function (e) { if (e.target === this) { $(this).hide(); } });
$(document).on('keydown', function (e) { if (e.key === 'Escape') { $('#kb-lb').is(':visible') ? $('#kb-lb').hide() : $('#fq-modal').hide(); } });
$('#fq-file').on('change', function () {
    var have = (FQ.edit ? FQ.edit.files.length : 0) + FQ.pending.length;
    Array.prototype.forEach.call(this.files, function (f) {
        if (have >= 10) { rpNotify({ icon: 'warning', title: 'Maksimal 10 lampiran' }); return; }
        if (f.size > 5 * 1024 * 1024) { rpNotify({ icon: 'warning', title: f.name + ' lebih dari 5 MB' }); return; }
        have++; FQ.pending.push(f);
    });
    this.value = ''; drawFiles();
});
$('#fq-files').on('click', '[data-pdel]', function () { FQ.pending.splice(+$(this).data('pdel'), 1); drawFiles(); });
$('#fq-files').on('click', '[data-fdel]', function () {
    var id = +$(this).data('fdel');
    api({ action: 'file_delete', id: id }, function () { FQ.edit.files = FQ.edit.files.filter(function (f) { return f.id !== id; }); drawFiles(); load(); });
});
function uploadAll(id, files, done) {
    if (!files.length) { done(); return; }
    var f = files.shift(), fd = new FormData(); fd.append('action', 'file_upload'); fd.append('faq_id', id); fd.append('file', f, f.name);
    api(fd, null, true).then(function () { uploadAll(id, files, done); });
}
$('#fq-save').on('click', function () {
    var q = $.trim($('#fq-question').val()); if (!q) { $('#fq-question').focus(); return; }
    var btn = $(this).prop('disabled', true).text('Menyimpan...');
    api({ action: 'save', id: FQ.edit ? FQ.edit.id : 0, question: q, answer: $('#fq-answer').val(), category: $.trim($('#fq-category').val()) }, function (res) {
        FQ.open[res.id] = true;
        uploadAll(res.id, FQ.pending.slice(), function () { btn.prop('disabled', false).text('Simpan'); $('#fq-modal').hide(); load(); });
    }).then(function (r) { if (!r || !r.success) { btn.prop('disabled', false).text('Simpan'); } });
});
$('#fq-del').on('click', function () {
    if (!FQ.edit) { return; }
    rpNotify({ icon: 'warning', title: 'Hapus FAQ ini?', text: 'Isi dan lampirannya dihapus permanen.', showCancelButton: true, confirmButtonText: 'Hapus', cancelButtonText: 'Batal' }).then(function (r) {
        if (r.isConfirmed) { api({ action: 'delete', id: FQ.edit.id }, function () { $('#fq-modal').hide(); load(); }); }
    });
});
var m = location.search.match(/[?&]id=(\d+)/); if (m) { FQ.open[+m[1]] = true; }
load();
JS;
rp_end($js);

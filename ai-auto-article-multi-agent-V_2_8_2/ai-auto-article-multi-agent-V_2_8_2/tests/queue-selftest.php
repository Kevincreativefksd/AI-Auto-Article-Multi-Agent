<?php
/**
 * Uji mandiri antrean dan Quality Gate (tanpa WordPress, tanpa Gemini).
 *
 *   php tests/queue-selftest.php
 *
 * WordPress disimulasikan dengan stub kecil. Yang diuji: normalisasi tag, validasi keluaran SEO Editor,
 * perbandingan keyword, idempotensi Quality Gate (dijalankan dua kali = satu post), dan pengecekan judul ganda.
 * Keluaran: satu baris PASS/FAIL per pemeriksaan; kode keluar 1 bila ada yang gagal.
 */
define('ABSPATH', __DIR__ . '/');

// WordPress menyediakan fallback mb_*; stub ini hanya untuk PHP CLI tanpa ekstensi mbstring.
if (!function_exists('mb_substr')) { function mb_substr($s, $a, $l = null) { return substr($s, $a, $l); } }
if (!function_exists('mb_strlen')) { function mb_strlen($s) { return strlen($s); } }

class WP_Error { public $c; public $m; function __construct($c = '', $m = '') { $this->c = $c; $this->m = $m; } function get_error_code() { return $this->c; } function get_error_message() { return $this->m; } }
function is_wp_error($x) { return $x instanceof WP_Error; }
function sanitize_text_field($s) { return trim(strip_tags((string) $s)); }
function absint($x) { return abs((int) $x); }
function get_current_user_id() { return 1; }
function get_gmt_from_date($d) { return $d; }
function get_post($i) { return $GLOBALS['posts'][$i] ?? false; }
function wp_set_post_tags($i, $t, $a) { $GLOBALS['tags'][$i] = $t; }
function get_option($k, $d = '') { return $GLOBALS['opts'][$k] ?? $d; }
function wp_insert_post($a, $e) { $id = 100 + count($GLOBALS['posts']); $a['ID'] = $id; $GLOBALS['posts'][$id] = (object) $a; return $id; }
function get_posts($a) {
    $out = [];
    foreach ($GLOBALS['posts'] as $id => $p) {
        if (isset($a['meta_key']) && (($p->meta_input[$a['meta_key']] ?? null) != $a['meta_value'])) continue;
        if (isset($a['title']) && strcasecmp($p->post_title, $a['title']) !== 0) continue;
        $out[] = $id;
    }
    return $out;
}
class W { public $prefix = 'wp_'; public $log = []; public $q = []; function update($t, $d, $w) { $this->log[] = $d; return 1; } function query($s) { $this->q[] = $s; return 1; } function prepare($s, ...$a) { return vsprintf(str_replace(['%d', '%s'], ['%s', "'%s'"], $s), $a); } }
$wpdb = new W;

require __DIR__ . '/../class-aaa-db.php';
require __DIR__ . '/../class-aaa-agents.php';
require __DIR__ . '/../class-aaa-cron.php';
function call_private($m, ...$a) { $r = new ReflectionMethod('AAA_Cron', $m); $r->setAccessible(true); return $r->invoke(null, ...$a); }

$fail = 0;
function check($name, $ok) { global $fail; echo ($ok ? 'PASS' : 'FAIL') . '  ' . $name . "\n"; if (!$ok) $fail++; }
function reset_wp() { $GLOBALS['posts'] = []; $GLOBALS['tags'] = []; $GLOBALS['opts'] = ['aaa_autopublish' => 'publish']; $GLOBALS['wpdb']->log = []; }

// 1. Normalisasi keyword
check('keyword: huruf besar dan spasi ganda dianggap sama', AAA_DB::normalize_keyword("  Teknik   POMODORO untuk Mahasiswa ") === 'teknik pomodoro untuk mahasiswa');

// 2. Normalisasi tag
check('tags: array biasa', AAA_Agents::normalize_tags(['a', '#b']) === ['a', 'b']);
check('tags: string dipisah koma', AAA_Agents::normalize_tags('tag satu, #tag dua | tiga') === ['tag satu', 'tag dua', 'tiga']);
check('tags: elemen non-teks dibuang', AAA_Agents::normalize_tags([['x'], 'ok', null]) === ['ok']);
check('tags: nilai kosong', AAA_Agents::normalize_tags(null) === []);

// 3. Validasi keluaran SEO Editor
check('seo: bukan array ditolak', is_wp_error(AAA_Agents::normalize_seo_result('teks')));
check('seo: revised_html kosong ditolak (json_error, bisa dicoba ulang)', ($r = AAA_Agents::normalize_seo_result(['revised_html' => ' '])) && is_wp_error($r) && $r->get_error_code() === 'json_error');
$ok = AAA_Agents::normalize_seo_result(['revised_html' => '<p>x</p>', 'tags' => 'a, b', 'meta_desc' => ['salah']]);
check('seo: tags dan meta_desc dinormalkan', is_array($ok) && $ok['tags'] === ['a', 'b'] && $ok['meta_desc'] === '');

// 4. Quality Gate idempoten
reset_wp();
$task = (object) ['id' => 46, 'author_id' => 1, 'category_id' => 2, 'category_ids' => '2', 'post_id' => null];
$data = ['keyword' => 'teknik pomodoro', 'agent_3' => ['revised_html' => '<p>x</p>', 'tags' => 'a, b']];
$r1 = AAA_Agents::run_agent_4_quality_gate(46, $data, $task);
$r2 = AAA_Agents::run_agent_4_quality_gate(46, $data, $task);
check('gate: dijalankan dua kali menghasilkan satu post', !is_wp_error($r1) && $r1 === $r2 && count($GLOBALS['posts']) === 1);
check('gate: tanda tugas ada di meta_input', ($GLOBALS['posts'][$r1]->meta_input['_aaa_task_id'] ?? 0) === 46);
check('gate: tugas langsung ditandai completed', !empty($wpdb->log[0]['status']) && $wpdb->log[0]['status'] === 'completed');
check('gate: tag string tersimpan sebagai array', ($GLOBALS['tags'][$r1] ?? null) === ['a', 'b']);

// 5. Judul ganda -> draft
$task2 = (object) ['id' => 47, 'author_id' => 1, 'category_id' => 2, 'category_ids' => '2', 'post_id' => null];
$r3 = AAA_Agents::run_agent_4_quality_gate(47, $data, $task2);
check('judul ganda: tugas baru dengan judul sama disimpan sebagai draft', $GLOBALS['posts'][$r3]->post_status === 'draft');
check('judul ganda: catatan ditulis ke last_error', !empty(array_filter($wpdb->log, function ($l) { return !empty($l['last_error']) && strpos($l['last_error'], 'Judul sama') === 0; })));

reset_wp();
$GLOBALS['opts']['aaa_block_dup_title'] = '0';
AAA_Agents::run_agent_4_quality_gate(46, $data, $task);
$r4 = AAA_Agents::run_agent_4_quality_gate(47, $data, $task2);
check('judul ganda: bisa dimatikan lewat pengaturan', $GLOBALS['posts'][$r4]->post_status === 'publish');

// 6. Backoff dan watchdog antrean
reset_wp();
$mk = function ($attempts, $run_count = 0, $status = 'agent_1') { return (object) ['id' => 9, 'status' => $status, 'attempts' => $attempts, 'run_count' => $run_count, 'last_error' => '', 'agent_data' => '{}', 'stage_started_at' => '2026-12-10 10:00:00']; };

call_private('handle_error', $mk(0), [], new WP_Error('api_error', 'Koneksi gagal'));
$u = $wpdb->log[0];
check('backoff: percobaan 1 dijadwalkan ulang, status tidak berubah', $u['attempts'] === 1 && !isset($u['status']) && strtotime($u['retry_after'] . ' UTC') - time() >= 25 && strtotime($u['retry_after'] . ' UTC') - time() <= 35);

$wpdb->log = [];
call_private('handle_error', $mk(1), [], new WP_Error('api_error', 'HTTP 429 quota exceeded'));
$u = $wpdb->log[0];
check('backoff: rate limit (429) menunggu minimal 3 menit', strtotime($u['retry_after'] . ' UTC') - time() >= 175);

$wpdb->log = [];
call_private('handle_error', $mk(2), [], new WP_Error('api_error', 'Koneksi gagal'));
check('backoff: percobaan habis menjadi failed dan menyimpan failed_at', $wpdb->log[0]['status'] === 'failed' && strpos($wpdb->log[0]['agent_data'], '"failed_at":"agent_1"') !== false);

$wpdb->log = [];
call_private('handle_error', $mk(0), [], new WP_Error('qa_failed', 'Konten kosong'));
check('backoff: error non-sementara langsung failed', $wpdb->log[0]['status'] === 'failed');

$wpdb->log = [];
$wpdb->q = [];
$go = call_private('guard_runs', $mk(0, 2));
check('watchdog: tahap yang baru berjalan 2 kali masih boleh jalan', $go === true && count($wpdb->q) === 1 && strpos($wpdb->q[0], 'run_count + 1') !== false);

$wpdb->log = [];
$go = call_private('guard_runs', $mk(0, 8, 'quality_gate'));
check('watchdog: tahap macet setelah 8 kali ditandai failed dengan pesan jelas', $go === false && $wpdb->log[0]['status'] === 'failed' && strpos($wpdb->log[0]['last_error'], 'tidak maju') !== false && strpos($wpdb->log[0]['agent_data'], '"failed_at":"quality_gate"') !== false);

$wpdb->log = [];
call_private('update_task', 9, 'agent_2', ['keyword' => "k\xB1"]);
$u = $wpdb->log[0];
check('update_task: counter direset dan data tidak hilang walau ada UTF-8 rusak', $u['run_count'] === 0 && $u['attempts'] === 0 && $u['retry_after'] === null && $u['agent_data'] !== '{}' && $u['agent_data'] !== '');

echo $fail ? "\n$fail pemeriksaan GAGAL\n" : "\nSemua pemeriksaan lulus\n";
exit($fail ? 1 : 0);

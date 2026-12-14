<?php
if (!defined('ABSPATH')) exit;

/**
 * Dashboard antrean: panel kesehatan, filter, paginasi, coba ulang / batalkan / hapus.
 * Tampilan memakai gaya bawaan WordPress (minimalis); CSS tambahan hanya untuk beberapa kelas plugin.
 */
class AAA_Queue_Admin {

    const SLUG  = 'aaa-queue';
    const GROUP = 'aaa_models';
    const PER_PAGE = 25;

    private static function plugin_pages() {
        return ['ai-auto-article', 'aaa-visual-agent', 'aaa-agents', 'aaa-news', self::SLUG];
    }

    private static function on_plugin_page() {
        return isset($_GET['page']) && in_array(sanitize_key($_GET['page']), self::plugin_pages(), true);
    }

    public static function init() {
        add_action('admin_menu', [__CLASS__, 'add_menu'], 20);
        add_action('admin_post_aaa_task', [__CLASS__, 'handle_task']);
        add_action('admin_head', [__CLASS__, 'print_css']);
    }

    public static function add_menu() {
        add_submenu_page('ai-auto-article', 'Antrean', 'Antrean', 'manage_options', self::SLUG, [__CLASS__, 'render_page']);
    }

    private static function stage_labels() {
        return [
            'pending'      => 'Menunggu giliran / riset SERP',
            'agent_1'      => 'Agent 1: outline',
            'agent_2'      => 'Agent 2: menulis artikel',
            'agent_3'      => 'Agent 3: cek SEO',
            'agent_4'      => 'Agent 3: cek SEO',
            'news_write'   => 'Penulis Berita',
            'humanizer'    => 'Revisi (Humanizer)',
            'visual_agent' => 'Agent Visual: gambar editorial',
            'quality_gate' => 'Agent 4: Quality Gate',
            'completed'    => 'Selesai',
            'failed'       => 'Gagal',
        ];
    }

    private static function retry_task($id, $agent_data) {
        global $wpdb;
        $d = json_decode((string) $agent_data, true) ?: [];
        $to = !empty($d['failed_at']) ? $d['failed_at'] : 'pending';
        unset($d['error_reason'], $d['failed_at']);
        $wpdb->update(AAA_DB::get_table_name(), [
            'status'           => $to,
            'attempts'         => 0,
            'run_count'        => 0,
            'retry_after'      => null,
            'stage_started_at' => gmdate('Y-m-d H:i:s'),
            'last_error'       => null,
            'agent_data'       => json_encode($d, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR),
        ], ['id' => (int) $id]);
    }

    public static function handle_task() {
        if (!current_user_can('manage_options')) wp_die('Forbidden');
        $id = absint($_GET['id'] ?? 0);
        check_admin_referer('aaa_task_' . $id);
        global $wpdb;
        $t = AAA_DB::get_table_name();
        $do = sanitize_key($_GET['do'] ?? '');
        $msg = $do;

        if ($do === 'retry') {
            $row = $wpdb->get_row($wpdb->prepare("SELECT agent_data FROM $t WHERE id = %d", $id));
            if ($row) self::retry_task($id, $row->agent_data);
        } elseif ($do === 'cancel') {
            $wpdb->update($t, ['status' => 'failed', 'retry_after' => null, 'last_error' => 'Dibatalkan manual'], ['id' => $id]);
        } elseif ($do === 'delete') {
            $wpdb->delete($t, ['id' => $id]);
        } elseif ($do === 'retry_failed') {
            $rows = $wpdb->get_results("SELECT id, agent_data FROM $t WHERE status = 'failed' ORDER BY id ASC LIMIT 200");
            foreach ((array) $rows as $r) self::retry_task($r->id, $r->agent_data);
        } elseif ($do === 'clear_done') {
            $wpdb->query("DELETE FROM $t WHERE status = 'completed'"); // hanya baris antrean; artikel di WordPress tidak disentuh
        } elseif ($do === 'regen_token') {
            update_option('aaa_cron_token', wp_generate_password(32, false, false), false);
        }
        wp_safe_redirect(add_query_arg('aaa_msg', $msg, admin_url('admin.php?page=' . self::SLUG)));
        exit;
    }

    private static function action_link($do, $id, $label, $class = 'button button-small', $confirm = '') {
        $url = wp_nonce_url(admin_url('admin-post.php?action=aaa_task&do=' . $do . '&id=' . (int) $id), 'aaa_task_' . (int) $id);
        $js = $confirm !== '' ? ' onclick="return confirm(' . esc_attr(wp_json_encode($confirm)) . ');"' : '';
        return '<a class="' . esc_attr($class) . '" href="' . esc_url($url) . '"' . $js . '>' . esc_html($label) . '</a> ';
    }

    // Durasi singkat berbahasa Indonesia (human_time_diff() mengikuti bahasa situs, yang bisa Inggris).
    private static function dur($seconds) {
        $s = max(0, (int) $seconds);
        if ($s < 60) return $s . ' detik';
        if ($s < 3600) return floor($s / 60) . ' menit';
        if ($s < 86400) return floor($s / 3600) . ' jam';
        return floor($s / 86400) . ' hari';
    }

    private static function ago($ts) {
        return $ts > 0 ? self::dur(time() - $ts) : '';
    }

    public static function render_page() {
        if (!current_user_can('manage_options')) wp_die('Forbidden');
        global $wpdb;
        $t = AAA_DB::get_table_name();

        $filter = sanitize_key($_GET['status'] ?? 'all');
        if (!in_array($filter, ['all', 'active', 'completed', 'failed'], true)) $filter = 'all';
        $where = [
            'all'       => '1=1',
            'active'    => "status NOT IN ('completed','failed')",
            'completed' => "status = 'completed'",
            'failed'    => "status = 'failed'",
        ][$filter];

        $c = $wpdb->get_row("SELECT COUNT(*) AS all_n, SUM(status NOT IN ('completed','failed')) AS active_n, SUM(status = 'completed') AS done_n, SUM(status = 'failed') AS failed_n FROM $t");
        $counts = [
            'all'       => (int) ($c->all_n ?? 0),
            'active'    => (int) ($c->active_n ?? 0),
            'completed' => (int) ($c->done_n ?? 0),
            'failed'    => (int) ($c->failed_n ?? 0),
        ];
        $total = $counts[$filter];
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $paged = min($pages, max(1, absint($_GET['paged'] ?? 1)));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, keyword, status, attempts, run_count, last_error, post_id, stage_started_at, retry_after, created_at FROM $t WHERE $where ORDER BY id DESC LIMIT %d OFFSET %d",
            self::PER_PAGE,
            ($paged - 1) * self::PER_PAGE
        ));

        $last_tick = (int) get_option('aaa_last_tick', 0);
        $locks = AAA_Cron::active_locks();
        $done_today = (int) $wpdb->get_var("SELECT COUNT(*) FROM $t WHERE status = 'completed' AND updated_at >= CURDATE()");
        $stalled = $counts['active'] > 0 && (!$last_tick || (time() - $last_tick) > 600);
        $labels = self::stage_labels();
        $msgs = [
            'retry' => 'Tugas dikembalikan ke antrean.', 'cancel' => 'Tugas dibatalkan.', 'delete' => 'Tugas dihapus.',
            'retry_failed' => 'Semua tugas gagal dikembalikan ke antrean.', 'clear_done' => 'Tugas selesai dibersihkan dari antrean (artikel tidak dihapus).',
            'regen_token' => 'Token pemicu cron dibuat ulang. Perbarui URL di cron-job.org.',
        ];
        $flash = sanitize_key($_GET['aaa_msg'] ?? '');
        ?>
        <div class="wrap">
            <h1>Antrean artikel</h1>
            <?php if ($flash && isset($msgs[$flash])) : ?>
                <div class="notice notice-success is-dismissible"><p><?php echo esc_html($msgs[$flash]); ?></p></div>
            <?php endif; ?>
            <?php settings_errors(); ?>

            <?php if ($stalled) : ?>
                <div class="notice notice-warning"><p>
                    Ada <?php echo (int) $counts['active']; ?> tugas menunggu, tetapi pemicu cron
                    <?php echo $last_tick ? 'terakhir berjalan ' . esc_html(self::ago($last_tick)) . ' lalu' : 'belum pernah berjalan'; ?>.
                    Periksa pengaturan cron-job.org (lihat URL pemicu di bawah).
                </p></div>
            <?php endif; ?>

            <div class="aaa-health">
                <div class="aaa-stat"><b><?php echo $last_tick ? esc_html(self::ago($last_tick)) . ' lalu' : 'Belum pernah'; ?></b><span>Cron terakhir berjalan</span></div>
                <div class="aaa-stat"><b><?php echo (int) $counts['active']; ?></b><span>Tugas aktif / menunggu</span></div>
                <div class="aaa-stat"><b><?php echo (int) $done_today; ?></b><span>Selesai hari ini</span></div>
                <div class="aaa-stat"><b><?php echo (int) $counts['failed']; ?></b><span>Tugas gagal</span></div>
                <div class="aaa-stat"><b><?php
                    if ($locks) { $l = $locks[0]; echo '#' . (int) $l['task_id'] . ' (' . (int) $l['age'] . ' dtk)'; } else { echo 'Tidak ada'; }
                ?></b><span>Sedang diproses</span></div>
            </div>

            <div class="aaa-card">
                <h2 style="margin-top:0;">URL pemicu cron-job.org</h2>
                <p>Panggil URL ini tiap 1 sampai 2 menit. Satu panggilan memproses satu tahap dari satu tugas, dan aman dipanggil bersamaan karena memakai kunci.</p>
                <p><input type="text" class="aaa-urlbox" readonly onfocus="this.select();" value="<?php echo esc_attr(AAA_Cron::tick_url()); ?>"></p>
                <p class="description">Token ini seperti kata sandi: jangan dibagikan. Jika bocor, buat ulang lalu perbarui URL di cron-job.org.</p>
                <p><?php echo self::action_link('regen_token', 0, 'Buat ulang token', 'button', 'Token lama akan berhenti berlaku. Lanjutkan?'); ?></p>
            </div>

            <ul class="subsubsub">
                <?php
                $tabs = ['all' => 'Semua', 'active' => 'Aktif', 'completed' => 'Selesai', 'failed' => 'Gagal'];
                $i = 0;
                foreach ($tabs as $key => $label) {
                    $url = add_query_arg(['page' => self::SLUG, 'status' => $key], admin_url('admin.php'));
                    echo '<li><a href="' . esc_url($url) . '"' . ($filter === $key ? ' class="current"' : '') . '>' . esc_html($label) . ' <span class="count">(' . (int) $counts[$key] . ')</span></a>' . (++$i < count($tabs) ? ' |' : '') . '</li> ';
                }
                ?>
            </ul>
            <div class="tablenav top">
                <div class="alignleft actions">
                    <?php
                    if ($counts['failed'] > 0) echo self::action_link('retry_failed', 0, 'Coba ulang semua yang gagal', 'button');
                    if ($counts['completed'] > 0) echo self::action_link('clear_done', 0, 'Bersihkan tugas selesai', 'button', 'Hapus semua tugas berstatus selesai dari antrean? Artikel di WordPress tidak ikut terhapus.');
                    ?>
                </div>
                <div class="tablenav-pages"><span class="displaying-num"><?php echo (int) $total; ?> tugas</span>
                    <?php
                    $base = add_query_arg(['page' => self::SLUG, 'status' => $filter, 'paged' => 999999999], admin_url('admin.php'));
                    echo wp_kses_post(paginate_links([
                        'base' => str_replace('999999999', '%#%', $base), 'format' => '', 'current' => $paged, 'total' => $pages,
                        'prev_text' => '&lsaquo;', 'next_text' => '&rsaquo;',
                    ]));
                    ?>
                </div>
            </div>

            <div class="aaa-table-wrap">
            <table class="widefat striped aaa-queue-table">
                <thead><tr>
                    <th class="aaa-c-id">ID</th><th class="aaa-c-kw">Keyword</th><th class="aaa-c-stage">Tahap</th>
                    <th class="aaa-c-num">Percobaan</th><th class="aaa-c-num">Lama di tahap</th>
                    <th class="aaa-c-err">Error terakhir</th><th class="aaa-c-post">Post</th><th class="aaa-c-act">Aksi</th>
                </tr></thead>
                <tbody>
                <?php if (!$rows) : ?>
                    <tr><td colspan="8">Tidak ada tugas.</td></tr>
                <?php else : foreach ($rows as $r) :
                    $is_failed = ($r->status === 'failed');
                    $is_done = ($r->status === 'completed');
                    $cls = $is_failed ? 'aaa-st-failed' : ($is_done ? 'aaa-st-ok' : 'aaa-st-run');
                    $label = $labels[$r->status] ?? $r->status;
                    $wait_ts = !empty($r->retry_after) ? strtotime($r->retry_after . ' UTC') : 0;
                    $waiting = (!$is_failed && !$is_done && $wait_ts > time());
                    if ($waiting) $cls = 'aaa-st-wait';
                    $since = (!$is_failed && !$is_done && !empty($r->stage_started_at)) ? strtotime($r->stage_started_at . ' UTC') : 0;
                    $err = (string) $r->last_error;
                    $err_short = mb_strlen($err) > 160 ? mb_substr($err, 0, 160) . '…' : $err;
                    ?>
                    <tr>
                        <td><?php echo (int) $r->id; ?></td>
                        <td><?php echo esc_html($r->keyword); ?></td>
                        <td class="<?php echo esc_attr($cls); ?>">
                            <?php echo esc_html($label); ?>
                            <?php if ($waiting) echo '<br><small>menunggu ' . esc_html(self::dur($wait_ts - time())) . ' lagi</small>'; ?>
                        </td>
                        <td><?php echo (int) $r->attempts; ?><?php echo (!$is_done && !$is_failed && (int) $r->run_count > 1) ? ' <small title="Berapa kali tahap ini dijalankan tanpa maju">(' . (int) $r->run_count . 'x)</small>' : ''; ?></td>
                        <td><?php echo $since ? esc_html(self::ago($since)) : '&mdash;'; ?></td>
                        <td class="aaa-err" title="<?php echo esc_attr($err); ?>"><?php echo esc_html($err_short); ?></td>
                        <td>
                            <?php if (!empty($r->post_id) && get_post((int) $r->post_id)) :
                                echo '<a href="' . esc_url(admin_url('post.php?post=' . (int) $r->post_id . '&action=edit')) . '">Edit</a> | <a href="' . esc_url(get_permalink((int) $r->post_id)) . '" target="_blank" rel="noopener">Lihat</a>';
                            else : echo '&mdash;'; endif; ?>
                        </td>
                        <td>
                            <?php
                            if ($is_failed) echo self::action_link('retry', $r->id, 'Coba ulang');
                            if (!$is_failed && !$is_done) echo self::action_link('cancel', $r->id, 'Batalkan', 'button button-small', 'Batalkan tugas ini?');
                            echo self::action_link('delete', $r->id, 'Hapus', 'button button-small button-link-delete', 'Hapus tugas ini dari antrean? Artikel di WordPress tidak ikut terhapus.');
                            ?>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
            </div>
        </div>
        <?php
    }

    // CSS tambahan: hanya untuk kelas milik plugin. Warna mengikuti palet bawaan WordPress.
    public static function print_css() {
        if (!self::on_plugin_page()) return;
        ?>
        <style id="aaa-admin">
.wrap .card{max-width:none}
.aaa-card{background:#fff;border:1px solid #c3c4c7;box-shadow:0 1px 1px rgba(0,0,0,.04);padding:16px 20px;margin:0 0 16px;max-width:none}
.aaa-checklist{background:#fff;border:1px solid #8c8f94;border-radius:4px;max-height:190px;overflow:auto;padding:6px 12px;margin:0 0 16px}
.aaa-checklist label{display:block;padding:4px 0}
textarea.aaa-prompt{width:100%;min-height:240px;font-family:Consolas,Monaco,monospace;font-size:13px;line-height:1.55}
.aaa-model-select{min-width:320px}
.aaa-vars code{margin-right:4px;cursor:help}
.aaa-tag{display:inline-block;margin-left:8px;padding:0 8px;border:1px solid #c3c4c7;border-radius:3px;color:#50575e;font-size:12px}
.aaa-tag-custom{border-color:#dba617;color:#996800}
.aaa-st-failed{color:#d63638;font-weight:600}
.aaa-st-ok{color:#00a32a;font-weight:600}
.aaa-st-run{color:#2271b1;font-weight:600}
.aaa-st-wait{color:#996800;font-weight:600}
.aaa-err{color:#646970;font-size:12px;word-break:break-word}
.aaa-health{display:flex;gap:12px;flex-wrap:wrap;margin:0 0 16px}
.aaa-stat{background:#fff;border:1px solid #c3c4c7;padding:10px 16px;min-width:150px}
.aaa-stat b{display:block;font-size:18px;line-height:1.4}
.aaa-stat span{color:#646970;font-size:12px}
.aaa-table-wrap{overflow-x:auto;-webkit-overflow-scrolling:touch;margin-top:6px}
.aaa-queue-table{table-layout:auto;min-width:980px}
.aaa-queue-table th,.aaa-queue-table td{vertical-align:top}
.aaa-queue-table .aaa-c-id{width:48px}
.aaa-queue-table .aaa-c-kw{min-width:190px}
.aaa-queue-table .aaa-c-stage{min-width:170px}
.aaa-queue-table .aaa-c-num{width:84px}
.aaa-queue-table .aaa-c-err{min-width:240px}
.aaa-queue-table .aaa-c-post{width:104px;white-space:nowrap}
.aaa-queue-table .aaa-c-act{min-width:180px}
.aaa-queue-table td .button{margin:0 4px 4px 0}
.aaa-urlbox{width:100%;max-width:760px;font-family:Consolas,Monaco,monospace;font-size:12px}
        </style>
        <?php
    }
}

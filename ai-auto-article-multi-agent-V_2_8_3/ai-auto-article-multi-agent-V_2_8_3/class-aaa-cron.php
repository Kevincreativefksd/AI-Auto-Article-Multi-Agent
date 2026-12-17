<?php
if (!defined('ABSPATH')) exit;

class AAA_Cron {
    const LOCK_TTL = 600; // detik; kunci basi (request mati) diambil alih setelah ini

    private static $ran_this_request = false;
    private static $current_task_id = 0;

    public static function init() {
        // Pemicu eksternal lewat wp-cron.php (cron-job.org): jalankan SETELAH WordPress dan semua plugin
        // selesai dimuat (wp_loaded). Memanggil wp_insert_post() di plugins_loaded membuat plugin lain
        // (Rank Math, cache, dll.) belum siap saat hook save_post mereka berjalan.
        if (isset($_GET['doing_wp_cron']) || (defined('DOING_CRON') && DOING_CRON) || wp_doing_cron()) {
            add_action('wp_loaded', [__CLASS__, 'process_queue'], 99);
        }

        // Pertahankan jadwal internal WordPress sebagai cadangan
        add_filter('cron_schedules', [__CLASS__, 'add_cron_interval']);
        if (!wp_next_scheduled('aaa_process_queue_hook')) {
            wp_schedule_event(time(), 'aaa_every_two_minutes', 'aaa_process_queue_hook');
        }
        add_action('aaa_process_queue_hook', [__CLASS__, 'process_queue']);

        // Pemicu yang disarankan untuk cron-job.org: endpoint REST dengan token.
        add_action('rest_api_init', [__CLASS__, 'register_rest']);
    }

    public static function add_cron_interval($schedules) {
        $schedules['aaa_every_two_minutes'] = [
            'interval' => 120,
            'display'  => 'Setiap 2 Menit'
        ];
        return $schedules;
    }

    public static function clear_cron() {
        $timestamp = wp_next_scheduled('aaa_process_queue_hook');
        if ($timestamp) wp_unschedule_event($timestamp, 'aaa_process_queue_hook');
    }

    // ---------------------------------------------------------------------
    // Endpoint REST pemicu: GET/POST /wp-json/aaa/v1/tick?key=TOKEN
    // ---------------------------------------------------------------------
    public static function register_rest() {
        register_rest_route('aaa/v1', '/tick', [
            'methods'             => ['GET', 'POST'],
            'callback'            => [__CLASS__, 'rest_tick'],
            'permission_callback' => [__CLASS__, 'rest_permission'],
        ]);
    }

    public static function rest_permission($request) {
        $token = (string) get_option('aaa_cron_token', '');
        $given = (string) $request->get_param('key');
        if ($token !== '' && hash_equals($token, $given)) return true;
        return new WP_Error('aaa_forbidden', 'Token tidak valid.', ['status' => 403]);
    }

    public static function rest_tick($request) {
        nocache_headers();
        ignore_user_abort(true);
        if (function_exists('set_time_limit')) @set_time_limit(180);
        $ran = self::process_queue();
        return rest_ensure_response([
            'ok'      => true,
            'ran'     => (int) $ran,
            'pending' => self::count_pending(),
            'time'    => gmdate('c'),
        ]);
    }

    public static function tick_url() {
        return add_query_arg('key', (string) get_option('aaa_cron_token', ''), rest_url('aaa/v1/tick'));
    }

    public static function count_pending() {
        global $wpdb;
        $t = AAA_DB::get_table_name();
        return (int) $wpdb->get_var("SELECT COUNT(*) FROM $t WHERE status NOT IN ('completed','failed')");
    }

    // ---------------------------------------------------------------------
    // Kunci per tugas: mencegah dua request memproses tugas yang sama (penyebab post ganda).
    // ---------------------------------------------------------------------
    private static function lock_key($task_id) {
        return 'aaa_task_lock_' . (int) $task_id;
    }

    private static function acquire_lock($task_id) {
        global $wpdb;
        $key = self::lock_key($task_id);
        $now = time();
        $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO `{$wpdb->options}` (`option_name`, `option_value`, `autoload`) VALUES (%s, %s, 'no') /* AAA TASK LOCK */",
            $key,
            (string) $now
        ));
        if ($wpdb->rows_affected === 1) return true;

        $held = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM `{$wpdb->options}` WHERE option_name = %s", $key));
        if ($held === null) return false;
        if ((int) $held > ($now - self::LOCK_TTL)) return false;

        // Kunci basi: ambil alih secara atomik.
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE `{$wpdb->options}` SET option_value = %s WHERE option_name = %s AND option_value = %s",
            (string) $now,
            $key,
            (string) $held
        ));
        return ($updated === 1);
    }

    private static function release_lock($task_id) {
        global $wpdb;
        $wpdb->delete($wpdb->options, ['option_name' => self::lock_key($task_id)]);
    }

    // Daftar kunci yang masih aktif: [['task_id' => 46, 'age' => 12], ...]
    public static function active_locks() {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT option_name, option_value FROM `{$wpdb->options}` WHERE option_name LIKE %s",
            $wpdb->esc_like('aaa_task_lock_') . '%'
        ));
        $out = [];
        $now = time();
        foreach ((array) $rows as $r) {
            $age = $now - (int) $r->option_value;
            if ($age >= self::LOCK_TTL) continue;
            $out[] = ['task_id' => (int) substr($r->option_name, strlen('aaa_task_lock_')), 'age' => max(0, $age)];
        }
        return $out;
    }

    // ---------------------------------------------------------------------
    // Antrean: satu pekerja, satu tugas, satu tahap per panggilan.
    // Mengembalikan ID tugas yang diproses, atau 0 bila tidak ada yang dijalankan.
    // ---------------------------------------------------------------------
    public static function process_queue() {
        global $wpdb;
        // Satu eksekusi per request (beberapa hook bisa sama-sama memanggil).
        if (self::$ran_this_request) return 0;
        self::$ran_this_request = true;

        update_option('aaa_last_tick', time(), false); // untuk panel kesehatan di halaman Antrean

        $table = AAA_DB::get_table_name();

        // Pekerja lain masih memproses tugas: jangan jalan paralel (hemat kuota API, cegah tabrakan).
        if (count(self::active_locks()) > 0) return 0;

        // Ambil 1 tugas yang belum selesai dan tidak sedang menunggu jeda (backoff / kuota publikasi).
        $task = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM $table WHERE status NOT IN ('completed', 'failed') AND (retry_after IS NULL OR retry_after <= %s) ORDER BY created_at ASC, id ASC LIMIT 1",
            gmdate('Y-m-d H:i:s')
        ));
        if (!$task) return 0;

        $lock_id = (int) $task->id;
        if (!self::acquire_lock($lock_id)) return 0;

        // Bila proses mati karena fatal error (tidak bisa ditangkap try/catch), simpan penyebabnya
        // ke kolom "Error terakhir" tugas ini supaya terlihat di halaman Antrean.
        self::$current_task_id = $lock_id;
        register_shutdown_function([__CLASS__, 'record_fatal']);

        try {
            // Baca ulang setelah memegang kunci: status bisa saja sudah berubah sejak SELECT di atas.
            $task = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id = %d", $lock_id));
            if ($task && !in_array($task->status, ['completed', 'failed'], true) && self::guard_runs($task)) {
                self::run_task($task);
            }
        } finally {
            self::$current_task_id = 0;
            self::release_lock($lock_id);
        }
        return $lock_id;
    }

    public static function record_fatal() {
        if (!self::$current_task_id) return;
        $e = error_get_last();
        if (!$e || !in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR], true)) return;
        global $wpdb;
        $file = basename((string) $e['file']);
        $msg = mb_substr('FATAL: ' . $e['message'] . ' (' . $file . ':' . (int) $e['line'] . ')', 0, 500);
        $wpdb->update(AAA_DB::get_table_name(), ['last_error' => $msg], ['id' => (int) self::$current_task_id]);
        // Kunci dilepas agar tidak menahan antrean sampai TTL habis.
        self::release_lock(self::$current_task_id);
    }

    // ---------------------------------------------------------------------
    // Watchdog: tahap yang dijalankan berulang kali tanpa pernah maju (mis. fatal error di tengah
    // jalan) tidak boleh diulang selamanya. Counter direset setiap kali tahap berhasil maju.
    // ---------------------------------------------------------------------
    private static function guard_runs($task) {
        global $wpdb;
        $table = AAA_DB::get_table_name();
        $max = max(3, (int) get_option('aaa_max_runs', 8));
        if ((int) $task->run_count >= $max) {
            self::fail_stuck($task, $max);
            return false;
        }
        $wpdb->query($wpdb->prepare("UPDATE $table SET run_count = run_count + 1 WHERE id = %d", $task->id));
        if (empty($task->stage_started_at)) {
            $wpdb->update($table, ['stage_started_at' => gmdate('Y-m-d H:i:s')], ['id' => $task->id]);
        }
        return true;
    }

    private static function refund_run($task_id) {
        global $wpdb;
        $table = AAA_DB::get_table_name();
        $wpdb->query($wpdb->prepare("UPDATE $table SET run_count = GREATEST(run_count - 1, 0) WHERE id = %d", $task_id));
    }

    private static function fail_stuck($task, $max) {
        global $wpdb;
        $data = json_decode($task->agent_data, true) ?: [];
        $msg = sprintf('Tahap "%s" tidak maju setelah %d kali dijalankan (kemungkinan fatal error atau timeout).', $task->status, $max);
        if (!empty($task->last_error)) $msg .= ' Catatan terakhir: ' . $task->last_error;
        $msg = mb_substr($msg, 0, 500);
        $data['error_reason'] = $msg;
        $data['failed_at'] = $task->status;
        $wpdb->update(AAA_DB::get_table_name(), ['status' => 'failed', 'last_error' => $msg, 'agent_data' => self::enc($data)], ['id' => $task->id]);
    }

    // ---------------------------------------------------------------------
    // Jeda dan kuota publikasi (opsional): batas artikel terbit per hari dan jeda minimal antar artikel.
    // Mengembalikan jumlah detik yang harus ditunggu (0 = boleh terbit sekarang).
    // ---------------------------------------------------------------------
    private static function publish_wait_seconds($data) {
        $max_day = max(0, (int) get_option('aaa_max_per_day', 0));
        $gap_min = max(0, (int) get_option('aaa_min_interval', 0));
        if ($max_day <= 0 && $gap_min <= 0) return [0, ''];

        $is_news = !empty($data['news']) && is_array($data['news']);
        $mode = $is_news ? ($data['news']['status'] ?? 'draft') : get_option('aaa_autopublish', 'draft');
        if ($mode !== 'publish') return [0, ''];
        if ($is_news && !empty($data['news']['unverified'])) return [0, '']; // akan jadi draft, tidak kena kuota

        $wait = 0;
        $why = '';

        if ($gap_min > 0) {
            $last = get_posts([
                'post_type' => 'post', 'post_status' => 'publish', 'meta_key' => '_aaa_task_id',
                'orderby' => 'date', 'order' => 'DESC', 'posts_per_page' => 1, 'fields' => 'ids', 'no_found_rows' => true,
            ]);
            if (!empty($last)) {
                $left = (int) get_post_time('U', true, $last[0]) + $gap_min * 60 - time();
                if ($left > $wait) { $wait = $left; $why = 'jeda minimal antar artikel'; }
            }
        }

        if ($max_day > 0) {
            $today = get_posts([
                'post_type' => 'post', 'post_status' => 'publish', 'meta_key' => '_aaa_task_id',
                'date_query' => [['after' => 'today midnight', 'inclusive' => true]],
                'posts_per_page' => $max_day, 'fields' => 'ids', 'no_found_rows' => true,
            ]);
            if (count($today) >= $max_day) {
                $local_now = (int) current_time('timestamp');
                $left = strtotime('tomorrow', $local_now) - $local_now + 300;
                if ($left > $wait) { $wait = $left; $why = 'kuota artikel per hari tercapai'; }
            }
        }
        return [max(0, $wait), $why];
    }

    private static function run_task($task) {
        global $wpdb;
        $table = AAA_DB::get_table_name();

        $data = json_decode($task->agent_data, true) ?: [];
        $data['keyword'] = $task->keyword;

        // Kompatibilitas tugas lama yang masih berjalan: dulu hasil SEO Editor disimpan
        // di 'agent_4' (Agent 3 lama = Fact Checker sudah dihapus). Pindahkan ke 'agent_3'.
        if (isset($data['agent_4'])) {
            $data['agent_3'] = $data['agent_4'];
            unset($data['agent_4']);
        }
        $status = ($task->status === 'agent_4') ? 'agent_3' : $task->status;

        switch ($status) {
            case 'pending':
                // Riset SERP (opsional). Gagal riset tidak menggagalkan artikel.
                if (get_option('aaa_serp_enabled', '1') === '1' && !isset($data['serp'])) {
                    $serp = AAA_Agents::run_serp_research($task->keyword);
                    if (is_wp_error($serp)) {
                        $data['serp'] = '';
                        $data['serp_note'] = 'SERP dilewati: ' . $serp->get_error_message();
                    } else {
                        $data['serp'] = $serp;
                    }
                }
                self::update_task($task->id, 'agent_1', $data);
                break;

            case 'agent_1':
                // Hasil tahap yang sudah tersimpan tidak dihitung ulang (hemat kuota API).
                if (empty($data['agent_1'])) {
                    $res = AAA_Agents::run_agent_1($task->keyword, $task->extra_info, $data['serp'] ?? '');
                    if (is_wp_error($res)) { self::handle_error($task, $data, $res); return; }
                    $data['agent_1'] = $res;
                }
                self::update_task($task->id, 'agent_2', $data);
                break;

            case 'agent_2':
                if (empty($data['agent_2_html'])) {
                    $res = AAA_Agents::run_agent_2($task->keyword, $data['agent_1'] ?? '', $task->extra_info);
                    if (is_wp_error($res)) { self::handle_error($task, $data, $res); return; }
                    if (!is_string($res) || trim($res) === '') {
                        self::handle_error($task, $data, new WP_Error('empty_response', 'Agent 2 mengembalikan artikel kosong.'));
                        return;
                    }
                    // Pisahkan tag dari keluaran prompt lama agar tidak ikut tampil di isi artikel.
                    $parts = preg_split('/###/', $res, 2);
                    $data['agent_2_html'] = trim($parts[0]);
                    if (!empty($parts[1])) {
                        $data['legacy_tags'] = array_values(array_filter(array_map('trim', preg_split('/[,|]/', $parts[1]))));
                    }
                }
                self::update_task($task->id, 'agent_3', $data);
                break;

            case 'agent_3':
                if (empty($data['agent_3']['revised_html'])) {
                    $res = AAA_Agents::run_agent_3($data['agent_2_html'] ?? '', $task->keyword);
                    if (is_wp_error($res)) { self::handle_error($task, $data, $res); return; }
                    // Validasi bentuk JSON (tags harus array, revised_html harus teks, dst.); gagal = retry dengan backoff.
                    $res = AAA_Agents::normalize_seo_result($res);
                    if (is_wp_error($res)) { self::handle_error($task, $data, $res); return; }
                    $data['agent_3'] = $res;
                }
                // Humanizer opsional: jika dimatikan, langsung ke Quality Gate.
                $next = AAA_Humanizer::is_enabled() ? 'humanizer' : self::after_editing_status();
                self::update_task($task->id, $next, $data);
                break;

            case 'news_write':
                // Mode Berita: satu sudut pandang per tugas; hasil dipakai langsung (tanpa SEO Editor dan Humanizer).
                $res = AAA_News::run_writer($task, $data);
                if (is_wp_error($res)) { self::handle_error($task, $data, $res); return; }
                $data['agent_3'] = ['revised_html' => $res['html'], 'meta_desc' => $res['meta_desc'], 'tags' => AAA_Agents::normalize_tags($res['tags'] ?? [])];
                $data['news']['title'] = $res['title'];
                $data['news']['unverified'] = $res['unverified'];
                unset($data['news']['raw']); // hemat ruang database
                // Humanizer opsional, sama seperti artikel biasa.
                $next = AAA_Humanizer::is_enabled() && !empty($res['html']) ? 'humanizer' : self::after_editing_status();
                self::update_task($task->id, $next, $data);
                break;

            case 'humanizer':
                $source_html = $data['agent_3']['revised_html'] ?? '';
                $is_news = !empty($data['news']) && is_array($data['news']);
                $kw = ($is_news && !empty($data['news']['keyword'])) ? $data['news']['keyword'] : (($is_news && !empty($data['news']['topic'])) ? $data['news']['topic'] : $task->keyword);
                $res = AAA_Humanizer::run($source_html, $kw, $is_news ? 'news' : '');
                if (is_wp_error($res)) {
                    // Kegagalan humanizer tidak menggagalkan artikel: lanjut dengan HTML SEO Editor.
                    $data['humanizer'] = ['used' => false, 'note' => 'API error: ' . $res->get_error_message()];
                } else {
                    $check = AAA_Humanizer::validate($source_html, $res);
                    $data['humanizer'] = ['used' => $check['used'], 'note' => $check['note']];
                    if ($check['used'] && $is_news) {
                        // Berita: tolak hasil humanizer yang menambah angka baru.
                        $added = AAA_News::numbers_not_in($source_html, $check['html']);
                        if (!empty($added)) {
                            $check['used'] = false;
                            $data['humanizer'] = ['used' => false, 'note' => 'Ditolak: menambah angka baru (' . implode(', ', array_slice($added, 0, 5)) . ')'];
                        }
                    }
                    if ($check['used']) {
                        $data['humanized_html'] = $check['html'];
                    }
                }
                self::update_task($task->id, self::after_editing_status(), $data);
                break;

            case 'visual_agent':
                // Visual Content Agent: berjalan per sub-tahap (plan, repair, render) agar request singkat.
                // Kegagalan gambar tidak pernah menggagalkan artikel; selalu berakhir di Quality Gate.
                $out = AAA_Visual_Agent::process($task, $data);
                if ($out === null) { self::refund_run($task->id); break; } // sedang dikerjakan request lain
                self::update_task($task->id, $out['next'], $out['data']);
                break;

            case 'quality_gate':
                // Jeda / kuota publikasi: tunggu tanpa menghabiskan percobaan.
                list($wait, $why) = self::publish_wait_seconds($data);
                if ($wait > 0) {
                    self::refund_run($task->id);
                    $wpdb->update($table, [
                        'retry_after' => gmdate('Y-m-d H:i:s', time() + $wait),
                        'last_error'  => 'Menunggu: ' . $why . '.',
                    ], ['id' => $task->id]);
                    break;
                }
                $res = AAA_Agents::run_agent_4_quality_gate($task->id, $data, $task);
                if (is_wp_error($res)) {
                    self::handle_error($task, $data, $res);
                } else {
                    $done = ['status' => 'completed', 'post_id' => $res, 'retry_after' => null];
                    if (!empty($data['news']['unverified'])) {
                        $done['last_error'] = 'Perlu verifikasi: angka ini tidak ada di artikel mentah (' . implode(', ', array_slice($data['news']['unverified'], 0, 8)) . '). Artikel disimpan sebagai draft.';
                    }
                    $wpdb->update($table, $done, ['id' => $task->id]);
                }
                break;
        }
    }

    // Status setelah penyuntingan selesai (SEO Editor atau Humanizer): Visual Content Agent bila aktif, jika tidak Quality Gate.
    private static function after_editing_status() {
        return (class_exists('AAA_Visual_Agent') && AAA_Visual_Agent::is_enabled()) ? 'visual_agent' : 'quality_gate';
    }

    // JSON aman: karakter UTF-8 rusak diganti, bukan membuat seluruh data tersimpan kosong.
    private static function enc($data) {
        $json = json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        return ($json === false) ? '{}' : $json;
    }

    private static function update_task($id, $status, $data) {
        global $wpdb;
        $wpdb->update(AAA_DB::get_table_name(), [
            'status'           => $status,
            'agent_data'       => self::enc($data),
            'attempts'         => 0,
            'run_count'        => 0,
            'retry_after'      => null,
            'last_error'       => null,
            'stage_started_at' => gmdate('Y-m-d H:i:s'),
        ], ['id' => $id]);
    }

    // Retry otomatis untuk error sementara dengan jeda bertahap (backoff); data tahap sebelumnya
    // dipertahankan agar bisa dicoba ulang dari dashboard.
    private static function handle_error($task, $data, $err) {
        global $wpdb;
        $table = AAA_DB::get_table_name();
        $max = max(1, (int) get_option('aaa_max_retries', 3));
        $n = (int) $task->attempts + 1;
        $msg = $err->get_error_message();
        $retryable = in_array($err->get_error_code(), ['http_request_failed', 'api_error', 'empty_response', 'json_error'], true);
        if ($retryable && $n < $max) {
            $delays = [30, 120, 300, 600];
            $delay = $delays[min($n - 1, count($delays) - 1)];
            // Batas kuota / rate limit (HTTP 429): beri jeda lebih panjang.
            if (preg_match('/429|quota|rate.?limit|resource.?exhausted/i', $msg)) $delay = max($delay, 180);
            $wpdb->update($table, [
                'attempts'    => $n,
                'last_error'  => $msg,
                'retry_after' => gmdate('Y-m-d H:i:s', time() + $delay),
            ], ['id' => $task->id]);
            return; // status tetap; dicoba lagi setelah jeda
        }
        $data['error_reason'] = $msg;
        $data['failed_at'] = $task->status;
        $wpdb->update($table, ['status' => 'failed', 'attempts' => $n, 'last_error' => $msg, 'retry_after' => null, 'agent_data' => self::enc($data)], ['id' => $task->id]);
    }
}

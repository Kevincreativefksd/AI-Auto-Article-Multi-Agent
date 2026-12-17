<?php
if (!defined('ABSPATH')) exit;

class AAA_Admin {
    public static function init() {
        add_action('admin_menu', [__CLASS__, 'add_menu']);
        add_action('wp_ajax_aaa_get_task_status', [__CLASS__, 'ajax_get_status']);
    }

    public static function add_menu() {
        add_menu_page('AI Auto Article', 'AI Article Agents', 'manage_options', 'ai-auto-article', [__CLASS__, 'render_page'], 'dashicons-edit');
    }

    public static function ajax_get_status() {
        check_ajax_referer('aaa_status_nonce', 'security');
        global $wpdb;
        $table = AAA_DB::get_table_name();
        
        $tasks = $wpdb->get_results("SELECT id, status, post_id, agent_data FROM $table ORDER BY created_at DESC LIMIT 10", ARRAY_A);
        
        foreach ($tasks as &$t) {
            if ($t['status'] === 'failed') {
                $data = json_decode($t['agent_data'], true);
                $t['error_msg'] = isset($data['error_reason']) ? $data['error_reason'] : 'Koneksi API / Validasi Ditolak';
            }
            unset($t['agent_data']);
        }
        
        wp_send_json_success($tasks);
    }

    public static function render_page() {
        global $wpdb;
        $table = AAA_DB::get_table_name();

        if (isset($_POST['save_settings']) && check_admin_referer('aaa_save_settings')) {
            update_option('aaa_gemini_api', sanitize_text_field(wp_unslash($_POST['aaa_gemini_api'] ?? '')));
            update_option('aaa_gemini_model', sanitize_text_field(wp_unslash($_POST['aaa_gemini_model'] ?? 'gemini-1.5-flash')));
            update_option('aaa_brand_name', sanitize_text_field(wp_unslash($_POST['aaa_brand_name'] ?? '')));
            update_option('aaa_target_audience', sanitize_text_field(wp_unslash($_POST['aaa_target_audience'] ?? '')));
            update_option('aaa_tone_voice', sanitize_text_field(wp_unslash($_POST['aaa_tone_voice'] ?? '')));
            update_option('aaa_autopublish', sanitize_text_field(wp_unslash($_POST['aaa_autopublish'] ?? 'draft')));
            update_option('aaa_humanizer_enabled', isset($_POST['aaa_humanizer_enabled']) ? '1' : '0');
            update_option('aaa_max_per_day', max(0, absint($_POST['aaa_max_per_day'] ?? 0)));
            update_option('aaa_min_interval', max(0, absint($_POST['aaa_min_interval'] ?? 0)));
            update_option('aaa_block_dup_title', isset($_POST['aaa_block_dup_title']) ? '1' : '0');
            echo "<div class='updated'><p>Pengaturan tersimpan.</p></div>";
        }

        // Cegah pengiriman ganda (refresh halaman / klik dua kali): satu token form hanya diproses sekali.
        $aaa_dup_submit = false;
        if (isset($_POST['aaa_add_task']) && check_admin_referer('aaa_add_task')) {
            $aaa_tok = sanitize_key($_POST['aaa_submit_token'] ?? '');
            if ($aaa_tok !== '') {
                if (get_transient('aaa_tok_' . $aaa_tok)) {
                    $aaa_dup_submit = true;
                    echo "<div class='notice notice-warning'><p>Pengiriman ini sudah diproses sebelumnya, jadi tidak dibuat ulang.</p></div>";
                } else {
                    set_transient('aaa_tok_' . $aaa_tok, 1, HOUR_IN_SECONDS);
                }
            }
        }

        if (!$aaa_dup_submit && isset($_POST['aaa_add_task']) && check_admin_referer('aaa_add_task')) {
            $post_type_raw = sanitize_text_field($_POST['aaa_post_type'] ?? 'single');
            $keyword = sanitize_text_field(wp_unslash($post_type_raw === 'cluster' ? ($_POST['aaa_keyword_cluster'] ?? '') : ($_POST['aaa_keyword_single'] ?? ($_POST['aaa_keyword'] ?? ''))));
            $extra = sanitize_textarea_field(wp_unslash($_POST['aaa_extra_info'] ?? ''));
            $posted_cats = array_values(array_unique(array_filter(array_map('absint', (array) ($_POST['aaa_category_ids'] ?? [])))));
            $posted_cats = array_values(array_filter($posted_cats, function ($cid) { return term_exists($cid, 'category'); }));
            $category_id = $posted_cats[0] ?? 0;
            $category_ids_str = implode(',', $posted_cats);
            $post_type = sanitize_text_field($_POST['aaa_post_type'] ?? 'single');
            $cluster_count = min(5, max(2, absint($_POST['aaa_cluster_count'] ?? 5)));
            $author_id = get_current_user_id();
            $valid_category = !empty($posted_cats);

            if (!$valid_category || !$category_id) {
                echo "<div class='notice notice-error'><p>Silakan pilih minimal satu kategori artikel yang tersedia.</p></div>";
            } else {
                if ($post_type === 'cluster') {
                    // Logika Cluster Post
                    $cluster_keywords = AAA_Agents::generate_cluster_keywords($keyword, $cluster_count);
                    
                    if (is_wp_error($cluster_keywords)) {
                         echo "<div class='notice notice-error'><p>Gagal memproses Cluster Post: " . esc_html($cluster_keywords->get_error_message()) . "</p></div>";
                    } elseif (is_array($cluster_keywords)) {
                        $inserted_count = 0;
                        // Batasi sesuai pilihan, kalau-kalau model mengembalikan lebih banyak.
                        foreach (array_slice(array_values($cluster_keywords), 0, $cluster_count) as $ck) {
                            $clean_ck = sanitize_text_field($ck);
                            if (!empty($clean_ck) && !AAA_DB::has_active_keyword($clean_ck)) {
                                $cluster_extra = "Turunan dari Topik Utama: {$keyword}\n\n" . $extra;
                                $wpdb->insert($table, ['keyword' => $clean_ck, 'extra_info' => $cluster_extra, 'author_id' => $author_id, 'category_id' => $category_id, 'category_ids' => $category_ids_str, 'status' => 'pending']);
                                $inserted_count++;
                            }
                        }
                        echo "<div class='updated'><p>Berhasil membuat Cluster Post! <strong>{$inserted_count} tugas</strong> telah dimasukkan ke dalam antrean.</p></div>";
                    } else {
                        echo "<div class='notice notice-error'><p>Format respons dari Gemini tidak valid. Silakan coba lagi.</p></div>";
                    }
                } elseif ($post_type === 'news') {
                    // Mode Berita: satu artikel mentah menjadi tiga berita dengan sudut pandang berbeda.
                    $raw = trim(sanitize_textarea_field(wp_unslash($_POST['aaa_news_raw'] ?? '')));
                    $news_topic = sanitize_text_field(wp_unslash($_POST['aaa_news_topic'] ?? ''));
                    $news_status = sanitize_key($_POST['aaa_news_status'] ?? 'draft');
                    if (!in_array($news_status, ['draft', 'publish', 'future'], true)) $news_status = 'draft';
                    $news_date = '';
                    $date_ok = true;
                    if ($news_status === 'future') {
                        $d = sanitize_text_field(wp_unslash($_POST['aaa_news_date'] ?? ''));
                        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $d)) { $news_date = str_replace('T', ' ', $d) . ':00'; } else { $date_ok = false; }
                    }
                    if ($raw === '') {
                        echo "<div class='notice notice-error'><p>Artikel mentah wajib diisi.</p></div>";
                    } elseif (!$date_ok) {
                        echo "<div class='notice notice-error'><p>Isi tanggal dan jam terbit untuk status Terjadwal.</p></div>";
                    } else {
                        $made = AAA_News::enqueue([
                            'raw' => $raw, 'topic' => $news_topic, 'extra' => $extra, 'status' => $news_status, 'date' => $news_date,
                            'gap' => absint($_POST['aaa_news_gap'] ?? 60), 'author_id' => $author_id,
                            'category_id' => $category_id, 'category_ids' => $category_ids_str,
                        ]);
                        $labels = implode(', ', array_map(function ($a) { return $a[0]; }, AAA_News::angles()));
                        echo "<div class='updated'><p>Berhasil! <strong>" . (int) $made . " tugas berita</strong> masuk antrean (" . esc_html($labels) . ").</p></div>";
                    }
                } else {
                    // Logika Single Post (Bawaan)
                    if (AAA_DB::has_active_keyword($keyword)) {
                        echo "<div class='notice notice-warning'><p>Keyword ini sudah ada di antrean dan belum selesai, jadi tidak ditambahkan lagi.</p></div>";
                        $inserted = null;
                    } else {
                        $inserted = $wpdb->insert($table, ['keyword' => $keyword, 'extra_info' => $extra, 'author_id' => $author_id, 'category_id' => $category_id, 'category_ids' => $category_ids_str, 'status' => 'pending']);
                    }
                    if ($inserted === null) {
                        // sudah diberi tahu di atas
                    } elseif ($inserted) {
                        echo "<div class='updated'><p>Tugas berhasil dimasukkan ke dalam antrean.</p></div>";
                    } else {
                        echo "<div class='notice notice-error'><p>Tugas gagal disimpan. Silakan coba lagi.</p></div>";
                    }
                }
            }
        }


        if (isset($_POST['aaa_force_run']) && isset($_POST['aaa_force_nonce']) && wp_verify_nonce($_POST['aaa_force_nonce'], 'aaa_force_action')) {
            $start_time = microtime(true);
            $ran = class_exists('AAA_Cron') ? AAA_Cron::process_queue() : 0;
            $execution_time = round(microtime(true) - $start_time, 2);
            if ($ran) {
                echo "<div class='notice notice-success'><p><strong>Selesai!</strong> Tugas #" . (int) $ran . " diproses satu tahap dalam {$execution_time} detik.</p></div>";
            } else {
                echo "<div class='notice notice-info'><p>Tidak ada tahap yang dijalankan: antrean kosong, tugas sedang diproses pekerja lain, atau tugas sedang menunggu jeda.</p></div>";
            }
        }

        $tasks = $wpdb->get_results("SELECT * FROM $table ORDER BY created_at DESC LIMIT 10");
        $ajax_nonce = wp_create_nonce('aaa_status_nonce');
        ?>
        <div class="wrap">
            <h1>Sistem Multi-Agent AI Article</h1>
            <div style="display:flex; gap:20px; flex-wrap:wrap; margin-top:20px;">
                
                <div class="card" style="flex:1; min-width:300px; padding:20px;">
                    <h3>Konfigurasi</h3>
                    <form method="post">
                        <?php wp_nonce_field('aaa_save_settings'); ?>
                        <p>API Key: <input type="password" name="aaa_gemini_api" value="<?php echo esc_attr(get_option('aaa_gemini_api')); ?>" style="width:100%;" required></p>
                        <p>Model global: <?php echo AAA_Agent_Settings::model_select('aaa_gemini_model', get_option('aaa_gemini_model', 'gemini-1.5-flash'), false); ?></p>
                        <p class="description">Dipakai oleh agent yang tidak diberi model khusus. Atur model per agent di menu Pengaturan Agent.</p>
                        <p>Brand: <input type="text" name="aaa_brand_name" value="<?php echo esc_attr(get_option('aaa_brand_name')); ?>" style="width:100%;"></p>
                        <p>Audience: <input type="text" name="aaa_target_audience" value="<?php echo esc_attr(get_option('aaa_target_audience')); ?>" style="width:100%;"></p>
                        <p>Tone of Voice: <input type="text" name="aaa_tone_voice" value="<?php echo esc_attr(get_option('aaa_tone_voice')); ?>" style="width:100%;"></p>
                        <p>Mode Publikasi: 
                            <select name="aaa_autopublish" style="width:100%;">
                                <option value="draft" <?php selected(get_option('aaa_autopublish'), 'draft'); ?>>Simpan Draft</option>
                                <option value="publish" <?php selected(get_option('aaa_autopublish'), 'publish'); ?>>Auto Publish</option>
                            </select>
                        </p>
                        <p><label><input type="checkbox" name="aaa_humanizer_enabled" value="1" <?php checked(get_option('aaa_humanizer_enabled', '1'), '1'); ?>> Aktifkan Humanizer (hapus pola tulisan khas AI sebelum Quality Gate)</label></p>
                        <p><label><input type="checkbox" name="aaa_block_dup_title" value="1" <?php checked(get_option('aaa_block_dup_title', '1'), '1'); ?>> Cegah judul ganda (jika judul sudah ada, artikel baru disimpan sebagai draft)</label></p>
                        <p>Maks. artikel terbit per hari (0 = tanpa batas): <input type="number" name="aaa_max_per_day" min="0" max="500" value="<?php echo esc_attr((int) get_option('aaa_max_per_day', 0)); ?>" class="small-text"></p>
                        <p>Jeda minimal antar artikel terbit, menit (0 = tanpa jeda): <input type="number" name="aaa_min_interval" min="0" max="1440" value="<?php echo esc_attr((int) get_option('aaa_min_interval', 0)); ?>" class="small-text"></p>
                        <p class="description">Batas ini hanya berlaku untuk mode Auto Publish. Tugas yang menunggu kuota tetap di antrean dan diterbitkan otomatis saat kuota tersedia.</p>
                        <input type="submit" name="save_settings" class="button button-primary" value="Simpan Pengaturan">
                    </form>
                </div>

                <div class="card" style="flex:1; min-width:300px; padding:20px;">
                    <h3>Buat Artikel Baru</h3>
                    <form method="post">
                        <?php wp_nonce_field('aaa_add_task'); ?>
                        <input type="hidden" name="aaa_submit_token" value="<?php echo esc_attr(wp_generate_uuid4()); ?>">
                        <p>Mode:
                            <select name="aaa_post_type" id="aaa_mode" style="width:100%;">
                                <option value="single">Single Post (kata kunci target, 1 artikel)</option>
                                <option value="cluster">Cluster Post (topik utama, 2-5 artikel turunan)</option>
                                <option value="news">Berita (artikel mentah menjadi 3 berita)</option>
                            </select>
                        </p>

                        <div id="aaa_mode_single">
                            <p>Kata Kunci Target: <input type="text" name="aaa_keyword_single" id="aaa_keyword_single" required style="width:100%;"></p>
                            <p class="description">Satu artikel dibuat memakai kata kunci ini apa adanya.</p>
                        </div>

                        <div id="aaa_mode_cluster" style="display:none;">
                            <p>Topik Utama: <input type="text" name="aaa_keyword_cluster" id="aaa_keyword_cluster" disabled style="width:100%;"></p>
                            <p>Jumlah Artikel Cluster:
                                <select name="aaa_cluster_count" id="aaa_cluster_count" disabled style="width:100%;">
                                    <?php for ($i = 2; $i <= 5; $i++) : ?>
                                        <option value="<?php echo $i; ?>" <?php selected(5, $i); ?>><?php echo $i; ?> artikel</option>
                                    <?php endfor; ?>
                                </select>
                            </p>
                            <p class="description">Gemini membuat turunan kata kunci dari topik utama, lalu tiap turunan menjadi satu artikel di antrean.</p>
                        </div>

                        <div id="aaa_mode_news" style="display:none;">
                            <p>Topik atau label (opsional): <input type="text" name="aaa_news_topic" id="aaa_news_topic" disabled style="width:100%;"></p>
                            <p>Artikel mentah: <textarea name="aaa_news_raw" id="aaa_news_raw" rows="12" disabled style="width:100%;"></textarea></p>
                            <p>Status artikel:
                                <select name="aaa_news_status" id="aaa_news_status" disabled style="width:100%;">
                                    <option value="draft">Draft (ditinjau dulu)</option>
                                    <option value="publish">Langsung terbit</option>
                                    <option value="future">Terjadwal</option>
                                </select>
                            </p>
                            <div id="aaa_news_schedule" style="display:none;">
                                <p>Jadwal terbit artikel pertama: <input type="datetime-local" name="aaa_news_date" id="aaa_news_date" disabled style="width:100%;"></p>
                                <p>Jarak antar artikel (menit): <input type="number" name="aaa_news_gap" id="aaa_news_gap" min="0" max="1440" value="60" disabled></p>
                            </div>
                            <p class="description">Tiga berita dibuat dari satu artikel mentah dengan sudut: <?php echo esc_html(implode(', ', array_map(function ($a) { return $a[0]; }, AAA_News::angles()))); ?>. Hanya fakta dari artikel mentah yang dipakai. Jika hasil memuat angka yang tidak ada di sumber, artikel disimpan sebagai draft. Tone of Voice diatur di halaman utama; panjang, struktur, dan sudut pandang diatur di Pengaturan Berita.</p>
                        </div>

                        <p><strong>Kategori Artikel</strong> (pilih satu atau lebih)</p>
                        <div class="aaa-checklist" id="aaa_cats">
                            <?php foreach (get_categories(['hide_empty' => false, 'taxonomy' => 'category']) as $category) : ?>
                                <label><input type="checkbox" name="aaa_category_ids[]" value="<?php echo esc_attr($category->term_id); ?>"> <?php echo esc_html($category->name); ?></label>
                            <?php endforeach; ?>
                        </div>

                        <p>Informasi Tambahan / Brief: <textarea name="aaa_extra_info" rows="4" style="width:100%;"></textarea></p>
                        <input type="submit" name="aaa_add_task" class="button button-primary button-large" value="Masukkan Antrean" style="width:100%; height:40px; font-weight:bold;">
                    </form>
                    <script>
                    (function () {
                        var mode = document.getElementById('aaa_mode');
                        function el(id) { return document.getElementById(id); }
                        function toggle(id, on, req) { var n = el(id); if (!n) return; n.disabled = !on; if (req !== undefined) n.required = on && req; }
                        function syncSchedule() {
                            var on = mode.value === 'news' && el('aaa_news_status').value === 'future';
                            el('aaa_news_schedule').style.display = on ? '' : 'none';
                            toggle('aaa_news_date', on, true); toggle('aaa_news_gap', on);
                        }
                        function sync() {
                            var m = mode.value;
                            el('aaa_mode_single').style.display = m === 'single' ? '' : 'none';
                            el('aaa_mode_cluster').style.display = m === 'cluster' ? '' : 'none';
                            el('aaa_mode_news').style.display = m === 'news' ? '' : 'none';
                            toggle('aaa_keyword_single', m === 'single', true);
                            toggle('aaa_keyword_cluster', m === 'cluster', true);
                            toggle('aaa_cluster_count', m === 'cluster');
                            toggle('aaa_news_topic', m === 'news');
                            toggle('aaa_news_raw', m === 'news', true);
                            toggle('aaa_news_status', m === 'news');
                            syncSchedule();
                        }
                        mode.addEventListener('change', sync);
                        el('aaa_news_status').addEventListener('change', syncSchedule);
                        mode.form.addEventListener('submit', function (e) {
                            if (!document.querySelector('#aaa_cats input:checked')) { e.preventDefault(); alert('Pilih minimal satu kategori.'); }
                        });
                        sync();
                    })();
                    </script>
                </div>

            <!-- FITUR DEBUG -->
            <div style="margin-top:40px; padding:15px; background:#fff; border-left:4px solid #ffba00; box-shadow:0 1px 1px rgba(0,0,0,.04);">
                <h3 style="margin-top:0;">Mode Debugging</h3>
                <form method="post">
                    <?php wp_nonce_field('aaa_force_action', 'aaa_force_nonce'); ?>
                    <button type="submit" name="aaa_force_run" class="button button-secondary">
                        &#9658; Paksa Eksekusi 1 Tahap Sekarang
                    </button>
                </form>
            </div>

            <h2 style="margin-top:30px;">Status Antrean Live <span class="spinner" id="aaa_global_spinner" style="float:none; margin:0; visibility:hidden;"></span></h2>
            <table class="wp-list-table widefat fixed striped">
                <thead>
                    <tr><th style="width:50px;">ID</th><th style="width:30%;">Keyword</th><th>Status Multi-Agent</th><th style="width:150px;">Tanggal</th></tr>
                </thead>
                <tbody>
                    <?php if(empty($tasks)): ?>
                        <tr><td colspan="4">Belum ada tugas.</td></tr>
                    <?php else: ?>
                        <?php foreach($tasks as $t): 
                            $error_msg = '';
                            if ($t->status === 'failed') {
                                $dt = json_decode($t->agent_data, true);
                                $error_msg = isset($dt['error_reason']) ? $dt['error_reason'] : 'Koneksi API / Validasi Ditolak';
                            }
                        ?>
                        <tr id="task-row-<?php echo $t->id; ?>">
                            <td><?php echo $t->id; ?></td>
                            <td><strong><?php echo esc_html($t->keyword); ?></strong></td>
                            <td class="status-cell" data-task="<?php echo esc_attr(json_encode(['status' => $t->status, 'post_id' => $t->post_id, 'error_msg' => $error_msg])); ?>">
                                Menunggu inisialisasi...
                            </td>
                            <td><?php echo $t->created_at; ?></td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
            <p><a href="<?php echo esc_url(admin_url('admin.php?page=' . AAA_Queue_Admin::SLUG)); ?>">Lihat antrean lengkap, filter, dan aksi coba ulang &rarr;</a></p>
        </div>

        <script>
        document.addEventListener('DOMContentLoaded', function() {
            const ajaxurl = '<?php echo admin_url('admin-ajax.php'); ?>';
            const nonce = '<?php echo $ajax_nonce; ?>';
            const globalSpinner = document.getElementById('aaa_global_spinner');
            
            function renderStatusUI(task) {
                const spinner = '<span class="spinner is-active" style="float:none; margin:0; width:16px; height:16px; min-width:16px; display:inline-block; vertical-align:middle;"></span>';
                switch(task.status) {
                    case 'news_write': return `<span style="color:#2271b1;">${spinner} Penulis Berita sedang menulis</span>`;
                    case 'pending': return `<span style="color:#646970;">&#9202; Menunggu giliran / riset SERP...</span>`;
                    case 'agent_1': return `<span style="color:#2271b1;">${spinner} Agent 1 Sedang menyusun outline</span>`;
                    case 'agent_2': return `<span style="color:#2271b1;">${spinner} Agent 2 sedang menulis artikel</span>`;
                    case 'agent_3':
                    case 'agent_4': /* 'agent_4' = status lama dari tugas yang masih berjalan */
                        return `<span style="color:#2271b1;">${spinner} Agent 3 sedang mengecek kualitas SEO</span>`;
                    case 'humanizer': return `<span style="color:#2271b1;">${spinner} Agent mengerjakan revisi</span>`;
                    case 'visual_agent': return `<span style="color:#2271b1;">${spinner} Agent Visual sedang membuat gambar editorial</span>`;
                    case 'quality_gate': return `<span style="color:#2271b1;">${spinner} Agent 4 meninjau kualitas akhir</span>`;
                    case 'completed': return `<span style="color:#00a32a; font-weight:bold;">&#10004; Lulus & Selesai${task.post_id ? ` | <a href="<?php echo admin_url('post.php?action=edit&post='); ?>${task.post_id}" target="_blank">Edit Artikel</a>` : ''}</span>`;
                    case 'failed': return `<span style="color:#d63638; font-weight:bold;">&#10008; Gagal: ${task.error_msg || 'Validasi Ditolak'}</span>`;
                    default: return `<span style="color:#2271b1;">${spinner} ${task.status}</span>`;
                }
            }

            document.querySelectorAll('.status-cell').forEach(cell => {
                try {
                    const taskData = JSON.parse(cell.getAttribute('data-task'));
                    cell.innerHTML = renderStatusUI(taskData);
                } catch(e) {}
            });

            setInterval(() => {
                globalSpinner.style.visibility = 'visible';
                fetch(`${ajaxurl}?action=aaa_get_task_status&security=${nonce}`)
                    .then(res => res.json())
                    .then(res => {
                        globalSpinner.style.visibility = 'hidden';
                        if(res.success && res.data) {
                            res.data.forEach(task => {
                                const row = document.getElementById(`task-row-${task.id}`);
                                if(row) {
                                    const cell = row.querySelector('.status-cell');
                                    let currentData = {};
                                    try { currentData = JSON.parse(cell.getAttribute('data-task')); } catch(e) {}
                                    
                                    if(currentData.status !== task.status) {
                                        cell.setAttribute('data-task', JSON.stringify(task));
                                        cell.innerHTML = renderStatusUI(task);
                                        row.style.transition = "background-color 0.5s";
                                        row.style.backgroundColor = "rgba(34,113,177,.12)";
                                        setTimeout(() => { row.style.backgroundColor = ""; }, 1500);
                                    }
                                }
                            });
                        }
                    }).catch(() => globalSpinner.style.visibility = 'hidden');
            }, 5000);
        });
        </script>
        <?php
    }
}
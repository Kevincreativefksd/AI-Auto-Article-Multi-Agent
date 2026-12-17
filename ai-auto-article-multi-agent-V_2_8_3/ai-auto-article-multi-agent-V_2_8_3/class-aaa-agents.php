<?php
if (!defined('ABSPATH')) exit;

class AAA_Agents {

    // Model per tahap (opsi aaa_model_{tahap}); kosong = model global. Riset SERP butuh model yang mendukung Google Search.
    public static function model_for($stage) {
        $m = trim((string) get_option("aaa_model_$stage", ''));
        if ($m === '' && $stage === 'serp') $m = 'gemini-2.5-flash';
        return $m !== '' ? $m : null;
    }

    // Riset SERP sebelum Agent 1 (Gemini + Google Search grounding). Kegagalan tidak menggagalkan artikel.
    public static function run_serp_research($keyword) {
        $prompt = AAA_Prompts::render('serp', ['keyword' => $keyword]);
        return AAA_API::call_gemini($prompt, false, self::model_for('serp'), true, 'serp');
    }

    // Agent 1: SEO Researcher
    public static function run_agent_1($keyword, $extra_info, $serp = '') {
        $serp_block = empty($serp) ? '' : "Data riset SERP (gunakan sebagai acuan outline dan celah konten, jangan disalin mentah):\n{$serp}\n";
        $prompt = AAA_Prompts::render('agent_1', [
            'brand'      => get_option('aaa_brand_name', ''),
            'audience'   => get_option('aaa_target_audience', ''),
            'keyword'    => $keyword,
            'extra_info' => $extra_info,
            'serp'       => $serp_block,
        ]);
        return AAA_API::call_gemini($prompt, true, self::model_for('agent_1'), false, 'agent_1');
    }

    // Agent 2: Content Writer
    public static function run_agent_2($keyword, $agent_1_data, $extra_info = '') {
        $prompt = AAA_Prompts::render('agent_2', [
            'brand'      => get_option('aaa_brand_name', ''),
            'audience'   => get_option('aaa_target_audience', ''),
            'tone'       => get_option('aaa_tone_voice', ''),
            'extra_info' => trim((string) $extra_info),
            'keyword'    => $keyword,
            'outline'    => wp_json_encode($agent_1_data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'home_url'   => home_url('/'),
        ]);
        return AAA_API::call_gemini($prompt, false, self::model_for('agent_2'), false, 'agent_2');
    }

    // Agent 3: SEO Editor
    public static function run_agent_3($html_content, $keyword) {
        $prompt = AAA_Prompts::render('agent_3', ['keyword' => $keyword, 'html' => $html_content]);
        return AAA_API::call_gemini($prompt, true, self::model_for('agent_3'), false, 'agent_3');
    }

    // Kategori tugas: daftar category_ids (koma) bila ada, jika tidak category_id tunggal lama.
    private static function task_categories($task) {
        $cats = [];
        if ($task && !empty($task->category_ids)) {
            $cats = array_filter(array_map('absint', explode(',', $task->category_ids)));
        }
        if (empty($cats) && $task && !empty($task->category_id)) {
            $cats = [absint($task->category_id)];
        }
        return array_values(array_unique($cats));
    }

    // Tag dari AI bisa berupa array, string "a, b", atau berisi elemen non-teks: selalu jadikan array string bersih.
    public static function normalize_tags($raw) {
        if (is_string($raw)) $raw = preg_split('/[,|]/', $raw);
        $out = [];
        foreach ((array) $raw as $tag) {
            if (!is_scalar($tag)) continue;
            $tag = trim(str_replace('#', '', sanitize_text_field((string) $tag)));
            if ($tag !== '') $out[] = $tag;
        }
        return array_values(array_unique($out));
    }

    // Validasi bentuk keluaran SEO Editor. Mengembalikan array bersih, atau WP_Error('json_error') agar tahap dicoba ulang.
    public static function normalize_seo_result($res) {
        if (!is_array($res)) return new WP_Error('json_error', 'Respons agent bukan objek JSON.');
        $html = $res['revised_html'] ?? '';
        if (is_array($html)) $html = implode("\n", array_filter($html, 'is_scalar'));
        if (!is_string($html) || trim($html) === '') {
            return new WP_Error('json_error', 'Agent tidak mengembalikan revised_html.');
        }
        $meta = (isset($res['meta_desc']) && is_scalar($res['meta_desc'])) ? sanitize_text_field((string) $res['meta_desc']) : '';
        return array_merge($res, [
            'revised_html' => $html,
            'meta_desc'    => $meta,
            'tags'         => self::normalize_tags($res['tags'] ?? []),
        ]);
    }

    // Post dengan judul sama yang sudah ada (terbit, terjadwal, draft, menunggu review). Mengembalikan ID atau 0.
    private static function find_duplicate_title($title) {
        $title = trim((string) $title);
        if ($title === '') return 0;
        $found = get_posts([
            'post_type'      => 'post',
            'post_status'    => ['publish', 'future', 'draft', 'pending', 'private'],
            'title'          => $title,
            'posts_per_page' => 1,
            'fields'         => 'ids',
            'no_found_rows'  => true,
        ]);
        return !empty($found) ? (int) $found[0] : 0;
    }

    // Cari post yang sudah dibuat untuk tugas ini: lewat kolom post_id tugas, lalu meta _aaa_task_id.
    private static function find_existing_post($task_id, $task = null) {
        $task_id = (int) $task_id;
        if ($task_id <= 0) return 0;
        if ($task && !empty($task->post_id)) {
            $p = get_post((int) $task->post_id);
            if ($p && $p->post_status !== 'trash') return (int) $p->ID;
        }
        $found = get_posts([
            'post_type'      => 'any',
            'post_status'    => 'any',
            'meta_key'       => '_aaa_task_id',
            'meta_value'     => $task_id,
            'posts_per_page' => 1,
            'fields'         => 'ids',
            'no_found_rows'  => true,
        ]);
        return !empty($found) ? (int) $found[0] : 0;
    }

    // Agent 4: Quality Gate (PHP Logic)
    public static function run_agent_4_quality_gate($task_id, $agent_data, $task = null) {
        $seo_edit = $agent_data['agent_3'] ?? [];
        $keyword = $agent_data['keyword'];

        // Idempoten: bila tugas ini sudah pernah menghasilkan post, pakai post itu (jangan buat lagi).
        $existing_id = self::find_existing_post($task_id, $task);
        if ($existing_id) return $existing_id;

        // Kriteria Kelulusan
        if (empty($seo_edit['revised_html'])) {
            return new WP_Error('qa_failed', 'Gagal Publikasi: Konten HTML hasil revisi kosong.');
        }

        // Gunakan versi humanizer jika tersedia dan lolos validasi; jika tidak, pakai hasil SEO Editor.
        $final_html = !empty($agent_data['humanized_html']) ? $agent_data['humanized_html'] : $seo_edit['revised_html'];

        // Visual Content Agent: sisipkan gambar di awal artikel bila diaktifkan (aman; kegagalan tidak menghentikan publikasi).
        if (class_exists('AAA_Visual_Agent')) { $final_html = AAA_Visual_Agent::maybe_prepend_image($final_html, $agent_data); }

        // Publikasi Otomatis (Atau Draft)
        $post_status = get_option('aaa_autopublish', 'draft');
        $title = ucfirst($keyword);
        $schedule = [];
        if (!empty($agent_data['news']) && is_array($agent_data['news'])) {
            $news = $agent_data['news'];
            // Keyword semantik = judul post (satu sumber). Tugas lama tanpa keyword memakai judul tersimpan.
            if (!empty($news['keyword'])) { $title = $news['keyword']; } elseif (!empty($news['title'])) { $title = $news['title']; }
            $ps = $news['status'] ?? 'draft';
            $post_status = in_array($ps, ['draft', 'publish', 'future'], true) ? $ps : 'draft';
            // Angka yang tidak ada di artikel mentah: jangan terbit otomatis, minta tinjauan manusia.
            if (!empty($news['unverified'])) $post_status = 'draft';
            if ($post_status === 'future' && !empty($news['date'])) {
                $schedule = ['post_date' => $news['date'], 'post_date_gmt' => get_gmt_from_date($news['date'])];
            }
        }
        
        // Judul sama dengan post yang sudah ada: jangan terbit otomatis, simpan sebagai draft untuk ditinjau.
        $dup_note = '';
        if ($post_status !== 'draft' && get_option('aaa_block_dup_title', '1') === '1') {
            $dup_id = self::find_duplicate_title($title);
            if ($dup_id) {
                $post_status = 'draft';
                $schedule = [];
                $dup_note = 'Judul sama dengan post #' . $dup_id . ' yang sudah ada. Artikel disimpan sebagai draft untuk ditinjau.';
            }
        }

        $postarr = [
            'post_title'   => $title,
            'post_content' => $final_html,
            'post_status'  => $post_status,
            'post_author'  => ($task && !empty($task->author_id)) ? absint($task->author_id) : (get_current_user_id() ?: absint(get_option('aaa_default_author', 1))),
            'post_excerpt' => isset($seo_edit['meta_desc']) ? sanitize_text_field($seo_edit['meta_desc']) : '',
            'post_category' => self::task_categories($task),
            // meta_input disimpan WordPress tepat setelah baris post dibuat dan SEBELUM hook save_post
            // (Rank Math, cache, dll.), sehingga tanda tugas ada walau proses mati di dalam hook plugin lain.
            'meta_input'   => ['_aaa_task_id' => (int) $task_id],
        ];
        $post_id = wp_insert_post(array_merge($postarr, $schedule), true);
        if (is_wp_error($post_id) || !$post_id) return $post_id ?: new WP_Error('qa_failed', 'wp_insert_post gagal tanpa pesan.');

        // Catat segera dan tandai tugas selesai: artikel sudah terbit, apa pun yang gagal sesudah ini
        // (tag, gambar unggulan) tidak boleh membuat tugas diulang dan menerbitkan artikel kedua.
        global $wpdb;
        $done_cols = ['post_id' => (int) $post_id, 'status' => 'completed'];
        if ($dup_note !== '') $done_cols['last_error'] = $dup_note;
        $wpdb->update(AAA_DB::get_table_name(), $done_cols, ['id' => (int) $task_id]);

        // Langkah pelengkap: kegagalan di sini hanya dicatat, tidak pernah menggagalkan tugas.
        try {
            // Visual Content Agent: hubungkan attachment ke artikel dan jadikan Featured Image.
            if (class_exists('AAA_Visual_Agent')) { AAA_Visual_Agent::finalize_post($post_id, $agent_data); }

            // Tag dari AI bisa berupa array, string "a, b", atau berisi elemen non-teks: normalkan dulu.
            $raw_tags = !empty($seo_edit['tags']) ? $seo_edit['tags'] : (!empty($agent_data['legacy_tags']) ? $agent_data['legacy_tags'] : []);
            $clean_tags = self::normalize_tags($raw_tags);
            if (!empty($clean_tags)) wp_set_post_tags($post_id, $clean_tags, false);
        } catch (\Throwable $e) {
            $wpdb->update(AAA_DB::get_table_name(), ['last_error' => mb_substr('Post terbit (ID ' . (int) $post_id . '), tahap tambahan gagal: ' . $e->getMessage(), 0, 500)], ['id' => (int) $task_id]);
        }

        return $post_id;
    }
    
        // Agent Khusus: Cluster Keyword Generator
    public static function generate_cluster_keywords($keyword, $count = 5) {
        $count = min(5, max(2, (int) $count));
        $prompt = AAA_Prompts::render('cluster', ['keyword' => $keyword, 'count' => $count]);
        return AAA_API::call_gemini($prompt, true, self::model_for('cluster'), false, 'cluster');
    }

}
<?php
if (!defined('ABSPATH')) exit;

class AAA_DB {
    const DB_VERSION = '2.8.0';

    public static function get_table_name() {
        global $wpdb;
        return $wpdb->prefix . 'aaa_tasks';
    }

    public static function create_table() {
        global $wpdb;
        $table_name = self::get_table_name();
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE $table_name (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            keyword varchar(255) NOT NULL,
            extra_info text,
            author_id bigint(20) unsigned NOT NULL DEFAULT 0,
            category_id bigint(20) unsigned NOT NULL DEFAULT 0,
            status varchar(50) NOT NULL DEFAULT 'pending',
            agent_data longtext,
            post_id bigint(20) DEFAULT NULL,
            attempts int(11) NOT NULL DEFAULT 0,
            run_count int(11) NOT NULL DEFAULT 0,
            last_error text,
            category_ids text,
            stage_started_at datetime DEFAULT NULL,
            retry_after datetime DEFAULT NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY  (id)
        ) $charset_collate;";

        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        dbDelta($sql);
    }

    // Keyword dibandingkan tanpa peduli huruf besar/kecil dan spasi ganda.
    public static function normalize_keyword($keyword) {
        $kw = preg_replace('/\s+/u', ' ', trim((string) $keyword));
        return function_exists('mb_strtolower') ? mb_strtolower($kw, 'UTF-8') : strtolower($kw);
    }

    // Apakah sudah ada tugas dengan keyword sama yang belum selesai (mencegah tugas ganda).
    public static function has_active_keyword($keyword) {
        global $wpdb;
        $t = self::get_table_name();
        $needle = self::normalize_keyword($keyword);
        if ($needle === '') return false;
        $rows = $wpdb->get_col("SELECT keyword FROM $t WHERE status NOT IN ('completed','failed')");
        foreach ((array) $rows as $r) {
            if (self::normalize_keyword($r) === $needle) return true;
        }
        return false;
    }

    // Migrasi aman untuk instalasi lama (activation hook tidak jalan saat update).
    public static function maybe_upgrade() {
        if (get_option('aaa_db_version') !== self::DB_VERSION) {
            self::create_table();
            update_option('aaa_db_version', self::DB_VERSION);
        }
        // Token pemicu cron eksternal (endpoint REST /wp-json/aaa/v1/tick).
        if (!get_option('aaa_cron_token')) {
            add_option('aaa_cron_token', wp_generate_password(32, false, false), '', 'no');
        }
    }
}

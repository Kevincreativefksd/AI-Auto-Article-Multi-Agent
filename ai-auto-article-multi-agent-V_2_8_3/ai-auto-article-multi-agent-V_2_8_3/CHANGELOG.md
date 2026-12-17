# Changelog

Riwayat perubahan plugin **AI Auto Article Gemini Pro (Multi-Agent)**.
Format mengikuti [Keep a Changelog](https://keepachangelog.com/id-ID/1.1.0/). Basis awal: versi 2.3.0.

## [2.8.3] - 2026-12-17

### Ditambahkan
- Pilihan level berpikir untuk setiap agent, termasuk Berita.

### Diubah
- Batas waktu panggilan Gemini 60 menjadi 150 detik.
- Batas token keluaran model Gemini 3 ke atas 8000 menjadi 32000.

## [2.8.2] - 2026-12-17

### Diperbaiki
- Simpan di halaman Pengaturan Agent: isi prompt dikirim dalam base64 untuk menghindari 403 dari firewall server.
- Teks "Format output" di Pengaturan Agent tidak lagi meluber.

## [2.8.1] - 2026-12-13

### Diperbaiki
- Tabel di halaman Antrean rusak di layar sempit atau mode desktop di HP: kolom Keyword dan Error terakhir menyempit hingga satu huruf per baris. Tabel kini memakai lebar kolom otomatis dengan lebar minimum, dan bisa digeser menyamping bila layar tidak cukup lebar.
- Waktu di halaman Antrean (cron terakhir, lama di tahap, menunggu) selalu berbahasa Indonesia, bukan mengikuti bahasa situs.

## [2.8.0] - 2026-12-11

### Diubah
- **Tampilan admin kembali minimalis bergaya WordPress.** Tema blueprint (latar biru, grid, huruf monospace) dihapus dari semua halaman plugin. CSS tambahan kini hanya untuk beberapa kelas milik plugin dan memakai palet bawaan WordPress.

### Ditambahkan
- **Endpoint REST pemicu cron** `GET/POST /wp-json/aaa/v1/tick?key=TOKEN` dengan token yang bisa dibuat ulang. URL ditampilkan di halaman Antrean. Pemicu lama via `wp-cron.php` tetap didukung.
- **Watchdog:** tahap yang dijalankan berulang tanpa maju (default 8 kali, opsi `aaa_max_runs`) ditandai gagal dengan pesan jelas, bukan diulang selamanya. Counter direset setiap kali tahap maju.
- **Backoff untuk error sementara dan rate limit API:** jeda 30 detik, 2 menit, 5 menit, 10 menit; batas kuota (HTTP 429) minimal 3 menit. Tugas yang menunggu tidak memblokir tugas lain.
- **Validasi bentuk keluaran SEO Editor** (tags harus array, `revised_html` harus teks tak kosong); keluaran tidak valid dicoba ulang dengan backoff.
- **Hasil tahap tidak dihitung ulang:** Agent 1, 2, dan 3 melewati panggilan API bila hasilnya sudah tersimpan.
- **Pencegahan duplikat:** perbandingan keyword tanpa peduli huruf besar/kecil dan spasi ganda; judul yang sudah ada membuat artikel baru disimpan sebagai draft (pengaturan *Cegah judul ganda*); batas artikel terbit per hari dan jeda minimal antar artikel (khusus Auto Publish).
- **Dashboard Antrean:** panel kesehatan (cron terakhir, tugas aktif, selesai hari ini, tugas gagal, tugas yang sedang diproses), peringatan bila cron tidak terpicu, kolom tahap, percobaan, lama di tahap, error terakhir, dan tautan post, filter status, paginasi 25 per halaman, serta aksi massal *Coba ulang semua yang gagal* dan *Bersihkan tugas selesai*.
- Kolom database baru: `run_count`, `stage_started_at`, `retry_after` (migrasi otomatis, `aaa_db_version` 2.8.0).
- `tests/queue-selftest.php`: uji CLI sederhana untuk normalisasi tag, validasi keluaran, perbandingan keyword, idempotensi Quality Gate, dan pengecekan judul ganda.

### Diperbaiki
- Pemrosesan lewat wp-cron kini berjalan di `wp_loaded`, bukan `plugins_loaded`. Sebelumnya `wp_insert_post()` dipanggil saat plugin lain (Rank Math, cache) belum selesai diinisialisasi, sehingga hook `save_post` mereka dapat mati di tengah proses.
- Penyimpanan `agent_data` memakai JSON yang toleran terhadap karakter UTF-8 rusak, sehingga data tahap tidak tersimpan kosong.
- Tombol *Paksa Eksekusi* kini melaporkan tugas yang diproses, atau alasan tidak ada yang dijalankan.

## [2.7.3] - 2026-12-10

### Diperbaiki
- **Tugas macet di "Agent 4 meninjau kualitas akhir" sambil menerbitkan artikel berulang.** Quality Gate kini menandai tugas `completed` dan mencatat `post_id` segera setelah post terbentuk, sebelum tag dan gambar unggulan diproses. Kegagalan di langkah pelengkap itu hanya dicatat di *Error terakhir*, tidak lagi mengulang tugas.
- Tanda tugas (`_aaa_task_id`) disimpan lewat `meta_input` saat `wp_insert_post()`, sehingga ada sebelum hook `save_post` plugin lain berjalan.
- Tag dari AI dinormalkan (array, string "a, b", atau elemen non-teks) sebelum `wp_set_post_tags()`.
- Fatal error saat memproses tugas kini dicatat ke kolom *Error terakhir* pada halaman Antrean untuk memudahkan diagnosis.

## [2.7.2] - 2026-12-10

### Diperbaiki
- **Artikel terbit ganda dengan keyword sama padahal tugas belum selesai.** Penyebab: `process_queue()` tidak mengunci tugas, sehingga beberapa request (wp-cron eksternal, jadwal internal, tombol manual) bisa memproses tugas yang sama, dan Quality Gate membuat post baru setiap kali dijalankan.
- `AAA_Cron::process_queue()` kini memakai kunci per tugas (`aaa_task_lock_{id}`, TTL 10 menit), membaca ulang status setelah memegang kunci, dan hanya berjalan sekali per request.
- Quality Gate kini idempoten: memeriksa `post_id` tugas dan post meta `_aaa_task_id` sebelum membuat post, lalu langsung mencatat `post_id` dan meta begitu post terbentuk (sebelum gambar dan tag diproses).
- Form tambah tugas: token sekali pakai mencegah pengiriman ganda saat halaman di-refresh atau tombol diklik dua kali.
- Keyword yang sudah ada di antrean dan belum selesai tidak ditambahkan lagi (mode Single dan Cluster).

### Catatan
- Tanpa perubahan struktur database. Post ganda yang sudah ada tidak dihapus otomatis; hapus manual lalu pastikan tugas menggantung ditutup atau dicoba ulang dari halaman Antrean.

## [2.7.1] - 2026-11-23

### Ditambahkan
- **Semantic Keyword Generator untuk Mode Berita** (`AAA_News::generate_keywords()`): satu panggilan Gemini (model Penulis Berita) membaca artikel mentah dan menghasilkan tiga keyword berita yang berbeda, satu per sudut pandang, dengan bahasa jurnalistik dan hanya berdasar fakta artikel mentah. Keyword dibuat dan disimpan sebelum tugas penulisan masuk antrean.
- Fallback aman bila generator gagal atau hasilnya tidak valid (kosong, terlalu pendek atau panjang, hanya label sudut, atau kembar): keyword memakai topik editor atau baris pertama artikel mentah dengan awalan "Fakta utama:", "Dampak:", "Latar belakang:". Kegagalan dicatat lewat `error_log` (saat `WP_DEBUG` aktif) dan di `agent_data` (`keyword_source`, `keyword_note`). Tidak ada fakta baru yang dibuat.

### Diubah
- Kolom `keyword` tugas berita kini berisi keyword semantik, bukan lagi "topik [Label sudut]".
- Judul post WordPress, judul pada Featured Image, dan kata kunci Humanizer memakai keyword tersebut secara identik (satu sumber data). Judul dari JSON Penulis Berita tidak lagi dipakai untuk tugas baru; tag `<h1>` di isi berita dibuang agar judul hanya satu.
- Prompt Penulis Berita yang tersimpan tidak diubah; keyword ditambahkan ke prompt saat berjalan.

### Kompatibilitas
- Tanpa perubahan struktur database. Tugas berita lama (tanpa keyword semantik) tetap berjalan dengan judul dan keyword lama.

## [2.7.0] - 2026-11-23

### Ditambahkan
- **Halaman Pengaturan Berita** (kelas baru `AAA_News_Settings`) khusus agent berita: model, prompt, panjang tulisan (kata minimum dan maksimum), struktur (piramida terbalik, kronologis, per topik), pilihan subjudul H2, catatan struktur, dan tiga sudut pandang.
- Placeholder prompt berita baru: `{tone}`, `{length}`, `{structure}`.

### Diubah
- **Gaya bahasa berita kini memakai Tone of Voice** dari halaman utama plugin, diterapkan apa adanya. Kolom "Gaya website" dihapus; opsi lama `aaa_news_style` tidak dipakai lagi. Placeholder `{style}` tetap diterima sebagai alias `{tone}` agar prompt yang sudah disimpan tidak rusak.
- Kartu Penulis Berita dipindahkan dari Pengaturan Agent ke Pengaturan Berita. Pengaturan model, prompt, dan sudut pandang yang sudah tersimpan tetap terbaca karena nama opsinya tidak berubah.
- Aturan fakta pada prompt berita tidak lagi memaksa netralitas: hanya melarang klaim, prediksi, dan kesimpulan yang tidak didukung artikel mentah, sedangkan cara penyampaian mengikuti Tone of Voice.
- Catatan berita pada Humanizer mempertahankan tone of voice situs, tidak lagi menetralkan nada.

### Catatan
- Panjang tulisan adalah arahan di prompt, bukan batas yang dipaksa plugin. Berita tidak diperpanjang dengan fakta di luar artikel mentah.

## [2.6.1] - 2026-11-23

### Diubah
- **Mode Berita kini melewati Humanizer** (jika Humanizer diaktifkan), setelah Penulis Berita dan sebelum Visual Agent atau Quality Gate. SEO Editor tetap dilewati.
- Humanizer menerima parameter opsional `$mode`. Pada mode `news`, catatan khusus ditambahkan ke prompt agar tidak menambah H1, CTA beranda, atau FAQ (aturan bawaan Humanizer untuk artikel SEO) dan tidak menambah atau mengubah fakta.
- Humanizer memakai topik berita (bukan label tugas) sebagai kata kunci.
- Hasil Humanizer pada berita **ditolak** jika menambah angka baru dibanding tulisan sebelumnya; alasannya dicatat di data tugas dan artikel memakai versi sebelum humanisasi.
- Prompt bawaan Penulis Berita tidak lagi memakai `<blockquote>` karena Humanizer hanya mengizinkan h1, h2, h3, p, ul, ol, li, strong, em, a.

## [2.6.0] - 2026-11-23

### Ditambahkan
- **Mode Berita** pada dropdown *Mode* (kelas baru `AAA_News`): tempel artikel mentah, plugin menulis ulang dengan gaya website. Satu artikel mentah menghasilkan **tiga tugas antrean**, masing-masing dengan sudut pandang dan judul berbeda (bawaan: Ringkasan, Dampak, Latar belakang).
- **Status per tugas**: Draft, Langsung terbit, atau Terjadwal (tanggal dan jam artikel pertama, serta jarak antar artikel dalam menit).
- **Kartu "Penulis Berita" di Pengaturan Agent**: model, prompt yang bisa diedit (placeholder `{raw}`, `{angle}`, `{angle_label}`, `{style}`, `{topic}`, `{brand}`, `{audience}`, `{extra_info}`), kolom *Gaya website* (tone, panjang, struktur), dan tiga sudut pandang yang bisa diubah nama dan instruksinya.
- **Aturan fakta ketat** pada prompt bawaan: hanya fakta dari artikel mentah, tanpa tambahan angka, nama, atau kutipan baru.
- **Pemeriksaan angka otomatis**: angka (2 digit atau lebih) di hasil tulisan yang tidak ada di artikel mentah ditandai, artikel dipaksa tersimpan sebagai draft, dan peringatan muncul di kolom *Error terakhir* pada halaman Antrean. Pemeriksaan ini hanya mencakup angka, bukan nama atau klaim lain, sehingga tinjauan manusia tetap diperlukan.
- Tahap antrean baru `news_write`.

### Diubah
- Alur Berita melewati Visual Agent (bila aktif) dan Quality Gate, tetapi melewati SEO Editor dan Humanizer karena keduanya dirancang untuk artikel SEO (FAQ, CTA, hyperlink beranda).
- Quality Gate memakai judul hasil penulis berita, status, dan jadwal per tugas bila tugas bertipe berita.
- Artikel mentah dihapus dari data tugas setelah berhasil ditulis untuk menghemat ruang database.

### Catatan
- Setiap tugas menulis secara terpisah, sehingga ketiga judul dijaga berbeda lewat sudut pandang, bukan dibandingkan satu sama lain.
- Artikel mentah dibatasi 30.000 karakter dan dibersihkan dari tag HTML.

## [2.5.0] - 2026-11-22

### Ditambahkan
- **Menu Pengaturan Agent** (kelas baru `AAA_Agent_Settings`) untuk mengatur setiap agent dari satu halaman.
- **Model hybrid per agent lewat dropdown**: Riset SERP, Agent 1, Agent 2, Agent 3, Humanizer, Generator Cluster, dan Visual Agent. Pilihan "Ikuti model global" tetap tersedia.
- **Tombol "Muat daftar model dari API"** (`AAA_API::refresh_models()`) yang mengambil model Gemini berkemampuan `generateContent` dan menyimpannya di opsi `aaa_model_list`. Jika belum dimuat atau gagal, daftar bawaan dipakai.
- **Edit prompt per agent** (kelas baru `AAA_Prompts`) untuk Riset SERP, Agent 1, 2, 3, Humanizer, dan Generator Cluster:
  - Placeholder seperti `{keyword}`, `{outline}`, `{html}` diganti saat dijalankan.
  - Placeholder wajib divalidasi saat simpan; prompt yang tidak lengkap ditolak dan prompt sebelumnya dipertahankan.
  - Format output (struktur JSON dan pemisah `###`) ditambahkan otomatis di akhir prompt agar hasil tetap bisa diproses.
  - Tombol "Pakai prompt bawaan" dan penanda status *bawaan* atau *disesuaikan*. Prompt yang identik dengan bawaan disimpan kosong sehingga ikut pembaruan bawaan.
- **Kategori ganda**: artikel dapat dimasukkan ke lebih dari satu kategori (checkbox, minimal satu). Kolom baru `category_ids` pada tabel antrean.

### Diubah
- Model global di halaman utama kini berupa dropdown.
- Pengaturan model, riset SERP, dan batas percobaan dipindahkan dari halaman Antrean ke Pengaturan Agent. Menu "Antrean & Model" menjadi "Antrean".
- Agent 3: struktur JSON output kini berada di akhir prompt, bukan di tengah.
- Tema blueprint dengan kontras lebih tinggi antar elemen (latar, panel, kolom isian, tombol, status). Heading memakai huruf biasa, bukan huruf kapital.
- `AAA_Humanizer::rules()` menjadi `default_rules()` (public) agar dapat dipakai sebagai prompt bawaan.
- Versi database naik ke `2.5.0` (migrasi otomatis).

### Catatan
- Prompt Agent 1 hanya memakai data riset SERP jika memuat placeholder `{serp}`.
- Prompt Visual Agent tidak dapat diedit karena formatnya terikat renderer gambar.

## [2.4.2] - 2026-11-22

### Diubah
- **Mode Single Post dan Cluster Post dipisah** lewat dropdown *Mode*:
  - *Single Post*: kolom *Kata Kunci Target*, satu artikel dengan kata kunci apa adanya.
  - *Cluster Post*: kolom *Topik Utama* dan pilihan jumlah artikel.
- Kolom mode yang tidak aktif disembunyikan dan dinonaktifkan; server mengambil kata kunci sesuai mode.

## [2.4.1] - 2026-11-22

### Ditambahkan
- **Pilihan jumlah artikel Cluster Post (2 sampai 5, bawaan 5).** `AAA_Agents::generate_cluster_keywords($keyword, $count = 5)` meminta jumlah turunan sesuai pilihan, dan hasil dipotong sesuai pilihan bila model mengembalikan lebih banyak.

## [2.4.0] - 2026-11-22

### Ditambahkan
- **Riset SERP** sebelum Agent 1 memakai Gemini dengan Google Search grounding dan API key yang sama. Hasilnya dimasukkan ke prompt Agent 1. Kegagalan riset tidak menggagalkan artikel; alasannya disimpan di `serp_note`. Status `pending` kini menjalankan riset lalu lanjut ke status `agent_1`.
- **Model per tahap** (opsi `aaa_model_{tahap}`); kosong berarti memakai model global.
- **Retry otomatis** untuk error sementara (`http_request_failed`, `api_error`, `empty_response`, `json_error`) hingga batas `aaa_max_retries` (bawaan 3).
- **Dashboard antrean** dengan tombol Coba ulang, Batalkan, dan Hapus (dilindungi nonce dan pemeriksaan hak akses).
- Kolom `attempts` dan `last_error` pada tabel antrean, dengan migrasi otomatis (`AAA_DB::maybe_upgrade()`, opsi `aaa_db_version`).
- **Tema blueprint minimalism** untuk semua halaman admin plugin.
- `AAA_API::call_gemini()` menerima parameter opsional `$model` dan `$grounded`.

### Diperbaiki
- Saat tugas gagal, `agent_data` tidak lagi ditimpa hanya dengan alasan error, sehingga hasil tahap sebelumnya tidak hilang dan tugas bisa dicoba ulang dari tahap yang gagal.

### Keamanan
- `sslverify` pada panggilan API Gemini diaktifkan (`true`).

## Catatan upgrade
- Nama plugin dan class sama di semua versi. Nonaktifkan dan hapus versi lama sebelum memasang yang baru; jika tidak, terjadi fatal error karena class dimuat dua kali. Data dan pengaturan tidak ikut terhapus.
- Setelah aktivasi pertama, pastikan tabel antrean memiliki kolom `attempts`, `last_error`, dan `category_ids`.
- Riset SERP membutuhkan model yang mendukung Google Search (bawaan `gemini-2.5-flash`). Ubah di Pengaturan Agent bila perlu.
- Jika hosting Anda bermasalah dengan sertifikat SSL, panggilan API dapat gagal setelah `sslverify` diaktifkan.

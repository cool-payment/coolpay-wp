# CoolPay for WooCommerce

Plugin resmi CoolPay untuk WooCommerce. Pelanggan membayar pesanan dengan QRIS atau Virtual Account lewat popup CoolPay. Status pesanan diperbarui otomatis oleh server toko Anda dari callback CoolPay yang ditandatangani, bukan dari browser pelanggan.

- Mendukung checkout klasik (shortcode) dan checkout blok (Cart dan Checkout block).
- Mendukung penyimpanan pesanan HPOS.
- Pasangan kunci sandbox dan live bisa disimpan sekaligus, lalu Anda memilih mode aktif (**Mode uji** atau **Live**). Pembayaran uji tidak pernah melunasi pesanan saat toko dalam mode Live.
- Pengecekan cadangan setiap 10 menit untuk pesanan yang callback-nya tidak sampai.
- Terjemahan Bahasa Indonesia sudah disertakan.

## Kebutuhan

| | Minimal |
|---|---|
| WordPress | 6.4 |
| WooCommerce | 8.5 |
| PHP | 7.4 |
| Mata uang toko | Rupiah (IDR) |
| Total pesanan | Rp 10.000 sampai Rp 100.000.000 |

Anda juga perlu akun merchant CoolPay. Kunci rahasia dan callback secret untuk mode sandbox dan live ada di Dashboard CoolPay, menu **Integrasi**.

## Pemasangan

1. Pasang dan aktifkan WooCommerce. Pastikan mata uang toko **Rupiah Indonesia (Rp)** di WooCommerce, Pengaturan, Umum.
2. Buka Plugin, Tambah Baru, Unggah Plugin. Pilih file `coolpay-for-woocommerce-<versi>.zip`, lalu aktifkan.
3. Buka WooCommerce, Pengaturan, Pembayaran, **CoolPay**.

Pakai file zip rilis, bukan salinan repo ini. Zip rilis sudah berisi folder `vendor/` (library CoolPay untuk PHP).

## Pengaturan

| Kolom | Keterangan |
|---|---|
| Aktifkan CoolPay | Menampilkan CoolPay di checkout. Jika dimatikan, callback, cek status di halaman terima kasih, dan pengecekan cadangan tetap berjalan untuk pesanan yang sedang menunggu pembayaran. |
| Judul, Deskripsi | Teks yang dilihat pelanggan. Bawaan: "Bayar dengan CoolPay", "QRIS dan Virtual Account". |
| Mode | **Mode uji** (pembayaran uji) atau **Live** (uang sungguhan). Sesi checkout dibuat dengan kunci mode ini, dan hanya callback mode ini yang bisa mengubah pesanan. |
| Secret key uji, Callback secret uji | Diawali `cp_test_sk_` dan `cp_test_whsec_`. |
| Secret key live, Callback secret live | Diawali `cp_live_sk_` dan `cp_live_whsec_`. |

Untuk keempat kolom secret: setelah disimpan, hanya awalan dan 4 karakter terakhir yang ditampilkan. Biarkan kosong untuk tetap memakai nilai yang tersimpan, atau centang **Hapus** untuk menghapusnya. Kunci dengan awalan mode lain ditolak.

| Kolom | Keterangan |
|---|---|
| Kode merchant | Hanya dibaca, tidak perlu diisi. Diambil dari callback yang tanda tangannya sudah diperiksa. Callback dengan kode merchant lain tetap diproses, karena tanda tangannya membuktikan callback itu milik akun Anda. Namun callback itu dicatat di log dan muncul peringatan di admin. |
| URL callback | Hanya dibaca. Pasang URL ini di Dashboard CoolPay (lihat bagian berikut). |
| Tes koneksi | Memeriksa kunci rahasia untuk mode yang dipilih di formulir ke CoolPay, lalu menampilkan jumlah metode pembayaran yang aktif. |
| Metode pembayaran | Kosongkan untuk menawarkan semua metode yang aktif di akun CoolPay Anda, atau pilih sebagian. |
| Batas waktu bayar | 1 sampai 24 jam (bawaan 24 jam). Setelah lewat, pesanan dibatalkan. |
| Awalan referensi pesanan | Bawaan `WC-`. Referensi di CoolPay menjadi `WC-<ID pesanan>`. Maksimal 20 karakter (huruf, angka, `-`, `_`, `/`, `.`). Harus diakhiri karakter yang bukan angka, supaya `WC-1` + `23` tidak pernah sama dengan `WC-` + `123`. |
| Log debug | Menulis log lengkap di WooCommerce, Status, Log (sumber `coolpay`). Kunci rahasia selalu disamarkan. Kesalahan selalu dicatat walau log debug mati. |

**Satu akun CoolPay untuk satu toko.** Toko kedua, atau salinan staging dari toko ini, harus memakai awalan referensi sendiri (misalnya `STAGING-`) atau akun CoolPay sendiri. Dengan begitu pesanan kedua situs tidak pernah tertukar.

Plugin mencatat alamat toko saat sesi checkout pertama dibuat. Jika toko kemudian berjalan di alamat lain (salinan staging, situs yang pindah), admin menampilkan peringatan. Peringatan ini hanya hilang lewat tombol **Tandai sudah diperiksa**. Menyimpan pengaturan tidak menghapusnya. Tekan tombol itu setelah salinan ini memakai awalan atau akun CoolPay sendiri, atau jika toko memang pindah ke alamat ini.

**Jangan menonaktifkan seluruh plugin** selama masih ada pesanan yang menunggu pembayaran. Tanpa plugin, tidak ada yang menerima callback CoolPay. CoolPay terus mengirim ulang, dan pesanan itu tidak diperbarui sampai plugin aktif lagi. Untuk menyembunyikan CoolPay di checkout, cukup matikan **Aktifkan CoolPay**.

## Memasang URL callback

1. Salin URL callback dari halaman pengaturan plugin (tombol **Salin**). Bentuknya `https://toko-anda.com/?wc-api=coolpay`.
2. Buka Dashboard CoolPay, menu **Integrasi**, tab **Callback**. Tempel URL tersebut, lalu simpan. Satu URL ini dipakai untuk callback sandbox dan live.
3. Pastikan toko Anda bisa diakses dari internet lewat HTTPS.

CoolPay mengirim setiap perubahan status pembayaran ke URL ini, berurutan. Callback yang ditolak dikirim ulang selama sekitar satu jam dan menahan callback berikutnya, termasuk callback live. Karena itu plugin membalas seperti ini:

- Tanda tangan (header `X-CoolPay-Signature`) diperiksa dengan setiap callback secret yang tersimpan, sandbox dan live. Callback secret yang cocok menentukan mode callback itu.
- Jika tidak ada callback secret yang cocok, plugin membalas `401` dan pesanan tidak berubah. Simpan juga callback secret sandbox setelah pindah ke Live, karena callback sandbox yang terlambat masih bisa datang.
- Callback berikut dibalas `200` dengan `"result": "ignored"`, dicatat di log, dan pesanannya tidak disentuh:
  - callback dari mode yang sedang tidak aktif,
  - callback yang tanda `sandbox`-nya tidak sesuai dengan secret yang cocok,
  - callback dari link pembayaran atau kode bayar terbuka (`payment_link_id`, `payment_type` `open`) di akun CoolPay yang sama,
  - callback untuk pesanan yang tidak dikenal, sudah dihapus, atau tidak punya sesi checkout dari toko ini.
- Referensi pesanan (`merchant_ref`) dicocokkan persis: awalan dengan huruf besar-kecilnya, lalu hanya angka.
- Pembayaran **live** untuk pesanan toko ini yang tidak diproses, apa pun alasannya (toko dalam mode uji, pesanan tidak punya sesi live dari toko ini, sesinya tidak dikenal), dicatat satu kali di catatan pesanannya (referensi dan nominal). Status pesanan tidak diubah. Pesanan itu juga tidak pernah dibatalkan otomatis, karena bisa jadi itu uang sungguhan. Anda yang memutuskan.
- Hanya gangguan sementara di server Anda yang dibalas `5xx`, supaya CoolPay mengirim ulang. Contohnya: pesanan dikunci proses lain lebih dari 3 detik, atau database bermasalah.
- CoolPay berhenti menunggu setelah 10 detik. Plugin membalas dalam sekitar 3 detik: keputusan diambil dari data yang tersimpan di pesanan, tanpa memanggil CoolPay.
- Email pesanan tidak pernah dikirim selama pesanan dikunci, di jalur mana pun (callback, halaman status, pemeriksaan cadangan). Email dikirim tepat setelah kunci dilepas. Ini juga berlaku jika proses berhenti lebih awal karena plugin lain (error fatal atau `exit`) setelah pembayaran tersimpan.
- Simpan callback secret **kedua** mode. Jika salah satunya belum disimpan, halaman pengaturan dan **Tes koneksi** menampilkan peringatan: callback mode itu akan ditolak dan menahan antrean callback sampai sekitar satu jam.

## Alur pembayaran

1. Pelanggan memilih **Bayar dengan CoolPay** dan membuat pesanan. Pesanan berstatus *Pembayaran tertunda*.
2. Plugin membuat sesi checkout di CoolPay dan membuka halaman bayar pesanan.
   - Hanya pesanan dalam rupiah yang mendapat sesi. Mata uang tiap pesanan diperiksa, bukan hanya mata uang toko.
   - Sesi yang tersimpan di pesanan dipakai lagi selama sisa waktunya paling sedikit 20 menit (QRIS butuh 15 menit).
   - Jika sisa waktunya kurang, pesanan berubah, atau mode berganti, plugin membuat sesi baru dengan nomor percobaan berikutnya (Idempotency-Key `WC-<ID pesanan>-<nominal>-<percobaan>`). Sebelum itu sesi lama dibaca dulu. Jika ternyata sudah dibayar, pembayaran itu yang dipakai.
   - Jika CoolPay menolak Idempotency-Key karena sudah dipakai untuk isi permintaan lain, plugin pindah ke nomor percobaan berikutnya (paling banyak 5 kali per permintaan).
   - Popup CoolPay terbuka otomatis. Jika ditutup, pelanggan bisa membukanya lagi dengan tombol **Bayar sekarang**.
3. Pelanggan memilih QRIS atau Virtual Account dan membayar.
4. CoolPay mengirim callback. Plugin memeriksa hal berikut, lalu mengubah pesanan menjadi *Sedang diproses* dengan catatan berisi metode, referensi, dan biaya:
   - tanda tangan,
   - mode (harus sama dengan mode aktif toko, dan pesanan harus punya sesi mode itu yang dibuat toko ini),
   - nominal (harus sama dengan total pesanan dan dengan nominal salah satu sesinya).
5. Halaman terima kasih menampilkan "Menunggu konfirmasi pembayaran" dan berubah sendiri setelah pembayaran dikonfirmasi. Halaman ini dan halaman bayar berhenti atau melambat setelah sekitar 15 menit.

Aturan status yang perlu Anda ketahui:

- **Semua sesi pesanan dihitung.** Sesi lama tetap bisa dibayar sampai batas waktunya sendiri, jadi plugin menyimpan semua sesi pesanan. Pembayaran di sesi mana pun melunasi pesanan.
- **Tagihan kedaluwarsa** saat masih ada sesi yang berjalan tidak membatalkan pesanan, karena pelanggan masih bisa memilih metode lain. Pesanan dibatalkan hanya setelah semua sesi pembayarannya berakhir.
- **Pesanan live tidak pernah dibatalkan hanya berdasarkan tebakan.** Pembayaran yang terlambat masih bisa masuk. Karena itu sesi dianggap berakhir paling cepat 2 menit setelah batas waktunya sendiri, juga jika CoolPay sudah menyebutnya kedaluwarsa. Sesi live tidak bisa dibaca selama toko di mode uji. Pesanan dengan sesi seperti itu tidak pernah dibatalkan otomatis, dan diperiksa lagi setelah toko kembali ke mode live. Aturan yang sama dipakai saat WooCommerce membatalkan pesanan yang belum dibayar (pengaturan tahan stok).
- **Tagihan gagal** hanya dicatat di catatan pesanan. Pesanan tetap *Pembayaran tertunda* (tidak menjadi *Gagal*, dan tidak ada email pesanan gagal). Pelanggan bisa memilih metode lain selama sesi checkout-nya masih berjalan.
- **Sesi baru tidak pernah hilang.** Sesi checkout baru disimpan di bawah kunci pesanan, pada data pesanan yang baru dimuat, jadi pemeriksaan status yang berjalan bersamaan tidak bisa menghapusnya. Jika pesanan sudah tidak menunggu pembayaran saat itu, sesinya tetap dicatat, tetapi popup tidak dibuka. Pelanggan melihat status pesanan yang sebenarnya.
- **Pembayaran dianggap tercatat hanya jika pesanan itu sendiri menyimpan hasilnya.**
  - WooCommerce harus sudah menandai pesanan lunas dengan pembayaran itu (dibaca lagi dari database), lalu plugin mencatat pembayaran itu selesai. Baru setelah itu sesinya dianggap selesai. Tanda bahwa sebuah callback pernah diterima tidak pernah dianggap bukti.
  - Jika langkah ini terputus (pesanan sedang dikunci, satu penulisan ke database gagal, plugin lain error saat pesanan ditandai lunas), callback dibalas error supaya CoolPay mengirim ulang. Lalu callback, pengecekan cadangan, atau halaman bayar berikutnya menyelesaikan pembayaran itu. Selama itu pesanan tetap diperiksa, pelanggan tidak diminta membayar lagi, dan pesanan tidak pernah dibatalkan, baik oleh plugin maupun oleh pembatalan otomatis WooCommerce.
  - Ini diuji untuk setiap penulisan ke database saat pembayaran dicatat, satu per satu, juga untuk pembayaran ganda dan pesanan yang ditahan. Hasil akhirnya selalu sama: pesanan lunas satu kali, satu catatan "Pembayaran CoolPay diterima", setiap email pesanan satu kali, dan tidak ada sesi pembayaran baru.
  - Di luar kendali plugin: jika penyimpanan status oleh WooCommerce sendiri yang gagal, catatan WooCommerce "Pembayaran melalui ..." bisa muncul dua kali. Jika penulisan stok atau catatan milik WooCommerce yang gagal, WooCommerce tidak mengulanginya.
- **Pembayaran yang datang terlambat tetap dicatat.** Pesanan *Dibatalkan*, atau yang Anda ubah menjadi *Gagal*, menjadi *Sedang diproses* jika CoolPay mengonfirmasi pembayarannya.
- **Status gagal atau kedaluwarsa setelah pesanan dibayar** tidak mengubah apa pun.
- **Nominal berbeda** dengan total pesanan: pesanan ditahan (*Ditahan*) dengan catatan. Periksa sebelum mengirim barang.
- **Pesanan bukan rupiah** (mata uangnya diubah setelah sesi dibuat): pembayaran yang masuk menahan pesanan (*Ditahan*) dengan catatan, dan tidak pernah melunasinya.
- **Pembayaran ganda** (pembayaran kedua untuk pesanan yang sudah dibayar): dicatat di catatan pesanan dan memicu action `coolpay_duplicate_payment`. Status pesanan tidak berubah. Kembalikan uangnya ke pelanggan secara manual.
- **Data CoolPay milik satu pesanan.** Klaim pembayaran dan setiap sesi terikat pada pesanan tempat keduanya dibuat (ID pesanan dan `merchant_ref`). Jika data pesanan disalin ke pesanan lain (plugin duplikasi pesanan, impor, perpanjangan langganan), data CoolPay salinan itu diabaikan di pesanan baru. Data itu tidak melunasi, tidak menahan, dan tidak melanjutkan pembayaran apa pun, di jalur mana pun (callback, pengecekan cadangan, halaman status, halaman bayar). Pesanan salinan mendapat sesi checkout-nya sendiri. Perpanjangan dan langganan ulang WooCommerce Subscriptions tidak menyalin data CoolPay.
- **Pengembalian dana** tidak dilakukan dari WooCommerce. Kembalikan uang ke pelanggan sendiri, lalu catat sebagai pengembalian dana manual di pesanan.

## Uji coba di sandbox

1. Pilih **Mode uji**, isi **Secret key uji** (`cp_test_sk_...`) dan **Callback secret uji** (`cp_test_whsec_...`), lalu tekan **Tes koneksi**. Hasilnya harus "Terhubung ke CoolPay dalam mode uji".
2. Buat pesanan di toko dan pilih **Bayar dengan CoolPay**. Di popup CoolPay, pilih misalnya **BCA Virtual Account** dan salin nomor VA-nya. Untuk QRIS, tekan **Salin isi QR**.
3. Di Dashboard CoolPay, buka **Integrasi**, **Sandbox**, **Simulasi pembayaran**. Tempel nomor VA atau isi QR di **Simulator pembayaran**, tekan **Cari**, lalu **Bayar**.
4. Popup menampilkan "Lunas", pelanggan diarahkan ke halaman terima kasih, dan pesanan menjadi *Sedang diproses*.
5. Untuk menguji tagihan gagal atau kedaluwarsa, pakai tombol **Gagal** atau **Kedaluwarsa** pada transaksi uji di halaman yang sama.

Pembayaran di sandbox tidak memakai uang sungguhan. Jika sudah siap, isi **Secret key live** dan **Callback secret live** (`cp_live_...`), pilih mode **Live**, lalu simpan. Biarkan pasangan kunci sandbox tetap tersimpan.

## Pemecahan masalah

**CoolPay tidak muncul di checkout**

- Mata uang toko bukan IDR. CoolPay hanya menerima rupiah. Ubah di WooCommerce, Pengaturan, Umum. Halaman pengaturan CoolPay menampilkan peringatan jika mata uangnya salah.
- Total pesanan di bawah Rp 10.000 atau di atas Rp 100.000.000. CoolPay sengaja disembunyikan untuk total seperti itu.
- Kunci rahasia atau callback secret untuk mode yang dipilih belum disimpan, atau CoolPay belum diaktifkan.
- `COOLPAY_API_BASE` atau `COOLPAY_JS_BASE` di `wp-config.php` bukan alamat https. Ini hanya untuk pengembangan. http biasa hanya diterima untuk localhost, 127.0.0.1, dan ::1. Halaman pengaturan menampilkan peringatannya.

**Pesanan tetap "Pembayaran tertunda" padahal pelanggan sudah membayar**

Callback CoolPay tidak sampai ke server Anda. Penyebab yang sering terjadi:

- Firewall, WAF, Cloudflare, atau plugin keamanan memblokir permintaan `POST` ke `/?wc-api=coolpay`. Izinkan alamat tersebut.
- Situs dalam mode perawatan atau "segera hadir", atau dilindungi kata sandi (basic auth).
- URL callback di Dashboard CoolPay salah atau masih alamat lama. Samakan dengan URL di pengaturan plugin.
- Callback secret di plugin berbeda dengan di Dashboard. Di log CoolPay tercatat "no saved callback secret verifies the signature".

Pengecekan cadangan setiap 10 menit tetap memperbarui pesanan seperti ini, selama WP-Cron atau Action Scheduler berjalan. Aturannya:

- Yang dicek hanya pesanan yang sesinya masih bisa berubah, mulai dari yang paling lama tidak dicek, sampai 30 hari setelah sesi terakhirnya berakhir.
- Batas ini dihitung dari sesi, bukan dari tanggal pesanan: pesanan lama yang mendapat sesi baru ikut dicek lagi.
- Pesanan yang pembayarannya sudah diterima tetapi belum selesai dicatat tetap dicek sampai selesai.
- Pesanan *Ditahan* tidak dibaca, tetapi tetap ada di antrean pada urutan paling belakang. Jika Anda mengembalikannya ke *Pembayaran tertunda*, pesanan itu dicek paling dulu.

Riwayat pengiriman callback bisa dilihat di Dashboard CoolPay, menu **Callback**.

**"Tes koneksi" gagal**

- "Secret key tidak valid" atau "CoolPay tidak mengenali secret key ini": salin lagi kunci rahasia dari dashboard.
- "Alamat IP server ini belum ada di daftar IP yang diizinkan": tambahkan IP server Anda di Dashboard CoolPay, Pengaturan, Keamanan, Akses API.
- "Server ini tidak bisa menghubungi CoolPay": server tidak bisa membuka `https://api.coolpay.id`. Periksa firewall keluar atau pengaturan proxy WordPress (`WP_PROXY_HOST`). Plugin memakai HTTP API WordPress, jadi pengaturan proxy WordPress berlaku.

**Peringatan "library CoolPay dimuat oleh plugin lain"**

Plugin ini membawa library CoolPay PHP sendiri (commit-nya tercatat di `composer.json`, `extra.coolpay-php.commit`). Jika plugin lain memuat salinannya lebih dulu, plugin ini memakai salinan itu. Plugin juga menampilkan peringatan di admin dan mencatat lokasi salinan lain di log (paling sering sekali per jam). Plugin memeriksa semua kelas library yang dipakainya.

Perbarui kedua plugin, atau nonaktifkan plugin lain itu. Library bawaan akan diberi namespace sendiri sebelum ada plugin CoolPay kedua untuk WordPress.

**Melihat log**

Aktifkan **Log debug**, ulangi langkahnya, lalu buka WooCommerce, Status, Log dan pilih sumber `coolpay`.

## Hook untuk pengembang

- `do_action( 'coolpay_duplicate_payment', WC_Order $order, array $event )`: pembayaran kedua untuk pesanan yang sudah dibayar. Hook ini berjalan sekali per pembayaran, saat pembayaran itu tercatat di pesanan.

## Pakai AI?

Plugin ini dipasang tanpa coding. Kalau Anda mengubah toko dengan bantuan asisten AI coding seperti Claude Code, Codex, atau Cursor, pasang skill CoolPay di folder proyek Anda. Dengan skill ini, AI tahu cara kerja CoolPay dan tidak menulis ulang yang sudah dikerjakan plugin ini.

```bash
npx skills add cool-payment/skills
```

Panduan lengkap: [coolpay.id/docs/ai-coding](https://coolpay.id/docs/ai-coding).

## Pengembangan

```bash
composer install                 # memakai ../coolpay-php lewat path repository
vendor/bin/phpunit               # unit test
COOLPAY_WP_PATH=/path/ke/wordpress vendor/bin/phpunit -c phpunit-integration.xml.dist
                                 # integration test di situs WordPress uji (WooCommerce dan plugin ini aktif, mode sandbox):
                                 # pembayaran, salinan pesanan, antrean pengecekan, dan matriks gangguan database;
                                 # COOLPAY_IT_STORAGE=posts memakai tabel posts untuk pesanan (hanya di proses tes itu)
vendor/bin/phpcs                 # WordPress-Extra + PHPCompatibilityWP (PHP 7.4+)
bin/build-zip.sh                 # dist/coolpay-for-woocommerce-<versi>.zip
```

Zip rilis membawa tepat commit `coolpay-php` yang tercatat di `composer.json` (`extra.coolpay-php.commit`, sama dengan `composer.lock`).

`bin/build-zip.sh` mengambil paket library dari commit itu dengan `git archive`, bukan dari working tree. Lalu skrip membandingkan seluruh folder `vendor/cool-payment/coolpay-php` dengan commit itu. Build berhenti jika:

- ada file yang berbeda, hilang, atau tambahan,
- `vendor/` berisi selain autoloader Composer dan paket itu,
- autoloader menunjuk ke luar `src/` library atau memuat file autoload,
- `../coolpay-php` tidak punya commit tersebut,
- working tree belum di-commit,
- commit yang tercatat di zip (`vendor/composer/installed.php`) bukan `git rev-parse HEAD`,
- ada file di zip yang memuat path build, `/home/`, atau `/tmp/`.

Perintah Composer bisa diganti lewat `COMPOSER_CMD` (bukan `COMPOSER`, yang dibaca Composer sebagai nama file `composer.json`). `../coolpay-php` boleh berada di commit yang lebih baru. Untuk pindah ke versi library yang lebih baru: ubah commit tersebut, jalankan `composer update cool-payment/coolpay-php`, uji, lalu commit.

Uji end-to-end (Playwright) ada di folder `e2e/`. Tes berjalan terhadap situs WordPress lokal dan sandbox CoolPay:

```bash
cd e2e && npm ci
npx playwright test        # berurutan, satu worker; sekitar 15 menit karena menunggu sesi 10 menit kedaluwarsa ditambah 2 menit tenggang
```

Login ke wp-admin dan ke Dashboard CoolPay dilakukan sekali di `e2e/global-setup.ts`, di luar trace tes. Di file itu halaman pengaturan CoolPay juga dibuka sekali, seperti yang dilakukan pemilik toko setelah memasang plugin. Langkah ini mengisi daftar metode pembayaran yang disimpan selama satu jam. Daftar itu menjadi sumber nama metode di catatan pesanan. Sesi login disimpan di `e2e/.auth/` (mode 600, tidak masuk git), jadi tidak ada tes yang mengetik kata sandi.

Yang dibutuhkan:

- situs di `WP_SITE_URL` (bawaan `http://localhost:8081`) dengan plugin aktif,
- wp-cli di `WP_CLI`,
- file rahasia `secrets/wp.env` (kunci merchant sandbox dan login dashboard) dan `secrets/wp-admin.env` (login wp-admin) di `COOLPAY_LAB_DIR`.

Screenshot disimpan di `SCREENSHOT_DIR`.

Untuk pengembangan, alamat API dan popup bisa diarahkan ke server lain lewat konstanta di `wp-config.php` (tidak tampil di halaman pengaturan):

```php
define( 'COOLPAY_API_BASE', 'https://api.coolpay.id' );
define( 'COOLPAY_JS_BASE', 'https://coolpay.id' );
```

## Lisensi

GPL-2.0-or-later. Library `cool-payment/coolpay-php` di folder `vendor/` berlisensi MIT.

Hak cipta PT Hobicode Teknologi Indonesia.

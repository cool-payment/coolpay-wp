# CoolPay for WooCommerce

Plugin resmi CoolPay untuk WooCommerce. Pelanggan membayar pesanan dengan QRIS atau Virtual Account lewat jendela pembayaran (popup) CoolPay. Status pesanan diperbarui otomatis oleh server toko Anda dari callback CoolPay yang ditandatangani, bukan dari browser pelanggan.

- Mendukung checkout klasik (shortcode) dan checkout blok (Cart dan Checkout block).
- Mendukung penyimpanan pesanan HPOS.
- Pasangan key uji dan live bisa disimpan sekaligus, dengan pilihan mode yang aktif (**Mode uji** atau **Live**). Pembayaran uji tidak pernah melunasi pesanan saat toko dalam mode Live.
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

Anda juga perlu akun merchant CoolPay. Secret key dan callback secret untuk mode uji dan live ada di dashboard CoolPay, menu **Integrasi**.

## Pemasangan

1. Pasang dan aktifkan WooCommerce. Pastikan mata uang toko **Rupiah Indonesia (Rp)** di WooCommerce, Pengaturan, Umum.
2. Buka Plugin, Tambah Baru, Unggah Plugin. Pilih file `coolpay-for-woocommerce-<versi>.zip`, lalu aktifkan.
3. Buka WooCommerce, Pengaturan, Pembayaran, **CoolPay**.

Pakai file zip rilis, bukan salinan repo ini: zip rilis sudah berisi folder `vendor/` (library CoolPay untuk PHP).

## Pengaturan

| Kolom | Keterangan |
|---|---|
| Aktifkan CoolPay | Menampilkan CoolPay di checkout. |
| Judul, Deskripsi | Teks yang dilihat pelanggan. Bawaan: "Bayar dengan CoolPay", "QRIS dan Virtual Account". |
| Mode | **Mode uji** (pembayaran uji) atau **Live** (uang sungguhan). Sesi pembayaran dibuat dengan key mode ini, dan hanya callback mode ini yang bisa mengubah pesanan. |
| Secret key uji, Callback secret uji | Diawali `cp_test_sk_` dan `cp_test_whsec_`. |
| Secret key live, Callback secret live | Diawali `cp_live_sk_` dan `cp_live_whsec_`. |

Untuk keempat kolom secret: setelah disimpan, hanya awalan dan 4 karakter terakhir yang ditampilkan. Biarkan kosong untuk tetap memakai nilai yang tersimpan, atau centang **Hapus** untuk menghapusnya. Key dengan awalan mode lain ditolak.

| Kolom | Keterangan |
|---|---|
| Kode merchant (opsional) | Misalnya `MRC-1234567`. Jika diisi, callback untuk kode merchant lain diabaikan. |
| URL callback | Hanya dibaca. Pasang URL ini di dashboard CoolPay (lihat bagian berikut). |
| Tes koneksi | Memeriksa secret key untuk mode yang dipilih di formulir ke CoolPay dan menampilkan jumlah metode pembayaran yang aktif. |
| Metode pembayaran | Kosongkan untuk menawarkan semua metode yang aktif di akun CoolPay Anda, atau pilih sebagian. |
| Batas waktu bayar | 1 sampai 24 jam (bawaan 24 jam). Setelah lewat, pesanan dibatalkan. |
| Awalan referensi pesanan | Bawaan `WC-`. Referensi di CoolPay menjadi `WC-<ID pesanan>`. Jika satu akun CoolPay dipakai beberapa toko, beri awalan berbeda untuk tiap toko. |
| Log debug | Menulis log lengkap di WooCommerce, Status, Log (sumber `coolpay`). Secret key selalu disamarkan. Kesalahan selalu dicatat walau log debug mati. |

## Memasang URL callback

1. Salin URL callback dari halaman pengaturan plugin (tombol **Salin**). Bentuknya `https://toko-anda.com/?wc-api=coolpay`.
2. Buka dashboard CoolPay, menu **Integrasi**, tab **Callback**. Tempel URL tersebut lalu simpan. Satu URL ini dipakai untuk callback uji dan callback live.
3. Pastikan toko Anda bisa diakses dari internet lewat HTTPS.

CoolPay mengirim setiap perubahan status pembayaran ke URL ini, berurutan: callback yang ditolak dikirim ulang selama sekitar satu jam dan menahan callback berikutnya, termasuk callback live. Karena itu plugin menjawab seperti ini:

- Tanda tangan (header `X-CoolPay-Signature`) diperiksa dengan setiap callback secret yang tersimpan, uji dan live. Callback secret yang cocok menentukan mode callback itu.
- Tidak ada callback secret yang cocok: dijawab `401`, pesanan tidak berubah. Simpan juga callback secret uji setelah pindah ke Live, karena callback uji yang terlambat masih bisa datang.
- Callback dari mode yang sedang tidak aktif, callback yang tanda `sandbox`-nya tidak sesuai dengan secret yang cocok, kode merchant lain, atau pesanan yang tidak dikenal: dijawab `200` dengan `"result": "ignored"`, dicatat di log, dan pesanan tidak disentuh.
- Hanya gangguan sementara di server Anda (pesanan sedang dikunci proses lain, database bermasalah) yang dijawab `5xx`, supaya CoolPay mengirim ulang.

## Alur pembayaran

1. Pelanggan memilih **Bayar dengan CoolPay** dan membuat pesanan. Pesanan berstatus *Pembayaran tertunda*.
2. Plugin membuat sesi pembayaran di CoolPay dan membuka halaman bayar pesanan. Sesi yang tersimpan di pesanan dipakai lagi selama sisa waktunya paling sedikit 20 menit (QRIS butuh 15 menit). Jika kurang, pesanan berubah, atau mode berganti, plugin membuat sesi baru dengan nomor percobaan berikutnya (Idempotency-Key `WC-<ID pesanan>-<nominal>-<percobaan>`). Jendela CoolPay terbuka otomatis. Jika ditutup, pelanggan bisa membukanya lagi dengan tombol **Bayar sekarang**.
3. Pelanggan memilih QRIS atau Virtual Account dan membayar.
4. CoolPay mengirim callback. Plugin memeriksa tanda tangan, kode merchant, mode (harus sama dengan mode aktif toko dan mode sesi pesanan), dan nominal, lalu mengubah pesanan menjadi *Sedang diproses* dengan catatan berisi metode, referensi, dan biaya.
5. Halaman terima kasih menampilkan "Menunggu konfirmasi pembayaran" dan berubah sendiri setelah pembayaran dikonfirmasi.

Aturan status yang perlu Anda ketahui:

- **Tagihan kedaluwarsa** saat sesi masih berjalan tidak membatalkan pesanan: pelanggan masih bisa memilih metode lain. Pesanan dibatalkan setelah sesi pembayaran berakhir.
- **Tagihan gagal** mengubah pesanan *Pembayaran tertunda* menjadi *Gagal*. Pelanggan bisa membayar lagi dari halaman pesanan.
- **Pembayaran yang datang terlambat tetap menang**: pesanan *Gagal* atau *Dibatalkan* menjadi *Sedang diproses* jika CoolPay mengonfirmasi pembayarannya.
- **Status gagal atau kedaluwarsa setelah pesanan dibayar** tidak mengubah apa pun.
- **Nominal berbeda** dengan total pesanan: pesanan ditahan (*Ditahan*) dengan catatan. Periksa sebelum mengirim barang.
- **Pembayaran ganda** (pembayaran kedua untuk pesanan yang sudah dibayar): dicatat di catatan pesanan dan memicu action `coolpay_duplicate_payment`. Status pesanan tidak berubah. Kembalikan uangnya ke pelanggan secara manual.
- **Pengembalian dana** tidak dilakukan dari WooCommerce. Kembalikan uang ke pelanggan sendiri, lalu catat sebagai pengembalian dana manual di pesanan.

## Uji coba di sandbox

1. Pilih **Mode uji**, isi **Secret key uji** (`cp_test_sk_...`) dan **Callback secret uji** (`cp_test_whsec_...`), lalu tekan **Tes koneksi**. Hasilnya harus "Terhubung ke CoolPay dalam mode uji".
2. Buat pesanan di toko dan pilih **Bayar dengan CoolPay**. Di jendela CoolPay, pilih misalnya **BCA Virtual Account** dan salin nomor VA-nya. Untuk QRIS, tekan **Salin isi QR**.
3. Di dashboard CoolPay, buka **Integrasi**, **Sandbox**, **Simulasi pembayaran**. Tempel nomor VA atau isi QR di **Simulator pembayaran**, tekan **Cari**, lalu **Bayar**.
4. Jendela pembayaran menampilkan "Lunas", pelanggan diarahkan ke halaman terima kasih, dan pesanan menjadi *Sedang diproses*.
5. Untuk menguji tagihan gagal atau kedaluwarsa, pakai tombol **Gagal** atau **Kedaluwarsa** pada transaksi uji di halaman yang sama.

Pembayaran di sandbox tidak memakai uang sungguhan. Setelah siap, isi **Secret key live** dan **Callback secret live** (`cp_live_...`), pilih mode **Live**, lalu simpan. Biarkan pasangan uji tetap tersimpan.

## Pemecahan masalah

**CoolPay tidak muncul di checkout**

- Mata uang toko bukan IDR. CoolPay hanya menerima rupiah. Ubah di WooCommerce, Pengaturan, Umum. Halaman pengaturan CoolPay menampilkan peringatan jika mata uangnya salah.
- Total pesanan di bawah Rp 10.000 atau di atas Rp 100.000.000. CoolPay sengaja disembunyikan untuk total seperti itu.
- Secret key atau callback secret untuk mode yang dipilih belum disimpan, atau CoolPay belum diaktifkan.
- `COOLPAY_API_BASE` atau `COOLPAY_JS_BASE` di `wp-config.php` bukan alamat https. Hanya untuk pengembangan; http biasa hanya diterima untuk localhost, 127.0.0.1, dan ::1. Halaman pengaturan menampilkan peringatannya.

**Pesanan tetap "Pembayaran tertunda" padahal pelanggan sudah membayar**

Callback CoolPay tidak sampai ke server Anda. Penyebab yang sering terjadi:

- Firewall, WAF, Cloudflare, atau plugin keamanan memblokir permintaan `POST` ke `/?wc-api=coolpay`. Izinkan alamat tersebut.
- Situs dalam mode perawatan atau "segera hadir", atau dilindungi kata sandi (basic auth).
- URL callback di dashboard CoolPay salah atau masih alamat lama. Samakan dengan URL di pengaturan plugin.
- Callback secret di plugin berbeda dengan di dashboard. Di log CoolPay tercatat "no saved callback secret verifies the signature".

Pengecekan cadangan setiap 10 menit tetap memperbarui pesanan seperti ini, selama WP-Cron atau Action Scheduler berjalan. Riwayat pengiriman callback bisa dilihat di dashboard CoolPay, menu **Callback**.

**"Tes koneksi" gagal**

- "Secret key tidak valid" atau "CoolPay tidak mengenali secret key ini": salin lagi secret key dari dashboard.
- "Alamat IP server ini belum ada di daftar IP yang diizinkan": tambahkan IP server Anda di dashboard CoolPay, Pengaturan, Keamanan, Akses API.
- "Server ini tidak bisa menghubungi CoolPay": server tidak bisa membuka `https://api.coolpay.id`. Periksa firewall keluar atau pengaturan proxy WordPress (`WP_PROXY_HOST`). Plugin memakai HTTP API WordPress, jadi pengaturan proxy WordPress berlaku.

**Melihat log**

Aktifkan **Log debug**, ulangi langkahnya, lalu buka WooCommerce, Status, Log dan pilih sumber `coolpay`.

## Hook untuk pengembang

- `do_action( 'coolpay_duplicate_payment', WC_Order $order, array $event )`: pembayaran kedua untuk pesanan yang sudah dibayar.

## Pengembangan

```bash
composer install                 # memakai ../coolpay-php lewat path repository
vendor/bin/phpunit               # unit test
vendor/bin/phpcs                 # WordPress-Extra + PHPCompatibilityWP (PHP 7.4+)
bin/build-zip.sh                 # dist/coolpay-for-woocommerce-<versi>.zip
```

Uji end-to-end (Playwright) ada di folder `e2e/` dan berjalan terhadap situs WordPress lokal serta sandbox CoolPay:

```bash
cd e2e && npm ci
npx playwright test        # berurutan, satu worker; sekitar 12 menit karena menunggu sesi 10 menit kedaluwarsa
```

Login ke wp-admin dan ke dashboard CoolPay dilakukan sekali di `e2e/global-setup.ts`, di luar trace tes. Sesinya disimpan di `e2e/.auth/` (mode 600, tidak masuk git), jadi tidak ada tes yang mengetik kata sandi.

Yang dibutuhkan: situs di `WP_SITE_URL` (bawaan `http://localhost:8081`) dengan plugin aktif, wp-cli di `WP_CLI`, serta file rahasia `secrets/wp.env` (key merchant uji dan login dashboard) dan `secrets/wp-admin.env` (login wp-admin) di `COOLPAY_LAB_DIR`. Screenshot disimpan di `SCREENSHOT_DIR`.

Untuk pengembangan, alamat API dan popup bisa diarahkan ke server lain lewat konstanta di `wp-config.php` (tidak tampil di halaman pengaturan):

```php
define( 'COOLPAY_API_BASE', 'https://api.coolpay.id' );
define( 'COOLPAY_JS_BASE', 'https://coolpay.id' );
```

## Lisensi

GPL-2.0-or-later. Library `coolpay-id/coolpay-php` di folder `vendor/` berlisensi MIT.

Hak cipta PT Hobicode Teknologi Indonesia.

# Menyiapkan login Google

Tombol Google menggunakan OpenID Connect authorization-code flow. Login hanya menerima identitas Google dengan email terverifikasi yang sudah terdaftar pada akun mahasiswa. Jika email terverifikasi cocok, identitas Google ditautkan ke akun tersebut; akun tanpa NIM tidak dibuat. Tabel `oauth_accounts` menyimpan pasangan Google user ID dan akun EduStream.

## URL callback

Daftarkan URL absolut file `oauth.php` sebagai **Authorized redirect URI** pada OAuth 2.0 Web application client Google. URL harus persis sama dengan nilai `GOOGLE_REDIRECT_URI`, termasuk skema, host, port, dan path.

Untuk workspace XAMPP ini, URL callback lokal adalah:

```text
http://localhost/Muhammad%20Taufik%20Rajab%2005202425086/oauth.php
```

Untuk situs hosting EduStream, setelah HTTPS aktif, gunakan:

```text
https://educationalstream.free.je/oauth.php
```

Tambahkan URL tersebut sebagai **Authorized redirect URI** di Google Cloud Console dan gunakan URL yang sama persis pada konfigurasi hosting.

## Environment variables

Atur environment pada Apache/PHP, bukan di file yang dikomit ke repository. Contoh baris di konfigurasi Apache:

```apache
SetEnv GOOGLE_CLIENT_ID "client-id-dari-google"
SetEnv GOOGLE_CLIENT_SECRET "client-secret-dari-google"
SetEnv GOOGLE_REDIRECT_URI "http://localhost/Muhammad%20Taufik%20Rajab%2005202425086/oauth.php"
```

Nilai contoh bukan kredensial yang berfungsi. Jangan pernah mengunggah file konfigurasi asli ke Git. Untuk InfinityFree, simpan kredensial hanya di `koneksi/hosting-config.php`; `koneksi/.htaccess` membatasi akses web langsung ke file tersebut.

Pada InfinityFree, salin `koneksi/hosting-config.example.php` menjadi `koneksi/hosting-config.php` di server, lalu isi nilai database dan OAuth dari panel/provider. Setelah mengubah konfigurasi Apache, restart Apache.

Google membutuhkan OAuth client type **Web application**, layar persetujuan OAuth yang telah dikonfigurasi, dan redirect URI yang didaftarkan. Tambahkan akun Google penguji pada layar persetujuan jika aplikasi masih berstatus Testing.

## Diagnostik

Jika konfigurasi belum diatur, `oauth.php` menampilkan pesan bahwa login Google belum dikonfigurasi. Uji tombol Google dan pastikan callback URL di Google Cloud sama persis dengan `GOOGLE_REDIRECT_URI`.

Untuk konfigurasi Google Authenticator dan tautan meeting tamu, lihat [SECURITY-GUEST-MEET-SETUP.md](./SECURITY-GUEST-MEET-SETUP.md).

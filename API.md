# Spesifikasi REST API v1 - SIPERAPAT (LLDIKTI Wilayah X)

Dokumen ini menjadi rujukan kontrak komunikasi *stateless* antara backend **Laravel 13** ([`routes/api.php`](routes/api.php)) dan klien resmi **React Native / Expo Android** (`siperapat`).

---

## 1. Konvensi Dasar & Keamanan

### 1.1. Base URL, Versi & Header
* **Base URL:** `{APP_URL}/api/v1` (seluruh jalur produksi wajib HTTPS).
* **Header Wajib:**
  * `Accept: application/json` (atau `*/*` untuk unduhan biner/streaming media)
  * `Content-Type: application/json` (atau `multipart/form-data` untuk unggahan berkas)
  * `Authorization: Bearer <sanctum_token>` (wajib pada seluruh endpoint terproteksi)

### 1.2. Zona Waktu, Enum & Amplop JSON
* **Zona Waktu:** Semua stempel waktu dikembalikan dalam format ISO-8601 WIB (`+07:00`, `Asia/Jakarta`).
* **Enum Status & Peran:** Dikembalikan sebagai objek `{ "value": string, "label": string }`.
* **Amplop Standar Respons:**
```json
{
  "success": true,
  "message": "Pesan ringkas hasil operasi.",
  "data": {},
  "meta": {
    "current_page": 1,
    "last_page": 1,
    "per_page": 15,
    "total": 10
  }
}
```
* **Respons Kesalahan Umum:**
  * `422 Unprocessable Entity`: `{ "message": "...", "errors": { "field": ["..."] } }`.
  * `401 Unauthenticated`: Token tidak valid/kedaluwarsa; klien wajib membersihkan token dan sesi lokal.
  * `403 ACCOUNT_INACTIVE`: Middleware `EnsureAccountIsActive` mencabut token saat akun non-aktif dan mengembalikan `{ "success": false, "code": "ACCOUNT_INACTIVE", "message": "..." }`; klien wajib memperlakukannya sebagai pencabutan sesi (logout paksa ke layar login), berbeda dari `403` penolakan otorisasi fitur biasa.

### 1.3. Autentikasi Sanctum & Kebijakan Privasi Media Biometrik
* **Masa Aktif Token:** `config('sanctum.expiration')` disetel bawaan **43.200 menit (30 hari)**.
* **Pencabutan Token:** Pergantian/reset kata sandi, deaktivasi akun, maupun penghapusan akun mencabut seluruh token aktif pengguna (`$user->tokens()->delete()`). Khusus `PUT /profile/password` (dan alias `PUT /auth/password`), respons menyertakan token baru agar sesi perangkat aktif tetap berjalan.
* **Otorisasi & Streaming Media Biometrik:** Swafoto dan tanda tangan digital disimpan pada disk privat `local` (`storage/app/private`) dan disajikan hanya melalui `/api/v1/attendances/{attendance}/selfie` dan `/signature` dengan pengecekan `AttendancePolicy::view`:
  * **Diizinkan (`can_view_biometrics: true`):** Pemilik presensi sendiri, **Administrator**, **Pimpinan Rapat tertunjuk (`pimpinan_id`)**, serta **Admin Unit** yang berwenang (pembuat agenda, unit penyelenggara, unit peserta yang diundang pada `selected_units`, atau rapat `all_units`).
  * **Ditolak (`can_view_biometrics: false`):** Staf lain (termasuk notulis ber-role `staff` yang bukan pimpinan maupun pemilik rekaman) serta Admin Unit yang unitnya tidak diundang pada rapat `selected_users`. Pada `AttendanceResource`, field `selfie_url` dan `signature_url` dikembalikan sebagai `null` disertai flag `has_selfie` dan `has_signature` agar klien dapat menampilkan indikator privasi tanpa memicu request `403`.

### 1.4. Rate Limiting (`AppServiceProvider` & Route Middleware)

| Limiter | Batas | Kunci Pembatasan | Endpoint Terdampak |
|---|---|---|---|
| `login` | 5 req/menit (per `identifier\|IP`) & 45 req/menit (per IP) | `identifier\|IP` & IP | `POST /auth/login` |
| `forgot-password` | 5 req/menit (per `identifier\|IP`) & 30 req/menit (per IP) | `identifier\|IP` & IP | `POST /auth/forgot-password` |
| `throttle:10,1` | 10 req/menit | IP | `POST /auth/reset-password` |
| `api` | 60 req/menit | `user_id` atau IP | Seluruh grup `auth:sanctum` |
| `password` | 5 req/menit | `user_id` atau IP | `PUT /profile/password`, `PUT /auth/password` |
| `attendance` | 10 req/menit | `user_id` atau IP | `POST /agendas/{agenda}/attendances` |
| `export` | 15 req/menit | `user_id` atau IP | Seluruh endpoint `/reports/*/export/*` & `/reports/summary/csv` |

---

## 2. Daftar Endpoint REST API v1

Seluruh path berikut relatif terhadap prefix `/api/v1`.

### 2.1. Autentikasi & Sesi

| Method | Path | Akses | Deskripsi & Payload Utama |
|---|---|---|---|
| `POST` | `/auth/login` | Publik | Login multi-identifier (`login`: NIP/username, `password`, `device_name`). Mengembalikan `{ token, token_type: "Bearer", expires_in_days, user }`. |
| `POST` | `/auth/forgot-password` | Publik | Kirim tautan pemulihan sandi via Brevo (`identity`: NIP/username/email kedinasan). |
| `POST` | `/auth/reset-password` | Publik | Simpan sandi baru (`token`, `email`, `password`, `password_confirmation`). |
| `GET` | `/auth/me` | Sanctum | Profil pengguna aktif beserta `security`, `attendance_stats`, dan `created_at` (`UserResource`). |
| `POST` | `/auth/logout` | Sanctum | Mencabut token Bearer aktif saat ini. |

### 2.2. Dashboard, Profil & Log Aktivitas

| Method | Path | Akses | Deskripsi & Parameter |
|---|---|---|---|
| `GET` | `/dashboard` | Sanctum | Ringkasan statistik sesuai peran (`stats`), agenda aktif (`active_agendas` beserta `has_attended` & `my_attendance`), dan presensi terbaru (`recent_attendances`). |
| `GET` | `/profile` | Sanctum | Data profil pengguna saat ini (`UserResource`). |
| `PUT` | `/profile` | Sanctum | Pembaruan data profil (`name`, `email`, `phone`, opsional `password` + `current_password`). |
| `PUT` | `/profile/password` | Sanctum | Ganti kata sandi (`current_password`, `password`, `password_confirmation`, opsional `device_name`); mengembalikan token rotasi baru. Alias: `PUT /auth/password`. |
| `GET` | `/profile/logs` | Sanctum | Riwayat log aktivitas pribadi (`page`, `per_page` max 50, `search`, `category`, `type`, `start_date`, `end_date`). |
| `GET` | `/activity-logs` | `administrator` | Log audit seluruh instansi (`page`, `per_page` max 100, `search`, `category`, `type`, `user_id`, `start_date`, `end_date`). |

### 2.3. Agenda Rapat, Surat Edaran, Notulensi & Dokumentasi

| Method | Path | Akses | Deskripsi & Parameter / Payload |
|---|---|---|---|
| `GET` | `/agendas` | Sanctum | Daftar agenda sesuai `accessibleTo($user)` (`page`, `per_page` max 50, `status`, `tipe_rapat`, `unit_id`, `search`). Payload daftar bersifat ringan (menyertakan `has_notulensi`; isi `notulensi_html`/`kesimpulan_html` hanya dikembalikan pada endpoint detail). |
| `POST` | `/agendas` | `administrator`, `admin` | Buat agenda baru (JSON atau multipart jika disertai berkas `surat_edaran` PDF/gambar maks. 5 MB). Mendukung `waktu_selesai` bernilai `null` untuk mode **"Hingga Selesai"**, `target_type` (`all_units`, `selected_units`, `selected_users`), `unit_ids[]`, `user_ids[]`, `pimpinan_id`, `notulis_id`, `surat_edaran_type` (`upload`/`digital`), serta opsional `allow_schedule_overlap` (boolean untuk mengizinkan jadwal paralel unit/personel; bentrok ruangan fisik dan waktu lampau tetap diblokir). |
| `GET` | `/agendas/{agenda}` | Policy `view` / `viewStaff` | Detail lengkap agenda termasuk relasi peserta, notulensi tersanitasi, dokumentasi, dan objek `permissions` (10 flag izin aktual). |
| `PUT` / `POST` | `/agendas/{agenda}` | Policy `update` | Pembaruan agenda (gunakan `POST` + `_method=PUT` untuk unggahan multipart; mendukung `allow_schedule_overlap`). Diizinkan bagi Penyelenggara serta **Pemimpin Rapat non-penyelenggara (`pimpinan_id`, baik `staff` maupun `admin` lintas unit) saat `scheduled`/`ongoing`**. Pada payload parsial atau pembaruan oleh non-penyelenggara, sasaran peserta (`target_type`, `unit_ids`, `user_ids`), `pimpinan_id`, `notulis_id`, dan `surat_edaran` dipreservasi aman tanpa ter-wipe. |
| `DELETE` | `/agendas/{agenda}` | Policy `delete` (khusus Penyelenggara) | Hapus agenda beserta lampirannya. Khusus **Penyelenggara** (`$agenda->isOrganizer($user)`: Administrator, pembuat agenda, atau rekan Admin Unit dari unit penyelenggara); Admin Unit partisipan ditolak `403`. |
| `PATCH` | `/agendas/{agenda}/status` | Policy `manageStatus` | Ubah status agenda sesuai state machine `ALLOWED_TRANSITIONS` (`draft`, `scheduled`, `ongoing`, `completed`, `cancelled`). Diizinkan bagi Penyelenggara dan Pemimpin Rapat (`scheduled`/`ongoing`). Pembukaan `ongoing` divalidasi minimal 15 menit sebelum `waktu_mulai`; mendukung opsional `allow_schedule_overlap` saat menerbitkan jadwal. |
| `PATCH` | `/agendas/{agenda}/roles` | Policy `update` | Ubah penugasan `pimpinan_id` & `notulis_id` (hanya pegawai berstatus `is_active = true`). |
| `POST` | `/agendas/{agenda}/participants` | Policy `manageParticipants` | Tambah peserta ASN secara ad-hoc (`user_ids[]`) pada rapat berstatus `scheduled` atau `ongoing` (termasuk oleh `staff` berstatus `pimpinan_id`) tanpa menimpa daftar `selected_units`. |
| `GET` | `/agendas/{agenda}/surat-edaran` | Policy `view` / `viewStaff` | Streaming biner berkas `surat_edaran` (PDF/gambar maupun hasil render PDF surat edaran digital). |
| `POST` | `/agendas/{agenda}/surat-edaran` | Policy `manageCircular` (khusus Penyelenggara) | Unggah/ganti berkas surat edaran (`surat_edaran`: `pdf,jpg,jpeg,png,webp`, maks. 5 MB). Ditolak pada status `cancelled`. |
| `GET` | `/agendas/{agenda}/surat-edaran/digital` | Policy `view` / `viewStaff` | Membaca konfigurasi dan isi HTML surat edaran digital. |
| `PUT` / `POST` | `/agendas/{agenda}/surat-edaran/digital` | Policy `manageCircular` (khusus Penyelenggara) | Menyimpan naskah surat edaran digital (`template_type`, `nomor_surat`, `perihal`, `tanggal_surat`, `tujuan_surat`, `signer_role`, `signer_name`, dll.). |
| `GET` | `/agendas/{agenda}/notulen` | Policy `manageMinutes` | Mengambil data notulensi, kesimpulan, konfigurasi laporan, dan daftar dokumentasi untuk workstation penyuntingan notulensi. |
| `PUT` / `POST` | `/agendas/{agenda}/notulen` | Policy `manageMinutes` | Menyimpan `notulensi` dan `kesimpulan` (HTML disanitasi) serta opsional lampiran foto multipart. |
| `POST` | `/agendas/{agenda}/documentations` | Policy `manageMinutes` | Unggah foto dokumentasi (`photo` atau `photos[]` maks. 10 berkas, `jpg,jpeg,png,webp`, masing-masing maks. 4 MB; disertai `caption` / `captions[]`). |
| `DELETE` | `/agendas/{agenda}/documentations/{documentation}` | Policy `manageMinutes` | Menghapus satu foto dokumentasi rapat. |

#### Skema Objek `permissions` (`AgendaResource`)

Setiap item agenda menyertakan objek `permissions` yang dievaluasi langsung dari `AgendaPolicy` dan `Agenda::isOrganizer()` pada sisi server:

| Key | Tipe | Makna & Aturan Otorisasi |
|---|---|---|
| `can_view_admin` | `bool` | `AgendaPolicy::view` — berhak membuka tampilan pengelolaan/pemantauan agenda. |
| `can_update` | `bool` | `AgendaPolicy::update` — berhak menyunting detail rapat & penugasan peran (`roles`); mencakup Penyelenggara dan Pemimpin Rapat aktif (`scheduled`/`ongoing`). |
| `can_delete` | `bool` | `AgendaPolicy::delete` — khusus Penyelenggara (`$agenda->isOrganizer($user)`); `false` bagi Admin Unit partisipan maupun `staff`. |
| `can_manage_status` | `bool` | `AgendaPolicy::manageStatus` — berhak mengubah status rapat (Penyelenggara dan Pemimpin Rapat aktif saat `scheduled`/`ongoing`). |
| `can_manage_minutes` | `bool` | `AgendaPolicy::manageMinutes` — berhak menyunting notulensi & foto dokumentasi (Penyelenggara selain `cancelled`, serta Pimpinan/Notulis tertunjuk khusus saat `ongoing`). |
| `can_manage_circular` | `bool` | `AgendaPolicy::manageCircular` — khusus Penyelenggara (selain `cancelled`) untuk mengelola surat edaran. |
| `can_manage_participants` | `bool` | `AgendaPolicy::manageParticipants` — berhak menambah peserta ASN ad-hoc saat `scheduled`/`ongoing` (Penyelenggara dan Pemimpin Rapat `pimpinan_id`). |
| `can_edit_target_scope` | `bool` | `$agenda->isOrganizer($user)` — khusus Penyelenggara untuk mengubah `target_type` / daftar unit sasaran (`selected_units`) pada form edit; `false` bagi Pemimpin Rapat non-penyelenggara. |
| `can_attend` | `bool` | `true` bila rapat berstatus `ongoing`, pengguna memenuhi syarat peserta, dan belum tercatat hadir. |
| `can_export` | `bool` | `AgendaPolicy::view` — berhak mengunduh laporan PDF/DOCX/CSV agenda (termasuk `staff` yang ditunjuk sebagai `pimpinan_id`/`notulis_id`). |

> **Panduan Integrasi UI Mobile:** Seluruh tombol aksi pada klien mobile (`Edit`, `Hapus`, `Ubah Status`, `Atur Peran`, `Tambah Peserta`, `Notulensi`, `Surat Edaran`, `Ekspor`, dan field sasaran unit) **wajib** merujuk ke flag `agenda.permissions.*` secara *fail-closed* (`?? false`) alih-alih mengecek `user.role` secara manual.

### 2.4. Presensi Kehadiran & Streaming Media Biometrik

| Method | Path | Akses | Deskripsi & Parameter / Payload |
|---|---|---|---|
| `GET` | `/attendances/portal` | Sanctum | Feed agenda `ongoing` yang berhak dihadiri pengguna saat ini. |
| `GET` | `/agendas/{agenda}/attendance-portal` | Policy `viewStaff` | Status kelayakan & riwayat presensi pribadi pada satu agenda (`is_ongoing`, `is_eligible`, `has_attended`, `my_attendance`). |
| `POST` | `/agendas/{agenda}/attendances` | Policy `attend` | Pengiriman presensi (`selfie_file` atau `selfie_data` base64 maks. 512 KB; `signature_file` atau `signature_data` maks. 512 KB; MIME `jpeg,jpg,png,webp`). Diblokir bila agenda bukan `ongoing`, melewati batas waktu, atau peserta sudah hadir. |
| `GET` | `/agendas/{agenda}/attendances` | Policy `view` | Daftar peserta hadir & belum hadir terpaginasi (`page`, `per_page` max 100, `status`: `attended`/`unattended`, `search`). Setiap item menyertakan `can_view_biometrics`, `has_selfie`, `has_signature`, dan URL media hanya bila berhak. |
| `GET` | `/attendances/my-history` | Sanctum | Riwayat presensi pribadi (`page`, `per_page` max 50, `search`, `period`, `start_date`, `end_date`, `tipe_rapat`). |
| `GET` | `/attendances/{attendance}` | Policy `view` | Detail satu rekaman kehadiran (`AttendanceResource`). Alias: `GET /attendances/{attendance}/receipt`. |
| `GET` | `/attendances/{attendance}/selfie` | Policy `view` | Streaming biner foto swafoto peserta dengan header `Content-Type` gambar dan `Cache-Control: private, no-cache, no-store, must-revalidate`. |
| `GET` | `/attendances/{attendance}/signature` | Policy `view` | Streaming biner gambar tanda tangan digital peserta. |

### 2.5. Pengguna, Unit Kerja & Laporan

| Method | Path | Akses | Deskripsi & Parameter / Payload |
|---|---|---|---|
| `GET` | `/users/candidates` | `administrator`, `admin`, atau `staff` Pimpinan (wajib `?agenda_id={id}`) | Daftar kandidat ASN aktif lintas seluruh unit (dibatasi `limit(500)`, mendukung `search`, `unit_id`, `agenda_id`). Akun `staff` **wajib** menyertakan `?agenda_id={id}` dan hanya diizinkan bila bertindak sebagai Pimpinan Rapat (`pimpinan_id`) pada agenda berstatus `scheduled` atau `ongoing`. Parameter `include_inactive=1` didukung khusus bagi `administrator`. |
| `GET` | `/users` | `administrator`, `admin` | Daftar pegawai terpaginasi (`page`, `per_page` max 50, `search`, `role`, `status`, `unit_id`) + statistik ringkas. |
| `POST` | `/users` | Policy `create` | Tambah pegawai baru (`name`, `nip`, `username`, `email`, `role`, `unit_id`, `phone`, `is_active`, `password`). |
| `GET` / `PUT` / `DELETE` | `/users/{user}` | `UserPolicy` | Detail, ubah, dan hapus akun pengguna sesuai batasan unit/peran (Admin Unit dilarang mengubah `role`, `unit_id`, atau menonaktifkan dirinya sendiri). |
| `PATCH` | `/users/{user}/toggle-status` | Policy `update` | Aktif/nonaktifkan akun (sekaligus mencabut seluruh token saat dinonaktifkan). |
| `GET` | `/units` | `administrator`, `admin` (`403` untuk `staff`) | Daftar unit kerja (`all=true` untuk seluruh daftar dropdown tanpa paginasi, `status`, `search`, `page`, `per_page` max 50). Ditolak `403` bagi role `staff`. |
| `POST` / `GET` / `PUT` / `DELETE` | `/units`, `/units/{unit}` | `UnitPolicy` (`administrator` untuk mutasi) | Pengelolaan master data unit kerja. |
| `PATCH` | `/units/{unit}/toggle-status` | `administrator` | Aktif/nonaktifkan unit kerja. |
| `GET` | `/reports/summary` | `administrator`, `admin` | Ringkasan analitik rapat sesuai lingkup peran (`start_date`, `end_date`, `status`, `tipe` / `tipe_rapat`, `unit_id`) memuat `format_stats`, `governance_rate`, `count_with_notulen`, `attendance_rate`, `unit_stats`, `member_stats`. |
| `GET` | `/reports/agendas` | `administrator`, `admin` | Daftar rekap agenda terpaginasi (`page`, `per_page` max 50, `search`, `start_date`, `end_date`, `status`, `tipe` / `tipe_rapat`, `unit_id`). |
| `GET` | `/reports/summary/csv` | `administrator`, `admin` | Unduh rekapitulasi CSV 13 kolom berbahasa Indonesia (UTF-8 BOM + proteksi CWE-1236) dengan filter sama seperti `/reports/summary`. |
| `GET` | `/reports/agendas/{agenda}` | Policy `view` | Rekapitulasi lengkap satu agenda beserta daftar hadir dan `export_links`. |
| `POST` | `/reports/agendas/{agenda}/config/reset` | Policy `update` | Reset `report_config` agenda ke setelan bawaan instansi. |
| `GET` / `POST` | `/reports/agendas/{agenda}/export/pdf` | Policy `view` | Unduh Berita Acara PDF A4 (mendukung override `report_config` via `POST`). |
| `GET` / `POST` | `/reports/agendas/{agenda}/export/word` | Policy `view` | Unduh Berita Acara `.docx` OpenXML (mendukung override `report_config` via `POST`). |
| `GET` | `/reports/agendas/{agenda}/export/csv` | Policy `view` | Unduh CSV daftar hadir satu agenda. |

---

## 3. Ketentuan Teknis Integrasi Klien Mobile

1. **Penyimpanan Token & Isolasi Sesi:** Klien mobile menyimpan Bearer token pada `expo-secure-store`. Saat menerima `401` atau `403` dengan `code === "ACCOUNT_INACTIVE"`, klien wajib menghapus token, membersihkan cache media biometrik di `FileSystem.cacheDirectory`, mereset seluruh store state, dan mengarahkan pengguna ke layar Login.
2. **Kompresi Swafoto Sebelum Unggah:** Kamera aplikasi (`expo-camera` / galeri) wajib mengubah ukuran & mengompresi foto di sisi perangkat (`expo-image-manipulator`: target lebar `600px`, JPEG quality `0.75`, fallback `480px` `0.5` bila > 512 KB).
3. **Cache Media Biometrik Terotentikasi:** Unduhan gambar bukti (`selfie`, `signature`, `surat-edaran`) wajib dilakukan melalui helper cache terdeduplikasi memakai header `Authorization: Bearer` dan validasi status HTTP `2xx` sebelum disimpan ke disk lokal. Jika `can_view_biometrics === false`, klien tidak memanggil endpoint media melainkan menampilkan placeholder privasi.
4. **Pengiriman Multipart & Unduhan Laporan:** Unggahan surat edaran/dokumentasi menggunakan `FormData`; unduhan PDF/DOCX/CSV ke perangkat menggunakan `FileSystem.downloadAsync` ber-header `Authorization: Bearer` dan dibagikan lewat `expo-sharing`.
5. **Rujukan Klien:** Struktur modul, build, dan konvensi UI klien terdokumentasi di `README.md` pada repositori `siperapat`.

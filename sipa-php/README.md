# SIPA - Sistem Pelayanan Antrian

PHP Native + MySQL. Tampilan mengikuti desain Figma (login/daftar, pemohon, petugas, admin).

## Menjalankan dengan Laragon

1. Ekstrak folder ini ke `C:\laragon\www\sipa`.
2. Buka Laragon lalu klik **Start All** (Apache + MySQL).
3. Buat database: buka **Menu > MySQL > phpMyAdmin** (atau HeidiSQL), pilih tab **Import**, lalu impor `database.sql`.
4. Kalau MySQL Anda memakai password, ubah `config/database.php`. Bawaan Laragon: user `root`, tanpa password.
5. Buka `http://localhost/sipa/` atau `http://sipa.test`.
6. Buat akun lewat halaman **Daftar** (otomatis berperan pemohon). Untuk membuat petugas/admin pertama, jalankan di phpMyAdmin:

```sql
UPDATE users SET role='admin'   WHERE username='username_kamu';
UPDATE users SET role='petugas' WHERE username='username_petugas';
```

Setelah ada admin, akun petugas/pemohon berikutnya bisa dikelola dari menu **Kelola Pegawai** dan **Kelola Pemohon**.

## Halaman per peran

- **Pemohon:** Dashboard, Ambil Antrian, Riwayat Antrian, Bantuan.
- **Petugas:** Dashboard, Daftar dan Riwayat (ubah status), Panggil Antrian, Bantuan.
- **Admin:** Kelola Layanan, Kelola Pemohon, Kelola Pegawai. (Halaman `index.php?page=antrian` tetap bisa dibuka admin untuk mengubah status antrian.)

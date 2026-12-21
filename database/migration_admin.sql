-- Migrasi Role Admin pada tabel users
-- Jalankan file ini di phpMyAdmin jika tidak menggunakan auto-migrasi.

ALTER TABLE `users`
ADD COLUMN `role` enum('user','admin') NOT NULL DEFAULT 'user' AFTER `avatar`;

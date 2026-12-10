-- Skema Tabel Kontrol Otorisasi, Log Keamanan & Aturan Database Tertutup
CREATE TABLE IF NOT EXISTS `auth_tokens` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `user_id` INT NOT NULL,
  `token_hash` CHAR(64) NOT NULL UNIQUE,
  `expires_at` DATETIME NOT NULL,
  `revoked_at` DATETIME NULL DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY `fk_auth_tokens_user` (`user_id`),
  CONSTRAINT `fk_auth_tokens_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `security_logs` (
  `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
  `event_type` VARCHAR(40) NOT NULL,
  `endpoint` VARCHAR(255) NOT NULL,
  `http_method` VARCHAR(16) NOT NULL,
  `ip_address` VARCHAR(45) NOT NULL,
  `user_agent` VARCHAR(255) DEFAULT NULL,
  `identifier` VARCHAR(150) DEFAULT NULL,
  `user_id` INT DEFAULT NULL,
  `status_code` INT NOT NULL,
  `reason` VARCHAR(255) NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY `idx_security_logs_event` (`event_type`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Aturan Database Tertutup (Least Privilege & Localhost Only):
-- 1. MySQL dikonfigurasi pada my.ini dengan: bind-address="127.0.0.1"
-- 2. Aplikasi menggunakan akun khusus non-root (DB_USER di .env) yang hanya diberi hak DML:
--    CREATE USER IF NOT EXISTS 'ki_app'@'localhost' IDENTIFIED BY '<DB_PASS_DARI_ENV>';
--    REVOKE ALL PRIVILEGES, GRANT OPTION FROM 'ki_app'@'localhost';
--    GRANT SELECT, INSERT, UPDATE, DELETE ON `keamanan_informasi`.* TO 'ki_app'@'localhost';
--    FLUSH PRIVILEGES;

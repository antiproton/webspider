CREATE DATABASE IF NOT EXISTS webspider CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE webspider;

CREATE TABLE IF NOT EXISTS seeds (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  url VARCHAR(2048) NOT NULL,
  host VARCHAR(255) NOT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_seed_url (url(500))
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS pages (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  url VARCHAR(2048) NOT NULL,
  host VARCHAR(255) NOT NULL,
  title VARCHAR(500) NULL,
  status_code SMALLINT NULL,
  crawled_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_page_url (url(500)),
  KEY idx_host (host)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS media (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  page_url VARCHAR(2048) NOT NULL,
  media_url VARCHAR(2048) NOT NULL,
  filename VARCHAR(255) NOT NULL,
  extension VARCHAR(12) NOT NULL,
  media_type VARCHAR(30) NOT NULL,
  downloaded TINYINT(1) NOT NULL DEFAULT 0,
  file_size BIGINT UNSIGNED NULL,
  image_width INT UNSIGNED NULL,
  image_height INT UNSIGNED NULL,
  discovered_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_media_url (media_url(500)),
  KEY idx_type (media_type),
  KEY idx_downloaded (downloaded)
) ENGINE=InnoDB;

-- PHP WebSpider | Version 1.1.0 | 10.12.2026
-- Dr. R. Urban / ChatGPT | Copyright (c) 2026 Dr. R. Urban
-- SPDX-License-Identifier: MIT
-- Suchlaufzuordnung; wiederholt ausführbar.
CREATE TABLE IF NOT EXISTS search_runs (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 started_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS search_run_media (
 run_id BIGINT UNSIGNED NOT NULL,
 media_id BIGINT UNSIGNED NOT NULL,
 PRIMARY KEY (run_id, media_id),
 FOREIGN KEY (run_id) REFERENCES search_runs(id) ON DELETE CASCADE,
 FOREIGN KEY (media_id) REFERENCES media(id) ON DELETE CASCADE
) ENGINE=InnoDB;

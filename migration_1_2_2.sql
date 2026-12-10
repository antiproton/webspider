-- PHP WebSpider | Version 1.1.0 | 10.12.2026
-- ChatGPT / Dr. R. Urban | Copyright (c) 2026 Dr. R. Urban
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

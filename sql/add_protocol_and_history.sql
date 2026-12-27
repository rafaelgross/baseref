-- BaseRef: review protocol, filters per search and vote history (December 2026)
-- Existing installations: run once after updating. Safe to run again (MariaDB 10.3+).

ALTER TABLE projects
  ADD COLUMN IF NOT EXISTS protocol_registry VARCHAR(255) NULL COMMENT 'Protocol registration (e.g. PROSPERO CRD42..., OSF)',
  ADD COLUMN IF NOT EXISTS protocol_version  VARCHAR(50)  NULL COMMENT 'Protocol version',
  ADD COLUMN IF NOT EXISTS protocol_url      VARCHAR(500) NULL COMMENT 'Link to the published protocol';

ALTER TABLE search_sources
  ADD COLUMN IF NOT EXISTS search_filters TEXT NULL COMMENT 'Filters applied in the database (years, language, document type...)';

CREATE TABLE IF NOT EXISTS screening_decision_history (
  id INT AUTO_INCREMENT PRIMARY KEY,
  article_id INT NOT NULL,
  reviewer_id INT NULL,
  is_consensus TINYINT(1) NOT NULL DEFAULT 0,
  phase ENUM('screening','eligibility') NOT NULL,
  action ENUM('vote','undo') NOT NULL DEFAULT 'vote',
  decision ENUM('include','exclude','uncertain') NULL,
  reason_id INT NULL,
  notes TEXT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_article (article_id),
  KEY idx_reviewer (reviewer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

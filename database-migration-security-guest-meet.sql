-- Select the Railway database from the SQL console before running this file.
-- This one-time migration is for existing installations; do not rerun it.

ALTER TABLE users
  ADD COLUMN is_guest TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN totp_secret_ciphertext VARCHAR(255) DEFAULT NULL,
  ADD COLUMN totp_enabled TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN totp_last_counter BIGINT UNSIGNED DEFAULT NULL;

ALTER TABLE meetings
  ADD COLUMN guest_link_token CHAR(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  ADD COLUMN guest_admission_mode ENUM('direct', 'approval') NOT NULL DEFAULT 'direct',
  ADD UNIQUE KEY meetings_guest_link_token_unique (guest_link_token);

CREATE TABLE IF NOT EXISTS meeting_guest_joins (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  meeting_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  status ENUM('pending', 'approved', 'denied') NOT NULL DEFAULT 'pending',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY meeting_guest_join_unique (meeting_id, user_id),
  KEY meeting_guest_join_lobby_index (meeting_id, status, created_at),
  CONSTRAINT meeting_guest_join_meeting_fk FOREIGN KEY (meeting_id) REFERENCES meetings (id) ON DELETE CASCADE,
  CONSTRAINT meeting_guest_join_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB;

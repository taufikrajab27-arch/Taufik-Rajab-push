CREATE DATABASE IF NOT EXISTS edustream
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE edustream;

CREATE TABLE IF NOT EXISTS mahasiswa (
  nim VARCHAR(20) NOT NULL,
  full_name VARCHAR(100) NOT NULL,
  study_program VARCHAR(100) NOT NULL,
  semester TINYINT UNSIGNED NOT NULL DEFAULT 1,
  semester_started_at DATE DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (nim)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS users (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  nim VARCHAR(20) DEFAULT NULL,
  email VARCHAR(254) NOT NULL,
  display_name VARCHAR(100) DEFAULT NULL,
  avatar_path VARCHAR(255) DEFAULT NULL,
  country VARCHAR(32) NOT NULL DEFAULT 'indonesia',
  province_code VARCHAR(8) DEFAULT NULL,
  province_name VARCHAR(100) DEFAULT NULL,
  regency_code VARCHAR(8) DEFAULT NULL,
  regency_name VARCHAR(100) DEFAULT NULL,
  district_code VARCHAR(12) DEFAULT NULL,
  district_name VARCHAR(100) DEFAULT NULL,
  village_code VARCHAR(16) DEFAULT NULL,
  village_name VARCHAR(100) DEFAULT NULL,
  password_hash VARCHAR(255) NOT NULL,
  is_guest TINYINT(1) NOT NULL DEFAULT 0,
  totp_secret_ciphertext VARCHAR(255) DEFAULT NULL,
  totp_enabled TINYINT(1) NOT NULL DEFAULT 0,
  totp_last_counter BIGINT UNSIGNED DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY users_email_unique (email),
  UNIQUE KEY users_nim_unique (nim),
  KEY users_nim_index (nim),
  CONSTRAINT users_mahasiswa_fk FOREIGN KEY (nim) REFERENCES mahasiswa (nim) ON UPDATE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS oauth_accounts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  provider VARCHAR(16) NOT NULL,
  provider_user_id VARCHAR(191) NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  email VARCHAR(254) DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY oauth_provider_user_unique (provider, provider_user_id),
  KEY oauth_user_id_index (user_id),
  CONSTRAINT oauth_accounts_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS characters (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(100) NOT NULL,
  description VARCHAR(500) NOT NULL DEFAULT '',
  greeting TEXT NOT NULL,
  visibility VARCHAR(16) NOT NULL DEFAULT 'public',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY characters_user_id_index (user_id),
  CONSTRAINT characters_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS character_chat_sessions (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  character_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  started_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY character_chat_user_unique (character_id, user_id),
  KEY character_chat_character_index (character_id),
  KEY character_chat_user_index (user_id),
  CONSTRAINT character_chat_character_fk FOREIGN KEY (character_id) REFERENCES characters (id) ON DELETE CASCADE,
  CONSTRAINT character_chat_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS character_chat_messages (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  character_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  sent_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY chat_message_character_index (character_id),
  KEY chat_message_user_index (user_id),
  KEY chat_message_sent_index (sent_at),
  CONSTRAINT chat_message_character_fk FOREIGN KEY (character_id) REFERENCES characters (id) ON DELETE CASCADE,
  CONSTRAINT chat_message_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS meetings (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  room_code CHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  host_user_id BIGINT UNSIGNED NOT NULL,
  title VARCHAR(120) NOT NULL,
  status ENUM('active', 'ended') NOT NULL DEFAULT 'active',
  guest_link_token CHAR(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  guest_admission_mode ENUM('direct', 'approval') NOT NULL DEFAULT 'direct',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  ended_at TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY meetings_room_code_unique (room_code),
  UNIQUE KEY meetings_guest_link_token_unique (guest_link_token),
  KEY meetings_host_created_index (host_user_id, created_at),
  CONSTRAINT meetings_host_fk FOREIGN KEY (host_user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS meeting_participants (
  meeting_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  joined_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_seen_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  left_at TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (meeting_id, user_id),
  KEY meeting_participant_user_date_index (user_id, joined_at),
  KEY meeting_participant_presence_index (meeting_id, last_seen_at, left_at),
  CONSTRAINT meeting_participants_meeting_fk FOREIGN KEY (meeting_id) REFERENCES meetings (id) ON DELETE CASCADE,
  CONSTRAINT meeting_participants_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB;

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

CREATE TABLE IF NOT EXISTS meeting_signals (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  meeting_id BIGINT UNSIGNED NOT NULL,
  sender_user_id BIGINT UNSIGNED NOT NULL,
  recipient_user_id BIGINT UNSIGNED NOT NULL,
  signal_type ENUM('offer', 'answer', 'candidate') NOT NULL,
  payload MEDIUMTEXT NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY meeting_signal_recipient_index (meeting_id, recipient_user_id, id),
  KEY meeting_signal_created_index (created_at),
  CONSTRAINT meeting_signals_meeting_fk FOREIGN KEY (meeting_id) REFERENCES meetings (id) ON DELETE CASCADE,
  CONSTRAINT meeting_signals_sender_fk FOREIGN KEY (sender_user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT meeting_signals_recipient_fk FOREIGN KEY (recipient_user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS user_meeting_preferences (
  user_id BIGINT UNSIGNED NOT NULL,
  email_notifications TINYINT(1) NOT NULL DEFAULT 1,
  default_camera_enabled TINYINT(1) NOT NULL DEFAULT 1,
  default_mic_muted TINYINT(1) NOT NULL DEFAULT 1,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id),
  CONSTRAINT user_meeting_preferences_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB;
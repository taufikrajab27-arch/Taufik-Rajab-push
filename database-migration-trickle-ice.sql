-- Select the application database before running this migration.
-- Required for existing installations before deploying trickle ICE signaling.

ALTER TABLE meeting_signals
  MODIFY COLUMN signal_type ENUM('offer', 'answer', 'candidate') NOT NULL;

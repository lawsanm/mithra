-- ============================================================================
--  MITHRA — 032 What happened on a moderated damage case (Plan 3.6, §10.5)
--
--  Append-only history of the moderator's steps: information asked for, the
--  resolution recorded, amended or withdrawn, and escalation to the Admin.
--  The current resolution stays in moderator_resolutions.
-- ============================================================================

USE mithra;

CREATE TABLE damage_case_events (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  damage_claim_id INT UNSIGNED NOT NULL,
  actor_id        INT UNSIGNED NOT NULL,
  action          ENUM('info_requested','resolution_recorded','resolution_amended',
                       'resolution_withdrawn','escalated') NOT NULL,
  note            TEXT NULL,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_dcev_claim (damage_claim_id, created_at, id),
  KEY idx_dcev_actor (actor_id),
  CONSTRAINT fk_dcev_claim FOREIGN KEY (damage_claim_id) REFERENCES damage_claims (id),
  CONSTRAINT fk_dcev_actor FOREIGN KEY (actor_id) REFERENCES users (id)
) ENGINE=InnoDB;

-- Resolutions recorded before this history existed.
INSERT INTO damage_case_events (damage_claim_id, actor_id, action, note, created_at)
SELECT damage_claim_id, moderator_id, 'resolution_recorded', notes, met_at
  FROM moderator_resolutions
 WHERE met_at IS NOT NULL;

-- The dashboard counts the cases a division settled this month.
ALTER TABLE moderator_resolutions
  ADD KEY idx_mr_closed (closed_at);

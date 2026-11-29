-- ============================================================================
--  MITHRA — 031 "Request more info" on a verification (Plan §18.1, §6.5)
--
--  A moderator who cannot decide an application yet asks the applicant for
--  more. The membership stays 'pending' (or, for an extension, keeps its live
--  status with renewal_requested_at set), so every existing queue, count and
--  guard keeps working; these columns only record the question and the answer.
--
--    info_requested_at   when the moderator last asked
--    info_requested_by   which moderator asked
--    info_request_note   what they asked for — the applicant sees it
--    info_replied_at     when the applicant answered; NULL while it is awaited
--    info_reply          the applicant's own note, optional
--
--  A request is awaiting the applicant while info_requested_at is set and
--  info_replied_at is NULL. Asking again clears the old answer.
--
--  Run after 030_record_moderator_candidate_evidence.sql.
-- ============================================================================

USE mithra;

ALTER TABLE user_divisions
  ADD COLUMN info_requested_at DATETIME     NULL AFTER expiry_reminded_at,
  ADD COLUMN info_requested_by INT UNSIGNED NULL AFTER info_requested_at,
  ADD COLUMN info_request_note VARCHAR(500) NULL AFTER info_requested_by,
  ADD COLUMN info_replied_at   DATETIME     NULL AFTER info_request_note,
  ADD COLUMN info_reply        VARCHAR(500) NULL AFTER info_replied_at,
  ADD CONSTRAINT fk_ud_info_requester FOREIGN KEY (info_requested_by) REFERENCES users (id) ON DELETE SET NULL;

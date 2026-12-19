-- AuthSign: record when a signing key was retired, so it stays published in the
-- JWKS for a grace window (max token TTL + leeway) and no longer. Run after 002.
-- Existing 'retired' rows get NULL (= already unpublished, as before).

ALTER TABLE `signing_keys` ADD COLUMN `retired_at` INT UNSIGNED NULL AFTER `status`;

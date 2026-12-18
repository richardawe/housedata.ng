-- ---------------------------------------------------------------------
-- Public-form abuse protection (15 Dec 2026).
--
-- Run once, manually, BEFORE deploying the code that uses it:
--
--   psql "host=localhost port=5432 dbname=<yourdb> user=<youruser>" -f db/migrations/0005_form_abuse_protection.sql
--
-- 1. Sign-in links no longer create an account when requested. The token
--    carries the address instead, and the users row is only created when
--    the link is completed. Tokens issued before this migration keep their
--    user_id and still work.
-- 2. email_suppressions: addresses the site must never email (unsubscribed,
--    bounced, complained, or marked do-not-contact by hand). Nothing feeds
--    it automatically yet — there is no bounce/complaint webhook today.
--
-- Send history for the "one email per address per day" and hourly caps
-- reuses the existing rate_limits table (buckets signin_sent, lead_sent),
-- so no table is needed for that.
-- ---------------------------------------------------------------------

ALTER TABLE magic_link_tokens ALTER COLUMN user_id DROP NOT NULL;
ALTER TABLE magic_link_tokens ADD COLUMN email text;
ALTER TABLE magic_link_tokens ADD CONSTRAINT magic_link_tokens_user_or_email
  CHECK (user_id IS NOT NULL OR email IS NOT NULL);

CREATE TABLE email_suppressions (
  id           serial PRIMARY KEY,
  email_lower  text NOT NULL UNIQUE,
  reason       text NOT NULL CHECK (reason IN ('unsubscribe', 'bounce', 'complaint', 'do_not_contact')),
  source       text,
  created_at   timestamptz NOT NULL DEFAULT now()
);

-- Speeds up the rolling-hour count per bucket.
CREATE INDEX rate_limits_bucket_window_start_idx ON rate_limits (bucket, window_start);

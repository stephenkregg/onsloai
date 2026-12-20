# Identity & membership work: migrations and rollback

Each phase ships as its own `claude/…` branch and is published with **Receive Claude**.
Database changes only add columns or tables, so older code keeps working if a phase is rolled back.

## How to apply database changes

After publishing, open **Admin → System Overview**. If it shows "Database needs updating", select **Fix**
(or run `php bin/console migrate` on the server). Until then the new pages fall back to safe defaults.

## Rolling back code

Revert the phase's merge commit on GitHub (`Receive Claude: merge claude/…`) and select **Update**,
or upload the previous release zip in **Admin → Settings → Updates**.

## Phase 1 — Plan builder (`035_plan_builder.php`)

Adds to `membership_plans`: `description`, `is_free`, `yearly_price_cents`, `free_app_downloads`,
`paid_app_downloads`, `support_level`, `team_messaging`, `sort_order`; adds `memberships.billing_period`.
Renames the default plans' display names to "Starter Member" and "PRO Member" (keys stay `free` and `pro`).

Rolling back the code is enough. The extra columns are ignored by older code. To remove them anyway
(back up first; SQLite needs 3.35+):

```sql
ALTER TABLE membership_plans DROP COLUMN description;
ALTER TABLE membership_plans DROP COLUMN is_free;
ALTER TABLE membership_plans DROP COLUMN yearly_price_cents;
ALTER TABLE membership_plans DROP COLUMN free_app_downloads;
ALTER TABLE membership_plans DROP COLUMN paid_app_downloads;
ALTER TABLE membership_plans DROP COLUMN support_level;
ALTER TABLE membership_plans DROP COLUMN team_messaging;
ALTER TABLE membership_plans DROP COLUMN sort_order;
ALTER TABLE memberships DROP COLUMN billing_period;
UPDATE membership_plans SET display_name = 'Free' WHERE plan_key = 'free';
UPDATE membership_plans SET display_name = 'Pro' WHERE plan_key = 'pro';
DELETE FROM schema_migrations WHERE migration = '035_plan_builder.php';
```

Members on plans created in the plan builder should be moved back first
(`UPDATE memberships SET plan_key = 'pro' WHERE plan_key NOT IN ('free','pro','admin') AND stripe_subscription_id IS NOT NULL;`),
because older code only knows `free`, `pro` and `admin`.

## Phase 2 — Account security (`036_account_security.php`)

Adds to `users`: `email_verified_at` (set to `created_at` for every existing member, so nobody is asked to verify),
`password_changed_at`, `two_factor_secret` (encrypted with `APP_KEY`), `two_factor_enabled_at`,
`two_factor_recovery_codes` (hashed), `two_factor_last_step`.
New tables: `account_tokens` (hashed email-link tokens), `user_sessions`, `rate_limit_hits`, `security_events`.

Email verification is only enforced while Resend is configured and `APP_URL` is set, so a missing email
provider can't lock new members out.

Rolling back the code is enough; old code ignores the new columns and tables. Members who turned on
two-factor would simply stop being asked for a code. To remove the schema (back up first):

```sql
DROP TABLE security_events;
DROP TABLE rate_limit_hits;
DROP TABLE user_sessions;
DROP TABLE account_tokens;
ALTER TABLE users DROP COLUMN two_factor_last_step;
ALTER TABLE users DROP COLUMN two_factor_recovery_codes;
ALTER TABLE users DROP COLUMN two_factor_enabled_at;
ALTER TABLE users DROP COLUMN two_factor_secret;
ALTER TABLE users DROP COLUMN password_changed_at;
ALTER TABLE users DROP COLUMN email_verified_at;
DELETE FROM schema_migrations WHERE migration = '036_account_security.php';
```

## Phase 3 — Central permissions and team management (`037_permissions_and_team_roles.php`)

Adds to `team_members`: `member_role` (manager / member / viewer, default member), `status` (active / suspended,
default active), `suspended_at`. New tables: `user_roles` (e.g. `developer`) and `team_activity`.
Everyone who already had ONSLO Developer installed or owned an AppZone app is granted the `developer` role,
and developer approval stays off (`platform_settings.developer_approval_required` absent or `0`), so nobody loses access.

All permission checks live in `app/Auth/abilities.php` (Gate) and `app/Auth/Policies/`.

Rolling back the code is enough. Old code ignores the new columns, so suspended members would get access
back and everyone would act as a plain Member. To remove the schema (back up first):

```sql
DROP TABLE team_activity;
DROP TABLE user_roles;
ALTER TABLE team_members DROP COLUMN suspended_at;
ALTER TABLE team_members DROP COLUMN status;
ALTER TABLE team_members DROP COLUMN member_role;
DELETE FROM platform_settings WHERE setting_key = 'developer_approval_required';
DELETE FROM schema_migrations WHERE migration = '037_permissions_and_team_roles.php';
```

## Plans list, Upgrade page and usage limits (`038_usage_limits.php`)

Adds `users.usage_blocked_since` and `users.deletion_flagged_at`. Accounts are only ever *flagged* (after 30 days
at 100% of storage or Assistant tokens); nothing is deleted automatically. The flag is checked whenever an admin
opens System Overview, or daily with `php bin/console usage:sweep` from a cPanel cron job.

Rolling back the code is enough. To remove the columns (back up first):

```sql
ALTER TABLE users DROP COLUMN deletion_flagged_at;
ALTER TABLE users DROP COLUMN usage_blocked_since;
DELETE FROM schema_migrations WHERE migration = '038_usage_limits.php';
```

## Team Member Seat Packs and AI Credit Packs (`039_addon_packs.php`)

New tables: `addon_packs` (managed in Admin → Settings → Plans; seeded with the five seat packs and four AI Credit
Packs) and `addon_subscriptions` (each member's Stripe pack subscriptions, keeping the quantity and price they bought at).
Seat packs add to `TeamService::seatLimit()`; AI Credit Packs add tokens to the monthly Assistant budget in `AiBudgetService`.
The old one-time token packs are no longer offered on the Billing page, but tokens already bought still work.

Before rolling back, cancel active pack subscriptions in Stripe (old code would ignore them, so members would keep paying
without getting the seats or tokens). Then rolling back the code is enough. To remove the schema (back up first):

```sql
DROP TABLE addon_subscriptions;
DROP TABLE addon_packs;
DELETE FROM schema_migrations WHERE migration = '039_addon_packs.php';
```

## Phase 4 — Account page (`040_account_profile.php`)

Adds `users.avatar_updated_at`. Pictures are stored as `var/avatars/<user id>.jpg` (inside `var/`, so deploys never
touch them). Theme and notification choices live in the existing `user_preferences` JSON
(`theme`, `notify_usage_email`, `notify_team_email`, `usage_emailed_level`). Email changes use `account_tokens`
with purpose `change_email`. `/profile` now redirects to `/account`.

Rolling back the code is enough. To remove the schema (back up first):

```sql
ALTER TABLE users DROP COLUMN avatar_updated_at;
DELETE FROM schema_migrations WHERE migration = '040_account_profile.php';
```
and delete the `var/avatars/` folder.

## Prompt 4 — R2 Storage and Apps (`041_r2_storage_and_apps.php`)

Nothing is deleted from the old bucket, so going back only needs the settings and tables:

1. In `.env`, remove `R2_ENV`, `R2_STORAGE_BUCKET`, `R2_APPS_BUCKET` and `R2_OLD_BUCKET`, and set `R2_BUCKET=onsloai-user-storage`. The site reads the old bucket again with the old layout.
2. Optional, to remove the new tables:

```sql
DROP TABLE application_files;
DROP TABLE application_versions;
DROP TABLE applications;
DROP TABLE storage_bucket_moves;
DROP TABLE storage_failed_operations;
DROP TABLE storage_activity;
DROP TABLE storage_drive_numbers;
ALTER TABLE storage_drives DROP COLUMN file_count;
ALTER TABLE storage_drives DROP COLUMN counted_at;
DELETE FROM platform_settings WHERE setting_key IN ('r2_move_cursor', 'r2_live_check');
DELETE FROM schema_migrations WHERE migration = '041_r2_storage_and_apps.php';
```

Drive titles changed from "My Drive"/"Drive N" to "Storage Drive"/"Storage Drive #N" stay as they are (members can rename them).

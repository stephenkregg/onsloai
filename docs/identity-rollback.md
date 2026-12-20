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

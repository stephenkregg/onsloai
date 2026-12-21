# Team Member invitations

Host Members (and active Team Managers acting for their Host) invite Team Members by email from
**Settings → Team Members** (`/settings/team`). The same tools are on the Team page (`/team`).

## Flow

1. The Host enters an email. `TeamInvitationService::create()` validates it, refuses duplicates
   (pending invite, existing member of any team, the Super Admin), checks seats, then stores a pending
   row in `team_invitations` with the SHA-256 hash of a new 256-bit random token and a 7-day expiry.
2. An ONSLO-branded email (`resources/views/emails/team-invitation.php`, HTML plus plain text) is sent
   through Resend with an **Accept Invitation** button linking to
   `APP_URL/team/invitations/accept/<64-character token>`.
   If email is not set up, the Host sees the link once on the page so they can send it themselves.
3. The recipient opens the link. Guests are offered **Sign in** or **Create account** (the email field
   is prefilled); the token waits in their session and they come back to the invitation afterwards.
   Registering from the link with the invited address counts as email verification.
4. Signed in with the invited address, they press **Accept Invitation**. In one transaction the account
   is added to the Host's team as an active Team Member (`role_key = member`, `member_role = member`),
   the acceptance is recorded in `team_invitation_acceptances` and the pending row is removed. The Host
   is notified by email (if their notification setting allows) and the event appears in Team activity.

## Rules

| Rule | Where |
|---|---|
| Tokens: `random_bytes(32)`, only the SHA-256 hash is stored | `TeamInvitationService::issueToken()` |
| Expire after 7 days; expired links show "expired" and hold no seat | `TTL_SECONDS`, `TeamService::unexpiredInvitationSql()` |
| One-time: accepted links show "already accepted" | `team_invitation_acceptances` |
| Only the account with the invited email can accept | `TeamInvitationService::accept()` |
| Seats: members occupy seats; pending invites reserve one each (existing policy); acceptance re-checks the limit (plan seats + Seat Packs) | `TeamService::seatSummary()`, `seatLimit()` |
| One team per account (unique `team_members.user_id`) | migration 012 |
| Resend: new token (old link stops working), fresh 7 days, 1-minute cooldown, 3 per invitation per hour | `TeamInvitationService::resend()` |
| Rate limits: 30 invitations per Host per hour; 60 link views per IP per 15 min; 10 accept attempts per user per 15 min | `RateLimiter` buckets `team-invite:*` |
| Cancel removes the invitation, so its link stops working | `TeamService::cancelInvitation()` |

## Setup

1. **Database update.** Run Admin → System Overview → **Fix** on "Database update needed", or
   `php bin/console migrate`. This applies `047_team_invitation_links.php`. Until then the page shows a
   notice and invitations cannot be sent as links.
2. **APP_URL.** Set `APP_URL=https://www.onsloai.com` in `.env`. Links are always built from APP_URL,
   never from the request's Host header.
3. **Email (Resend).** In Super Admin → Settings → API Keys → Resend, enter an API key and a sender
   address on a domain verified in Resend (for example `team@onsloai.com`), then press **Save & verify**.
   In Resend, add the onsloai.com domain and publish the SPF, DKIM (and ideally DMARC) DNS records it
   shows. Without this the Host sees "email not set up" and gets a one-time link to share instead.
   For local copies, `MAIL_DRIVER=log` writes emails to the PHP error log instead of sending them.

## Rollback

`DROP TABLE team_invitation_acceptances;` then drop `token_hash`, `expires_at`, `last_sent_at`,
`send_count` and the index `team_invitations_token` from `team_invitations`. Pending invitations can
still be accepted from the Team page without the link columns.

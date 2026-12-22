# Join Meeting REST API v1

Base path `/api/v1`. JSON requests use `Accept: application/json`. Responses use `{meeting}`, `{meetings}`, `{user}`, `{admission}`, or an explicit message. Validation failures are Laravel 422 responses with `message` and `errors`. Authentication failures are 401; policy/admission denials 403; missing IDs 404; capacity 409; ended/expired 410; locked 423; throttled 429; media-service outage 503.

## Browser sessions

First GET `/sanctum/csrf-cookie`. Send credentials on all API requests, and send the decrypted `XSRF-TOKEN` cookie as `X-XSRF-TOKEN` on mutations. Axios is configured with `withCredentials` and `withXSRFToken`. Use the same origin in production. Guests also need cookies and CSRF; do not strip them in a proxy. No long-lived API bearer token is stored in localStorage.

| Method | Endpoint | Who | Request / response |
|---|---|---|---|
| GET | `/auth/csrf` | Public | `{csrf_token}` for native clients that cannot read the `XSRF-TOKEN` cookie; send it as `X-CSRF-TOKEN`. CORS keeps other browser origins from reading it. The token rotates on sign-in and logout |
| POST | `/auth/firebase` | Public + CSRF, 10/min/IP | `{id_token}` from Firebase Google sign-in → `{user}` and regenerated session; Admin verification in production, opt-in Google REST verification locally |
| POST | `/auth/google` | Public + CSRF, 10/min/IP | `{credential}` from Google Identity Services (button or One Tap) → `{user}` and regenerated session. Exchanged for the Firebase identity, so accounts keep their Firebase UID; an older password account with the same Google-verified email is claimed once |
| GET | `/auth/google/start` | Public, 10/min/IP | App sign-in, opened in a browser sheet: `?code_challenge=` (S256, 43 chars) `&redirect_uri=` (must start with a `GOOGLE_APP_REDIRECTS` prefix) → redirect to Google |
| GET | `/auth/google/callback` | Google redirect | Resolves the account, then redirects to the app's `redirect_uri` with `?code=` (one-time, 2 min) or `?error=cancelled\|failed\|unavailable` |
| POST | `/auth/google/redeem` | Public + CSRF, 10/min/IP | `{code, code_verifier}` → `{user}` and regenerated session |
| GET | `/auth/me` | Active authenticated session | `{user}` |
| POST | `/auth/logout` | Active authenticated session + CSRF | Invalidates session; 204 |
| POST | `/meetings` | Active authenticated user + CSRF, 20/hour/user | `{title, max_participants?}` → 201 `{meeting}` including `share_url` |
| GET | `/meetings` | Active authenticated session | Latest 30 meetings hosted by caller |
| GET | `/meetings/{code}` | Public link holder | Limited metadata: title, host name, lifecycle, access, capacity, `is_host`, dates, share URL |
| POST | `/meetings/{code}/admission-request` | Guest or signed-in user + CSRF, join limiter | `{display_name}` → own admission status. Repeated requests do not reset rejected/approved status |
| POST | `/meetings/{code}/join` | Host or approved participant + CSRF, join limiter | `{display_name}` → `{token, server_url, identity, meeting}` |
| POST | `/meetings/{code}/leave` | Current session's participant + CSRF | Removes only caller's LiveKit identity |
| GET | `/meetings/{code}/participants` | Host only | `{participants, admissions}` (pending requests) |
| POST | `/meetings/{code}/admit` | Host + CSRF | `{admission_id}` → approved admission |
| POST | `/meetings/{code}/reject` | Host + CSRF | `{admission_id}` → rejected admission |
| POST | `/meetings/{code}/remove` | Host + CSRF | `{identity}` → disconnect and revoke admission for this identity |
| POST | `/meetings/{code}/access` | Host + CSRF | `{locked: boolean}` → lock/unlock new joining |
| POST | `/meetings/{code}/end` | Host + CSRF | Tombstone meeting, delete LiveKit room, block future tokens. 503 means closure persisted but disconnect retry is pending |
| POST | `/meetings/{code}/reopen` | Host + CSRF, 20/hour/user | Reopens an ended or expired meeting under the same code with a fresh duration window and a new LiveKit room; unlocked, instant (scheduling cleared). Earlier approvals and pending requests are cleared; rejections and removals persist. 409 if still open |
| POST | `/livekit/webhook` | Signed LiveKit server only | Raw `application/webhook+json` body, JWT in Authorization. Exempt from browser sessions/CSRF. Signature and body hash verified by SDK; unique event IDs deduplicate |

The meeting path uses the random 7-character code (lowercase letters and digits without 0/o/1/l/i; meetings created earlier keep their 32-character hex code), not the numeric database ID. UUID identifies the internal LiveKit room. Never accept `user_id`, `host_id`, `role`, or guest identity from client input.

Join and admission requests share limits of 30/min/session and 3000/min/IP (`MEETING_JOIN_IP_PER_MINUTE`); general browser API traffic is limited to 120/min/user or guest session and 3000/min/IP (`MEETING_API_IP_PER_MINUTE`). The IP ceilings are sized for a 100-person room behind one NAT: everyone in a call polls metadata every 5 seconds and waiting guests poll admission every 3 seconds. The webhook limit is 1200/min/IP. Cookie-authenticated API mutations all use the Laravel web middleware; webhook alone uses the API middleware.

## Example flow

Host: Google ID token exchange → create meeting → join without waiting → share `share_url` → poll host participant endpoint → approve guests.

Guest: read metadata → request admission with a name → poll the same endpoint for own status → explicitly join after approval → connect LiveKit using returned token. Tokens are held in React memory only. Leaving uses only the session-derived identity.

`created` becomes `active` only after a trusted participant-joined event, and `ended` after host end, room-finished, or expiry reconciliation. The `meetings:reconcile` scheduler must run every minute. Maximum duration starts at creation.

## Scheduled meetings and bookings

`POST /meetings` additionally accepts `scheduled_at` (future ISO-8601 instant with explicit UTC/offset, within one year), `timezone` (IANA name), and `duration_minutes` (15 through configured maximum). It creates a `scheduled` meeting and books the authenticated host. Existing instant meeting requests are unchanged. Responses also include `scheduled_at`, `timezone`, `duration_minutes`, `booking_count`, `is_booked`, `can_join`, and `email_reminder_mode` (`preview`, `delivery`, or `unavailable`). Public metadata reveals counts, not other attendees' identities/emails. `can_join` is computed using server time so waiting browsers open the prejoin at the scheduled time. Early joins/admission requests return 425.

All routes below require an active authenticated session. Mutations require CSRF:

| Method | Endpoint | Behavior |
|---|---|---|
| GET | `/bookings` | Caller’s active scheduled/booked meetings only |
| POST | `/meetings/{code}/book` | Idempotent booking for the caller; optional `timezone`; enforces capacity including host |
| POST | `/meetings/{code}/unbook` | Cancels caller’s booking; automatic host booking requires cancelling the meeting instead |
| GET | `/notifications` | Caller’s latest 30 reminders, unread count, and email mode |
| POST | `/notifications/{uuid}/read` | Mark only caller’s notification read; another user’s ID returns 404 |

The existing host-only `/meetings/{code}/end` cancels a future meeting, blocking joins/bookings and pending reminders. Booking requests cannot choose a recipient email or user ID. Reserved places cannot be consumed by unbooked participants. All non-hosts still need admission to receive media tokens.

# Live updates (real time)

Pages update by themselves when someone else changes something. Nobody needs to refresh.

| What | Who sees it live |
|---|---|
| Notifications (badge and list) | the person notified |
| Chat (open conversation, contact list, unread badge) | both people in the conversation |
| Appointments (calendar, free time slots, lists, details, dashboards) | the student and the staff of that office |
| Announcements (landing page, announcement pages, dashboards) | everyone, including signed-out visitors |
| Feedback (lists, dashboards) | the student and the staff of that office |
| Document sheets (rows, columns) | staff of the office that owns the sheet |

## Starting it

The live updates go through a small server called the **Mercure hub**, which runs in Docker next to MySQL:

```bash
docker compose up -d mercure    # once; it restarts by itself afterwards
symfony serve -d                # the app, as usual
```

If the hub is not running, the site still works exactly as before; badges then check for news every 15 seconds.

### Opening the site from another device (any IP or hostname)

Nothing needs to be configured. Each page connects to the hub on **port 3000 of the same host it was opened with**: `http://192.168.1.20:8000` → hub at `http://192.168.1.20:3000`. To let phones or other computers in:

```bash
symfony serve -d --no-tls --allow-all-ip
```

Allow ports **8000** and **3000** through the Windows firewall. The hub port can be changed with `MERCURE_PORT` (in `.env.local` and before `docker compose up`).

## Settings (`.env`, override in `.env.local`)

| Variable | Default | Meaning |
|---|---|---|
| `MERCURE_URL` | `http://127.0.0.1:3000/.well-known/mercure` | Where the app sends updates (same machine). |
| `MERCURE_PORT` | `3000` | Port browsers use to reach the hub. |
| `MERCURE_JWT_SECRET` | development value | Signs tokens. **Change it outside development**, in `.env.local` and in the hub's environment. |
| `MERCURE_JWT_ISSUER` | `https://localhost` | Token issuer; must match the hub's `MERCURE_TRUSTED_ISSUERS`. |
| `MERCURE_AUDIENCE` | `https://sas.local/hub` | Fixed name of the hub that tokens are issued for; must match the hub's `resource_identifier`. Never fetched. |
| `MERCURE_PUBLIC_URL` | `http://localhost:3000/...` | Not used by pages (the Symfony CLI may override it; that is fine). |

`docker-compose.yaml` reads the same variables, so the hub and the app always agree.

## How it works

```
 browser / phone app                 Symfony app                         Mercure hub (:3000)
 ───────────────────                 ───────────                         ───────────────────
 saves something  ───── HTTP ─────▶  Doctrine saves it
                                     RealtimeEntityListener notes
                                     "appointment 77 changed"
                                     RealtimeFlushListener sends it  ──▶  forwards to everyone
                                     only if the request succeeded        allowed to listen
 open page  ◀──────────────────────────── stream (SSE) ─────────────────  {"type":"appointment.changed",...}
 re-loads the changed part
 from the app (permission-checked)
```

- **Messages carry only ids and a type**, never private content. A page that receives one reloads the affected part through the normal pages, so every permission check still applies.
- **Channels (topics):** `https://sas.local/user/{id}` (one person), `https://sas.local/unit/{id}` (one office), `https://sas.local/announcements` (public). These are names, not web addresses. Students get their own channel; staff get their office's; the VPSAS, admins and directors get the offices they oversee (`https://sas.local/unit/:id` covers all).
- **Tokens:** each signed-in page gets a 1-hour token that lists exactly those channels. Pages renew it automatically through `GET /api/realtime/token`.
- **Nothing you are typing is overwritten.** Regions wait while you type or while a form has unsaved changes; document sheet rows you are editing (or that are still saving) are updated after you leave them.

### Change types

| `type` | Extra fields | Sent to |
|---|---|---|
| `notification.changed` | none | the recipient |
| `chat.message` | `from`, `to` (user ids) | both people |
| `appointment.changed` | `id`, `unit` | the student and the office |
| `announcement.changed` | `id` | everyone (public) |
| `feedback.changed` | `id`, `unit` | the student and the office |
| `document.changed` | `sheet`, `record` (null for column/sheet changes), `by`, `byId` | the office |

In the browser every message becomes a window event: `realtime:message` and `realtime:<type with dashes>` (e.g. `realtime:chat-message`). Stimulus controllers listen with actions such as `realtime:chat-message@window->chat-badge#refreshNow`.

## For a mobile app

1. Sign in, then call `GET /api/realtime/token`. The answer is `{ hubUrl, token, topics: { exact: [...], urlpattern?: [...] }, expiresAt }`.
2. Open `hubUrl` with one `match=<topic>` query parameter per `exact` topic and one `match_urlpattern=<pattern>` per `urlpattern`, header `Authorization: Bearer <token>`, `Accept: text/event-stream`.
3. Each event's `data` is the JSON payload above. Re-fetch what changed from the API.
4. Reconnect on errors (wait 1 s, doubling up to 30 s) and send `Last-Event-ID` with the last `id` received to catch up. Get a new token a few minutes before `expiresAt`.

Note: the app signs in with a browser session today; a mobile app will need an API sign-in method (for example a personal access token) to call step 1.

## Code map

| Part | File |
|---|---|
| Channel names | `src/Realtime/Topics.php` |
| Who may listen to what, tokens, hub address | `src/Realtime/RealtimeAccess.php` |
| Collecting and sending changes | `src/Realtime/RealtimeEvents.php`, `src/EventListener/RealtimeEntityListener.php`, `src/EventListener/RealtimeFlushListener.php` |
| Token endpoint | `src/Controller/RealtimeController.php` |
| Page connection | `assets/controllers/realtime_controller.js` (one stream per tab, kept across Turbo navigation) |
| Refreshing a page region | `assets/controllers/live-refresh_controller.js` |
| Hub | `docker-compose.yaml` (`mercure` service), `config/packages/mercure.yaml` |

## Troubleshooting

- **Nothing updates live:** `docker compose ps` should show `mercure` running. In the browser console, `window.sasRealtime` should be `{connected: true}`.
- **401 in the browser's network tab for `:3000`:** run `docker compose logs mercure`. "invalid audience" or "issuer" means `MERCURE_AUDIENCE` / `MERCURE_JWT_ISSUER` / `MERCURE_JWT_SECRET` differ between `.env(.local)` and the hub: restart the hub with `docker compose up -d mercure` after changing them.
- **Works on this computer but not on a phone:** use `--allow-all-ip`, open the site by the computer's IP, and allow ports 8000 and 3000 in the firewall.

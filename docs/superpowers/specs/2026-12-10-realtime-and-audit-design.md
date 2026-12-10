# Real-time updates, full audit, docs, and Playwright tests

## Context
The NORSU SAS workspace (Symfony 8.1, Doctrine ORM, Twig + Turbo/Stimulus via AssetMapper) updates only by polling or on user action (e.g. `notification-badge_controller.js` polls every 15 s). The user wants pages to update live, a full reliability/security audit with fixes, Markdown docs in `docs/`, live-browser verification, and Playwright tests. A mobile app is planned later, so the real-time layer must also serve non-browser clients. The app must work on whatever host/IP it's opened from, with no fixed hub address.

User decisions:
- Live areas: **notifications & chat, appointments, document sheets, announcements & feedback**.
- Transport: user asked me to decide, keeping the mobile app in mind → **Mercure** (see Approaches).
- Hosting: no fixed IP; everything derives from the host the site was opened on.
- Constraint (memory): **never install anything without asking.** Approving this plan approves exactly the installs listed under "Installs". Anything else gets asked first.

## Approaches (decided)
- **Mercure (chosen).** Server → client push over HTTP (SSE). Works with the installed `symfony/ux-turbo` (Turbo Streams), supports private per-user topics via JWT, and has clients for Flutter/React Native/native, so a phone app uses the same hub with an `Authorization` header. Writes stay normal HTTP/API calls.
- Real WebSockets (Ratchet/Swoole): two-way, but needs a second long-running PHP process plus hand-written auth/reconnect/routing. More to maintain, no gain for these use cases.
- Smarter polling: no installs, but not live.

## Installs (approved together with this plan)
1. `composer require symfony/mercure-bundle` (Flex recipe sets config + env).
2. Mercure hub binary (official standalone `mercure` release for Windows) in `bin/mercure/`, git-ignored, started by a documented command/script.
3. Playwright: already in `node_modules` (`playwright`, `@playwright/test`?). Verify. If browsers or `@playwright/test` are missing, **ask before installing**.

## Part 1: Audit (first, so later work builds on a sound base)
Review every module in parallel areas (Explore/review subagents, each given the code, not my conclusions):
- Security: access control on every route (`#[IsGranted]`/voters), CSRF on state-changing actions, IDOR on IDs in URLs, file uploads, mass assignment via forms/`MapRequestPayload`, secrets in `.env`/`php.ini`/`config/`, rate limits on login/contact.
- Data integrity / loss: missing transactions, cascade/orphanRemoval risks, deletes without soft-delete where history matters, concurrent edits on document sheets (use `symfony/lock` / optimistic version column), migration drift (`doctrine:schema:validate`).
- Broken functionality / config: `lint:container`, `lint:twig`, `lint:yaml`, `debug:router` dead routes, `composer validate`, `composer audit`, the deleted commands in git status still referenced anywhere.
- Performance: N+1 queries (profiler), missing indexes, heavy dashboard queries; reuse findings in `docs/performance.md`.
Output: a findings list ranked by severity in `docs/audit.md`. I fix confirmed issues one per commit-sized change, each with a test, and report anything needing a product decision instead of guessing.

## Part 2: Real-time with Mercure
**Hub & dynamic host**
- Hub listens on `0.0.0.0:3000` (port configurable via `MERCURE_PORT`). The app publishes to `MERCURE_URL=http://127.0.0.1:3000/.well-known/mercure` (internal).
- Public URL is built per request from the current host: a small Twig function/Stimulus value resolves to `{scheme}://{request host}:{port}/.well-known/mercure`, so any IP or hostname works.
- Subscriber auth: short-lived subscribe JWT per user rendered into the page and passed as the `authorization` query param (no cookies → hub CORS can be `*`; no fixed origin needed). Mobile apps get the same JWT from a `GET /api/realtime/token` endpoint (authenticated) and send it as a header.
- JWT secret in `.env.local` / secrets vault (`MERCURE_JWT_SECRET`), never committed.

**Topics (private unless public by nature)**
| Area | Topic | Published when |
|---|---|---|
| Notifications | `user/{id}/notifications` | notification created/read |
| Chat (marketplace/contact) | `conversation/{id}` + `user/{id}/inbox` | message sent |
| Appointments | `unit/{unitId}/appointments`, `user/{id}/appointments` | booked/moved/cancelled/status change |
| Document sheets | `document/{id}` | row/column added/edited/deleted |
| Announcements | `announcements/campus/{id}`, `announcements/university` (public) | published/edited/removed |
| Feedback | `office/{id}/feedback` | submitted/answered |

**Server side**
- One `RealtimePublisher` service (wraps `HubInterface`, builds topics, renders Turbo Stream templates under `templates/realtime/`).
- Publish from Doctrine `postPersist/postUpdate/postRemove` listeners (`#[AsEntityListener]`), following the existing `src/EventListener/OfficeActivityListener.php` pattern, flushed **after commit** so clients never see rolled-back data. Publishing failures are logged and never break the request.
- Per-user rendering: streams carry IDs and small fragments; anything permission-sensitive is re-fetched by the client from an existing authorized endpoint rather than pushed.

**Client side**
- One `realtime_controller.js` Stimulus controller (EventSource, reconnect with backoff, `Last-Event-ID`) that feeds Turbo Streams; existing controllers (`notification-badge`, `chat-inbox`, `appointment-calendar`, `booking-calendar`, `slot-picker`, `document-sheet`) subscribe and refresh their own targets. Polling in `notification-badge_controller.js` becomes a slow fallback only when the stream is down.
- Document sheets: show "updated by X" and don't overwrite a cell the local user is editing (conflict → reload that row).

## Part 3: Docs (`docs/`, add to existing files)
`docs/README.md` (index), `setup.md` (run app + hub, env vars, any-IP access), `realtime.md` (architecture, topics, JWT, mobile client guide), `architecture.md` (modules, roles; link existing `MODULES_AND_ROLES.md`), `audit.md` (findings + fixes), `testing.md` (PHPUnit + Playwright), update `performance.md`.

## Part 4: Testing & verification
- PHPUnit (`php bin/phpunit`): unit tests for `RealtimePublisher` (topics, payloads, after-commit), functional tests asserting publishes via the bundle's test hub/`MockHub`, token endpoint auth, and a regression test per audit fix.
- Playwright in `tests/e2e/`: two browser contexts (e.g. student + staff) proving live behaviour per area: send chat → appears in the other window; book appointment → staff calendar updates; edit sheet cell → second editor sees it; publish announcement → landing/dashboard updates; notification badge increments. Plus smoke tests of key pages per role.
- Live browser pass: run `symfony serve` + hub, open via LAN IP (not localhost) to prove dynamic host, walk each role's main flows, check console/network for errors and `var/log/dev.log`.
- Before finishing: full PHPUnit suite, Playwright suite, `lint:container`, `lint:twig templates/`, `lint:yaml config/`, `doctrine:schema:validate`, `composer audit`.

## Order of work
1. Audit → `docs/audit.md` → fixes with tests.
2. Mercure install + publisher + token endpoint + `realtime` controller.
3. Wire the areas: notifications/chat → appointments → announcements/feedback → document sheets.
4. Playwright e2e + live browser verification.
5. Docs written alongside each step; final pass.
Save this design as `docs/superpowers/specs/2026-12-10-realtime-and-audit-design.md` before starting.

## Critical files
- New: `src/Service/RealtimePublisher.php`, `src/EventListener/Realtime*Listener.php`, `src/Controller/RealtimeTokenController.php`, `assets/controllers/realtime_controller.js`, `templates/realtime/*.stream.html.twig`, `tests/e2e/*.spec.ts`, `playwright.config.ts`, `docs/*.md`.
- Modified: `assets/controllers/{notification-badge,chat-inbox,appointment-calendar,booking-calendar,slot-picker,document-sheet}_controller.js`, related templates, `config/packages/mercure.yaml` (from recipe), `.env` (defaults only), plus files touched by audit fixes.

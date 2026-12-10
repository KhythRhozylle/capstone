# Real-time Updates, Audit, Docs and E2E Tests — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Audit the workspace, then make notifications, chat, appointments, announcements, feedback and document sheets update live through a Mercure hub reachable on whatever host/IP the site is opened from, documented in `docs/` and proven with PHPUnit, Node and Playwright tests.

**Architecture:** Doctrine listeners record small "something changed" events during a request; after the response they are published once to a Mercure hub on private per-user / per-unit topics. One Stimulus controller per page holds the EventSource and re-dispatches events as DOM events; existing Stimulus controllers react by re-fetching from the authorized endpoints they already use (signal + refetch — no permission-sensitive HTML is pushed). Browsers get a short-lived subscriber JWT rendered into the page; mobile clients get the same from a JSON endpoint.

**Tech Stack:** Symfony 8.1, Doctrine ORM 3, Twig, Turbo 8 + Stimulus (AssetMapper), `symfony/mercure-bundle`, standalone Mercure hub, PHPUnit 13, `node --test` for Stimulus units, `@playwright/test` ^1.65 (already in `package.json`).

**Spec:** `docs/superpowers/specs/2026-12-10-realtime-and-audit-design.md`

## Global Constraints

- Install nothing except `symfony/mercure-bundle` (via `composer require`) and the standalone Mercure hub binary into `bin/mercure/` (git-ignored). Anything else (including `npx playwright install` browsers) → stop and ask the user.
- No fixed host/IP anywhere: the public hub URL is built from the current request's scheme + host + `MERCURE_PORT` (default `3000`).
- Hub internal publish URL: `MERCURE_URL=http://127.0.0.1:3000/.well-known/mercure`.
- JWT secret `MERCURE_JWT_SECRET` lives in `.env.local` / secrets vault; `.env` holds only a placeholder default.
- Subscriber auth: `authorization` query parameter (browsers) or `Authorization: Bearer` header (mobile). Hub CORS origins `*`, no cookies.
- Topics are exactly: `sas/user/{id}`, `sas/unit/{id}`, `sas/announcements` (the last is public, the others private).
- A failure to publish is logged and never changes the HTTP response.
- Follow AGENTS.md: attributes, autowiring, thin controllers, `bin/console`/`php bin/phpunit`, migrations only for schema changes.
- Each task ends with its tests green and one commit (`Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>` trailer).

## Review Focus

1. **Hub down / not started** → pages still work exactly as today; badge polling continues as a slow (60 s) fallback; no console error spam (backoff capped at 30 s). Test in Task 4 + Task 5.
2. **Rolled-back or failed request** (5xx, exception after flush) → nothing is published. Test in Task 3.
3. **User opens the site by LAN IP (e.g. `http://192.168.1.20:8000`)** → hub URL in the page uses `192.168.1.20:3000`, not localhost. Test in Task 2.
4. **A user receives only their own topics** — a student's token must not include `sas/unit/{id}` or other users' topics; staff only their unit; VPSAS/admin all units via template `sas/unit/{id}`. Test in Task 2.
5. **Editing a document cell while a colleague's change arrives** → the cell being edited is not overwritten; the row refreshes after blur. Test in Task 8.

---

### Task 1: Audit sweep → `docs/audit.md` (no product code changes)

**Files:**
- Create: `docs/audit.md`

**Interfaces:** Produces the ranked findings list that the follow-up fix plan is written from.

- [ ] **Step 1: Run the automated checks and record the output**

Run each and paste a one-line result per command into `docs/audit.md` under "Automated checks":
`php bin/console lint:container`, `php bin/console lint:twig templates/`, `php bin/console lint:yaml config/`, `php bin/console doctrine:schema:validate`, `composer validate`, `composer audit`, `php bin/phpunit`, `node --test tests/JavaScript/`.

- [ ] **Step 2: Manual review in four areas (parallel reviewers, each handed the code, not conclusions)**

1. Security: every route in `src/Controller/` has an access rule (`#[IsGranted]`, voter or explicit check); every state-changing route checks CSRF; IDs in URLs are scoped to the current user/unit (IDOR); uploads in `*Storage` services validate type/size/path; `php.ini`, `.env`, `config/` contain no real secrets.
2. Data integrity: cascade/orphanRemoval in `src/Entity/`, multi-step writes without a transaction, concurrent edits in `OfficeDocumentSheets`/`DocumentRecords`, deletes that destroy history, references to the deleted `PreparePublicationAccountsCommand`/`SyncOfficialStaffAccountsCommand`/`OfficialStaffAccounts`.
3. Broken functionality/config: dead routes (`debug:router` vs templates' `path()`), messenger/notifier/mailer config, `config/packages/*` per env.
4. Performance: N+1 in dashboards/lists (`DashboardStats`, `StaffWorkspace`, `ChatInbox`), missing DB indexes on filtered columns; merge with `docs/performance.md`.

- [ ] **Step 3: Write `docs/audit.md`**

Sections: Automated checks · Findings (table: ID `A-01…`, severity Critical/High/Medium/Low, area, file:line, problem, failure scenario, proposed fix) · Needs a product decision · Not issues (checked and fine).

- [ ] **Step 4: Commit, then STOP and show the user the findings**

```bash
git add docs/audit.md && git commit -m "docs: add workspace audit findings"
```
Fixes are planned as a follow-up (`docs/superpowers/plans/2026-12-xx-audit-fixes.md`, one task per finding with a regression test) after the user reviews the list. Continue with Task 2 only once the user says so.

---

### Task 2: Mercure install, hub runner, access service and token endpoint

**Files:**
- Install: `composer require symfony/mercure-bundle` (recipe creates `config/packages/mercure.yaml`, `.env` entries)
- Create: `bin/mercure/` (binary, git-ignored), `config/mercure/Caddyfile`, `bin/mercure.ps1`, `bin/mercure.sh`
- Create: `src/Realtime/Topics.php`, `src/Realtime/RealtimeAccess.php`, `src/Controller/RealtimeController.php`, `src/Twig/RealtimeExtension.php` (if no Twig extension dir exists, create it)
- Modify: `.env` (defaults), `.gitignore`, `config/packages/mercure.yaml`
- Test: `tests/Service/RealtimeAccessTest.php`, `tests/Controller/RealtimeControllerTest.php`

**Interfaces:**
- Produces:
  - `final class Topics { public const ANNOUNCEMENTS = 'sas/announcements'; public static function user(int $id): string; public static function unit(int $id): string; public const ALL_UNITS = 'sas/unit/{id}'; }`
  - `RealtimeAccess::topicsFor(User $user): list<string>` — always `user($id)` + `ANNOUNCEMENTS`; staff with a `staffUnit` + `unit($unitId)`; `ROLE_VPSAS`/`ROLE_ADMIN`/directors → `ALL_UNITS` (directors: units of their directorate if that relation exists, else `ALL_UNITS`).
  - `RealtimeAccess::subscriberToken(User $user): string` — JWT via the bundle's `TokenFactoryInterface`, `mercure.subscribe` = `topicsFor()`, expiry 1 hour.
  - `RealtimeAccess::hubUrl(Request $request): string` — `{scheme}://{host}:{MERCURE_PORT}/.well-known/mercure`, host from `$request->getHost()`.
  - Route `GET /api/realtime/token`, name `realtime_token`, `#[IsGranted('IS_AUTHENTICATED')]`, JSON `{hubUrl, token, topics, expiresAt}`.
  - Twig function `realtime_config()` → `{hubUrl, token|null, topics}` (anonymous: `token: null`, `topics: ['sas/announcements']`).

- [ ] **Step 1: Look up the installed APIs before coding** — Context7 for `symfony/mercure-bundle` (TokenFactoryInterface, HubInterface, test helpers) and Mercure hub config (`cors_origins`, `anonymous`, `authorization` query param). Note anything that contradicts this plan and tell the user before diverging.

- [ ] **Step 2: Install and wire the hub**

`composer require symfony/mercure-bundle`. Download the official Windows Mercure release into `bin/mercure/`; add `/bin/mercure/` to `.gitignore`. `config/mercure/Caddyfile` listens on `:{$MERCURE_PORT}` with `publisher_jwt`/`subscriber_jwt` = `{$MERCURE_JWT_SECRET}`, `cors_origins *`, `anonymous`. `bin/mercure.ps1`/`.sh` load `.env`/`.env.local` and run the hub with that Caddyfile. `.env`: `MERCURE_URL`, `MERCURE_PUBLIC_URL=http://localhost:3000/.well-known/mercure` (placeholder only, not used by pages), `MERCURE_JWT_SECRET=!ChangeThisMercureSecret!`, `MERCURE_PORT=3000`.

- [ ] **Step 3: Write failing tests**

```php
// tests/Service/RealtimeAccessTest.php (KernelTestCase)
public function testStudentGetsOnlyOwnAndPublicTopics(): void  // assertSame(['sas/user/7','sas/announcements'], ...)
public function testUnitStaffGetsTheirUnitTopic(): void        // contains 'sas/unit/3', not ALL_UNITS
public function testVpsasGetsAllUnitsTemplate(): void          // contains 'sas/unit/{id}'
public function testHubUrlUsesTheRequestHost(): void           // Request::create('http://192.168.1.20:8000/') → 'http://192.168.1.20:3000/.well-known/mercure'
public function testTokenCarriesSubscribeClaimAndExpiry(): void // decode payload part; mercure.subscribe == topicsFor(); exp - iat == 3600
// tests/Controller/RealtimeControllerTest.php (WebTestCase)
public function testAnonymousIsRedirectedToLogin(): void
public function testSignedInUserGetsTokenJson(): void          // keys hubUrl, token, topics, expiresAt; hubUrl host == request host
```

- [ ] **Step 4: Run** `php bin/phpunit tests/Service/RealtimeAccessTest.php tests/Controller/RealtimeControllerTest.php` — Expected: FAIL (classes missing).
- [ ] **Step 5: Implement** `Topics`, `RealtimeAccess`, `RealtimeController`, `RealtimeExtension` with the signatures above.
- [ ] **Step 6: Run the same tests + `php bin/console lint:container`** — Expected: PASS, container OK.
- [ ] **Step 7: Commit** `feat: add Mercure hub, realtime access tokens and dynamic hub URL`

---

### Task 3: Server-side event collection and publishing

**Files:**
- Create: `src/Realtime/RealtimeEvents.php`, `src/EventListener/RealtimeEntityListener.php`, `src/EventListener/RealtimeFlushListener.php`
- Create (test helper): `tests/Support/RecordingHub.php` (implements `HubInterface`, keeps `list<Update>`)
- Modify: `config/services.yaml` `when@test` — alias `HubInterface` to `RecordingHub` (only if `#[When('test')]`/attribute aliasing can't do it)
- Test: `tests/Service/RealtimeEventsTest.php`, `tests/Controller/RealtimePublishingTest.php`

**Interfaces:**
- Consumes: `Topics` (Task 2).
- Produces:
  - `RealtimeEvents::record(string $type, list<string> $topics, array $data = []): void` — dedupes identical type+topics+data within a request.
  - `RealtimeEvents::flush(): void` — publishes one `Update` per recorded event: `json_encode(['type'=>$type] + $data)`, `private: true` unless the only topic is `Topics::ANNOUNCEMENTS`; catches hub exceptions and logs (`logger->warning`); then clears.
  - `RealtimeEvents::clear(): void`.
  - Event types and payloads (used by Tasks 5–8):

| Entity (postPersist/Update/Remove) | type | topics | data |
|---|---|---|---|
| `Notification` | `notification.changed` | user(recipient) | — |
| `OfficeMessage` | `chat.message` | user(recipient), user(sender) | `from`, `to` |
| `Appointment` | `appointment.changed` | user(student), unit(unit) | `id`, `unit` |
| `Announcement` | `announcement.changed` | `ANNOUNCEMENTS` | `id` |
| `Feedback` | `feedback.changed` | user(student), unit(unit) | `id`, `unit` |
| `OfficeDocumentRecord` / `OfficeDocumentColumn` / `OfficeDocumentSheet` | `document.changed` | unit(unit) | `sheet`, `record` (or null), `by` (current user's full name or null) |

  - `RealtimeFlushListener`: on `KernelEvents::TERMINATE` → `flush()` if response status < 500 else `clear()`; on `KernelEvents::EXCEPTION` → `clear()`; on `ConsoleEvents::TERMINATE` → `flush()` if exit code 0 else `clear()`. Records are only kept from Doctrine post-events, which fire after a successful flush.

- [ ] **Step 1: Write failing tests**

```php
// RealtimeEventsTest
public function testFlushPublishesOnePrivateUpdatePerEvent(): void   // record('chat.message',['sas/user/1','sas/user/2'],['from'=>2,'to'=>1]) → 1 Update, topics both, private true, data {"type":"chat.message","from":2,"to":1}
public function testDuplicateEventsInOneRequestArePublishedOnce(): void
public function testAnnouncementsArePublic(): void
public function testHubFailureIsLoggedAndSwallowed(): void           // hub throws → no exception, logger warning
// RealtimePublishingTest (WebTestCase + RecordingHub)
public function testSendingAChatMessagePublishesToBothParticipants(): void
public function testMarkingANotificationReadPublishesToItsRecipient(): void
public function testServerErrorPublishesNothing(): void              // force 500 after flush (test-only route or failing listener) → RecordingHub empty
```

- [ ] **Step 2: Run** `php bin/phpunit tests/Service/RealtimeEventsTest.php tests/Controller/RealtimePublishingTest.php` — Expected: FAIL.
- [ ] **Step 3: Implement** `RealtimeEvents`, `RealtimeEntityListener` (`#[AsDoctrineListener]` for postPersist/postUpdate/postRemove; read IDs in postRemove from the entity before they are gone — capture in preRemove if the ID is null by then), `RealtimeFlushListener`, `RecordingHub`.
- [ ] **Step 4: Run the tests above + full `php bin/phpunit`** — Expected: all PASS (existing tests must not need a running hub).
- [ ] **Step 5: Commit** `feat: publish realtime change events after successful requests`

---

### Task 4: Client connection — `realtime` and `live-refresh` controllers

**Files:**
- Create: `assets/controllers/realtime_controller.js`, `assets/controllers/live-refresh_controller.js`
- Modify: the app-shell layouts that wrap signed-in pages (find with `grep -rl "app-shell" templates/layouts`) and `templates/layouts/landing.html.twig` — add the realtime element from `realtime_config()`; add `<meta name="turbo-refresh-method" content="morph">` and `<meta name="turbo-refresh-scroll" content="preserve">` in `templates/base.html.twig`
- Test: `tests/JavaScript/realtime.test.mjs`, `tests/JavaScript/live-refresh.test.mjs` (follow the style of `tests/JavaScript/notification-badge.test.mjs`)

**Interfaces:**
- Consumes: `realtime_config()` (Task 2), event payloads (Task 3).
- Produces:
  - Element: `<div data-controller="realtime" data-realtime-url-value data-realtime-token-value data-realtime-topics-value='[...]' hidden>`.
  - On each message: `window.dispatchEvent(new CustomEvent('realtime:message', {detail}))` and `new CustomEvent('realtime:' + detail.type, {detail})`.
  - Status: `window` event `realtime:status` with `{connected: boolean}`; `window.sasRealtime = {connected: boolean}`.
  - Reconnect: on error close, retry after 1 s, doubling to max 30 s; when the token is within 5 min of expiry, fetch `/api/realtime/token` and reconnect (signed-in only).
  - `live-refresh` controller: `data-live-refresh-types-value='["announcement.changed"]'`; on a matching event calls `Turbo.session.refresh(location.href)` (debounced 500 ms), skipped while an input/textarea/select inside the page has focus or a form is dirty — then retried on `focusout`.

- [ ] **Step 1: Write failing JS tests**

```js
test('opens EventSource with every topic and the authorization query param')
test('re-dispatches messages as realtime:<type> window events')
test('backs off 1s, 2s, 4s … capped at 30s after errors')
test('reports connected/disconnected through realtime:status')
test('live-refresh ignores unrelated types and defers while a field is focused')
```

- [ ] **Step 2: Run** `node --test tests/JavaScript/realtime.test.mjs tests/JavaScript/live-refresh.test.mjs` — Expected: FAIL.
- [ ] **Step 3: Implement both controllers and add the element/meta tags to the layouts.**
- [ ] **Step 4: Run** the JS tests + `php bin/console lint:twig templates/` + `php bin/phpunit tests/Controller/HomeControllerTest.php` — Expected: PASS.
- [ ] **Step 5: Commit** `feat: connect pages to the realtime hub`

---

### Task 5: Notifications and chat go live

**Files:**
- Modify: `assets/controllers/notification-badge_controller.js`, `assets/controllers/chat-badge_controller.js`, `assets/controllers/chat-inbox_controller.js`, notification list templates (`templates/notification*` — add `live-refresh` for `notification.changed`)
- Test: `tests/JavaScript/notification-badge.test.mjs`, `tests/JavaScript/chat-badge.test.mjs`, `tests/JavaScript/chat-inbox.test.mjs`

**Interfaces:** Consumes `realtime:notification.changed`, `realtime:chat.message`, `realtime:status` (Task 4).

- [ ] **Step 1: Add failing tests** — badge refreshes immediately on `realtime:notification.changed` (bypassing the 15 s throttle); interval is 60 s while `sasRealtime.connected` and 15 s otherwise; chat-badge refreshes on `realtime:chat.message`; chat-inbox reloads the conversation list on any `chat.message`, and the open thread when `detail.from` or `detail.to` is the open contact.
- [ ] **Step 2: Run** `node --test tests/JavaScript/` — Expected: new tests FAIL.
- [ ] **Step 3: Implement** using each controller's existing fetch method (`refresh()` / the inbox's current load function); remove listeners in `disconnect()`.
- [ ] **Step 4: Run** `node --test tests/JavaScript/` — Expected: PASS.
- [ ] **Step 5: Commit** `feat: live notifications and chat`

---

### Task 6: Appointments go live

**Files:**
- Modify: `assets/controllers/appointment-calendar_controller.js`, `booking-calendar_controller.js`, `slot-picker_controller.js`, `mini-calendar_controller.js` (if it shows appointments); appointment list templates for staff/portal (`live-refresh` with `appointment.changed`)
- Test: matching `tests/JavaScript/*.test.mjs`; `tests/Controller/RealtimePublishingTest.php` add `testBookingAnAppointmentPublishesToStudentAndUnit`

**Interfaces:** Consumes `realtime:appointment.changed` `{id, unit}`.

- [ ] **Step 1: Failing tests** — calendar/slot picker re-fetch availability when `detail.unit` equals their current unit value (ignore other units); PHP test asserts topics `sas/user/{student}` and `sas/unit/{unit}`.
- [ ] **Step 2: Run** `node --test tests/JavaScript/ && php bin/phpunit tests/Controller/RealtimePublishingTest.php` — Expected: new tests FAIL.
- [ ] **Step 3: Implement** by calling each controller's existing availability fetch.
- [ ] **Step 4: Run** both commands — Expected: PASS.
- [ ] **Step 5: Commit** `feat: live appointment calendars`

---

### Task 7: Announcements and feedback go live

**Files:**
- Modify: announcement lists (landing `templates/home/index.html.twig` announcements section, staff/portal announcement pages), feedback lists (`FeedbackController`, `VpsasFeedbackController` templates) — wrap in `live-refresh` with the matching types
- Test: `tests/Controller/RealtimePublishingTest.php` add `testPublishingAnAnnouncementIsPublic` and `testSubmittingFeedbackPublishesToStudentAndUnit`; `tests/Controller/HomeControllerTest.php` assert the landing page has `data-controller~="live-refresh"` on `#announcements`

**Interfaces:** Consumes `realtime:announcement.changed`, `realtime:feedback.changed`, `live-refresh` (Task 4).

- [ ] **Step 1: Write the failing tests above.**
- [ ] **Step 2: Run** `php bin/phpunit tests/Controller/RealtimePublishingTest.php tests/Controller/HomeControllerTest.php` — Expected: FAIL.
- [ ] **Step 3: Add the `live-refresh` wrappers to the templates.**
- [ ] **Step 4: Run** the same tests + `php bin/console lint:twig templates/` — Expected: PASS.
- [ ] **Step 5: Commit** `feat: live announcements and feedback`

---

### Task 8: Document sheets go live without clobbering edits

**Files:**
- Modify: `assets/controllers/document-sheet_controller.js`, `assets/controllers/document-tabs_controller.js`
- Test: `tests/JavaScript/document-sheet.test.mjs`; `tests/Controller/RealtimePublishingTest.php` add `testEditingARecordPublishesToItsUnitWithSheetAndRecord`

**Interfaces:** Consumes `realtime:document.changed` `{sheet, record, by}`.

- [ ] **Step 1: Failing tests** — event for another sheet is ignored; event with `record` reloads only that row via the controller's existing row fetch; event with `record: null` (column/sheet change) reloads the sheet; if the row contains the focused cell, reload waits until `focusout` and then shows a notice "Updated by {by}"; events caused by the local user's own save (row just saved by this tab within 2 s) are ignored.
- [ ] **Step 2: Run** `node --test tests/JavaScript/document-sheet.test.mjs` — Expected: FAIL.
- [ ] **Step 3: Implement** in `document-sheet_controller.js` reusing its existing row-reload fetch (`fetch(url, … Accept: 'text/html')` path); `document-tabs` reloads tab list on `record: null` for its sheets.
- [ ] **Step 4: Run** `node --test tests/JavaScript/ && php bin/phpunit tests/Controller/RealtimePublishingTest.php` — Expected: PASS.
- [ ] **Step 5: Commit** `feat: live document sheets with edit protection`

---

### Task 9: Playwright end-to-end tests

**Files:**
- Create: `playwright.config.ts`, `tests/e2e/helpers.ts`, `tests/e2e/realtime.spec.ts`, `tests/e2e/smoke.spec.ts`
- Modify: `package.json` scripts (`"test:e2e": "playwright test"`)

**Interfaces:** Consumes everything above. Accounts from `src/DataFixtures/SampleSasAccounts.php` (password `SampleSasAccounts::PASSWORD`) plus a fixture student from `AppFixtures`.

- [ ] **Step 1: Check browsers** — `npx playwright --version` and try launching Chromium; if browsers are missing, STOP and ask the user before `npx playwright install chromium`.
- [ ] **Step 2: Config** — `baseURL` from `E2E_BASE_URL` (default `http://127.0.0.1:8000`); no `webServer` auto-start (app + hub started by `docs/testing.md` steps against a fixtures-loaded dev DB); Chromium only; traces on first retry.
- [ ] **Step 3: Write specs** (two browser contexts each):
  - `notification badge increments live` (staff action notifies student; student badge changes without reload, within 5 s)
  - `chat message appears in the other window`
  - `booked appointment appears on staff calendar`
  - `announcement appears on landing page`
  - `feedback appears on staff feedback list`
  - `document cell edit shows for second editor`
  - `pages still work with the hub stopped` (block `**/.well-known/mercure**` via `page.route` → pages load, no uncaught errors)
  - smoke: each role's dashboard loads with no console errors.
- [ ] **Step 4: Run** `npx playwright test` with app + hub running — Expected: all pass. Fix product bugs found (with a PHPUnit/JS test) rather than loosening specs.
- [ ] **Step 5: Commit** `test: add Playwright end-to-end tests for live updates`

---

### Task 10: Documentation

**Files:**
- Create: `docs/README.md`, `docs/setup.md`, `docs/realtime.md`, `docs/architecture.md`, `docs/testing.md`
- Modify: `docs/performance.md`, `docs/audit.md` (status column for fixes)

- [ ] **Step 1: Write the docs.**
  - `README.md` index linking all docs.
  - `setup.md`: requirements, DB + fixtures, `.env.local` values incl. `MERCURE_JWT_SECRET`, starting the hub (`bin/mercure.ps1`) and app (`symfony serve --no-tls --allow-all-ip`), opening by LAN IP, firewall note for ports 8000/3000.
  - `realtime.md`: diagram (app → hub → browser/mobile), topics table, event payload table (from Task 3), token flow, mobile client guide (`GET /api/realtime/token`, SSE with `Authorization` header, reconnect + refresh), troubleshooting.
  - `architecture.md`: modules, roles, key services; link `MODULES_AND_ROLES.md`.
  - `testing.md`: PHPUnit, `node --test tests/JavaScript/`, Playwright run steps.
- [ ] **Step 2: Verify every command in `setup.md` and `testing.md` by running it from a clean shell.**
- [ ] **Step 3: Commit** `docs: add setup, realtime, architecture and testing guides`

---

### Task 11: Final verification and live browser pass

- [ ] **Step 1: Run everything** — `php bin/phpunit`, `node --test tests/JavaScript/`, `npx playwright test`, `php bin/console lint:container`, `lint:twig templates/`, `lint:yaml config/`, `doctrine:schema:validate`, `composer audit`. Expected: all green; record the results in `docs/testing.md`.
- [ ] **Step 2: Live browser** — start hub + app, open via the machine's LAN IP in two windows (student + staff, then two staff on the same sheet); exercise each live area; check DevTools console/network (EventSource connected, no errors) and `var/log/dev.log`. Stop the hub and confirm pages still work and reconnect when it's back.
- [ ] **Step 3: Report to the user** what passed, any screenshots, and anything left open.

# DANGOP — Modules, Functions and Role-Based Access

This document lists every module in the system, what each one does, and which
roles can use it. It is based on the access rules in the code:
`config/packages/security.yaml`, the `#[IsGranted]` attributes on the
controllers, the voters in `src/Security/`, and the scope services
`src/Service/StaffScope.php`, `StaffWorkspace.php` and `AnnouncementAccess.php`.

---

## 1. Roles

### 1.1 Role list

| Role | Who holds it | How the account is created |
|---|---|---|
| **Guest** | Anyone not signed in | — |
| `ROLE_STUDENT` | Students | Self-registration at `/register` |
| `ROLE_EMPLOYEE` | University employees **outside** SAS | Self-registration at `/register/staff` |
| `ROLE_PUBLICATION` | Student Publication (campus paper) accounts | Administrator assigns the *Student Publication* position |
| `ROLE_STAFF` | SAS Office Staff | Administrator assigns the *Office Staff* position |
| `ROLE_UNIT_HEAD` | Head of one SAS unit (e.g. CARE, ENT, CLINIC) | Administrator assigns the *Unit Head* position |
| `ROLE_GUIDANCE` | Unit Head of a unit that handles CARE (counseling) | Given automatically with *Unit Head* of a CARE unit |
| `ROLE_DIRECTOR` + `ROLE_SDS_DIRECTOR` / `ROLE_SWS_DIRECTOR` / `ROLE_ISPS_DIRECTOR` | Directors of the three SAS directorates | Administrator assigns the *Director* position |
| `ROLE_VPSAS_SECRETARIAT` | VPSAS Secretary | Administrator assigns the *Secretary* position |
| `ROLE_VPSAS` | The shared Office of the Vice President for SAS account (`vpsas@norsu.edu.ph`) | Prepared by `app:prepare-vpsas-office`; not assignable from the admin screen |
| `ROLE_ADMIN` | System administrator | Kept on top of any position; recovery via `app:grant-admin` |

Every signed-in account also has `ROLE_USER`.

**Single-holder positions:** only one active account may be Vice President,
Director (per directorate) or Unit Head (per unit) at a time.

**Account status:** `active`, `inactive`, `suspended`. Inactive and suspended
accounts are refused at sign-in (`AccountStatusChecker`).

### 1.2 Role hierarchy (inheritance)

```
ROLE_EMPLOYEE          → ROLE_STUDENT        (employees use the student portal)
ROLE_STAFF             → ROLE_USER
ROLE_GUIDANCE          → ROLE_STAFF
ROLE_DIRECTOR          → ROLE_STAFF
ROLE_VPSAS_SECRETARIAT → ROLE_STAFF
ROLE_VPSAS             → ROLE_DIRECTOR, ROLE_GUIDANCE, ROLE_VPSAS_SECRETARIAT
```

### 1.3 Data scope for SAS staff

SAS staff all reach the `/staff` workspace, but each one only sees the
records (appointments, document requests, feedback, document sheets) inside
their scope:

| Account | Scope |
|---|---|
| VPSAS, VPSAS Secretariat | **University-wide**: every campus and every unit |
| Director (SDS / SWS / ISPS) | All units of **their directorate** (never the VPSAS office) |
| Unit Head | **Their unit** on **their campus** |
| Office Staff | **Their unit** (if set) on **their campus** |
| Unit Head with no unit assigned | Nothing until a unit is assigned |

### 1.4 Where each role lands after sign-in

| Role | Home page |
|---|---|
| Student Publication | `/staff/announcements` |
| Student, Employee | `/portal` (Student portal) |
| VPSAS | `/vpsas` (VPSAS dashboard) |
| All other SAS staff | `/staff` (Staff dashboard) |

### 1.5 "Workspace owners"

Some staff pages are only for an account that **owns an office workspace**:

- the shared VPSAS account (office: VPSAS),
- a Director (office: the directorate office, e.g. `SDS_OFFICE`),
- a Unit Head (office: their unit).

Plain Office Staff and the Secretariat are *not* workspace owners. Pages
marked "workspace owners" below follow this rule.

---

## 2. Modules and functions

Legend for the "Who" column: **G** = Guest, **S** = Student, **E** = Employee,
**P** = Student Publication, **St** = any SAS staff (`ROLE_STAFF` and above),
**W** = workspace owners (§1.5), **V** = VPSAS, **A** = Admin, **All** = any
signed-in user.

### 2.1 Authentication and Registration
`SecurityController`, `AccountStatusChecker`

| Function | Route | Who |
|---|---|---|
| Sign in (CSRF-protected; 5 failed attempts per email or 25 per IP locks sign-in for 15 minutes) | `/login` | G |
| Sign out | `/logout` | All |
| Register a student account (gets `ROLE_STUDENT`) | `/register` | G |
| Register a non-SAS employee account (gets `ROLE_EMPLOYEE`) | `/register/staff` | G |
| Keep the browser session alive | `POST /session/continue` | All |

### 2.2 Public Website
`HomeController`, `AnnouncementChannelController`, `StudentServiceController`, `VpsasOfficeController`, `ContactController`

| Function | Route | Who |
|---|---|---|
| Landing page: campus slideshow, directorates, announcements, services | `/` | G (signed-in users are redirected, §1.4) |
| Publication channels | `/TN`, `/Hadurawan`, `/NorsuMedia` | G, All |
| Student service directorate pages | `/sds`, `/sws`, `/isps` | G, All |
| Office of the Vice President page | `/office-of-the-vice-president` | G, All |
| Contact form (sends an email to the SAS office) | `/contact` | G, All |

### 2.3 Account Profile
`AccountProfileController`, `AccountPasswordController`

| Function | Route | Who |
|---|---|---|
| View own profile | `/profile` | All |
| Edit own profile | `/profile/edit` | All |
| Profile menu | `/profile/menu` | All |
| Change own password (requires a fresh sign-in, not "remember me") | `/account/password` | All |

### 2.4 Student Portal
`PortalController`

| Function | Route | Who |
|---|---|---|
| Portal dashboard | `/portal` | S, E |
| Read announcements | `/portal/announcements` | S, E |
| List own appointments | `/portal/appointments` | S, E |
| Browse SAS officials/offices that take appointments | `/portal/appointments/officials` | S, E |
| Book an appointment (physical or virtual; needs a campus on the account) | `/portal/appointments/new` | S, E |
| View, edit, reschedule, cancel own appointment | `/portal/appointments/{id}`, `/edit`, `/reschedule`, `/cancel` | S, E (owner only) |
| Download appointment to calendar (.ics) | `/portal/appointments/{id}/calendar.ics` | S, E (owner only) |
| List own document requests | `/portal/documents` | S, E |
| Request a document (Good Moral, Certificate of Enrollment, SAS Certification, Referral letter, SAS Clearance, Other) | `/portal/documents/new` | S, E |
| Track a document request | `/portal/documents/{id}` | S, E (owner only) |

### 2.5 Feedback
`FeedbackController`, `VpsasFeedbackController`

| Function | Route | Who |
|---|---|---|
| List own feedback | `/portal/feedback` | S, E |
| Give general office feedback | `/portal/feedback/new` | S, E |
| Rate a finished appointment or document request | `POST /portal/feedback/{appointment\|document}/{id}` | S, E (owner only) |
| Feedback report with statistics, filter by office and date | `/staff/feedback`, `/vpsas/feedback` | W, limited to the offices in their scope |

### 2.6 Appointments (staff side)
`StaffController`, `AppointmentSlotController`, `CalendarSlotAvailabilityController`, `OfficeHoursController`, `VpsasAvailabilityController`

Appointment statuses: Pending → Approved / Rejected / Rescheduled → Checked in → Completed / No-show / Cancelled.

| Function | Route | Who |
|---|---|---|
| List appointments in scope | `/staff/appointments` | St |
| Appointment calendar | `/staff/appointments/calendar` | St |
| View appointment, add notes | `/staff/appointments/{id}` | St (in scope) |
| Reschedule appointment | `POST /staff/appointments/{id}/reschedule` | St (in scope) |
| Change appointment status | `POST /staff/appointments/{id}/status` | St (in scope) |
| Check slot availability on the calendar | `POST /staff/appointments/calendar/availability` | St |
| Free time slots for booking | `/appointment-slots` | All (staff may pick another campus) |
| Set weekly office hours | `/staff/office-hours` | W for their own office; Office Staff for their unit if it takes appointments; University-wide accounts for all units |
| Delete office hours | `POST /staff/office-hours/{id}/delete` | Same as above |
| Directory of office availability | `/appointments/availability` | All |
| View an office's unavailable dates | `/appointments/vpsas-availability`, `/appointments/availability/{code}` | All (signed in, fresh login) |
| Block dates/times when the office is unavailable (students cannot book overlapping slots) | Same routes, `POST` | W, own office only |
| Remove an unavailable period | `POST .../{id}/delete` | W, own entry only |

### 2.7 Document Requests (staff side)
`StaffController`, `StaffDocumentController`

Request statuses: Submitted, Processing, Referred, In progress, Ready for release, Released, Resolved, Closed, Rejected.

| Function | Route | Who |
|---|---|---|
| Document tracking list | `/staff/document-tracking` | St (in scope) |
| View a request and its tracking history | `/staff/documents/{id}` | St (in scope) |
| Update request status | `POST /staff/documents/{id}/status` | St (in scope) |
| Create a request on behalf of a student | `/staff/documents/new` | St (students and offices in scope only) |
| Edit a request | `/staff/documents/{id}/edit` | St (in scope) |
| Delete a request | `POST /staff/documents/{id}/delete` | St (in scope) |

### 2.8 Office Document Records (spreadsheet-style register)
`StaffController::documents`, `OfficeDocumentRecordController`, `OfficeDocumentSheetController`, `OfficeDocumentSheetVoter`

Each SAS unit keeps its own register of documents in sheets with custom columns.

| Function | Route | Who |
|---|---|---|
| Open the register | `/staff/documents` | St |
| **View** a sheet | — | Own unit; University-wide accounts: all; Directors: units in their directorate; others: own unit |
| **Manage** a sheet (create, rename, recolor, delete sheets) | `/staff/document-records/sheets/...` | Own unit only |
| Add / edit / view / delete / restore records | `/staff/document-records/new`, `/{id}`, `/{id}/edit`, `/{id}/delete`, `/{id}/restore` | Own unit (manage); view per sheet rule |
| Archive of deleted records | `/staff/document-records/archive` | St |
| Add / edit / delete / restore columns | `/staff/document-records/columns/...` | Own unit |
| Add / edit campuses and document statuses (dropdown values) | `/staff/campuses/...`, `/staff/document-statuses/...` | St (own unit's sheet) |
| Print or PDF the whole register or one record | `/staff/document-records/print`, `/pdf`, `/{id}/print`, `/{id}/pdf` | Anyone who can view the sheet |

### 2.9 Announcements
`AnnouncementController`, `AnnouncementVoter`, `AnnouncementAccess`, `AnnouncementPublisher`

Scopes: **University** (everyone), **Campus** (one campus), **Offices** (SAS offices only).

| Function | Route | Who |
|---|---|---|
| Read announcements (office side) | `/staff/announcements` | P, St, Directors, Unit Heads (not students) |
| Announcement archive | `/staff/announcements/archive` | Same as above |
| Publish an announcement | `/staff/announcements/new` | **P**: University and Campus scopes. **Directors**: all scopes. **VPSAS** (while on Dr. Cesar Estrope's profile): all scopes |
| Edit / delete an announcement | `/staff/announcements/{id}/edit`, `/delete` | Only the person who posted it (on the VPSAS account, the same profile) |
| Read announcements (student side) | `/portal/announcements` | S, E |

Publishing notifies the affected users.

### 2.10 Messages (Chat)
`OfficeChatController`, `ChatInbox`, `ChatMessageSender`

| Function | Route | Who |
|---|---|---|
| Inbox, archived view, search | `/messages`, `/messages/search` | All |
| Unread count | `/messages/count` | All |
| Open a conversation and send text, photos or files (can be tied to a marketplace listing) | `/messages/{id}` | All (cannot message yourself) |
| View a photo or file in a conversation | `/messages/photos/{id}`, `/messages/files/{id}` | Only the two people in the conversation |
| Archive / unarchive a conversation | `POST /messages/{id}/archive` | All |

### 2.11 Notifications
`NotificationController`, `AppNotifier`

| Function | Route | Who |
|---|---|---|
| List notifications | `/notifications` (staff), `/portal/notifications` (students) | All |
| Unread count | `/notifications/count` | All |
| Mark one / all as read | `POST /notifications/{id}/read`, `/read-all` (and portal versions) | All |
| Delete one / clear all | `POST /notifications/{id}/delete`, `/clear-all` | All |

### 2.12 Student Marketplace
`MarketplaceController`, `MarketplaceContactController`, `MarketplaceReviewController`, `MarketplaceProductVoter`, `MarketplaceReviewerVoter`

Categories: Electronics, Books, Clothing, Food, Home, Sports, Handmade, Other.

| Function | Route | Who |
|---|---|---|
| Browse approved listings | `/marketplace` | All |
| Post a listing (goes to review first) | `/marketplace/new` | All |
| View a listing | `/marketplace/{id}` | Approved: All. Not yet approved: the seller and the reviewer |
| Edit / delete a listing | `/marketplace/{id}/edit`, `/delete` | Seller only |
| Seller page | `/marketplace/sellers/{id}` | All |
| Contact the seller (opens a chat) | `POST /marketplace/{id}/contact` | All |
| Approval queue | `/staff/marketplace-approvals` | **Reviewer** = Unit Head of the Entrepreneurship unit (`ENT`) |
| Approve / reject a listing | `POST /staff/marketplace-approvals/{id}/approve`, `/reject` | Reviewer, never on their own listing |

### 2.13 Staff Workspace
`StaffController`, `StaffActivityController`, `StaffSpecialistController`

| Function | Route | Who |
|---|---|---|
| Staff dashboard: appointment and document summaries in scope; marketplace queue for the reviewer | `/staff` | St |
| Activity log for the office | `/staff/activity` | W (Unit Heads see their unit's activity) |
| Specialist desk: units in scope and what each handles | `/staff/specialist` | W except Directors |

### 2.14 VPSAS Office
`VpsasController`, `OfficeProfileController`, `OfficeProfileContext`

The VPSAS account is shared by three people. Each picks their **office
profile**: Dr. Cesar P. Estrope (Vice President), Dianne Gutual-Futalan
(Secretary), Mark Raymond P. Baldado (Office Staff). Actions are logged under
the profile in use.

| Function | Route | Who |
|---|---|---|
| VPSAS dashboard with university-wide statistics | `/vpsas` | V |
| Student directory (search all students) | `/vpsas/students` | V |
| Office profile page, upload photo | `/vpsas/profile` | V (shared account only) |
| Edit profile details | `POST /vpsas/profile/details` | V (shared account only) |
| Switch profile | `POST /vpsas/profile/switch` | V (shared account only) |
| Activity by profile | `/vpsas/profile/activity` | V (shared account only) |
| Feedback report (university-wide) | `/vpsas/feedback` | V |

### 2.15 Documentation Guide (help pages)
`DocumentationGuideController`, `DocumentationGuideVoter`

| Function | Route | Who |
|---|---|---|
| Read guides | `/documentation`, `/documentation/{id}` | S, E, St |
| Create / edit / delete guides | `/documentation/new`, `/{id}/edit`, `/{id}/delete` | The VPSAS account (`vpsas@norsu.edu.ph`, used by the VP, Dianne and Mark), the Secretariat account (`secretary@norsu.edu.ph`), and SAS personnel (`ROLE_STAFF`, `ROLE_GUIDANCE`, `ROLE_DIRECTOR`, `ROLE_UNIT_HEAD`) |
| Links in a guide | typed into the guide text | Any `https://…` or `www.…` address becomes a clickable link that opens in a new tab; each guide also has a copy-link button |

### 2.16 Global Search
`SearchController`, `GlobalSearch`

| Function | Route | Who |
|---|---|---|
| Search announcements, appointments, documents, notifications | `/search` | All (fresh login). Staff get staff-side results within scope; students get their own records |

### 2.17 User Management (Administration)
`UserManagementController`, `SasAccounts`, `SasPositions`

| Function | Route | Who |
|---|---|---|
| List and filter accounts, view audit log | `/admin/users` | A |
| Create a SAS account and assign a position (Secretary, Office Staff, Director, Unit Head, Student Publication) | `/admin/users/new` | A |
| View an account and its audit history | `/admin/users/{id}` | A |
| Edit account, change position/unit/campus | `/admin/users/{id}/edit` | A |
| Activate / deactivate / suspend | `POST /admin/users/{id}/status` | A |
| Reset password | `POST /admin/users/{id}/reset-password` | A |
| Delete account | `POST /admin/users/{id}/delete` | A |

### 2.18 Console Commands (server administration)

| Command | Purpose |
|---|---|
| `app:grant-admin` | Recovery: give an existing active SAS account the administrator role |
| `app:prepare-vpsas-office` | Make sure the VPSAS and directorate appointment offices exist, without replacing data |
| `app:cleanup-legacy-accounts` | Remove verified demo students and merge the duplicate VPSAS account, after a private database backup |

### 2.19 Retired pages

Old links under `/portal/services`, `/portal/concerns`, `/portal/care`,
`/staff/services`, `/staff/concerns` and `/care/...` no longer open a page.
They redirect signed-in users to their home page.

---

## 3. Role access summary

✅ = full access · 🔶 = limited (see notes) · — = no access

| Module | Guest | Student | Employee | Publication | Office Staff | Unit Head | Director | Secretariat | VPSAS | Admin¹ |
|---|---|---|---|---|---|---|---|---|---|---|
| Public website, contact | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ |
| Register / sign in | ✅ | — | — | — | — | — | — | — | — | — |
| Own profile, password | — | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ |
| Student portal (book appointments, request documents) | — | ✅ | ✅ | — | — | — | — | — | — | — |
| Give feedback | — | ✅ | ✅ | — | — | — | — | — | — | — |
| Feedback report | — | — | — | — | — | 🔶 unit | 🔶 directorate | — | ✅ | — |
| Staff dashboard | — | — | — | — | 🔶 unit | 🔶 unit | 🔶 directorate | ✅ | ✅ | — |
| Manage appointments | — | — | — | — | 🔶 unit | 🔶 unit | 🔶 directorate | ✅ | ✅ | — |
| Office hours | — | — | — | — | 🔶 unit | 🔶 own unit | 🔶 own office | 🔶 all units | 🔶 own office | — |
| Block unavailable dates | — | view | view | view | view | 🔶 own unit | 🔶 own office | view | 🔶 own office | view |
| Document requests (staff side) | — | — | — | — | 🔶 unit | 🔶 unit | 🔶 directorate | ✅ | ✅ | — |
| Office document register | — | — | — | — | 🔶 unit | 🔶 unit | 🔶 view directorate | 🔶 view all | 🔶 view all, manage VPSAS | — |
| Read announcements | — | ✅ portal | ✅ portal | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | — |
| Publish announcements | — | — | — | 🔶 University, Campus | — | — | ✅ all scopes | — | ✅ all scopes (VP profile) | — |
| Messages, notifications, search | — | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ |
| Marketplace (buy/sell) | — | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ |
| Marketplace approvals | — | — | — | — | — | 🔶 ENT Unit Head only | — | — | — | — |
| Activity log | — | — | — | — | — | 🔶 unit | 🔶 office | — | ✅ | — |
| Specialist desk | — | — | — | — | — | 🔶 unit | — | — | ✅ | — |
| Documentation guide | — | read | read | — | ✅ manage² | ✅ manage² | ✅ manage² | ✅ manage² | ✅ manage² | — |
| VPSAS dashboard, student directory, office profiles | — | — | — | — | — | — | — | — | ✅ | — |
| User management | — | — | — | — | — | — | — | — | — | ✅ |

¹ `ROLE_ADMIN` is added on top of a SAS position, so an administrator also has
everything their position gives. The Admin column shows what the admin role
adds by itself.

² The accounts `secretary@norsu.edu.ph` and `vpsas@norsu.edu.ph`, plus SAS personnel (staff, guidance, unit heads, directors).

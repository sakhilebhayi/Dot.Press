# Enterprise readiness audit: Phase 1 baseline and remediation plan (Dot.Press)

**Brief:** `~/Dot/briefs/ENTERPRISE_READINESS_AUDIT.md` (owner, 2026-11-26).
- Run on Dot.Press on 2026-12-01 (EA-0).
- The structure follows InfoDot R-72 (`InfoDot/docs/programme/R72_ENTERPRISE_AUDIT.md`) and the Dot.Files and Dot.Design EA runs. Every finding below was measured afresh.

**What was audited:** `main` at `b039f60`.
- `gh repo view` confirms `main` is the default branch.
- `b039f60` is also what production runs. Deploy run 46041070976 (2026-11-27) logged `HEAD is now at b039f60` and `== Deployed: b039f60`.
- Live site: `https://pres.infodot.co.za`.
- Deploys are manual only (`deploy.yml`, `workflow_dispatch` with a typed `deploy`), so merging does not deploy.

**Method:**
- Four read-only code audits in parallel:
  - authentication, authorisation, tenant isolation and sharing;
  - uploaded and rendered documents (rich text, embeds, uploads, imports, exports, AI);
  - tests, CI, code quality and performance;
  - email, notifications, cron, operations, data protection, UX and accessibility.
- The tooling:
  - the full PHPUnit suite and the JS suite;
  - the frontend build;
  - PHPStan and Pint;
  - `composer audit` and `npm audit`;
  - the repository's own benchmark (`press:bench`) at 100 and 300 slides;
  - a SQLite runtime check of the pragmas and IMMEDIATE transactions.
- Live checks from an ordinary client, all plain GETs with no sign-in:
  - headers, cookies and status codes;
  - the SSO sign-in path;
  - exposure probes;
  - `/up` and `/up/scheduler`;
  - mail DNS.
- The output of the last production deploy, including its pre-flight warnings.
- Every High finding was re-checked against the code by a second reader, or against the deploy log or a live request.

**What was not done:**
- Nothing in production was changed and no real data was touched.
- No rendered, signed-in browser pass was done in EA-0, so the UX and accessibility scores rest on code reading plus public pages. EA-6 does the rendered sweep.
- The repository is **public**. Exploit detail for the security findings is therefore kept out of it, in the owner's private audit folder (`~/Dot/press-audit-private/`).

## 1. Measured baseline

| Measure | Value | Source |
| --- | --- | --- |
| Size | 293 PHP files in `app/`, 179 routes, 36 tables (28 migrations). Inertia + Vue 3 editor. Largest files: `PptxImporter.php` (1,762 lines), `EditorStage.vue` (1,079) | file counts, `route:list` |
| PHP tests | **1,657 tests: 1,651 pass, 6 skipped, 0 failures**. 111,138 assertions, 244.7 s serial. The 6 skips are Jetstream API-token and registration tests (features switched off) and 2 that need python-pptx or a PDF reader. They run on SQLite, the production engine. `php artisan test` exhausts the default 128 MB memory limit locally; CI is unaffected. paratest is not installed | `vendor/bin/phpunit` |
| JS tests and build | **1,288/1,288 pass** in 8.4 s, but **not run in CI**. `npm run build`: 0 warnings, 12 s. Largest chunks (gzip): Editor 139 KB, tiptap 116 KB, inertia 95 KB, standalone player 96 KB | `npm test`, `npm run build` |
| Static analysis | PHPStan (larastan level 5) runs and analyses the code: **304 errors**, mostly larastan not reading model casts and relations; sampled errors held no runtime bug. CI runs it as **informational only** | `phpstan analyse` |
| Style | `pint --test` **clean** | `pint` |
| Dependencies | `composer audit`, `npm audit --omit=dev` and the full `npm audit` all report **0 vulnerabilities**. Lock files refreshed 2026-11-27. One major version behind: inertia 2→3 (PHP and JS), phpunit 12→13 | audits |
| SQLite runtime | WAL, `busy_timeout=5000`, `synchronous=NORMAL` read back on every connection. **IMMEDIATE transactions proven**: a second writer is refused inside an open transaction. Sessions, cache, rate limiter and queue share the same file | runtime check |
| Benchmark | `press:bench` reproduces every query-count and memory claim in `R40_PERFORMANCE.md` exactly. Timings came out 1.2–2.8× the documented figures on this machine; at 300 slides: snapshot 197 ms, restore 310 ms, 4 writers on one deck 683 ms worst case. A 200-op batch peaks at about 103 MB of 128 MB | `press:bench --sizes=100,300` |
| Live headers | CSP **enforced**, nonce-based, `frame-ancestors 'self'`, `form-action 'self'`, `object-src 'none'`, report URI. HSTS 180 days without `includeSubDomains`. `X-Frame-Options: SAMEORIGIN`, nosniff, Referrer-Policy, Permissions-Policy | `curl -I` |
| Live cookies | `laravel-session`: secure, httponly, `samesite=lax`, 2 hours. XSRF-TOKEN: secure, lax | `curl -I` |
| Live sign-in | `/login` and `/forgot-password` 302 to `/sso/login`. `/register` 302 to `/sso/login?screen=register`. `/sso/login` 302 to InfoDot's authorize URL with state, nonce and PKCE S256 | `curl` |
| Live exposure | `.env`, `.env.bak-secrets`, `.git/config`, `database/database.sqlite` and `storage/logs/laravel.log`: **403**. `artisan`, `vendor/autoload.php` and `composer.json`: 404 (branded, no trace). **`/.well-known/security.txt` 404**. `/api/user` 302 to `/login` | `curl` |
| Production state (deploy log, 2026-11-27) | `APP_ENV=local` and `APP_URL` on `http://` in the host `.env` (the deploy warns). `APP_NAME=Laravel` (live page titles end in "- Laravel"). The scheduler runs in runner mode (`~/.dot-cron.d/press.cron`). Host-only files: `.env.bak-secrets`, `.env.before-dotsso.*`, `.htaccess.guard-disabled`, a quarantined `*.cynet` test file | deploy run 46041070976 |
| Deploy pipeline | The last two deploys (2026-11-27) are **red but shipped**. The code, migrate and smoke steps passed. The final "Probe the application folder from outside" step failed because the host's bot protection gives the runner 200 challenge pages (the smoke check also saw `/login` as 200, where an ordinary client gets 302). From outside, the probed paths are 403/404 (above). **Run 39462672868** ("Deploy to Production", head `06fc8b1`, PR #46) has been **queued since 2026-10-20 17:02 UTC** in concurrency group `press-production-deploy`, with no jobs. It has not blocked the 12 deploys since. **Not cancelled** (owner's word needed) | `gh run list/view` |
| Scheduler and queue | `/up/scheduler`: scheduler heartbeat 54 s, queue heartbeat 94 s, so both are alive | live GET |
| Mail DNS (infodot.co.za) | SPF `~all` (softfail). DMARC `p=none` with no reporting address | `dig` |

## 2. Initial scorecard (brief's weights)

| Area | Weight | Initial | Basis |
| --- | ---: | ---: | --- |
| Security and data protection | 20% | **6.0** | **No Critical. Four High.** The data layer's tenant isolation is strong:<br>• fail-closed deck and team scopes;<br>• one `DeckAccess` authority;<br>• children re-checked against their deck.<br>No ID swap reaches another team's data. Document handling is equally strong: an allow-list sanitiser on every write, escaped rendering, a rebuilt SVG served sandboxed, dompdf locked down, a zip guard, no SSRF.<br>Points lost on:<br>• the unverified email change (S-01);<br>• InfoDot off-boarding not reaching Press on OIDC sign-in (S-02);<br>• editor-level outsiders reaching the team's whole asset library (X-01);<br>• production log lines published in a public repo's Actions logs (O-04);<br>• a privacy policy that promises retention the platform does not perform (D-01);<br>• viewer-level republishing (S-03, X-06). |
| Functional correctness and regression stability | 15% | **7.5** | 1,651 PHP and 1,288 JS tests are green on the production engine. Op batches are idempotent (unique key plus replay). No dead controls were found.<br>Points lost on:<br>• pictures probably missing for outside collaborators (S-04/X-05, suspected);<br>• long exports that can run twice (E-04);<br>• stuck exports that never fail (O-02). |
| UX/UI quality and usability | 15% | **7.0** (partially verified) | Code reading shows a coherent "Spine" design, an editor that works on mobile, and empty, loading and error states.<br>Points lost on:<br>• every tab title ending in "- Laravel" (U-01);<br>• leftover Jetstream auth pages (U-02);<br>• no rendered pass yet. |
| Accessibility | 10% | **7.0** (partially verified) | Unusually good component work: labelled icon buttons, focus-trapped dialogs, a keyboard-operable canvas, reduced motion, landmarks.<br>Points lost on:<br>• the focus ring at about 2.1:1 (A-01);<br>• toasts not announced (A-02);<br>• mouse-only Spine tab order (A-03);<br>• no accessibility check in CI (C-04);<br>• no sweep or screen-reader pass recorded. |
| Email and notification reliability | 10% | **4.5** | Notifications escape user text (`MailText::plain`, tested).<br>But:<br>• delivery is unverified, with the mailer defaulting to `log` and the deploy not warning (E-01);<br>• database notifications are written but never shown (E-02);<br>• there are no preferences (E-03);<br>• mail shares a queue whose `retry_after` is shorter than the export timeout (E-04);<br>• the invitation mail is open to Markdown injection (X-07);<br>• DMARC is `p=none`. |
| Performance and scalability | 10% | **7.0** | SQLite is correctly tuned and proven, query counts are flat in deck size, and the benchmarks reproduce.<br>Points lost on:<br>• snapshots built inside the write lock (P-01);<br>• live-presentation polling writing rate-limiter rows to the shared file (P-02);<br>• no upload quota (X-03);<br>• each public share-asset request decoding the whole deck (X-04). |
| Code quality and architecture | 10% | **7.0** | Pint clean, a clear service layer (`DeckAccess`, `OpApplier`, `DocumentSanitizer`), audits clean.<br>Points lost on:<br>• the operator "approve patch" button running `composer update` on the live host (Q-01);<br>• PHPStan not gating (C-03);<br>• documented timings that no longer reproduce (Q-02);<br>• large files. |
| Infrastructure and operational reliability | 10% | **5.0** | Deploy engineering is strong: typed confirm, CI gate, concurrency group, maintenance mode, `APP_DEBUG` forced off, crontab under flock with read-back, smoke check, outside exposure probe, a rollback copy.<br>Points lost on:<br>• deploy not pinned to the CI-tested SHA (C-01);<br>• no consistent pre-migration backup, with the in-app nightly backup paused (O-01);<br>• a probe and smoke check that cannot tell a challenge page from the app (C-02);<br>• development values in the host `.env` (O-05);<br>• unrotated logs (O-07);<br>• a public log-dump workflow (O-04);<br>• the stuck queued run. |
| **Weighted total** | 100% | **6.4 / 10** | 6.0×0.20 + 7.5×0.15 + 7.0×0.15 + 7.0×0.10 + 4.5×0.10 + 7.0×0.10 + 7.0×0.10 + 5.0×0.10 = 6.375 |

**Gate:** no Critical finding is open, so the score stands. The brief requires every High to be resolved before the target can be claimed.

**Accepted owner decisions** (recorded, not scored as defects):
- **Cron:** essential-only until the ecosystem is built (`config/dot_cron.php`, `DOT_CRON_ESSENTIAL_ONLY=true` by default).
  - `essential => []` is **correct** here. None of the nine scheduled events sends mail or notifications. Mail goes out inside requests or from queued jobs.
  - `queue:work` is its own cron line (`deploy.yml:483`), outside `schedule:run`, so the order never stops it. Live `/up/scheduler` shows the queue alive.
  - The side effect: the nightly in-app backup, `press:exports-prune`, `press:assets-gc`, the change-log prune and the version compression are paused. See O-01, O-02, X-02, D-01 and D-02.
  - The audit recommends that `press:exports-prune` and `press:backup-database` become a recorded exception. That is the owner's call.
- **Backups:** InfoDot's `backups.yml` (mode=run, then mode=verify) is the pre-deploy backup for every EA deploy. The fleet's nightly 02:40 line is reported installed by the Dot.Design run. Whether it covers the `press` key is to be confirmed with `mode=inventory` before the first EA deploy.
- **Branch protection** is the owner's call.

## 3. Findings register

Severity follows the brief. "Owner" marks an item that needs the owner's access, credentials, DNS or a decision. IDs keep the prefix of the stream that found them. Where two streams found the same thing, the duplicate is listed as merged.

### Security, tenant isolation and sharing
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| S-01 | **High** | A signed-in user can change their profile email with no verification and no password: `User` does not implement `MustVerifyEmail`, so the new address is saved with `email_verified_at` kept. Share-by-email, Jetstream invitation acceptance and SSO account linking all trust that address, which allows share and invitation hijack and locks the real owner out of Press on their first InfoDot sign-in. The existing test asserts the change goes through | `app/Models/User.php:5,16`; `UpdateUserProfileInformation.php:30-38`; `Sharing.php:132-133`; `tests/Feature/ProfileInformationTest.php`; private file |
| S-02 | **High** | InfoDot company membership and roles are synced only on the legacy `/auth/ecosystem` path. On the OIDC path (`/sso/login`, which production uses) `PressProvisioner::afterSignIn` does nothing, so removing or downgrading someone in InfoDot never reaches Press: their `team_user` rows and editor rights stay | `app/Sso/PressProvisioner.php:56`; `SyncTeamsFromInfoDot.php`; private file (**Owner**: confirm `DOTSSO_ENABLED=true` on the host) |
| X-01 | **High** | An outside collaborator with an editor share can reference any asset id of the owning team in an op, because the check is "belongs to the deck's team", not "visible to this user". They can then pull the bytes through the offline package, a PDF or PPTX export, a live-session link or the public share link. `OpsIsolationTest.php:92-103` asserts the permissive behaviour | `OpApplier.php:66-71`; `DeckBatch.php:642-659`; `PresentPackage.php:152`; private file |
| S-03 | Medium | Viewer-level access can start a public 12-hour live link, which bypasses the owner's link, password and expiry settings (same root as X-06). "Duplicate" turns a private deck into a team-visible copy, with notes and hidden slides, owned by the duplicator | `PresentSessionController.php`; `DeckController.php` (duplicate); private file |
| S-04 / X-05 | Medium (suspected, functional) | People given a deck by name from outside its team get no pictures in the editor, and `/api/assets/{id}` returns 404 for them: the Asset scope requires team membership, so the shared-deck policy branch is never reached. The fix must follow X-01's | `HasUserScopeThroughOwner.php:30-39`; asset policy |
| S-05 | Low | Share-by-email reveals whether an address has an account, and its name | `Sharing.php:123-153` |
| S-06 | Low | The legacy local-token sign-in accepts any `*`-ability Sanctum token (bench tokens), and those sessions skip back-channel logout | `EcosystemAuthController.php` |
| S-07 | Low | Creating a deck does not apply the team check to the theme's asset id (no leak path today) | `DeckController.php:146-198` |
| S-08 | Low | Another team's project record (name, settings) is visible to anyone given one deck in it | project payload |
| S-09 | Low | Share tokens are stored in plain text. The live-session remote key travels in the URL. Signed picture links stay valid for 12 hours after a live session ends | `Sharing.php:113-116`; `PresentSessionController.php` |
| S-10 | Low | Several authenticated API routes have no rate limit | `routes/api.php` |
| X-06 | Low | Any viewer can publish a private deck through a public live-session link (merged into S-03's fix) | `PresentSessionController.php` |
| X-07 | Low | The Jetstream team-invitation mail interpolates the team name into Markdown unescaped (link injection) | `resources/views/emails/team-invitation.blade.php` |
| X-08 | Low | Images, video and audio placed by URL let the URL's owner log the IP and time of every viewer, including anonymous share visitors | `render/media.js` |
| X-09 | Low | Video, audio and animated-GIF originals keep their metadata (for example GPS) and are served to share guests | `ImageProcessor.php`, `AssetStore.php` |
| X-10 | Low | The PPTX importer stores the deck theme, slide backgrounds, transitions, sections and notes without `DocumentSanitizer`. Every renderer re-validates them, so this is defence in depth | `ImportedDeckBuilder.php` |
| X-11 | Low (suspected) | The XML DOCTYPE guards check raw bytes, so a UTF-16 part or a long leading comment gets past them. External entities stay off, which leaves only internal-entity expansion | `Xml.php:17-33` |
| X-12 | Low | The AI quota is per user and can be exceeded with concurrent requests. AI prompts and responses are logged forever. Dormant while `AI_PROVIDER=mock` | `AppServiceProvider.php:40-45`; `AiUsageLog` |
| O-10 | Low | No `security.txt` (live 404) and no root `SECURITY.md` | live 404 |
| O-08 | Low | The Laravel and PHP versions are exposed in the public landing page's props | landing page props |

### Data protection and privacy
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| O-04 | **High** | `server-logs.yml` prints `tail -120` of the production `laravel.log` into the Actions log of a **public** repository, readable by anyone. One run exists (42405217246, 2026-11-07) | `.github/workflows/server-logs.yml:62`; `gh run list` (**Owner**: delete that run's logs) |
| D-01 | **High** | The published privacy policy promises daily backups, deletion of exports within 24 hours, a 14-day change log, and file deletion when an account is deleted. While the cron order pauses those jobs, none of this is true. Exports hold speaker notes and hidden slides | `resources/markdown/policy.md:21,25,31,73,75`; `routes/console.php:39-50` |
| X-02 / O-02 | Medium | Exported files, orphaned assets and the change log are never pruned in production, and stuck exports never fail: retention and disk growth are unbounded | `config/dot_cron.php:8`; `routes/console.php:42-50` (**Owner**: cron exception decision) |
| D-02 | Medium | Deleting an account or team removes the rows but leaves the uploaded files on disk, because only the paused `press:assets-gc` removes them | `DeleteUser.php`; `PressAssetsGc` |
| D-03 | Low | No self-service data export | — |

### Functional correctness
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| E-04 / P-03 | Medium | The queue's `retry_after` (90 s) is shorter than the export and patch job timeouts (280–300 s), there is no worker overlap lock, and `RunDeckExport` does not skip an export already running. A long export can run twice at once, on the same queue as mail | `config/queue.php:43`; `deploy.yml:483`; `RunDeckExport` |
| (see S-04) | | Outside collaborators' pictures | |

### UX/UI and accessibility
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| U-01 | Medium | Every client-side page title ends in "- Laravel": the title fallback reads `APP_NAME`, which is `Laravel` on the host | `resources/js/app.js:12`; live bundle |
| U-02 | Low | Unused Jetstream auth pages are still reachable in code | `resources/js/Pages/Auth` |
| A-01 | Medium | The amber focus ring measures about 2.1:1 against white, below WCAG 1.4.11's 3:1 | design tokens |
| A-02 | Low | Toasts are probably not announced to screen readers (no live region) | toast component |
| A-03 | Low | Spine section controls are reachable by mouse but awkward by keyboard tab order | Spine components |

### Email and notifications
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| E-01 | **High** | Mail delivery is unverified. The mailer defaults to `log`, the sender to `hello@example.com`, and neither the deploy nor the preflight warns. If the host `.env` has no SMTP settings, SSO claim codes, invitations, reviews and mentions go to `laravel.log`, which O-04 then publishes | `config/mail.php`; `deploy.yml` (**Owner**: approve copying InfoDot's `MAIL_*` as for Dot.Files and Dot.Design, then one test send) |
| E-02 | Medium | Database notifications are written but never shown: no notification centre | `app/Notifications` |
| E-03 | Medium | No notification preferences or opt-out | — |
| E-05 | Low | Some mail is sent synchronously inside requests | `app/Mail` |
| E-06 | Low | Mention mail can be used to flood a colleague (no per-recipient cap) | `Comments.php` |
| E-07 | Low | Email links go through a legacy redirect, and mail branding depends on `APP_NAME` | mail templates |
| E-08 | Medium | DMARC `p=none` with no `rua`; SPF softfail | `dig` (**Owner**: DNS) |

### Performance and scalability
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| P-01 | Medium | The whole-deck snapshot is built while the SQLite write lock is held: 197–317 ms at 300 slides, during which every other write waits, including unrelated users' session writes. This happens at most once per 20 minutes per deck for auto-versions and once per 2 minutes for safety copies. No transaction wraps file I/O, exports, image work or AI calls | `OpApplier.php:74-75,118` |
| P-02 | Medium | Live-presentation followers poll every second, and each poll makes 2–4 rate-limiter write transactions in the shared database file. A 100-person audience is about 200–400 serialized writes a second, never benchmarked beyond 10 clients | `AppServiceProvider.php:58-61` |
| X-03 | Medium | No storage quota per team: one account can upload about 80 GB an hour to the shared host's disk | `AssetStore.php` |
| X-04 | Medium | Every public share-asset request decodes the whole deck, under a 6,000-a-minute throttle: unauthenticated CPU and memory amplification | `SharedDeckController::guestAssetIds` |
| P-04 | Low | A 200-op batch peaks at about 103 MB of the 128 MB limit. About 15 user foreign-key columns are unindexed. The library preview is 13 KB per card | bench, migrations |
| Q-02 | Low | `R40_PERFORMANCE.md` timings do not reproduce (1.2–2.8× here). Budgets should be on query counts and memory, with the machine recorded | bench |

### Code quality
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| Q-01 | **High** | The operator "approve patch" button runs the proposed `composer update --with-dependencies` (300 s) on the live host from a queued job. That bypasses CI, the audit gate, tests and the rollback copy. Because `retry_after` is 90 s and workers start every minute with no overlap lock, a second worker can run the same update while the first is still writing `vendor/`. `npm audit fix` cannot work on a host without Node | `ScanDependencyAdvisories.php:19-27`; `ApplyDependencyPatchJob.php:26-28`; `routes/web.php:120-124` |
| C-03 | Medium | PHPStan (304 errors, mostly missing model type information) never blocks a PR | `ci.yml` |
| Q-03 | Low | Large files (`PptxImporter.php` 1,762 lines, `EditorStage.vue` 1,079). Always-true `class_exists` guards. Duplicated asset-map code. The SQLite backup fallback uses `copy()` | code |

### Operations and CI
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| C-01 / O-03 | **High** | Deploy is not pinned to the commit CI tested. CI and the asset build use the commit at dispatch time, then the host runs `git reset --hard origin/main`. A merge during the run ships untested PHP alongside assets built from the older commit | `deploy.yml:248-273` |
| O-01 | Medium | No consistent backup before migrating. The deploy header says it backs up, but no backup command runs. The rollback copy is a `tar` of the live SQLite file and its WAL, taken before maintenance mode. The in-app nightly backup (`press:backup-database`, which uses SQLite's online backup API correctly) is paused by the cron order. Backups are on the same host, unencrypted. Mitigated by InfoDot's fleet backups (encrypted, off the app folder) | `deploy.yml`; `routes/console.php:39` |
| C-02 | Medium | The outside probe and the smoke check cannot tell a bot-protection challenge from the app. The probe went red on a challenge page (run 46041070976). The smoke check is falsely green under a challenge: a 200 passes and an empty Ziggy URL is accepted | `deploy.yml` probe and smoke steps |
| C-04 | Medium | The JS tests (about 10 s), the 37-file browser e2e suite and any accessibility check are not in CI | `ci.yml` |
| O-05 | Medium | The host `.env` has development values: `APP_ENV=local` (which turns off the host-header defence for mail links, `config/security.php:35`), `APP_URL` on `http://`, `APP_NAME=Laravel` | deploy log; live titles (**Owner**) |
| O-07 | Medium | `LOG_STACK` defaults to `single`, so `laravel.log` grows without rotation | `config/logging.php` (**Owner**: check the host `.env`) |
| O-09 | Low | `scheduler-watchdog.yml` runs every 15 minutes, a steady draw on the shared GitHub API and Actions budget | `.github/workflows/scheduler-watchdog.yml:922` |
| O-06 | Low | Host-only files: stale `.env` backups, and `.htaccess.guard-disabled`, which is expected since the docroot moved to `<app>/public`. Creating the `.docroot-is-public` marker stops a future deploy writing the deny file and 403ing the site. A quarantined `*.cynet` test fixture | deploy log (**Owner**) |
| O-11 | Low | Stuck run 39462672868, queued since 2026-10-20, with no jobs, in the deploy concurrency group. Harmless so far, but noise | `gh run view` (**Owner**: cancel) |
| C-05 | Low | Actions are pinned by tag, not commit SHA. paratest is missing. The test memory limit is not set in `phpunit.xml` | workflows |

## 4. Verified sound (positive evidence)

**Tenant isolation, data layer**
- `DeckAccessScope` (`app/Models/Scopes/DeckAccessScope.php:48-67`) fails closed for every relation, eager load and count:
  - team decks are visible unless private;
  - private decks are visible to their creator only;
  - shares are honoured.
- `ThroughDeckScope` hides slides, comments, reviews, shares and activity along with their deck.
- Asset and Element are team-scoped. Theme, BrandKit and Layout use `HasTeamScope`.
- One authority, `DeckAccess::grantFor/combine` (`DeckAccess.php:70-122`), decides every permission. Its per-request memo is cleared on share writes.
- Every deck route authorises with the right ability.
- Nested resources are re-checked against the deck in the URL:
  - comments (`DeckCommentController.php:87-90`, `Comments.php:30-34,218-231`);
  - reviews;
  - versions (`VersionService::find`);
  - presence (`PresenceController.php:58-64`);
  - ops (`DeckBatch.php:73-83`).
- No ID swap reaches another team's decks, slides, comments, versions, exports, assets, themes, brand kits or layouts.
- No mass assignment: there is no `$request->all()`, deck secrets are `$hidden`, and `is_platform_operator` is not fillable.
- Team deletion cascades through foreign keys. `DeleteUser::handOverProjects` keeps a team's library when a member leaves.

**Sharing**
- Share tokens are 40 characters from a CSPRNG, shape-checked in the route.
- Dead, rotated, expired and archived links all get the same 404.
- Passwords are bcrypt, with per-IP and per-link throttles, and the unlock marker is bound to the token and the password hash.
- Guests never get notes, and hidden slides are blanked before their asset ids are collected.
- Share responses are no-store and noindex.
- Live-session remote keys are compared with `hash_equals`, and a session dies when its creator loses access.

**Documents**
- `DocumentSanitizer` rebuilds every element from an allow-list:
  - colours are hex or tokens only;
  - fonts must match a pattern;
  - links are `https` or `#slide:` only;
  - embeds are YouTube or Vimeo ids;
  - rich text is pruned Tiptap.
- It covers every write path: ops, create, AI output, import elements and layouts.
- The only `v-html` on user content (`TextBox.vue:175`, `ElChart.vue:58`) renders re-escaped output with re-validated links and styles. The chart SVG has a hostile-string test for every chart type.
- There is no user CSS anywhere and no script gadget, so the nonce CSP stands.
- Uploads:
  - the type is sniffed from content, and HTML and PDF are refused;
  - rasters are bounded and re-encoded;
  - SVG is rebuilt from an allow-list and served with `CSP: sandbox` and nosniff;
  - files sit on a private disk under ULID names, behind short-lived signed URLs.
- dompdf: remote fetching and PHP are off, the chroot is narrow, and images go in as data URIs only, so there is no SSRF and no local file read.
- PPTX import: `ZipGuard` caps sizes and ratio and refuses traversal, nothing is extracted to disk, and XML refuses DOCTYPE with `NONET`.
- PPTX export: XML is escaped and workbook cells never hold formulas.
- Exports are re-authorised on download, named with a slug, written as `.part` and then moved, and capped per person.

**Authentication**
- OIDC:
  - authorization code with PKCE S256, a single-use state and a nonce;
  - RS256 only, with iss, aud, azp, exp and iat checked;
  - `email_verified` required;
  - the session regenerated on login and invalidated on logout;
  - back-channel logout replay-protected by `jti`.
- Local auth GETs and POSTs are intercepted.
- The legacy `/auth/ecosystem` path:
  - accepts a POST-only token;
  - checks the Origin exactly;
  - has an open-redirect guard.
- Fortify login is throttled and public registration is off.
- The machine endpoints are sound:
  - Guardian compares its bearer with `hash_equals` and fails closed;
  - dependency-patch approval requires a platform operator and CSRF.
- CORS covers `api/*` only, without credentials.
- No broadcast channels are registered.

**Database and performance**
- SQLite pragmas are applied on every connection, and IMMEDIATE transactions are proven.
- Op batches are idempotent (a unique key plus replay).
- Query counts do not grow with deck size, and the R-40 query and memory budgets reproduce exactly.

**Operations**
- The deploy pipeline:
  - a typed confirm, then a CI gate (tests, Pint, build, Vite manifest, `composer audit` and `npm audit`);
  - a concurrency group and maintenance mode;
  - `APP_DEBUG` forced off;
  - a crontab installed under flock with read-back;
  - a broad smoke check and an outside exposure probe;
  - a rollback copy with an error trap.
- `/up` and `/up/scheduler` report real heartbeats.
- Error pages are branded, with no debug output.
- Accessibility components are well built (labels, focus traps, keyboard canvas, reduced motion), and no dead controls were found.

## 5. Remediation plan

One PR per phase, each merged on green CI with the owner's go-ahead. Deploys:
- one at a time, never overlapping another Dot deploy;
- each preceded by InfoDot `backups.yml` for `press`: mode=run, then mode=verify.

Phases run in the brief's priority order. Every phase adds regression tests for what it fixes, and the next phase starts only after the previous one is merged. Each phase also checks that its own fixes add no new problem: no SQLite write lock held across slow work, no weakened test.

| Phase | Scope | Findings |
| --- | --- | --- |
| **EA-1 Identity, sharing and assets** | Make email read-only while an account is linked to InfoDot, synced from the ID token. Match accounts by email only when they are verified and InfoDot-linked, and normalise case. Run `SyncTeamsFromInfoDot` from `PressProvisioner::afterSignIn`, so OIDC sign-in applies removals and downgrades. A non-member may reference only asset ids the deck already uses; invert `OpsIsolationTest:92-103` and add a test per extraction channel. Then fix outside collaborators' pictures through the deck-scoped path. Live links need `manage` or `present` rights and respect link settings; duplicating a private deck stays private. Escape the team name in the invitation mail. Run the PPTX deck-level fields through the sanitiser, decode before the DOCTYPE check, require explicit abilities for the legacy token sign-in, hash share tokens, add the missing rate limits, and add `security.txt` and `SECURITY.md` | S-01, S-02, X-01, S-04/X-05, S-03, X-06, S-05..S-10, X-07, X-10, X-11, O-10, O-08 |
| **EA-2 Data protection and backups** | Remove the log dump from `server-logs.yml`, or reduce it to redacted error lines (no emails, IPs or tokens), and set a `permissions:` block. A consistent pre-migration backup in `deploy.yml`: `VACUUM INTO` inside maintenance mode plus `PRAGMA integrity_check`, kept outside the docroot. Account and team deletion removes the files directly, not via GC. Strip metadata from video, audio and GIF where feasible, or disclose it. A retention period for AI logs. Bring the privacy policy into line with what the platform does, wording for the owner's approval. With the owner's decision, make `press:exports-prune` and `press:backup-database` essential | O-04, O-01, D-01, D-02, X-02/O-02, X-08, X-09, X-12, D-03 |
| **EA-3 Deploy, CI and operator safety** | Pin the deploy to `github.sha`: reset the host to that exact commit, show it on `/up` and assert it in the smoke check. Teach the probe and smoke check to tell a challenge from the app: read the first bytes for the real file signature, use a random control path, require Inertia page content, and probe from the host over SSH too. Change "approve patch" so it opens a PR or dispatches the pipeline instead of running Composer on the host. Make PHPStan a gate with a baseline and model type docblocks. Add the JS tests, the e2e suite and an axe check to CI. Pin actions by SHA, add paratest and set the memory limit | C-01/O-03, C-02, Q-01, C-03, C-04, C-05, O-09 |
| **EA-4 Communication** | Preflight fails on the `log` mailer or the `example.com` sender in production. With the owner's go-ahead, copy InfoDot's `MAIL_*` to the host through a mail-config workflow, as for Dot.Files and Dot.Design, then one controlled test send. Raise `retry_after` above the longest job timeout, add the worker overlap lock and make exports idempotent. Put mail on its own queue. A notification centre behind the bell with mark-read. Preferences that keep security mail mandatory. A per-recipient cap on mention mail. Direct links in mail, with branding not tied to `APP_NAME` | E-01, E-02, E-03, E-04/P-03, E-05, E-06, E-07 |
| **EA-5 Performance and scale** | Build snapshots before taking the write lock and insert the prepared row inside it, with a concurrency test proving the lock time drops. Move the rate limiter and poll bookkeeping off the shared database file, and benchmark 100 followers. Per-team storage quota. Cache the guest asset set per deck revision. Missing indexes. Re-base `R40_PERFORMANCE.md` on query and memory budgets, with machine details | P-01, P-02, X-03, X-04, P-04, Q-02 |
| **EA-6 UX and accessibility** | Fix the title fallback ("Dot.Press"). A focus ring of at least 3:1. Toasts in a polite live region. Spine keyboard order. Retire the unused Jetstream auth pages. A rendered, signed-in sweep of every page at 1440, 768 and 390 px, light and dark, with axe and a keyboard walk. Design work goes through the installed design skills inside the recorded Dot direction, and ends with the Impeccable check | U-01, U-02, A-01, A-02, A-03 |
| **EA-7 Independent re-score** | Three fresh reviewers who did not do the work, on the merged result. Fix what they find, then write `docs/programme/EA_FINAL_REPORT.md` with the Phase 12 scorecard and the Phase 13 deliverables | all |

## 6. Owner items (not done here)

| Item | Exact action |
| --- | --- |
| Public log run | Delete the logs of `server-logs.yml` run 42405217246 (Actions → run → ⋯ → Delete all logs) before or with EA-2 |
| Stuck deploy run | Decide whether to cancel run 39462672868 (queued since 2026-10-20, no jobs). It is not cancelled |
| Host `.env` | Set `APP_ENV=production`, `APP_URL=https://pres.infodot.co.za` and `APP_NAME="Dot.Press"`. Confirm `DOTSSO_ENABLED=true` and a rotating `LOG_STACK` (`daily`). Remove the stale `.env.bak-secrets` and `.env.before-dotsso.*`. Create `.docroot-is-public` |
| Mail | Approve copying InfoDot's `MAIL_*` into Dot.Press's host `.env` (as for Dot.Files and Dot.Design), then approve one test send |
| DMARC | Move `_dmarc.infodot.co.za` from `p=none` to `p=quarantine` with a `rua` address once mail is confirmed; tighten SPF to `-all` |
| Cron exception | Decide whether `press:exports-prune` and `press:backup-database` run as recorded exceptions to the essential-only order. If not, the privacy policy has to say retention is paused |
| Privacy policy | Approve the updated wording (EA-2 drafts it) |
| Backups | Confirm with InfoDot `backups.yml` mode=inventory that `press` is in the nightly set |
| Branch protection | Your call; not changed |
| Screen reader | A manual VoiceOver or NVDA pass by a person |

# Enterprise readiness audit: final report (Dot.Press)

**Brief:** `~/Dot/briefs/ENTERPRISE_READINESS_AUDIT.md` (owner, 2026-11-26), Phases 12 and 13.

- Baseline: `docs/programme/EA_ENTERPRISE_AUDIT.md`, written 2026-12-01 at `b039f60` (EA-0, #497).
- Owner order, 2026-12-01: "start ea-1 and continue until everything is done".
- The repository is public. Exploit detail and the reviewers' full reports are kept in the owner's private folder, `~/Dot/press-audit-private/`.

## 1. Executive summary

- **Score:** the baseline was **6.4/10**. An independent re-score at main `1c12ada` (after EA-1 to EA-6) gave **7.4/10**, with **no Critical** findings.
  - Three reviewers did it, none of whom had worked on the fixes.
  - Their findings were fixed in EA-8 (#504) and EA-9 (#505), but those two phases have **not** been re-scored, so 7.4 is the figure I can stand behind.
  - The 9.5 target is **not** claimed. Two Highs remain open (section 5), and both need the owner.
- **Highs closed:**
  - All 8 baseline Highs are closed in code.
  - 4 new Highs came out of the re-score: R2-01, R3-01, and R1-01/R1-02 in part.
  - R2-01 and R3-01 are fixed.
  - The remaining 2 (R1-01, R1-02) and the still-unproven mail delivery need the owner.
- **Production:** the release that carries all of this is described in section 8.

## 2. Phases delivered

| Phase | PR | What it closed |
| --- | --- | --- |
| EA-0 Baseline | #497 | 13-phase audit, 6.4/10, 8 High |
| EA-1 Identity, sharing, assets | #498 | S-01 email takeover, S-02 membership webhook, X-01 asset library reach, S-03..S-10, X-07, X-10, X-11, O-08, O-10 |
| EA-2 Data protection, backups | #499 | O-04 public log dump, D-01 policy honesty, O-01 backup before every release, inline retention (no cron change), D-02 file deletion, X-12, D-03 data export |
| EA-3 Deploy, CI, operator safety | #500 | C-01 deploy pinned to the CI-tested commit, Q-01 patch button no longer runs Composer on the host, C-02 challenge-aware site check, PHPStan gate, JS tests in CI, SHA-pinned actions |
| EA-6 UX and accessibility | #501 | U-01 titles, A-01 focus ring at 3:1 or better, A-02 announced toasts, A-03 keyboard sections, axe sweep as a required CI job |
| EA-5 Performance | #502 | P-01 write lock about 100–150 ms → 6–11 ms, P-02 no DB writes per poll, X-03 quota, X-04 cheap share pictures, P-05 indexes |
| EA-4 Communication | #503 | E-01 fleet sender and `press:mail-check`, E-02 notification centre, E-03 preferences, E-04 idempotent exports and worker flock, E-05..E-07 |
| EA-7 Independent re-score | private reports | 7.4/10, findings R1/R2/R3 |
| EA-8 Re-score fixes | #504 | R2-01 site check, R1-03/04/05/12, R2-03..R2-14, R3-06, policy |
| EA-9 Re-score fixes | #505 | R3-01 editor keyboard trap, R3-02 mail escaping, R3-03..R3-12 |

## 3. Final weighted scorecard (Phase 12)

Scores are the independent reviewers' at `1c12ada`.

| Area | Weight | Initial | Re-score | Status after EA-8/EA-9 (not re-scored) |
| --- | ---: | ---: | ---: | --- |
| Security and data protection | 20% | 6.0 | **7.5** | R1-03, R1-04, R1-05 and R1-12 fixed and retested. **R1-01 and R1-02 are blocked by owner actions.** |
| Functional correctness and regression stability | 15% | 7.5 | **8.0** | Fixed and retested. Browser e2e suites still outside CI. |
| UX/UI quality and usability | 15% | 7.0 | **7.5** | R3-04, R3-05, R3-07, R3-08 and R3-09 fixed and retested |
| Accessibility | 10% | 7.0 | **6.5** | Lowered by the R3-01 keyboard trap, which predated the audit. Fixed, with a Tab-walk CI gate. No screen-reader pass yet. |
| Email and notification reliability | 10% | 4.5 | **6.5** | R3-02, R3-06, R3-11 and R3-12 fixed. **Delivery is unproven until the host's MAIL_* settings are set.** |
| Performance and scalability | 10% | 7.0 | **8.0** | R2-05: import and duplicate locks 318/149 ms → 16/9 ms. R2-04 quota per owner. |
| Code quality and architecture | 10% | 7.0 | **7.5** | PHPStan level 5 gate, baseline 132. Large files remain. |
| Infrastructure and operational reliability | 10% | 5.0 | **7.0** | R2-01 and R2-03 fixed. The pipeline runs for real in the release recorded in section 8. |
| **Weighted total** | 100% | **6.4** | **7.4** | |

**Labels used in the scorecard:**
- **Verified and passed:** tests, static analysis, the axe sweep (60 page states, 0 violations), the Tab walk, and the benchmarks.
- **Fixed and retested:** every item listed in section 2.
- **Partially verified:** UX was checked in rendered passes on a local demo seed, not with production content.
- **Blocked by an external dependency:** R1-01, R1-02, E-01 delivery and DMARC.
- **Not tested:** real screen readers, real mail clients, and real touch devices.

## 4. Evidence (measured)

**Tests and static checks**
- **PHP tests:** 1,827 on EA-8 (6 environment skips, 0 failures). CI runs them in parallel.
- **JS tests:** 1,301.
- **Pint:** clean.
- **PHPStan:** level 5, no errors against the baseline.
- **`composer audit` and `npm audit`:** 0.
- **actionlint:** clean.

**Accessibility**
- The axe-core WCAG 2.2 AA sweep covers 60 page states (1440/768/390 px, light and dark, signed out and in), with 0 violations.
- The Tab walk shows 46–47 distinct stops and no stall.
- All of it is a required CI job.

**Write lock, 300-slide bench**

| Operation | Before | After |
| --- | --- | --- |
| First batch with auto version | 108 ms | 8.5 ms |
| Slide remove | 146 ms | 6 ms |
| Import | 318 ms | 16 ms |
| Duplicate | 149 ms | 9 ms |

**Live polling, 100 followers**
- DB writes per poll: 2 → 0.
- Poll p95: 13 → 5 ms.
- Poll max: 126–254 → 23–36 ms.

**Deploy pipeline**
- It deploys exactly the commit CI tested (`github.sha`), only from `main`.
- It takes an integrity-checked online SQLite copy in maintenance mode before any code or schema change.
- The site check fails on a 5xx, on no connection, or on maintenance mode left on. A bot challenge is the only result it treats as inconclusive, and in that case the host checks itself.

## 5. Outstanding risks and owner items

| Item | Severity | Exact action |
| --- | --- | --- |
| R1-01: public Actions log from 2026-11-07 holds production `laravel.log` lines | High | Delete the run: `gh run delete 42405217246 -R sakhilebhayi/Dot.Press` (or Actions → run → ⋯ → Delete). Irreversible; owner's call. |
| R1-02: InfoDot does not send membership changes to Press | High | In InfoDot's host `.env`, add `press` to `ECOSYSTEM_MEMBERSHIP_PLATFORMS` (default is `files,docs`). Then test one real removal. The webhook uses the existing `INFODOT_SERVICE_SECRET`. |
| Mail delivery | High until proven | Copy InfoDot's `MAIL_*` to the Press host `.env` (as for Dot.Files and Dot.Design), set `MAIL_FROM_ADDRESS=no-reply@infodot.co.za` and `MAIL_FROM_NAME="Dot.Press"`, approve one test send. Then make the deploy's `press:mail-check --strict` step fatal. |
| Host `.env` | Medium | `APP_ENV=production`, `APP_URL=https://pres.infodot.co.za`, `APP_NAME="Dot.Press"`, `LOG_STACK=daily`; confirm `DOTSSO_ENABLED=true`; remove `.env.bak-secrets` and `.env.before-dotsso.*`; create `.docroot-is-public`. |
| Press is not in InfoDot's fleet backups | High (ops) | InfoDot `backups.yml` inventory lists press, docs and control as "docroots without a Laravel app": their docroot moved to `<app>/public`, and `tools/backup-host.sh` only finds `artisan` under the docroot. Either add `press /home/<account>/<folder>/press` to `~/.dot-backup/apps.list` on the host, or change the discovery in InfoDot. Until then, Press's only database copies are the ones taken on the host by each release (storage/backups, newest 14, not encrypted, same host). |
| DMARC | Medium | `_dmarc.infodot.co.za`: `p=none` → `p=quarantine` with a `rua` address once mail is confirmed; SPF `~all` → `-all`. |
| Stuck deploy run 39462672868 (queued since 2026-10-20) | Low | Cancel it in Actions if you agree. It has no jobs and blocks nothing. |
| AI provider | Note | The policy describes the Anthropic model as off by default. Before switching it on, confirm that Anthropic's commercial and data-processing terms are accepted (POPIA s72). |
| dot-ui DotBell | Low | Remove `aria-haspopup="menu"` from the bell in the dot-ui source and re-sync. Press works around it on its side. |
| Screen reader | Medium | A manual VoiceOver or NVDA pass by a person. |

## 6. Accepted decisions (recorded, not defects)

- **Cron:** essential-only per the owner's order. Retention runs inline instead: an hourly, lock-guarded housekeeping step after a signed-in response. No cron exception was added.
- **Share tokens:** stored as they are (not hashed), so the sharing panel can show the link again to deck managers.
- **Remote-control key:** stays in the URL.
- **Jetstream auth pages (U-02):** kept as the fallback when central sign-in is off.
- **Browser e2e suites:** not in CI. They need a Linux harness first (zsh, BSD sed, server restarts).

## 7. Maintenance and monitoring

- **Every PR goes through the required gate:**
  - PHP tests;
  - Pint;
  - PHPStan level 5 against the baseline;
  - JS tests;
  - the build;
  - the Vite manifest check;
  - `composer audit` and `npm audit`;
  - the axe sweep with the Tab walk.
- **Deploy is manual** (`deploy.yml`, confirm=deploy):
  - check that no other Dot deploy is running;
  - read the log for the backup line, the migrations and the site-check result.
- **Watch:**
  - `/up/scheduler` (scheduler and queue heartbeats);
  - `server-logs.yml`, which prints a redacted summary only;
  - `press:mail-check --strict`.
- **Dependencies:** the weekly advisory scan proposes updates. Approving one only records the decision; the update ships through a PR.

## 8. Release

- **Deployed 2026-12-01 at 18:51 UTC.** Deploy run 46719041636 was green: the CI gate, the deploy and the site check all passed. Production now runs `e83bafa`, which includes EA-1 to EA-9. Before this it ran `b039f60`, the baseline. No other Dot deploy was running.
- **Database copy before the change:** `storage/backups/press-2026-12-01.sqlite` (627 KB). It was taken with SQLite's online backup API, in maintenance mode, before any code or schema changed. The code rollback copy is `~/dot-press-deploy-20261201T185142Z.tgz`, 14 MB (files only).
  - **InfoDot backups.yml could not be used:** it does not see Press (section 5).
- **Migrations that ran:**
  - `2026_12_01_100000_add_ea5_user_and_quota_indexes` (15 ms)
  - `2026_12_01_110000_add_email_preferences_to_users` (56 ms)
  - `2026_12_01_120000_add_ea8_change_log_prune_index` (1 ms)
- **Cron:** the scheduler and the flock-guarded queue worker were written to the account's cron runner (`~/.dot-cron.d/press.cron`).
- **Site check:** passed from the runner. The app answered the control path with a real 404, which proves it was not a challenge page.
  - `/`, `/up`, assets and the new build all answered 200 with the app's own content.
  - `/login` goes to `/sso/login`.
  - APP_URL matches the site.
  - There is no debug page.
  - The application folder is not readable over HTTP.
- **Production mail is `log`:** `press:mail-check --strict` reported "Mailer: log", and that the sender is not a real one. That was a warning, as designed. This is owner item E-01 in section 5: **nobody receives Dot.Press mail until it is set**.
- **Checked from outside afterwards:**
  - `/up` 200;
  - `/login` 302 to `/sso/login`;
  - `/.well-known/security.txt` 200;
  - no framework or PHP version on the landing page;
  - CSP and HSTS present;
  - `press/.env` and the database 403;
  - the new backup file 404.

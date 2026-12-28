#!/bin/bash
# The remote half of deploy.yml's "Deploy the code" step. The workflow streams this file over ssh (bash -s) from the
# runner's checkout of the exact commit CI tested, so it is pinned like the rest of the release. It lives in a file
# because GitHub refuses to start a workflow whose run block holds expressions and exceeds 21,000 characters.
# Inputs arrive as environment variables on the ssh command line.
set -euo pipefail
cd "$DEPLOY_PATH"
PHP=php
# EA-3 C-01: the commit CI tested and the runner built the frontend from. The host checks out exactly this
# commit, never "whatever origin/main is now" (a merge during the run would ship untested code).
case "$RELEASE_SHA" in
  *[!0-9a-f]*|'') echo "::error::RELEASE_SHA is not a commit id"; exit 1 ;;
esac
[ "${#RELEASE_SHA}" -eq 40 ] || { echo "::error::RELEASE_SHA must be a full 40-character commit id"; exit 1; }
release_ok() {
  git cat-file -e "$RELEASE_SHA^{commit}" 2>/dev/null && git merge-base --is-ancestor "$RELEASE_SHA" origin/main \
    || { echo "::error::Commit $RELEASE_SHA is not on main (fetched origin/main is $(git rev-parse --short origin/main))."; return 1; }
}
DOCROOT="$(dirname "$DEPLOY_PATH")"
APPDIR="$(basename "$DEPLOY_PATH")"
STAMP="$(date -u +%Y%m%dT%H%M%SZ)"

[ -f .env ] || { echo "::error::$DEPLOY_PATH has no .env. This pipeline updates a LIVE install; a first install needs its own bootstrap."; exit 1; }
[ -d public/build.incoming ] || { echo "::error::the staged frontend (public/build.incoming) is missing -- the upload step did not run."; exit 1; }

# ---- rollback copy of the CODE, outside every web root; the newest three are kept
# EA-8 R2-03: two restore points, each for one thing. This tar is for files only. It leaves out:
#   - the live SQLite file and its -wal/-shm: read while the site is still up, they could be torn. The
#     database restore point is the integrity-checked press:backup-database copy taken in maintenance mode
#     (storage/backups/press-*.sqlite, or press-*.sql.gz on MariaDB);
#   - storage/backups: those copies already sit on the host, newest 14 kept;
#   - storage/app (uploads): untracked files that `git reset --hard` never touches.
BACKUP="$HOME/dot-press-$MODE-$STAMP.tgz"
tar czf "$BACKUP" --exclude=./vendor --exclude=./node_modules --exclude=./storage/logs --exclude=./storage/backups \
  --exclude=./storage/app --exclude='./database/*.sqlite*' --exclude=./public/build --exclude=./public/build.incoming .
chmod 600 "$BACKUP"
ls -1t "$HOME"/dot-press-*.tgz | tail -n +4 | xargs -r rm -f
echo "== Code rollback copy: $BACKUP ($(du -h "$BACKUP" | cut -f1))  [files only; restore: tar xzf it over $DEPLOY_PATH]"

# The newest integrity-checked database copy: the database restore point.
db_restore_point() { ls -1t storage/backups/press-*.sqlite storage/backups/press-*.sql.gz 2>/dev/null | head -1 || true; }
restore_points() {
  local DBCOPY
  DBCOPY="$(db_restore_point)"
  echo "Restore points: FILES = $BACKUP (tar xzf it over $DEPLOY_PATH; it holds no database, uploads or backups). DATABASE = ${DBCOPY:-none found in storage/backups} (only if the schema or data must go back: keep the site down, delete database/database.sqlite-wal and -shm, then cp that file over database/database.sqlite)."
}

# A failure leaves the site exactly as it is -- DOWN if maintenance
# mode had started -- and says which, with both ways back.
on_deploy_failure() {
  if [ -f storage/framework/down ]; then
    echo "::error::The deploy failed AFTER maintenance mode started. The site was left DOWN on purpose. Inspect with server-logs.yml and run again, or restore and run: php artisan up. $(restore_points)"
  else
    echo "::error::The deploy failed BEFORE maintenance mode started; the site is still serving the previous release and the database was not changed. $(restore_points)"
  fi
}
trap on_deploy_failure ERR

# Git hooks on the host never run during a release. The Forms host's old
# checkout carried a Git LFS post-checkout hook but no git-lfs, so its
# first adopt died on `git checkout` AFTER maintenance mode started.
export GIT_CONFIG_COUNT=1 GIT_CONFIG_KEY_0=core.hooksPath GIT_CONFIG_VALUE_0=/dev/null

# ---- application-folder guard (tolerant; runs BEFORE maintenance mode)
# 2026-10-20: platforms whose app folder (~/<host>/<key>/, next to the docroot) had no
# .htaccess served their live database, laravel.log, composer files and vendor/autoload.php
# over HTTP. Make sure this folder always carries `Require all denied`: written new when
# missing, appended (original kept as .htaccess.before-guard) when it lacks the directive,
# left alone when it has it. Same behaviour as app-folder-guard.yml in InfoDot. This block
# can never fail the release (set +e inside a subshell, `|| true` outside), so it cannot
# leave the site in maintenance mode. The file is untracked, so neither `git reset --hard`
# nor the takeover touches it. The folder is skipped if it is directly under $HOME (that
# would be the docroot itself, where a deny file would take the site down).
(
  set +e
  GFILE="$DEPLOY_PATH/.htaccess"
  # Once the subdomain's document root is <app>/public (the docroot move, InfoDot docs S-2e) the app
  # folder is not served at all, and a deny file in it would block the whole site: do not write one.
  # The host's own answer decides; a marker file is the fallback if the lookup fails.
  APP_REAL="$(cd "$DEPLOY_PATH" 2>/dev/null && pwd -P)" || APP_REAL=""
  CURRENT_DOCROOT="$(uapi --output=json DomainInfo single_domain_data domain=pres.infodot.co.za 2>/dev/null | sed -n 's/.*"documentroot" *: *"\([^"]*\)".*/\1/p' | head -1)"
  if [ -n "$APP_REAL" ] && { [ "$CURRENT_DOCROOT" = "$APP_REAL/public" ] || [ -f "$DEPLOY_PATH/.docroot-is-public" ]; }; then
    echo "== app-folder guard: skipped (the document root is $APP_REAL/public; the app folder is not served)"
  elif [ ! -f "$DEPLOY_PATH/artisan" ] || [ ! -d "$DEPLOY_PATH/public" ] || [ "$(dirname "$DEPLOY_PATH")" = "$HOME" ]; then
    echo "== app-folder guard: skipped ($DEPLOY_PATH does not look like an app folder below a docroot)"
  elif [ -f "$GFILE" ] && grep -q 'Require all denied' "$GFILE"; then
    echo "== app-folder guard: already present in $APPDIR/.htaccess"
  elif [ -f "$GFILE" ]; then
    if cp "$GFILE" "$GFILE.before-guard" && printf '\n# Dot: the application folder is never served.\nRequire all denied\n' >> "$GFILE"; then
      echo "== app-folder guard: appended to $APPDIR/.htaccess (original kept as .htaccess.before-guard)"
    else
      echo "::warning::app-folder guard: could not append to $APPDIR/.htaccess; deploy continues"
    fi
  else
    if printf '# Dot: the application folder is never served.\nRequire all denied\n' > "$GFILE"; then
      echo "== app-folder guard: written $APPDIR/.htaccess (new file)"
    else
      echo "::warning::app-folder guard: could not write $APPDIR/.htaccess; deploy continues"
    fi
  fi
) || true

# ---- code
if [ ! -d .git ]; then
  if [ "$MODE" != "adopt" ]; then
    echo "::error::$DEPLOY_PATH is not a git checkout yet. Run drift.yml, read it, then run this workflow once with confirm=adopt."; exit 1
  fi
  $PHP artisan down --retry=30 || true
  git init -q
  git remote add origin "$REPO_URL"
  git fetch -q origin main
  release_ok
  git reset -q "$RELEASE_SHA"
  echo "== Tracked files that differ on the host (replaced by main; copies are in the rollback tar):"
  git status --short | grep -v '^??' || echo "   (none)"
  git checkout -q -- .
  git checkout -q -B main "$RELEASE_SHA"
else
  echo "== Current release: $(git rev-parse --short HEAD)"
  if [ "$MODE" = "adopt" ]; then
    # The folder is already a checkout, but of the host's own history
    # (commits that were never pushed). Keep that history on a branch
    # before main replaces the files, so nothing is lost even if the
    # rollback copy is later deleted.
    KEEP="host-before-adopt-$STAMP"
    git branch -f "$KEEP" HEAD
    echo "== Host history kept on local branch $KEEP (also inside the rollback copy)."
    echo "== Remote before: $(git remote get-url origin 2>/dev/null | sed 's#//[^@/]*@#//#' || echo none)"
    if git remote get-url origin >/dev/null 2>&1; then git remote set-url origin "$REPO_URL"; else git remote add origin "$REPO_URL"; fi
    echo "== Tracked files that differ or are deleted on the host (replaced by main; copies are in the rollback tar):"
    git status --short | grep -v '^??' | head -40 || echo "   (none)"
  fi
  git fetch -q origin main
  release_ok
  $PHP artisan down --retry=30 || true
  # ---- database copy before anything changes (EA-2, O-01)
  # The nightly backup is paused under the owner's cron order, so every
  # release takes its own consistent copy while the site is in
  # maintenance mode and before the code, the build or the schema
  # change: SQLite's online backup API, checked with PRAGMA
  # integrity_check, into storage/backups (newest 14 kept). It runs
  # with the release that is still live, so if it fails nothing has
  # changed yet: the site is brought back up and the release stops.
  if [ "$MODE" = "deploy" ]; then
    if ! $PHP artisan press:backup-database --keep=14; then
      $PHP artisan up || true
      echo "::error::The database copy before this release failed, so the release stopped before changing anything. The previous release is back up. Code rollback copy: $BACKUP. Read server-logs.yml, fix the cause and run again."
      exit 1
    fi
  fi
  git reset --hard "$RELEASE_SHA"
  git checkout -q -B main "$RELEASE_SHA"
fi
[ "$(git rev-parse HEAD)" = "$RELEASE_SHA" ] || { echo "::error::The host is at $(git rev-parse HEAD), not the tested commit $RELEASE_SHA"; exit 1; }
echo "== Code: $(git rev-parse --short HEAD)"

# ---- files on the host that main does not have
# Untracked files survive a takeover on purpose (.env, uploads, local
# state), so say what they are instead of only counting them.
UNTRACKED="$(git ls-files --others --exclude-standard | grep -vE '^(storage/|bootstrap/cache/|public/build|database/[^/]*[.]sqlite)' || true)"
if [ -n "$UNTRACKED" ]; then
  echo "== Files on the host that main does not have (kept; first 40):"
  printf '%s\n' "$UNTRACKED" | head -40 | sed 's/^/   /'
fi
# A host-only MIGRATION is the exception: `migrate` would run it next to
# main's own files. On the real Dot.Projects host a leftover
# 2026_06_27_000001_create_projects_table sorts before main's
# create_projects migration, which is not guarded by hasTable, so a
# normal deploy would fail AFTER maintenance mode started (reproduced on a
# fake host). Move such files aside, never delete them; they are also
# in the rollback copy.
ORPHANS="$(git ls-files --others --exclude-standard -- database/migrations || true)"
if [ -n "$ORPHANS" ]; then
  QUARANTINE="$HOME/dot-press-quarantine-$STAMP"
  mkdir -p "$QUARANTINE"
  printf '%s\n' "$ORPHANS" | while IFS= read -r f; do mv "$f" "$QUARANTINE/"; done
  echo "== Moved host-only migration file(s) aside (not in main; they would run beside main's own):"
  printf '%s\n' "$ORPHANS" | sed 's/^/   /'
  echo "   now in $QUARANTINE"
fi

composer install --no-interaction --optimize-autoloader --no-dev

# ---- production invariants
# APP_DEBUG=true makes any error, even a harmless 405, answer every
# visitor with a ~840 KB debug page (ecosystem audit D9). Forced off
# BEFORE the config cache is built so a hand-edited .env cannot put
# it back.
if grep -q '^APP_DEBUG=' .env; then
  sed -i 's/^APP_DEBUG=.*/APP_DEBUG=false/' .env
else
  printf '\nAPP_DEBUG=false\n' >> .env
fi
echo "== APP_DEBUG forced to false: $(grep '^APP_DEBUG=' .env | tail -1)"
# Not changed here (it can alter behaviour), but never silent.
if grep -q '^APP_ENV=local' .env; then echo "::warning::APP_ENV=local in the production .env; set it to production."; fi
if grep -qE '^APP_URL=http://' .env; then echo "::warning::APP_URL is http://, not https://; set it to the https address."; fi
# Settings this host cannot run: SQLite is the database, there is no
# websocket server, Redis or Node, and cron (queue:work, schedule:run)
# is the only worker. Warned about, never changed.
envval() { grep -E "^$1=" .env | tail -1 | cut -d= -f2- | tr -d "\"'" | tr 'A-Z' 'a-z' || true; }
DBC="$(envval DB_CONNECTION)"
case "$DBC" in
  ""|sqlite|mysql|mariadb) ;;
  *) echo "::warning::DB_CONNECTION=$DBC in the production .env; this host runs SQLite and MariaDB.";;
esac
case "$(envval BROADCAST_CONNECTION)" in
  reverb|pusher|ably) echo "::warning::BROADCAST_CONNECTION=$(envval BROADCAST_CONNECTION) in the production .env; the host has no websocket server. Use null.";;
esac
case "$(envval QUEUE_CONNECTION)" in
  sync|redis) echo "::warning::QUEUE_CONNECTION=$(envval QUEUE_CONNECTION) in the production .env; use database (cron runs queue:work; there is no Redis).";;
esac
if [ "$(envval SESSION_DRIVER)" = "redis" ]; then echo "::warning::SESSION_DRIVER=redis in the production .env; there is no Redis. Use database."; fi
if [ "$(envval CACHE_STORE)" = "redis" ]; then echo "::warning::CACHE_STORE=redis in the production .env; there is no Redis. Use database."; fi
# R-40 security pass: the settings docs/programme/R40_SECURITY.md lists for production.
if [ "$(envval SESSION_SECURE_COOKIE)" != "true" ]; then echo "::warning::SESSION_SECURE_COOKIE is not true in the production .env; the session cookie would also travel over plain http. Set it to true."; fi
if [ "$(envval SECURITY_CSP_REPORT_ONLY)" = "true" ]; then echo "::warning::SECURITY_CSP_REPORT_ONLY=true: the Content-Security-Policy is only reporting, not enforcing. Remove it once the page it was set for is fixed."; fi

# ---- frontend: swap the staged build in, keep the docroot copy in step
# public/build is gitignored, so git never refreshes it. The docroot
# may serve its own build/ (a symlink, or on this host sometimes a
# separate copy: Dot.Doc 404'd assets for days that way), and the
# browser reads THAT one while @vite reads this app's manifest.
rm -rf public/build.old
[ -d public/build ] && mv public/build public/build.old
mv public/build.incoming public/build
rm -rf public/build.old
# public/hot is written by `npm run dev` and makes @vite() point every
# page at a dev server (http://[::1]:5173) that no visitor can reach.
# It is gitignored, so git never removes it, and a hand-uploaded tree
# can carry one onto the host. Production never runs a dev server.
if [ -e public/hot ]; then rm -f public/hot; echo "== removed a stray public/hot (the Vite dev-server marker)"; fi
LINK="$DOCROOT/build"
if [ -L "$LINK" ]; then
  echo "== docroot build/ is a symlink; nothing to copy"
elif [ -d "$LINK" ]; then
  rsync -a --delete public/build/ "$LINK/"
  echo "== docroot build/ is a real directory; mirrored from public/build"
else
  ln -s "$APPDIR/public/build" "$LINK"
  echo "== docroot build/ did not exist; linked to $APPDIR/public/build"
fi

# ---- static files that live in public/ but are served from the docroot
# Fonts (slide fonts and interface fonts), logos, icons and the social image are not part of public/build.
# While the docroot is the folder above the app (not <app>/public) Apache serves ITS copies, which git never
# refreshes: a new font or icon would 404 for days. Mirror them. Skipped once the document root is <app>/public.
if [ -n "${APP_REAL:-}" ] && [ "${CURRENT_DOCROOT:-}" != "$APP_REAL/public" ] && [ ! -f "$DEPLOY_PATH/.docroot-is-public" ]; then
  for D in fonts images; do
    if [ -d "public/$D" ] && [ ! -L "$DOCROOT/$D" ]; then mkdir -p "$DOCROOT/$D" && rsync -a public/$D/ "$DOCROOT/$D/" && echo "== docroot $D/ mirrored"; fi
  done
  for F in favicon.ico favicon.svg favicon-16x16.png favicon-32x32.png apple-touch-icon.png robots.txt dot_pres.png og.png site.webmanifest sitemap.xml; do
    if [ -f "public/$F" ] && [ ! -L "$DOCROOT/$F" ]; then cp -f "public/$F" "$DOCROOT/$F"; fi
  done
fi

# ---- database
echo "== Pending migrations:"
$PHP artisan migrate:status --pending 2>&1 | tail -25 || true
if [ "$MIGRATE" = "yes" ]; then
  # A takeover that migrates has not taken the database copy above (that runs in deploy mode, with the
  # release that was live). The code tar holds no database, so take the checked copy now, before the schema
  # changes. A failure here fires the trap with the site still down.
  if [ "$MODE" = "adopt" ]; then
    $PHP artisan press:backup-database --keep=14
  fi
  $PHP artisan migrate --force
else
  echo "== Migrations NOT run (takeover). Read the list above; the next confirm=deploy runs them, or re-run with migrate=migrate."
fi

# Targeted clears, NOT optimize:clear: that also empties the cache
# store, which here is the database. If the host database lacks the
# cache table the deploy would crash with the site in maintenance
# mode (found by running this script against a fake host), and a
# release has no business flushing sessions' companions anyway.
$PHP artisan config:clear
$PHP artisan route:clear
$PHP artisan view:clear
$PHP artisan event:clear
$PHP artisan config:cache
# EA-4 E-01: say plainly when mail cannot reach anyone (log/array mailer, example.com sender). A warning until the
# owner has set the host's MAIL_* settings; then it should become fatal. --strict (EA-8 R2-06): the host .env says
# APP_ENV=local, so the production rules are asked for explicitly instead of read from APP_ENV.
$PHP artisan press:mail-check --strict || echo "::warning::Mail is not deliverable on this host (log/array mailer or an example.com sender). Set MAIL_MAILER=smtp, the MAIL_* settings and MAIL_FROM_ADDRESS=no-reply@infodot.co.za in the host .env."
$PHP artisan route:cache
$PHP artisan view:cache
$PHP artisan event:cache

# ---- public/storage -> ../storage/app/public
# User uploads are served from public/storage. A symlink left over from an earlier location (an absolute path
# that no longer exists) answers 404 for every upload, and it breaks outright once the document root becomes
# <app>/public. This points the link at the relative target `artisan storage:link` creates, repairs a broken or
# misdirected link, and leaves a correct one alone. It NEVER removes a real directory or file called storage
# (that is warned about and left as it is) and can never fail the deploy: the body is a subshell with `set +e`.
ensure_storage_link() (
  set +e
  TARGET="../storage/app/public"
  LINK="public/storage"
  if ! mkdir -p storage/app/public 2>/dev/null; then echo "::warning::storage link: could not create storage/app/public (deploy continues)"; exit 0; fi
  if [ ! -d public ]; then echo "== storage link: skipped (no public/ folder)"; exit 0; fi
  if [ -L "$LINK" ]; then
    CUR="$(readlink "$LINK")"
    if [ -d "$LINK" ] && [ "$(cd -P "$LINK" 2>/dev/null && pwd -P)" = "$(cd -P storage/app/public && pwd -P)" ]; then
      echo "== storage link: ok ($LINK -> $CUR)"
    elif ln -sfn "$TARGET" "$LINK"; then
      echo "== storage link: repaired ($LINK pointed at $CUR, now $TARGET)"
    else
      echo "::warning::storage link: could not repair $LINK (it points at $CUR); uploads may not be served (deploy continues)"
    fi
  elif [ -d "$LINK" ]; then
    echo "::warning::storage link: skipped (real directory) -- $LINK is a real directory, not a symlink; left as it is. Move its files into storage/app/public and remove it by hand to serve uploads from there."
  elif [ -e "$LINK" ]; then
    echo "::warning::storage link: skipped (real file) -- $LINK is a file, not a symlink; left as it is."
  elif ln -s "$TARGET" "$LINK"; then
    echo "== storage link: created ($LINK -> $TARGET)"
  else
    echo "::warning::storage link: could not create $LINK (deploy continues)"
  fi
  exit 0
)
ensure_storage_link || true

$PHP artisan up
trap - ERR
echo "== Deployed: $(git rev-parse --short HEAD). Code rollback copy: $BACKUP. Database copy: $(db_restore_point)"

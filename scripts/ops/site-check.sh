#!/usr/bin/env bash
# Post-release check of the live site (EA-3 C-02). Runs on the GitHub runner first and, when the runner is
# answered by the host's bot protection instead of the app, again on the host itself over SSH.
#
#   site-check.sh SITE_URL APP_KEY_DIR [BUILD_ASSET ...]
#
# Exit codes: 0 healthy, 1 a definite failure, 2 inconclusive (this client is being served challenge pages, so
# nothing it sees proves anything either way).
#
# The rule that makes it trustworthy: a "200" alone proves nothing, because a challenge page is a 200 too.
#   * Before anything else a random path that cannot exist is requested. The app answers it 404. If it answers
#     200, this client is being challenged: report inconclusive.
#   * Pages must carry the app's own content (Inertia's data-page, Laravel's "Application up"), not just a 200.
#   * The application-folder probe turns red only when the response starts with the real file's signature
#     (APP_KEY= in .env, "SQLite format 3" in the database, ...). At most the first 512 bytes are read into a
#     temporary file that is never printed and is deleted at once.
set -uo pipefail

SITE_URL="${1:?site url}"
KEY="${2:?application folder name}"
shift 2
ASSETS=("$@")

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
FAILED=0
UA='Dot.Press-release-check/1.0'

code() { curl -s -A "$UA" --max-time 30 -o "${2:-/dev/null}" -w '%{http_code}' "$1" || true; }

# ---- 1. is this client talking to the app at all?
CONTROL="$SITE_URL/release-check-$(date +%s)-$RANDOM$RANDOM"
CTRL=$(code "$CONTROL" "$WORK/control")
# EA-8 R2-01: only a challenge counts as inconclusive. No answer, a server error or a maintenance page is a broken site,
# and a page that is the app's own (its markup) answering anything but 404 is the app misbehaving: both fail.
case "$CTRL" in
  404) ;;
  000|'') echo "::error::$SITE_URL did not answer at all (no connection or timeout)."; exit 1 ;;
  5*) echo "::error::$CONTROL answered $CTRL: the site is failing or still in maintenance mode."; exit 1 ;;
  *)
    if grep -qE 'data-page="|class="dot-roboto"|Application up' "$WORK/control"; then
      echo "::error::$CONTROL answered $CTRL with the app's own page instead of its 404."; exit 1
    fi
    echo "::warning::$CONTROL answered $CTRL with a page that is not the app's (a bot challenge): this client's checks are inconclusive."
    exit 2 ;;
esac
echo "404 for a path that cannot exist: the app itself is answering"

# ---- 2. pages, with the app's own content
check_page() { # path marker description
  local body="$WORK/page"
  local c
  c=$(code "$SITE_URL$1" "$body")
  if [ "$c" != "200" ]; then echo "::error::$SITE_URL$1 answered ${c:-no response} (expected 200)"; FAILED=1; return; fi
  if ! grep -q -- "$2" "$body"; then echo "::error::$SITE_URL$1 answered 200 without $3: not the app's page"; FAILED=1; return; fi
  if grep -qE ':5173|@vite/client' "$body"; then echo "::error::$SITE_URL$1 references the Vite dev server (a stray public/hot): no usable CSS or JS"; FAILED=1; return; fi
  echo "200 $SITE_URL$1 ($3)"
}
check_page "/" 'data-page="' "the Inertia page"
check_page "/up" 'Application up' "Laravel's health page"
for PAGE in "/dot-ui/css/dot-ui.min.css" "/fonts/fonts.css" "/favicon.ico" "/robots.txt"; do
  C=$(code "$SITE_URL$PAGE")
  if [ "$C" = "200" ]; then echo "200 $SITE_URL$PAGE"; else echo "::error::$SITE_URL$PAGE answered ${C:-no response} (expected 200)"; FAILED=1; fi
done

# /login: central sign-in hands over to this app's /sso/login (accepted only for that exact redirect, and the
# target must answer), otherwise the page itself must be the app's.
LOGIN_CODE=$(code "$SITE_URL/login")
if [ "$LOGIN_CODE" = "302" ]; then
  TARGET=$(curl -s -A "$UA" --max-time 30 -o /dev/null -w '%{redirect_url}' "$SITE_URL/login" || true)
  if [ "$TARGET" = "$SITE_URL/sso/login" ]; then
    HOP=$(code "$TARGET")
    case "$HOP" in
      200|302) echo "302 $SITE_URL/login -> $TARGET ($HOP): central sign-in is on" ;;
      *) echo "::error::$SITE_URL/login redirects to central sign-in, but $TARGET answered ${HOP:-no response}"; FAILED=1 ;;
    esac
  else
    echo "::error::$SITE_URL/login redirects to ${TARGET:-nowhere}, not to $SITE_URL/sso/login"; FAILED=1
  fi
else
  check_page "/login" 'data-page="' "the Inertia sign-in page"
fi

# ---- 3. the new build is what the docroot serves
for ASSET in ${ASSETS[@]+"${ASSETS[@]}"}; do
  C=$(code "$SITE_URL/build/$ASSET")
  if [ "$C" = "200" ]; then echo "200 $SITE_URL/build/$ASSET"; else echo "::error::$SITE_URL/build/$ASSET answered ${C:-no response}: the docroot is not serving the new build"; FAILED=1; fi
done

# ---- 4. APP_URL: every URL the app writes comes from it (host-header defence). Required, not optional.
curl -s -A "$UA" --max-time 30 -o "$WORK/home" "$SITE_URL/" || true
ZIGGY_URL="$(grep -oE '"url":"https?:[^"]+' "$WORK/home" | head -1 | sed -e 's/^"url":"//' -e 's#\\/#/#g')"
if [ -z "$ZIGGY_URL" ]; then
  echo "::error::No route base URL found in $SITE_URL/ (Ziggy): cannot confirm APP_URL"; FAILED=1
elif [ "${ZIGGY_URL%/}" != "${SITE_URL%/}" ]; then
  echo "::error::The app builds its URLs from $ZIGGY_URL but the site answers at $SITE_URL: fix APP_URL in the production .env."; FAILED=1
else
  echo "APP_URL matches the site ($SITE_URL)"
fi

# ---- 5. no debug pages: a GET-only route answering POST is a ~1 KB 405 in production
curl -s -A "$UA" --max-time 30 -o "$WORK/post" -X POST "$SITE_URL/up" || true
if grep -qiE 'vendor/laravel|stack trace' "$WORK/post"; then
  echo "::error::POST $SITE_URL/up answered with a debug error page: APP_DEBUG is still on."; FAILED=1
else
  echo "No debug page on POST $SITE_URL/up ($(wc -c < "$WORK/post" | tr -d ' ') bytes)"
fi

# ---- 6. the application folder must not be readable over HTTP; red only on the real file's signature
signature() { # path -> extended regex the real file starts with
  case "$1" in
    .env|.env.*) echo '^(APP_|DB_|MAIL_|[A-Z][A-Z0-9_]*=)' ;;
    artisan) echo '^#!/usr/bin/env php' ;;
    composer.json) echo '"(require|name|autoload)"' ;;
    composer.lock) echo '"(_readme|content-hash|packages)"' ;;
    *.sqlite) echo '^SQLite format 3' ;;
    *.log) echo '^\[[0-9]{4}-[0-9]{2}-[0-9]{2}' ;;
    *.php) echo '^<\?php' ;;
    *.xml) echo '<(\?xml|phpunit)' ;;
    *) echo '.' ;;
  esac
}
EXPOSED=0
for P in .env .env.bak-secrets artisan composer.json composer.lock database/database.sqlite storage/logs/laravel.log vendor/autoload.php phpunit.xml; do
  C=$(curl -s -A "$UA" -m 15 -r 0-511 -o "$WORK/probe" -w '%{http_code}' "$SITE_URL/$KEY/$P" || true)
  if [ "$C" = "200" ] || [ "$C" = "206" ]; then
    if LC_ALL=C grep -aqE "$(signature "$P")" "$WORK/probe"; then
      echo "::error::$KEY/$P answered $C with the file's own content: the application folder is readable over HTTP"; EXPOSED=1
    else
      echo "::warning::$KEY/$P answered $C but not with the file's content (a challenge or error page)"
    fi
  else
    echo "$KEY/$P $C"
  fi
  rm -f "$WORK/probe"
done
if [ "$EXPOSED" = 1 ]; then
  echo "::error::An application-folder path is served over HTTP. Put 'Require all denied' in the app folder's .htaccess (app-folder-guard.yml in InfoDot) and re-run."
  FAILED=1
else
  echo "== Application folder not readable over HTTP."
fi

[ "$FAILED" -eq 0 ] || { echo "::error::Site check failed: the release is NOT healthy."; exit 1; }
echo "== Site check passed."
exit 0

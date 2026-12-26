#!/usr/bin/env bash
#
# Proves the wiring no unit test can see, against the throwaway instance
# (compose.dev.yaml — `make instance-up` first; epi's smoke doctrine, restated:
# these assertions need a provisioned Nextcloud, an admin user and an app
# password, which is a fixture an order of magnitude heavier than phpunit,
# for checks whose value is precisely that they run against a REAL instance):
#
#   - the OCS route answers 412 without the OCS-APIRequest header and 200
#     with it — the header IS the CSRF protection, the in-container verdict
#     the design recorded, asserted here because only a real request carries
#     it
#   - the write path works over OCS with no CSRF token — POST creates
#     through the same door the sidebar uses, the exact promise the verified
#     verdict made for farmacia's first OCS writes
#   - the contract refuses what it cannot understand (400 gestación, 404
#     categoría) rather than answering 200-empty
#   - the icon serves, the .htaccess holes stay shut, the bundle builds, and
#     openapi.json regenerates without drift, from a composer.phar that must be
#     the pinned build
#
# Output of every command is captured before it is matched, never piped into
# `grep -q` (epi's SIGPIPE lesson), and every curl carries --max-time — nothing
# behind these URLs can take minutes (all reads are local, no foreign feed
# walks like the 363 s one epi's --max-time 600 exists for), so 30 s is
# already generous.
#
# Usage: scripts/smoke.sh     (override with FARMACIA_CONTAINER=… FARMACIA_DB=… FARMACIA_USER=…)
set -uo pipefail

CONTAINER="${FARMACIA_CONTAINER:-farmacia-dev-nextcloud-1}"
DB_CONTAINER="${FARMACIA_DB:-farmacia-dev-db-1}"
USER_ID="${FARMACIA_USER:-admin}"
APP=farmacia
OCS="http://localhost/ocs/v2.php/apps/$APP/api/v1/medicamentos"
OCSH="OCS-APIRequest: true"
TOKEN_NAME=farmacia-smoke

# stderr is KEPT, not discarded (epi's B-003 lesson: a container that is down
# or an occ that errored must not read as "the app does not show as enabled").
occ() { docker exec -u www-data "$CONTAINER" php occ "$@"; }

# The credential arrives on STDIN, as a curl config file, so it is never a
# command-line argument or the environment — both are readable from /proc
# for the length of the run (epi's lesson, kept word for word).
# $1 account, $2 its secret (shell function parameters), then curl's arguments.
curl_as() {
	local account="$1" secret="$2"
	shift 2
	printf 'user = "%s:%s"\n' "$account" "$secret" \
		| docker exec -i -u www-data "$CONTAINER" curl -sS --max-time 30 -K - "$@" 2>/dev/null
}
web() { curl_as "$USER_ID" "$TOKEN" "$@"; }

failures=0
pass() { printf '  ok    %s\n' "$1"; }
fail() { printf '  FAIL  %s\n' "$1"; failures=$((failures + 1)); }
# $1 haystack, $2 needle, $3 message on success, $4 message on failure
# A failing check names what it actually got: CI's throwaway instance cannot be
# poked afterwards, and four FAILs that only restate the expectation cost a
# whole diagnosis round (2026-09-27). 200 bytes, one line — enough to see a
# status code or the head of a body, never the whole envelope.
expect() {
	case "$1" in
		*"$2"*) pass "$3" ;;
		*) fail "$4 — got: $(printf '%s' "$1" | head -c 200 | tr '\n' ' ')" ;;
	esac
}

# Revoke the throwaway credential and remove the medication this run created,
# however we leave (the trap fires on a failed run too): what reads the
# instance next — RoundTripTest's empty-arsenal canary — expects the arsenal
# as `make instance-up` left it. Deleted, not retired: a retired row would
# stay in the instance — the retired list — not as `make instance-up` left
# it (#85). The child rows are keyed by medication_id with no foreign keys,
# so they go before the parent.
cleanup() {
	if [ -n "${CODIGO:-}" ]; then
		docker exec "$DB_CONTAINER" psql -U nextcloud -d nextcloud -c \
			"delete from oc_farmacia_medication_ges where medication_id in (select id from oc_farmacia_medication where codigo = '$CODIGO');
			delete from oc_farmacia_medication_restriction where medication_id in (select id from oc_farmacia_medication where codigo = '$CODIGO');
			delete from oc_farmacia_medication_abastece where medication_id in (select id from oc_farmacia_medication where codigo = '$CODIGO');
			delete from oc_farmacia_medication where codigo = '$CODIGO'" \
			>/dev/null 2>&1
	fi
	[ -n "${READER:-}" ] && occ user:delete "$READER" >/dev/null 2>&1
	[ -n "${TOKEN_ID:-}" ] && occ user:auth-tokens:delete "$USER_ID" "$TOKEN_ID" >/dev/null 2>&1
	return 0
}
trap cleanup EXIT

printf '\nFarmacia — checking %s\n\n' "$CONTAINER"

occ app:enable "$APP" >/dev/null 2>&1
expect "$(occ app:list --enabled)" " $APP:" \
	"the app is installed and enabled" \
	"the app does not show as enabled"

# A throwaway app password, minted and revoked here, so running this needs
# no credentials from whoever runs it. tail, not head — epi's lesson: earlier
# runs may have left rows of the same name, and deleting the oldest of those
# would leak a credential on every run.
TOKEN="$(occ user:add-app-password "$USER_ID" --name="$TOKEN_NAME" -n | tail -1 | tr -d '\r')"
TOKEN_ID="$(occ user:auth-tokens:list "$USER_ID" | grep -F "| $TOKEN_NAME " | tail -1 \
	| awk -F'|' '{gsub(/[^0-9]/, "", $2); print $2}')"
if [ -z "$TOKEN" ]; then
	fail "could not create an app password for $USER_ID"
	printf '\n%d check(s) failed\n\n' "$failures"
	exit 1
fi

# --- the header is the protection ------------------------------------------
# 412 is Nextcloud refusing before the controller runs; a 200 here means the
# OCS protection is not in effect at all.
expect "$(web -o /dev/null -w '%{http_code}' "$OCS?format=json")" '412' \
	"without the OCS-APIRequest header the API answers 412" \
	"without the OCS-APIRequest header the API does NOT answer 412"

list="$(web -H "$OCSH" "$OCS?format=json")"
# `"status":"ok"`, not `"ocs"`: an OCS FAILURE envelope (998 route-not-found)
# also says "ocs" and carries "data":[] — this check and the next passed on
# exactly the 404 they exist to catch (2026-09-27).
expect "$list" '"status":"ok"' \
	"the response comes wrapped in the OCS envelope" \
	"the response does NOT carry the OCS envelope"
# The shape, not the count: a fresh seed carries zero medications, and a
# smoke that demanded rows would fail on the very instance it is meant to
# prove. An object here (not an array) is the list route drifting into a
# keyed shape — the failure the epi route's own history records once.
expect "$list" '"data":[' \
	"the arsenal answers as an array (empty on a fresh seed — the shape is the contract)" \
	"the list did not answer as an array"

# --- the narrowing refuses what it cannot understand -----------------------
# Asserted on the STATUS, not the body (epi's lesson: a body check on "does
# not contain" passes against a 500 page, an empty answer and a hang alike).
expect "$(web -H "$OCSH" -o /dev/null -w '%{http_code}' "$OCS?format=json&gestacion=Q")" '400' \
	"a gestación outside A–X answers 400" \
	"a gestación outside A–X does NOT answer 400 — a silent 200-empty is the failure this exists to catch"

expect "$(web -H "$OCSH" -o /dev/null -w '%{http_code}' "$OCS?format=json&categoria=no-existe")" '404' \
	"an unknown categoría slug answers 404" \
	"an unknown categoría slug does NOT answer 404"

# --- the write path: no CSRF token, only the header -------------------------
# One real category id, read from the seed the only honest way — the API does
# not serve the vocabulary, so the smoke reads what it needs from the
# throwaway's own database.
CATEGORY_ID="$(docker exec "$DB_CONTAINER" psql -U nextcloud -d nextcloud -tAc \
	'select id from oc_farmacia_category order by id limit 1' | tr -d '[:space:]')"
if [ -z "$CATEGORY_ID" ]; then
	fail "no category in farmacia_category — the seed did not run"
else
	pass "the seed serves category id $CATEGORY_ID"
fi

# The código is unique per run: the unique index is the one refusal a re-run
# would otherwise hit, and it is the row's handle — cleanup() removes it on
# EXIT, after the checks that read it, so the write is still proven end to
# end and the arsenal is left as `make instance-up` left it (#85).
CODIGO="farmacia-smoke-$(date +%s)"
# The flags go form-encoded as the string 'false' (#29): a bare cast stores them as true.
created="$(web -H "$OCSH" -w ' HTTP %{http_code}' \
	-d "codigo=$CODIGO" -d 'producto=Prueba de humo' -d "categoryId=$CATEGORY_ID" \
	-d 'ges=' -d 'restricciones=' -d 'abastece=' \
	-d trazador=false -d riesgoColinergicoAm=false \
	"$OCS?format=json")"
expect "$created" ' HTTP 201' \
	"POST creates over OCS with no CSRF token — only the header — with blank lists (payload.js's draft shape)" \
	"POST did not answer 201 — the header-as-CSRF verdict or the write path broke"
expect "$created" '"trazador":false' \
	"a form-encoded trazador=false is stored as false" \
	"a form-encoded trazador=false was NOT stored as false"
expect "$created" '"riesgoColinergicoAm":false' \
	"a form-encoded riesgoColinergicoAm=false is stored as false" \
	"a form-encoded riesgoColinergicoAm=false was NOT stored as false"
expect "$created" "\"updatedBy\":\"$USER_ID\"" \
	"the write records the account that made it" \
	"the write did NOT record the account that made it"

refused="$(web -H "$OCSH" -w ' HTTP %{http_code}' \
	-d "codigo=$CODIGO-flag" -d 'producto=Prueba de humo' -d "categoryId=$CATEGORY_ID" -d trazador=quizas \
	"$OCS?format=json")"
expect "$refused" ' HTTP 422' \
	"a flag outside sí/no answers 422" \
	"a flag outside sí/no does NOT answer 422"
expect "$refused" 'El trazador debe ser' \
	"the 422 names the field" \
	"the 422 does not name the field"

# The create's audit line, read back from the log file the instance writes (ADR-0005).
LOGFILE="$(occ log:file | sed -n 's/^Log file: //p')"
expect "$(docker exec "$CONTAINER" grep -F "codigo=$CODIGO " "$LOGFILE")" \
	"FARMACIA_AUDIT: API_CREATE_MEDICATION by actor=$USER_ID on medication_id=" \
	"the OCS create left its FARMACIA_AUDIT line in nextcloud.log" \
	"the OCS create left no FARMACIA_AUDIT line in nextcloud.log"

expect "$(web -H "$OCSH" "$OCS?format=json&search=prueba+de+humo")" "$CODIGO" \
	"the created medication answers to ?search= (accent-folded, like the app's own search)" \
	"the created medication did not answer to ?search="

# --- only pharmacy and administrators write (ADR-0006) -----------------------
# A real request is what proves the middleware is registered. The account is
# fresh and in no group; its password travels by environment name, never as an
# argument.
READER="farmacia-smoke-reader-$$"
OC_PASS="Smoke-$(head -c 18 /dev/urandom | od -An -tx1 | tr -d ' \n')"
export OC_PASS
docker exec -e OC_PASS -u www-data "$CONTAINER" php occ user:add --password-from-env "$READER" >/dev/null 2>&1
as_reader() { curl_as "$READER" "$OC_PASS" "$@"; }
expect "$(as_reader -H "$OCSH" -o /dev/null -w '%{http_code}' "$OCS?format=json")" '200' \
	"an account in no group reads the list" \
	"an account in no group cannot read the list"
denied="$(as_reader -H "$OCSH" -w ' HTTP %{http_code}' -d "codigo=$CODIGO-reader" -d 'producto=Prueba de humo' \
	-d "categoryId=$CATEGORY_ID" "$OCS?format=json")"
expect "$denied" ' HTTP 403' \
	"an account in no group cannot create over OCS" \
	"an account in no group was NOT refused over OCS"
expect "$denied" 'pueden hacer cambios o exportar' \
	"the OCS refusal says why, in Spanish" \
	"the OCS refusal does not carry the sentence"
exported="$(as_reader -w ' HTTP %{http_code}' "http://localhost/index.php/apps/$APP/export")"
expect "$exported" ' HTTP 403' \
	"an account in no group cannot export" \
	"an account in no group was NOT refused the export"
expect "$(web -o /dev/null -w '%{content_type}' "http://localhost/index.php/apps/$APP/export?format=xlsx")" \
	'spreadsheetml.sheet' \
	"an editor's ?format=xlsx downloads the Excel workbook" \
	"?format=xlsx did not answer with a workbook"
expect "$(web -o /dev/null -w '%{content_type}' "http://localhost/index.php/apps/$APP/export/template")" \
	'spreadsheetml.sheet' \
	"an editor downloads the empty Planilla" \
	"/export/template did not answer with a workbook"

# --- the startup screen -------------------------------------------------------
# What the person sees until the app's JavaScript starts, and all they see when it never does.
expect "$(web "http://localhost/index.php/apps/$APP/")" '«Farmacia» no se pudo cargar.' \
	"the page starts on the shared startup screen, named «Farmacia»" \
	"the page does NOT carry the shared startup screen named «Farmacia»"

# --- the icon ----------------------------------------------------------------
# The navigation endpoint reports a path whether or not the file exists; what
# matters is that the path actually serves an SVG, or the menu falls back to
# core's generic placeholder. app.svg is the pair's AppIconTest-pinned name.
icon="$(web -o /dev/null -w '%{http_code} %{content_type} %{size_download}' \
	"http://localhost/custom_apps/$APP/img/app.svg")"
case "$icon" in
	'200 image/svg+xml'*) pass "the app icon is served ($icon)" ;;
	*) fail "the icon is not served ($icon) — the menu would show the generic placeholder" ;;
esac

# --- what Apache hands to ANYONE --------------------------------------------
# Answered before Nextcloud is involved, so measured with no credentials at
# all (epi's lesson: an authenticated probe would pass while the hole was
# open). openapi.json joins the list the day it exists: epi denies its own
# spec, and a published contract is repo material, not webroot material.
for path in package.json openapi.json src/payload.js scripts/smoke.sh; do
	code="$(docker exec -u www-data "$CONTAINER" \
		curl -sS --max-time 30 -o /dev/null -w '%{http_code}' "http://localhost/custom_apps/$APP/$path")"
	case "$code" in
		404|403) pass "$path is not served to anonymous callers" ;;
		000) fail "$path did not answer within 30 s — that is the instance, not the .htaccess" ;;
		*) fail "$path answers $code with NO credentials — check .htaccess" ;;
	esac
done

# --- the bundle is the deployment --------------------------------------------
# js/ is built, not committed (the release packs it), so the failure this guards
# is a build that produces no bundle at all — the same refusal pack-app makes, and
# CI's js job runs the same assertion. CI runs this same check and does NOT skip
# (#39): the skip triggers exactly where the check is most needed — a fresh clone
# with no node_modules. This copy stays for the local answer.
if command -v npm >/dev/null 2>&1 && [ -d node_modules ]; then
	npm run build --silent >/dev/null 2>&1
	if [ -s "js/$APP-main.js" ] && [ -s "js/$APP-main.js.LICENSE.txt" ]; then
		pass "the build produces the js/ bundle"
	else
		fail "npm run build produced no js/$APP-main.js — the release packer would refuse this tree"
	fi
else
	printf '  --    no node_modules: not checking whether the bundle builds\n'
fi

# --- the contract is generated, not hand-edited ------------------------------
# Regen-drift is checked here and nowhere else (MetadataTest pins the version
# and description it declares, but only a regeneration can prove the REST of
# the spec still matches the controller that claims to serve it). A failed
# regeneration is NOT a clean tree: openapi.sh exits non-zero and leaves the
# old file in place, which would read as "no drift" if the exit were ignored
# — so it is checked first, and named.
if scripts/openapi.sh >/dev/null 2>&1; then
	drift="$(git status --porcelain openapi.json 2>/dev/null)"
	if [ -z "$drift" ]; then
		pass "openapi.json regenerates without drift"
	else
		fail "openapi.json drifted from ApiController — run scripts/openapi.sh and commit the result"
		printf '%s\n' "$drift" | sed 's/^/        /'
	fi
	# A composer.phar already in tools/ that is not the pinned build stops the
	# script before anything runs it (#117). Swapped inside the container: root
	# owns tools/ there. The pinned one is put back either way.
	docker exec -u root -w "/var/www/html/custom_apps/$APP" "$CONTAINER" \
		sh -c 'cp tools/composer.phar /tmp/composer.phar.pinned && printf x >> tools/composer.phar'
	if refused="$(scripts/openapi.sh 2>&1)"; then
		fail "scripts/openapi.sh ran with a composer.phar that is not the pinned build"
	else
		expect "$refused" "sha256" "scripts/openapi.sh refuses a composer.phar that is not the pinned build" \
			"scripts/openapi.sh failed, but not on the composer.phar checksum"
	fi
	docker exec -u root -w "/var/www/html/custom_apps/$APP" "$CONTAINER" \
		mv /tmp/composer.phar.pinned tools/composer.phar
else
	fail "scripts/openapi.sh did not run — the extractor needs the instance up (and, on a first run, the network); a contract that cannot regenerate cannot be checked"
fi

if [ "$failures" -eq 0 ]; then
	printf '\nAll good.\n\n'
else
	printf '\n%d check(s) failed\n\n' "$failures"
	exit 1
fi

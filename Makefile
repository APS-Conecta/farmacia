# Local dev/test for farmacia.
#
# Two harnesses, on purpose (territorio's shape):
#   `make test`       — units in a bare PHP container, no Nextcloud, after `make style`. Fast, the default.
#   `make style`      — rule 13 of «Estándares de código»: each language's standard tool, as shipped.
#   `make format`     — writes what those tools fix.
#   `make instance-*` — a throwaway Nextcloud 34 + PostgreSQL 18 (compose.dev.yaml)
#                       for what the bare container cannot run: mappers, the seed,
#                       occ. NOT the suite's (gestion-aio) stack — none of its .env or data.
#
# Slices add their gates here (openapi, smoke) as they land.

IMG := farmacia-test
APS ?= $(CURDIR)/../aps-common
DOCKER := docker run --rm -v "$(CURDIR)":/app -v "$(APS)":/aps-common -w /app $(IMG)
COMPOSE := docker compose -f compose.dev.yaml
OCC := $(COMPOSE) exec --user www-data nextcloud php occ

.PHONY: test style format build-test-image aps-check deps test-integration integration instance-up instance-occ instance-down instance-clean openapi smoke clean aps-sync aps-drift

build-test-image:
	docker build -q -f Dockerfile.test -t $(IMG) . >/dev/null

# A missing $(APS) would reach `docker run -v`, which creates it empty, and composer
# would mirror that emptiness over the committed vendor/aps/common/src (#118): every
# target that reads the sibling checks it first.
aps-check:
	@test -d "$(APS)/src" || { echo "aps-common not found at $(APS) — clone the sibling first"; exit 1; }

# Vendor lands through the container, so no host PHP is needed.
deps: aps-check build-test-image
	$(DOCKER) composer install --no-interaction --no-progress

test: aps-check style
	$(DOCKER) vendor/bin/phpunit --configuration phpunit.xml --testdox

# One code style per language (rule 13): JS and Vue with Nextcloud's ESLint config (eslint.config.mjs, on the host:
# npm ci first), PHP with Nextcloud's coding standard through php-cs-fixer (.php-cs-fixer.dist.php) and shell with
# shellcheck, the last two in the test image. Every check runs before the target fails, so one run names every line
# to change.
STYLE := status=0; \
	vendor/bin/php-cs-fixer check --diff || status=1; \
	shellcheck scripts/*.sh .githooks/pre-commit || status=1; \
	exit $$status

style: deps
	npm run lint-js; status=$$?; \
	$(DOCKER) sh -c '$(STYLE)' || status=1; \
	exit $$status

# shellcheck fixes nothing: what it finds is changed by hand.
format: deps
	-npm run lint-js -- --fix
	$(DOCKER) vendor/bin/php-cs-fixer fix

# Round-trip the mappers and the seed against the throwaway instance's real
# PostgreSQL. Needs `make deps` and `make instance-up` first.
test-integration integration:
	$(COMPOSE) exec --user www-data -w /var/www/html/custom_apps/farmacia nextcloud \
		php vendor/bin/phpunit --configuration phpunit.integration.xml --testdox

# The enable is the point: it runs the migration and the seed's install
# repair step, which is exactly what a clinic's occ app:enable does.
instance-up:
	$(COMPOSE) up -d --wait
	$(OCC) app:enable farmacia
	# Restart AFTER enabling: Nextcloud's web workers cache the route collection
	# and the enabled-app state in APCu (local, one hour), and `occ` runs in the
	# CLI SAPI, which cannot invalidate it. The healthcheck's status.php already
	# warmed the workers, so without this every farmacia route answers 404 / OCS
	# 998 on a fresh instance while a day-old one is fine — CI's four smoke FAILs
	# of 2026-09-27, reproduced on the dev box: disable, restart, warm, enable → 404;
	# restart → 200. `up --wait` afterwards blocks on the healthcheck again.
	$(COMPOSE) restart nextcloud
	$(COMPOSE) up -d --wait
	@echo "Instance ready at http://localhost:8090 (admin / admin)"

# Run any occ command:  make instance-occ CMD="app:list"
instance-occ:
	$(OCC) $(CMD)

instance-down:
	$(COMPOSE) down

# Wipe the instance including its database — next instance-up installs from scratch.
instance-clean:
	$(COMPOSE) down -v

# Regenerate openapi.json from ApiController's attributes and docblocks (S11).
# The extractor is fetched into tools/ on first run; the file is committed.
openapi:
	scripts/openapi.sh

# Copy the aps-common package into its committed homes: vendor/aps/common/src
# (the subtree the tarball ships), the OC\Hooks\Emitter test stub, and the js
# half under src/aps/ (the committed bundle the browser code imports). The
# sibling checkout must exist beside this repo (org layout).
aps-sync: aps-check
	rm -rf vendor/aps/common/src src/aps
	mkdir -p vendor/aps/common tests/stubs/OC/Hooks src/aps
	git -C "$(APS)" archive HEAD src | tar -x -C vendor/aps/common
	cp "$(APS)/stub/OC/Hooks/Emitter.php" tests/stubs/OC/Hooks/Emitter.php
	git -C "$(APS)" archive HEAD js | tar -x -C src/aps --strip-components=1
	rm -f src/aps/*.test.js

# vendor/aps/common/src and src/aps are committed, so they can drift from the
# package the way js/ used to drift from src/ (js/ is built and ignored now; the
# release workflow packs it). `git status --porcelain` (not
# diff --exit-code) so a rename that deletes one file and adds another is
# seen — the same lesson territorio's js/ CI arm records. ci.yml runs this target.
aps-drift: aps-sync
	@drift="$$(git status --porcelain -- vendor/aps/common/src src/aps tests/stubs/OC/Hooks/Emitter.php)"; \
	if [ -n "$$drift" ]; then \
		printf '%s\n' "$$drift"; \
		echo "::error::aps-common artifacts are behind the package. Run 'make aps-sync' and commit the result."; \
		exit 1; \
	fi

# The wiring no unit test can see, against the throwaway instance (S11):
# the 412/200 header pair, the no-CSRF-token write, the 400/404 refusals,
# the icon, the .htaccess holes, the bundle, and the spec's own drift.
smoke:
	scripts/smoke.sh

clean:
	docker rmi $(IMG) 2>/dev/null || true
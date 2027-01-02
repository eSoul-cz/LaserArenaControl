#!/usr/bin/env bash
#
# Does a long-lived RoadRunner worker answer like a fresh one? Throwaway MariaDB and Redis containers, a copy of the
# checkout with an installed database, then the sequence of tests/bin/worker-life.php twice from the same state: against
# one worker that lives through all of it (max_jobs 0) and against a worker per request (max_jobs 1). The answers must
# be the same. Needs Docker, `rr` (or RR_BINARY), the built frontend (pnpm build) and both submodules.
#
#   tests/bin/worker-life.sh           the comparison (under two minutes)
#   tests/bin/worker-life.sh 3000      and then 3000 mixed requests to the long-lived worker, with its memory, and
#                                      MariaDB and Redis restarted on the way
#
# WORKER_LIFE_PORT (38001) is the first of the twelve ports it takes, WORKER_LIFE_NAME the prefix of the containers,
# WORKER_LIFE_KEEP=1 keeps the copy with the answers.

set -euo pipefail

cd "$(dirname "$0")/../.."
root=$PWD
php=${PHP_BINARY:-php}
rr=${RR_BINARY:-rr}
soak=${1:-0}
port=${WORKER_LIFE_PORT:-38001}
name=${WORKER_LIFE_NAME:-lac-worker-life-$$}
copy=
server=
liga=

fail() {
	echo "worker-life: $*" >&2
	exit 1
}

stop_liga() {
	for pid in $liga; do
		kill "$pid" 2>/dev/null || true
	done
	liga=
}

stop_server() {
	if [[ -n $server ]]; then
		kill -INT "$server" 2>/dev/null || true
		wait "$server" 2>/dev/null || true
		server=
	fi
}

cleanup() {
	trap '' INT TERM HUP
	stop_server
	stop_liga
	docker rm --force --volumes "$name-mariadb" "$name-redis" >/dev/null 2>&1 || true
	if [[ -n $copy ]]; then
		if [[ ${WORKER_LIFE_KEEP:-} == 1 ]]; then
			echo "worker-life: kept $copy"
		else
			rm -rf "$copy"
		fi
	fi
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
trap 'exit 129' HUP

# wait_for <what> <command...>: until the command succeeds, at most two minutes
wait_for() {
	local what=$1
	shift
	for _ in {1..600}; do
		if "$@" >/dev/null 2>&1; then
			return
		fi
		sleep 0.2
	done
	fail "$what did not start in two minutes"
}

docker info >/dev/null 2>&1 || fail "Docker is not running"
command -v "$rr" >/dev/null || fail "RoadRunner is missing, set RR_BINARY"
[[ -f vendor/autoload.php ]] || fail "vendor/ is missing, run composer install"
[[ -d src/GameModels/Game && -d languages/cs_CZ ]] || fail "the submodules are missing, run git submodule update --init"
[[ -f dist/vite/.vite/manifest.json ]] || fail "the built frontend is missing, run pnpm install && pnpm build"

# Tracked and new files (not the ignored ones, and git lists new ones only without the submodules), plus the ignored
# directories the application needs
copy=$(mktemp -d "${TMPDIR:-/tmp}/lac-worker-life.XXXXXX")
{
	git ls-files -z --cached --recurse-submodules
	git ls-files -z --others --exclude-standard
	printf 'vendor\0dist\0'
} | while IFS= read -r -d '' path; do
	# A deleted file is still listed until the deletion is staged
	if [[ -e $path || -L $path ]]; then
		printf '%s\0' "$path"
	fi
done | tar --null -T - -cf - | tar -xf - -C "$copy"

# Fixed ports: a restarted container must come back where the workers look for it
db_port=$((port + 10))
redis_port=$((port + 11))
docker run --detach --name "$name-mariadb" --publish "127.0.0.1:$db_port:3306" \
	--env MARIADB_ROOT_PASSWORD=root --env MARIADB_DATABASE=lac_test mariadb:10.6 >/dev/null
docker run --detach --name "$name-redis" --publish "127.0.0.1:$redis_port:6379" redis:7.4-alpine >/dev/null
# Over TCP: the server that initialises the data directory listens on its socket only
db_ready="docker exec $name-mariadb mysql -h127.0.0.1 -uroot -proot -e 'SELECT 1' lac_test"
redis_ready="docker exec $name-redis redis-cli ping"
wait_for MariaDB sh -c "$db_ready"
wait_for Redis sh -c "$redis_ready"

cd "$copy"
mkdir -p private logs temp upload lmx/results
# As an arena runs it: no debugger and no collection of missing translations
sed -e 's/^DEBUG = .*/DEBUG = false/' -e 's/^TRANSLATIONS = .*/TRANSLATIONS = false/' \
	tests/private/config.ini >private/config.ini
printf 'roadrunner:\n\trpc:\n\t\tport: %d\n' $((port + 4)) >private/config.neon
export DB_HOST=127.0.0.1 DB_PORT="$db_port" DB_NAME=lac_test DB_USER=root DB_PASSWORD=root
export REDIS_HOST=127.0.0.1 REDIS_PORT="$redis_port" LIGA_API_URL=http://127.0.0.1:9/
unset GAME_PREFIX GAME_LOADED_TIME GAME_RESULTS_TIME GAME_STARTED_TIME LAC_UNIFIED_GAMES

"$php" bin/console install >logs/install.log 2>&1 || {
	tail -n 40 logs/install.log >&2
	fail "the database installation failed"
}
"$php" tests/bin/worker-life.php seed
docker exec "$name-mariadb" mysqldump -uroot -proot --databases lac_test --add-drop-database >seed.sql
mkdir seed
cp -R private upload lmx assets/icons seed/

# The same database, cache and files for both runs
restore() {
	docker exec -i "$name-mariadb" mysql -uroot -proot <seed.sql
	docker exec "$name-redis" redis-cli flushall >/dev/null
	rm -rf private upload lmx assets/icons temp logs dist/theme.css
	cp -R seed/private seed/upload seed/lmx .
	cp -R seed/icons assets/
	mkdir -p temp/di temp/latte logs
}

start_server() {
	"$php" tests/bin/worker-life.php config "$1" "$port"
	"$rr" serve -c rr.test.yaml -w "$PWD" >"logs/rr.log" 2>&1 &
	server=$!
	wait_for RoadRunner curl -fsS "http://127.0.0.1:$port/health"
}

base=http://127.0.0.1:$port
status=0

# Two LaserLigas, so that what the workers ask shows which address they use
for liga_port in $((port + 5)) $((port + 6)); do
	"$php" -S "127.0.0.1:$liga_port" tests/bin/worker-life.php >/dev/null 2>&1 &
	liga="$liga $!"
done
export WORKER_LIFE_LIGA="http://127.0.0.1:$((port + 5)) http://127.0.0.1:$((port + 6))"

echo "worker-life: one worker for the whole sequence"
restore
start_server 0
"$php" tests/bin/worker-life.php sequence "$base" answers/long
cp logs/rr.log rr-long.log
if ((soak > 0)); then
	WORKER_LIFE_RESTART_DB="docker restart $name-mariadb && for i in \$(seq 150); do $db_ready && break; sleep 0.2; done" \
		WORKER_LIFE_RESTART_REDIS="docker restart $name-redis && for i in \$(seq 150); do $redis_ready && break; sleep 0.2; done" \
		"$php" tests/bin/worker-life.php soak "$base" "$soak" "$server" || status=$?
	cp logs/rr.log rr-soak.log
fi
stop_server

echo "worker-life: a worker per request"
restore
start_server 1
"$php" tests/bin/worker-life.php sequence "$base" answers/fresh
cp logs/rr.log rr-fresh.log
stop_server

differences=$(diff -rq answers/long answers/fresh | awk '{print $2}' || true)
if [[ -z $differences ]]; then
	echo "worker-life: every answer is the same"
else
	echo "worker-life: the long-lived worker answered differently:"
	for file in $differences; do
		echo "  ${file#answers/long/}"
	done
	status=1
fi
exit "$status"

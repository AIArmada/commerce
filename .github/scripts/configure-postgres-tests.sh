#!/usr/bin/env bash
set -euo pipefail

container="${POSTGRES_CONTAINER:?PostgreSQL service container is required}"
expected_storage="${POSTGRES_EXPECT_STORAGE:-tmpfs}"

query() {
    docker exec "$container" sh -c 'PGPASSWORD="$POSTGRES_PASSWORD" psql -h 127.0.0.1 -U postgres -d commerce_test -v ON_ERROR_STOP=1 -Atqc "$1"' sh "$1"
}

version=$(query 'SHOW server_version_num')
locks=$(query 'SHOW max_locks_per_transaction')
data_dir=$(query 'SHOW data_directory')
storage=$(docker exec "$container" stat -f -c %T "$data_dir")

if [[ ! "$version" =~ ^19[0-9]{4}$ || "$locks" != 2048 ]]; then
    echo "Expected PostgreSQL 19 and 2048 locks; got version=$version locks=$locks" >&2
    exit 1
fi

case "$expected_storage:$storage" in
    tmpfs:tmpfs) ;;
    disk:tmpfs)
        echo 'Expected disk-backed PostgreSQL, got tmpfs.' >&2
        exit 1
        ;;
    disk:*) ;;
    *)
        echo "Expected PostgreSQL storage=$expected_storage, got $storage" >&2
        exit 1
        ;;
esac

printf 'PostgreSQL version=%s locks=%s data_directory=%s storage=%s\n' "$version" "$locks" "$data_dir" "$storage"
docker exec "$container" df -h "$data_dir"

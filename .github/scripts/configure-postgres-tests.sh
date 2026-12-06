#!/usr/bin/env bash
set -euo pipefail

container="${POSTGRES_CONTAINER:?PostgreSQL service container is required}"
expected_storage="${POSTGRES_EXPECT_STORAGE:-tmpfs}"
expected_profile="${POSTGRES_EXPECT_PROFILE:-durable}"

query() {
    docker exec "$container" sh -c 'PGPASSWORD="$POSTGRES_PASSWORD" psql -h 127.0.0.1 -U postgres -d commerce_test -v ON_ERROR_STOP=1 -Atqc "$1"' sh "$1"
}

version=$(query 'SHOW server_version_num')
locks=$(query 'SHOW max_locks_per_transaction')
data_dir=$(query 'SHOW data_directory')
storage=$(docker exec "$container" stat -f -c %T "$data_dir")

if [[ ! "$version" =~ ^19[0-9]{4}$ || "$locks" != 4096 ]]; then
    echo "Expected PostgreSQL 19 and 4096 locks; got version=$version locks=$locks" >&2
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

case "$expected_profile" in
    fast)
        if [[ "$storage" != tmpfs ]]; then
            echo 'Fast PostgreSQL profile requires tmpfs.' >&2
            exit 1
        fi
        expected_settings=(fsync:off synchronous_commit:off full_page_writes:off checkpoint_timeout:1h max_wal_size:2GB)
        ;;
    durable)
        expected_settings=(fsync:on synchronous_commit:on full_page_writes:on)
        ;;
    *)
        echo "Unexpected PostgreSQL profile: $expected_profile" >&2
        exit 1
        ;;
esac

for entry in "${expected_settings[@]}"; do
    setting="${entry%%:*}"
    expected="${entry#*:}"
    actual=$(query "SHOW $setting")
    printf '%s=%s\n' "$setting" "$actual"
    if [[ "$actual" != "$expected" ]]; then
        echo "Expected $setting=$expected, got $actual" >&2
        exit 1
    fi
done

printf 'PostgreSQL version=%s locks=%s data_directory=%s storage=%s\n' "$version" "$locks" "$data_dir" "$storage"
docker exec "$container" df -h "$data_dir"

#!/usr/bin/env bash
set -euo pipefail

container="${POSTGRES_CONTAINER:?PostgreSQL service container is required}"

docker exec "$container" psql -v ON_ERROR_STOP=1 -U postgres -d commerce_test -c 'ALTER SYSTEM SET max_locks_per_transaction = 1024'
docker restart "$container"

for ((attempt = 1; attempt <= 30; attempt++)); do
    if setting=$(docker exec "$container" sh -c 'PGPASSWORD="$POSTGRES_PASSWORD" psql -h 127.0.0.1 -U postgres -d commerce_test -Atqc "SHOW max_locks_per_transaction"' 2>/dev/null) && [[ "$setting" == 1024 ]]; then
        version=$(docker exec "$container" sh -c 'PGPASSWORD="$POSTGRES_PASSWORD" psql -h 127.0.0.1 -U postgres -d commerce_test -Atqc "SHOW server_version_num"')
        if [[ "$version" =~ ^19[0-9]{4}$ ]]; then
            exit 0
        fi
        echo "Expected PostgreSQL 19; received server_version_num=$version" >&2
        exit 1
    fi
    sleep 1
done

echo 'PostgreSQL test lock configuration did not become ready.' >&2
exit 1

#!/bin/bash
# Claude Code cloud sessions: keep the installed dependencies in step with the lock files when a container is reused
# after the repository moved on (the environment's setup script only runs when a container is built fresh).
set -euo pipefail

if [ "${CLAUDE_CODE_REMOTE:-}" != "true" ]; then
  exit 0
fi

cd "${CLAUDE_PROJECT_DIR:-.}"

# The PostgreSQL 18 cluster of the cloud environment does not start with a reused container.
if command -v pg_ctlcluster >/dev/null && [ -d /etc/postgresql/18/main ]; then
  pg_ctlcluster 18 main start >/dev/null 2>&1 || true
fi

# Composer: vendor/ as composer.lock says; the auto-scripts also run importmap:install and assets:install.
hashes=vendor/.session-start.sha256
if ! sha256sum --check --status "$hashes" 2>/dev/null; then
  rm -f "$hashes"
  COMPOSER_ALLOW_SUPERUSER=1 composer install --no-interaction --no-progress
  sha256sum .claude/hooks/session-start.sh composer.json composer.lock importmap.php > "$hashes"
fi

# npm: node_modules/ as package-lock.json says (linters and JS tests).
hashes=node_modules/.session-start.sha256
if ! sha256sum --check --status "$hashes" 2>/dev/null; then
  rm -f "$hashes"
  npm ci --no-audit --no-fund
  sha256sum .claude/hooks/session-start.sh package.json package-lock.json > "$hashes"
fi

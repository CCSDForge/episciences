#!/bin/bash

# Usage: [ENV VARS] run_getDoi_check.sh /path/to/journals.json

JOURNAL_JSON="$1"

if [[ -z "$LOG_CHECK" || -z "$SCRIPT_DIR" || -z "$PHP" ]]; then
    echo "Error: One or more required environment variables are not set."
    echo "Required: LOG_CHECK, SCRIPT_DIR, PHP"
    exit 1
fi

# GETDOI_PHP is ignored: the Symfony command doi:manage replaces getDoi.php
CONSOLE_PHP="${CONSOLE_PHP:-$SCRIPT_DIR/console.php}"

cd "$SCRIPT_DIR" || exit 1

# The API returns either a plain array or a JSON-LD collection (member / hydra:member)
JOURNALS_FILTER='(if type == "array" then . else (.member // .["hydra:member"] // []) end)'

for rvid in $(jq -r "$JOURNALS_FILTER | .[].rvid // empty" "$JOURNAL_JSON"); do
    "$PHP" "$CONSOLE_PHP" doi:manage --rvid "$rvid" --check --no-interaction --no-ansi >> "$LOG_CHECK" 2>&1
done
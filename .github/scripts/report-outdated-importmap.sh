#!/usr/bin/env bash
# Keeps one GitHub issue in step with `importmap:outdated` (#1749): creates or updates it while packages are
# outdated, closes it once none are. Dependabot does not read importmap.php (ADR 053, rule 5).
#
# Usage: report-outdated-importmap.sh <outdated.json>
#   <outdated.json>  output of `bin/console importmap:outdated --format=json`
#   DRY_RUN=1        print the issue body and the action instead of calling GitHub
set -euo pipefail

TITLE='Outdated importmap packages'

# Packages that stay behind on purpose, with the reason (also in docs/03-development/development-workflow.md).
# bignumber.js: polyclip-ts requires ^9.
IGNORED='["bignumber.js"]'

outdated=$(jq --argjson ignored "$IGNORED" \
    '[.[] | select(.latest != null and .current != .latest and .["latest-status"] != "withheld" and (.name | IN($ignored[]) | not))]' "$1")
count=$(jq 'length' <<<"$outdated")

body=$(
    echo "The weekly check in the Security Scan workflow found newer releases for the packages in \`importmap.php\`."
    echo "Update them by hand as described in [development-workflow.md](https://github.com/${GITHUB_REPOSITORY:-nplhse/collaborative-ivena-statistics}/blob/develop/docs/03-development/development-workflow.md#dependencies-and-platform-versions)."
    echo 'This issue is updated every Sunday and closed once no package is outdated.'
    echo
    echo '| Package | Current | Latest | Status |'
    echo '|---|---|---|---|'
    jq -r '.[] | "| `\(.name)` | \(.current) | \(.latest) | \(.["latest-status"] // "") |"' <<<"$outdated"
)

if [[ "${DRY_RUN:-}" == 1 ]]; then
    echo "Outdated packages: $count"
    echo "$body"
    exit 0
fi

existing=$(gh issue list --state open --label dependencies --search "in:title \"$TITLE\"" \
    --json number,title --jq "[.[] | select(.title == \"$TITLE\")][0].number // empty")

if (( count > 0 )); then
    if [[ -n "$existing" ]]; then
        gh issue edit "$existing" --body "$body"
    else
        gh issue create --title "$TITLE" --body "$body" --label dependencies --label javascript --label 'area: ui'
    fi
elif [[ -n "$existing" ]]; then
    gh issue close "$existing" --comment 'No importmap package is outdated any more.'
fi

#!/usr/bin/env bash
set -euo pipefail

version=${1:-$(node -p "require('./package-lock.json').packages['node_modules/playwright'].version")}
[[ $version =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]
test -f artisan
umask 077
mkdir -p storage/app/private
parent=$(realpath storage/app/private)
target="$parent/webuntis-browser-runtime"
if [[ -f "$target/ready" && $(cat "$target/ready") == "$version" ]]; then
    exit 0
fi
test ! -e "$target"
candidate=$(mktemp -d "$parent/.webuntis-browser-build.XXXXXXXX")
cleanup() {
    if [[ -d "$candidate" && "$candidate" == "$parent"/.webuntis-browser-build.* ]]; then
        rm -rf -- "$candidate"
    fi
}
trap cleanup EXIT
npm install --prefix "$candidate" --cache "$candidate/.npm" --no-audit --no-fund --ignore-scripts --save-exact "playwright@$version"
rm -rf -- "$candidate/.npm"
export PLAYWRIGHT_BROWSERS_PATH="$candidate/browsers"
node "$candidate/node_modules/playwright/cli.js" install chromium --only-shell
node - "$candidate/node_modules/playwright" <<'NODE'
const { chromium } = require(process.argv[2]);
(async () => {
    const browser = await chromium.launch({ chromiumSandbox: true, timeout: 15_000 });
    try {
        const page = await browser.newPage();
        await page.setContent('<button>Browser bereit</button>');
        await page.getByRole('button', { name: 'Browser bereit' }).waitFor({ timeout: 5_000 });
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error.message); process.exitCode = 1; });
NODE
printf '%s\n' "$version" > "$candidate/ready"
mv -T -- "$candidate" "$target"

#!/usr/bin/env bash
# Builds the release zip: dist/coolpay-for-woocommerce-<version>.zip
#
# The plugin files plus vendor/ (the CoolPay PHP library, no dev packages, optimized autoloader). Tests, e2e,
# tooling and docs for developers are left out.
#
# Environment:
#   PHP            PHP binary (default: php on PATH, or the plugin lab binary)
#   COMPOSER       Composer command (default: composer on PATH, or the plugin lab composer.phar)
#   COOLPAY_PHP    path to the coolpay-php library repository (default: ../coolpay-php)
#
# The library commit is pinned in composer.json (extra.coolpay-php.commit, also in composer.lock). The shipped
# library files (src/, init.php, LICENSE) are taken from exactly that commit with git archive, never from the working
# tree, and the vendor copy in the zip is compared with them: any difference stops the build. The library repository
# may be at a later commit; the build stops only when it does not have the pinned one.
# To move to a newer library: update the pin, run `composer update coolpay-id/coolpay-php`, test, commit.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
SLUG="coolpay-for-woocommerce"
LAB_BIN="${HOME}/.local/share/coolpay-plugin-lab/bin"

# A PHP with ZipArchive (the zip step needs it): $PHP, else php on PATH, else the plugin lab binary.
pick_php() {
  local candidate
  for candidate in "${PHP:-}" "$(command -v php || true)" "${LAB_BIN}/php"; do
    if [[ -n "${candidate}" && -x "${candidate}" ]] && "${candidate}" -r 'exit(class_exists("ZipArchive") ? 0 : 1);'; then
      echo "${candidate}"
      return
    fi
  done
  echo "No PHP with the zip extension found; set PHP=/path/to/php" >&2
  exit 1
}
PHP="$(pick_php)"
if [[ -z "${COMPOSER:-}" ]]; then
  if command -v composer >/dev/null; then COMPOSER="composer"; else COMPOSER="${PHP} ${LAB_BIN}/composer.phar"; fi
fi
SDK="${COOLPAY_PHP:-${ROOT}/../coolpay-php}"

VERSION="$(sed -n 's/^ \* Version:[[:space:]]*//p' "${ROOT}/${SLUG}.php" | head -1 | tr -d '\r')"
[[ -n "${VERSION}" ]] || { echo "No Version in ${SLUG}.php" >&2; exit 1; }

BUILD="${ROOT}/build"
STAGE="${BUILD}/${SLUG}"
ZIP="${ROOT}/dist/${SLUG}-${VERSION}.zip"

rm -rf "${BUILD}"
mkdir -p "${STAGE}" "${ROOT}/dist"
rm -f "${ZIP}"

# 1. Plugin files only.
cp "${ROOT}/${SLUG}.php" "${ROOT}/uninstall.php" "${ROOT}/readme.txt" "${ROOT}/LICENSE" "${STAGE}/"
cp -R "${ROOT}/includes" "${ROOT}/assets" "${ROOT}/languages" "${STAGE}/"
cp "${ROOT}/composer.json" "${ROOT}/composer.lock" "${STAGE}/"

# 2. The library as Composer sees it in a release: its committed files without the export-ignore ones, next to the
#    stage so the path repository (../coolpay-php) resolves the same way. Mirrored, not symlinked.
mkdir -p "${BUILD}/coolpay-php"
PIN="$("${PHP}" -r '$c = json_decode((string) file_get_contents($argv[1]), true); echo (string) ($c["extra"]["coolpay-php"]["commit"] ?? "");' "${ROOT}/composer.json")"
[[ "${PIN}" =~ ^[0-9a-f]{40}$ ]] || { echo "composer.json has no full extra.coolpay-php.commit" >&2; exit 1; }
LOCKED="$("${PHP}" -r '$l = json_decode((string) file_get_contents($argv[1]), true); foreach ($l["packages"] as $p) { if ($p["name"] === "coolpay-id/coolpay-php") { echo (string) ($p["dist"]["reference"] ?? ""); } }' "${ROOT}/composer.lock")"
[[ "${LOCKED}" == "${PIN}" ]] || { echo "composer.lock has coolpay-php ${LOCKED:-none}, the pin is ${PIN}: run composer update coolpay-id/coolpay-php" >&2; exit 1; }
git -C "${SDK}" rev-parse --git-dir >/dev/null 2>&1 || { echo "${SDK} is not a git repository: cannot take the pinned coolpay-php commit" >&2; exit 1; }
git -C "${SDK}" cat-file -e "${PIN}^{commit}" 2>/dev/null || { echo "${SDK} does not have the pinned coolpay-php commit ${PIN}: fetch it, or update the pin" >&2; exit 1; }
git -C "${SDK}" archive --format=tar "${PIN}" | tar -x -C "${BUILD}/coolpay-php"
echo "coolpay-php: ${PIN} (pinned; library repository HEAD $(git -C "${SDK}" rev-parse --short HEAD))"

(
  cd "${STAGE}"
  COMPOSER_MIRROR_PATH_REPOS=1 ${COMPOSER} install --no-dev --optimize-autoloader --classmap-authoritative \
    --no-interaction --no-progress --prefer-dist --quiet
)
rm -f "${STAGE}/composer.lock" "${STAGE}/composer.json"

# The library files in the zip must be exactly those of the pinned commit.
PINNED_COPY="${BUILD}/coolpay-php-pinned"
mkdir -p "${PINNED_COPY}"
git -C "${SDK}" archive --format=tar "${PIN}" src init.php LICENSE | tar -x -C "${PINNED_COPY}"
VENDORED="${STAGE}/vendor/coolpay-id/coolpay-php"
for part in src init.php LICENSE; do
  diff -r "${PINNED_COPY}/${part}" "${VENDORED}/${part}" >/dev/null \
    || { echo "vendor/coolpay-id/coolpay-php/${part} differs from coolpay-php ${PIN}" >&2; exit 1; }
done
find "${STAGE}" -name '.DS_Store' -delete

# 3. Zip with the plugin folder at the root.
"${PHP}" -r '
  [$dir, $zipPath, $slug] = array_slice($argv, 1);
  $zip = new ZipArchive();
  if (true !== $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE)) { fwrite(STDERR, "zip open failed\n"); exit(1); }
  $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
  $files = [];
  foreach ($it as $file) { $files[] = $file; }
  usort($files, fn($a, $b) => strcmp($a->getPathname(), $b->getPathname()));
  foreach ($files as $file) {
    $local = $slug . "/" . substr($file->getPathname(), strlen($dir) + 1);
    if ($file->isLink()) { fwrite(STDERR, "symlink in build: $local\n"); exit(1); }
    $file->isDir() ? $zip->addEmptyDir($local) : $zip->addFile($file->getPathname(), $local);
  }
  $zip->close();
' "${STAGE}" "${ZIP}" "${SLUG}"

rm -rf "${BUILD}"
echo "${ZIP} ($(du -h "${ZIP}" | cut -f1))"

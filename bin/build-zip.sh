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
cp "${ROOT}/${SLUG}.php" "${ROOT}/uninstall.php" "${ROOT}/readme.txt" "${STAGE}/"
cp -R "${ROOT}/includes" "${ROOT}/assets" "${ROOT}/languages" "${STAGE}/"
cp "${ROOT}/composer.json" "${ROOT}/composer.lock" "${STAGE}/"

# 2. The library as Composer sees it in a release: its committed files without the export-ignore ones, next to the
#    stage so the path repository (../coolpay-php) resolves the same way. Mirrored, not symlinked.
mkdir -p "${BUILD}/coolpay-php"
if git -C "${SDK}" rev-parse --git-dir >/dev/null 2>&1; then
  git -C "${SDK}" archive --format=tar HEAD | tar -x -C "${BUILD}/coolpay-php"
  echo "coolpay-php: $(git -C "${SDK}" rev-parse --short HEAD)"
else
  rsync -a --exclude .git --exclude vendor --exclude tests --exclude .github "${SDK}/" "${BUILD}/coolpay-php/"
fi

(
  cd "${STAGE}"
  COMPOSER_MIRROR_PATH_REPOS=1 ${COMPOSER} install --no-dev --optimize-autoloader --classmap-authoritative \
    --no-interaction --no-progress --prefer-dist --quiet
)
rm -f "${STAGE}/composer.lock" "${STAGE}/composer.json"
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

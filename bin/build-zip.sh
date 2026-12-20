#!/usr/bin/env bash
# Builds the release zip: dist/coolpay-for-woocommerce-<version>.zip
#
# The plugin files plus vendor/ (the CoolPay PHP library, no dev packages, optimized autoloader) and the composer.json
# that describes it. Tests, e2e,
# tooling and docs for developers are left out.
#
# Environment:
#   PHP            PHP binary (default: php on PATH, or the plugin lab binary)
#   COMPOSER_CMD   Composer command (default: composer on PATH, or the plugin lab composer.phar). Not COMPOSER:
#                  Composer itself reads that variable as the name of the composer.json file.
#   COOLPAY_PHP    path to the coolpay-php library repository (default: ../coolpay-php)
#
# The library commit is pinned in composer.json (extra.coolpay-php.commit, also in composer.lock). The shipped
# library package is taken from exactly that commit with git archive, never from the working tree, and the whole
# package directory in the zip is compared with it: a changed, missing or extra file stops the build. vendor/ may hold
# only Composer's autoloader and that package, and the autoloader may only point into the library's src/ (no
# autoload files). The library repository may be at a later commit; the build stops only when it does not have the
# pinned one.
# To move to a newer library: update the pin, run `composer update cool-payment/coolpay-php`, test, commit.
#
# The zip names the commit it was built from (the root reference in vendor/composer/installed.php equals
# `git rev-parse HEAD`), so the build refuses a working tree with uncommitted or untracked changes. No file in the zip
# may name the build root, the library path, a home directory (/home/) or /tmp/: the build fails on any hit.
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
if [[ -z "${COMPOSER_CMD:-}" ]]; then
  if command -v composer >/dev/null; then COMPOSER_CMD="composer"; else COMPOSER_CMD="${PHP} ${LAB_BIN}/composer.phar"; fi
fi
# Composer reads COMPOSER as the composer.json file name: never pass one on.
unset COMPOSER
SDK="${COOLPAY_PHP:-${ROOT}/../coolpay-php}"

# Only a committed tree: the zip names its commit.
git -C "${ROOT}" rev-parse --git-dir >/dev/null 2>&1 || { echo "${ROOT} is not a git repository: the zip must name its commit" >&2; exit 1; }
if [[ -n "$(git -C "${ROOT}" status --porcelain --untracked-files=normal)" ]]; then
  echo "The working tree is not clean; commit or stash first:" >&2
  git -C "${ROOT}" status --short >&2
  exit 1
fi
HEAD_COMMIT="$(git -C "${ROOT}" rev-parse HEAD)"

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
LOCKED="$("${PHP}" -r '$l = json_decode((string) file_get_contents($argv[1]), true); foreach ($l["packages"] as $p) { if ($p["name"] === "cool-payment/coolpay-php") { echo (string) ($p["dist"]["reference"] ?? ""); } }' "${ROOT}/composer.lock")"
[[ "${LOCKED}" == "${PIN}" ]] || { echo "composer.lock has coolpay-php ${LOCKED:-none}, the pin is ${PIN}: run composer update cool-payment/coolpay-php" >&2; exit 1; }
git -C "${SDK}" rev-parse --git-dir >/dev/null 2>&1 || { echo "${SDK} is not a git repository: cannot take the pinned coolpay-php commit" >&2; exit 1; }
git -C "${SDK}" cat-file -e "${PIN}^{commit}" 2>/dev/null || { echo "${SDK} does not have the pinned coolpay-php commit ${PIN}: fetch it, or update the pin" >&2; exit 1; }
git -C "${SDK}" archive --format=tar "${PIN}" | tar -x -C "${BUILD}/coolpay-php"
echo "coolpay-php: ${PIN} (pinned; library repository HEAD $(git -C "${SDK}" rev-parse --short HEAD))"

(
  cd "${STAGE}"
  COMPOSER_MIRROR_PATH_REPOS=1 ${COMPOSER_CMD} install --no-dev --optimize-autoloader --classmap-authoritative \
    --no-interaction --no-progress --prefer-dist --quiet
)
# composer.json stays in the zip so vendor/ can be traced to its source (wordpress.org Plugin Check asks for it).
rm -f "${STAGE}/composer.lock"

# The zip names the commit it was built from: Composer records the root package's git commit in installed.php.
BUILT_FROM="$("${PHP}" -r '$i = require $argv[1]; echo (string) ($i["root"]["reference"] ?? "");' "${STAGE}/vendor/composer/installed.php")"
[[ "${BUILT_FROM}" == "${HEAD_COMMIT}" ]] \
  || { echo "vendor/composer/installed.php names commit ${BUILT_FROM:-none}, but HEAD is ${HEAD_COMMIT}" >&2; exit 1; }

# The library package in the zip must be exactly the pinned commit: every file, nothing more, nothing changed.
PINNED_COPY="${BUILD}/coolpay-php-pinned"
mkdir -p "${PINNED_COPY}"
git -C "${SDK}" archive --format=tar "${PIN}" | tar -x -C "${PINNED_COPY}"
VENDORED="${STAGE}/vendor/cool-payment/coolpay-php"
if ! diff -r "${PINNED_COPY}" "${VENDORED}" >/dev/null; then
  echo "vendor/cool-payment/coolpay-php differs from coolpay-php ${PIN}:" >&2
  diff -rq "${PINNED_COPY}" "${VENDORED}" | sed "s#${BUILD}/##g" >&2 || true
  exit 1
fi

# vendor/ holds only Composer's autoloader and the library package, and the autoloader only points into its src/.
listing() { (cd "$1" && LC_ALL=C ls -A | tr '\n' ' '); }
[[ "$(listing "${STAGE}/vendor")" == "autoload.php composer cool-payment " ]] \
  || { echo "vendor/ has unexpected entries: $(listing "${STAGE}/vendor")" >&2; exit 1; }
[[ "$(listing "${STAGE}/vendor/cool-payment")" == "coolpay-php " ]] \
  || { echo "vendor/cool-payment/ has unexpected entries: $(listing "${STAGE}/vendor/cool-payment")" >&2; exit 1; }
COMPOSER_FILES="ClassLoader.php InstalledVersions.php LICENSE autoload_classmap.php autoload_namespaces.php autoload_psr4.php autoload_real.php autoload_static.php installed.json installed.php platform_check.php "
[[ "$(listing "${STAGE}/vendor/composer")" == "${COMPOSER_FILES}" ]] \
  || { echo "vendor/composer/ has unexpected entries: $(listing "${STAGE}/vendor/composer")" >&2; exit 1; }
"${PHP}" -r '
  $vendor = $argv[1];
  $src    = $vendor . "/cool-payment/coolpay-php/src/";
  $fail   = function ($why) { fwrite(STDERR, "vendor autoloader: " . $why . "\n"); exit(1); };
  foreach (require $vendor . "/composer/autoload_classmap.php" as $class => $file) {
    $real = realpath($file);
    if ($class === "Composer\\InstalledVersions" && $real === realpath($vendor . "/composer/InstalledVersions.php")) { continue; }
    if ($real === false || strpos($real, realpath($src) . "/") !== 0) { $fail("class " . $class . " maps outside the library src/: " . $file); }
  }
  $psr4 = require $vendor . "/composer/autoload_psr4.php";
  if (array_keys($psr4) !== array("CoolPay\\") || array_map("realpath", $psr4["CoolPay\\"]) !== array(realpath($src))) { $fail("unexpected PSR-4 map"); }
  if ((require $vendor . "/composer/autoload_namespaces.php") !== array()) { $fail("unexpected PSR-0 map"); }
  if (file_exists($vendor . "/composer/autoload_files.php") || strpos((string) file_get_contents($vendor . "/composer/autoload_static.php"), "\$files") !== false) { $fail("autoload files are not allowed"); }
' "${STAGE}/vendor"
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

# 4. Nothing in the zip may name the build machine: unpack it and search every file.
UNPACKED="${BUILD}/unpacked"
mkdir -p "${UNPACKED}"
"${PHP}" -r '$zip = new ZipArchive(); if (true !== $zip->open($argv[1]) || ! $zip->extractTo($argv[2])) { exit(1); } $zip->close();' "${ZIP}" "${UNPACKED}"
SDK_REAL="$(cd "${SDK}" && pwd -P)"
ROOT_REAL="$(cd "${ROOT}" && pwd -P)"
LEAKS=0
for needle in "${ROOT}" "${ROOT_REAL}" "${SDK_REAL}" "/home/" "/tmp/"; do
  hits="$(grep -rlF -- "${needle}" "${UNPACKED}" || true)"
  if [[ -n "${hits}" ]]; then
    echo "Files in the zip contain \"${needle}\":" >&2
    sed "s#^${UNPACKED}/#  #" <<<"${hits}" >&2
    LEAKS=1
  fi
done
if [[ "${LEAKS}" -ne 0 ]]; then
  rm -f "${ZIP}"
  exit 1
fi

rm -rf "${BUILD}"
echo "${ZIP} ($(du -h "${ZIP}" | cut -f1)), built from ${HEAD_COMMIT}"

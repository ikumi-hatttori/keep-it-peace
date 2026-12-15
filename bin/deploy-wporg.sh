#!/usr/bin/env bash
# Deploys the current version to the WordPress.org SVN repository.
#
#   bin/deploy-wporg.sh              # dry run: prepares the SVN working copy and shows `svn status`
#   bin/deploy-wporg.sh --commit     # also commits trunk, tags/<version> and assets
#   bin/deploy-wporg.sh --readme     # dry run: only copies readme.txt into trunk and the existing tags/<version>
#   bin/deploy-wporg.sh --readme --commit
#                                    # use --readme for readme-only changes such as "Tested up to"; the plugin
#                                    # page reads the readme of the stable tag, so the tag is updated too
#
# Requirements: subversion (brew install subversion), rsync.
# SVN credentials: WordPress.org username + SVN password (Profile → Account & Security).
# Set SVN_USERNAME to pass the username (e.g. SVN_USERNAME=ikumackarel bin/deploy-wporg.sh --commit).
#
# Without a local svn (e.g. Intel Homebrew on Apple Silicon cannot install it), run it in Docker:
#   docker run --rm -it -e SVN_USERNAME=ikumackarel -v "$PWD":/repo \
#     -v "$HOME/.cache/keep-it-peace-svn":/root/.cache/keep-it-peace-svn -w /repo alpine:3.20 \
#     sh -c 'apk add -q bash subversion rsync git && git config --global --add safe.directory /repo && bash bin/deploy-wporg.sh --commit'
# Directory assets for the plugin page go in .wordpress-org/ (banner-*.png, icon-*.png, screenshot-N.png).
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
SLUG="keep-it-peace"
SVN_URL="https://plugins.svn.wordpress.org/$SLUG"
SVN_DIR="${SVN_DIR:-$HOME/.cache/$SLUG-svn}"
COMMIT=0
README_ONLY=0
for arg in "$@"; do
	case "$arg" in
		--commit) COMMIT=1 ;;
		--readme) README_ONLY=1 ;;
		*) echo "Unknown option: $arg (use --commit and/or --readme)" >&2; exit 1 ;;
	esac
done

svn_commit() {
	if [ -n "${SVN_USERNAME:-}" ]; then
		svn commit --username "$SVN_USERNAME" -m "$1"
	else
		svn commit -m "$1"
	fi
}

VERSION="$(sed -n "s/^ \* Version: *//p" "$ROOT/$SLUG.php" | head -n 1 | tr -d '[:space:]')"
STABLE="$(sed -n "s/^Stable tag: *//p" "$ROOT/readme.txt" | tr -d '[:space:]')"
if [ "$VERSION" != "$STABLE" ]; then
	echo "Version mismatch: $SLUG.php=$VERSION readme.txt Stable tag=$STABLE" >&2
	exit 1
fi
if grep -q "GITHUB_REPO_PLACEHOLDER" "$ROOT/readme.txt"; then
	echo "readme.txt still contains the placeholder GitHub URL (GITHUB_REPO_PLACEHOLDER). Set the real repository URL first." >&2
	exit 1
fi
if [ -n "$(git -C "$ROOT" status --porcelain -- . ':!composer.lock')" ]; then
	echo "Working tree has uncommitted changes. Commit first." >&2
	exit 1
fi

if [ -d "$SVN_DIR/.svn" ]; then
	# Start from the server state: drop what an earlier (dry) run prepared but did not commit.
	svn revert -q -R "$SVN_DIR"
	svn status --no-ignore "$SVN_DIR" | awk '/^[?I]/ {sub(/^[?I] +/, ""); print}' | while IFS= read -r p; do rm -rf "$p"; done
	svn update -q "$SVN_DIR"
else
	svn checkout -q --depth immediates "$SVN_URL" "$SVN_DIR"
	svn update -q --set-depth infinity "$SVN_DIR/trunk" "$SVN_DIR/assets"
fi
svn update -q --set-depth immediates "$SVN_DIR/tags"

if [ "$README_ONLY" -eq 1 ]; then
	if [ ! -d "$SVN_DIR/tags/$VERSION" ]; then
		echo "tags/$VERSION does not exist on WordPress.org yet. Release it first (run without --readme)." >&2
		exit 1
	fi
	svn update -q --set-depth infinity "$SVN_DIR/tags/$VERSION"
	cp "$ROOT/readme.txt" "$SVN_DIR/trunk/readme.txt"
	cp "$ROOT/readme.txt" "$SVN_DIR/tags/$VERSION/readme.txt"
	cd "$SVN_DIR"
	if [ -z "$(svn status trunk/readme.txt "tags/$VERSION/readme.txt")" ]; then
		echo "readme.txt is already up to date on WordPress.org."
		exit 0
	fi
	svn diff "tags/$VERSION/readme.txt"
	# The tag is the released $VERSION: anything beyond the header fields belongs in a new version.
	OTHER="$(svn diff "tags/$VERSION/readme.txt" | grep -E '^[-+]' | grep -vE '^(\+\+\+|---) ' \
		| grep -vE '^[-+](Tested up to|Requires at least|Requires PHP):' || true)"
	if [ -n "$OTHER" ]; then
		echo "" >&2
		echo "Warning: the readme of tags/$VERSION changes beyond the header fields (shown above)." >&2
		echo "If these lines describe unreleased changes, bump the version instead of using --readme." >&2
	fi
	svn status trunk/readme.txt "tags/$VERSION/readme.txt"
	if [ "$COMMIT" -eq 1 ]; then
		svn_commit "Update readme.txt for $VERSION"
		echo "Updated readme.txt of trunk and tags/$VERSION: https://wordpress.org/plugins/$SLUG/"
	else
		echo "Dry run. Review the diff above, then run: bin/deploy-wporg.sh --readme --commit"
	fi
	exit 0
fi

if [ -d "$SVN_DIR/tags/$VERSION" ]; then
	echo "tags/$VERSION already exists on WordPress.org. Bump the version." >&2
	exit 1
fi

# trunk = distribution files (same exclusions as the ZIP).
EXCLUDES=()
while IFS= read -r line || [ -n "$line" ]; do
	line="${line%%#*}"; line="$(echo "$line" | xargs)"
	[ -z "$line" ] && continue
	EXCLUDES+=("--exclude=$line")
done < "$ROOT/.distignore"
rsync -a --delete --exclude=.svn --exclude=/.wordpress-org "${EXCLUDES[@]}" "$ROOT/" "$SVN_DIR/trunk/"

if [ -d "$ROOT/.wordpress-org" ]; then
	rsync -a --delete --exclude=.svn "$ROOT/.wordpress-org/" "$SVN_DIR/assets/"
fi

cd "$SVN_DIR"
svn status | awk '/^!/ {print $2}' | while IFS= read -r p; do svn rm -q "$p"; done
svn add -q --force trunk assets
svn copy -q trunk "tags/$VERSION"
for f in assets/*.png assets/*.jpg; do
	[ -e "$f" ] || continue
	case "$f" in *.png) t=image/png ;; *) t=image/jpeg ;; esac
	svn propset -q svn:mime-type "$t" "$f"
done

svn status
if [ "$COMMIT" -eq 1 ]; then
	svn_commit "Release $VERSION"
	echo "Released $VERSION: https://wordpress.org/plugins/$SLUG/"
else
	echo "Dry run. Review the changes above, then run: bin/deploy-wporg.sh --commit"
fi

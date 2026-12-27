#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
# SPDX-License-Identifier: GPL-3.0-or-later
set -euo pipefail

root=$(cd "$(dirname "$0")/../.." && pwd)
fixture=$(mktemp -d)
trap 'rm -rf "$fixture"' EXIT
git init -q "$fixture"
cd "$fixture"
mkdir hooks
git config core.hooksPath "$fixture/hooks"
git config user.name HookTest
git config user.email hook-test@example.invalid
git config commit.gpgsign false
git commit --allow-empty -qsm base
base=$(git rev-parse HEAD)

git checkout -qb incoming
printf '<?php function broken(\n' > 'incoming file.php'
printf '<?php echo 1; \n' > '1:valid.php'
git add -- 'incoming file.php' '1:valid.php'
git commit -qsm incoming
git checkout -qb local "$base"
git commit --allow-empty -qsm local
git merge --no-commit --no-ff incoming >/dev/null 2>&1
staged=$(git write-tree)
printf '<?php echo 2;\n' > 'incoming file.php'
if bash "$root/.githooks/pre-commit-checks" > failure.log 2>&1; then
	echo 'Accepted invalid PHP from the incoming parent' >&2
	exit 1
fi
grep -Fq 'PHP syntax failed on 8.1: incoming file.php' failure.log
test "$(git write-tree)" = "$staged"
grep -Fxq '<?php echo 2;' 'incoming file.php'

git add -- 'incoming file.php'
printf '<?php function broken(\n' > 'incoming file.php'
bash "$root/.githooks/pre-commit-checks"
grep -Fxq '<?php function broken(' 'incoming file.php'
printf 'Incoming PHP was linted from the index and inherited whitespace was preserved.\n'

git restore --worktree -- "incoming file.php"
git merge --abort
# A clean automatic merge calls pre-merge-commit, without a separate git commit.
cp -R "$root/.githooks" .githooks
git config core.hooksPath .githooks
before=$(git rev-parse HEAD)
if git merge --signoff --no-ff -m 'test: merge incoming PHP' incoming > auto.log 2>&1; then
	echo 'Automatic merge accepted malformed incoming PHP' >&2
	exit 1
fi
grep -Fq 'PHP syntax failed on 8.1: incoming file.php' auto.log || { cat auto.log; exit 1; }
test "$(git rev-parse HEAD)" = "$before"
git merge --abort
git config core.hooksPath hooks
git checkout -q incoming
printf '<?php echo 3; \n' > 'incoming file.php'
git add -- 'incoming file.php'
git commit -qsm 'test: repair the incoming PHP'
git checkout -q local
git config core.hooksPath .githooks
git merge --signoff --no-ff -m 'test: merge valid PHP' incoming > auto.log 2>&1 || { cat auto.log; exit 1; }
test "$(git rev-parse HEAD^2)" = "$(git rev-parse incoming)"
echo 'Automatic merges reject invalid syntax and accept valid inherited PHP.'

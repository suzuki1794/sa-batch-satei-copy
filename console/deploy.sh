#!/bin/bash

ROOT_DIR="/var/www/bs"
EXCLUDES="/var/www/bs/config/deploy.excludes"
LOG="/var/www/bs/storage/log/deploy/deploy.$(date +%Y%m%d-%H%M%S).log"

set -e

echo "🐤🐤🐤新バッチ査定🐤🐤🐤デプロイツール"

if [ -z $1 ]; then
	echo "usage: deploy.sh [SSHホスト名]"
	exit
fi

cd $ROOT_DIR

#OPTIONS="aOhi"
OPTIONS="aOhic --delete"

# dry run
# (sed ～: タイムスタンプだけ更新されるファイルは非表示に)
echo -e '[\e[30;42mrsync\e[m] ----------------------------------------'
rsync -$OPTIONS --dry-run --exclude-from=$EXCLUDES $ROOT_DIR/ $1:$ROOT_DIR | sed '/^\.f\.\.t\.\.\.\.\.\./d'
echo -e '---------------------------------------- [\e[30;42m/rsync\e[m]'

CURRENT_BRANCH=`git branch --show-current`
echo -en "現在のブランチは\e[30;44m$CURRENT_BRANCH\e[mです。実行しますか？ ([N]/y): "; read YN
if [ "${YN}" = "y" ] || [ "${YN}" = "Y" ]; then
	# run
	echo -e '[\e[30;43mrsync\e[m] ----------------------------------------'
	rsync -$OPTIONS -v --exclude-from=$EXCLUDES $ROOT_DIR/ $1:$ROOT_DIR | sed '/^\.f\.\.t\.\.\.\.\.\./d' 2>&1 | tee $LOG
	echo -e '---------------------------------------- [\e[30;43m/rsync\e[m]'
	# purge template cache
#	ssh $1 curl -ks https://localhost/api/manage/purge_template_cache
else
	echo "中断しました"
fi

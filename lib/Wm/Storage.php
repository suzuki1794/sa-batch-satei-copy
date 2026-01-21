<?php
/*
ストレージ
*/
namespace Wm;

use Wm\Exception;

class Storage {

	/**
	 * 再帰的にディレクトリ作成＆パーミッション適用
	 * ▼このメソッドが必要な理由
	 * ・mkdirのrecursiveオプションではパーミッションは再帰的に行われない (末尾のディレクトリのみ適用)
	 * ・そもそもumaskの影響を受けるので結局chmodが必要 (umaskを一時的に変更する方法はマルチスレッド環境では非推奨)
	 */
	public static function makeDir(string $path, int $mode = 0o777): void {
		if (\is_dir($path) && \is_writable($path)) { // 既存なら何もしない (既存な場合が多数なのでまず確認)
			return;
		}
		$paths = []; // 作成とパーミッション設定が必要なディレクトリのリスト
		$_path = \rtrim($path, '/');
		while (true) { // 下位のディレクトリからチェックしていく
			if (\is_file($_path)) { // 同名ファイルが既存の場合は例外
				throw (new Exception('同名ファイルが存在するためディレクトリ作成不可'))->addDetail('path', [$path, $_path]);
			}
			if (\is_dir($_path) && \is_writable($_path)) { // ディレクトリが既存なら抜ける
				break;
			}
			$paths[] = $_path;
			$pos = \strrpos($_path, '/', -1); // (第3引数が負のほうが右から探すので速い)
			if ($pos === 0 || $pos === false) { // 探査し終わったら抜ける
				break;
			}
			$_path = \substr($_path, 0, $pos);
		}
		$paths = \array_reverse($paths);
		// ディレクトリ作成＆パーミッション適用
		foreach ($paths as $_path) {
			if (!\file_exists($_path)) {
				\mkdir($_path);
			}
			\chmod($_path, $mode);
		}
	}

	/**
	 * 一定時間経過した(一時)ファイルの削除
	 * @param string $path 対象ディレクトリ (絶対パス)
	 * @param int $mins 経過分数
	 * @param bool $recursive 下位ディレクトリも対象にするか
	 * @param string $pattern 削除対象とするファイル名の正規表現(preg_match)
	 * @param bool $only_0666 パーミッションが0666のファイルのみを対象とするか
	 * @return int 削除したファイル数
	 */
	public static function cleanupTempFile(string $path, int $mins = 360, bool $recursive = false, ?string $pattern = null, bool $only_0666 = true): int|false {
		if (!\str_starts_with($path, STORAGE_ROOT)) { // STORAGE_ROOT配下以外での使用は禁止
			return false;
		}
		$num = 0;
		$limit_time = \time() - (int)$mins * 60;
		foreach (new \DirectoryIterator($path) as $fileinfo) {
			if ($fileinfo->isFile()) {
				if ($pattern !== null && !\preg_match($pattern, $fileinfo->getFilename())) { // ファイル名のパターンが指定されている場合は一致しないファイルをスキップ
					continue;
				}
				if ($fileinfo->getMTime() < $limit_time && (!$only_0666 || $fileinfo->getPerms() === 33206)) { // (33206 = 0100666(≒0666))
					\unlink($fileinfo->getPathname()) && $num++;
				}
			} elseif ($recursive && !$fileinfo->isDot() && $fileinfo->isDir()) {
				$num += self::cleanupTempFile($fileinfo->getPathname(), $mins, $recursive, $only_0666);
			}
		}
		return $num;
	}

}

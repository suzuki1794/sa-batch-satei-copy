<?php
/*
キャッシュファイル操作
*/
namespace Wm;

class FileCache extends File {

	protected const CACHE_TIME = 10; // 有効期限のデフォルト

	protected int $cache_time; // キャッシュの有効期限 (単位:分)

	// コンストラクタ
	public function __construct(string $file_path, int $cache_time = self::CACHE_TIME) {
		parent::__construct($file_path, \LOCK_EX);
		$this->cache_time = $cache_time;
	}

	// キャッシュ内容を取得 (期限切れやファイルが無い場合はfalse)
	public function getCache() {
		return $this->isValid() ? $this->read() : false; // 有効期限内ならキャッシュファイルを読み込んで返す
	}

	// キャッシュファイルが存在し且つ有効期限内か
	public function isValid(?int $cache_time = null): bool {
		return \is_file($this->file_path) && \filemtime($this->file_path) >= \time() - ($cache_time ?? $this->cache_time) * 60;
	}

	// キャッシュの有効期限をセット
	public function setCacheTime(int $cache_time): self {
		$this->cache_time = $cache_time;
		return $this;
	}

}

<?php
/*
キャッシュ
*/
namespace Wm;

abstract class Cache {

	protected string $namespace = '';
	protected int $expire = 60; // キャッシュの有効期限 (単位:分)

	public function __construct(?array $settings = null) {
		if (isset($settings['namespace'])) {
			$this->namespace = (string)$settings['namespace'];
		}
		if (isset($settings['expire'])) {
			$this->setExpire($settings['expire']);
		}
	}

	// キャッシュの有効期限をセット (単位:分)
	public function setExpire(int $expire): self {
		$this->expire = $expire;
		return $this;
	}

	// キャッシュ内容を取得 (期限切れやキャッシュが無い場合はfalse)
	abstract public function get(string $key): mixed;
	// キャッシュ内容を複数取得 (期限切れやキャッシュが無い場合はfalse)
	abstract public function gets(array $keys, bool $with_key = false): mixed;
	// キャッシュ内容を取得 (期限切れの場合でもキャッシュの内容をそのまま返す)
	abstract public function read(string $key): mixed;
	// キャッシュ内容を保存
	abstract public function set(string $key, mixed $value, ?int $expire = null): self;
	// キャッシュ内容を複数保存
	abstract public function sets(array $vars, ?int $expire = null): self;
	// キャッシュが存在し且つ有効期限内か
	abstract public function isValid(string $key): bool;
	// キャッシュの削除
	abstract public function purge(string $key): self;

}

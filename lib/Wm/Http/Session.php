<?php
/*
セッション変数
*/
namespace Wm\Http;

class Session implements \ArrayAccess {

	public const string DEFAULT_NAMESPACE = '@globals';

	protected static bool $in_session = false;
	protected static array $instances = []; // namespace毎に生成される自身のインスタンス
	protected string $namespace;

	// コンストラクタ (protected: new禁止)
	protected function __construct(string $namespace) {
		$this->namespace = $namespace;
	}

	// インスタンス生成＆取得
	public static function getInstance(string $namespace = ''): self {
		$namespace = \strlen($namespace) ? $namespace : static::DEFAULT_NAMESPACE;
		if (!\array_key_exists($namespace, self::$instances)) {
			self::$instances[$namespace] = new static($namespace);
		}
		static::$in_session = static::inSession();
		return self::$instances[$namespace];
	}

	// セッション変数のリファレンスを取得
	// インスタンスレス且つ$_SESSIONライクに利用する場合はこちらを使用
	// 呼び出し元でも"= &"で代入する必要があることに注意(PHPの仕様)
	public static function &getReference(string $namespace = ''): array {
		static::$in_session === true || static::start();
		$namespace = \strlen($namespace) ? $namespace : static::DEFAULT_NAMESPACE;
		if (!isset($_SESSION[$namespace]) || !\is_array($_SESSION[$namespace])) {
			$_SESSION[$namespace] = [];
		}
		return $_SESSION[$namespace];
	}

	// セッション開始 (開始されていない場合のみ)
	public static function start(): bool {
		if (static::$in_session !== true) {
			if (\session_start() === false) {
				return false;
			}
		}
		static::$in_session = true;
		return true;
	}

	// セッション終了
	public static function commit(): bool {
		if (static::inSession() === true) {
			if (\session_write_close() !== false) {
				static::$in_session = false;
				return true;
			}
		}
		return false;
	}

	// セッションが開始されているか
	public static function inSession(): bool {
		return \session_status() === \PHP_SESSION_ACTIVE;
	}

	// セッションID変更
	public static function regenerate(bool $delete_old_session = true): bool {
		return \session_regenerate_id($delete_old_session);
	}

	// セッション変数(namespace)削除
	public static function destroy(string $namespace = ''): void {
		$namespace = \strlen($namespace) ? $namespace : static::DEFAULT_NAMESPACE;
		unset($_SESSION[$namespace]);
	}

	// セッション変数取得 (リファレンス)
	// (ArrayAccessでは複数階層を指定した参照以外の操作ができないので、$_SESSIONを直接操作できるようにリファレンスを返す)
	// 呼び出し元でも"= &"で代入する必要があることに注意(PHPの仕様)
	public function &ref(): mixed {
		static::$in_session === true || static::start();
		if (!isset($_SESSION[$this->namespace]) || !\is_array($_SESSION[$this->namespace])) {
			$_SESSION[$this->namespace] = [];
		}
		return $_SESSION[$this->namespace];
	}

	// セッション変数取得
	public function get(?string $id = null): mixed {
		static::$in_session === true || static::start();
		return $id === null ? ($_SESSION[$this->namespace] ?? []) : ($_SESSION[$this->namespace][$id] ?? null);
	}

	// セッション変数セット
	public function set(string|array $arg1, mixed $arg2 = null): self {
		static::$in_session === true || static::start();
		if (\is_array($arg1)) {
			if ($arg2 === true || !isset($_SESSION[$this->namespace]) || !\is_array($_SESSION[$this->namespace])) {
				$_SESSION[$this->namespace] = $arg1; // 全体を書き換え
			} else {
				$_SESSION[$this->namespace] = \array_replace_recursive($_SESSION[$this->namespace], $arg1);
			}
		} else {
			$_SESSION[$this->namespace][$arg1] = $arg2;
		}
		return $this;
	}

	// セッション変数存在確認
	public function has(?string $id = null): bool {
		static::$in_session === true || static::start();
		if ($id === null) {
			return !empty($_SESSION[$this->namespace]);
		}
		return !empty($_SESSION[$this->namespace]) && \array_key_exists($id, $_SESSION[$this->namespace]);
	}

	// セッション変数削除
	public function unset(?string $id = null): self {
		static::$in_session === true || static::start();
		if ($id === null) {
			unset($_SESSION[$this->namespace]);
		} else {
			unset($_SESSION[$this->namespace][$id]);
		}
		return $this;
	}

	// for ArrayAccess
	public function offsetSet($name, $vars): void {
		$this->set($name, $vars);
	}
	public function offsetGet($name): mixed {
		return $this->get($name);
	}
	public function offsetUnset($name): void {
		$this->unset($name);
	}
	public function offsetExists($name): bool {
		return !empty($_SESSION[$this->namespace]) && \array_key_exists($name, $_SESSION[$this->namespace]) && $_SESSION[$this->namespace][$name] !== null;
	}

}

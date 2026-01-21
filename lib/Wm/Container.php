<?php
/*
コンテナ
*/
namespace Wm;

class Container implements \ArrayAccess {

	protected array $services = []; // 各サービス
	protected array $types = []; // 各サービスの型制限
	protected array $protected = []; // 各サービスの上書き禁止状態 (値に関係なくレコードがあれば上書き禁止)

	// コンストラクタ
	public function __construct(?array $services = null) {
		if ($services !== null) {
			foreach ($services as $key => $val) {
				$this->set($key, $val);
			}
		}
	}

	// サービス取得
	// (サービスの有無はチェックせずPHPの例外処理に任せる)
	public function get(string $id, mixed ...$args): mixed {
		if ($this->services[$id]->is_share) { // 共有モードの場合
			if ($this->services[$id]->closure !== null && !$this->hasInstance($id)) { // closureでインスタンス化が未だなら
				$this->services[$id]->instance = $this->factory($id, ...$args); // インスタンス化して保存
			}
			return $this->services[$id]->instance;
		}
		return $this->factory($id, ...$args);
	}

	// インスタンス生成
	public function factory(string $id, mixed ...$args): mixed {
		return $this->validateType($id, ($this->services[$id]->closure)($this, ...$args)); // インスタンス化して型チェック
	}

	// サービス登録
	public function set(string $id, mixed $value, bool $is_share = true, bool $protected = false): self {
		if ($this->has($id) && \array_key_exists($id, $this->protected)) { // 上書き禁止の場合
			throw new Exception('"'.$id.'"は上書き禁止です');
		}
		if ($value instanceof \Closure) {
			$closure = $value;
			$instance = null;
		} else { // Closure以外
			$this->validateType($id, $value); // 型チェック
			$closure = null;
			$instance = $value;
		}
		$this->services[$id] = (object)[
			'closure' => $closure, // インスタンス生成用のクロージャ
			'instance' => $instance, // 生成されたインスタンス
			'is_share' => $is_share, // インスタンス共有モード
		];
		$protected && $this->protected[$id] = true;
		return $this;
	}

	// 上書き禁止にする
	// (未登録のサービスも指定可)
	public function protect(string ...$ids): self {
		foreach ($ids as $id) {
			$this->protected[$id] = true;
		}
		return $this;
	}

	// 上書き禁止にする(複数)
	public function protects(array $ids): self {
		return $this->protect(...$ids);
	}

	// サービス削除
	public function unset(string $id): self {
		if ($this->has($id)) {
			unset($this->services[$id]);
		}
		return $this;
	}

	// サービスの型制限の設定
	public function setType(string $id, string $type): self {
		$this->types[$id] = $type;
		return $this;
	}

	// サービスの型制限の設定(複数)
	public function setTypes(array $types): self {
		$this->types = \array_replace($this->types, $types);
		return $this;
	}

	// 型チェック
	protected function validateType(string $id, mixed $instance): mixed {
		if ($instance !== null && isset($this->types[$id]) && !($instance instanceof $this->types[$id])) { // 型制限がある場合は型をチェック、ただしnullは許可
			throw new Exception('"'.$id.'"に"'.$this->types[$id].'"以外のインスタンスが指定されました');
		}
		return $instance;
	}

	// サービスが登録されているか
	public function has(string $id): bool {
		return isset($this->services[$id]);
	}

	// インスタンス生成済みか
	public function hasInstance(string $id): bool {
		return isset($this->services[$id]->instance);
	}

	// サービス(インスタンス)の実行
	public function __call(string $name, array $args): mixed {
		return $this->get($name)(...$args);
	}

	// for ArrayAccess
	public function offsetExists(mixed $offset): bool {
		return $this->has($offset);
	}
	public function offsetGet(mixed $offset): mixed {
		return $this->get($offset);
	}
	public function offsetSet(mixed $offset, mixed $value): void {
		$this->set($offset, $value);
	}
	public function offsetUnset(mixed $offset): void {
		$this->unset($offset);
	}

	// for object access
	public function __isset(string $name): bool {
		return $this->has($name);
	}
	public function __get(string $name): mixed {
		return $this->get($name);
	}
	public function __set(string $name, mixed $value): void {
		$this->set($name, $value);
	}
	public function __unset(string $name): void {
		$this->unset($name);
	}

}

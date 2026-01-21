<?php
/*
通知
*/
namespace Wm;

use Wm\Http\Session;

class Notice {

	// 種別(数値)
	final public const int INFO = 1;
	final public const int SUCCESS = 2;
	final public const int WARNING = 3;
	final public const int ERROR = 4;

	// 種別コード(文字列)
	public const array CODE = [
		self::INFO => 'info', 
		self::SUCCESS => 'success', 
		self::WARNING => 'warning', 
		self::ERROR => 'error', 
	];

	public const string DEFAULT_NAMESPACE = Session::DEFAULT_NAMESPACE;

	protected Session $session;
	protected string $session_key = '@notices';

	// コンストラクタ
	public function __construct(?string $namespace = null, ?string $session_key = null) {
		$this->session = Session::getInstance($namespace ?? static::DEFAULT_NAMESPACE);
		$session_key !== null && $this->session_key = $session_key;
	}

	// 全ての通知を取得
	public function get(): array {
		$values = $this->session->get($this->session_key);
		return \is_array($values) ? $values : [];
	}

	// 通知の有無
	public function has(): bool {
		$values = $this->get();
		return !empty($values);
	}

	// 通知の追加
	public function add(string $notice, ?int $type = null): self {
		if ($type !== null && \array_key_exists($type, static::CODE)) {
			$var = ['message' => $notice, 'type' => static::CODE[$type]];
		} else {
			$var = ['message' => $notice];
		}
		$values = $this->get();
		$values[] = $var;
		$this->session->set($this->session_key, $values);
		return $this;
	}

	// 全ての通知の削除
	public function reset(): self {
		$this->session->unset($this->session_key);
		return $this;
	}

}

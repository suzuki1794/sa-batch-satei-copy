<?php
/*
例外
*/
namespace Wm;

class Exception extends \Exception {

	const E_NONE = 0;
	const E_DEBUG = 1;
	const E_INFO = 2;
	const E_NOTICE = 3;
	const E_WARNING = 4;
	const E_ERROR = 5;
	const E_LEVELS = [
		self::E_NONE => 'NONE',
		self::E_DEBUG => 'DEBUG',
		self::E_INFO => 'INFO',
		self::E_NOTICE => 'NOTICE',
		self::E_WARNING => 'WARNING',
		self::E_ERROR => 'ERROR',
	];

	protected ?array $detail_informations = null; // 詳細情報
	protected int $response_status_code = 500; // レスポンスで送信するHTTPステータスコード
	protected ?string $response_view_path = null; // レスポンスに使用するテンプレートのパス
	protected int $e_level = self::E_ERROR; // レベル

	// コード上書
	public function setCode(int $code): self {
		$this->code = $code;
		return $this;
	}

	// メッセージ上書
	public function setMessage(string $message): self {
		$this->message = $message;
		return $this;
	}

	// ファイル上書
	public function setFile(string $file): self {
		$this->file = $file;
		return $this;
	}

	// 行上書
	public function setLine(int $line): self {
		$this->line = $line;
		return $this;
	}

	// 詳細情報取得
	public function getDetails(): ?array {
		return $this->detail_informations;
	}

	// 詳細情報セット
	public function setDetails(?array $detail): self {
		$this->detail_informations = $detail;
		return $this;
	}

	// 詳細情報追加
	public function addDetail(string $key, mixed $val): self {
		if ($this->detail_informations === null) {
			$this->detail_informations = [$key => $val];
		} else {
			$this->detail_informations[$key] = $val;
		}
		return $this;
	}

	// HTTPステータスコード取得
	public function getStatusCode(): int {
		return $this->response_status_code;
	}

	// HTTPステータスコードセット
	public function setStatusCode(int $status_code): self {
		$this->response_status_code = $status_code;
		return $this;
	}

	// テンプレート取得
	public function getViewPath(): ?string {
		return $this->response_view_path;
	}

	// テンプレートセット
	public function setViewPath(?string $view_path): self {
		$this->response_view_path = $view_path;
		return $this;
	}

	// レベル取得
	public function getLevel(): int {
		return $this->e_level;
	}

	// レベルセット
	public function setLevel(int $level): self {
		$this->e_level = $level;
		return $this;
	}

}

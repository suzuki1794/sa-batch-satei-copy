<?php
/*
HTTPレスポンス
※PHPとHTTPサーバが自動的に送出するヘッダは管理しない
*/
namespace Wm\Http;

use const Wm\SITE_TOP;
use const Wm\APP_ENC;
use Wm\Exception;

class Response {

	final public const int TYPE_HTML = 0;
	final public const int TYPE_JSON = 1;
//	final public const int TYPE_CSV = 2; // (未実装)
	final public const array HTTP_CODES = [
		100 => 'Continue',
		101 => 'Switching Protocols',
		200 => 'OK',
		201 => 'Created',
		202 => 'Accepted',
		203 => 'Non-Authoritative Information',
		204 => 'No Content',
		205 => 'Reset Content',
		206 => 'Partial Content',
		300 => 'Multiple Choices',
		301 => 'Moved Permanently',
		302 => 'Found',
		303 => 'See Other',
		304 => 'Not Modified',
		305 => 'Use Proxy',
		307 => 'Temporary Redirect',
		400 => 'Bad Request',
		401 => 'Unauthorized',
		402 => 'Payment Required',
		403 => 'Forbidden',
		404 => 'Not Found',
		405 => 'Method Not Allowed',
		406 => 'Not Acceptable',
		407 => 'Proxy Authentication Required',
		408 => 'Request Timeout',
		409 => 'Conflict',
		410 => 'Gone',
		411 => 'Length Required',
		412 => 'Precondition Failed',
		413 => 'Request Entity Too Large',
		414 => 'Request-URI Too Long',
		415 => 'Unsupported Media Type',
		416 => 'Requested Range Not Satisfiable',
		417 => 'Expectation Failed',
		418 => 'I\'m a teapot',
		500 => 'Internal Server Error',
		501 => 'Not Implemented',
		502 => 'Bad Gateway',
		503 => 'Service Unavailable',
		504 => 'Gateway Timeout',
		505 => 'HTTP Version Not Supported',
	];
	final public const int STORAGE_TYPE_STRING = 1;
	final public const int STORAGE_TYPE_FILE = 2;
	public const int STRING_BUFFER_LIMIT = 3145728; // このサイズを超えたらSTORAGE_TYPE_FILEに切り替える (単位: Byte)

	protected array $attributes = []; // 汎用属性 (アプリが自由に使える共有の入れ物)
	// header
	protected int $status_code = 200; // HTTPレスポンスステータスコード
	protected array $headers = [];
	protected array $cookies = [];
	protected bool $sent = false; // header送出済みか
	protected int $content_type = self::TYPE_HTML;
	// body
	protected int $storage_type = self::STORAGE_TYPE_STRING;
	protected string $body = '';
	protected ?array $data = null;
	protected $fhdl; // (resource)

	// コンストラクタ
	public function __construct(int $status_code = 200) {
		$this->status($status_code);
	}

	// HTTPレスポンスを返す
	public function send(?int $status_code = null): self {
		// cookie
		foreach ($this->cookies as $key => $val) {
			\setcookie($key, $val['value'], $val['options']);
		}
		// header
		if ($this->content_type === self::TYPE_JSON) { // jsonの場合
			$this->header('Content-Type', 'application/json; charset='.APP_ENC);
			$this->header('Cache-Control', 'no-store');
			$this->header('Pragma', 'no-cache');
		}
		$this->sendHeader($status_code);
		// body
		if ($this->content_type === self::TYPE_JSON) { // jsonの場合
			echo \json_encode($this->data(), \JSON_BIGINT_AS_STRING | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
		} else { // その他(html)の場合
			echo $this->body();
		}
		return $this;
	}

	// コンテンツ種別取得＆設定
	public function type(?int $type = null): int|self {
		if ($type === null) {
			return $this->content_type;
		}
		$this->content_type = $type;
		return $this;
	}

	// body書込 (追記)
	public function write(string $str): self {
		if ($this->storage_type === self::STORAGE_TYPE_FILE) {
			\fwrite($this->fhdl, $str);
		} else { // STORAGE_TYPE_STRING
			$this->body .= $str;
			if (\strlen($this->body) > static::STRING_BUFFER_LIMIT) { // 特定バイト数を超えたら
				// STORAGE_TYPE_FILEに切り替え
				$this->fhdl = \fopen('php://temp', 'a+');
				\fwrite($this->fhdl, $this->body);
				$this->body = '';
				$this->storage_type = self::STORAGE_TYPE_FILE;
			}
		}
		return $this;
	}

	// body書込 (writeのエイリアス)
	public function __invoke(string $str): self {
		return $this->write($str);
	}

	// body取得 or 書込 (上書)
	public function body(?string $str = null): string|false|self {
		if ($str === null) { // 指定がない場合は取得
			if ($this->storage_type === self::STORAGE_TYPE_FILE) {
				\rewind($this->fhdl); // ファイルポインタを先頭に戻す
				return \stream_get_contents($this->fhdl); // ファイルを読み込んで返す
			}
			return $this->body; // STORAGE_TYPE_STRINGの場合は文字列をそのまま返す
		}
		// 初期化してから書込 (上書き)
		return $this->clear()->write($str);
	}

	// データ取得 or 書込
	public function data(?array $data = null): array|null|self {
		if ($data === null) { // 指定がない場合は取得
			return $this->data;
		}
		// データをセット
		$this->data = $data;
		return $this;
	}

	// body初期化
	public function clear(): self {
		if ($this->storage_type === self::STORAGE_TYPE_FILE) {
			\ftruncate($this->fhdl, 0);
		} else { // STORAGE_TYPE_STRING
			$this->body = '';
		}
		return $this;
	}

	// HTTPステータス設定 or 取得
	public function status(?int $status_code = null): int|self {
		if ($status_code === null) {
			return $this->status_code;
		}
		$this->status_code = $status_code;
		return $this;
	}

	// リダイレクト
	public function redirect(string $location, int $status_code = 302): void {
		while (\ob_get_level()) { \ob_end_clean(); } // 全階層のバッファをクリア
		$this->clearHeader()->header('Location', $location);
		$this->send($status_code);
		exit();
	}

	// header送出
	public function sendHeader(?int $status_code = null): self {
		if ($status_code === null) {
			$status_code = $this->status_code;
		}
		\http_response_code($status_code);
		foreach ($this->headers as $key => $val) {
			\header($key.': '.$val);
		}
		$this->sent = true;
		return $this;
	}

	// header送出済みか (バッファへの送信も含む)
	public function sentHeader(): bool {
		return $this->sent;
	}

/* とりあえず使わないので後回し
	// 送出したheaderの取り消し
	public function cancelHeader(): self {
		\header_remove(); // TODO: Set-Cookieも削除されるのでforeachで回してSet-Cookie以外だけ消したほうが良さそう
		$this->sent = false;
		return $this;
	}
	// header送出済みか (実際にHTTPサーバもしくはクライアントに送信されたかどうか)
	public function sentHeader2client(): bool {
		return \headers_sent();
	}
*/

	// header登録 or 取得
	public function header(string $name, ?string $value = null): string|null|self {
		if ($value === null) { // 指定がない場合は取得
			return $this->hasHeader($name) ? $this->headers[$name] : null;
		}
		// 登録
		if (!\preg_match('/\A[a-zA-Z0-9_\-]+\z/', $name)) {
			throw new Exception('ヘッダ名に使えない文字が含まれています');
		}
		$this->headers[$name] = $value;
		return $this;
	}

	// headerがあるかどうか調べる
	public function hasHeader(string $name): bool {
		return isset($this->headers[$name]);
	}

	// header削除
	public function unsetHeader(string $name): self {
		if ($this->hasHeader($name)) {
			unset($this->headers[$name]);
		}
		return $this;
	}

	// headerを初期化する
	public function clearHeader(): self {
		$this->headers = [];
		return $this;
	}

	// cookieセット (既存の場合は上書き)
	public function setCookie(string $name, string $value, ?array $options = null): self {
		$this->cookies[$name] = [
			'value' => $value, 
			'options' => [
				'expires' => empty($options['expires']) ? 0 : \time() + (int)($options['expires'] * 86400), // 現在のタイムスタンプを加算してセット (単位:日)(intでcastしてるので実数指定も可)
				'path' => $options['path'] ?? SITE_TOP, // null(デフォルト)の場合はサイトのトップ、''の場合はそのまま(カレントディレクトリ)とする
				'domain' => $options['domain'] ?? '', 
				'secure' => $options['secure'] ?? true, 
				'httponly' => $options['httponly'] ?? true, 
				'samesite' => $options['samesite'] ?? 'Lax', 
			], 
		];
		return $this;
	}

	// cookie削除 (送信前のcookieを削除)
	public function unsetCookie(string $name): self {
		unset($this->cookies[$name]);
		return $this;
	}

	// 削除用cookieセット (クライアントから削除するためのcookieをセット)
	public function deleteCookie(string $name, ?array $options = null): self {
		$options['expires'] = -1; // (valueが空文字だとPHPが勝手にexpiresを過去時間に書き換えて送信するので何でもOK)
		return $this->setCookie($name, '', $options);
	}

	// デストラクタ
	public function __destruct() {
		if (\is_resource($this->fhdl)) { // ファイルが開かれていた場合
			\fclose($this->fhdl); // ファイルをクローズ
		}
	}

	// 汎用属性取得
	public function getAttribute(string $id): mixed {
		return \array_key_exists($id, $this->attributes) ? $this->attributes[$id] : null;
	}

	// 汎用属性登録
	public function setAttribute(string $id, mixed $value): self {
		$this->attributes[$id] = $value;
		return $this;
	}

	// 汎用属性存在確認
	public function hasAttribute(string $id): bool {
		return \array_key_exists($id, $this->attributes);
	}

}

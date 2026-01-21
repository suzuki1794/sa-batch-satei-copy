<?php
/*
HTTPリクエスト
*/
namespace Wm\Http;

use const Wm\SITE_FQDN;
use const Wm\SITE_TOP;
use const Wm\APP_ENC;
use Wm\Exception;
use Wm\Http\Url;
use function Wm\is_empty;

class Request {

	const int DEFAULT_FLAGS = 0; // cleanメソッドのオプションのデフォルト値
	const array|string DETECT_ENCODING_ORDER = ['ASCII', 'JIS', 'UTF-8', 'eucJP-win', 'EUC-JP', 'SJIS-win', 'SJIS']; // mb_detect_encodingの第2引数に使用する値
	// cleanメソッドのオプション (bitフラグ)
	final public const int MULTI_LINE = 1; // 複数行を許可
	final public const int CONVERT_ENC = 2; // 文字コードを判定して変換

	protected ?array $headers;
	protected array $params = []; // URLパラメータ (URLパスによって与えられたパラメータ)
	protected array $attributes = []; // 汎用属性 (アプリが自由に使える共有の入れ物)
	protected Url $url; // REQUEST_URI由来のURL情報 (Urlクラスのインスタンス)
	protected array|null|false $json = null; // application/jsonで渡されたデータ (jsonメソッドの初回呼び出しにより生成される)

	// コンストラクタ
	public function __construct() {
		$this->parseRequestUrl();
	}

	/*
	リクエストされたURLの情報を取得して格納
	TODO: セキュリティ的にリクスのある文字はこの時点で削除する？
	※ REQUEST_URIは信用せずチェックする (↓理由)
		スキーム付き(GET https://～)でリクエストしてみたところ…、
			Nginx: パス以前の部分が削除されていた
			Apache: そのままhttps://～が入っていた
	※ HTTP_HOSTは使わずSITE_FQDNを利用する (↓理由)
		Hostヘッダを書き換えてリクエストしてみたところ…、
			Nginx: 偽装できた
			Apache: SERVER_NAMEと同じホスト名が入っていた
	※ #flagmentは無視 (↓理由)
		ヘッダのGET /～に#flagmentを含めてリクエストしてみたところ…、
			Nginx: REQUEST_URIにそのまま入っていた
			Apache: "400 Bad Request"が返ってきた
	※ パス部分はスラッシュで始まる前提
	*/
	protected function parseRequestUrl(): void {
		if (!isset($_SERVER['REQUEST_URI'][0])) { // REQUEST_URIが空または無し (rootの場合でもHTTPリクエストとして/は必要)
			throw new Exception('REQUEST_URIがセットされていません');
		}
		$url = $_SERVER['REQUEST_URI'];
		$scheme = \parse_url($url, \PHP_URL_SCHEME);
		if (!\strlen((string)$scheme)) { // スキームで始まっていない場合 (通常はこちら)
			// スキームを付与 (Wm\Http\Url内で使用しているparse_url関数で必要)
			$url = ($this->isHttps() ? 'https://' : 'http://').SITE_FQDN
				.($url[0] !== '/' ? '/'.$url : $url); // (先頭のスラッシュを保証)
		} else { // スキームから始まっている場合 (通常のブラウザからのアクセスなら基本無いはず)
			if ($scheme !== 'http' && $scheme !== 'https') { // httpとhttpsのみ許可
				throw new Exception('REQUEST_URIのschemeが不正です ['.$scheme.']');
			}
		}
		$this->url = new Url($url, ['root' => SITE_TOP]);
	}

	// REQUEST_URIを元にしたUrlクラスのインスタンスもしくは指定されたURL構成要素を返す
	public function url(?string $name = null): Url|string|null {
		return $name === null ? $this->url : $this->url->$name;
	}

	// GET取得
	public function get(?string $id = null, int $flags = self::DEFAULT_FLAGS): array|string|null {
		if ($id === null) {
			$arr = [];
			foreach ($_GET as $key => $val) {
				$arr[$key] = $this->get($key, $flags);
			}
			return $arr;
		}
		return isset($_GET[$id]) ? static::clean($_GET[$id], $flags) : null;
	}

	// POST取得
	public function post(?string $id = null, int $flags = self::DEFAULT_FLAGS): array|string|null {
		if ($id === null) {
			$arr = [];
			foreach ($_POST as $key => $val) {
				$arr[$key] = $this->post($key, $flags);
			}
			return $arr;
		}
		return isset($_POST[$id]) ? static::clean($_POST[$id], $flags) : null;
	}

	// COOKIE取得
	public function cookie(?string $id, int $flags = self::DEFAULT_FLAGS): array|string|null {
		if ($id === null) {
			$arr = [];
			foreach ($_COOKIE as $key => $val) {
				$arr[$key] = $this->cookie($key, $flags);
			}
			return $arr;
		}
		return isset($_COOKIE[$id]) ? static::clean($_COOKIE[$id], $flags) : null;
	}

	// JSON取得
	public function json(?string $id = null, int $flags = self::DEFAULT_FLAGS): array|string|null {
		if ($this->json === null) {
			$json = \json_decode(\file_get_contents('php://input'), true);
			$this->json = \is_array($json) ? $json : false;
		}
		if ($this->json === false) {
			return false;
		}
		if ($id === null) {
			$arr = [];
			foreach ($this->json as $key => $val) {
				$arr[$key] = $this->json($key, $flags);
			}
			return $arr;
		}
		return isset($this->json[$id]) ? static::clean($this->json[$id], $flags) : null;
	}

	// 各種パラメータ取得 (優先度: URLパラメータ→POST→GET)
	public function input(string $id, int $flags = self::DEFAULT_FLAGS): ?string {
		// URLパラメータ
		$param = $this->getParam($id, $flags);
		if (!is_empty($param)) { // nullや空文字以外の値が入って入れば
			return $param;
		}
		// POST
		$post = $this->post($id, $flags);
		if (!is_empty($post)) {
			return $post;
		}
		// GET
		$get = $this->get($id, $flags);
		if (!is_empty($get)) {
			return $get;
		}
		return $param === null && $get === null && $post === null ? null : ''; // 全てが無い場合はnull、何れかに空文字が入っている場合は空文字を返す
	}

	// GETパラメータが指定されているか
	public function hasGet(string $id): bool {
		return \array_key_exists($id, $_GET);
	}

	// POSTパラメータが指定されているか
	public function hasPost(string $id): bool {
		return \array_key_exists($id, $_POST);
	}

	// 各種パラメータが指定されているか
	public function has(string $id): bool {
		return $this->hasGet($id) || $this->hasPost($id) || $this->hasParam($id); // 何れかあればtrue
	}

	// サニタイズ (JSON対応のためmixed)
	public static function clean(mixed $var, int $flags = self::DEFAULT_FLAGS): mixed {
		if (\is_array($var)) { // 配列の場合は個々に再帰
			$arr = [];
			foreach ($var as $key => $val) {
				$arr[$key] = static::clean($val, $flags);
			}
			return $arr;
		}
		if (!\is_string($var) && ($var === null || \is_int($var) || \is_float($var) || \is_bool($var))) { // (is_string: ロジック的には不要だけどstringな場合が多数なので先にチェックしてしまったほうが速い)
			return $var;
		}
		$string = \str_replace("\0", '', (string)$var); // NULL文字(\0)を削除
		// 改行
		if (!($flags & self::MULTI_LINE)) { // 改行文字が許可されていない場合
			$string = \preg_replace('/[\r\n\t]+/', ' ', $string); // 改行とTABをスペースに変換
		} else {
			$string = \preg_replace('/(\r\n|\r)/', "\n", $string); // 改行文字を統一
		}
		// マルチバイト関連
		if ($flags & self::CONVERT_ENC) {
			$src_enc = \mb_detect_encoding($string, self::DETECT_ENCODING_ORDER, true);
			if ($src_enc !== 'ASCII' && $src_enc !== APP_ENC) { // 文字コードが違っていたら
				$string = \mb_convert_encoding($string, APP_ENC, $src_enc); // 変換
			}
		}
		return \trim($string);
	}

	// URLパラメータ取得
	public function getParam(string $id, int $flags = self::DEFAULT_FLAGS): ?string {
		return \array_key_exists($id, $this->params) ? static::clean($this->params[$id], $flags) : null;
	}

	// 〃 (エイリアス)
	public function param(string $id, int $flags = self::DEFAULT_FLAGS): ?string {
		return $this->getParam($id, $flags);
	}

	// URLパラメータ登録
	public function setParam(array|string $arg1, mixed $arg2 = null): self {
		if (\is_array($arg1)) { // 配列の場合
			$this->params = \array_replace($this->params, $arg1); // パラメータ毎に上書き
		} elseif (\is_string($arg1)) {
			$this->params[$arg1] = $arg2;
		}
		return $this;
	}

	// URLパラメータの存在確認
	public function hasParam(string $id): bool {
		return \array_key_exists($id, $this->params);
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

	// アップロードされたファイルの情報を取得
	public function file(string $id, ?array $options = null): array|false|null {
		if (!isset($_FILES[$id]) || (int)$_FILES[$id]['size'] === 0 || $_FILES[$id]['error'] === \UPLOAD_ERR_NO_FILE) {
			return null; // ファイルなし
		}
		if (isset($options['check']) && $options['check'] === false) { // チェックしない指定の場合はそのまま返す
			return $_FILES[$id];
		}
		return $_FILES[$id]['error'] === \UPLOAD_ERR_OK && \is_uploaded_file($_FILES[$id]['tmp_name']) ? $_FILES[$id] : false;
	}

	// リモートホストのIPアドレスを取得 (IPv4)
	public static function getRemoteAddr(): ?string {
		$ip = isset($_SERVER['HTTP_X_FORWARDED_FOR']) ? \filter_var(\trim(\explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'], 2)[0] ?? ''), \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV4) : null; // HTTP_X_FORWARDED_FOR(の先頭のIP)を優先
		if (empty($ip) && isset($_SERVER['REMOTE_ADDR'])) { // HTTP_X_FORWARDED_FORから有効なIPを取得できなければREMOTE_ADDRを参照
			$ip = \filter_var($_SERVER['REMOTE_ADDR'], \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV4);
		}
		return !empty($ip) ? $ip : null; // (SQLでも使うので空文字やfalseの場合はnullを返す)
	}

	// ユーザエージェント(HTTP_USER_AGENT)を取得
	public static function getUserAgent(): ?string {
		return isset($_SERVER['HTTP_USER_AGENT']) ? static::clean($_SERVER['HTTP_USER_AGENT'], self::CONVERT_ENC) : null;
	}

	// 言語設定(最優先言語)を取得 (qを考慮しない簡易版)
	public static function getLang(): ?string {
		$lang = null;
		if (isset($_SERVER['HTTP_ACCEPT_LANGUAGE'])) {
			// qは無視して先頭の2バイトのみで判定
			if (\preg_match('/\A([a-zA-Z]{2})(\-[a-zA-Z]{2})?/', $_SERVER['HTTP_ACCEPT_LANGUAGE'], $m)) {
				$lang = $m[1]; // プライマリコードのみ(サブコード(利用地域)は無視)
			}
		}
		return $lang;
	}

	// ヘッダ情報取得
	public function header(?string $key = null): array|string|null {
		if (empty($this->headers)) { // 未取得なら取得
			$headers = \apache_request_headers();
			$this->headers = $headers === false ? null : $headers;
		}
		return $key !== null ? ($this->headers[$key] ?? null) : $this->headers;
	}

	// httpsかどうか
	function isHttps(): bool {
		return (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && \strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https') || (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
	}

	// POSTかどうか
	public function isPost(): bool {
		return isset($_SERVER['REQUEST_METHOD']) && \strtoupper($_SERVER['REQUEST_METHOD']) === 'POST';
	}

	// GETかどうか
	public function isGet(): bool {
		return isset($_SERVER['REQUEST_METHOD']) && \strtoupper($_SERVER['REQUEST_METHOD']) === 'GET';
	}

}

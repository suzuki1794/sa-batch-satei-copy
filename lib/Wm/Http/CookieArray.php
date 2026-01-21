<?php
/*
1つのCookieに複数の値を埋め込むための入れ物
*/
namespace Wm\Http;

use Wm\Container;
use function Wm\encrypt, Wm\decrypt;

class CookieArray implements \ArrayAccess {

	const string DEFAULT_KEY = 'data'; // デフォルトで使用するCookieのキー
	const int DEFAULT_EXPIRE = 365; // デフォルトの有効期間 (単位:日)（0の場合はブラウザ終了時に破棄）
	const int COMPRESS_SIZE = 192; // 圧縮する最小サイズ (単位:byte)
	const int COMPRESS_LEVEL = 1; // 圧縮レベル
	final public const bool RAW = false; // 使用例: $carr->get('key', CookieArray::RAW);

	protected Container $container;
	protected array $data = [];
	protected string $cookie_key;
	protected ?string $crypt_key;

	public function __construct(Container $container, ?string $cookie_key = null, ?string $crypt_key = null) {
		$this->container = $container;
		$this->cookie_key = $cookie_key !== null ? $cookie_key : self::DEFAULT_KEY;
		$this->crypt_key = $crypt_key;
		$var = $container['Request']->cookie($this->cookie_key); // 既存のCookieデータ取得
		if (isset($var)) { // 値があれば
			$arr = $this->decode($var, $this->crypt_key); // 復号 (配列が返る)
			$this->data = $arr ? $arr : [];
		}
	}

	// クッキーセット (実際の送信にはResponse::send()が必要)
	public function setCookie(array $options = []): self {
		if (!isset($options['expires'])) {
			$options['expires'] = self::DEFAULT_EXPIRE;
		}
		$this->container['Response']->setCookie($this->cookie_key, 
			!$this->data ? '' : $this->encode($this->data, $this->crypt_key), // 文字列に変換, 
			$options
		);
		return $this;
	}

	// 値を取得 (htmlspecialcharsは介していないので値の扱いに注意)
	public function get(?string $id = null, bool $clean = true): array|string|null {
		return $id === null ? $this->gets($clean) : (isset($this->data[$id]) ? ($clean ? Request::clean($this->data[$id]) : $this->data[$id]) : null);
	}

	// 値をまとめて取得
	public function gets(bool $clean = true): array {
		return $clean ? Request::clean($this->data) : $this->data;
	}

	// 値をセット
	public function set(string $id, string $string): self {
		$this->data[$id] = $string;
		return $this;
	}

	// 値をまとめてセット
	public function sets(array $arr): self {
		$this->data = \array_replace($this->data, $arr);
		return $this;
	}

	// 値を削除
	public function unset(string ...$ids): self {
		foreach ($ids as $id) {
			unset($this->data[$id]);
		}
		return $this;
	}

	// 値の存在確認
	public function has(string $id): bool {
		return \array_key_exists($id, $this->data);
	}

	// データ(配列)をテキストに変換
	function encode(array $arr, ?string $crypt_key = null): string {
		$str = \http_build_query($arr, '', '&'); // URLパラメータ形式に変換
		return $crypt_key !== null ? encrypt($str, $crypt_key, ['compress_size' => self::COMPRESS_SIZE, 'compress_level' => self::COMPRESS_LEVEL]) : $str; // 暗号化キーの指定があれば暗号化
	}

	// テキストをデータ(配列)に変換
	protected function decode(string $data, ?string $crypt_key = null): array {
		$str = $crypt_key !== null ? decrypt($data, $crypt_key) : $data; // 暗号化キーの指定があれば復号化
		\parse_str($str, $arr); // URLパラメータ形式になっているのでparse_strでパース
		return $arr;
	}

	// for ArrayAccess
	public function offsetExists(mixed $offset): bool {
		return $this->has((string)$offset);
	}
	public function offsetGet(mixed $offset): mixed {
		return $this->get((string)$offset);
	}
	public function offsetSet(mixed $offset, mixed $value): void {
		$this->set((string)$offset, $value);
	}
	public function offsetUnset(mixed $offset): void {
		$this->unset((string)$offset);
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

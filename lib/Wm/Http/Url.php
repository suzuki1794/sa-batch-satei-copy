<?php
/*
URLクラス
GETパラメータは扱わない (Request::get()があるので不要)
*/
namespace Wm\Http;

use Wm\Exception;
use const Wm\SITE_FQDN;

class Url {

	protected array $elements = [ // 各URL構成要素
		'scheme' => null, 
		'host' => null, 
		'port' => null, 
		'user' => null, 
		'pass' => null, 
		'path' => null, 
		'query' => null, 
		'fragment' => null, 
		'relpath' => null, // ベース部分以降のパス (独自) (先頭のスラッシュあり)
	];
	protected array $settings = [];

	// コンストラクタ
	public function __construct(?string $url, ?array $settings = null) {
		$settings !== null && $this->settings = $settings;
		$this->parse($url);
	}

	// URLのパース
	protected function parse(string $url): void {
		$parsed = \parse_url($url);
		if ($parsed === false) {
			throw (new Exception('URLのパースに失敗しました'))->addDetail('url', $url);
		}
		$this->elements = \array_replace($this->elements, $parsed);
		if (!isset($this->elements['path'][0])) { // pathが無い場合 (pathは必ず存在させる)
			$this->elements['path'] = '/';
		} elseif ($this->elements['path'][0] !== '/') { // /で始まっていない場合
			$this->elements['path'] = '/'.$this->elements['path']; // /を付与
		}
		$this->elements['relpath'] = isset($this->settings['root']) ? self::relativePath($this->elements['path'], $this->settings['root']) : $this->elements['path']; // rootパスが指定されていたらrootからの相対パス(ただし先頭のスラッシュあり)を抽出、指定がなければpathをそのままセット
	}

	// ex) https
	public function scheme(?string $value = null): string|self {
		if ($value !== null) {
			$this->elements['scheme'] = $value;
			return $this;
		}
		return $this->elements['scheme'] ?? '';
	}

	// ex) www.abc.com
	public function host(?string $value = null): string|self {
		if ($value !== null) {
			$this->elements['host'] = $value;
			return $this;
		}
		return $this->elements['host'] ?? '';
	}

	// ex) /page/
	public function path(?string $value = null): string|self {
		if ($value !== null) {
			$this->elements['path'] = $value;
			return $this;
		}
		return $this->elements['path'] ?? '';
	}

	// ex) abc=123&xyz=789
	public function query(?string $value = null): string|self {
		if ($value !== null) {
			$this->elements['query'] = $value;
			return $this;
		}
		return $this->elements['query'] ?? '';
	}

	// ex) https://www.abc.com || //www.abc.com
	public function urlWithoutPath(): string {
		if (!isset($this->elements['host'])) {
			throw new Exception('"Host"に値がありません');
		}
		return (isset($this->scheme) ? $this->scheme.':' : '').'//'.$this->host;
	}

	// ex) https://www.abc.com/page?abc=123&xyz=789
	public function url(): string {
		return $this->urlWithoutPath().$this->pathWithQuery();
	}

	// ex) https://www.abc.com/page
	public function urlWithoutQuery(): string {
		return $this->urlWithoutPath().$this->elements['path'];
	}

	// ex) /page?abc=123&xyz=789
	public function pathWithQuery(): string {
		return $this->elements['path'].(isset($this->elements['query']) ? '?'.$this->elements['query'] : '');
	}

	// 構成要素存在確認
	public function __isset(string $name): bool {
		return isset($this->elements[$name]);
	}

	// 構成要素取得
	public function __get(string $name): mixed {
		if (!\array_key_exists($name, $this->elements)) {
			throw new Exception('"'.$name.'"は利用できません');
		}
		return $this->elements[$name] ?? '';
	}

	// 構成要素書換
	public function __set(string $name, mixed $value): void {
		if (!\array_key_exists($name, $this->elements)) {
			throw new Exception('"'.$name.'"は利用できません');
		}
		$this->elements[$name] = $value;
	}

	// ベース部分からの相対パス(ただし先頭には常にスラッシュあり)を取得
	public static function relativePath(string $path, string $base): string {
		$len = \strlen($base);
		if ($len > 0 && \substr($path, 0, $len) === $base) { // ベース部分があったら
			$path = \substr($path, $len); // ベース部分を削除
		}
		return !isset($path[0]) || $path[0] !== '/' ? '/'.$path : $path; // (先頭には常にスラッシュを付けて返す)
	}

	// 末尾のスラッシュの有無
	public function hasTrailingSlash(?string $path = null): bool {
		if ($path === null) {
			$path = $this->elements['path'];
		}
		return $path[\strlen($path) - 1] === '/';
	}

	// 自サイト内のURLかどうか
	public static function isOwnPath(string $path): bool {
		// パスのみの場合はOK、スキームから始まっている場合はFQDNを含めてチェック
		return \strlen($path) && \preg_match('#\A(https?\://'.SITE_FQDN.')?/[0-9A-Za-z_\-+/.\?&%=!\#]*\z#', $path);
	}

}

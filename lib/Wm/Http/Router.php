<?php
/*
ルータ
*/
namespace Wm\Http;

class Router {

	public const string DEFAULT_PARAM_NAME = 'arg'; // デフォルトで使用するパラメータ名のprefix

	protected bool $enable_cache = false; // キャッシュ機能の有効・無効 (注意: キャッシュ機能を有効にするとハンドラにクロージャは指定不可)
	protected ?string $cache_file_path = null; // キャッシュファイルのパス
	protected int $cache_expire = 60; // キャッシュの有効期限(分) (0:無期限)
	protected ?string $source_file_path = null; // ルート変更の有無を検知するための対象ファイル (タイムスタンプを取得・保存して比較) (通常、ルート設定用のファイルを指定)
	protected ?string $built_routes_file_path = null; // 構築済みルートテーブルファイルのパス

	protected array $routes = [];
	protected ?array $built_routes = null; // 静的リストとツリー構造に変換されたルートテーブル (ルート検索速度に最適化した構造)

	// コンストラクタ
	public function __construct(?array $settings = null) {
		if (isset($settings['built_routes_file_path']) && \strlen($settings['built_routes_file_path'])) { // 構築済みルートテーブルファイルが設定されていたら構築はせず利用する
			$this->built_routes_file_path = (string)$settings['built_routes_file_path'];
		} elseif (isset($settings['cache_file_path']) && \strlen($settings['cache_file_path'])) { // キャッシュ用のファイルパスが設定されていたらキャッシュ機能を有効にする
			$this->enable_cache = true;
			$this->cache_file_path = (string)$settings['cache_file_path'];
			if (isset($settings['source_file_path'])) {
				$this->source_file_path = (string)$settings['source_file_path'];
				$this->cache_expire = 0; // 変更を検知するので有効期限はなし
			} elseif (isset($settings['cache_expire'])) {
				$this->cache_expire = (int)$settings['cache_expire'];
			}
		}
	}

	// ルート登録 (総入れ替え)
	public function set(array $routes): self {
		foreach ($routes as $route) {
			$this->add(...$route);
		}
		return $this;
	}

	// ルート追加
	public function add(string $path, string|callable|null $handler = null, ?array $params = []): self {
		$this->routes[] = [
			0 => $path, // パス(パターン)
			1 => $handler, // ハンドラ (文字列の場合は書き換え後のパス) (nullの場合は書き換えなし(パラメータ部分を除いたパス))
			2 => $params, // パラメータマップ (添字 => パラメータ名)
		];
		return $this;
	}

	// ルート取得
	public function get(string $path): ?array {
		$this->built_routes === null && $this->build(); // ルートテーブル未構築なら構築
		if (\array_key_exists($path, $this->built_routes['static'])) { // 一致する静的ルートがあればそれで確定
			return [
				0 => $this->built_routes['static'][$path], 
				1 => null, 
			];
		}
		// 動的ルートを探す
		$_path = \trim($path, '/');
		if ($_path === '') { // サイトトップはルーティング不可
			return null;
		}
		$elements = \explode('/', $_path); // パスを構成する要素
		$node = $this->built_routes['tree']; // rootノード
		$handler = null;
		$params = [];
		foreach ($elements as $element) { // ($element: 調べるべき要素)
			if (empty($node)) { // 子ノードがこれ以上無い場合
				return null; // 該当ルートなし確定
			}
			if (\array_key_exists($element, $node)) { // 静的に一致する子ノードが存在したら
				$node = $node[$element]; // 子ノードに移る
				if (\array_key_exists(':hdl', $node)) {
					$handler = $node[':hdl'];
				}
				continue;
			}
			if (\array_key_exists(':dig', $node) && \ctype_digit((string)$element)) { // 数値パターンの登録があってマッチする場合
				$element = (int)$element;
				$_child_name = ':dig';
			} elseif (\array_key_exists(':str', $node)) { // ワイルドカードの登録がある場合
				$_child_name = ':str';
			} else { // 何れにもマッチしない場合
				return null; // 該当ルートなし確定
			}
			$params[$node[$_child_name][':name']] = $element;
			if (\array_key_exists(':hdl', $node[$_child_name])) {
				$handler = $node[$_child_name][':hdl'];
			}
			$node = $node[$_child_name]; // 子ノードに移る
		}
		if ($handler === null) { // 対応するルート(ハンドラ)が見付からなかった場合
			return null;
		}
		// 全てのパス要素がマッチした場合
		return [
			0 => $handler, 
			1 => $params, 
		];
	}

	// ルートテーブルの構築
	public function build(bool $force = false): self {
		if (!$force && (
			($this->built_routes_file_path !== null && $this->loadBuiltRoutes($this->built_routes_file_path)) // 構築済みのファイルが設定されていて読み込みに成功したら構築しない
			|| ($this->enable_cache && $this->loadBuiltRoutes($this->cache_file_path)) // キャッシュ機能が有効で読み込みに成功したら構築しない
		)) {
			return $this;
		}
		// 構築
		$routes = [
			'static' => [], // パラメータのない静的なパス
			'tree' => [], // ツリー構造のルートテーブル
		];
		foreach ($this->routes as $route) {
			$pattern = $route[0];
			$handler = $route[1] ?? null;
			$params = $route[2] ?? [];
			// パース
			$elements = [];
			$is_static = true;
			$_elements = \explode('/', \trim($pattern, '/'));
			foreach ($_elements as $element) {
				if ($element === '#') {
					$elements[] = ':dig';
					$is_static = false;
				} elseif ($element === '*') {
					$elements[] = ':str';
					$is_static = false;
//				} elseif ($element[0] === '{') {}
				} else {
					$elements[] = $element;
				}
			}
			// ルート作成
			if ($is_static) { // パラメータが無い場合
				$routes['static'][$pattern] = $handler ?? $pattern; // パスをそのまま静的リストに登録
			} else { // パラメータがある場合
				$_nodes = [];
				$_ref = &$_nodes;
				$_path = ''; // ハンドラが指定されていない場合に使用するパス
				$_param_no = 0;
				foreach ($elements as $element) {
					$_ref[$element] = []; // ポインタの示すノードに子ノードを作成
					$_ref = &$_ref[$element]; // ポインタを子ノードに移す
					if ($element === ':dig' || $element === ':str') { // パラメータの場合
						$_ref[':name'] = $params[$_param_no] ?? static::DEFAULT_PARAM_NAME.($_param_no + 1);
						$_param_no++;
					} else { // パラメータ以外の場合
						$_path .= '/'.$element;
					}
				}
				$_ref[':hdl'] = $handler ?? $_path;
				if (\is_callable($handler)) {
					$routes['has_closure'] ??= true;
				}
				// 作成したルートをルートテーブルに登録
				$routes['tree'] = \array_replace_recursive($routes['tree'], $_nodes);
			}
		}
		$this->built_routes = $routes;
		$this->enable_cache && $this->saveBuiltRoutes(); // キャッシュ機能が有効なら保存
		return $this;
	}

	// 構築済みルートテーブル取得
	public function getBuiltRoutes(bool $build = false): ?array {
		$build && $this->build();
		return $this->built_routes;
	}

	// 構築済みルートテーブルをキャッシュファイルから読み込み
	public function loadBuiltRoutes(string $path): bool {
		if (!\is_file($path) || ($this->enable_cache === true && $this->cache_expire !== 0 && \filemtime($path) < \time() - $this->cache_expire * 60)) { // 該当ファイルなし、もしくはキャッシュ機能が有効で有効期限を過ぎていたら
			return false; // 再構築＆キャッシュ保存させる
		}
		$routes = include($path); // キャッシュ読込
		if (!isset($routes['static'], $routes['tree'])) { // 簡易チェック
			return false;
		}
		if ($this->source_file_path !== null && \is_file($this->source_file_path)) {
			if (!isset($routes['source_file_timestamp']) || $routes['source_file_timestamp'] !== \filemtime($this->source_file_path)) { // source_file_pathのタイムスタンプがキャッシュ作成時から変わっていたら
				return false; // 再構築＆キャッシュ保存させる
			}
		}
		$this->built_routes = $routes;
		return true;
	}

	// 構築済みルートテーブルをファイルに保存
	public function saveBuiltRoutes(): bool {
		if ($this->built_routes === null || isset($this->built_routes['has_closure'])) { // 未構築またはクロージャが存在する場合は保存しない
			return false;
		}
		$built_routes = $this->built_routes;
		if ($this->source_file_path !== null && \is_file($this->source_file_path)) { // source_file_pathが指定されていたらタイムスタンプを取得して保存
			$built_routes['source_file_timestamp'] = \filemtime($this->source_file_path);
		}
		$str = '<?php'.PHP_EOL.'// Generated by Wm\\Http\\Router on '.\date('Y/m/d H:i:s').PHP_EOL.'return '.\var_export($built_routes, true).';'.PHP_EOL;
		if (\file_put_contents($this->cache_file_path, $str, LOCK_EX) === false) {
			return false;
		}
		\chmod($this->cache_file_path, 0o666);
		return true;
	}

}

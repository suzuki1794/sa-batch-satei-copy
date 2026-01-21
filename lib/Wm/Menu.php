<?php
/*
ACL機能付きのメニュー

Menu::$menu = [
	{ノード番号} => [
		'title' => 'アカウント管理', // 表示名
		'group_t' => Menu::T_OWN, // グループの利用権種別 (T_DEPEND, T_OWN, T_FREE)
		'user_t' => Menu::T_OWN, // ユーザの権限種別 (T_DEPEND, T_OWN, T_FREE)
		'path' => 'c/account/', // SITE_TOPからの相対パス
		'children' => [], // 子ノード
		↑以外のキーはアプリごとに拡張利用可能
	], 
	...
];
*/
namespace Wm;

class Menu {

	// 種別
	final public const int T_DEPEND = 0; // 親に依存 (デフォルト)
	final public const int T_OWN = 1; // 独自に権限設定を持つ
	final public const int T_FREE = 2; // 権限設定なし (常に利用可能)

	protected array $tree = []; // ノードリスト(ツリー構造) (構築済データ)
	protected array $nodes = []; // ノードリスト (インデックス)
	protected array $own_group_nodes = []; // 独自に利用可否設定を持つノードのリスト
	protected array $own_user_nodes = []; // 独自に権限設定を持つノードのリスト
	protected ?int $node_id = null; // 現在のノード番号
	protected array|bool $group_acl = false; // グループの利用権設定 (array:ACL, bool:全許可/全禁止)
	protected array|bool $user_acl = false; // ユーザの権限設定 (array:ACL, bool:全許可/全禁止)
	protected ?string $cache_file_path = null; // キャッシュファイルのパス
	protected ?string $source_file_path = null; // メニュー設定用のファイルのパス (タイムスタンプを取得・保存して変更を検知)

	// コンストラクタ
	public function __construct(?array $setting = null) {
		isset($setting['cache_file_path']) && \strlen((string)$setting['cache_file_path']) && $this->cache_file_path = (string)$setting['cache_file_path'];
		isset($setting['menu']) && $this->setMenu($setting['menu']);
		isset($setting['group_acl']) && $this->setGroupAcl($setting['group_acl']);
		isset($setting['user_acl']) && $this->setUserAcl($setting['user_acl']);
	}

	// メニューをセット (総入れ替え)
	public function setMenu(string|array $menu, bool $force_build = false): self {
		$cache_enabled = isset($this->cache_file_path);
		if (\is_string($menu)) { // 文字列の場合は設定ファイルのパスとして扱う
			if ($cache_enabled) {
				$this->source_file_path = $menu;
				if (!$force_build && $this->loadBuiltData($this->cache_file_path)) { // キャッシュ機能が有効で読み込みに成功したら構築しない
					return $this;
				}
			}
			$menu = require($menu);
		}
		// 初期化
		$this->tree = $menu;
		$this->nodes = [];
		$this->own_group_nodes = [];
		$this->own_user_nodes = [];
		// データ構築 (インデックス作成＆親ノード番号セット＆権限セット(この時点で確定するものだけ))
		$this->build($this->tree);
		$cache_enabled && $this->saveBuiltData(); // 構築済みデータ保存 (キャッシュ機能が有効な場合のみ)
		return $this;
	}

	// データ構築用
	// (ファイル等にキャッシュできるように構築データにはリファレンスを使わない)
	protected function build(array &$nodes, int $parent_node_id = 0): void {
		foreach ($nodes as $node_id => $_row) {
			$this->nodes[$node_id] = &$nodes[$node_id]; // ノードへの参照をインデックスに追加
			$row = &$this->nodes[$node_id]; // (エイリアス)
			$row['parent'] = $parent_node_id; // 親ノード番号をセット
			// グループの利用権をセット (この時点で確定するものだけ)
			$type = $row['group_t'] ?? self::T_DEPEND; // (デフォルトは親依存)
			if ($type === self::T_FREE) {
				$row['is_available'] = true;
			} elseif ($type === self::T_OWN) {
				$row['is_available'] = null; // (setGroupAcl()でセットされる)
				$this->own_group_nodes[] = $node_id; // 独自に権限設定を持つノードのリストに追加
			} elseif ($type === self::T_DEPEND) {
				if ($parent_node_id === 0) { // root依存なら許可確定
					$row['is_available'] = true;
				} else {
					$depend_to = $this->getDependTo($parent_node_id, 'group_t'); // 最終的な依存先のノード番号を取得 (参照時に一発で取得できるように)
					if ($depend_to === 0) { // root依存なら許可確定
						$row['is_available'] = true;
					} else {
						$row['is_available'] = $depend_to; // (int型の場合は依存先ノード番号を表す)
					}
				}
			} else {
				$row['is_allowed'] = false;
			}
			// ユーザの権限をセット (この時点で確定するものだけ)
			$type = $row['user_t'] ?? self::T_DEPEND; // (デフォルトは親依存)
			if ($type === self::T_FREE) {
				$row['is_allowed'] = true;
			} elseif ($type === self::T_OWN) {
				$row['is_allowed'] = null; // (setUserAcl()でセットされる)
				$this->own_user_nodes[] = $node_id; // 独自に権限設定を持つノードのリストに追加
			} elseif ($type === self::T_DEPEND) {
				if ($parent_node_id === 0) { // root依存なら許可確定
					$row['is_allowed'] = true;
				} else {
					$depend_to = $this->getDependTo($parent_node_id, 'user_t'); // 最終的な依存先のノード番号を取得 (参照時に一発で取得できるように)
					if ($depend_to === 0) { // root依存なら許可確定
						$row['is_allowed'] = true;
					} else {
						$row['is_allowed'] = $depend_to; // (int型の場合は依存先ノード番号を表す)
					}
				}
			} else {
				$row['is_allowed'] = false;
			}
			// 子ノードがあれば再帰
			if (isset($row['children']) && \is_array($row['children'])) {
				$this->build($nodes[$node_id]['children'], $node_id);
			}
		}
	}

	// 最終的な依存先まで辿ってノード番号を返す
	protected function getDependTo(int $node_id, string $target): int {
		if ($node_id === 0) {
			return 0;
		} elseif (!isset($this->nodes[$node_id][$target]) || $this->nodes[$node_id][$target] === self::T_DEPEND) { // 親依存なら
			return $this->getDependTo($this->nodes[$node_id]['parent'], $target); // さらに親を辿る
		}
		return $node_id;
	}

	// ノードインデックス(各ノードへの参照)を作成
	protected function createNodeIndex(?array &$nodes = null): void {
		if ($nodes === null) {
			$this->nodes = []; // 初期化
			$nodes = &$this->tree;
		}
		foreach ($nodes as $node_id => $node) {
			$this->nodes[$node_id] = &$nodes[$node_id];
			if (isset($nodes[$node_id]['children'])) {
				$this->createNodeIndex($nodes[$node_id]['children']);
			}
		}
	}

	// グループの利用権設定をセット
	// acl: [{ノード番号}, {ノード番号}, ...] || true(全て許可) || false(全て禁止)
	public function setGroupAcl(bool|array $acl): self {
		if ($acl === true || $acl === false) { // (is_bool使うよりたぶん速い)
			$this->group_acl = $acl; // true:全て許可, false:全て禁止
		} else { // 配列の場合
			$this->group_acl = \array_fill_keys($acl, true); // (issetやarray_key_existsでチェックできるように変換してセット)
			// T_OWNのノードに権限をセット
			foreach ($this->own_group_nodes as $node_id) {
				$this->nodes[$node_id]['is_available'] = \array_key_exists($node_id, $this->group_acl);
			}
		}
		return $this;
	}

	// ユーザによる権限設定をセット
	// acl: [{ノード番号}, {ノード番号}, ...] || true(全て許可) || false(全て禁止)
	public function setUserAcl(bool|array $acl): self {
		if ($acl === true || $acl === false) { // (is_bool使うよりたぶん速い)
			$this->user_acl = $acl; // true:全て許可, false:全て禁止
		} else { // 配列の場合
			$this->user_acl = \array_fill_keys($acl, true); // (issetやarray_key_existsでチェックできるように変換してセット)
			// T_OWNのノードに権限をセット
			foreach ($this->own_user_nodes as $node_id) {
				$this->nodes[$node_id]['is_allowed'] = \array_key_exists($node_id, $this->user_acl);
			}
		}
		return $this;
	}

	// グループの利用権をチェック
	public function available(?int $node_id = null): bool {
		$node_id ??= $this->node_id;
		if ($node_id === null) {
			return false;
		} elseif ($node_id === 0) { // ルートは常に許可
			return true;
		} elseif ($this->group_acl === true || $this->group_acl === false) { // 真偽値がセットされている場合はそのまま返す(全許可||全禁止)
			return $this->group_acl;
		} elseif (!\array_key_exists($node_id, $this->nodes)) { // 存在しないノードは禁止
			return false;
		} elseif (isset($this->nodes[$node_id]['is_available'])) {
			return match ($this->nodes[$node_id]['is_available']) {
				true => true, 
				false => false, 
				default => $this->nodes[$this->nodes[$node_id]['is_available']]['is_available'], // 上記以外はint型で依存先のノード番号を表しているので依存先の値を返す
			};
		}
		return false;
	}

	// ユーザに権限があるかチェック (グループの利用権も考慮)
	public function allowed(?int $node_id = null): bool {
		$node_id ??= $this->node_id;
		if ($node_id === null) {
			return false;
		} elseif ($node_id === 0) { // ルートは常に許可
			return true;
		} elseif ($this->available($node_id) === false) { // グループで利用不可な場合は禁止
			return false;
		} elseif ($this->user_acl === true || $this->user_acl === false) { // 真偽値がセットされている場合はそのまま返す(全許可||全禁止)
			return $this->user_acl;
		} elseif (!\array_key_exists($node_id, $this->nodes)) { // 存在しないノードは禁止
			return false;
		} elseif (isset($this->nodes[$node_id]['is_allowed'])) {
			return match ($this->nodes[$node_id]['is_allowed']) {
				true => true, 
				false => false, 
				default => $this->nodes[$this->nodes[$node_id]['is_allowed']]['is_allowed'], // 上記以外はint型で依存先のノード番号を表しているので依存先の値を返す
			};
		}
		return false;
	}

	// 現在のノード番号をセット
	public function setCurrentId(int $node_id): self {
		$this->node_id = $node_id;
		return $this;
	}

	// 現在のノード番号を取得
	public function getCurrentId(): int {
		return $this->node_id;
	}

	// メニューを取得 (全ノードもしくは指定ノードを1つ)
	public function get(?int $node_id = null): array {
		return $node_id === null ? $this->nodes : $this->nodes[$node_id];
	}

	// メニューを取得 (上位階層から下位階層を取得)
	public function getMenu(?int $parent_node_id = 0): array {
		return (int)$parent_node_id === 0 ? $this->tree : ($this->nodes[$parent_node_id]['children'] ?? []);
	}

	// メニューを取得 (下位階層から上位階層を取得、ただし返す配列の順は上位階層から)
	public function getFlow(int $node_id, bool $include_own = true): array {
		$nodes = [];
		while (true) {
			if ($include_own) {
				$nodes[$node_id] = [ // 必要な情報のみセット (現状Breadcrumbからの利用のみなので)
					'title' => $this->nodes[$node_id]['title'] ?? null, 
					'path' => $this->nodes[$node_id]['path'] ?? null, 
				];
			}
			$include_own = true;
			if (!empty($this->nodes[$node_id]['parent'])) {
				$node_id = $this->nodes[$node_id]['parent'];
				continue;
			}
			break;
		}
		return \array_reverse($nodes, true);
	}

	// 構築済みデータをキャッシュファイルから読み込んでインデックスを作成
	public function loadBuiltData(string $path): bool {
		if (!\is_file($path)) { // 該当ファイルなし
			return false; // 再構築＆キャッシュ保存させる
		}
		$data = include($path); // キャッシュ読込
		if (!isset($data['tree'], $data['own_group_nodes'], $data['own_user_nodes'])) { // 簡易チェック
			return false;
		}
		if (!\is_file($this->source_file_path) || !isset($data['source_file_timestamp']) || $data['source_file_timestamp'] !== \filemtime($this->source_file_path)) { // source_file_pathのタイムスタンプがキャッシュ作成時から変わっていたら
			return false; // 再構築＆キャッシュ保存させる
		}
		$this->tree = $data['tree'];
		$this->own_group_nodes = $data['own_group_nodes'];
		$this->own_user_nodes = $data['own_user_nodes'];
		$this->createNodeIndex(); // インデックス作成
		return true;
	}

	// 構築済みデータをファイルに保存
	public function saveBuiltData(): bool {
		if (!\is_file($this->source_file_path)) {
			return false;
		}
		$data = [
			'source_file_timestamp' => \filemtime($this->source_file_path), // タイムスタンプを取得して保存
			'tree' => $this->tree, 
			'own_group_nodes' => $this->own_group_nodes, 
			'own_user_nodes' => $this->own_user_nodes, 
		];
		$str = '<?php'.PHP_EOL.'return '.\var_export($data, true).';'.PHP_EOL;
		if (\file_put_contents($this->cache_file_path, $str, LOCK_EX) === false) {
			return false;
		}
		\chmod($this->cache_file_path, 0o666);
		return true;
	}

}

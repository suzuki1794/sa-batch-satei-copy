<?php
/*
パンくずリスト
*/
namespace Wm;

use Wm\Container;
use Wm\Menu;

class Breadcrumb {

	protected Container $container;
	protected array $routes = []; // パスとパンくずリストの関連付けテーブル
	protected array $base_elements = []; // 上位階層に固定する要素
	protected array $elements = []; // 各要素
	protected array $current_element; // 現在のページの要素

	// コンストラクタ
	public function __construct(Container $container, ?array $setting = null) {
		$this->container = $container;
		isset($setting['routes']) && $this->setRoutes($setting['routes']);
		isset($setting['base_elements']) && $this->setBaseElements($setting['base_elements']);
	}

	// 全ての要素を取得
	public function getElements(array|string|null $curr = null, bool $use_route = false): array {
		if ($use_route) {
			$path = \ltrim($this->container['Request']->url('relpath'), '/');
			$path = $this->rtrimPath($path); // 自身は含めないので階層を1つ上げる
			$elements = [];
			while (\strlen($path)) {
				if (isset($this->routes[$path])) { // 対応するRouteがあれば
					$elements[] = [
						'href' => $path, 
						'title' => $this->routes[$path], 
					];
				}
				$path = $this->rtrimPath($path); // 階層を1つ上げる
			}
			!empty($elements) && $elements = \array_reverse($elements); // 逆順に並び替え
		} else {
			$elements = $this->base_elements;
			$elements = \array_merge($elements, $this->elements);
		}
		// 現在のページのタイトルを入れた要素を末尾に追加
		if ($curr !== null) {
			if (\is_array($curr) && isset($curr[0])) { // 添字を持つ配列の場合
				// 複数の要素を追加
				foreach ($curr as $val) {
					$elements[] = $this->element($val);
				}
			} else {
				$elements[] = $this->element($curr);
			}
		} elseif (isset($this->current_element)) {
			$elements[] = $this->element($this->current_element);
		}
		return $elements;
	}

	// ディレクトリの場合は上位の階層、ファイルの場合はその階層を返す
	public function rtrimPath(string $path): string {
		$path = \rtrim($path, '/'); // 末尾のスラッシュをトル
		if (($loc = \strrpos($path, '/')) === false) { // もう/が無ければ
			return ''; // 空文字を返す
		}
		return \substr($path, 0, $loc + 1);
	}

	// 全ての要素を取得 (パスに対応するRouteから自動的に生成)
	public function getElementsByPath(array|string|null $curr = null): ?array {
		return $this->getElements($curr, true);
	}

	// Routeをセット
	public function setRoutes(array $routes): self {
		$this->routes = $routes;
		return $this;
	}

	// ベース要素をセット
	public function setBaseElements(array $elements): self {
		$this->base_elements = $elements;
		return $this;
	}

	// 現在のページの要素をセット
	public function curr(string|array $var): self {
		$this->current_element = $this->element($var);
		return $this;
	}

	// 要素を生成する
	public function element(string|array $var): array {
		if (\is_string($var)) { // 文字列が渡された場合
			return ['title' => $var]; // タイトルのみ
		}
		return [ // (必要な要素の存在しない配列が渡された場合は例外が投げられる)
			'href' => $var['href'], 
			'title' => $var['title'], 
		];
	}

	// 要素をセット (総入れ替え)
	public function setElements(array $elements): self {
		$this->elements = $elements;
		return $this;
	}

	// 末尾に要素を追加
	public function push(string|array $element, ?int $id = null): self {
		if ($id === null) {
			$this->elements[] = $this->element($element);
		} else {
			$this->elements[$id] = $this->element($element);
		}
		return $this;
	}

	// Menuから要素を作成して取得
	public function getElementsByMenu(Menu $menu, int $target_item_id): array {
		$elements = [];
		$nodes = $menu->getFlow($target_item_id, false); // (第2引数falseは自身を含めないオプション)
		foreach ($nodes as $node_id => $node) {
			$elements[$node_id] = $this->element(isset($node['path']) ? ['href' => $node['path'], 'title' => $node['title']] : $node['title']);
		}
		return $elements;
	}

}

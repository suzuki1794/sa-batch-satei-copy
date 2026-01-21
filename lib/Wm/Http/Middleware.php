<?php
/*
HTTPミドルウェア
*/
namespace Wm\Http;

use Wm\Interfaces\HttpMiddlewareInterface;
use Wm\Container;

class Middleware {

	protected Container $container;
	protected array $middlewares = [];
	protected int $current;

	public function __construct(Container $container) {
		$this->container = $container;
	}

	// ミドルウェア登録
	public function add(HttpMiddlewareInterface $middleware): self {
		$this->middlewares[] = $middleware;
		return $this;
	}

	// ミドルウェアの処理を開始する
	public function callMiddlewareStack(): void {
		$this->current = \count($this->middlewares) - 1; // 最後に登録されたミドルウェア
		$this->middlewares[$this->current]->middleware($this); // ミドルウェア実行
	}

	// 次のミドルウェアを呼ぶ
	public function next(): void {
		if ($this->current > 0) { // 次に実行すべきミドルウェアがある場合
			$this->current--; // 次に実行すべきミドルウェア
			$this->middlewares[$this->current]->middleware($this); // ミドルウェア実行
		} // なければ何もしない (呼び出し元のミドルウェアの後処理に返る)
	}

	// コンテナ取得
	public function getContainer(): Container {
		return $this->container;
	}

}

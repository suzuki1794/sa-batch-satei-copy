<?php
/*
コンソールコマンドの基底クラス
*/
namespace Wm;

abstract class CommandController {

	protected Container $container;
	protected array $args = [];

	// コンストラクタ
	public function __construct(Container $container) {
		$this->container = $container;
		$this->args = $this->getArgs();
		$this->init(); // 初期処理
	}

	// 初期処理 (継承先で実装)
	public function init() {}

	// 引数を取得
	private static function getArgs(): array {
		$args = [];
		if (isset($_SERVER['argc']) && $_SERVER['argc'] >= 3) { // (3番目以降がコマンドへの引数)
			for ($i = 2, $j = $_SERVER['argc']; $i < $j; $i++) {
				$args[] = $_SERVER['argv'][$i];
			}
		}
		return $args;
	}

	abstract public function __invoke();

}

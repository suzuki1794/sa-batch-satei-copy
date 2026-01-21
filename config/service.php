<?php
/*
サービスやミドルウェアの登録
*/
use Wm\Container;

$container = App\App::container();

if (IS_DEVELOPER_MODE) {
	// エラーハンドラ上書 (Whoopsがインストールされている場合のみ)
	if (class_exists('\Whoops\Run')) {
		$container['ErrorHandler'] = fn(Container $c) => new App\WhoopsWrapper($c);
	}
	// デバッガ
	$app->addMiddleware($container['Debugger']); // ミドルウェアとして登録
	function d(...$vars) { Wm\Debugger::d(...$vars); } // エイリアス
} else {
	function d(...$vars) {} // 何もしない
}

// デバッグ用ログ
$container['DebugLog'] = fn(Container $c) => $c->factory('Logger', $c['Setting']['debug']['log']);

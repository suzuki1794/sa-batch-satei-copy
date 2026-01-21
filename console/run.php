<?php
require_once __DIR__.'/../init.php';

// 引数チェック
try {
	if (!isset($_SERVER['argv'][1])) {
		throw new Exception('usage: run.php [command]');
	}
	Wm\ConsoleApp::getCommandPath(); // (対応するコマンドが存在するか確認するため)
} catch (Exception $e) {
	echo $e->getMessage().PHP_EOL;
	exit();
}

$app = App\ConsoleApp::getInstance();
require Wm\CONFIG_PATH.'service.cli.php';
$app->run();

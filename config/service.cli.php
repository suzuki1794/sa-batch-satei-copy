<?php
/*
サービスやミドルウェアの登録
*/
use Wm\Container;

$container = App\ConsoleApp::container();

// dumper
function d(...$vars) { foreach($vars as $var) { var_export($var); echo PHP_EOL; } }

// デバッグ用ログ
$container['DebugLog'] = fn(Container $c) => $c->factory('Logger', $c['Setting']['debug']['log']);

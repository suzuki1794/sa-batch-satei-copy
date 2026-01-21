<?php
require_once __DIR__.'/../init.php';

$app = App\App::getInstance();
require Wm\CONFIG_PATH.'service.php'; // サービスやミドルウェアの登録
$app->setRoute(require(Wm\CONFIG_PATH.'route.php')); // ルート設定
$app->run();

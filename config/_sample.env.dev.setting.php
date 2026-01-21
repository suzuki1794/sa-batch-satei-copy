<?php
/*
アプリ全体の設定 (環境依存)
*/
return [

	'log' => [
		'level' => 0, // ログレベル (0～3) // 普段の運用はこちらを使用
//		'level' => 3, // ログレベル (0～3) // 何かを調査する場合はこちらを有効化
	], 

	// デバッグ関連
	'debug' => [
//		'log_exception' => false, // WhoopsWrapper利用時でも例外発生時にログを記録するか
	], 

	// ルータ
	'router' => [
		'built_routes_file_path' => null, 
		'cache_file_path' => Wm\CACHE_PATH.'routes.php', 
//		'cache_expire' => 60, // キャッシュの有効期間(分)
		'source_file_path' => Wm\CONFIG_PATH.'route.php', // 変更の有無を判定するためのタイムスタンプを取得する対象ファイル (通常、ルート設定用のファイルを指定)
	], 

	// ビュー
	'view' => [
		'controller' => [ // ビューコントローラに渡すオプション
			'twig' => [ // twigに渡すオプション
//				'cache' => Wm\CACHE_PATH.'twig/', 
				'cache' => false, 
				'auto_reload' => true, 
				'debug' => \IS_DEVELOPER_MODE, 
			], 
		], 
	], 

	// DB接続情報
	'db' => [
		'default' => [
			'dsn' => 'pgsql: dbname=cloud; host=cloud-stg.cmjas9cvakl3.ap-northeast-1.rds.amazonaws.com; port=5432; user=cloud_app; password=*; options=\'--client_encoding=UTF8\';', 
//			'options' => [], // 接続オプション (PDO::__constructの第4引数に渡す配列)
		], 
		'redis' => [
			'host' => 'cloud-stg.jjuleo.ng.0001.apne1.cache.amazonaws.com', 
		], 
	], 

];

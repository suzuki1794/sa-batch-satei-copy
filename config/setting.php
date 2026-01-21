<?php
/*
アプリ全体の設定
(env.*.setting.phpで環境毎に上書き可)
*/
return [

	// アプリ汎用エラーログ
	'log' => [
		'filepath' => Wm\LOG_PATH.'error.log', // ログファイルパス
		'rotate' => 90, // ローテーション世代数(日数)
		'level' => 0, // ログレベル (0～3)
	], 

	// デバッグ関連
	'debug' => [
		'log_exception' => true, // WhoopsWrapper利用時でも例外発生時にログを記録するか
		'log' => [ // デバッグ用ログ
			'filepath' => Wm\LOG_PATH.'debug/debug.log', 
			'rotate' => 90, 
			'level' => 0, 
			'enabled' => false, // デバッグログを有効にするか (アプリ独自)
		], 
	], 

	// ルータ
	'router' => [
		'built_routes_file_path' => Wm\CONFIG_PATH.'routes.php', // ビルド済みのルートテーブルファイルを指定 (本番環境などで利用) (ルートテーブルを変更したら、開発環境等で作成された/cache/routes.phpをconfig配下に手動でコピーして利用する)
//		'cache_file_path' => Wm\CACHE_PATH.'routes.php', 
//		'cache_expire' => 60, // キャッシュの有効期間(分)
//		'source_file_path' => Wm\CONFIG_PATH.'route.php', // 変更の有無を判定するためのタイムスタンプを取得する対象ファイル (通常、ルート設定用のファイルを指定)
	], 

	// ビュー
	'view' => [
		'controller' => [ // ビューコントローラに渡すオプション
//			'twig' => [] // twigに渡すオプション
			'package_name' => 'default', // 固定するパッケージ名(ビューを設置するディレクトリ名)
		], 
	], 

	// DB接続情報 (中身はenv.*.setting.phpで設定)
	'db' => [
//		'default' => null, 
	], 

	// バッチ系
	'job' => [
		'system_mail_to' => Wm\SYSTEM_MAIL_TO, // 報告メールの送信先
		'log' => [
			'filepath' => Wm\LOG_PATH.'job.log', 
			'rotate' => 30, 
			'level' => 0, 
		], 
	], 

	// アプリ独自の設定
	'app' => [
	], 

];

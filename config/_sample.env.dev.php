<?php
/*
環境に依存する設定
(dev:開発環境用)
*/
namespace Wm;

// URL系パス
const SITE_DOMAIN = 'stylerent.jp';
const SITE_FQDN = 'bs-dev.staging0sact.'.SITE_DOMAIN;
const SITE_TOP = '/'; // トップページのパス (通常は/)
const SITE_URL = 'https://'.SITE_FQDN.SITE_TOP; // トップページURL

// セッション関連
ini_set('session.gc_maxlifetime', 43200); // 12h (phpredisのセッションハンドラはTTLにsession.gc_maxlifetimeの値を使う)
ini_set('session.save_handler', 'redis');
ini_set('session.save_path', 'tcp://cloud-stg.jjuleo.ng.0001.apne1.cache.amazonaws.com:6379');

// その他
const DEBUG_REMOTE_ADDR = [
	'106.186.201.198' => true, // SAオフィス
	'106.174.86.198' => true, // Eさん
	'219.117.228.73' => true, // Windmark
];
const LOCAL_SUBNET = '172.31.100.0/24';

// ↑ここまではフレームワーク用
// ↓ここからはアプリ独自の定義

// 各種メールの送信先
const SYSTEM_MAIL_TO = 'sa-syslog@windmark.jp'; // システム関連
const ADMIN_MAIL_TO = 'sa-syslog@windmark.jp'; // 運用関連

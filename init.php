<?php
/*
初期設定
このファイルは基本的に編集不要
(環境毎の設定は"env.php"と"env.*.php"、サイト毎の設定は"config.php"と"setting.*.php"で行う)
*/
namespace Wm;

\define('IS_CONSOLE', \PHP_SAPI === 'cli');

const APP_ROOT = __DIR__.'/'; // このファイルが設置されたディレクトリをルートとする

// 環境に依存する設定(基本)
require_once APP_ROOT.'env.php';

// composer autoloader
require_once APP_ROOT.'vendor/autoload.php';

// ファイルシステム系各種パス (終端に/を付けること)
const DOC_ROOT = APP_ROOT.'pubilc/'; // ドキュメントルート
const CLI_ROOT = APP_ROOT.'console/'; // コマンドルート
const STORAGE_ROOT = APP_ROOT.'storage/'; // phpに書き込みを許可するディレクトリのルート
const CONFIG_PATH = APP_ROOT.'config/'; // 設定ファイル保存先
const LIB_PATH = APP_ROOT.'lib/'; // ライブラリ保存先
const PAGE_PATH = APP_ROOT.'page/'; // ページクラス保存先
const VIEW_PATH = APP_ROOT.'view/'; // テンプレートファイル保存先
const MDB_PATH = APP_ROOT.'data/'; // ファイル(主にphpの配列)で管理するデータの保存先
const CLI_PATH = CLI_ROOT.'commands/'; // CLIで実行するスクリプトの格納場所
const TEST_PATH = APP_ROOT.'test/'; // テストケース保存先
const LOG_PATH = STORAGE_ROOT.'log/'; // ログファイル保存先
const DATA_PATH = STORAGE_ROOT.'data/'; // データファイル保存先
const CACHE_PATH = STORAGE_ROOT.'cache/'; // キャッシュファイル保存先
const TEMP_PATH = STORAGE_ROOT.'temp/'; // テンポラリファイル保存先

// 環境に依存する設定
require_once CONFIG_PATH.'env.'.ENV_ID.'.php';

// サイト毎の設定
require_once CONFIG_PATH.'config.php';

// セッション
const SESSION_NAME = 'wmsid'; // セッション名
\session_cache_limiter('none'); // キャッシュ関連のヘッダを無効化 ('none'というパラメータは無いので結果的に送出されない)
\session_name(SESSION_NAME);
\ini_set('session.use_strict_mode', 1);
\ini_set('session.cookie_path', SITE_TOP);
\ini_set('session.cookie_samesite', 'Lax');

// 言語・文字コード関係
\ini_set('default_charset', APP_ENC);
\setlocale(\LC_ALL, 'ja_JP.'.APP_ENC);
\mb_language('Japanese');
\mb_internal_encoding(APP_ENC);
\mb_regex_encoding(APP_ENC);
\mb_detect_order('auto');

// その他
\define('IS_DEVELOPER_MODE', \IS_CONSOLE || isset($_SERVER['REMOTE_ADDR'], DEBUG_REMOTE_ADDR[$_SERVER['REMOTE_ADDR']])); // 開発モードか (主にエラーの扱いに影響) (Twigのデバッグモードのオンオフもこの値の影響を受ける)
\ini_set('display_errors', \IS_DEVELOPER_MODE ? 1 : 0); // エラー表示設定
\ini_set('error_reporting', \IS_DEVELOPER_MODE ? \E_ALL : \E_ALL & ~\E_DEPRECATED); // エラーレベル設定

require_once LIB_PATH.'Wm/Functions.php';
require_once CONFIG_PATH.'preload.php';

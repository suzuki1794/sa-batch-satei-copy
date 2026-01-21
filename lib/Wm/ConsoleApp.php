<?php
/*
アプリケーション本体 (CLI用)
必要な定数: 
*/
namespace Wm;

use const Wm\CLI_PATH;
use const Wm\CONFIG_PATH;
use Wm\Exception;
use Wm\Container;
use Wm\Setting;
use Wm\Interfaces\LoggerInterface;
use Wm\Interfaces\ExceptionHandlerInterface;
use Wm\CommandController;
use Wm\ViewController;
use Wm\Mail;

class ConsoleApp {

	const string CONTROLLER_CLASS_NAME = '\CommandController';
	const string SAPI_NAME = 'cli';

	protected static self $instance;
	protected static Container $container;

	// コンストラクタ
	private function __construct(?Container $container = null) {
		self::$container = $container ?? new Container(); // コンテナ
		$this->registerDefaultService(); // コンテナに標準サービスを登録
	}

	// インスタンス取得
	public static function getInstance(?Container $container = null): self {
		self::$instance ??= new static($container);
		return self::$instance;
	}

	// 実行
	public function run(): self {
		self::$container['ErrorHandler']->register(); // PHPエラーハンドラ登録
		$this->getController()(); // 対応するコントローラを取得して実行
		return $this;
	}

	// 標準サービス登録
	protected function registerDefaultService(): void {
		self::$container->setTypes([ // 型制限
			'App' => self::class, 
			'Setting' => Setting::class, 
			'Logger' => LoggerInterface::class, 
			'AppLog' => LoggerInterface::class, 
			'ErrorHandler' => ExceptionHandlerInterface::class, 
			'CommandController' => CommandController::class, 
			'Template' => ViewController::class, 
			'Mail' => Mail::class, 
		])->protect('App', 'AppLog') // 上書き禁止
		// 登録
		->set('App', $this) // 自身
		->set('Setting', fn(Container $c) => new Setting(CONFIG_PATH, ENV_ID, static::SAPI_NAME)) // 設定
		->set('Logger', fn(Container $c, array $setting) => new Logger($setting), false) // ロガー
		->set('AppLog', fn(Container $c) => $c->factory('Logger', $c['Setting']['log'])) // アプリケーションログ
		->set('ErrorHandler', fn(Container $c) => new ExceptionHandler($c)) // エラーハンドラ(例外ハンドラ)
		->set('CommandController', function(Container $c, string $controller_path) { // コントローラ
			require_once $controller_path; // コントローラクラスファイルの読み込み
			$class_name = static::CONTROLLER_CLASS_NAME;
			return new $class_name($c);
		})
		->set('ViewController', fn(Container $c, ?array $setting = null) => new ViewController($c, $setting)) // ビューコントローラ
		->set('Template', fn(Container $c, string $dir) => $c->factory('ViewController', ['package_name' => $dir]), false) // テンプレート (パッケージ名固定のビューコントローラ) (メールなどで利用)
		->set('Mail', fn(Container $c) => new Mail($c['Setting']['mail']), false); // メール
	}

	// 対応するコントローラを取得
	public function getController(): CommandController {
		return self::$container->get('CommandController', static::getCommandPath());
	}

	// コマンドのパス(第1引数)を取得
	public static function getCommandPath(): string {
		$path = $_SERVER['argv'][1] ?? null;
		if (\preg_match('#[^0-9A-Za-z_\-+./]|\.\.#', $path)) {
			throw new Exception('pathの指定が不正です: "'.$path.'"');
		}
		$path = CLI_PATH.\ltrim($path, '/').'.php';
		if (!\is_file($path)) {
			throw new Exception('コマンドが存在しません: "'.$path.'"');
		}
		return $path;
	}

	// コンテナ取得
	public static function container(): Container {
		return self::$container;
	}

	// コンテナ内のサービス取得
	public static function service(string $id, ...$args): mixed {
		return self::$container->get($id, ...$args);
	}

	// コンテナ内のサービス取得
	public function __get(string $name): mixed {
		return self::$container[$name];
	}

	// コンテナ内にサービス登録
	public function __set(string $name, mixed $value): void {
		self::$container->set($name, $value);
	}

}

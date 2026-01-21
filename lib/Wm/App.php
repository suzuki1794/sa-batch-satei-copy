<?php
/*
アプリケーション本体
*/
namespace Wm;

use const Wm\CONFIG_PATH;
use const Wm\SITE_TOP;
use const Wm\PAGE_PATH;
use const Wm\TEST_PATH;
use const Wm\AUTO_TRAILING_SLASH;
use const Wm\VIEW_EXT;
use Wm\Interfaces\LoggerInterface;
use Wm\Interfaces\ExceptionHandlerInterface;
use Wm\Interfaces\HttpMiddlewareInterface;
use Wm\Interfaces\DebuggerInterface;
use Wm\Http\Request;
use Wm\Http\Response;
use Wm\Http\Router;
use Wm\Http\Middleware;
use Wm\Setting;
use Wm\PageController;
use Wm\ViewPackage;
use Wm\ViewController;
use Wm\Mail;

class App implements HttpMiddlewareInterface {

	const string CONTROLLER_CLASS_NAME = '\PageController'; // コントローラのクラス名
	const string DIRECTORY_INDEX = 'index'; // 省略された場合に使用するファイル名 (拡張子含まず)
	const string DEFAULT_PAGE_CONTROLLER_FILE_NAME = '.default';

	protected static self $instance;
	protected static Container $container;

	// コンストラクタ
	private function __construct(?Container $container = null) {
		self::$container = $container ?? new Container(); // コンテナ
		$this->registerDefaultService(); // コンテナに標準サービスを登録
		$this->addMiddleware($this); // 標準処理(App自身)をミドルウェアに登録
	}

	// インスタンス取得
	public static function getInstance(?Container $container = null): self {
		self::$instance ??= new static($container);
		return self::$instance;
	}

	// 実行
	public function run(): self {
		self::$container['ErrorHandler']->register(); // PHPエラーハンドラ登録
		\ob_start();
		self::$container['Middleware']->callMiddlewareStack(); // 各ミドルウェア呼び出し
		self::$container['Response']->send(); // レスポンス出力
		\ob_end_flush();
		return $this;
	}

	// 標準処理 (App自身もミドルウェアとして登録される)
	public function middleware(Middleware $middleware) {
		$request = self::$container['Request'];
		$response = self::$container['Response'];
		// ルーティング
		$path = $request->url('relpath'); // rootからの相対パス(ただし先頭のスラッシュあり)
		$route = self::$container['Router']->get($path);
		if ($route !== null) { // 一致するrouteがある場合
			if ($route[1]) { // routeパラメータがあったら登録
				$request->setParam($route[1]);
			}
			if (\is_string($route[0])) { // 書換パスが指定されていたら
				$path = $route[0]; // 実体パスを置き換え
			} elseif (\method_exists($route[0], '__invoke')) { // callableなら
				$route[0]($request, $response) or exit(); // 実行 (偽となる値が返されたら終了、それ以外の場合は出力をAppに任せる)
			} else {
				throw new Exception('Routeのハンドラ指定に誤りがあります');
			}
		}
		// 対応するページコントローラ取得
		$controller = $this->getPageController($path);
		if ($controller === null) { // 対応するコントローラもビューも無い場合
			if (AUTO_TRAILING_SLASH && $request->isGet()) { // GETリクエストの場合のみ、末尾のスラッシュ有無を補完して再度チェック
				$_path = $path[\strlen($path)-1] === '/' ? \rtrim($path, '/') : $path.'/';
				if ($this->getPageController($_path) !== null) { // 利用できるページなら
					$query = (string)$request->url('query');
					$response->redirect(SITE_TOP.\ltrim($_path, '/').(\strlen($query) ? '?'.$query : '')); // リダイレクト
					exit();
				}
			}
			// 404ページを返して終了
			self::$container['DefaultPageController']->renderByStatusCode(404) ; // デフォルトコントローラを使用して描画
			return;
		}
		// ページコントローラの処理
		$controller->callMain();
	}

	// 対応するコントローラを取得
	// $path: ルートからの相対パス
	public function getPageController(string $path): ?PageController {
		$view = self::$container->get('ViewController'); // (memo: 通常、PageControllerで使用するViewControllerはここで最初にインスタンス化され、ViewControllerのコンストラクタでViewPackageもインスタンス化されるので、パッケージの選定もこの時点で行われる)
		$controller_path = null; // コントローラファイルのパス (PAGE_PATHからの相対)
		$view_path = null; // テンプレートファイルのパス (VIEW_PATHからの相対)
		$path = \ltrim($path, '/'); // 先頭のスラッシュ削除
		// 利用するページコントローラとテンプレートの決定
		$path_len = \strlen($path);
		if (!$path_len || $path[$path_len - 1] === '/') { // 空(root)もしくは末尾がスラッシュの場合
			$_c = $path.static::DIRECTORY_INDEX.'.php'; // aaa/bbb/ccc/index.php
			$_v = $path.static::DIRECTORY_INDEX.'.'.VIEW_EXT;
		} else {
			$_c = $path.'.php'; // aaa/bbb/ccc.php
			$_v = $path.'.'.VIEW_EXT;
		}
		if (\is_file(PAGE_PATH.$_c)) { // コントローラファイルがあれば利用
			$controller_path = $_c;
			if ($view->existsTemplate($_v)) { // テンプレートファイルがあれば利用
				$view_path = '/'.$_v;
			}
		} elseif ($this->isAccessibleDirect($_v) && $view->existsTemplate($_v)) { // 直接利用できるテンプレートファイルがあれば利用
			if ($path_len > 0) {
				$_p = \strrpos($path, '/', -1);
				$_c = ($_p === false ? '' : \substr($path, 0, $_p).'/').self::DEFAULT_PAGE_CONTROLLER_FILE_NAME.'.php';
				if (\is_file(PAGE_PATH.$_c)) { // 同階層にデフォルトコントローラファイルがあれば利用
					$controller_path = $_c;
				}
			}
			$view_path = '/'.$_v;
		}
		return self::$container->factory('PageController', $controller_path, $view_path);
	}

	// 直接アクセスできるテンプレートかどうか (ドットで始まるファイルは直接アクセス不可)
	public function isAccessibleDirect(string $path): bool {
		$basename = \basename($path);
		return isset($basename[0]) && $basename[0] !== '.';
	}

	// Route登録 (総入れ替え)
	public function setRoute(array $routes): self {
		self::$container['Router']->set($routes);
		return $this;
	}

	// HTTPミドルウェア登録
	public function addMiddleware(HttpMiddlewareInterface $middleware): self {
		self::$container['Middleware']->add($middleware);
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
			'Debugger' => DebuggerInterface::class, 
			'Request' => Request::class, 
			'Response' => Response::class, 
			'Router' => Router::class, 
			'Middleware' => Middleware::class, 
			'ViewPackage' => ViewPackage::class, 
			'ViewController' => ViewController::class, 
			'DefaultPageController' => PageController::class, 
			'PageController' => PageController::class, 
			'Template' => ViewController::class, 
			'Mail' => Mail::class, 
		])->protect('App', 'AppLog') // 上書き禁止
		// 登録
		->set('App', $this) // 自身
		->set('Setting', fn(Container $c) => new Setting(CONFIG_PATH, ENV_ID)) // 設定
		->set('Logger', fn(Container $c, array $setting) => new Logger($setting), false) // ロガー
		->set('AppLog', fn(Container $c) => $c->factory('Logger', $c['Setting']['log'])) // アプリケーションログ
		->set('ErrorHandler', fn(Container $c) => new ExceptionHandler($c)) // エラーハンドラ(例外ハンドラ)
		->set('Debugger', fn(Container $c) => new Debugger($c)) // デバッガ
		->set('Request', fn(Container $c) => new Request()) // HTTPリクエスト
		->set('Response', fn(Container $c) => new Response()) // HTTPレスポンス
		->set('Router', fn(Container $c) => new Router($c['Setting']['router'] ?? null)) // ルータ
		->set('Middleware', fn(Container $c) => new Middleware($c)) // HTTPミドルウェア
		->set('ViewPackage', fn(Container $c) => new ViewPackage($c)) // ビューパッケージマネージャ
		->set('ViewController', fn(Container $c, ?array $setting = null) => new ViewController($c, $setting)) // ビューコントローラ
		->set('DefaultPageController', fn(Container $c, ?string $view_path = null) => new PageController($c, $view_path)) // デフォルトページコントローラ
		->set('PageController', function(Container $c, ?string $controller_path = null, ?string $view_path = null) { // ページコントローラ
			if ($controller_path === null) {
				if ($view_path === null) { // ページもビューも指定がない場合
					return null;
				}
				return $c->get('DefaultPageController', $view_path); // ビューのみ指定の場合はデフォルトページコントローラを返す
			}
			// ページとビュー両方の指定がある場合
			require_once PAGE_PATH.$controller_path; // コントローラクラスファイルの読み込み
			$class_name = static::CONTROLLER_CLASS_NAME;
			return new $class_name($c, $view_path);
		})
		->set('Template', fn(Container $c, string|array $setting) => $c->factory('ViewController', \is_string($setting) ? ['package_name' => $setting] : $setting), false) // テンプレート (パッケージ名固定のビューコントローラ) (メールなどで利用)
		->set('Mail', fn(Container $c) => new Mail($c['Setting']['mail']), false); // メール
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
		return self::$container->get($name);
	}

	// コンテナ内にサービス登録
	public function __set(string $name, mixed $value): void {
		self::$container->set($name, $value);
	}

	// 単体テスト実行
	public function tests(): void {
		if ((int)\ini_get('zend.assertions') !== 1) {
			throw new \Error('zend.assertionsが有効になっていません');
		}
		$files = \glob(TEST_PATH.'*.php');
		print '<p>Start tests</p>'.\PHP_EOL;
		if (\is_array($files)) {
			foreach ($files as $val) {
				if (\is_file($val)) {
					require $val;
				}
			}
		}
		print '<p>Complete</p>'.\PHP_EOL;
	}

}

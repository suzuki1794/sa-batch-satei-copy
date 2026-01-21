<?php
/*
ページコントローラの基底クラス
ビューファイルしか無い場合のデフォルトコントローラとしても使われる
*/
namespace Wm;

use const Wm\ENV_ID, Wm\SITE_TOP, Wm\APP_ENC, Wm\SITE_NAME;
use const Wm\VIEW_EXT, Wm\ERROR_VIEW_DIR;
use Wm\Container;
use Wm\Http\Request;
use Wm\Http\Response;
use Wm\ViewController;
use Wm\ViewPackage;

class AbortPageController extends \Exception {} // mainメソッド配下の処理を中断する場合に投げる

class PageController {

	public const string ACTION_METHOD_PARAM_NAME = 'action'; // アクションメソッドに利用するパラメータ名
	public const ?array ALLOW_ACTION_METHODS = null; // 許可するアクションメソッド [{アクション} => {メソッド名}, ...]

	protected Container $container;
	protected Request $request, $req;
	protected Response $response, $res;
	protected ViewController $view;
	protected ?ViewPackage $view_pkg;
	protected ?string $template_short_path = null; // デフォルトで使用するテンプレートのパス (パッケージ名を含まない相対パス)
	protected ?string $template_short_dir = null; // $template_short_pathのディレクトリ部分
	protected string $self_path; // 自身のパス (REQUEST_URIのパス部分)
	protected bool $skip_main = false; // mainメソッドの実行をスキップするか
	protected string $page_title; // ページタイトル (継承先でセット)

	// コンストラクタ
	public function __construct(Container $container, ?string $template_short_path = null) {
		$this->container = $container;
		$this->request = $container['Request'];
		$this->response = $container['Response'];
		$this->req =& $this->request; // 省略形
		$this->res =& $this->response; // 〃
		$this->view = $container->factory('ViewController'); // (コントローラ毎に持たせるのでfactory)
		$this->view_pkg = $this->view->getViewPackage(); // (ViewPackageは直接factoryせずViewControllerが生成したインスタンスを利用する)
		$this->setTemplate($template_short_path);
		// 基本的な情報をプロパティにセット
		$this->self_path = $this->request->url('path'); // REQUEST_URIのパス部分
		// 基本的なパラメータをテンプレートにセット
		$this->setViewParams();
		// 初期処理呼び出し
		try {
			$this->init();
		} catch (AbortPageController $e) {
			// init()配下で処理を中断したい場合はexit()せずにAbortPageControllerを投げる
			$this->skip_main = true;
		}
	}

	// 基本的なパラメータをテンプレートにセット
	protected function setViewParams(): void {
		$this->view->set([
			'ENV_ID' => ENV_ID, 
			'PAGE' => $this, // 自身のインスタンス
			'VIEW' => $this->view, // ViewControllerのインスタンス
			'TOP' => SITE_TOP, // トップページのパス
			'SELF_PATH' => $this->self_path, // 自身のパス
			'CHARSET' => APP_ENC, // サイト全体のエンコーディング
			'REMOTE_ADDR' => $this->request->getRemoteAddr(), 
			'SITE_NAME' => SITE_NAME, // サイト名
			'PAGE_TITLE' => $this->page_title ?? null, // ページのタイトル
		]);
	}

	// 初期処理 (継承先で実装)
	public function init() {}

	// メイン処理
	protected function main() {
		if ($this->template_short_path !== null) { // テンプレートが指定されていたら
			$this->write($this->view->render($this->template_short_path)); // テンプレートを描画してレスポンスボディに書込
		}
	}

	// メイン処理呼出
	public function callMain(): self {
		if (!$this->skip_main) {
			$method = 'main';
			if (static::ALLOW_ACTION_METHODS !== null) { // アクションメソッドの定義がある場合
				$action = $this->request->input(static::ACTION_METHOD_PARAM_NAME);
				if ($action !== null && $action !== '' && \array_key_exists($action, static::ALLOW_ACTION_METHODS)) {
					if (\is_string(static::ALLOW_ACTION_METHODS[$action])) { // 代替メソッドが指定されている場合
						$action = static::ALLOW_ACTION_METHODS[$action];
					} elseif (!static::ALLOW_ACTION_METHODS[$action]) { // 偽と評価される値の場合は許可しない (未指定と同じ)
						$action = null;
					} // 真と評価される値の場合はアクション名をそのままメソッド名とする
					if ($action !== null && \method_exists($this, $action)) {
						$method = $action;
					}
				}
			}
			try {
				$this->{$method}();
			} catch (AbortPageController $e) {
				// main()配下で処理を中断したい場合はexit()せずにAbortPageControllerを投げる
				// (ミドルウェアの遷移を止めないように)
				// (中断したいだけなので何もしない)
			}
		}
		return $this;
	}

	// レスポンスボディに書込
	public function write(string $str): self {
		$this->response->write($str);
		return $this;
	}

	// 指定されたテンプレートでレスポンスボディを上書き
	public function overwrite(string $short_path): self {
		$this->response->body($this->view->render($short_path));
		return $this;
	}

	// レスポンスステータスをセット
	public function status(int $status_code): self {
		$this->response->status($status_code);
		return $this;
	}

	// リダイレクト
	public function redirect(string $url, int $status_code = 302): void {
		$this->response->redirect($url, $status_code);
		exit();
	}

	// エラー系のページを描画 (レスポンスボディを上書き)
	public function renderByStatusCode(int $status_code): self {
		if ($this->response->type() === Response::TYPE_JSON) { // JSONの場合
			if (\array_key_exists($status_code, Response::HTTP_CODES)) {
				$this->response->data(['error' => (string)$status_code.' '.Response::HTTP_CODES[$status_code]]);
			}
		} else { // その他(Response::TYPE_HTMLを想定)の場合
			$short_path = ERROR_VIEW_DIR.(string)$status_code.'.'.VIEW_EXT;
			if ($this->view->existsTemplate($short_path)) {
				$this->overwrite($short_path);
			}
		}
		return $this->status($status_code);
	}

	// テンプレートファイル指定
	// ▼$short_pathの補足
	// ・/で始まる場合はpkg_dirからの相対パスとして扱い、ディレクトリ部分をカレントディレクトリとして上書きセットする
	// ・/以外で始まる場合はカレントディレクトリからの相対パスとして扱う(カレントディレクトリが設定されている場合のみ)
	public function setTemplate(?string $short_path): self {
		$path = null;
		if (\strlen((string)$short_path)) {
			if ($short_path[0] === '/') { // スラッシュで始まっている場合
				$this->setTemplateDir(\substr($short_path, 0, \strrpos($short_path, '/', -1) + 1)); // ディレクトリ部分を抽出してセット (末尾はスラッシュではない前提なので第3引数を負にして高速化)
				$path = $short_path; // 指定されたパスはそのまま使用
			} else { // 相対指定の場合
				if (\strlen((string)$this->template_short_dir)) { // ディレクトリが設定されている場合
					$path = $this->template_short_dir.$short_path; // 設定されているディレクトリからの相対として扱う
				} else {
					$path = $short_path; // そのまま使用
				}
			}
		}
		$this->template_short_path = $path;
		return $this;
	}

	// テンプレートファイルのカレントディレクトリ(相対指定された場合の基準)を指定
	// $short_path_dir: pkg_dirからの相対 (aaa/bbb/)
	public function setTemplateDir(?string $short_path_dir): self {
		$this->template_short_dir = \strlen((string)$short_path_dir) ? \rtrim($short_path_dir, '/').'/' : null;
		return $this;
	}

	// セッション開始
	public function startSession(): void {
		\session_status() !== \PHP_SESSION_ACTIVE && \session_start(); // セッションが開始されていなければ開始
	}

	// アラート系の例外を投げる (本番環境では400ページが送信される)
	protected function abortForAlert(string $exception_title, mixed $detail = null, int $e_level = Exception::E_ERROR): void {
		$e = (new Exception($exception_title))->setLevel($e_level)->setStatusCode(400);
		$detail !== null && $e->addDetail('aborted', $detail);
		throw $e;
	}

	// container取得
	public function container(): Container {
		return $this->container;
	}

	// request取得
	public function request(): Request {
		return $this->request;
	}

	// response取得
	public function response(): Response {
		return $this->response;
	}

	// (デバッグ用)
	public function dump(...$vars): self {
		$this->container['Debugger']->dump(...$vars);
		return $this;
	}

}

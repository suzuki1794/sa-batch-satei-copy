<?php
/*
標準で登録される例外ハンドラ
*/
namespace Wm;

use Wm\Interfaces\ExceptionHandlerInterface;
use Wm\Container;
use Wm\Exception;

class ExceptionHandler implements ExceptionHandlerInterface {

	protected Container $container;
	protected $prev_exception_handler = null;
	protected $prev_error_handler = null;

	public function __construct(Container $container) {
		$this->container = $container;
	}

	// ハンドラ登録
	public function register(): void {
		// 現在のハンドラを保存して自身をハンドラとして登録
		$this->prev_exception_handler = \set_exception_handler([$this, 'handleExection']);
		$this->prev_error_handler = \set_error_handler([$this, 'handleError']);
	}

	// ハンドラ解除(復帰)
	public function unregister(): void {
		// 登録前のハンドラに戻す
		\set_exception_handler($this->prev_exception_handler);
		\set_error_handler($this->prev_error_handler);
	}

	// 例外捕捉時の処理
	// ※この中で投げられた例外は標準ハンドラで処理される(エラーとして処理される)ことを確認済み(php7.3)
	public function handleExection(\Throwable $e) {
		$this->container['AppLog']->write($e); // ログ書込
		$e_level = null;
		// Sorryページに置き換え
		if (!\IS_CONSOLE) {
			while (\ob_get_level()) { \ob_end_clean(); } // 全階層のバッファをクリア
			if ($e instanceof Exception) {
				$status_code = $e->getStatusCode();
				$view_path = $e->getViewPath() ?? null;
				$e_level = $e->getLevel();
			} else {
				$status_code = 500;
				$view_path = null;
			}
			// デフォルトコントローラを使用して描画
			if ($view_path !== null) {
				$this->container->get('DefaultPageController', $view_path)->main();
			} else {
				$this->container->get('DefaultPageController')->renderByStatusCode($status_code);
			}
			$this->container['Response']->send($status_code); // 指定されたHTTPコードでレスポンスを送信
		}
		// 標準エラーログ書込
		if ($e_level !== null && $e_level < Exception::E_ERROR) { // エラー未満の場合は独自ログ書式("PHP Fatal error"を避ける)
			\error_log((isset(Exception::E_LEVELS[$e_level]) ? Exception::E_LEVELS[$e_level].': ' : '').(string)$e);
		} else {
			throw $e; // 投げ直して標準ハンドラに任せる (IS_DEVELOPER_MODEでなければエラーは表示されない)
		}
	}

	// エラー捕捉時の処理 (※E_ERRORやE_PARSEはError(Throwable)が投げられるのでここは呼ばれない)
	public function handleError(int $errno, string $errstr, string $errfile , int $errline) {
		throw (new Exception($errstr)) // 例外に変換して投げる
			->setLevel(match($errno) {
				\E_WARNING => Exception::E_WARNING, 
				\E_NOTICE => Exception::E_NOTICE, 
				default => Exception::E_ERROR, 
			})
			->setFile($errfile)
			->setLine($errline)
			->addDetail('errno', $errno);
	}

}

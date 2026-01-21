<?php
/*
標準エラーハンドラの代わりにWhoopsを利用すするためのラッパー
*/
namespace App;

use Wm\ExceptionHandler;
use Wm\Container;
use Wm\Http\Response;

class WhoopsWrapper extends ExceptionHandler {

	protected \Whoops\Run $whoops;
	protected Response $response;

	public function __construct(Container $container) {
		parent::__construct($container);
		$this->whoops = new \Whoops\Run;
		$this->whoops->allowQuit(false);
		$this->whoops->writeToOutput(false);
		$this->response = $this->container['Response'];
	}

	public function handleExection(\Throwable $e) {
		$this->container['Setting']['debug']['log_exception'] && $this->container['AppLog']->write($e); // ログ書込
		$is_json = $this->response->type() === $this->response::TYPE_JSON;
		$handler = $is_json ? new \Whoops\Handler\JsonResponseHandler : new \Whoops\Handler\PrettyPageHandler;
		if (!\IS_CONSOLE) {
			$this->whoops->pushHandler($handler);
			$data = $this->whoops->handleException($e);
			$status_code = $e instanceof \Wm\Exception ? $e->getStatusCode() : 500;
			if ($is_json) {
				$this->response->data(\json_decode($data, true))->send($status_code);
			} else {
				$this->response->write($data)->send($status_code);
			}
		} else {
			throw $e;
		}
	}

	// エラー捕捉時の処理
	public function handleError(int $errno, string $errstr, string $errfile , int $errline) {
		$message = match($errno) {
			\E_ERROR => 'ERROR', 
			\E_WARNING => 'WARNING', 
			\E_NOTICE => 'NOTICE', 
			default => '[errno:'.$errno.']'
		}.': '.$errstr.' in '.$errfile.' on line '.$errline;
		$this->container['Setting']['debug']['log_exception'] && $this->container['AppLog']->write($message); // ログ書込
		if (!\IS_CONSOLE) {
			$this->whoops->pushHandler(new \Whoops\Handler\PrettyPageHandler);
			$html = $this->whoops->handleError($errno, $errstr, $errfile, $errline);
			$this->response->write($html)->send();
		} else {
			echo $message.\PHP_EOL;
		}
	}

}

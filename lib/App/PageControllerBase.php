<?php
/*
ページのベースとなるページコントローラ
*/
namespace App;

use Wm\AbortPageController;
use App\Model\Maintenance;
//use Wm\Http\Session;

class PageControllerBase extends \Wm\PageController {

	const CSP_HEADER_DEFAULT_STRING = "default-src 'self' 'unsafe-inline'; script-src 'self' 'unsafe-inline'; connect-src 'self'; img-src * data:; block-all-mixed-content;";

	public const bool ENABLE_MAINTENANCE = true; // メンテナンスチェックを無効化したい場合は継承先でfalseをセット

	protected array $setting;

	public function init() {
		self::CSP_HEADER_DEFAULT_STRING !== null && $this->response->header('Content-Security-Policy', self::CSP_HEADER_DEFAULT_STRING);
		parent::init();
		$this->setting = $this->container['Setting']->read();
		// メンテナンス情報確認(クラウドの)
		if (static::ENABLE_MAINTENANCE) {
			$maintenance = new Maintenance($this->container);
			if ($maintenance->inMaintenance()) {
				$this->inMaintenance($maintenance);
			}
		}
//		Session::start();
	}

	// メンテナンス中の場合の処理
	protected function inMaintenance(Maintenance $maintenance): void {
		// メンテナンス画面に切り替え
		$this->view->set('maintenance_schedule', $maintenance->get());
		$this->overwrite('/.maintenance.twig')->status(503);
		throw new AbortPageController(); // (main処理スキップ)
	}

	// デバッグログ書き込み
	protected function dlog(string $message, mixed $detail = null): void {
		if ($this->setting['debug']['log']['enabled']) {
			$this->container['DebugLog']->write($message, $detail, ['level' => 0]);
		}
	}

}

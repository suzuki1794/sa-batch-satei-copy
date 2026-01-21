<?php
/*
コンソールコマンドの基底クラス
*/
namespace App;

use Wm\Logger;

abstract class CommandController extends \Wm\CommandController {

	protected array $setting;
	protected Logger $report_log; // バッチログ
	protected ?float $start_mtime = null;

	// 初期処理
	public function init() {
		parent::init();
		$this->report_log = $this->container->factory('Logger', $this->container['Setting']['job']['log']);
		$this->setting = $this->container['Setting']->read();
	}

	// 開始＆完了マーカー (ログ用)
	protected function logMarker(?string $title = null): string {
		if ($this->start_mtime === null) {
			$this->start_mtime = (float)\microtime(true);
			return '--------> '.$title.PHP_EOL.'-> 開始: '.$this->mdate($this->start_mtime).PHP_EOL;
		}
		$end = \microtime(true);
		$diff = $end - $this->start_mtime;
		$this->start_mtime = null;
		return '-> 終了: '.$this->mdate($end).' (処理時間: '.\round($diff, 3).' sec)'.PHP_EOL;
	}

	// ミリ秒まで含めたdate
	public function mdate(int|float|null $mtime = null, string $format = 'Y/m/d H:i:s.'): string {
		!$mtime && $mtime = \microtime(true);
		return \date($format, (int)($mtime)).\sprintf('%03d', ($mtime - (int)($mtime)) * 1000);
	}

	// デバッグログ書き込み
	protected function dlog(string $message, mixed $detail = null): void {
		if ($this->setting['debug']['log']['enabled']) {
			$this->container['DebugLog']->write($message, $detail, ['level' => 0]);
		}
	}

}

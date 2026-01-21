<?php
/**
 * 処理中のままの査定依頼を必要に応じて中断
 * (1時間に1回程度実行)
 */
use App\Model\S01;

class CommandController extends App\CommandController {

	protected S01 $model;

	public function init() {
		parent::init();
		$this->model = new S01($this->container);
	}

	public function __invoke() {
		$log = '['.date('H:i:s').'] check queue: ';
		$num = $this->model->cleanRunningRequest();
		if ($num !== false && $num > 0) {
			$log .= '中断されたキュー数: '.$num;
		} else {
			$log .= 'no action';
		}
		$this->report_log->plain($log); // ログに記録
	}

}

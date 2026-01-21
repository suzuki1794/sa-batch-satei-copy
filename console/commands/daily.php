<?php
/*
各種日次処理
*/
use App\Model\S01;

class CommandController extends App\CommandController {

	protected S01 $model;

	public function init() {
		parent::init();
		$this->model = new S01($this->container);
	}

	public function __invoke() {
		// 一時ファイルのクリーンアップ
		$log = PHP_EOL.$this->logMarker('一時ファイルのクリーンアップ');
		$num = $this->model->cleanTempFiles(S01::TEMP_FILE_EXPIRE_DAYS);
		$log .= ($num === false ? '[失敗]' : '削除されたファイル数: '.$num).PHP_EOL;
		$log .= $this->logMarker();

		// 結果データファイルのクリーンアップ
		$log .= PHP_EOL.$this->logMarker('結果データファイルのクリーンアップ');
		$num = $this->model->cleanOutputFiles(S01::OUTPUT_FILE_EXPIRE_DAYS);
		$log .= ($num === false ? '[失敗]' : '削除されたファイル数: '.$num).PHP_EOL;
		$log .= $this->logMarker();

		// 結果データのクリーンアップ
		$log .= PHP_EOL.$this->logMarker('結果データのクリーンアップ');
		$nums = $this->model->cleanValuationResults(S01::RESULT_DATA_EXPIRE_DAYS);
		$log .= '削除された結果データ数(BAT): '.$nums['bat'].PHP_EOL;
		$log .= '削除された結果データ数(API): '.$nums['api'].PHP_EOL;
		$log .= $this->logMarker();

		// ログに記録
		$this->report_log->plain($log);
	}

}

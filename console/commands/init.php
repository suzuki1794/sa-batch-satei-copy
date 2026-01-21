<?php
/*
入力CSVファイルの検証と査定レコード作成、査定処理の呼び出し
csv → bat_s01_valuation
*/
use App\AppException;
use App\Model\S01;
use function Wm\is_digit;

class CommandController extends App\CommandController {

	protected S01 $model;

	public function init() {
		parent::init();
		$this->model = new S01($this->container);
	}

	public function __invoke() {
		if (empty($this->args[0]) || !is_digit($this->args[0])) {
			throw new AppException('査定要求IDが指定されていません');
		}
		$request_id = (int)$this->args[0];
		$this->dlog('input csv', ['request_id' => $request_id]);
		try {
			// 入力CSVファイルの各行を検証して査定レコードを作成
			$this->model->saveInputRowsFromCsv($request_id);
		} catch (\Exception $e) {
			$this->model->updateRequest($request_id, ['status' => -9]); // (-9:異常終了)
			throw $e;
		}
		// 査定実行 (査定コマンドをバックグラウンドで呼び出して自身は終了)
		$pid = $this->model->executeValuation();
	}

}

<?php
/*
査定処理
指定された査定要求IDのレコードを全て処理する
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
		$request_row = $this->model->getRequest($request_id);
		if (empty($request_row)) {
			throw (new AppException('査定要求が存在しませんでした'))->addDetail('request_id', $request_id);
		}
		$start_datetime = strtotime($request_row['start_date']); // (start_dateはこのスクリプトが呼ばれる直前に入る)
		if ($start_datetime === false) {
			throw (new AppException('開始日時を取得できませんでした'))->addDetail('start_date', $request_row['start_date']);
		}
		$limit_datetime = $start_datetime + 3600 * S01::VALUATION_TIME_LIMIT; // 12時間後
		$this->dlog('run valuation', ['request_id' => $request_id]);

		$i = 0;
		$j = 0;
		$broken_status = null;
		while (true) { // 全ての査定を実行
			try {
				$result = $this->model->valuateInputRow($request_id); // 査定実行(1レコードだけ)
			} catch (\Exception $e) {
				$this->model->updateRequest($request_id, ['status' => -9]); // (-9:異常終了)
				throw $e;
			}
			if ($result === null) { // 処理するレコードがもう無い(査定完了)場合は抜ける
				break;
			}
			// 特定件数の処理完了時に行う処理 (処理すべきレコードがまだある場合のみ)
			if (++$i >= S01::VALUATION_CHUNK_SIZE) {
				if ($this->model->getOperationRequest($request_id) === 1) { // キャンセル要求が出ていたら終了
					$broken_status = -8; // (-8:ユーザ操作による中止)
					$this->dlog('cancel valuation (user request)', ['request_id' => $request_id]);
					break; // 中断(while)
				} elseif (time() > $limit_datetime) { // 開始から12時間経過していたら強制終了
					$broken_status = -1; // (-1:処理時間超過)
					$this->dlog('cancel valuation (time limit)', ['request_id' => $request_id]);
					break; // 中断(while)
				}
				$i = 0; // リセット
			}
			if (++$j >= S01::DB_CONNECTION_CHUNK_SIZE) {
				$this->model->closeDb(); // 一旦DBから切断 (サーバ側の同じプロセスを長時間占有しないように一旦切断して再接続させる)
				$j = 0; // リセット
			}
		}

		if ($broken_status !== null) { // 中断された場合
			$this->model->updateRequest($request_id, ['status' => $broken_status]); // 状態更新
		} else { // 全ての査定の実行が完了した場合
			$complete_status = $this->model->getCompleteStatus($request_id); // 完了状況を判定
			if ($complete_status === false) {
				throw (new AppException('査定レコードが見付かりませんでした'))->addDetail('request_id', $request_id);
			}
			if ($complete_status !== null) { // 全ての査定が完了している場合
				try {
					if ($this->model->createOutputCsv($request_id, true) === false) { // CSV(ZIP)ファイル作成
						throw (new AppException('査定結果CSV(ZIP)ファイルの作成に失敗しました'))->addDetail('request_id', $request_id);
					}
				} catch (\Exception $e) {
					$this->model->updateRequest($request_id, ['status' => -9]); // (-9:異常終了)
					throw $e;
				} 
				$this->model->updateRequest($request_id, [ // 状態更新
					'status' => $complete_status, 
					'output_filename' => S01::getOutputFileName($request_id).'.zip', 
					'complete_date' => date('Y/m/d H:i:s')
				]);
			} else {
				throw (new AppException('査定処理が完了しませんでした'))->addDetail('detail', ['request_id' => $request_id, 'complete_status' => $complete_status]);
			}
		}

		// 次のキューを実行 (valuateコマンドをバックグラウンドで呼び出して自身は終了)
		$this->model->executeValuation();
	}

}

<?php
/**
 * 査定結果取得 (API版)
 */
use App\Model\S01;

class PageController extends App\PageControllerBaseS01Api {

	public const bool ENABLE_MAINTENANCE = false; // メンテナンスチェックを無効化

	public function main() {
		$request_id = (int)$this->request->get('id');

		// 結果データを取得
		$row = $this->model->getApiOutputRow($request_id);
		if (!isset($row[array_key_first(S01::API_OUTPUT_COLUMNS)])) {
			$this->renderByStatusCode(400);
			return;
		}

		// APIの仕様に合わせて変換(キー名)
		$output = array_fill_keys(array_values(S01::API_OUTPUT_COLUMNS), null); // 値が空の入力配列
		foreach (S01::API_OUTPUT_COLUMNS as $key1 => $key2) {
			if (array_key_exists($key1, $row)) {
				$output[$key2] = $row[$key1];
			}
		}

		$result = [
			'state' => 'OK', 
			'data' => $output, 
		];

		$this->json($result);
		parent::main();
	}

}

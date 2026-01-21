<?php
/**
 * 査定 (API版)
 */
use App\AppException;
use App\Model\S01;
use Wm\AbortPageController;
use function Wm\is_empty;

class PageController extends App\PageControllerBaseS01Api {

	public const bool ENABLE_MAINTENANCE = false; // メンテナンスチェックを無効化

	public function main() {
		// 入力
		$data = (string)$this->request->post('data');
		if (is_empty($data)) {
			$this->responseError('failed', '入力データがありません');
		}
		$input_json = json_validate($data) ? json_decode($data, true) : false;
		if (!is_array($input_json)) {
			$this->renderByStatusCode(400);
			return;
		}

		// バッチ版の仕様に合わせて変換(入力配列のキー名)
		$input = array_fill_keys(S01::INPUT_CSV_COLUMNS, null); // 値が空の入力配列
		foreach (S01::INPUT_CSV_COLUMNS as $key) {
			if (array_key_exists($key, S01::API_INPUT_COLUMNS) && isset($input_json[S01::API_INPUT_COLUMNS[$key]])) {
				$input[$key] = $input_json[S01::API_INPUT_COLUMNS[$key]];
			}
		}

		// 査定準備
		$input['re_id'] ??= 1; // 指定がない場合は1をセット (旧APIのnoに相当する項目)
		$input = $this->model->normalizeInputRow($input); // 各項目の値を正規化
		$validation_result = $this->model->validateInputRow($input, true); // 各項目の値を検証
		if ($validation_result !== true) {
			$first_error = reset($validation_result);
			$this->responseError('invalid_request', $first_error, ['errors' => $validation_result], 200);
		}
		$input['input_row'] = null;
		$input['validation_result'] = true;

		$request_id = $this->model->genApiRequestId(); // 査定ID発行
		if ($this->model->saveInputRows($request_id, [$input], true) === false) { // 査定レコードとして保存
			$this->responseError('failed_update', '査定レコードの登録に失敗しました');
		}

		// 査定処理実行
		if ($this->model->valuateInputRow($request_id, true) === false) {
			$this->responseError('failed', '査定処理に失敗しました');
		}

		// 結果データを取得
		$row = $this->model->getApiOutputRow($request_id);
		if (!isset($row[array_key_first(S01::API_OUTPUT_COLUMNS)])) {
			$this->responseError('failed_get', '査定結果の取得に失敗しました');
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

	// エラーの場合の処理 (旧APIに書式を合わせるため、継承元のメソッドを上書き)
	public function responseError(?string $error = null, ?string $message = null, mixed $detail = null, ?int $status_code = null, bool $abort = true): void {
		$error_type = \array_key_exists($error, static::ERROR_TYPES) ? $error : null;
		$status_code ??= $error_type !== null ? static::ERROR_TYPES[$error_type][0] : 400;
		$data = [
			'state' => 'error', 
			'detail' => null, 
			'error' => [ // (これは旧APIには無い)
				'type' => $error_type !== null ? static::ERROR_TYPES[$error_type][1] : $error
			], 
		];
		if (\strlen((string)$message)) {
			$data['error']['message'] = $message;
		} elseif (\strlen((string)$error_type)) {
			$data['error']['message'] = static::ERROR_TYPES[$error_type][2];
		}
		$data['detail'] = $data['error']['message'];
		if ($detail !== null) {
			$data['error']['detail'] = $detail;
		}
		if ($abort) {
			$this->json($data)->status($status_code);
			throw new AbortPageController; // コントローラの処理を中断
		} else {
			$this->json($data)->status($status_code)->send();
		}
	}

}

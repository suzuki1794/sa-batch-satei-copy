<?php
/*
APIのベースとなるページコントローラ
*/
namespace App;

use Wm\AbortPageController;
use Wm\Http\Response;
use App\Model\Maintenance;

class PageControllerBaseApi extends PageControllerBase {

	const CSP_HEADER_DEFAULT_STRING = null;
	const array ERROR_TYPES = [
//		'unauthorized' => [401, 'unauthorized', '認証が必要です'], 
		'forbidden' => [403, 'forbidden', 'アクセスが拒否されました'], 
//		'invalid_client' => [401, 'invalid_client', 'クライアント認証失敗'], 
		'invalid_request' => [400, 'invalid_request', 'パラメータ指定誤り'], 
		'failed' => [400, 'failed', '処理失敗'], 
		'failed_get' => [400, 'failed_get', 'データ取得失敗'], 
		'failed_update' => [400, 'failed_update', 'データ更新失敗'], 
		'in_maintenance' => [503, 'in_maintenance', 'メンテナンス中'], 
		'db_query_failed' => [500, 'db_query_failed', 'サーバ内部エラー(DBクエリ失敗)'], 
		'server_error' => [500, 'server_error', 'サーバ内部エラー(その他)'], 
	];

	public function init() {
		$this->response->type(Response::TYPE_JSON);
		parent::init();
	}

	public function main() {
		// (parent::main()をコールしない) (=ビューによる描画をしない)
	}

	// メンテナンス中の場合の処理
	protected function inMaintenance(Maintenance $maintenance): void {
		// メンテナンスレスポンスに切り替え
		$this->responseError('in_maintenance');
	}

	// 成功レスポンス用データ作成
	public function buildData(mixed $data = null): array {
		return [
			'success' => true, 
			'data' => $data, 
		];
	}

	// データをjsonとしてレスポンスにセット
	public function json(array $data): Response {
		return $this->response->data($data);
	}

	// エラーの場合の処理
	public function responseError(?string $error = null, ?string $message = null, mixed $detail = null, ?int $status_code = null, bool $abort = true): void {
		$error_type = \array_key_exists($error, static::ERROR_TYPES) ? $error : null;
		$status_code ??= $error_type !== null ? static::ERROR_TYPES[$error_type][0] : 400;
		$data = [
			'success' => false, 
			'error' => [
				'type' => $error_type !== null ? static::ERROR_TYPES[$error_type][1] : $error
			], 
		];
		if (\strlen((string)$message)) {
			$data['error']['message'] = $message;
		} elseif (\strlen((string)$error_type)) {
			$data['error']['message'] = static::ERROR_TYPES[$error_type][2];
		}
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

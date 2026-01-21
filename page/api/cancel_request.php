<?php
/**
 * キャンセル要求
 */
use App\AppException;

class PageController extends App\PageControllerBaseS01Api {

	public function main() {
		$request_id = (int)$this->request->get('request_id');
		try {
			if ($this->model->cancelRequest($request_id) === false) {
				throw new AppException('キャンセル要求に失敗しました');
			}
		} catch (AppException $e) {
			$this->responseError('failed', $e->getMessage());
		}
		$this->json($this->buildData(['request_id' => $request_id]));
	}

}

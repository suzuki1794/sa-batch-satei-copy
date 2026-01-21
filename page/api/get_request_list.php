<?php
/**
 * 査定要求一覧の取得
 */
class PageController extends App\PageControllerBaseS01Api {

	public function main() {
		$limit = (int)$this->request->get('limit');
		($limit <= 0 || $limit > 500) && $limit = 30;
		$rows = $this->model->getRequests(['limit' => $limit, 'detail' => true]);
		if ($rows === false) {
			$this->responseError('failed_get', 'データの取得に失敗しました');
		}
		$this->json($this->buildData($rows));
	}

}

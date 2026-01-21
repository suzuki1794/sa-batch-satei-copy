<?php
/**
 * 査定結果ダウンロード
 */
use Wm\Http\Response;
use App\Model\S01;
use const Wm\DATA_PATH;

class PageController extends App\PageControllerBaseS01 {

	public function main() {
		$request_id = (int)$this->request->get('request_id');
		if ($request_id <= 0) {
			$this->renderByStatusCode(400);
			return;
		}
		$file_name = S01::getOutputFileName($request_id).'.zip';
		$file_path = DATA_PATH.$file_name;
		if (!is_file($file_path)) {
			// 無ければ作成
			if ($this->model->createOutputCsv($request_id) === false) {
				$this->renderByStatusCode(400);
				return;
			}
		}
		if (is_file($file_path)) {
			$this->response->type(Response::TYPE_HTML);
			$this->response->header('Content-Type', 'application/zip');
			$this->response->header('Content-Disposition', 'attachment; filename="'.$file_name.'"');
			$this->response->header('Cache-Control', 'max-age=0');
			$this->response->body(file_get_contents($file_path));
			return;
		}
		$this->renderByStatusCode(404);
	}

}

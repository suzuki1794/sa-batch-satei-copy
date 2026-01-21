<?php
use App\Model\S01;

class PageController extends App\PageControllerBaseS01 {

	public function main() {
		$this->view->set('request_status_json', json_encode(S01::REQUEST_STATUS, JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));
		parent::main(); // (描画)
	}

}

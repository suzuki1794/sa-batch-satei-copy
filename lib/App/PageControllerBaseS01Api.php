<?php
/*
賃料査定系APIのベースとなるページコントローラ
*/
namespace App;

use App\Model\S01;

class PageControllerBaseS01Api extends PageControllerBaseApi {

	protected S01 $model;

	public function init() {
		parent::init();
		$this->model = new S01($this->container);
	}

}

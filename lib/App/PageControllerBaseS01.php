<?php
/*
査定系ページのベースとなるページコントローラ
*/
namespace App;

use App\Model\S01;

class PageControllerBaseS01 extends PageControllerBase {

	protected S01 $model;

	public function init() {
		parent::init();
		$this->model = new S01($this->container);
	}

}

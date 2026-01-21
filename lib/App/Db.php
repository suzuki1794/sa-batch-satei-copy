<?php
/*
DB操作 (アプリ独自にデフォルトの接続情報をセット)
*/
namespace App;

use App\App;
use App\ConsoleApp;

class Db extends \Wm\Db {

	protected static ?array $default_cinfo = null;

	public function __construct(?array $cinfo = null) {
		$cinfo ??= static::getDefaultCInfo();
		parent::__construct($cinfo);
	}

	public static function getInstance(?array $cinfo = null): self {
		$cinfo ??= static::getDefaultCInfo();
		return parent::getInstance($cinfo);
	}

	// 接続情報取得
	protected static function getDefaultCInfo() {
		if (self::$default_cinfo === null) {
			self::$default_cinfo = !IS_CONSOLE ? App::service('Setting')['db']['default'] : ConsoleApp::service('Setting')['db']['default'];
		}
		return self::$default_cinfo;
	}

}

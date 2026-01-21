<?php
/*
認証機能付きページコントローラの基底クラス
*/
namespace Wm;

use Wm\Exception;
use Wm\Auth;

class PageControllerWithAuth extends PageController {

	const string AUTH_SERVICE_NAME = 'Auth'; // 利用する認証サービスの名前 (Container内の名前)
	const int AUTH_TYPE = Auth::AUTH_TYPE_ANY; // 認証タイプのデフォルト (継承先で変更)

	protected Auth $auth; // 認証クラス
	protected ?int $authed_level; // 認証結果(認証レベル)

	// 初期処理
	public function init() {
		parent::init();
		if (!isset($this->container[static::AUTH_SERVICE_NAME])) {
			throw new Exception('認証サービス('.static::AUTH_SERVICE_NAME.')が登録されていません');
		}
		$this->auth = $this->container[static::AUTH_SERVICE_NAME];
		$this->auth(static::AUTH_TYPE); // 認証
		$this->view->set('AUTH', $this->auth); // ビューから参照できるように登録
	}

	// 認証処理
	public function auth(int $auth_type, bool $force = false): int {
		$this->authed_level = $this->auth->auth($auth_type, $force); // 認証して結果を保存
		return $this->authed_level;
	}

	// ログアウト処理
	public function logout() {
		$this->auth->logout();
		$this->authed_level = 0; // ページコントローラ内の認証結果もリセット
	}

	// 認証結果
	public function authed(): bool {
		return $this->authed_level > AUTH::AUTH_LEVEL_0;
	}

	// 再認証処理 (ビューから利用)
	public function requireAuth(string $auth_type = 'must'): int {
		return $this->auth($auth_type === 'force' ? Auth::AUTH_TYPE_FORCE : Auth::AUTH_TYPE_MUST, true); // 'force'以外は'must'として扱う
	}

}

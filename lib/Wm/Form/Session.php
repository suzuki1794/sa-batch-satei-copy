<?php
/*
フォームセッション管理

セッション内の配列要素の構造
@form => [
	states => [
		state1 => [
			token => CSRFトークン, 
			vals => [項目名1 => 値1, ...], 
			atts => [属性名1 => 属性値1, ...], 
		], 
		state2 => [
		...
*/
namespace Wm\Form;

use Wm\Http\Session as HttpSession;
use function Wm\gen_token;

class Session {

	const string DEFAULT_SESSION_KEY = '@form';
	const string DEFAULT_STATE_KEY = 'state'; // 状態保存に使用するkeyのデフォルト
	const int DEFAULT_TOKEN_SIZE = 48; // CSRFトークンのデフォルトの文字数

	protected string $session_key; // セッション変数内で使用するkey
	protected string $state_key; // 状態保存のrootに使用するkey
	protected array $states; // $_SESSION['@form']['states']への参照
	protected array $state; // $_SESSION['@form']['states'][state_key]への参照
	protected int $token_size; // CSRFトークンの文字数

	// コンストラクタ
	public function __construct(array $settings = []) {
		$this->session_key = $settings['session_key'] ?? static::DEFAULT_SESSION_KEY;
		$this->state_key = $settings['state_key'] ?? static::DEFAULT_STATE_KEY;
		$this->token_size = $settings['token_size'] ?? static::DEFAULT_TOKEN_SIZE;
		HttpSession::start(); // セッション開始
		$session =& HttpSession::getReference($this->session_key);
		!isset($session['states']) && $session['states'] = []; // まだ無ければ初期化
		$this->states = &$session['states']; // (Alias)
		!isset($this->states[$this->state_key]) && $this->states[$this->state_key] = []; // まだ無ければ初期化
		$this->state = &$this->states[$this->state_key]; // (Alias)
		empty($this->state) && $this->setToken(true); // (この時点にならないと$this->stateが無いのでresetState()もsetToken()も呼べない)
	}

	// 状態保持データ初期化
	public function resetState(): self {
		$this->states[$this->state_key] = [];
		$this->setToken(true); // CSRFトークンを再生成してセット
		return $this;
	}

	// 状態保持データ削除
	public function unsetState(): self {
		unset($this->states[$this->state_key]);
		return $this;
	}

	// 状態保持データが存在するか
	public function hasStates(): bool {
		if (!empty($this->states)) {
			foreach ($this->states as $state) {
				if (!empty($state['vals']) || !empty($state['atts'])) { // 状態保持データが1つでも存在すればtrue
					return true;
				}
			}
		}
		return false;
	}

	// 全ての状態保持データを破棄
	public function destroy(bool $force = false): bool {
		if ($force || !$this->hasStates()) { // 強制もしくは状態データが無い場合のみ破棄
			HttpSession::destroy($this->session_key);
			return true;
		}
		return false;
	}

	// CSRFトークンを生成してセット
	public function setToken(bool $regen = false): self {
		if ($regen || empty($this->state['token'])) {
			$this->state['token'] = gen_token($this->token_size);
		}
		return $this;
	}

	// セットされているCSRFトークンを取得
	public function getToken(): ?string {
		return $this->state['token'] ?? null;
	}

	// セットされているCSRFトークンと一致するか確認
	public function verifyToken(?string $token): bool {
		return isset($this->state['token']) && $token === $this->state['token'];
	}

	// 全要素の値を取得＆セット
	public function values(?array $values = null): array|null|self {
		if ($values === null) {
			return $this->state['vals'] ?? null;
		}
		$this->state['vals'] = $values;
		return $this;
	}

	// 要素の値がセットされているか
	public function hasValues(): bool {
		return !empty($this->state['vals']);
	}

	// 属性取得
	public function __get(string $name): mixed {
		return $this->state['atts'][$name] ?? null;
	}

	// 属性セット
	public function __set(string $name, mixed $value): void {
		$this->state['atts'][$name] = $value;
	}

}

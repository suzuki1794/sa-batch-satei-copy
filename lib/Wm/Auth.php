<?php
/*
認証クラス
*/
namespace Wm;

use Wm\Container;
use Wm\Http\Request;
use Wm\Http\CookieArray;
use Wm\Http\Session;
use function Wm\gen_token;
use function Wm\hash_token;
use function Wm\verify_token;

abstract class Auth {

	final public const int AUTH_TYPE_CHECK = 0; // 確認のみ (自動ログインを行わない) (ログインページやヘッダ等で使用)
	final public const int AUTH_TYPE_ANY = 1; // ログイン任意 (URLを保存しないで認証結果を返すだけ) (自動ログインは行う)
	final public const int AUTH_TYPE_MUST = 2; // ログイン必須 (未認証ならURLを保存してログインページへ) (自動ログインは行う)
	final public const int AUTH_TYPE_FORCE = 3; // ログイン必須 (MUSTに加え、自動ログインではなくパスワードによる認証が必要)
	final public const int AUTH_LEVEL_STEP = -1; // 1段階目完了 (2段階認証用)
	final public const int AUTH_LEVEL_0 = 0; // 未認証
	final public const int AUTH_LEVEL_1 = 1; // 外部認証によるログイン
	final public const int AUTH_LEVEL_2 = 2; // 自動ログイン
	final public const int AUTH_LEVEL_3 = 3; // パスワードを用いたログイン
	final public const int ACT_LOGIN = 1; // ログイン
	final public const int ACT_LOGOUT = 2; // ログアウト
	final public const int FLAG_SAVE1 = 0b001; // ログイン名保存フラグ (bit)
	final public const int FLAG_SAVE2 = 0b010; // 自動ログイン有効保存フラグ (bit)
	final public const int FLAG_SECURE_LOGIN = 0b100; // セキュアログインフラグ (bit)

	const string COOKIE_NAME = 'wman'; // Cookieに保存する際のキー
	const array COOKIE_OPTIONS = [
		'expires' => 365, // Cookieの有効期限 (単位:日)
	];
	const ?int LOGIN_SESSION_EXPIRE = null; // ログイン状態の有効期限 (単位:分) (0以下orNULLの場合はセッション依存) (セッションの有効期限もこの値以上に設定すること)
	const int LOGIN_EXPIRE = 30; // 自動ログインの有効期限 (前回のログインからの日数) (0以下の場合は自動ログイン無効)
	const string SESSION_KEY = '@authn'; // セッションに保存する際のキー
	const bool CHECK_USER_AGENT = false; // 自動ログイン時にユーザエージェントの比較を行うか
	const int DEVICE_ID_LENGTH = 8; // デバイス識別子の文字数
	const int TOKEN_LENGTH = 64; // トークンの文字数
	const int STEP_CODE_LENGTH = 6; // 2段階認証コードの文字数 (最大文字数はINTに依存)
	const int STEP_EXPIRE = 30; // 2段階認証コードの有効期限 (単位:分)
	const int USER_DATA_EXPIRE = 10; // 会員情報の自動再取得間隔 (単位:分)
	const string DEFAULT_DEVICE_ID = '_device_'; // デバイス識別子を固定する場合のデフォルト
	const ?int PASSWORD_BCRYPT_COST = 11; // password_hashのPASSWORD_BCRYPTに指定するcost値 (php8.4のデフォルトは12、それ以前は10)

	protected Container $container;
	protected array $setting = [];
	protected CookieArray $cookie; // CookieArray
	protected array $session = []; // Session
	protected ?int $authed_level = null; // 認証結果 (null: 認証チェック未実施)
	protected bool $session_eco_mode = true; // 無駄なセッション生成を抑制するか
	protected bool $allow_external_auth_for_must = true; // ログイン必須のコンテンツに対して外部認証によるログインを許容するか
	protected ?string $fixed_device_id = null; // デバイス識別子を固定にしたい場合に指定

	// コンストラクタ
	public function __construct(Container $container) {
		$this->container = $container;
		$this->setting($container['Setting']['auth']);
		$this->cookie = new CookieArray($container, static::COOKIE_NAME, $this->setting['crypt_key']);
		$this->init();
	}

	// 設定 (総入れ替え)
	public function setting(?array $setting = null): array|self {
		if ($setting === null) {
			return $this->setting;
		}
		$this->setting = [
			'pw_salt' => $setting['pw_salt'] ?? null, 
			'token_salt' => $setting['token_salt'] ?? null, 
			'crypt_key' => $setting['crypt_key'] ?? null, 
		];
		return $this;
	}

	// デバイス識別子を指定
	public function setDeviceId(?string $device_id = null): self {
		$this->fixed_device_id = $device_id !== null && \strlen($device_id) ? $device_id : static::DEFAULT_DEVICE_ID;
		return $this;
	}

	// アプリの独自処理用 (継承先で実装)
	// ※ コンストラクタの最後に呼ばれる
	// ※ もっと複雑な制御が必要な場合はこのメソッドは利用せずコンストラクタ自体を置き換える
	protected function init() {}

	// セッション開始
	protected function startSession(?int $auth_type = null): bool {
		// 無駄なセッション生成を防ぐための措置
		// 任意認証でセッションIDが無い場合(ただし自動ログインの前提条件を満たしている場合を除く)は新たにセッションを開始しない(未認証となる)
		if ($this->session_eco_mode // セッション抑制機能が有効
			&& ($auth_type === self::AUTH_TYPE_CHECK || $auth_type === self::AUTH_TYPE_ANY) // 認証タイプが[確認]もしくは[任意]
			&& !isset($_COOKIE[\session_name()]) // CookieにセッションIDが無い
			// 以下、自動ログインの前提条件、の否定
			&& !((int)$this->cookie->uid > 0 
				&& \strlen((string)$this->cookie->lkey) && \strlen((string)$this->cookie->ltime) 
				&& ($this->cookie->ltime + static::LOGIN_EXPIRE * 86400) >= \time())) 
		{
			return false;
		}
		$this->session = &Session::getReference(static::SESSION_KEY); // (セッションが開始されていなければ開始される)
		return true;
	}

	// 認証
	public function auth(int $auth_type, bool $force = false): int {
		if (!$force && $this->authed_level !== null) { // 認証処理が済んでいたら認証結果を返す (ただし強制の場合を除く)
			return $this->authed_level;
		}

		// 前処理
		$this->authed_level = self::AUTH_LEVEL_0; // 認証レベルリセット
		if ($this->startSession($auth_type) === false) { // セッション開始
			return self::AUTH_LEVEL_0;
		}
		$session = &$this->session; // (alias)
		$ip = Request::getRemoteAddr(); // REMOTE_ADDR取得
		$now = \time();

		// 認証処理
		if (!empty($session['uid']) && $session['uid'] === (int)$this->cookie->uid) { // セッションとクッキーにユーザIDが存在し且つ一致

			// セッションとクッキーの値から認証済みかチェック
			if (!empty($session['akey']) && $session['akey'] === $this->cookie->akey // 認証キーが一致
				&& !empty($session['alevel']) && (int)$session['alevel'] > self::AUTH_LEVEL_0 // 認証レベル有効
				&& ((int)static::LOGIN_SESSION_EXPIRE <= 0 || (!empty($session['expire']) && (int)$session['expire'] >= $now)) // 有効期限指定なし、もしくは有効期限内
				&& (!isset($session['ip']) || $session['ip'] === $ip)) // IPアドレスチェックが無効もしくはIPアドレスが一致
			{
				$this->authed_level = (int)$session['alevel']; // 認証済みとする
				$session['expire'] = $now + static::LOGIN_SESSION_EXPIRE * 60; // 有効期限を更新
				// 取得した会員情報が期限切れの場合は再取得＆有効期限更新
				if (empty($session['d_expire']) || $session['d_expire'] < $now) {
					$this->reloadUserData();
				}

			// 2段階認証の1段階目が完了しているかチェック
			} elseif (!empty($session['step']['key']) && !empty($session['step']['code']) && !empty($session['step']['time']) // 必要なセッション変数が存在する
				&& $session['step']['key'] === $this->cookie->skey // 認証キーが一致
				&& (int)$session['step']['time'] > 0 && (int)$session['step']['time'] + static::STEP_EXPIRE * 60 >= $now) // 有効期限内
			{
				$this->authed_level = self::AUTH_LEVEL_STEP; // 認証済フラグ更新 (step)
			}

		// 自動ログインの前提条件が合えば自動ログインを実施
		} elseif (static::LOGIN_EXPIRE > 0 // 自動ログイン機能が有効
			&& ((int)$this->cookie->flags & self::FLAG_SAVE2) // 自動ログインが有効(ユーザによる選択)
			&& $auth_type !== self::AUTH_TYPE_CHECK // 認証タイプ「確認」の場合は自動ログインを行わない
			&& $auth_type !== self::AUTH_TYPE_FORCE // 認証タイプ「強制」の場合は自動ログインを行わない
			&& (int)$this->cookie->uid > 0 && \strlen((string)$this->cookie->did) && \strlen((string)$this->cookie->lkey)) // 必要な項目が存在する
		{
			// 自動ログイン
			$row = $this->getServerData4AutoLogin((int)$this->cookie->uid, $this->cookie->did);
			if ($row !== false 
				&& !empty($row['login_datetime']) && ($row['login_datetime'] + static::LOGIN_EXPIRE * 86400) >= $now // ログインの有効期限内
				&& !empty($row['login_key']) && verify_token($this->cookie->lkey, $row['login_key'], $this->setting['token_salt']) // 自動ログイン用キーが一致
				&& (static::CHECK_USER_AGENT !== true || $row['login_useragent'] === Request::getUserAgent()) // UAチェックが無効もしくはUAが一致
				&& (!$row['ipsafe'] || $row['ipaddress'] === $ip)) // IPアドレスチェックが無効もしくはIPアドレスが一致
			{
				// 自動ログイン完了とする (ログインの更新)
				$this->saveLoginedData((int)$this->cookie->uid, $row['user_name'], self::AUTH_LEVEL_2, null, (int)$row['ipsafe'], $this->cookie->flags); // ログイン情報保存 (認証lv2)
				$this->authed_level = self::AUTH_LEVEL_2; // 認証済フラグ更新 (lv2)
				Session::regenerate(); // セッションIDを変える (セッションジャック対策)
			} else { // 有効期限外もしくは何れかのキーが不一致の場合
				// 自動ログイン情報リセット (不正試行対策)
				$this->saveServerData4Login((int)$this->cookie->uid, $this->cookie->did, self::AUTH_LEVEL_0, null, null, null, null, null, null);
				$this->cookie->unset('lkey', 'ltime');
				$this->cookie->setCookie(static::COOKIE_OPTIONS);
			}
		}

		// 必要な認証レベルに達していない場合の処理
		if (($auth_type === self::AUTH_TYPE_MUST && $this->authed_level < ($this->allow_external_auth_for_must ? self::AUTH_LEVEL_1 : self::AUTH_LEVEL_2)) // 必須の場合はLv1(設定によってはLv2)未満をNGとする
			|| ($auth_type === self::AUTH_TYPE_FORCE && $this->authed_level < self::AUTH_LEVEL_3)) // 強制の場合はLv3未満をNGとする
		{
			$this->runUnauthed(); // ログイン必須なのに認証されていない場合の処理 (継承先で実装)
		}

		return $this->authed_level;
	}

/*
	// (未実装)外部認証結果のセット (認証lv1)
	public function setExternalAuth(string $user_name, string $external_site_id): self {
		Session::start(); // セッションが開始されていなければ開始
		$row = $this->getServerData4Login($user_name);
		$this->saveLoginedData($row['user_id'], $row['user_name'], self::AUTH_LEVEL_1, $external_site_id); // ログイン情報保存
		$this->authed_level = self::AUTH_LEVEL_1; // 認証済フラグ更新
		Session::regenerate(); // セッションIDを変える(セッションジャック対策)
		return $this;
	}
*/

	// ログイン処理 (パスワードを用いたログイン) (認証lv3)
	public function login(string $user_name, string $login_password, ?int $flags = null): bool {
		$row = $this->getServerData4Login($user_name); // ログインに必要な情報をサーバ側から取得
		if ($row !== false && \strlen($login_password) && \strlen((string)$row['login_password']) && $this->verifyPassword($login_password, (string)$row['login_password'])) { // パスワードが一致したら
			$this->startSession(); // セッションが開始されていなければ開始
			if (!$row['step_auth']) { // ユーザが2段階認証を有効にしていない場合
				// ログイン成功処理
				$this->saveLoginedData($row['user_id'], $row['user_name'], self::AUTH_LEVEL_3, null, null, $flags); // ログイン情報を保存 (認証lv3)
				$this->authed_level = self::AUTH_LEVEL_3; // 認証済フラグを更新 (lv3)
				Session::regenerate(); // セッションIDを変える (セッションジャック対策)
			} else { // ユーザが2段階認証を有効にしている場合
				$this->saveStepData($row['user_id'], $row['user_name'], null, null, $flags); // 2段階認証用の情報を保存
				$this->authed_level = self::AUTH_LEVEL_STEP; // 認証済フラグを更新 (1段階目完了)
			}
		} else { // 認証失敗
			// 自動ログイン用のトークンがあれば削除
			if ($this->cookie->has('lkey') || $this->cookie->has('ltime')) {
				$this->cookie->unset('lkey', 'ltime');
				$this->cookie->setCookie(static::COOKIE_OPTIONS);
			}
			return false;
		}
		return true;
	}

	// 2段階認証
	public function stepLogin(string $auth_code): bool {
		if ($this->authed_level !== self::AUTH_LEVEL_STEP) { // 1段階目完了状態でない場合は失敗とする
			return false;
		}
		$session = &$this->session; // (alias)
		if (!isset($session['step']['code']) || !\strlen((string)$session['step']['code']) || !verify_token($auth_code, $session['step']['code'], $this->setting['token_salt'])) { // 認証コードが不一致
			return false;
		}
		// ログイン成功処理
		$this->saveLoginedData($session['uid'], $session['step']['uname'], self::AUTH_LEVEL_3, $session['step']['external_site_id'], $session['step']['ipsafe']); // ログイン情報を保存 (認証lv3)
		$this->authed_level = self::AUTH_LEVEL_3; // 認証済フラグを更新 (lv3)
		unset($session['step']); // 2段階認証用のセッション変数を削除
		$this->cookie->unset('skey'); // 2段階認証用のトークンを削除
		$this->cookie->setCookie(static::COOKIE_OPTIONS);
		Session::regenerate(); // セッションIDを変える (セッションジャック対策)
		return true;
	}

	// 2段階認証情報保存
	protected function saveStepData(int $user_id, string $user_name, ?string $external_site_id = null, ?int $ipsafe = null, ?int $flags = null): void {
		if ($ipsafe === null) {
			$ipsafe = (int)$flags & self::FLAG_SECURE_LOGIN ? 1 : 0;
		}
		$step_auth_key = $this->genToken(); // 2段階認証キー生成 (セッション側とcookie側で一致するか確認するためのトークン)
		$step_code = $this->genStepCode(); // 2段階認証コード生成 (ユーザに送信して入力してもらうコード)
		// セッションに保存
		$this->session['uid'] = $user_id;
		$this->session['alevel'] = self::AUTH_LEVEL_STEP;
		$this->session['step'] = [ // 2段階認証用の情報
			'uname' => $user_name, 
			'key' => $step_auth_key, 
			'code' => hash_token($step_code, $this->setting['token_salt']), 
			'time' => \time(), // 1段階目完了日時 (2段階認証の有効期限を算出するため)
			'external_site_id' => $external_site_id, 
			'ipsafe' => $ipsafe, 
		];
		// cookieに登録
		$this->cookie->set('uid', $user_id);
		$this->cookie->set('skey', $step_auth_key);
		$this->saveInputs($flags, $user_name); // 入力データをcookieに登録
		$this->cookie->setCookie(static::COOKIE_OPTIONS); // cookieをResponseサービスに登録
		// 2段階認証コードをユーザに送信
		$this->sendStepCode($user_id, $step_code);
	}

	// ログイン情報保存
	protected function saveLoginedData(int $user_id, string $user_name, int $auth_level, ?string $external_site_id = null, ?int $ipsafe = null, ?int $flags = null): void {
		if ($ipsafe === null) {
			$ipsafe = (int)$flags & self::FLAG_SECURE_LOGIN ? 1 : 0;
		}
		$device_id = $this->fixed_device_id !== null ? $this->fixed_device_id : (\strlen((string)$this->cookie->did) ? $this->cookie->did : $this->genDeviceId());
		$auth_key = $this->genToken(); // 認証キー生成
		$login_key = $this->genToken(); // 自動ログイン用キー生成
		$now = \time(); // ログイン日時
		// セッションに保存
		$this->session['uid'] = $user_id;
		$this->session['uname'] = $user_name; // (現状、getUserNameメソッドでの利用のみ)
		$this->session['alevel'] = $auth_level;
		$this->session['akey'] = $auth_key;
		$this->session['expire'] = $now + static::LOGIN_SESSION_EXPIRE * 60; // 有効期限を更新 (authメソッド成功時に更新されていく)
		if ($ipsafe) { // IPアドレスチェックが有効な場合
			$this->session['ip'] = Request::getRemoteAddr(); // 現在のIPを保存
		} else {
			unset($this->session['ip']); // 無効化
		}
		$this->reloadUserData($user_id); // その他のデータ(会員情報など)を取得してセット
		// cookieに登録
		$this->cookie->sets([
			'uid' => $user_id, 
			'did' => $device_id, 
			'akey' => $auth_key, 
			'lkey' => $login_key, 
			'ltime' => $now, // 余計なセッション生成を防ぐために使用 (実際の比較はサーバ側の値で行う)
		]);
		$this->saveInputs($flags, $user_name); // 入力データをcookieに登録
		$this->cookie->setCookie(static::COOKIE_OPTIONS); // cookieをResponseサービスに登録
		// ユーザIDをキーとしてサーバ側に保存
		$this->saveServerData4Login($user_id, $device_id, $auth_level, $external_site_id, self::ACT_LOGIN, hash_token($login_key, $this->setting['token_salt']), $now, Request::getUserAgent(), $ipsafe);
	}

	// ログアウト処理
	public function logout(bool $save = true): self|false {
		$user_id = $this->session['uid'] ?? null;
		if (!$user_id) {
			return false;
		}
		$device_id = $this->cookie->did ?? '';
		Session::destroy(static::SESSION_KEY);
		$save && $this->saveServerData4Login($user_id, $device_id, self::AUTH_LEVEL_0, null, self::ACT_LOGOUT, null, \time(), Request::getUserAgent(), null);
		$this->cookie->unset('uid', 'akey', 'lkey', 'ltime');
		$this->cookie->setCookie(static::COOKIE_OPTIONS);
		$this->authed_level = self::AUTH_LEVEL_0;
		Session::regenerate(); // セッションIDを変える (セッションジャック対策)
		return $this;
	}

	// 入力データをCookieArrayに登録
	public function saveInputs(?int $flags, ?string $user_name): void {
		if ($flags !== null) {
			$this->cookie->set('flags', (int)$flags); // 各種フラグを登録
		}
		if (((int)$flags & self::FLAG_SAVE1) && \strlen((string)$user_name)) {
			$this->cookie->set('lname', $user_name); // ログイン名を登録
		}
	}

	// クッキー情報削除処理
	public function removeCookie(): self {
		$this->cookie->unset('lname', 'flags');
		$this->cookie->setCookie(static::COOKIE_OPTIONS);
		return $this;
	}

	// パスワードのハッシュ
	public function hashPassword(string $pw): string {
		$options = [];
		if (static::PASSWORD_BCRYPT_COST !== null) {
			$options['cost'] = static::PASSWORD_BCRYPT_COST;
		}
		return \password_hash($pw.(string)$this->setting['pw_salt'], \PASSWORD_DEFAULT, $options);
	}

	// パスワードの比較
	public function verifyPassword(string $pw, string $hashed): bool {
		return \password_verify($pw.(string)$this->setting['pw_salt'], $hashed);
	}

	// 指定されたレベルで認証済か
	public function authed(?int $level = null): bool|int {
		if ($level === null) {
			if ($this->authed_level <= self::AUTH_LEVEL_0) { // AUTH_LEVEL_0以下の場合は全てAUTH_LEVEL_0を返す
				return self::AUTH_LEVEL_0;
			}
			return $this->authed_level; // レベル指定が無ければ認証済レベルを返す
		}
		return $level > self::AUTH_LEVEL_0 && $this->authed_level >= $level;
	}

	// 認証済みレベルを返す
	public function authedLevel(): ?int {
		return $this->authed_level;
	}

	// トークンの生成
	protected function genToken(): string {
		return gen_token(static::TOKEN_LENGTH);
	}

	// デバイス識別子の生成
	public function genDeviceId(): string {
		return gen_token(static::DEVICE_ID_LENGTH);
	}

	// 2段階認証コードの生成
	protected function genStepCode(): string {
		return \sprintf('%0'.static::STEP_CODE_LENGTH.'d', \random_int(0, 10 ** static::STEP_CODE_LENGTH - 1));
	}

	// 外部認証の扱いを変更
	// ※ コンテンツ内で切り替えるような使い方はしないだろうからたぶん用途なし (通常は継承先のプロパティ宣言で指定する)
	public function allowExternalAuthForMust(bool $allow): self {
		$this->allow_external_auth_for_must = $allow;
		return $this;
	}

	// 無駄なセッションを防ぐ機能の有効化と無効化
	public function setSessionEcoMode(bool $bool): self {
		$this->session_eco_mode = $bool;
		return $this;
	}

	// ユーザ情報取得
	public function get(?string $key = null): mixed {
		return $key === null ? ($this->session['data'] ?? []) : ($this->session['data'][$key] ?? null);
	}

	// ユーザ情報セット
	public function set(string $key, mixed $value): self {
		$this->session['data'][$key] = $value;
		return $this;
	}

	// ユーザ情報削除
	public function unset(string $key): self {
		unset($this->session['data'][$key]);
		return $this;
	}

	// ユーザ情報セット (一括)
	public function setUserData(array $data): self {
		if (isset($this->session['data']) && \is_array($this->session['data'])) {
			$this->session['data'] = \array_replace($this->session['data'], $data);
		} else {
			$this->session['data'] = $data;
		}
		return $this;
	}

	// ユーザが有効か再チェック＆ユーザ情報を再取得してセッションに再セット
	public function reloadUserData(?int $user_id = null): self {
		$user_id ??= $this->getUserID();
		if (!$this->isAvailable($user_id)) {
			$this->logout(false);
		} else {
			$user_data = $this->getUserData($user_id);
			\is_array($user_data) && $this->setUserData($user_data);
			$this->session['d_expire'] = \time() + static::USER_DATA_EXPIRE * 60; // 有効期限を更新
		}
		return $this;
	}

	// セッションに保存された値の取得
	public function getSession(?string $key = null): mixed {
		return $key === null ? $this->session : ($this->session[$key] ?? null);
	}

	// クッキーに保存された値の取得
	public function getCookie(?string $key = null): mixed {
		return $key !== null ? $this->cookie->get($key) : $this->cookie->gets();
	}

	// ユーザIDの取得
	public function getUserID(): ?int {
		return $this->getSession('uid');
	}

	// ユーザ名の取得
	public function getUserName(): ?string {
		return $this->getSession('uname');
	}

	// クッキーに保存されたユーザ名の取得
	public function getLoginNameByCookie(): ?string {
		return $this->cookie->lname;
	}

	// abstracts
	// ログインに必要なサーバ側の情報を取得
	abstract protected function getServerData4Login(string $user_name): array|false|null;
	// 自動ログインに必要なサーバ側の情報を取得
	abstract protected function getServerData4AutoLogin(int $user_id, string $device_id): array|false|null;
	// ログインに関する情報をサーバ側に保存
	abstract protected function saveServerData4Login(int $user_id, string $device_id, int $auth_level, ?string $external_site_id, ?int $action, ?string $login_key, ?int $login_datetime, ?string $login_useragent, ?int $ipsafe);
	// ユーザの状態チェック
	abstract protected function isAvailable(int $user_id): bool;
	// ユーザデータ取得
	abstract protected function getUserData(int $user_id): array|false|null;
	// ログイン必須なのに認証されていない場合の処理
	abstract protected function runUnauthed();
	// 2段階認証用コードをユーザに送信
	abstract protected function sendStepCode(int $user_id, string $auth_code);

}

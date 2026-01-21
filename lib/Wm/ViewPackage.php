<?php
/*
ビューパッケージマネージャ
*/
namespace Wm;

use const Wm\VIEW_PATH;
use const Wm\VIEW_USE_DEFAULT_PKG;
use Wm\Container;
use Wm\Http\DeviceDetector;

class ViewPackage {

	const int DEFAULT_PKG_ID = 1;
	const string DEFAULT_COOKIE_NAME = 'view_pkg_id';
	const array SP_DEVICES = [ // PKG_SPを利用させるデバイス番号
		DeviceDetector::DEVICE_ANDROID_PHONE => true, 
		DeviceDetector::DEVICE_IPHONE => true, 
		DeviceDetector::DEVICE_IPOD => true, 
		DeviceDetector::DEVICE_SMART_PHONE => true, 
		DeviceDetector::DEVICE_MOBILE_PHONE => true, 
	];
	final public const int PKG_PC = 1;
	final public const int PKG_SP = 2;
	final public const int RELATIVE = 0;
	final public const int ABSOLUTE = 1;

	protected Container $container;
	protected array $pkg_list = [
		self::DEFAULT_PKG_ID => 'pc', 
		2 => 'sp', 
	];
	protected ?int $pkg_id = null; // カレントパッケージ
	protected ?int $auto_pkg_id = null; // 自動判別によるパッケージ
	protected ?int $user_pkg_id = null; // ユーザ指定によるパッケージ
	protected bool $is_auto_decision; // 自動判別によるパッケージか
	protected string $cookie_name;
	protected array $cookie_options = [
		'expires' => 365, // Cookieの有効期限 (単位:日)
	];
	protected array $pkg_info_cache = []; // getPkgInfo()の結果のキャッシュ (short_path毎)

	// コンストラクタ
	public function __construct(Container $container) {
		$this->container = $container;
		$setting = $this->container['Setting']['view'] ?? [];
		$this->cookie_name = $setting['pkg_cookie_name'] ?? static::DEFAULT_COOKIE_NAME;
		if (isset($setting['pkg_cookie_options']) && \is_array($setting['pkg_cookie_options'])) {
			$this->cookie_options = \array_replace($this->cookie_options, $setting['pkg_cookie_options']);
		}
		// パッケージ決定
		$this->auto_pkg_id = $this->getAutoPkg(); // 自動判定
		$this->user_pkg_id = $this->getUserPkg(); // ユーザ指定パッケージ取得
		if ($this->user_pkg_id) { // ユーザ指定パッケージを優先
			$this->pkg_id = $this->user_pkg_id;
			$this->is_auto_decision = false;
		} else {
			$this->pkg_id = $this->auto_pkg_id;
			$this->is_auto_decision = true;
		}
	}

	// 自動的なパッケージ選択
	public function getAutoPkg(): int {
		return $this->decidePackage();
	}

	// パッケージのパスを返す (VIEW_PATHからの相対)
	public function getPkgDir(?int $pkg_id = null): string {
		if ($pkg_id === null) {
			if ($this->pkg_id === null ) {
				return ''; // シングルビューとする
			}
			$pkg_id = $this->pkg_id;
		}
		return $this->pkg_list[$pkg_id].'/';
	}

	// デバイス判定によるパッケージの選択
	public function decidePackage(?string $ua = null): int {
		$device = DeviceDetector::detectDevice($ua);
		return \array_key_exists($device, static::SP_DEVICES) ? static::PKG_SP : static::PKG_PC;
	}

	// テンプレートファイルのパスを元に利用すべきパッケージの情報を取得
	public function getPkgInfo(string $short_path, ?int $pkg_id = null): array {
		if ($pkg_id !== null) { // パッケージの指定がある場合は確定 (そのまま返す)
			return [
				'pkg_id' => $pkg_id, 
				'pkg_dir' => $this->getPkgDir($pkg_id), 
				'is_alt' => false, // 代替されたものか
			];
		}
		$short_path = \ltrim($short_path, '/'); // 先頭のスラッシュはトル
		if (\array_key_exists($short_path, $this->pkg_info_cache)) { // キャッシュがあればそれを返す
			return $this->pkg_info_cache[$short_path];
		}
		// デフォルトパッケージでの代替
		if ($this->pkg_id !== static::DEFAULT_PKG_ID // デフォルト以外のパッケージが選択されていて、
			&& VIEW_USE_DEFAULT_PKG // 代替機能が有効で、
			&& !\is_file(VIEW_PATH.$this->getPkgDir($this->pkg_id).$short_path)) // そのパッケージにテンプレートが無い場合
		{
			$dir = $this->getPkgDir(static::DEFAULT_PKG_ID);
			if (\is_file(VIEW_PATH.$dir.$short_path)) { // デフォルトパッケージにあれば
				return ($this->pkg_info_cache[$short_path] = [ // キャッシュに保存して返す
					'pkg_id' => static::DEFAULT_PKG_ID, 
					'pkg_dir' => $dir, 
					'is_alt' => true, // 代替されたものか
				]);
			}
		}
		return ($this->pkg_info_cache[$short_path] = [ // キャッシュに保存して返す
			'pkg_id' => $this->pkg_id, 
			'pkg_dir' => $this->getPkgDir($this->pkg_id), 
			'is_alt' => false, // 代替されたものか
		]);
	}

	// 選択されているパッケージID
	public function getPkgId(): ?int {
		return $this->pkg_id;
	}

	// 自動識別によるパッケージか
	public function isAutoDecision(): bool {
		return $this->is_auto_decision;
	}

	// 有効なパッケージIDか
	public function isPkgId(int $pkg_id): bool {
		return isset($this->pkg_list[$pkg_id]);
	}

	// ユーザ指定パッケージの取得
	public function getUserPkg(): ?int {
		$pkg_id = $this->container['Request']->cookie($this->cookie_name);
		return $pkg_id !== null && $this->isPkgId((int)$pkg_id) ? (int)$pkg_id : null;
	}

	// ユーザ指定パッケージの設定
	public function setUserPkg(int $pkg_id): self {
		if ($pkg_id === $this->auto_pkg_id) { // 自動選択と同じパッケージが指定された場合はユーザ指定を削除する
			$this->container['Response']->deleteCookie($this->cookie_name, $this->cookie_options);
		} else {
			$this->container['Response']->setCookie($this->cookie_name, $pkg_id, $this->cookie_options);
		}
		return $this;
	}

}


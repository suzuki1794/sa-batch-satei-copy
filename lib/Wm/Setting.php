<?php
/*
設定
環境依存の設定を考慮した機能やサービス毎の設定 (read only)
*/
namespace Wm;

use Wm\Exception;

class Setting implements \ArrayAccess {

	public const string COMMON_SETTING_KEY = '@';
	public const string FILE_EXT = '.php';

	protected array $settings = [];
	protected ?string $setting_file_dir = null; // 設定ファイルが設置されたディレクトリのパス
	protected ?string $env_id = null; // 環境ID
	protected ?string $sapi = null; // SAPI名 (環境IDと合わせて使用する必要あり) (fpm-fcgiとcliで設定を変えたい場合などに使用) (グループ名と被らないように注意)

	public function __construct(?string $path = null, ?string $env_id = null, ?string $sapi = null) {
		$path !== null && $this->setDir($path);
		$env_id !== null && $this->setEnvId($env_id);
		$sapi !== null && $this->setSapi($sapi);
	}

	// 設定ファイル設置ディレクトリをセット
	public function setDir(string $path): self {
		$this->setting_file_dir = \rtrim($path, '/').'/';
		return $this;
	}

	// 環境IDをセット
	public function setEnvId(string $env_id): self {
		$this->env_id = $env_id;
		return $this;
	}

	// SAPI名をセット
	public function setSapi(string $sapi): self {
		$this->sapi = $sapi;
		return $this;
	}

	// 設定を取得 (指定された設定グループの設定(配列)を丸ごと)
	public function read(?string $group = null): array|false {
		$group ??= static::COMMON_SETTING_KEY;
		if (!\array_key_exists($group, $this->settings)) { // 未取得なら
			if ($this->load($group) === false) { // 設定ファイルから取得
				return false; // 設定ファイルから取得できない場合はfalseを返す
			}
		}
		return $this->settings[$group];
	}

	// readのエイリアス
	public function __invoke(?string $group = null): array|false {
		return $this->read($group);
	}

	// 設定ファイルから設定を読み込んで格納
	public function load(?string $group = null): self|false {
		if ($this->setting_file_dir === null) {
			throw new Exception('設定ファイルの設置ディレクトリがセットされていません');
		}
		$group ??= static::COMMON_SETTING_KEY;
		$file_name = 'setting'.($group === static::COMMON_SETTING_KEY ? '' : '.'.$group);
		$base_file = $this->setting_file_dir.$file_name.self::FILE_EXT; // ベースとなる設定ファイル
		$env_file_name = $this->setting_file_dir.'env.'.($this->env_id !== null ? $this->env_id.'.' : '').$file_name;
		$env_file = $env_file_name.self::FILE_EXT; // 環境依存の設定ファイル
		$base_file_exists = \is_file($base_file);
		if (\is_file($env_file)) { // 環境依存の設定ファイルが存在する場合
			$this->settings[$group] = $base_file_exists ? \array_replace_recursive(require($base_file), require($env_file)) : require($env_file); // 環境依存の設定でベースの設定を上書
			if ($this->sapi !== null) {
				$sapi_file = $env_file_name.'.'.$this->sapi.self::FILE_EXT; // SAPI毎の設定ファイル
				if (\is_file($sapi_file)) { // SAPI毎の設定ファイルが存在する場合はさらに上書き
					$this->settings[$group] = \array_replace_recursive($this->settings[$group], require($sapi_file));
				}
			}
		} elseif ($base_file_exists) { // ベースの設定ファイルのみの場合
			$this->settings[$group] = require($base_file);
		} else { // どちらのファイルも存在しない場合はfalseを返す
			return false;
		}
		return $this;
	}

	// for ArrayAccess (COMMON_SETTING_KEYに対して)
	public function offsetSet($name, $vars): void {} // (read only)
	public function offsetGet($name): mixed {
		return $this->read(static::COMMON_SETTING_KEY)[$name];
	}
	public function offsetUnset($name): void {} // (read only)
	public function offsetExists($name): bool {
		return \array_key_exists($name, $this->read(static::COMMON_SETTING_KEY)); // (一度load()しないと中身が存在しないので$this->settingsを直接チェックせずread()を使用)
	}

}

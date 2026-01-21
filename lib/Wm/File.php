<?php
/*
ファイル操作
*/
namespace Wm;

use Wm\Exception;

class File {

	public const ALLOW_NO_EXISTS = 1; // ファイルが存在しなくても例外を投げない (bit)
	protected const DEFAULT_FLAGS = self::ALLOW_NO_EXISTS;
	protected const DEFAULT_PERMISSIONS = 0o666;

	protected string $file_path; // ファイルのパス
	protected int $lock_mode; // ロックモード

	// コンストラクタ
	public function __construct(string $file_path, int $lock_mode = \LOCK_EX) {
		$this->file_path = $file_path;
		$this->lock_mode = $lock_mode;
	}

	// ファイルの読込
	public function read(int $flags = self::DEFAULT_FLAGS): string|false {
		if (!\is_file($this->file_path)) { // ファイルが存在しない場合
			if ($flags & self::ALLOW_NO_EXISTS) {
				return false; // 例外を投げずfalseを返す
			}
			throw new Exception('ファイルが存在しません');
		}
		if (!($hdl = @\fopen($this->file_path, 'r'))) {
			throw new Exception('ファイルを開けませんでした');
		}
		if (!\flock($hdl, $this->lock_mode)) {
			\fclose($hdl);
			throw new Exception('ファイルをロックできませんでした');
		}
		$string = \fread($hdl, \filesize($this->file_path));
		\flock($hdl, \LOCK_UN);
		\fclose($hdl);
		return $string;
	}

	// ファイルへの書込
	public function write(string $string, int $permissions = self::DEFAULT_PERMISSIONS): self {
		$exists = \is_file($this->file_path);
		if (!($hdl = \fopen($this->file_path, 'c'))) {
			throw new Exception('ファイルをひらけませんでした');
		}
		if (!\flock($hdl, $this->lock_mode)) {
			\fclose($hdl);
			throw new Exception('ファイルをロックできませんでした');
		}
		if (\fwrite($hdl, $string) === false) {
			\flock($hdl, \LOCK_UN);
			\fclose($hdl);
			throw new Exception('ファイルに書き込みできませんでした');
		}
		\fflush($hdl);
		\ftruncate($hdl, \ftell($hdl));
		\flock($hdl, \LOCK_UN);
		\fclose($hdl);
		!$exists && $this->chmod($permissions); // ファイル作成時はパーミッションを変更
		return $this;
	}

	// パーミッション変更
	public function chmod(int $permissions): bool {
		return \chmod($this->file_path, $permissions);
	}

	// ファイルのパスをセット
	public function setFilePath(string $file_path): self {
		$this->file_path = $file_path;
		return $this;
	}

	// ロックモードをセット
	public function setLockMode(int $lock_mode): self {
		$this->lock_mode = $lock_mode;
		return $this;
	}

}

<?php
/*
標準で登録されるロガー
*/
namespace Wm;

use Wm\Exception;
use Wm\Interfaces\LoggerInterface;
use Wm\Http\Request;
use Wm\Storage;
use function Wm\path_info;

class Logger implements LoggerInterface {

	const string DEFAULT_EXT = 'log';
	const string DEFAULT_DETAIL_DIR = 'detail'; // 詳細ログを作成するディレクトリ名

	protected array $settings;

	// コンストラクタ
	public function __construct(array $settings) {
		$this->settings = $this->parsePath($settings['filepath']); // (filepathは必須)
		$this->settings['rotate'] = isset($settings['rotate']) ? (int)$settings['rotate'] : 0;
		$this->settings['level'] = isset($settings['level']) ? (int)$settings['level'] : 0;
		$this->settings['detail_dir'] = $settings['detail_dir'] ?? self::DEFAULT_DETAIL_DIR;
	}

	// ログ書込
	public function write(string|\Throwable $message, mixed $detail = null, ?array $options = null): self {
		$ipaddr = Request::getRemoteAddr();
		$uri = $options['uri'] ?? $_SERVER['REQUEST_URI'] ?? $_SERVER['SCRIPT_NAME'] ?? null;
		$level = isset($options['level']) ? (int)$options['level'] : $this->settings['level'];
		$datetime = isset($options['datetime']) && $options['datetime'] instanceof \DateTime ? $options['datetime'] : new \DateTime;
		if ($message instanceof \Throwable) {
			$_message = $message->getMessage().' ['.$message->getCode().'] in '.$message->getFile().' on line '.$message->getLine();
			if ($message instanceof Exception) {
				$e_level = $message->getLevel();
				if (isset(Exception::E_LEVELS[$e_level])) {
					$_message = Exception::E_LEVELS[$e_level].': '.$_message;
				}
				$detail = $detail === null ? $message->getDetails() : ['detail' => $detail, 'exception_detail' => $message->getDetails()];
			}
		} else {
			$_message = $message;
		}
		$row = $datetime->format('[Y/m/d H:i:s] ')
			.'['.($ipaddr ?? '-').']'
			.' '.($uri ?? '-')
			.' '.$this->escape($_message)
			.($level <= 0 && $detail !== null ? ' '.\json_encode($detail, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE) : ''); // level0の場合のみ (level1以上の場合は詳細ログ側に記録)
		$this->plain($row, $datetime); // 書込
		if ($level > 0) {
			$this->writeDetail($message, $detail, $level, $datetime); // 詳細ログ作成
		}
		return $this;
	}

	// (writeのエイリアス)
	public function __invoke(string|\Exception $message, mixed $detail = null, ?array $options = null): self {
		return $this->write($message, $detail, $options);
	}

	// プレーンなログ書込
	public function plain(string $message, ?\DateTime $datetime = null): self {
		$datetime === null && $datetime = new \DateTime;
		$path = $this->path($datetime); // ログファイルパス
		$exists = \is_file($path); // 対象ファイルが既存か
		if (!$exists) { // ログファイル作成時
			Storage::makeDir(\pathinfo($path, \PATHINFO_DIRNAME)); // ディレクトリが無ければ作成
		}
		\error_log($message.\PHP_EOL, 3, $path); // ログ書込 (ファイルが無ければ作成)
		if (!$exists) { // ログファイル作成時はパーミッションを変更
			\chmod($path, 0o666);
		}
		$this->settings['rotate'] > 0 && !$exists && $this->rotate(); // 日別が有効で本日分のログファイルを作成した場合はローテーション
		return $this;
	}

	// 詳細ログ作成
	protected function writeDetail(string|\Exception $message, mixed $detail, int $level, \DateTime $datetime): void {
		$dir = $this->settings['dir'].$this->settings['detail_dir'].'/'.$datetime->format('Y/m/d/');
		Storage::makeDir($dir); // 詳細ログ保存用ディレクトリ作成
		if ($message instanceof \Exception) {
			$log = $message->getMessage().\PHP_EOL.\PHP_EOL
				.'[TRACE]'.\PHP_EOL.$message->getTraceAsString().\PHP_EOL.\PHP_EOL
				.($message instanceof Exception ? '[INFO]'.\PHP_EOL.\print_r($message->getDetails(), true) : '').\PHP_EOL;
		} else {
			$log = $message.\PHP_EOL.\PHP_EOL;
		}
		$log .= '[DETAILS]'.\PHP_EOL.\print_r($detail, true).\PHP_EOL
			.'[SERVER]'.\PHP_EOL.\print_r($_SERVER, true).\PHP_EOL;
		if (\PHP_SAPI !== 'cli') {
			if ($level >= 2) {
				$log .= '[GET]'.\PHP_EOL.\print_r($_GET, true).\PHP_EOL
					.'[POST]'.\PHP_EOL.\print_r($_POST, true).\PHP_EOL
					.'[COOKIE]'.\PHP_EOL.\print_r($_COOKIE, true).\PHP_EOL;
			}
			if ($level >= 3) {
				$log .= '[SESSION]'.\PHP_EOL.(isset($_SESSION) ? 'ID: '.\session_id().\PHP_EOL.\print_r($_SESSION, true) : 'none').\PHP_EOL;
				;
			}
		}
		$file = $dir.$this->settings['file'].'.detail-'.$datetime->format('Ymd-His').$this->settings['ext']; // 詳細ログファイルパス
		\file_put_contents($file, $log, \FILE_APPEND | \LOCK_EX); // (ファイル名の重複も有り得るので追記モード)
		\chmod($file, 0o666);
	}

	// エスケープ
	public function escape(string $message): string {
		return \str_replace(["\0", '"'], ['\0', '\"'], $message);
	}

	// ログファイルパスのパース
	protected function parsePath(string $path): array {
		$pathinfo = path_info($path);
		return [
			'dir' => $pathinfo['dirname'], 
			'file' => $pathinfo['filename'], 
			'ext' => '.'.($pathinfo['extension'] !== '' ? $pathinfo['extension'] : static::DEFAULT_EXT), 
		];
	}

	// ログファイルパス取得
	public function path(?\DateTime $datetime = null): string {
		return $this->settings['dir'].$this->filename($datetime);
	}

	// ログファイル名取得
	public function filename(?\DateTime $datetime = null): string {
		return $this->settings['file']
			.($this->settings['rotate'] > 0 && $datetime !== null ? '.'.$datetime->format('Ymd') : '')
			.$this->settings['ext'];
	}

	// ログローテーション
	public function rotate() {
		if ($this->settings['rotate'] <= 0) {
			return;
		}
		$pattern = '#\A'.$this->settings['file'].'\.(\d{8})'.\preg_quote($this->settings['ext'], '#').'\z#';
		$files = [];
		foreach (new \DirectoryIterator($this->settings['dir']) as $item) {
			if (!$item->isFile() || !\preg_match($pattern, $item->getFilename(), $m)) {
				continue;
			}
			$files[] = $m[0];
		}
		\sort($files);
		$del_num = \count($files) - $this->settings['rotate']; // 削除が必要なファイル数
		if ($del_num > 0) {
			\reset($files);
			for ($i = 0; $i < $del_num; $i++) {
				@\unlink($this->settings['dir'].\array_shift($files)); // 古いログから削除
			}
		}
	}

	// 詳細ログファイルのクリーンアップ
	public function cleanDetailLog() {
		
	}

}

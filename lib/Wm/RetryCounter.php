<?php
/*
試行カウンタ
*/
namespace Wm;

use Wm\Db;

abstract class RetryCounter {

	protected const int DEFAULT_SESSION_TIME = 1800; // 1セッションとする時間 (単位:秒) (長いほうが安全)
	protected const int DEFAULT_RETRY_LIMIT1 = 10; // 1セッション内何回の失敗でディレイを入れるか
	protected const int DEFAULT_RETRY_LIMIT2 = 20; // 1セッション内何回の試行まで許すか
	protected const int DEFAULT_DELAY_TIME = 30; // ディレイ時間 (単位:秒)

	// checkメソッドの返り値
	final public const int IN_DELAY = 1;
	final public const int OVER_LIMIT = 2;

	protected Db $db;
	protected array $setting;

	// コンストラクタ
	public function __construct(?array $setting = null) {
		$this->setting = [
			'session_time' => static::DEFAULT_SESSION_TIME, 
			'retry_limit1' => static::DEFAULT_RETRY_LIMIT1, 
			'retry_limit2' => static::DEFAULT_RETRY_LIMIT2, 
			'delay_time' => static::DEFAULT_DELAY_TIME, 
		];
		$setting !== null && $this->setting($setting);
		$this->db = $this->getDbInstance();
	}

	// 設定変更
	public function setting(array $setting): self {
		$this->setting = \array_replace($this->setting, $setting);
		return $this;
	}

	// チェック
	public function check(int $contents_id, string $ukey): int|bool {
		$row = $this->getRecord($contents_id, $ukey); // 対象レコード取得
		if (!empty($row)) { // 対象レコードがある場合のみ
			$now = \time();
			if ($now - $row['last_failed'] <= $this->setting['session_time']) { // セッション内で
				if ($row['failed_count'] >= $this->setting['retry_limit2']) { // 制限回数2に達していたら
					return self::OVER_LIMIT;
				} elseif (!empty($this->setting['retry_limit1']) && $row['failed_count'] >= $this->setting['retry_limit1']) { // 制限回数1に達していたら
					if ($now - $row['last_failed'] <= $this->setting['delay_time']) { // ディレイ秒数を経過していなければNG (過ぎていればOK)
						return self::IN_DELAY;
					}
				}
			} else { // セッション外ならリセット
				$this->reset($contents_id, $ukey);
			}
		}
		return true; // チェックOK
	}

	// カウントアップ
	public function up(int $contents_id, string $ukey, ?array $log = null): bool {
		$_log = [
			'_ua' => ($_SERVER['HTTP_USER_AGENT'] ?? null), 
			'_ip' => ($_SERVER['REMOTE_ADDR'] ?? null), 
			'_ref' => ($_SERVER['HTTP_REFERER'] ?? null), 
			'_cok' => ($_COOKIE ?? null), 
		];
		$this->db->begin();
		try {
			$row = $this->getRecord($contents_id, $ukey); // 対象レコード取得
			$last_log = \json_encode($log === null ? $_log : \array_replace($log, $_log), \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
			if (empty($row)) { // 存在しない場合は追加
				$result = $this->insertRecord($contents_id, $ukey, $last_log);
			} else { // 存在する場合は更新
				$update_first = \time() - $row['last_failed'] > $this->setting['session_time']; // セッション外ならfirstも更新
				$result = $this->updateRecord($contents_id, $ukey, $update_first, $last_log);
			}
		} catch (\Exception $e) {
			$this->db->rollback();
			throw $e;
		}
		$this->db->commit();
		return $result;
	}

	// カウンタをリセット (対象レコードを削除)
	public function reset(int $contents_id, string $ukey): ?bool {
		return $this->deleteRecord($contents_id, $ukey);
	}

	// abstracts
	abstract protected function getDbInstance(): Db;
	abstract protected function getRecord(int $contents_id, string $ukey): mixed;
	abstract protected function insertRecord(int $contents_id, string $ukey, $last_log): bool;
	abstract protected function updateRecord(int $contents_id, string $ukey, bool $update_first, $last_log): bool;
	abstract protected function deleteRecord(int $contents_id, string $ukey): ?bool;

}

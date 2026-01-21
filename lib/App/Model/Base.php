<?php
/*
Model系クラスの基底クラス
*/
namespace App\Model;

use Wm\Container;
use App\AppException;
use App\Db;

class Base {

	protected Container $container;
	protected array $setting;
	protected ?int $customer_id;
	protected ?int $member_id;
	protected bool $by_admin; // 管理ツールもしくはコンソールからの利用か
	protected Db $db;
	protected object $error;
	protected static array $mdb = []; // 継承先でセット

	// コンストラクタ
	public function __construct(Container $container) {
		$this->container = $container;
		$this->setting = $container['Setting']->read();
		$this->error = (object)[];
		$this->db = Db::getInstance();
	}

	// マスタデータ参照
	public static function mdb(?string $key = null): mixed {
		return $key === null ? static::$mdb : static::$mdb[$key];
	}

	// 接続元IPアドレス取得
	public function getRemoteAddr(): ?string {
		return \IS_CONSOLE ? null : $this->container['Request']->getRemoteAddr();
	}

	/*
	呼び出し元でトランザクションが開始されている場合にトランザクション関連の処理をしない(呼び出し元に任せる)ためのメソッド
	継承先での利用例: 
		$in_trans = $this->inTransaction();
		$this->begin($in_trans);
		try {
			$this->db->exec($sql, $params);
		} catch (\Exception $e) {
			$this->rollback($in_trans);
			throw $e;
		}
		$this->commit($in_trans);
	*/
	protected function inTransaction(): bool {
		return $this->db->inTransaction();
	}

	protected function begin(bool $in_trans): self {
		$in_trans === false && $this->db->begin();
		return $this;
	}

	protected function commit(bool $in_trans): self {
		$in_trans === false && $this->db->commit();
		return $this;
	}

	protected function rollback(bool $in_trans): self {
		$in_trans === false && $this->db->rollback();
		return $this;
	}

	// エラーをセットして終了 (ロールバックする場合は第二引数にinTransaction()の返り値を渡す)
	protected function exitError(string $error, ?bool $in_trans = null): bool {
		$in_trans !== null && $this->rollback($in_trans);
		$this->error->message = $error;
		return false;
	}

	// エラー取得
	public function getLastError(): object {
		return $this->error;
	}

	// クエリ系の例外を投げる
	protected function throwQueryException(string $message, ?string $sql = null, mixed $params = null): void {
		throw (new AppException($message))->addDetail('query', ['sql' => $sql, 'params' => $params]);
	}

	// デバッグログ書き込み
	protected function dlog(string $message, mixed $detail = null): void {
		if ($this->setting['debug']['log']['enabled']) {
			$this->container['DebugLog']->write($message, $detail, ['level' => 0]);
		}
	}

	/**
	 * 値が1つの場合は=、複数の場合はINで、WHERE句用の文字列を作成 (INTのみ)
	 */
	public function buildMultiIntWhere(string $name, array $values): string {
		if (\count($values) === 1) {
			return $name." = ".(int)\reset($values);
		}
		$arr = [];
		foreach ($values as $val) {
			$arr[] = (int)$val;
		}
		return $name." IN (".\implode(', ', $arr).")";
	}

}

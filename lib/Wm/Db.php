<?php
/*
データベース (PostgreSQL専用) (PDO版)
*/
namespace Wm;

use Wm\Exception;

class Db {

	// 型
	public const T_STR = \PDO::PARAM_STR;
	public const T_INT = \PDO::PARAM_INT;
	public const T_NULL = \PDO::PARAM_NULL;
	public const T_BOOL = \PDO::PARAM_BOOL;
	public const T_TIMESTAMP = \PDO::PARAM_STR; // STRで代用
	public const T_FLOAT = \PDO::PARAM_STR; // STRで代用
	public const T_INET = \PDO::PARAM_STR; // STRで代用
	public const T_BYTE = \PDO::PARAM_LOB;
	public const T_ARR = 'ARRAY'; // 特殊
//	public const T_SERIAL = 'SERIAL'; // 特殊

	protected static array $con = []; // コネクション(PDOインスタンス)(DSN毎)
	protected static array $instances = []; // インスタンス(当クラスのインスタンス)(DSN毎)
	protected array $cinfo; // 接続情報
	protected string $cid; // 接続情報毎に一意なキー
	protected ?array $db_last_error = null; // DBが最後に返したエラー内容 (PDO::errorInfo()の返り値)
	protected array $options = [ // 接続オプション
		\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, // (デフォルトはERRMODE_SILENT)
		\PDO::ATTR_CASE => \PDO::CASE_LOWER, // (デフォルトはCASE_NATURAL)
//		\PDO::ATTR_ORACLE_NULLS => \PDO::NULL_NATURAL, // (デフォルトはNULL_NATURAL)
//		\PDO::ATTR_PERSISTENT => false, // (デフォルトはfalse)
		\PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC, // (デフォルトはFETCH_BOTH)
		\PDO::ATTR_EMULATE_PREPARES => false, // デフォルトがfalse(PHP7.3で確認した)だが念のため
		// ↑毎回プリペアするような使い方だとエミュレート介したほうが若干速かったけど、ドライバに任せるよりもDB側に任せたほうが安心なのでエミュレートなしで運用
//		\PDO::ATTR_STRINGIFY_FETCHES => false, // (デフォルトはfalse？)
//		\PDO::ATTR_AUTOCOMMIT => true, // (デフォルトはtrue)
	];

	public function __construct(array $cinfo) { // (直接インスタンス化しても問題ないのでpublic)
		$this->cinfo = $cinfo;
		$this->cid = static::getConnectionId($this->cinfo); // 接続情報毎に一意なキー
		if (isset($this->cinfo['options']) && \is_array($this->cinfo['options'])) {
			$this->setConnectOptions($this->cinfo['options']);
		}
	}

	// インスタンスを生成して取得
	public static function getInstance(array $cinfo): self {
		$cid = static::getConnectionId($cinfo); // 接続情報毎に一意なキー
		if (!isset(static::$instances[$cid])) { // まだインスタンス化していなければ
			static::$instances[$cid] = new static($cinfo); // インスタンス化して保存
		}
		return static::$instances[$cid]; // 保存したインスタンスを返す
	}

	// 接続情報に対して一意なキーを返す
	public static function getConnectionId(array $cinfo): string {
		return \md5(\serialize($cinfo));
	}

	// 接続時のオプションをセット (PDO::__constructの第4引数に渡す配列)
	public function setConnectOptions(array $options): self {
		$this->options = \array_replace($this->options, $options); // 設定を上書き
		return $this;
	}

	// 接続されたコネクション(PDO)に対して属性(オプション)をセット
	public function setAttribute(int $attribute, mixed $value): self {
		$this->connect(); // 未接続なら接続
		static::$con[$this->cid]->setAttribute($attribute, $value);
		return $this;
	}

	// コネクション作成
	public function connect(?array $options = null): self {
		if (!$this->isConnected()) { // 未接続な場合のみ
			!$this->cinfo && $this->throw('接続情報がセットされていません');
			$options !== null && $this->setConnectOptions($options);
			try {
				static::$con[$this->cid] = new \PDO($this->cinfo['dsn'], $this->cinfo['user'] ?? null, $this->cinfo['password'] ?? null, $this->options);
			} catch (\PDOException $e) {
				$this->throw('DBへの接続に失敗しました', $e);
			}
		}
		return $this;
	}

	// 持続的コネクション作成
	public function pconnect(?array $options = null): self {
		$options ??= [];
		$options[\PDO::ATTR_PERSISTENT] = true;
		return $this->connect($options);
	}

	// コネクション開放
	public function close(): self {
		static::$con[$this->cid] = null; // 開放
		return $this;
	}

	// 接続済みか
	public function isConnected(): bool {
		return isset(static::$con[$this->cid]) && static::$con[$this->cid];
	}

	// このインスタンスのコネクション(PDOオブジェクト)を返す
	public function con(): ?\PDO {
		return static::$con[$this->cid] ?? null;
	}

	// 参照系クエリ実行
	public function query(string $sql, array $vars = []): DbRecordset {
		if (!empty($vars)) { // パラメータがある場合は
			return $this->queryWithPrepare($sql, $vars); // プリペアを利用した実行
		}
		$this->connect(); // 未接続なら接続
		try {
			$stmt = static::$con[$this->cid]->query($sql); // 参照系クエリ実行
		} catch (\PDOException $e) {
			$this->throw('クエリの実行に失敗しました', $e, static::$con[$this->cid]->errorInfo(), ['sql' => $sql, 'params' => $vars]);
		}
		return new DbRecordset($this, $stmt);
	}

	// 更新系クエリ実行
	public function exec(string $sql, array $vars = []): int|false {
		if (!empty($vars)) { // パラメータがある場合は
			return $this->queryWithPrepare($sql, $vars)->count(); // プリペアを利用した実行
		}
		$this->connect(); // 未接続なら接続
		$num = 0;
		try {
			$num = static::$con[$this->cid]->exec($sql); // 更新系クエリ実行
		} catch (\PDOException $e) {
			$this->throw('クエリの実行に失敗しました', $e, static::$con[$this->cid]->errorInfo(), ['sql' => $sql, 'params' => $vars]);
		}
		return $num;
	}

	// prepareを使用したクエリ実行
	public function queryWithPrepare(string $sql, array $vars = []): DbRecordset {
		$this->connect(); // 未接続なら接続
		try {
			$stmt = static::$con[$this->cid]->prepare($sql);
			try {
				if (!empty($vars)) { // パラメータがある場合
					$this->bindValues($stmt, $vars); // バインド
				}
				$stmt->execute(); // クエリ実行
			} catch (\PDOException $e) {
				$this->throw('クエリの実行に失敗しました', $e, $stmt->errorInfo());
			}
		} catch (\PDOException $e) {
			$this->throw('クエリの実行に失敗しました', $e, static::$con[$this->cid]->errorInfo(), ['sql' => $sql, 'params' => $vars]);
		}
		return new DbRecordset($this, $stmt);
	}

	// 複数まとめてバインド
	public function bindValues(\PDOStatement $stmt, array $vars): self {
		foreach ($vars as $key => $val) {
			if (\is_array($val) && \array_key_exists(0, $val) && isset($val[1])) { // 配列形式[値, 型]の場合
				if ($val[1] === static::T_ARR) {
					$value = static::arr2str($val[0]);
					$type = $value === null ? static::T_NULL : static::T_STR;
				} else {
					if ($val[1] === static::T_INT && $val[0] !== null) {
						$val[0] = \trim($val[0]) === '' ? null : (int)$val[0]; // (PDO？PHP？のバージョンによってキャストされないものがあるようなので強制的にキャスト)
					}
					$value = $val[0];
					$type = $value === null ? static::T_NULL : $val[1];
				}
				$stmt->bindValue($key, $value, $type);
			} else { // それ以外の場合は値から判定 (↓利用頻度順)
				if (\is_string($val)) { // (デフォルトが文字列だが使用頻度的にここで確定したほうが速い)
					$type = static::T_STR;
				} elseif (\is_int($val)) {
					$type = static::T_INT;
				} elseif ($val === null) {
					$type = static::T_NULL;
				} elseif ($val === true || $val === false) {
					$type = static::T_BOOL;
				} else {
					$type = static::T_STR; // デフォルトは文字列
				}
				$stmt->bindValue($key, $val, $type);
			}
		}
		return $this;
	}

	// 文字列のクォート
	public function quote(string $string): string {
		$this->connect(); // 未接続なら接続
		return static::$con[$this->cid]->quote($string);
	}

	// int
	public function int(mixed $var, ?string $cast = null): string {
		return $var === null || \trim((string)$var) === '' ? 'null' : (int)$var.($cast !== null ? '::'.$cast : '');
	}

	// float
	public function float(mixed $var, ?string $cast = 'REAL'): string {
		return $var === null || \trim((string)$var) === '' ? 'null' : (float)$var.($cast !== null ? '::'.$cast : '');
	}

	// string
	public function string(mixed $var, bool $empty_is_null = true): string {
		return $var === null || ($empty_is_null && $var === '') ? 'null' : $this->quote((string)$var);
	}

	// INで使うプレースホルダと値リストを作成する
	public function buildInOperator(array $vars, int $type = self::T_STR, string $prefix = '__in', bool $brackets = true): object|false {
		if (empty($vars)) {
			return false;
		}
		$placeholders = [];
		$params = [];
		$i = 0;
		foreach ($vars as $val) {
			$key = $prefix.'_'.($i++);
			$placeholders[] = ':'.$key;
			$params[$key] = [$val, $type];
		}
		return (object)[
			'placeholder' => $brackets ? '('.\implode(', ', $placeholders).')' : \implode(', ', $placeholders), 
			'params' => $params, 
		];
	}

	// トランザクション内かどうか
	public function inTransaction(): bool {
		return $this->isConnected() && static::$con[$this->cid]->inTransaction();
	}

	// トランザクション開始
	public function begin(): self {
		$this->connect(); // 未接続なら接続
		try {
			static::$con[$this->cid]->beginTransaction(); // 開始
		} catch (\PDOException $e) {
			$this->throw('トランザクションの開始に失敗しました', $e, static::$con[$this->cid]->errorInfo());
		}
		return $this;
	}

	// トランザクションコミット
	public function commit(): self {
		!$this->inTransaction() && $this->throw('トランザクションが開始されていません');
		try {
			static::$con[$this->cid]->commit(); // コミット
		} catch (\PDOException $e) {
			$this->throw('トランザクションのコミットに失敗しました', $e, static::$con[$this->cid]->errorInfo());
		}
		return $this;
	}

	// トランザクションロールバック
	public function rollback(): self {
		!$this->inTransaction() && $this->throw('トランザクションが開始されていません');
		try {
			static::$con[$this->cid]->rollback(); // ロールバック
		} catch (\PDOException $e) {
			$this->throw('トランザクションのロールバックに失敗しました', $e, static::$con[$this->cid]->errorInfo());
		}
		return $this;
	}

	// 例外を投げる
	protected function throw(string $message, ?\Exception $e = null, ?array $db_last_error = null, mixed $details = null): void {
		if ($e !== null) {
			$message .= '|'.$e->getMessage();
		}
		$_e = new Exception($message);
		if ($db_last_error !== null) {
			$_e->addDetail(__METHOD__, $db_last_error);
			$this->db_last_error = $db_last_error;
		}
		if ($details !== null) {
			$_e->addDetail('_details', $details);
		}
		throw $_e;
	}

	// 最後にDBが返したエラーの内容を取得 (PDO::errorInfoの返り値で配列)
	public function getLastError(): ?array {
		return $this->db_last_error;
	}

	// エラーが一意性違反かどうか
	public function isUniqueKeyError(?string $error = null): bool {
		if ($error !== null) { // エラーの文字列が指定されていたらその文字列から判定
			return (bool)\preg_match('/duplicate.+key.+unique/i', $error); // PostgreSQL
		}
		// 指定が無ければ最後にDBが返したエラーコードで判定
		$error = $this->getLastError();
		return (isset($error[0]) && $error[0] == '23505') || (isset($error[1]) && $error[1] == '23505');
	}

	// テーブルロック (トランザクション制御は呼び出し元で行うこと)
	public function lock(string $table, ?string $mode = 'ACCESS EXCLUSIVE', bool $nowait = false): self {
		$sql = "LOCK TABLE ".$table.($mode !== null ? " IN ".$mode." MODE" : '').($nowait ? " NOWAIT" : '');
		$this->exec($sql);
		return $this;
	}

	// 真偽を返す
	public static function isTrue(mixed $value): bool {
		return $value === true || \strtolower($value) === 't' || \strtolower($value) === 'true' || (int)$value;
	}

	// PostgreSQL配列型の値(文字列)をPHP配列に変換 (現状、1次配列にのみ対応)
	public static function str2arr(?string $str, ?int $type = null): ?array {
		if ($str === null) {
			return null;
		}
		$arr = [];
		$len = \strlen($str);
		if ($str[0] === '{' && $str[$len - 1] === '}') {
			$arr = \str_getcsv(\substr($str, 1, $len - 2), ',', '"', "\\");
		}
		// 指定された型毎の処理
		if ($type === static::T_INT) { // 整数の場合
			// 全ての値をキャスト
			$_arr = [];
			foreach ($arr as $val) {
				$_arr[] = (int)$val;
			}
			$arr = $_arr;
		}
		return $arr;
	}

	// PHP配列をPostgreSQL配列型の値(文字列)に変換 (現状、1次配列にのみ対応)
	public static function arr2str(?array $arr): ?string {
		if ($arr === null) {
			return null;
		}
		$newarr = [];
		foreach ($arr as $val) {
			if (\is_numeric($val)) {
				$newarr[] = $val;
			} elseif (\is_string($val)) {
				$newarr[] = '"'.\str_replace('"', '\\"', $val).'"';
			}
		}
		return \count($newarr) ? '{'.\implode(',', $newarr).'}' : '{}';
	}

}

/*
レコードセット
ほぼPDOStatementのラッパー
PDOStatementをそのまま使いたい場合はstmt()でPDOStatementオブジェクトを取得
*/
class DbRecordset {

	protected Db $db;
	protected \PDOStatement $stmt;

	// コンストラクタ
	public function __construct(Db $db, \PDOStatement $stmt) {
		$this->db = $db;
		$this->stmt = $stmt;
	}

	// PDOStatementオブジェクトを返す
	public function stmt(): ?\PDOStatement {
		return $this->stmt;
	}

	// 1レコード取得
	public function fetch(int $fetch_type = \PDO::FETCH_ASSOC): mixed {
		return $this->stmt->fetch($fetch_type);
	}

	// 1レコード取得して開放
	public function fetchOne(int $fetch_type = \PDO::FETCH_ASSOC): mixed {
		$row = $this->fetch($fetch_type);
		$this->free();
		return $row;
	}

	// 1カラム取得して開放
	public function fetchColumn(int $column_number = 0): mixed {
		$val = $this->stmt->fetchColumn($column_number);
		$this->free();
		return $val;
	}

	// 全レコード取得
	public function fetchAll(int $fetch_type = \PDO::FETCH_ASSOC): array|false {
		return $this->stmt->fetchAll($fetch_type);
	}

	// 全レコード取得 (一意なキーを添え字として使用) (keyはカラム番号0に入っていること)
	public function fetchAllUnique(int $fetch_type = \PDO::FETCH_ASSOC): array|false {
		return $this->stmt->fetchAll($fetch_type|\PDO::FETCH_UNIQUE);
	}

	// 全レコード取得 (key-value形式) (keyが1カラム目に、valueが2カラム目に入っていること)
	public function fetchAllKeyValue(): array|false {
		return $this->stmt->fetchAll(\PDO::FETCH_KEY_PAIR);
	}

	// レコード数(作用した行数)を返す (ドライバによっては既存の値と同じ値でupdateした場合に0が返るので注意)
	public function count(): int {
		return $this->stmt->rowCount();
	}

	// 解放
	// (モードやドライバによって違うかもしれないがfetchAllした後には不要)
	public function free(): self {
		$this->stmt->closeCursor();
		return $this;
	}

}

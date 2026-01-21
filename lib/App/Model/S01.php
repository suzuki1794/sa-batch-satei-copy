<?php
/*
賃料査定
*/
namespace App\Model;

use Wm\Exception;
use Wm\Container;
use Wm\Db;
use Wm\Storage;
use App\AppException;
use App\Model\Base;
use App\Cache;

use const Wm\APP_ENC, Wm\CLI_ROOT, Wm\TEMP_PATH, Wm\DATA_PATH;
use function Wm\is_empty, Wm\is_set, Wm\is_digit, Wm\i2d, Wm\d2n, Wm\gen_token;

class S01 extends Base {

	const int CACHE_EXPIRE = 30; // 各種キャッシュのデフォルト有効期間
	const string CACHE_NAMESPACE = 'batch_satei'; // (クラウドと同じRedisを使う予定なのでnamespaceが被らないように注意)
	const string CLOUD_MAINTENANCE_CACHE_NAMESPACE = 'global'; // クラウドのメンテナンス情報のキャッシュの名前空間
	const string CLOUD_MAINTENANCE_CACHE_KEY = 'site_maintenance_schedule'; // クラウドのメンテナンス情報のキャッシュのキー名
	const string RESULT_FILE_NAME_PREFIX = 'batchresult_'; // 出力データファイル名のプリフィクス
	const string OUTPUT_CSV_ENCODING = 'SJIS-win'; // 出力CSVファイルのテキストエンコーディング

	public const array ALLOW_UPLOAD_MIME_TYPES = [ // アップロード可能とするファイルのMIMEタイプ
		'text/csv' => true, 
		'text/txt' => true, 
		'text/plain' => true, 
		'application/zip' => true, 
	];
	public const array ALLOW_INPUT_MIME_TYPES = [ // 入力ファイルとして許可するMIMEタイプ
		'text/csv' => true, 
		'text/txt' => true, 
		'text/plain' => true, 
	];

	final public const int EXTRACT_MODE_STATION = 0;
	final public const int EXTRACT_MODE_CHOMOKU = 1;
	final public const int EXTRACT_MODE_CHOMOKU_400 = 2;
	final public const int EXTRACT_MODE_CITY = 3;
	final public const int EXTRACT_MODE_CHOMOKU_800 = 4;

	final public const int ASP_SERVICE_ID = 1; // (1:S01)

	final public const int NARROW_TYPE_STATION = 1; // 駅
	final public const int NARROW_TYPE_TOWN = 2; // 市区町村/町丁目

	final public const array REQUEST_STATUS = [ // bat_s01_request.status
		'' => '未処理',
		0 => '準備中',
		1 => '処理待ち',
		2 => '処理中',
		3 => '正常終了',
		4 => '警告終了(エラーデータあり)',
		-1 => '処理時間超過',
		-8 => 'ユーザ操作による中止',
		-9 => '異常終了',
	];
	final public const array VALUATION_INPUT_STATUS = [ // bat_s01_valuation.status
		0 => '未処理',
		1 => '処理中',
		2 => '処理完了',
		-1 => 'エラー',
	];
	const array VALUATION_REQUEST_EDITABLE_COLUMNS = [ // 変更可能とするbat_s01_requestのカラム(とその型)
		'status' => Db::T_INT, 
		'operation_request' => Db::T_INT, 
		'pid' => Db::T_INT, 
		'upload_filename' => Db::T_STR, 
		'upload_date' => Db::T_TIMESTAMP, 
		'start_date' => Db::T_TIMESTAMP, 
		'complete_date' => Db::T_TIMESTAMP, 
		'output_filename' => Db::T_STR, 
		'input_file_type' => Db::T_INT, 
		'input_row_num' => Db::T_INT, 
	];

	public const AROUND_CHOMOKU_DIST = [ // extract_mode_id => buff_dist
		2 => 400, 
		4 => 800, 
	];

	const int VALUATION_TIME_LIMIT = 12; // 1つの査定要求の実行時間の最大値 (単位:時間)
	const int VALUATION_CHUNK_SIZE = 100; // 査定時に一度にまとめて処理するレコード数
	const int DB_CONNECTION_CHUNK_SIZE = 10000; // 一度のDBへの接続で処理するレコード数 (これを超えたら再接続する)
	const int SAMPLE_NUM_LIMIT_DEFAULT = 10000; // サンプルの取得制限(これ以上のサンプルは除外して計算する)のデフォルト値 (負荷対策として)
	const int OUTPUT_CSV_CHUNK_SIZE = 1000; // 出力時に一度にまとめて処理するレコード数
	const int INPUT_CSV_CHUNK_SIZE = 1000; // 入力CSVを一度にまとめて操作する件数
	const int INPUT_BULK_INSERT_SIZE = 100; // 一度のINSERTで処理するレコード数

	const int RESULT_DATA_EXPIRE_DAYS = 90; // データの保存期間 (単位:日)
	const int OUTPUT_FILE_EXPIRE_DAYS = 7; // 出力ファイルの保存期間 (単位:日)
	const int TEMP_FILE_EXPIRE_DAYS = 3; // 一時ファイルの保存期間 (単位:日)

	final public const E_CANCEL_PROC_USER = 500; // ユーザによる中止 (AppException::$code)
//	final public const E_CANCEL_PROC_SYSTEM = 501; // システムによる強制中断 (〃)

	use S01Const; // (カラム対応表) (長いのでこのファイルから分離)

	// マスタデータ
	protected static array $mdb = [
		'extract_mode' => [
			0 => '駅', 
			1 => '中心町丁目', 
			2 => '周辺町丁目（400m）', 
			3 => '市区町村', 
			4 => '周辺町丁目（800m）', 
		], 
		'type' => [
			1 => 'マンション', 
			2 => '木造他', 
			3 => '軽量鉄骨', 
			4 => '重量鉄骨', 
			5 => '戸建', 
			6 => 'テラスハウス', 
		], 
		'elevator_sign' => [
			0 => 'なし', 
			1 => 'あり', 
		], 
		'parking_price_sign' => [
			0 => '駐車料金別', 
			1 => '駐車料金込み', 
		], 
		'direction' => [
			0 => '不明', 
			1 => '北', 
			2 => '西', 
			3 => '南', 
			4 => '東', 
			5 => '北西', 
			6 => '北東', 
			7 => '南西', 
			8 => '南東', 
		], 
	];

	protected Cache $cache;
	protected array $batch_setting; // メモリ内キャッシュ用
	protected array $service_stats = []; // 〃
	protected array $dimension_range_table = []; // 〃

	// コンストラクタ
	public function __construct(Container $container) {
		parent::__construct($container);
		$this->cache = new Cache([
			'namespace' => static::CACHE_NAMESPACE, 
			'expire' => static::CACHE_EXPIRE, 
			'redis' => $this->setting['db']['redis']
		]);
	}

	/**
	 * 査定要求リスト取得
	 */
	public function getRequests(array $options = []): array|false {
		$options = \array_replace([
			'detail' => false, 
			'limit' => 50, 
		], $options);
		$sql = "SELECT"
				." R.request_id"
				.", R.status"
				.", R.operation_request"
				.", R.input_row_num"
				.", to_char(R.upload_date, 'YYYY/MM/DD HH24:MI:SS') AS upload_date"
				.", to_char(R.start_date, 'YYYY/MM/DD HH24:MI:SS') AS start_date"
				.", to_char(R.complete_date, 'YYYY/MM/DD HH24:MI:SS') AS complete_date"
				.", R.upload_filename"
				.", R.output_filename"
				.", ".($options['detail'] ? "CASE"
					." WHEN R.status = 2 THEN S.completed_row_num" // 処理中(2)の場合は処理済み件数を取得 (進捗表示用)
					." WHEN R.status = 0 THEN S.inserted_row_num" // 準備中(0)の場合は登録済み件数を取得 (進捗表示用)
					." ELSE NULL END" : 'NULL')." AS completed_row_num"
			." FROM bat_s01_request R"
				.($options['detail'] ? " LEFT JOIN bat_s01_request_status S ON S.request_id = R.request_id" : '')
			." ORDER BY R.request_id DESC LIMIT ".(int)$options['limit'];
		$rows = $this->db->query($sql)->fetchAll();
		// 調整
		foreach (\array_keys($rows) as $key) {
			if ((int)$rows[$key]['status'] !== 3 && (int)$rows[$key]['status'] !== 4) { // 状態が正常終了(3)と警告終了(4)以外の場合
				$rows[$key]['output_filename'] = null;
			}
		}
		return $rows;
	}

	/**
	 * 完了状況を判定
	 * 返り値がintの場合はbat_s01_requestのstatusの更新にそのまま利用可能
	 * @return int 判定結果 (3:正常終了, 4:警告終了(エラーあり), null:未完了, false:対象レコードなし(例外))
	 */
	public function getCompleteStatus(int $request_id): int|null|false {
		$sql = "SELECT DISTINCT status FROM bat_s01_valuation WHERE request_id = ".$request_id;
		$rows = $this->db->query($sql)->fetchAll();
		if (empty($rows)) {
			return false; // 対象レコードなし(例外)
		}
		$statuses = \array_fill_keys(\array_column($rows, 'status'), true);
		if (isset($statuses[0]) || isset($statuses[1])) { // 未処理(0)や処理中(1)がある場合
			return null; // null:未完了
		}
		if (isset($statuses[-1])) { // エラー(-1)がある場合
			return 4; // 4:警告終了(エラーあり)
		}
		return 3; // 3:正常終了
	}

	/**
	 * 入力ファイル名取得
	 * (仕様的には査定要求毎にユニークなファイル名になれば何でもOK)
	 */
	public static function getInputFileName(int $request_id): string {
		return 'valuation_input_'.$request_id.'.dat';
	}

	/**
	 * 査定要求IDの発行と査定要求レコードの作成
	 */
	public function initValuation(int $input_file_type, string $input_file_name): int {
		$sql = "INSERT INTO bat_s01_request (request_id, status, upload_filename, upload_date, input_file_type, created_date, updated_date) VALUES ("
			."nextval('bat_s01_request_seq'), "
			."NULL, "
			.":upload_filename, "
			."CURRENT_TIMESTAMP, "
			.$input_file_type.", "
			."CURRENT_TIMESTAMP, "
			."CURRENT_TIMESTAMP"
		.") RETURNING request_id";
		$vars = [
			'upload_filename' => $input_file_name, 
		];
		if (($request_id = (int)$this->db->query($sql, $vars)->fetchColumn()) === 0) {
			throw new AppException('査定要求IDの発行に失敗しました');
		}
		$sql = "INSERT INTO bat_s01_request_status (request_id, inserted_row_num, completed_row_num) VALUES (".$request_id.", 0, 0)";
		if (!$this->db->exec($sql)) {
			throw new AppException('査定要求状況レコードの登録に失敗しました');
		}
		return $request_id;
	}

	/**
	 * 査定要求レコードを取得
	 * (FOR UPDATEの場合のトランザクション制御は呼び出し元で行うこと)
	 */
	public function getRequest(int $request_id, bool $for_update = false): ?array {
		$sql = "SELECT * FROM bat_s01_request WHERE request_id = ".$request_id.($for_update ? " FOR UPDATE" : '');
		$row = $this->db->query($sql)->fetchOne();
		return !empty($row) ? $row : null;
	}

	/**
	 * 査定要求レコードの処理要求を取得
	 * (現状、キャンセル要求のみ)
	 */
	public function getOperationRequest(int $request_id): ?int {
		$sql = "SELECT operation_request FROM bat_s01_request WHERE request_id = ".$request_id;
		$col = $this->db->query($sql)->fetchColumn();
		return $col === null ? null : (int)$col;
	}

	/**
	 * 査定要求レコードを変更
	 */
	public function updateRequest(int $request_id, array $data): int|false {
		$data = \array_intersect_key($data, self::VALUATION_REQUEST_EDITABLE_COLUMNS);
		if (empty($data)) {
			return false;
		}
		$cols = [];
		$vars = [];
		foreach ($data as $key => $val) {
			$vars[$key] = [$val, self::VALUATION_REQUEST_EDITABLE_COLUMNS[$key]];
			$cols[] = $key.' = :'.$key;
		}
		$sql = "UPDATE bat_s01_request SET ".\implode(', ', $cols).", updated_date = CURRENT_TIMESTAMP WHERE request_id = :request_id";
		$vars = \array_replace($vars, [
			'request_id' => [$request_id, Db::T_INT], 
		]);
		return $this->db->exec($sql, $vars);
	}

	/**
	 * API用の査定要求IDの発行
	 */
	public function genApiRequestId(): int {
		$sql = "SELECT nextval('bat_s01_api_request_id_seq') AS request_id";
		if (($request_id = (int)$this->db->query($sql)->fetchColumn()) === 0) {
			throw new AppException('査定要求IDの発行に失敗しました');
		}
		return $request_id;
	}

	/**
	 * 抽出条件の面積範囲算出用の値を取得
	 */
	public function getDimensionRangeAdjuster(float $dimension, bool $is_api = false): array|false {
		// レンジテーブル取得
		$class_id = $is_api ? 2 : 1;
		if (!empty($this->dimension_range_table[$class_id])) { // 取得済みならそれを利用
			$rows = $this->dimension_range_table[$class_id];
		} else { // 未取得ならキャッシュかDBから取得
			$cache_key = 'dimension_range_table_'.$class_id;
			$rows = $this->cache->get($cache_key); // 先ずはキャッシュを取得
			if ($rows === false) { // キャッシュになければDBから取得
				$sql = "SELECT dimension_to, range_from, range_to FROM bat_s01_dimension_condition WHERE class_id = ".$class_id." ORDER BY dimension_to";
				$rows = $this->db->query($sql)->fetchAll();
				if ($rows !== false) { // 取得できたらキャッシュに保存
					$this->cache->set($cache_key, $rows, 60);
				}
			}
			if (empty($rows)) {
				return false;
			}
			$this->dimension_range_table[$class_id] = $rows;
		}
		// レンジ算出
		$range = false;
		foreach ($rows as $row) {
			$range = [
				'from' => (float)$row['range_from'], 
				'to' => (float)$row['range_to'], 
			];
			if ($dimension < (float)$row['dimension_to']) {
				break;
			}
		} // 条件に一致するレコードが無かった場合は最後の(上限の一番大きな)レコードが返る
		return $range;
	}

	/**
	 * 設定取得
	 */
	public function getSetting(?string $name = null): array|string|false {
		if (isset($this->batch_setting)) { // 取得済みならそれを利用
			$rows = $this->batch_setting;
		} else { // 未取得ならキャッシュかDBから取得
			$cache_key = 'setting';
			$rows = $this->cache->get($cache_key);
			if ($rows === false) {
				$sql = "SELECT key, value FROM bat_setting";
				$rows = $this->db->query($sql)->fetchAllKeyValue();
				if ($rows !== false) { // 取得できたらキャッシュに保存
					$this->cache->set($cache_key, $rows, 60);
				}
			}
			$this->batch_setting = $rows;
		}
		return $name !== null ? $rows[$name] : $rows;
	}

	/**
	 * 統計情報(asp_service_stats内の各データ)取得
	 */
	public function getServiceStats(string $name): string|array|null|false {
		if (isset($this->service_stats[$name])) { // 取得済みならそれを利用
			$row = $this->service_stats[$name];
		} else { // 未取得ならキャッシュかDBから取得
			$cache_key = 'stats:'.$name;
			$row = $this->cache->get($cache_key);
			if ($row === false) {
				$sql = "SELECT data FROM asp_service_stats WHERE service_id = ".static::ASP_SERVICE_ID." AND name = :name";
				$row = $this->db->query($sql, ['name' => $name])->fetchColumn();
				if ($row !== false) { // 取得できたらキャッシュに保存
					$this->cache->set($cache_key, $row, 60);
				}
			}
			$this->service_stats[$name] = $row;
		}
		return $row;
	}

	/**
	 * 入力CSVファイルの各行を検証して査定レコードを作成
	 *
	 * (一度しか呼ばれない(initコマンドから呼ばれる)ので排他制御はしない)
	 */
	public function saveInputRowsFromCsv(int $request_id) :void {
		$request_row = $this->getRequest($request_id); // 現在の状態を取得
		if (empty($request_row)) {
			throw new AppException('指定された査定要求が存在しませんでした [request_id='.$request_id.']');
		} elseif ($request_row['status'] !== null) { // 未処理(null)以外の場合は例外
			throw new AppException('未処理以外の状態のレコードを処理しようとしました [status='.$request_row['status'].']');
		}
		$this->updateRequest($request_id, ['status' => 0]); // (0:準備中)
		$csv_file_path = TEMP_PATH.static::getInputFileName($request_id);
		$fp = \fopen($csv_file_path, 'r');
		$header = \fgets($fp); // 1行目は項目名が日本語で書かれたヘッダ (仕様)
		$src_enc = \mb_detect_encoding($header, ['ASCII', 'JIS', 'UTF-8', 'eucJP-win', 'EUC-JP', 'SJIS-win', 'SJIS']);
		if ($src_enc === APP_ENC) { // 文字コードが同じ場合
			$src_enc = null; // (null:変換不要)
		}
		$separator = (int)$request_row['input_file_type'] === 2 ? "\t" : ',';
		$seq_id = 0; // 連番 (CSV内で一意になるように採番する)
		$rows = []; // (処理ブロック(INPUT_CSV_CHUNK_SIZE)毎に初期化される)
		$i = 0; // (〃)
		$e_cancel = (new AppException())->setCode(self::E_CANCEL_PROC_USER);
		try {
			while (true) {
				$line = \fgets($fp);
				if ($line !== false && \trim($line) !== '') { // (空行は無視)
					$src_enc !== null && $line = \mb_convert_encoding($line, APP_ENC, $src_enc); // 文字コードの変換が必要なら変換
					$row = \str_getcsv($line, $separator, '"', "\\");
					$row = $this->makeInputRowFromArray($row); // 入力データ(添字配列)からカラム名をキーにした連想配列を作成
					$row = $this->normalizeInputRow($row); // 各項目の値を正規化
					$validation_result = $this->validateInputRow($row); // 各項目の値を検証
					$row['input_row'] = \serialize($row); // 行をそのまま保存
					$row['validation_result'] = $validation_result;
					$rows[$seq_id++] = $row; // (配列の添字がbat_s01_valuation.seq_idとして保存されるので重複NG)
					$i++;
				}
				// 査定レコードの登録 (複数レコードをまとめて処理)
				if ($i >= static::INPUT_CSV_CHUNK_SIZE || $line === false) { // ブロックサイズに達したかファイルの終端に達したら
					$this->getOperationRequest($request_id) === 1 && throw $e_cancel; // キャンセル要求が出ていたら中止
					if ($this->saveInputRows($request_id, $rows) === false) { // 査定レコードとして保存
						$this->updateRequest($request_id, ['status' => -9]); // (-9:異常終了)
					}
					$rows = [];
					$i = 0;
				}
				if ($line === false) { // ファイルの終端に達したら終了
					break;
				}
			}
			\fclose($fp);
			$this->getOperationRequest($request_id) === 1 && throw $e_cancel; // キャンセル要求が出ていたら中止
			$this->sortInputRows($request_id); // 処理順をセット
			$sql = "SELECT COUNT(*) AS num FROM bat_s01_valuation WHERE request_id = ".$request_id;
			$input_row_num = (int)$this->db->query($sql)->fetchColumn(); // 入力レコード数を取得
			$this->updateRequest($request_id, ['status' => 1, 'input_row_num' => $input_row_num]); // (1:処理待ち)
		} catch (AppException $e) {
			if ($e->getCode() !== self::E_CANCEL_PROC_USER) { // キャンセル以外の例外はそのまま投げ直す
				throw $e;
			}
			$this->updateRequest($request_id, ['status' => -8]); // 状態更新 (-8:ユーザ操作による中止)
			$this->dlog('cancel init (user request)', ['request_id' => $request_id]);
			// 追加したレコードを削除
			$sql = "DELETE FROM bat_s01_valuation WHERE request_id = ".$request_id;
			$this->db->exec($sql);
		}
		\unlink($csv_file_path); // CSVファイル削除
	}

	/**
	 * 入力データ(添字配列)からカラム名をキーにした連想配列を作成
	 */
	public function makeInputRowFromArray(array $row, bool $allow_overflow = true): array {
		$column_num = \count(static::INPUT_CSV_COLUMNS); // 仕様的に要求するカラム数
		$row_num = \count($row);
		if ($row_num < $column_num) {
			$row = \array_merge($row, \array_fill(0, $column_num - $row_num, null)); // 足りない分をnullで埋める
		} elseif ($row_num > $column_num) {
			$overflow = $allow_overflow ? \array_slice($row, $column_num) : null; // 超過分
			$row = \array_slice($row, 0, $column_num); // 超過分を削除 (旧システムでは(たぶん)意図せずそうなっているので合わせる)
		}
		$row = \array_combine(static::INPUT_CSV_COLUMNS, $row); // 配列の添字をキー(bat_s01_valuationのカラム名)に変える
		if (!empty($overflow)) {
			$row = \array_merge($row, $overflow); // 末尾に超過分(添字配列)を追加
		}
		return $row;
	}

	/**
	 * 入力データの各値を調整 (バリデーション前に呼び出される)
	 * (現状、station_idとchomoku_cdのtrimのみ)
	 */
	public function normalizeInputRow(array $row) :array {
		isset($row['station_id']) && $row['station_id'] = \trim((string)$row['station_id']);
		isset($row['chomoku_cd']) && $row['chomoku_cd'] = \trim((string)$row['chomoku_cd']);
		return $row;
	}

	/**
	 * 入力データをDBに登録 (BULK INSERT)
	 */
	public function saveInputRows(int $request_id, array $rows, bool $is_api = false): int|false {
		$db = $this->db; // (alias)
		$table_name = $is_api ? 'bat_s01_api_valuation' : 'bat_s01_valuation';
		$sql_base = "INSERT INTO ".$table_name." (request_id, seq_id, status, re_id, room_id, sample_mode_id, extract_mode_id, re_address, re_time_walk, re_time_bus, re_year_passed, re_type, re_dimension, re_direction, re_level, re_elevator_sign, re_max_level, re_parking, re_price_sum, re_input_1, re_input_2, re_input_3, re_input_4, re_input_5, re_input_6, re_input_7, re_input_8, station_id, chomoku_cd, created_date, remarks, key_1, key_2, key_3, trafic, railroad, station, bus_sign, term, vacancy_month_from, vacancy_month_to, time_walk_from, time_walk_to, year_passed_from, year_passed_to, type_from, type_to, dimension_from, dimension_to, max_level_from, max_level_to, parking_sign, elevator_sign, created_by, chomoku_name, direction_name, extract_mode_name, type_name, sample_num, chomoku_id, chomoku_ids, state_id, city_id, validation_result, input_row) VALUES ";
		$i = 0;
		$j = 0;
		$error_num = 0;
		$last = \count($rows);
		$values = '';
		$c_station = []; // 取得済み属性データ(メモリ内キャッシュ) (最大要素数は$rowsの件数に比例するのでメモリ使用量に注意)
		$c_chomoku = []; // 〃
		$c_arounds = []; // 〃
		foreach ($rows as $key => $row) {
			$no_error = $row['validation_result'] === true; // 入力エラーなしフラグ
			// 駅名や町丁目名など必要な情報を取得してセット
			// (当初は全件INSERT後に1つのSQLで全件更新していたが、10万件単位の大量レコードの場合の応答が非常に悪かったので、INSERT時に1件ずつ処理するようにした)
			$row = \array_replace($row, [
				'state_id' => null, 
				'city_id' => null, 
				'chomoku_id' => null, 
				'chomoku_ids' => null, 
				'chomoku_name' => null, 
			]);
			if ($no_error) { // 入力エラーが無い場合のみ
				$station_id = is_set($row['station_id']) ? (int)$row['station_id'] : null;
				$chomoku_cd = is_set($row['chomoku_cd']) ? $row['chomoku_cd'] : null;
				// 駅と町丁目の属性データ
				$get_station_id = $station_id !== null && !isset($c_station[$station_id]) ? $station_id : null; // 入力があって未取得なら取得
				$get_chomoku_cd = $chomoku_cd !== null && !isset($c_chomoku[$chomoku_cd]) ? $chomoku_cd : null; // 〃
				if ($get_station_id !== null || $get_chomoku_cd !== null) {
					$data = $this->getAreaAttributeData($get_station_id, $get_chomoku_cd);
					// 取得できたら取得済みデータに格納
					if (isset($data['station'])) {
						$c_station[$station_id] = $data['station'];
					}
					if (isset($data['chomoku'])) {
						$c_chomoku[$chomoku_cd] = $data['chomoku'];
					}
				}
				// 各情報をセット (取得済みデータから)
				if ((int)$row['extract_mode_id'] === 0) { // 駅
					if (empty($c_station[$station_id])) { // IDに対応する駅がない場合は入力エラーとする
						$row['validation_result'] = ['station_id' => '駅コードがマスタにありません'];
						$no_error = false;
					} else {
						$row['state_id'] = $c_station[$station_id]['state_id'];
						$row['city_id'] = $c_station[$station_id]['city_id'];
						$row['station'] = $c_station[$station_id]['station_name'];
						if ($chomoku_cd !== null) {
							$row['chomoku_name'] = $c_chomoku[$chomoku_cd]['chomoku_name'] ?? null;
						}
					}
				} else { // 駅以外
					if (empty($c_chomoku[$chomoku_cd])) { // コードに対応する町丁目がない場合は入力エラーとする
						$row['validation_result'] = ['chomoku_cd' => '町丁目コードがマスタにありません'];
						$no_error = false;
					} else {
						$row['state_id'] = $c_chomoku[$chomoku_cd]['state_id'];
						$row['city_id'] = $c_chomoku[$chomoku_cd]['city_id'];
						$row['chomoku_id'] = $c_chomoku[$chomoku_cd]['chomoku_id'];
						$row['chomoku_name'] = $c_chomoku[$chomoku_cd]['chomoku_name'];
						if ($station_id !== null) {
							$row['station'] = $c_station[$station_id]['station_name'] ?? null;
						}
					}
				}
				// 周辺町丁目 (抽出方法が周辺町丁目(*m)の場合のみ)
				if ($no_error && ((int)$row['extract_mode_id'] === 2 || (int)$row['extract_mode_id'] === 4)) {
					if (!isset($c_arounds[$chomoku_cd][(int)$row['extract_mode_id']])) { // 未取得の場合はDBから取得
						$sql = "SELECT around_chomoku_id FROM asp_around_chomoku WHERE chomoku_id = ".$row['chomoku_id']
							." AND buff_dist <= ".self::AROUND_CHOMOKU_DIST[(int)$row['extract_mode_id']] // (800の場合は400も含めるので"以下")
							." AND around_chomoku_id != ".$row['chomoku_id'] // (自身が必ず含まれているか保証がないので除外して別途追加(buildCondForCloudメソッド内にて)する仕様)
							." ORDER BY chomoku_id";
						$_rows = $this->db->query($sql)->fetchAll();
						$_rows !== false && $c_arounds[$chomoku_cd][(int)$row['extract_mode_id']] = \array_column($_rows, 'around_chomoku_id');
					}
					$row['chomoku_ids'] = $c_arounds[$chomoku_cd][(int)$row['extract_mode_id']] ?? null;
				}
			}
			// 登録
			$values .= "("
				.$request_id
				.", ".(int)$key
				.", ".$db->int($no_error ? 0 : -1); // (0:未処理, -1:エラー)
			if ($no_error) {
				$values .= ", ".$db->string($row['re_id'])
					.", ".$db->string($row['room_id'])
					.", ".$db->int($row['sample_mode_id'])
					.", ".$db->int($row['extract_mode_id'])
					.", ".$db->string($row['re_address'])
					.", ".$db->int($row['re_time_walk'])
					.", ".$db->int($row['re_time_bus'])
					.", ".$db->int($row['re_year_passed'])
					.", ".$db->int($row['re_type'])
					.", ".$db->float($row['re_dimension'])
					.", ".$db->int($row['re_direction'])
					.", ".$db->int($row['re_level'])
					.", ".$db->int($row['re_elevator_sign'])
					.", ".$db->int($row['re_max_level'])
					.", ".$db->int($row['re_parking'])
					.", ".$db->int($row['re_price_sum'])
					.", ".$db->float($row['re_input_1'])
					.", ".$db->float($row['re_input_2'])
					.", ".$db->float($row['re_input_3'])
					.", ".$db->float($row['re_input_4'])
					.", ".$db->float($row['re_input_5'])
					.", ".$db->float($row['re_input_6'])
					.", ".$db->float($row['re_input_7'])
					.", ".$db->float($row['re_input_8'])
					.", ".$db->int($row['station_id'])
					.", ".$db->string($row['chomoku_cd'])
					.", CURRENT_TIMESTAMP(0)" // (秒に丸める)
					.", ".$db->string($row['remarks'])
					.", ".$db->string($row['key_1'])
					.", ".$db->string($row['key_2'])
					.", ".$db->string($row['key_3'])
					.", ".$db->string($row['trafic'])
					.", ".$db->string($row['railroad'])
					.", ".$db->string($row['station'])
					.", ".$db->int($row['bus_sign'])
					.", ".$db->int($row['term'])
					.", ".$db->int($row['vacancy_month_from'])
					.", ".$db->int($row['vacancy_month_to'])
					.", ".$db->int($row['time_walk_from'])
					.", ".$db->int($row['time_walk_to'])
					.", ".$db->int($row['year_passed_from'])
					.", ".$db->int($row['year_passed_to'])
					.", ".$db->int($row['type_from'])
					.", ".$db->int($row['type_to'])
					.", ".$db->float($row['dimension_from'])
					.", ".$db->float($row['dimension_to'])
					.", ".$db->int($row['max_level_from'])
					.", ".$db->int($row['max_level_to'])
					.", ".$db->int($row['parking_sign'])
					.", ".$db->int($row['elevator_sign'])
					.", ".$db->string($row['created_by'])
					.", ".$db->string($row['chomoku_name'])
					.", ".$db->string(self::$mdb['direction'][$row['re_direction']] ?? null)
					.", ".$db->string(self::$mdb['extract_mode'][$row['extract_mode_id']] ?? null)
					.", ".$db->string(self::$mdb['type'][$row['re_type']] ?? null);
			} else { // 入力エラーのある行はnullで埋める
				$values .= ", null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, CURRENT_TIMESTAMP, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null";
			}
			$values .= ", 0" // sample_num (🐤エラー時でも0を返す必要あり)
				.", ".$db->int($row['chomoku_id'])
				.", ".$db->string($this->db->arr2str($row['chomoku_ids']))
				.", ".$db->int($row['state_id'])
				.", ".$db->int($row['city_id'])
				.", ".$db->string(\json_encode($row['validation_result'], \JSON_UNESCAPED_UNICODE))
				.", ".$db->string($no_error ? null : $row['input_row'])
			."), ";
			$i++;
			$j++;
			$no_error or $error_num++;
			if ($j >= self::INPUT_BULK_INSERT_SIZE || $i >= $last) { // 上限に達したか最終レコードならSQL実行
				$sql = $sql_base.\rtrim($values, ', ');
				if (!$this->db->exec($sql)) {
					return false;
				}
				$values = '';
				$j = 0;
			}
		}
		if (!$is_api) {
			// 登録済み件数と処理済み件数(どちらも表示用の概算値)をカウントアップ (入力エラーのレコードは査定処理が実行されないのでこの時点で処理済みにカウントする)
			$sql = "UPDATE bat_s01_request_status SET inserted_row_num = COALESCE(inserted_row_num, 0) + ".$i.", completed_row_num = COALESCE(completed_row_num, 0) + ".$error_num." WHERE request_id = ".$request_id;
			$this->db->exec($sql);
		}
		return $i;
	}

	/**
	 * 駅と町丁目の属性データを取得
	 */
	public function getAreaAttributeData(?int $station_id = null, ?string $chomoku_cd = null): ?array {
		if ($station_id === null && $chomoku_cd === null) {
			return null;
		}
		$result = [];
		if ($station_id !== null && $chomoku_cd !== null) {
			// 駅と町丁目を取得
			$sql = "SELECT C.state_id AS station_state_id, S.city_id AS station_city_id, S.long_name AS station_name, CH.*"
				." FROM asp_station S LEFT JOIN asp_city C ON C.city_id = S.city_id"
				." CROSS JOIN (SELECT H.chomoku_id, H.state_id AS chomoku_state_id, H.city_id AS chomoku_city_id, H.name AS chomoku_name FROM asp_chomoku H WHERE H.chomoku_cd = ".$this->db->string($chomoku_cd).") CH"
				." WHERE S.station_id = ".$station_id;
		} elseif ($station_id !== null) {
			// 駅だけ取得
			$sql = "SELECT C.state_id AS station_state_id, S.city_id AS station_city_id, S.long_name AS station_name FROM asp_station S LEFT JOIN asp_city C ON C.city_id = S.city_id WHERE S.station_id = ".$station_id;
		} else {
			// 町丁目だけ取得
			$sql = "SELECT H.chomoku_id, H.state_id AS chomoku_state_id, H.city_id AS chomoku_city_id, H.name AS chomoku_name FROM asp_chomoku H WHERE H.chomoku_cd = ".$this->db->string($chomoku_cd);
		}
		$row = $this->db->query($sql)->fetchOne();
		if (!empty($row['station_state_id'])) {
			$result['station'] = [
				'state_id' => (int)$row['station_state_id'], 
				'city_id' => (int)$row['station_city_id'], 
				'station_name' => $row['station_name'], 
			];
		}
		if (!empty($row['chomoku_id'])) {
			$result['chomoku'] = [
				'chomoku_id' => (int)$row['chomoku_id'], 
				'state_id' => (int)$row['chomoku_state_id'], 
				'city_id' => (int)$row['chomoku_city_id'], 
				'chomoku_name' => $row['chomoku_name'], 
			];
		}
		return $result;
	}

	/**
	 * 処理順をセット
	 *
	 * 査定処理時にDB側のキャッシュが効率良く使われるように駅や町丁目単位に並べる
	 * TODO: 100万件とかだと結構な時間がかかってその間キャンセル要求に応えられないので改善の余地あり
	 */
	public function sortInputRows(int $request_id): int|false {
		$sql = "UPDATE bat_s01_valuation SET order_id = T.order_id"
			." FROM ("
				."SELECT T0.request_id, T0.seq_id, ROW_NUMBER() OVER (ORDER BY T0.extract_mode_id, T0.station_id, T0.chomoku_cd, T0.seq_id) AS order_id FROM bat_s01_valuation T0 WHERE T0.request_id = ".$request_id." AND T0.status = 0" // (status=0:未処理)
			.") T"
			." WHERE bat_s01_valuation.request_id = T.request_id AND bat_s01_valuation.seq_id = T.seq_id";
		return $this->db->exec($sql);
	}

	/**
	 * 最も古いキュー(査定要求レコード)の査定処理を実行(valuateコマンド呼び出し)
	 *
	 * 処理中のキューがある場合は実行しない (同時に複数のジョブを動作させない)
	 * initコマンド終了時と、valuateコマンド終了時に呼び出される
	 * initコマンド終了時に他のキューの処理中だった場合は実行されず、その処理中のvaluateコマンドの終了時に改めて呼び出される (valuateコマンドが数珠つなぎ的に実行されていく)
	 * 
	 * @return ?int 実行されたvaluateコマンドのPID (実行しなかった場合はnull)
	 */
	public function executeValuation(): ?int {
		$request_id = null;
		$pid = null;
		$this->db->begin();
		try {
			$this->db->lock('bat_s01_request', 'ACCESS EXCLUSIVE'); // (SELECTもブロックされるので注意)
			// 処理中のキューがあるか確認
			$sql = "SELECT request_id FROM bat_s01_request WHERE status = 2 ORDER BY request_id LIMIT 1"; // (status=2:処理中) (仕組み的には1レコードしか存在しないはず)
			$row = $this->db->query($sql)->fetchOne();
			$valuating = empty($row['request_id']) ? null : (int)$row['request_id'];
			if (empty($valuating)) { // 処理中のキューが無い場合のみ実行
				// 最も古い処理待ちのキューを取得
				$sql = "SELECT request_id FROM bat_s01_request WHERE status = 1 ORDER BY request_id LIMIT 1"; // (status=1:処理待ち)
				$row = $this->db->query($sql)->fetchOne();
				$request_id = empty($row['request_id']) ? null : (int)$row['request_id'];
				if (!empty($request_id)) { // 処理待ちのキューがあったら状態を処理中に変えて査定処理を実行する
					$this->updateRequest($request_id, ['status' => 2, 'start_date' => date('Y/m/d H:i:s')]); // (2:処理中)
					\exec('/usr/bin/php '.CLI_ROOT.'run.php valuate '.$request_id.' >/dev/null 2>&1 & echo $!', $output); // valuateコマンド呼び出し(バックグラウンド)
					$pid = isset($output[0]) ? (int)$output[0] : 0;
				}
			} // 処理中のキューがある場合は実行しない(処理中のキューが完了した時に改めて実行する)
		} catch (\Exception $e) {
			$this->db->rollback();
			throw $e;
		}
		$this->db->commit();
		$pid && $this->updateRequest($request_id, ['pid' => $pid]); // (これが失敗してもrollbackはしないのでトランザクション外で)
		$this->dlog(__METHOD__, ['running_id' => $valuating, 'target_id' => $request_id, 'job_pid' => $pid]); // ログ記録
		return $pid;
	}

	/**
	 * 査定レコードの査定処理を実行 (order_id順に1レコードだけ)
	 * 
	 * @return ?bool 実行結果 処理するレコードがもう無い(査定完了)場合はnullが返る
	 */
	public function valuateInputRow(int $request_id, bool $is_api = false): ?bool {
		$table_name = $is_api ? 'bat_s01_api_valuation' : 'bat_s01_valuation';
		// 処理すべきレコードの実行権を取得 (将来的にマルチプロセスにするかもしれないので排他制御しておく)
		$this->db->begin();
		try {
			// 処理するレコードを取得
			$sql = "SELECT * FROM ".$table_name." WHERE request_id = ".$request_id." AND status = 0 ORDER BY order_id LIMIT 1 FOR UPDATE"; // (status=0:未処理)
			$input_row = $this->db->query($sql)->fetchOne();
			if (!empty($input_row)) { // 処理するレコードがあったら処理中に変更
				$sql = "UPDATE ".$table_name." SET status = 1 WHERE request_id = ".$request_id." AND seq_id = ".(int)$input_row['seq_id']; // (status=1:処理中)
				$this->db->exec($sql) or $this->throwQueryException('状態の変更に失敗しました', $sql);
			}
		} catch (Exception $e) {
			$this->db->rollback();
			throw $e;
		}
		$this->db->commit();
		if (empty($input_row)) { // 処理するレコードがもう無い(査定完了)場合
			return null;
		}
		// 設定取得
		$settings = $this->getSetting();
		$sample_num_limit = (int)($settings[$is_api ? 'api_sample_num_limit' : 'sample_num_limit'] ?? static::SAMPLE_NUM_LIMIT_DEFAULT);
		$sample_num_min = $is_api ? (int)$settings['api_sample_num_min'] : (int)$settings['sample_num_min'];
		$sample_num_max = $is_api ? (int)$settings['api_sample_num_max'] : (int)$settings['sample_num_max'];
		// 査定
		$cond = $this->buildCondForCloud($input_row, $is_api); // クラウドに合わせた査定条件を$input_rowから作成 (クラウドのモデルクラスをベースにしているので)
		$sql = "SELECT "
			."T1.*"
			.", ROUND(T1.coe_price_sum) AS price_sum"
			.", ROUND(T1.coe_price_sum_sd) AS price_sum_sd"
			.", ROUND(T1.coe_price_sum + COALESCE(T1.coe_price_sum_sd, 0) * 2) AS price_sum_limit" // (🐤バッチ独自)(クラウドは表示時に算出) (仕様書には1000円単位に四捨五入と書いてあるが実装は少数を丸めてるだけなのでそれに合わせる)
			.", ROUND((T1.coe_price_sum + COALESCE(T1.coe_price_sum_sd, 0) * 2) / ".(float)$input_row['re_dimension']."::REAL / 0.3025) AS price_unit_limit" // (🐤〃)
			.", ROUND(T1.coe_price_sum + T1.coe_price_sum * T1.keymoney / 24) AS price_sum_key0" // 丸める前の値で計算 (🐤バッチ独自)(クラウドは四捨五入後の礼金)
			.", ROUND(T1.coe_price_sum + T1.coe_price_sum * (T1.keymoney - 1) / 24) AS price_sum_key1" // 🐤〃
			.", ROUND(T1.coe_price_sum + T1.coe_price_sum * (T1.keymoney - 2) / 24) AS price_sum_key2" // 🐤〃
			.", ROUND(T1._price_sum_max) as price_sum_max" // (🐤coe_price_sumが丸められなくなったのでここで丸める)
			.", ROUND(T1._price_sum_min) as price_sum_min" // (🐤〃)
			.", ROUND(T1.coe_price_sum / ".(float)$input_row['re_dimension']."::REAL / 0.3025) AS price_unit" // 総平均に対して坪単価を計算 (🐤バッチ独自)(クラウドはサンプル毎に坪単価を算出してから平均)
			.", ROUND(T1.coe_price_sum_sd / ".(float)$input_row['re_dimension']."::REAL / 0.3025) AS price_unit_sd" // 🐤〃
			.", ROUND(T1._price_sum_max / ".(float)$input_row['re_dimension']."::REAL / 0.3025) AS price_unit_max" // 🐤〃
			.", ROUND(T1._price_sum_min / ".(float)$input_row['re_dimension']."::REAL / 0.3025) AS price_unit_min" // 🐤〃
			." FROM (SELECT "
				."AVG(T0.coe_price_sum) AS coe_price_sum" // 丸めない(🐤バッチ独自)
				.", STDDEV_SAMP(T0.coe_price_sum) AS coe_price_sum_sd" // 丸めない(🐤バッチ独自)
				.", ROUND(AVG(T0.price_sum)) AS org_price_sum" // (🐤バッチ独自項目)
				.", AVG(T0.deposit) AS deposit" // 丸めない(🐤バッチ独自)
				.", AVG(T0.keymoney) AS keymoney" // 🐤〃
				.", COUNT(*) AS sample_num"
				.", MAX(T0.coe_price_sum) AS _price_sum_max"
				.", MIN(T0.coe_price_sum) AS _price_sum_min"
				.", TO_CHAR(MIN(T0.date_input), 'YYYYMM')::INTEGER AS term_from" // (🐤バッチ独自項目)
				.", TO_CHAR(MAX(T0.date_input), 'YYYYMM')::INTEGER AS term_to" // (🐤バッチ独自項目)
				." FROM (".$this->buildSqlCoefficient($cond['cond'], $cond['room_cond'], $settings).") T0 "
			.") T1";
		$row = $this->db->query($sql)->fetchOne();
		// 間取りグループ別の査定結果(price_sum_key1, sample_num, keymoney)を作成
		if ($is_api || (int)$row['sample_num'] <= 0 || (int)$row['sample_num'] > $sample_num_limit) { // (api版には不要、エラーの場合も不要)
			$group_rows = [];
		} else {
			$sql = "SELECT T1.room_layout_group, T1.keymoney"
					.", ROUND(T1.price_sum + T1.price_sum * (T1.keymoney - 1) / 24) AS price_sum_key1" // 丸める前の値で計算 (🐤バッチ独自)(クラウドは四捨五入後) ＆ 間取り別に平均してから計算 (🐤バッチ独自)(クラウドはサンプル毎にprice_sum_key1を計算してから間取り別に平均)
					.", T1.sample_num"
				." FROM (SELECT "
					."T0.room_layout_group"
					.", AVG(T0.coe_price_sum) AS price_sum" // 丸めない(🐤バッチ独自)
					.", AVG(T0.keymoney) AS keymoney" // (🐤〃)
					.", COUNT(*) AS sample_num"
					." FROM (".$this->buildSqlCoefficient($cond['cond'], $cond['room_cond'], $settings).") T0"
					." GROUP BY T0.room_layout_group"
				.") T1"
				." ORDER BY T1.room_layout_group";
			$group_rows = $this->db->query($sql)->fetchAllUnique();
		}
		// 結果を登録
		$remarks = '';
		$status = 2; // (2:処理完了, -1:エラー)
		if ((int)$row['sample_num'] <= 0) { // サンプルなしはエラーとする
			$status = -1;
			$remarks .= 'サンプルデータなし';
		} elseif ((int)$row['sample_num'] > $sample_num_limit) { // 制限数超過もエラーとする
			$status = -1;
			$remarks .= 'サンプル数が制限('.$sample_num_limit.')を超えました。';
			// 査定結果が入っているので、サンプルなしの場合と同じ値になるように書き換える
			$row = \array_replace($row, [
				'sample_num' => 0, 
				'deposit' => null, 
				'keymoney' => null, 
				'price_sum' => null, 
				'price_sum_sd' => null, 
				'price_sum_key0' => null, 
				'price_sum_key1' => null, 
				'price_sum_key2' => null, 
				'price_sum_limit' => null, 
				'price_sum_max' => null, 
				'price_sum_min' => null, 
				'price_unit' => null, 
				'price_unit_sd' => null, 
				'price_unit_limit' => null, 
				'price_unit_max' => null, 
				'price_unit_min' => null, 
				'org_price_sum' => null, 
				'term_from' => null, 
				'term_to' => null, 
			]);
			$group_rows = [];
		} elseif ($sample_num_min > (int)$row['sample_num']) {
			$remarks .= 'Warinig: サンプル数が'.$sample_num_min.'件未満です。';
		} elseif ($sample_num_max < (int)$row['sample_num']) {
			$remarks .= 'Warinig: サンプル数が上限('.$sample_num_max.')を超えました。';
		}
		// 査定結果を書き込み
		$sql = "UPDATE ".$table_name." SET "
			."status = :status"
			.", sample_num = :sample_num"
			.", deposit = :deposit, keymoney = :keymoney"
			.", price_sum = :price_sum, price_sum_sd = :price_sum_sd, price_sum_key0 = :price_sum_key0, price_sum_key1 = :price_sum_key1, price_sum_key2 = :price_sum_key2, price_sum_limit = :price_sum_limit, price_sum_max = :price_sum_max, price_sum_min = :price_sum_min"
			.", price_unit = :price_unit, price_unit_sd = :price_unit_sd, price_unit_limit = :price_unit_limit, price_unit_max = :price_unit_max, price_unit_min = :price_unit_min"
			.", org_price_sum = :org_price_sum"
			.", rg1_price_sum = :rg1_price_sum, rg1_sample_num = :rg1_sample_num, rg1_keymoney = :rg1_keymoney"
			.", rg2_price_sum = :rg2_price_sum, rg2_sample_num = :rg2_sample_num, rg2_keymoney = :rg2_keymoney"
			.", rg3_price_sum = :rg3_price_sum, rg3_sample_num = :rg3_sample_num, rg3_keymoney = :rg3_keymoney"
			.", rg4_price_sum = :rg4_price_sum, rg4_sample_num = :rg4_sample_num, rg4_keymoney = :rg4_keymoney"
			.", rg5_price_sum = :rg5_price_sum, rg5_sample_num = :rg5_sample_num, rg5_keymoney = :rg5_keymoney"
			.", rg6_price_sum = :rg6_price_sum, rg6_sample_num = :rg6_sample_num, rg6_keymoney = :rg6_keymoney"
			.", term_from = :term_from, term_to = :term_to"
			.", remarks = :remarks, cond = :cond"
		." WHERE request_id = :request_id AND seq_id = :seq_id";
		$vars = [
			'request_id' => [$request_id, Db::T_INT], 
			'seq_id' => [$input_row['seq_id'], Db::T_INT], 
			'status' => [$status, Db::T_INT], 
			'sample_num' => [$row['sample_num'], Db::T_INT], 
			'deposit' => [$row['deposit'], Db::T_FLOAT], 
			'keymoney' => [$row['keymoney'], Db::T_FLOAT], 
			'price_sum' => [$row['price_sum'], Db::T_INT], 
			'price_sum_sd' => [$row['price_sum_sd'], Db::T_INT], 
			'price_sum_key0' => [$row['price_sum_key0'], Db::T_INT], 
			'price_sum_key1' => [$row['price_sum_key1'], Db::T_INT], 
			'price_sum_key2' => [$row['price_sum_key2'], Db::T_INT], 
			'price_sum_limit' => [$row['price_sum_limit'], Db::T_INT], 
			'price_sum_max' => [$row['price_sum_max'], Db::T_INT], 
			'price_sum_min' => [$row['price_sum_min'], Db::T_INT], 
			'price_unit' => [$row['price_unit'], Db::T_INT], 
			'price_unit_sd' => [$row['price_unit_sd'], Db::T_INT], 
			'price_unit_limit' => [$row['price_unit_limit'], Db::T_INT], 
			'price_unit_max' => [$row['price_unit_max'], Db::T_INT], 
			'price_unit_min' => [$row['price_unit_min'], Db::T_INT], 
			'org_price_sum' => [$row['org_price_sum'], Db::T_INT], 
			'term_from' => [$row['term_from'], Db::T_INT], 
			'term_to' => [$row['term_to'], Db::T_INT], 
			'remarks' => $remarks, 
			'cond' => \serialize($cond), 
		];
		for ($i = 1; $i <= 6; $i++) {
			$vars['rg'.$i.'_price_sum'] = [$group_rows[$i]['price_sum_key1'] ?? null, Db::T_INT];
			$vars['rg'.$i.'_sample_num'] = [$group_rows[$i]['sample_num'] ?? 0, Db::T_INT];
			$vars['rg'.$i.'_keymoney'] = [$group_rows[$i]['keymoney'] ?? null, Db::T_FLOAT];
		}
		$this->db->exec($sql, $vars) or $this->throwQueryException('結果データの登録に失敗しました', $sql, $vars);
		if (!$is_api) {
			// 処理済み件数(表示用の概算値)をカウントアップ
			$sql = "UPDATE bat_s01_request_status SET completed_row_num = COALESCE(completed_row_num, 0) + 1 WHERE request_id = ".$request_id;
			$this->db->exec($sql);
		}
		return true;
	}

	/**
	 * クラウドに合わせた査定条件データを作成
	 */
	public function buildCondForCloud(array $row, bool $is_api = false): array|false {
		// 抽出方法
		$narrow_type = (int)$row['extract_mode_id'] === 0 ? self::NARROW_TYPE_STATION : self::NARROW_TYPE_TOWN;
		// 建物種別
		if (is_set($row['type_from']) || is_set($row['type_to'])) { // fromかtoに指定がある場合
			$min = is_set($row['type_from']) ? (int)$row['type_from'] : 1;
			$max = is_set($row['type_to']) ? (int)$row['type_to'] - 1 : 6; // (バッチ査定の仕様が"未満"なので-1して合わせる)
			$types = \range($min, $max);
		} else { // 指定がない場合
			$types = match ((int)$row['re_type']) {
				1 => [1], 
				2 => [2, 3, 4], 
				3 => [2, 3, 4], 
				4 => [2, 3, 4], 
				5 => [5], 
				6 => [6], 
			};
		}
		// 築年数
		if (is_set($row['year_passed_from']) || is_set($row['year_passed_to'])) { // fromかtoに指定がある場合
			$year_passed = [
				'min' => is_set($row['year_passed_from']) ? (int)$row['year_passed_from'] : 0, 
				'max' => is_set($row['year_passed_to']) ? (int)$row['year_passed_to'] : 99999, 
			];
		} else { // 指定がない場合
			if ((int)$row['re_year_passed'] === 0) {
				$year_passed = [
					'min' => 0, 
					'max' => 10, 
				];
			} elseif ((int)$row['re_year_passed'] <= 15) {
				$year_passed = [
					'min' => 0, 
					'max' => 16, 
				];
			} else {
				$year_passed = [
					'min' => (int)$row['re_year_passed'] - 10, 
					'max' => (int)$row['re_year_passed'] + 11, 
				];
			}
		}
		if ($narrow_type === self::NARROW_TYPE_STATION) {
			// 徒歩分数
			if ((int)$row['bus_sign'] === 0) { // バスなしの場合
				if (is_set($row['time_walk_from']) || is_set($row['time_walk_to'])) { // fromかtoに指定がある場合
					$time_walk = [
						'min' => is_set($row['time_walk_from']) ? (int)$row['time_walk_from'] : 0, 
						'max' => is_set($row['time_walk_to']) ? (int)$row['time_walk_to'] : 99999, 
					];
				} else { // 指定がない場合
					$time_walk = [
						'min' => (int)$row['re_time_walk'] > 5 ? (int)$row['re_time_walk'] - 5 : 0, 
						'max' => (int)$row['re_time_walk'] + 6, 
					];
				}
			} else { // バスありの場合
				$time_walk = [ // (バスありの場合、ここで設定した徒歩分数は条件として利用されないが、旧システムに合わせて、結果データには残す)
					'min' => 15, 
					'max' => 99999, 
				];
			}
		}
		// 専有面積
		if (is_set($row['dimension_from']) || is_set($row['dimension_to'])) { // fromかtoに指定がある場合
			$dimension = [
				'min' => is_set($row['dimension_from']) ? (float)$row['dimension_from'] : 0.0, 
				'max' => is_set($row['dimension_to']) ? (float)$row['dimension_to'] : 99999.0, 
			];
		} else { // 指定がない場合
			$dimension = \floor((float)$row['re_dimension']); // 切り捨てる (仕様)
			$range = $this->getDimensionRangeAdjuster($dimension, $is_api); // 面積範囲算出用の値を取得
			if ($range === false) {
				throw new AppException('面積調整用の値を取得できませんでした [dimension='.$row['re_dimension'].']');
			}
			$dimension = [
				'min' => $dimension + $range['from'], 
				'max' => $dimension + $range['to'], 
			];
		}
		// 最上階 (🐤バッチ独自) (🐤旧システムに合わせて、両方に指定がない場合でも0～99999の条件を付ける)
		$max_level = [
			'min' => is_set($row['max_level_from']) ? (int)$row['max_level_from'] : 0, 
			'max' => is_set($row['max_level_to']) ? (int)$row['max_level_to'] : 99999, 
		];
		// 空室月数 (🐤バッチ独自)
		if (is_set($row['vacancy_month_from']) || is_set($row['vacancy_month_to'])) { // fromかtoに指定がある場合
			$vacancy_month = [
				'min' => is_set($row['vacancy_month_from']) ? (int)$row['vacancy_month_from'] : 0, 
				'max' => is_set($row['vacancy_month_to']) ? (int)$row['vacancy_month_to'] : 99999, 
			];
		}
		// 条件作成
		$cond = [
			'narrow' => [
				'type' => $narrow_type, 
			], 
			'estate' => [
				're_type' => (int)$row['re_type'], 
				're_year_passed' => (int)$row['re_year_passed'], 
				're_time_walk' => $row['re_time_walk'], 
				're_time_bus' => $row['re_time_bus'], 
				're_elevator_sign' => $row['re_elevator_sign'], 
				're_max_level' => $row['re_max_level'], // (🐤バッチ独自)
				'type' => $types, 
				'year_passed_min' => $year_passed['min'], 
				'year_passed_max' => $year_passed['max'], 
				'time_walk_min' => $time_walk['min'] ?? null, 
				'time_walk_max' => $time_walk['max'] ?? null, 
				'bus_sign' => (int)$row['bus_sign'], 
				'elevator_sign' => $row['elevator_sign'], 
				'parking_price_sign' => $row['parking_sign'], 
				'max_level_from' => $max_level['min'] ?? null, // (🐤バッチ独自)
				'max_level_to' => $max_level['max'] ?? null, // 〃
				'sell_sign' => null, // (バッチには無い)
				'month' => (int)$row['term'], 
				'vacancy_month_from' => $vacancy_month['min'] ?? null, // (🐤バッチ独自)
				'vacancy_month_to' => $vacancy_month['max'] ?? null, // (🐤〃)
			], 
		];
		if ($narrow_type === self::NARROW_TYPE_STATION) {
			$cond['narrow']['station_id'] = (int)$row['station_id'];
		} else {
			// extract_mode_id = 1:中心町丁目, 2:周辺町丁目(400m), 3:市区町村, 4:周辺町丁目(800m)
			if ((int)$row['extract_mode_id'] === 1) { // 中心町丁目
				$cond['narrow']['chomoku_ids'] = [(int)$row['chomoku_id']];
			} elseif ((int)$row['extract_mode_id'] === 3) { // 市区町村
				$cond['narrow']['city_id'] = (int)$row['city_id'];
			} elseif ((int)$row['extract_mode_id'] === 2 || (int)$row['extract_mode_id'] === 4) { // 周辺町丁目(400m)(800m)
				$arounds = is_set($row['chomoku_ids']) ? ($this->db->str2arr($row['chomoku_ids']) ?? []) : [];
				$cond['narrow']['chomoku_ids'] = [(int)$row['chomoku_id'], ...$arounds];
			}
		}
		$cond['narrow']['chomoku_id'] = $row['chomoku_id']; // 自物件除外機能のために駅査定の場合でも必要 (🐤バッチ独自)
		$room_cond = [
			'dimension' => (float)$row['re_dimension'], 
			'direction' => (int)$row['re_direction'], 
			'level' => (int)$row['re_level'], 
			'room_layout_group' => null, // (🐤バッチには無い)
			'dimension_min' => $dimension['min'], 
			'dimension_max' => $dimension['max'], 
		];
		return [
			'cond' => $cond, 
			'room_cond' => $room_cond, 
		];
	}

	/**
	 * サンプルを抽出して補正額を求めるためのSQLを作成
	 * 
	 * (S, S0, C, C0, C1, C2, C3, CD1, CD2, CL1, CL2)←のALIASを使用しているので呼び出し元でSQLを構築する際に使わないよう注意
	 */
	public function buildSqlCoefficient(array $cond, array $room_cond, array $settings = []): string {
		$settings = \array_replace([
			'sample_num_limit' => static::SAMPLE_NUM_LIMIT_DEFAULT, 
		], $settings);
		$narrow_type = (int)$cond['narrow']['type'];
		$dimension_group = $this->getDimensionGroup($room_cond['dimension']); // 補正係数の面積帯
		$coe_rate = (float)$room_cond['dimension'] / $dimension_group; // 補正係数の面積帯(25,40,55,70)と査定住戸の面積の比率 (ただし0.5～1.5の範囲に収める↓)
		if ($coe_rate < 0.5) {
			$coe_rate = 0.5;
		} elseif ($coe_rate > 1.5) {
			$coe_rate = 1.5;
		}
		$sql = "SELECT "
			."S.*"
			.", C.time_walk AS coe_time_walk" 
			.", C.time_bus AS coe_time_bus" 
			.", C.year_passed AS coe_year_passed" 
			.", C.type AS coe_type" 
			.", C.dimension AS coe_dimension" 
			.", C.direction AS coe_direction" 
			.", C.level AS coe_level" 
			.", (C.time_walk + C.time_bus + C.year_passed + C.type + C.dimension + C.direction + C.level) AS coe_sum" 
			.", (S.price_sum + C.time_walk + C.time_bus + C.year_passed + C.type + C.dimension + C.direction + C.level) AS coe_price_sum" 
			." FROM asp_s01_re_sample S "
			." INNER JOIN (SELECT S0.sample_id ";
		// 徒歩＆バス分数
		if ($narrow_type === self::NARROW_TYPE_STATION) {
			$sql .= ", ROUND((".(int)$cond['estate']['re_time_walk']." - S0.time_walk) * ".$this->buildCoalesce4Coe('time_walk', $narrow_type)." * ".$coe_rate.")::INTEGER AS time_walk";
			if (empty($cond['estate']['bus_sign']) || is_empty($cond['estate']['re_time_bus'])) { // 抽出条件がバスなし、もしくは査定物件のバス分数がなしの場合は補正しない (🐤バッチ独自)(クラウドはバスなしでもバス分数0として補正する)
				$sql .= ", 0 AS time_bus";
			} else {
				$sql .= ", CASE WHEN S0.time_bus IS NULL THEN 0 ELSE ROUND((".(int)$cond['estate']['re_time_bus']." - S0.time_bus) * ".$this->buildCoalesce4Coe('time_bus', $narrow_type)." * ".$coe_rate.")::INTEGER END AS time_bus"; // サンプルのバス分数がNULLの場合は補正しない (🐤バッチ独自)(クラウドはバスなしでもバス分数0として補正する)
			}
		} else { // 市区町村(町丁目)の場合は補正なし
			$sql .= ", 0 AS time_walk, 0 AS time_bus";
		}
		// 築年数
		$sql .= ", ROUND((".(int)$cond['estate']['re_year_passed']." - S0.year_passed) * ".$this->buildCoalesce4Coe('year_passed', $narrow_type)." * ".$coe_rate.")::INTEGER AS year_passed";
		// 構造
		if ((int)$cond['estate']['re_type'] === 1) { // 査定物件が1(マンション)の場合
			$sql .= ", ROUND(CASE WHEN S0.type = 2 OR S0.type = 3 OR S0.type = 4 THEN ".$this->buildCoalesce4Coe('type', $narrow_type)." * -1 ELSE 0 END * ".$coe_rate.")::INTEGER AS type";
		} elseif ((int)$cond['estate']['re_type'] === 2 || (int)$cond['estate']['re_type'] === 3 || (int)$cond['estate']['re_type'] === 4) { // 査定物件が2(木造他)|3(軽量鉄骨)|4(重量鉄骨)の場合
			$sql .= ", ROUND(CASE WHEN S0.type = 1 THEN ".$this->buildCoalesce4Coe('type', $narrow_type)." ELSE 0 END * ".$coe_rate.")::INTEGER AS type";
		} else { // その他の場合は補正なし
			$sql .= ", 0 AS type";
		}
		// 専有面積
		$sql .= ", (".(float)$room_cond['dimension']."::REAL - S0.dimension) * ".$this->buildCoalesce4Coe('dimension', $narrow_type)." AS dimension"; // (🐤丸めなし)
		// 方角
		$sql .= ", CASE WHEN CD1.rate IS NULL OR CD2.rate IS NULL THEN 0 ELSE (CD1.rate - CD2.rate) * S0.price_sum * ".$coe_rate." END AS direction"; // (🐤丸めなし)
		// 階数
		$sql .= ", CASE WHEN CL1.rate IS NULL OR CL2.rate IS NULL THEN 0 ELSE (CL1.rate - CL2.rate) * S0.price_sum * ".$coe_rate." END AS level"; // (🐤丸めなし)
		// FROM
		$sql .= " FROM asp_s01_re_sample S0 ";
		// 補正係数 駅以外の場合: (2)市区町村 → (1)都道府県 → (0)全国の優先順で採用、駅の場合: (3)駅 → (2)市区町村 → (1)都道府県 → (0)全国の優先順で採用 (🐤バッチ独自) (🐋クラウド側もこれに合わせて修正になるかも、加藤さんが確認中)
		$sql .= " LEFT JOIN asp_s01_coefficient C0 ON C0.group_id = 0 AND C0.dimension_group = ".$dimension_group // 全国
			." LEFT JOIN asp_s01_coefficient C1 ON C1.group_id = 1 AND C1.key_id = S0.state_id AND C1.dimension_group = ".$dimension_group // 都道府県
			." LEFT JOIN asp_s01_coefficient C2 ON C2.group_id = 2 AND C2.key_id = S0.city_id AND C2.dimension_group = ".$dimension_group; // 市区町村
		if ($narrow_type === self::NARROW_TYPE_STATION) {
			$sql .= " LEFT JOIN asp_s01_coefficient C3 ON C3.group_id = 3 AND C3.key_id = S0.station_id AND C3.dimension_group = ".$dimension_group; // 駅
		}
		// 方角補正率
		$sql .= " LEFT JOIN asp_s01_coe_direction CD1 ON CD1.direction_id = ".(int)$room_cond['direction'];
		$sql .= " LEFT JOIN asp_s01_coe_direction CD2 ON CD2.direction_id = S0.direction";
		// 階数補正率
		$sql .= " LEFT JOIN asp_s01_coe_level CL1 ON CL1.level = ".(int)$room_cond['level']." AND CL1.elevator_sign = ".(int)$cond['estate']['re_elevator_sign'];
		$sql .= " LEFT JOIN asp_s01_coe_level CL2 ON CL2.level = S0.level AND CL2.elevator_sign = S0.elevator_sign";
		// WHERE～
		$sql .= " WHERE ".$this->buildSampleFilter($cond, $room_cond, 'S0')
			.") C ON C.sample_id = S.sample_id"
			." LIMIT ".((int)$settings['sample_num_limit'] + 1); // (🐤限度数まで) (超過を検出したいので+1) (対象レコードが多い場合に重くなるのでソートはしないが、超過した場合は査定結果を使わないので問題なし)
		return $sql;
	}

	// 補正係数を優先順に適用するためのCOALESCE関数を文字列で取得 (↑のbuildSqlCoefficientメソッド用)
	private function buildCoalesce4Coe(string $column_name, int $narrow_type): string {
		return 'COALESCE('
			.($narrow_type === self::NARROW_TYPE_STATION ? 'C3.'.$column_name.', ' : '') // 駅
			.'C2.'.$column_name // 市区町村
			.', C1.'.$column_name // 都道府県
			.', C0.'.$column_name // 全国
		.')';
	}

	// サンプル抽出条件(where句)作成
	public function buildSampleFilter(array $cond, array $room_cond, ?string $alias = null): string {
		$a = $alias !== null && \strlen($alias) ? $alias.'.' : '';
		$filters = [];

		// station|town
		if ($cond['narrow']['type'] === self::NARROW_TYPE_STATION) {
			$filters[] = $a."station_id = ".(int)$cond['narrow']['station_id']; // (🐤バッチは駅が必ず1つ)
		} else {
			$filters[] = $a."seq_id = 1";
			if (!empty($cond['narrow']['chomoku_ids'])) {
				$filters[] = $this->buildMultiIntWhere($a.'chomoku_id', $cond['narrow']['chomoku_ids']);
			} else {
				$filters[] = $a."city_id = ".(int)$cond['narrow']['city_id'];
			}
		}
		// type
		$filters[] = $this->buildMultiIntWhere($a.'type', $cond['estate']['type']);
		// date_input
		$filters[] = $a."date_input >= '".(new \DateTime(i2d($this->getServiceStats('current_year_month')).'/01'))->modify('-'.((int)$cond['estate']['month'] - 1).' months')->format('Y-m-d')."'::DATE";
		// time_walk
		if ($cond['narrow']['type'] === self::NARROW_TYPE_STATION) {
			if (!empty($cond['estate']['bus_sign'])) { // バスありチェックあり
				$filters[] = $a."time_walk IS NOT NULL";
			} else { // バスありチェックなし
				$filters[] = $a."time_walk >= ".(int)$cond['estate']['time_walk_min'];
				$filters[] = $a."time_walk < ".(int)$cond['estate']['time_walk_max']; // 未満(🐤バッチ独自)
			}
		}
		// year_passed
		$filters[] = $a."year_passed >= ".(int)$cond['estate']['year_passed_min'];
		$filters[] = $a."year_passed < ".(int)$cond['estate']['year_passed_max']; // 未満(🐤バッチ独自)
		// dimension
		$filters[] = $a."dimension >= ".(float)$room_cond['dimension_min']."::REAL";
		$filters[] = $a."dimension < ".(float)$room_cond['dimension_max']."::REAL"; // 未満(仕様)
		// time_bus
		if ($cond['narrow']['type'] === self::NARROW_TYPE_STATION) {
			if (!empty($cond['estate']['bus_sign'])) { // バスありチェックあり
				$filters[] = "(".$a."time_bus > 0 OR ".$a."time_walk >= 15)";
			} else { // バスありチェックなし
				$filters[] = $a."time_bus IS NULL";
			}
		}
		// elevator_sign
		if (isset($cond['estate']['elevator_sign']) && \strlen($cond['estate']['elevator_sign'])) {
			$filters[] = $a."elevator_sign = ".(int)$cond['estate']['elevator_sign'];
		}
		// level (TODO: エクスポート時に除外するならこの条件は不要)
		$filters[] = $a."level > 0";
		// max_level (🐤クラウドと指定方法が違う)
		if (isset($cond['estate']['max_level_from'])) {
			$filters[] = $a."max_level >= ".(int)$cond['estate']['max_level_from'];
		}
		if (isset($cond['estate']['max_level_to'])) {
			$filters[] = $a."max_level < ".(int)$cond['estate']['max_level_to']; // 未満(🐤バッチ独自)
		}
		// parking_price_sign
		if (isset($cond['estate']['parking_price_sign']) && \strlen($cond['estate']['parking_price_sign'])) {
			$filters[] = $a."parking_price_sign = ".(int)$cond['estate']['parking_price_sign'];
		}
		// 空室月数 (🐤バッチ独自)
		if (isset($cond['estate']['vacancy_month_from'])) {
			$filters[] = $a."vacancy_month >= ".(int)$cond['estate']['vacancy_month_from'];
		}
		if (isset($cond['estate']['vacancy_month_to'])) {
			$filters[] = $a."vacancy_month < ".(int)$cond['estate']['vacancy_month_to'];
		}
		// 査定データと類似するサンプルの除外 (🐤バッチ独自)
		if (!empty($cond['narrow']['chomoku_id']) && !empty($cond['estate']['re_max_level']) && isset($cond['estate']['re_year_passed']) && !empty($room_cond['dimension'])) {
			$rounded = \round($room_cond['dimension']); // 整数に丸めた査定物件の専有面積
			$filters[] = "NOT (".$a."chomoku_id = ".(int)$cond['narrow']['chomoku_id']
				." AND ".$a."max_level = ".(int)$cond['estate']['re_max_level']
				." AND ".$a."year_passed >= ".(int)$cond['estate']['re_year_passed'] - 1
				." AND ".$a."year_passed <= ".(int)$cond['estate']['re_year_passed'] + 1
				." AND ".$a."dimension >= ".($rounded - 0.5)."::REAL" // (dimensionをroundして比較するとインデックスが使われないので範囲で指定)
				." AND ".$a."dimension < ".($rounded + 0.5)."::REAL" // (〃)
			.")";
		}
		return \implode(' AND ', $filters);
	}

	/**
	 * 査定要求(もしくは実行中の査定処理)のキヤンセル要求
	 */
	public function cancelRequest(int $request_id): bool {
		$request = $this->getRequest($request_id); // (処理中に変わる時はテーブル全体が排他ロックされるので普通にSELECTで大丈夫)
		if ($request['status'] === null || (int)$request['status'] === 1) { // 未処理(null)と処理待ち(1)の場合はそのままキャンセル
			return (bool)$this->updateRequest($request_id, ['status' => -8]); // (-8:ユーザ操作による中止)
		} elseif ((int)$request['status'] === 0 || (int)$request['status'] === 2) { // 準備中(0)と処理中(2)の場合はキャンセル要求を出す
			return (bool)$this->updateRequest($request_id, ['operation_request' => 1]); // (1:キャンセル要求)
		}
		return false; // それ以外の状態の場合はキャンセル不可
	}

	/**
	 * 査定結果CSV(ZIP)ファイル出力
	 */
	public function createOutputCsv(int $request_id, bool $force_create = false, bool $archive = true): bool {
		$request_row = $this->getRequest($request_id);
		if (empty($request_row) || (!$force_create && (int)$request_row['status'] !== 3 && (int)$request_row['status'] !== 4)) { // 存在しない査定要求、もしくは状態が正常終了(3)と警告終了(4)以外の場合
			return false;
		}
		$file_name = self::getOutputFileName($request_id); // ファイル名(拡張子なし)
		$temp_file_name = $file_name.'_'.(string)\time().'_'.gen_token(8); // 一時ファイル名(〃)
		$temp_csv_file_path = TEMP_PATH.$temp_file_name.'.csv'; // CSV作成用の一時ファイルのパス
		if (($fp = \fopen($temp_csv_file_path, 'w')) === false) {
			throw (new Exception('一時csvファイルのオープンに失敗しました'))->addDetail('path', $temp_csv_file_path);
		}
		$header = $this->buildCsvLineFromArray(self::OUTPUT_CSV_COLUMNS);
		$header = \mb_convert_encoding($header, self::OUTPUT_CSV_ENCODING, APP_ENC);
		if (\fwrite($fp, $header) === false) { // ヘッダ出力
			\fclose($fp);
			throw (new Exception('一時csvファイルへの書き込みに失敗しました (ヘッダ)'))->addDetail('path', $temp_csv_file_path);
		}
		// CHUNK_SIZE毎に結果データを作成しながら一時ファイルに書き込み
		$seq_id = 0; // 次に処理すべきseq_id
		while($_rows = $this->getOutputRows($request_id, $seq_id, self::OUTPUT_CSV_CHUNK_SIZE)) {
			$rows = $_rows['rows'];
			$str = '';
			foreach ($rows as $row) {
				$str .= $this->buildCsvLineFromArray($row);
			}
			$str = \mb_convert_encoding($str, self::OUTPUT_CSV_ENCODING, APP_ENC);
			if (\fwrite($fp, $str) === false) { // ファイルに書き込み
				\fclose($fp);
				throw (new Exception('CSV用一時ファイルへの書き込みに失敗しました (レコード)'))->addDetail('path', $temp_csv_file_path);
			}
			$seq_id = $_rows['last_seq_id'] + 1; // 次に処理すべきseq_id
		}
		\fclose($fp);
		$csv_file_name = $file_name.'.csv';
		if ($archive) {
			// 一時zipファイル作成
			$temp_zip_file_path = TEMP_PATH.$temp_file_name.'.zip';
			$zip = new \ZipArchive();
			if (($res = $zip->open($temp_zip_file_path, \ZipArchive::CREATE || \ZipArchive::OVERWRITE)) !== true) {
				throw (new Exception('一時zipファイルのオープンに失敗しました'))->addDetail('open method returned', $res);
			}
			if ($zip->addFile($temp_csv_file_path, $csv_file_name) === false) {
				throw (new Exception('一時zipファイルへの追加に失敗しました'))->addDetail('details', ['temp_csv_file_path' => $temp_csv_file_path, 'csv_file_name' => $csv_file_name]);
			}
			$zip->close();
			// 移動
			\rename($temp_zip_file_path, DATA_PATH.$file_name.'.zip');
		} else {
			// 移動
			\rename($temp_csv_file_path, DATA_PATH.$csv_file_name);
		}
		\unlink($temp_csv_file_path);
		return true;
	}

	/**
	 * 結果出力用のファイル名を取得
	 */
	public static function getOutputFileName(int $request_id, ?string $ext = null): string {
		return self::RESULT_FILE_NAME_PREFIX.$request_id.(is_set($ext) ? '.'.$ext : '');
	}

	/**
	 * CSV用の行を作成 (必ず二重引用符で囲ってカンマ区切り)
	 */
	private function buildCsvLineFromArray(array $row, string $ret = "\r\n"): string {
		$_row = [];
		foreach ($row as $val) {
			$_row[] = '"'.($val === null ? '' : \str_replace('"', '""', $val)).'"';
		}
		return \implode(',', $_row).$ret;
	}

	/**
	 * 出力用の結果データを作成
	 * 
	 * 処理が完了しているレコードと入力エラーのレコードのみが対象 (処理中に呼ばないように注意)
	 */
	public function getOutputRows(int $request_id, int $start_seq_id, ?int $chunk_size = null): ?array {
		$chunk_size ??= self::OUTPUT_CSV_CHUNK_SIZE;
		$sql = "SELECT * FROM bat_s01_valuation WHERE request_id = ".$request_id." AND seq_id >= ".$start_seq_id." AND (status = 2 OR status = -1) ORDER BY seq_id LIMIT ".$chunk_size; // (最終seq_idを検出するのでseq_idの昇順ソートは必須)
		$rows = $this->db->query($sql)->fetchAll();
		$output_rows = [];
		$seq_id = null;
		foreach ($rows as $row) {
			$output_rows[] = $this->getOutputRow($row);
			$seq_id = $row['seq_id'];
		}
		return !empty($output_rows) ? ['rows' => $output_rows, 'last_seq_id' => $seq_id] : null;
	}

	/**
	 * 出力用の結果データを作成 (API版)
	 */
	public function getApiOutputRow(int $request_id): ?array {
		$sql = "SELECT * FROM bat_s01_api_valuation WHERE request_id = ".$request_id." AND (status = 2 OR status = -1)";
		$row = $this->db->query($sql)->fetchOne();
		if (empty($row)) {
			return null;
		}
		$output = $this->getOutputRow($row);
		return !empty($output) ? $output : null;
	}

	/**
	 * 出力用の結果データを作成 (1レコード)
	 */
	protected function getOutputRow(array $row): array|false {
		$validation_result = $row['validation_result'] === 'true' ? true : \json_decode($row['validation_result'], true);
		if ($validation_result !== true) { // 入力エラーのあるレコードの場合
			$input_row = @\unserialize($row['input_row']); // 入力データを復元して利用
			if (!\is_array($input_row)) {
				throw new Exception('入力レコードを復元できませんでした');
			}
			$row = \array_replace($row, $input_row); // 復元した入力データで上書き
			is_set($row['remarks']) && $row['remarks'] .= ' ';
			$row['remarks'] .= \is_array($validation_result) ? \implode(' ', $validation_result) : (string)$validation_result; // エラー内容をセット
		}
		// 必要な項目のみで結果を作成
		$_row = [];
		foreach (\array_keys(self::OUTPUT_CSV_COLUMNS) as $key) {
			$_row[$key] = $row[$key] ?? null;
		}
		if ($validation_result !== true) { // 入力エラーのあるレコードの場合
			return $_row;
		}
		// 旧バッチ査定に合わせるための調整
		$cond = \unserialize($row['cond']);
		$_row['status'] = (int)$_row['status'] === 2 ? 1 : -1; // (1:正常終了, -1:異常終了)
		$_row['type_from'] = \min($cond['cond']['estate']['type']);
		$_row['type_to'] = \max($cond['cond']['estate']['type']) + 1; // (未満指定なので+1)
		if ((int)$_row['extract_mode_id'] !== 0) { // 駅以外の場合
			$_row['station'] = null; // 削除
			$_row['time_walk_from'] = null; // 削除
			$_row['time_walk_to'] = null; // 削除
		} else {
			if (!empty($_row['bus_sign'])) { // バスありの場合は強制的に上書き
				$_row['time_walk_from'] = $cond['cond']['estate']['time_walk_min'];
				$_row['time_walk_to'] = $cond['cond']['estate']['time_walk_max'];
			} else {
				$_row['time_walk_from'] ??= $cond['cond']['estate']['time_walk_min'];
				$_row['time_walk_to'] ??= $cond['cond']['estate']['time_walk_max'];
			}
		}
		$_row['bus_sign'] = (int)$_row['bus_sign']; // (nullは0に変換)
		$_row['year_passed_from'] ??= $cond['cond']['estate']['year_passed_min'];
		$_row['year_passed_to'] ??= $cond['cond']['estate']['year_passed_max'];
		$_row['dimension_from'] ??= $cond['room_cond']['dimension_min'];
		$_row['dimension_to'] ??= $cond['room_cond']['dimension_max'];
		$_row['max_level_from'] ??= $cond['cond']['estate']['max_level_from'];
		$_row['max_level_to'] ??= $cond['cond']['estate']['max_level_to'];
		if ((int)$_row['sample_num'] === 1) { // サンプルが1件の場合は標準偏差をnullにする(0ではなく)
			$_row['price_sum_sd'] = null;
			$_row['price_unit_sd'] = null;
		}
		return $_row;
	}

	/**
	 * 補正係数の面積帯を取得
	 */
	public static function getDimensionGroup(float $dimension): int {
		return match (true) {
			$dimension < 30 => 25, 
			$dimension < 45 => 40, 
			$dimension < 60 => 55, 
			default => 70, 
		};
	}

	/**
	 * 実数の書式チェック
	 */
	protected static function isFloat(mixed $var): bool {
		return \preg_match('/\A[0-9]+(\.[0-9]+)?\z/', (string)$var) === 1;
	}

	/**
	 * 入力データの検証
	 */
	public function validateInputRow(array $row, bool $is_api = false): true|array {
		$errors = [];
		if (\mb_strlen($row['re_id']) > 50) {
			$errors['re_id'] = '建物通番号は50文字以内で設定してください';
		}
		if (!$is_api) {
			if (\mb_strlen($row['room_id']) > 50) {
				$errors['room_id'] = '住戸通番号は50文字以内で設定してください';
			}
			if (!is_digit($row['sample_mode_id'])) {
				$errors['sample_mode_id'] = 'サンプル取得コードは整数で設定してください';
			}
		}
		if (!is_digit($row['extract_mode_id']) || (int)$row['extract_mode_id'] < 0 || (int)$row['extract_mode_id'] > 4) {
			$errors['extract_mode_id'] = '抽出方法コードが不正です';
		}
		// 査定物件の情報
		if (is_digit($row['extract_mode_id']) && (int)$row['extract_mode_id'] === self::EXTRACT_MODE_STATION) {
			if (!is_digit($row['re_time_walk']) || (int)$row['re_time_walk'] < 0 || (int)$row['re_time_walk'] > 200) {
				$errors['re_time_walk'] = '徒歩分数は0から200の間で設定してください';
			}
			if (is_set($row['re_time_bus']) && (!is_digit($row['re_time_bus']) || (int)$row['re_time_bus'] < 0 || (int)$row['re_time_bus'] > 120)) {
				$errors['re_time_bus'] = 'バス分数は0から120の間で設定してください';
			}
		}
		if (!is_digit($row['re_year_passed']) || (int)$row['re_year_passed'] < 0 || (int)$row['re_year_passed'] > 100) {
			$errors['re_year_passed'] = '築年数は0から100の間で設定してください';
		}
		if (!is_digit($row['re_type']) || !\array_key_exists((int)$row['re_type'], self::$mdb['type'])) {
			$errors['re_type'] = '建物種別が不正です';
		}
		if (!self::isFloat($row['re_dimension']) || (float)$row['re_dimension'] < 0 || (float)$row['re_dimension'] > 10000.0) {
			$errors['re_dimension'] = '専有面積は0.0から10000.0の間で設定してください';
		}
		if (!is_digit($row['re_direction']) || !\array_key_exists((int)$row['re_direction'], self::$mdb['direction'])) {
			$errors['re_direction'] = '方角が不正です';
		}
		if (!is_digit($row['re_level']) || (int)$row['re_level'] < 1 || (int)$row['re_level'] > 60) {
			$errors['re_level'] = '階数は1から60の間で設定してください';
		}
		if (is_set($row['re_max_level']) && (!is_digit($row['re_max_level']) || (int)$row['re_max_level'] < 1 || (int)$row['re_max_level'] > 60)) {
			$errors['re_max_level'] = '最上階は1から60の間で設定してください';
		}
		if (!is_digit($row['re_elevator_sign']) || !\array_key_exists((int)$row['re_elevator_sign'], self::$mdb['elevator_sign'])) {
			$errors['re_elevator_sign'] = 'エレベーター有無の値が不正です';
		}
		if (!$is_api) {
			if (is_set($row['re_parking']) && (!is_digit($row['re_parking']) || !\array_key_exists((int)$row['re_parking'], self::$mdb['parking_price_sign']))) {
				$errors['re_parking'] = '駐車料金コードの値が不正です';
			}
			if (is_set($row['re_price_sum']) && !is_digit($row['re_price_sum'])) { // (桁チェックなし)
				$errors['re_price_sum'] = '賃料＋管理費は整数で設定してください';
			}
			if (is_set($row['re_input_1']) && !self::isFloat($row['re_input_1'])) {
				$errors['re_input_1'] = '礼金は実数で設定してください';
			}
			if (is_set($row['re_input_2']) && !self::isFloat($row['re_input_2'])) {
				$errors['re_input_2'] = '敷引は実数で設定してください';
			}
			if (is_set($row['re_input_3']) && !self::isFloat($row['re_input_3'])) {
				$errors['re_input_3'] = '他初期費は実数で設定してください';
			}
			if (is_set($row['re_input_4']) && !self::isFloat($row['re_input_4'])) {
				$errors['re_input_4'] = '償却金は実数で設定してください';
			}
			if (is_set($row['re_input_5']) && !self::isFloat($row['re_input_5'])) {
				$errors['re_input_5'] = '敷金は実数で設定してください';
			}
			if (is_set($row['re_input_6']) && !self::isFloat($row['re_input_6'])) {
				$errors['re_input_6'] = '保証金は実数で設定してください';
			}
			if (is_set($row['re_input_7']) && !self::isFloat($row['re_input_7'])) {
				$errors['re_input_7'] = '礼金月数は実数で設定してください';
			}
			if (is_set($row['re_input_8']) && !self::isFloat($row['re_input_8'])) {
				$errors['re_input_8'] = '敷金月数は実数で設定してください';
			}
		}
		// 抽出条件
		if (is_digit($row['extract_mode_id']) && (int)$row['extract_mode_id'] === self::EXTRACT_MODE_STATION) { // 駅の場合
			if (is_empty($row['station_id'])) {
				$errors['station_id'] = '駅コードが設定されていません';
			} elseif (!is_digit($row['station_id'])) {
				$errors['station_id'] = '駅コードは整数で設定してください';
			}
			if (is_set($row['bus_sign'])) {
				if (!is_digit($row['bus_sign']) || (int)$row['bus_sign'] < 0 || (int)$row['bus_sign'] > 1) {
					$errors['bus_sign'] = 'バス有無を指定する場合は0か1を設定してください';
				} elseif ((int)$row['bus_sign'] === 1 && is_empty($row['re_time_bus'])) { // (現行仕様に合わせて)
					$errors['bus_sign'] = 'バス有無に1を指定する場合はバス分数を設定してください';
				}
			}
		} elseif (empty($errors['extract_mode_id'])) { // 駅以外の場合 (且つ、抽出方法コードが正常な場合のみ)
			if (is_empty($row['chomoku_cd'])) {
				$errors['chomoku_cd'] = '中心町丁目コードが設定されていません';
			} elseif (\preg_match('/\A[0-9a-zA-Z]{1,11}\z/', $row['chomoku_cd']) !== 1) {
				$errors['chomoku_cd'] = '中心町丁目コードが不正です';
			}
		}
		if (!is_digit($row['term']) || (int)$row['term'] < 1 || (int)$row['term'] > 12) {
			$errors['term'] = '時点の月数は1から12の間で設定してください';
		}
		// 空室月数
		$pass = 0;
		if (is_set($row['vacancy_month_from'])) {
			if (!is_digit($row['vacancy_month_from']) || (int)$row['vacancy_month_from'] < 0 || (int)$row['vacancy_month_from'] > 99999) {
				$errors['vacancy_month_from'] = '空室月数下限は0から99999の間で設定してください';
			} else {
				$pass++;
			}
		}
		if (is_set($row['vacancy_month_to'])) {
			if (!is_digit($row['vacancy_month_to']) || (int)$row['vacancy_month_to'] < 0 || (int)$row['vacancy_month_to'] > 99999) {
				$errors['vacancy_month_to'] = '空室月数上限は0から99999の間で設定してください';
			} else {
				$pass++;
			}
		}
		if ($pass === 2 && (int)$row['vacancy_month_from'] >= (int)$row['vacancy_month_to']) {
			$errors['vacancy_month'] = '空室月数上限には下限よりも大きな値を設定してください';
		}
		// 徒歩分数
		$pass = 0;
		if (is_set($row['time_walk_from'])) {
			if (!is_digit($row['time_walk_from']) || (int)$row['time_walk_from'] < 0 || (int)$row['time_walk_from'] > 99999) {
				$errors['time_walk_from'] = '徒歩分数下限は0から99999の間で設定してください';
			} else {
				$pass++;
			}
		}
		if (is_set($row['time_walk_to'])) {
			if (!is_digit($row['time_walk_to']) || (int)$row['time_walk_to'] < 0 || (int)$row['time_walk_to'] > 99999) {
				$errors['time_walk_to'] = '徒歩分数上限は0から99999の間で設定してください';
			} else {
				$pass++;
			}
		}
		if ($pass === 2 && (int)$row['time_walk_from'] >= (int)$row['time_walk_to']) {
			$errors['time_walk'] = '徒歩分数上限には下限よりも大きな値を設定してください';
		}
		// 築年数
		$pass = 0;
		if (is_set($row['year_passed_from'])) {
			if (!is_digit($row['year_passed_from']) || (int)$row['year_passed_from'] < 0 || (int)$row['year_passed_from'] > 99999) {
				$errors['year_passed_from'] = '築年数下限は0から99999の間で設定してください';
			} else {
				$pass++;
			}
		}
		if (is_set($row['year_passed_to'])) {
			if (!is_digit($row['year_passed_to']) || (int)$row['year_passed_to'] < 0 || (int)$row['year_passed_to'] > 99999) {
				$errors['year_passed_to'] = '築年数上限は0から99999の間で設定してください';
			} else {
				$pass++;
			}
		}
		if ($pass === 2 && (int)$row['year_passed_from'] >= (int)$row['year_passed_to']) {
			$errors['year_passed'] = '築年数上限には下限よりも大きな値を設定してください';
		}
		// 建物種別
		$pass = 0;
		if (is_set($row['type_from'])) {
			if (!is_digit($row['type_from']) || (int)$row['type_from'] < 1 || (int)$row['type_from'] > 6) {
				$errors['type_from'] = '建物種別下限は1から6の間で設定してください';
			} else {
				$pass++;
			}
		}
		if (is_set($row['type_to'])) {
			if (!is_digit($row['type_to']) || (int)$row['type_to'] < 2 || (int)$row['type_to'] > 6 + 1) { // (未満なので+1まで)
				$errors['type_to'] = '建物種別上限は2から7の間で設定してください';
			} else {
				$pass++;
			}
		}
		if ($pass === 2 && (int)$row['type_from'] >= (int)$row['type_to']) {
			$errors['type'] = '建物種別上限には下限よりも大きな値を設定してください';
		}
		// 専有面積
		$pass = 0;
		if (is_set($row['dimension_from'])) {
			if (!self::isFloat($row['dimension_from']) || (float)$row['dimension_from'] < 0 || (float)$row['dimension_from'] > 99999.0) {
				$errors['dimension_from'] = '専有面積下限は0.0から99999.0の間で設定してください';
			} else {
				$pass++;
			}
		}
		if (is_set($row['dimension_to'])) {
			if (!self::isFloat($row['dimension_to']) || (float)$row['dimension_to'] < 0 || (float)$row['dimension_to'] > 99999.0) {
				$errors['dimension_to'] = '専有面積上限は0.0から99999.0の間で設定してください';
			} else {
				$pass++;
			}
		}
		if ($pass === 2 && (int)$row['dimension_from'] >= (int)$row['dimension_to']) {
			$errors['dimension'] = '専有面積上限には下限よりも大きな値を設定してください';
		}
		// 最上階
		$pass = 0;
		if (is_set($row['max_level_from'])) {
			if (!is_digit($row['max_level_from']) || (int)$row['max_level_from'] < 0 || (int)$row['max_level_from'] > 99999) {
				$errors['max_level_from'] = '最上階下限は0から99999の間で設定してください';
			} else {
				$pass++;
			}
		}
		if (is_set($row['max_level_to'])) {
			if (!is_digit($row['max_level_to']) || (int)$row['max_level_to'] < 0 || (int)$row['max_level_to'] > 99999) {
				$errors['max_level_to'] = '最上階上限は0から99999の間で設定してください';
			} else {
				$pass++;
			}
		}
		if ($pass === 2 && (int)$row['max_level_from'] >= (int)$row['max_level_to']) {
			$errors['max_level'] = '最上階上限には下限よりも大きな値を設定してください';
		}
		// 駐車場有無
		if (is_set($row['parking_sign']) && (!is_digit($row['parking_sign']) || (int)$row['parking_sign'] < 0 || (int)$row['parking_sign'] > 1)) {
			$errors['parking_sign'] = '駐車場サインを指定する場合は0か1で設定してください';
		}
		// エレベーター有無
		if (is_set($row['elevator_sign']) && (!is_digit($row['elevator_sign']) || (int)$row['elevator_sign'] < 0 || (int)$row['elevator_sign'] > 1)) {
			$errors['elevator_sign'] = 'エレベーターサインを指定する場合は0か1で設定してください';
		}
		return \count($errors) ? $errors : true;
	}

	/**
	 * 一時ファイルのクリーンアップ
	 */
	public function cleanTempFiles(int $days = self::TEMP_FILE_EXPIRE_DAYS): int|false {
		return Storage::cleanupTempFile(TEMP_PATH, $days * 1440, false, null, false);
	}

	/**
	 * 結果データファイルのクリーンアップ
	 */
	public function cleanOutputFiles(int $days = self::OUTPUT_FILE_EXPIRE_DAYS): int|false {
		$pattern = '/^'.self::RESULT_FILE_NAME_PREFIX.'[0-9]+\.(csv|zip)$/';
		return Storage::cleanupTempFile(DATA_PATH, $days * 1440, false, $pattern, false);
	}

	/**
	 * 結果データのクリーンアップ
	 * 対象テーブルはbat_s01_request, bat_s01_valuation, bat_s01_api_valuation
	 */
	public function cleanValuationResults(int $days = self::RESULT_DATA_EXPIRE_DAYS): array {
		$params = [
			'limit_datetime' => \date('Y/m/d 00:00:00', \time() - $days * 86400), 
		];
		// バッチ用データ
		$this->db->begin();
		$sql = "DELETE FROM bat_s01_valuation WHERE request_id IN (SELECT request_id FROM bat_s01_request WHERE created_date < :limit_datetime)";
		$this->db->exec($sql, $params);
		$sql = "DELETE FROM bat_s01_request WHERE created_date < :limit_datetime";
		$num_bat = $this->db->exec($sql, $params);
		$this->db->commit();
		// API用データ
		$sql = "DELETE FROM bat_s01_api_valuation WHERE created_date < :limit_datetime";
		$num_api = $this->db->exec($sql, $params);
		return ['bat' => $num_bat, 'api' => $num_api];
	}

	/**
	 * 処理中のままのキューを必要に応じて中断
	 */
	public function cleanRunningRequest(): int|false {
		// 処理中のキューを取得
		$sql = "SELECT request_id, pid, to_char(start_date, 'YYYY/MM/DD HH24:MI:SS') AS start_date FROM bat_s01_request WHERE status = 2 ORDER BY request_id"; // (status=2:処理中) (仕組み的には1レコードしか存在しないはず)
		$rows = $this->db->query($sql)->fetchAll();
		if (empty($rows)) {
			return 0; // 該当なし
		}
		$canceled = 0;
		foreach ($rows as $row) {
			$pid = (int)$row['pid'];
			if ($pid <= 0) {
				throw new Exception('処理中のキューにPIDがセットされていません');
			}
			$comm = \exec('ps --no-headers -o command '.$pid); // 記録されたPIDのプロセスのコマンド部分を取得
			if (\preg_match('/valuate\s'.$row['request_id'].'/', $comm)) { // 査定コマンドに一致したら
				$start_date = d2n($row['start_date']);
				if ($start_date <= 0) {
					throw (new Exception('タイムスタンプへの変換に失敗しました'))->addDetail('row', $row);
				}
				if (\time() > $start_date + ((self::VALUATION_TIME_LIMIT + 1) * 3600)) { // (valuationプロセスが自分で中断するはずの12時間＋α)を過ぎていたら
					// エラーログに記録して状態を処理時間超過(-1)に更新 (プロセスのkillは手動で実施)
					$this->container['AppLog']->write('処理時間を超過したvaluateプロセスが残っています', $row);
					$this->updateRequest((int)$row['request_id'], ['status' => -1]); // (-1:処理時間超過)
					$canceled++;
				}
			} else { // プロセスがない(もしくは同じPIDでも別のコマンドだった)場合
				// エラー等により終了したとみなし、状態を異常終了(-9)に更新する
				$this->updateRequest((int)$row['request_id'], ['status' => -9]); // (-9:異常終了)
			}
		}

		$this->executeValuation(); // 次のキューを実行(あれば)
		return $canceled;
	}

	/**
	 * DBから切断
	 */
	public function closeDb() {
		$this->db->close();
	}

}

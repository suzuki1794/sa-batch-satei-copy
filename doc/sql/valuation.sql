-- ロール追加
CREATE ROLE batch_app WITH LOGIN NOSUPERUSER INHERIT NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS PASSWORD '***';

-- 権限追加 -> batch_app
GRANT SELECT ON asp_city TO batch_app;
GRANT SELECT ON asp_chomoku TO batch_app;
GRANT SELECT ON asp_station TO batch_app;
GRANT SELECT ON asp_around_chomoku TO batch_app;
GRANT SELECT ON asp_s01_re_sample TO batch_app;
GRANT SELECT ON asp_s01_coe_direction TO batch_app;
GRANT SELECT ON asp_s01_coe_level TO batch_app;
GRANT SELECT ON asp_s01_coefficient TO batch_app;
GRANT SELECT ON asp_service_stats TO batch_app;
GRANT SELECT ON asp_maintenance TO batch_app;

-- 各種設定
CREATE TABLE bat_setting (
	key TEXT, 
	value TEXT, 
	CONSTRAINT bat_setting_pkey PRIMARY KEY (key)
);
GRANT SELECT ON bat_setting TO batch_app;

-- サンプル抽出条件面積レンジテーブル
CREATE TABLE bat_s01_dimension_condition (
	class_id SMALLINT, -- 区分 (1:バッチ, 2:API)
	dimension_to INTEGER NOT NULL, -- 上限(未満)
	range_from REAL, -- 
	range_to REAL, -- 
	created_date TIMESTAMP DEFAULT CURRENT_TIMESTAMP, -- 作成日時
	created_by TEXT, -- 作成者
	updated_date TIMESTAMP DEFAULT CURRENT_TIMESTAMP, -- 更新日時
	updated_by TEXT, -- 更新者
	CONSTRAINT bat_s01_dimension_condition_pkey PRIMARY KEY (class_id, dimension_to)
);
GRANT SELECT ON bat_s01_dimension_condition TO batch_app;

-- 査定要求
CREATE TABLE bat_s01_request (
	request_id INTEGER NOT NULL, -- 査定要求ID
	status SMALLINT, -- 処理状況 (null:未処理, 0:準備中, 1:処理待ち, 2:処理中, 3:正常終了, 4:警告終了(エラーあり), -1:処理時間超過, -8:ユーザ操作による中止, -9:異常終了)
	operation_request SMALLINT, -- 各種要求 (null:なし, 1:キャンセル要求)
	pid INTEGER, -- 実行したコマンドのPID
	upload_filename TEXT, -- アップロードファイル名
	upload_date TIMESTAMP, -- アップロード日時
	start_date TIMESTAMP, -- 査定処理開始日時
	complete_date TIMESTAMP, -- 査定処理完了日時
	output_filename TEXT, -- 出力ファイル名
	input_file_type SMALLINT, -- 入力ファイル種別 (1:csv, 2:txt)
	input_row_num INTEGER, -- 入力件数
	created_date TIMESTAMP DEFAULT CURRENT_TIMESTAMP, -- 作成日時
	created_by TEXT, -- 作成者
	updated_date TIMESTAMP DEFAULT CURRENT_TIMESTAMP, -- 更新日時
	updated_by TEXT, -- 更新者
	CONSTRAINT bat_s01_request_pkey PRIMARY KEY (request_id)
);
GRANT SELECT, UPDATE, INSERT, DELETE ON bat_s01_request TO batch_app;
CREATE INDEX bat_s01_request_idx_status ON bat_s01_request (request_id, status);

CREATE SEQUENCE bat_s01_request_seq INCREMENT 1 MINVALUE 1;
GRANT SELECT, UPDATE ON bat_s01_request_seq TO batch_app;

-- 査定要求状況 (表示用)
-- カウントではなくカウントアップ方式 (レコード数が多いとcountが遅い場合があるので)
CREATE TABLE bat_s01_request_status (
	request_id INTEGER NOT NULL, -- 査定要求ID
	status SMALLINT, -- (現在未使用)
	inserted_row_num INTEGER, -- 登録済み件数 (概算)
	completed_row_num INTEGER, -- 処理済み件数 (概算) (現状未使用)
	CONSTRAINT bat_s01_request_status_pkey PRIMARY KEY (request_id)
);
GRANT SELECT, UPDATE, INSERT, DELETE ON bat_s01_request_status TO batch_app;

-- 査定情報
CREATE TABLE bat_s01_valuation (
	request_id INTEGER NOT NULL, -- 査定要求ID
	seq_id INTEGER NOT NULL, -- 連番 (査定要求ID内でユニーク) (建物通番号と住戸通番号でユニークになる保証はないので)
	status SMALLINT, -- 処理状況 (0:未処理, 1:処理中, 2:処理完了, -1:エラー)
	order_id INTEGER, -- 処理順
	-- 入力データ
	re_id TEXT, -- 建物通番号
	room_id TEXT, -- 住戸通番号
	sample_mode_id SMALLINT DEFAULT 0, -- サンプル取得コード (0固定) (未使用)
	extract_mode_id SMALLINT, -- 抽出方法コード (0:駅, 1:中心町丁目, 2:周辺町丁目(400m), 3:市区町村, 4:周辺町丁目(800m))
	re_address TEXT, -- 所在地
	re_time_walk INTEGER, -- 徒歩分数
	re_time_bus INTEGER, -- バス分数
	re_year_passed INTEGER, -- 築年数
	re_type SMALLINT, -- 物件種別 (1:マンション, 2:木造他, 3:軽量鉄骨, 4:重量鉄骨, 5:戸建, 6:テラスハウス)
	re_dimension REAL, -- 専有面積
	re_direction SMALLINT, -- 方角 (0:不明, 1:北, 2:西, 3:南, 4:東, 5:北西, 6:北東, 7:南西, 8:南東)
	re_level INTEGER, -- 所在階
	re_elevator_sign SMALLINT, -- エレベーター有無 (0:無し, 1:有り)
	re_max_level INTEGER, -- 最上階
	re_parking SMALLINT, -- 駐車場料金 (未使用)
	re_price_sum INTEGER, -- 賃料＋管理費 (未使用) (旧バッチ査定はfloat)
	re_input_1 REAL, -- 礼金 (未使用)
	re_input_2 REAL, -- 敷引 (未使用)
	re_input_3 REAL, -- 他初期費 (未使用)
	re_input_4 REAL, -- 償却金 (未使用)
	re_input_5 REAL, -- 敷金 (未使用)
	re_input_6 REAL, -- 保証金 (未使用)
	re_input_7 REAL, -- 礼金月数 (未使用)
	re_input_8 REAL, -- 敷金月数 (未使用)
	-- ↑査定する物件の情報
	-- ↓抽出条件
	station_id INTEGER, -- 駅ID
	chomoku_cd VARCHAR(11), -- 中心町丁目コード
	created_date TIMESTAMP, -- 作成日時 (CSVからの入力は無視してレコード作成時にセット)
	remarks TEXT, -- 備考
	key_1 TEXT, -- (未使用？)
	key_2 TEXT, -- (未使用？)
	key_3 TEXT, -- (未使用？)
	trafic TEXT, -- 交通 (必要？)
	railroad TEXT, -- 沿線 (必要？)
	station TEXT, -- 駅名
	bus_sign SMALLINT, -- バス有無 (null:指定なし, 0:無し, 1:有り) ★処理設計書エクセルでは0が無しみたいな扱いになってるけどテーブル定義ではnullが無しみたいに書いてあるので要確認
	term SMALLINT, -- サンプルを抽出する月数 (1～12)
	vacancy_month_from INTEGER, -- 空室月数下限(以上)
	vacancy_month_to INTEGER, -- 空室月数上限(以下)
	time_walk_from INTEGER, -- 徒歩分数下限(以上)
	time_walk_to INTEGER, -- 徒歩分数上限(以下)
	year_passed_from INTEGER, -- 築年数下限(以上)
	year_passed_to INTEGER, -- 築年数上限(以下)
	type_from INTEGER, -- 物件種別下限(以上)
	type_to INTEGER, -- 物件種別上限(以下)
	dimension_from REAL, -- 専有面積下限(以上)
	dimension_to REAL, -- 専有面積上限(以下)
	max_level_from INTEGER, -- 最上階下限(以上)
	max_level_to INTEGER, -- 最上階上限(以下)
	parking_sign SMALLINT, -- 駐車場有無 (null:指定なし, 0:駐車料金別, 1:駐車料金込み)
	elevator_sign SMALLINT, -- エレベーター有無 (null:指定なし, 0:無し, 1:有り)
	created_by TEXT, -- 作成者
	-- 結果データ
	chomoku_name TEXT, -- 町丁目名
	direction_name TEXT, -- 方角名称
	extract_mode_name TEXT, -- 抽出方法名称
	type_name TEXT, -- 建物種別名称
	sample_num INTEGER, -- 該当サンプル数
	deposit REAL, -- 平均敷金月数
	keymoney REAL, -- 平均礼金月数
	price_sum INTEGER, -- 賃料管理費_平均
	price_sum_sd INTEGER, -- 賃料管理費_標準偏差
	price_sum_key0 INTEGER, -- 賃料管理費_礼金0
	price_sum_key1 INTEGER, -- 賃料管理費_礼金1
	price_sum_key2 INTEGER, -- 賃料管理費_礼金2
	price_sum_limit INTEGER, -- 上限賃料
	price_sum_max INTEGER, -- 最高賃料
	price_sum_min INTEGER, -- 最低賃料
	price_unit INTEGER, -- 坪単価
	price_unit_sd INTEGER, -- 坪単価_標準偏差
	price_unit_limit INTEGER, -- 上限坪単価
	price_unit_max INTEGER, -- 最高坪単価
	price_unit_min INTEGER, -- 最低坪単価
	org_price_sum INTEGER, -- 補正前賃料平均
	rg1_price_sum INTEGER, -- 1R/1K_賃料管理費
	rg1_sample_num INTEGER, -- 1R/1K_該当サンプル数
	rg1_keymoney REAL, -- 1R/1K_平均礼金月数
	rg2_price_sum INTEGER, -- 1DK/1LDK_賃料管理費
	rg2_sample_num INTEGER, -- 1DK/1LDK_該当サンプル数
	rg2_keymoney REAL, -- 1DK/1LDK_平均礼金月数
	rg3_price_sum INTEGER, -- 2K/2DK/2LDK_賃料管理費
	rg3_sample_num INTEGER, -- 2K/2DK/2LDK_該当サンプル数
	rg3_keymoney REAL, -- 2K/2DK/2LDK_平均礼金月数
	rg4_price_sum INTEGER, -- 3K/3DK/3LDK_賃料管理費
	rg4_sample_num INTEGER, -- 3K/3DK/3LDK_該当サンプル数
	rg4_keymoney REAL, -- 3K/3DK/3LDK_平均礼金月数
	rg5_price_sum INTEGER, -- 4K/4DK/4LDK_賃料管理費
	rg5_sample_num INTEGER, -- 4K/4DK/4LDK_該当サンプル数
	rg5_keymoney REAL, -- 4K/4DK/4LDK_平均礼金月数
	rg6_price_sum INTEGER, -- 5K以上_賃料管理費
	rg6_sample_num INTEGER, -- 5K以上_該当サンプル数
	rg6_keymoney REAL, -- 5K以上_平均礼金月数
	term_from INTEGER, -- 評価年月_以上
	term_to INTEGER, -- 評価年月_以下
	-- ↓CSVには存在しない項目
	chomoku_id INTEGER, -- 中心町丁目ID (入力時にコードから変換)
	chomoku_ids INTEGER[], -- 周辺町丁目ID (抽出方法により必要な場合のみ) (入力時に取得してセット)
	state_id SMALLINT, -- 中心町丁目もしくは駅の都道府県 (入力時に取得してセット)
	city_id INTEGER, -- 中心町丁目もしくは駅の市区町村 (入力時に取得してセット)
	validation_result TEXT, -- 検証結果
	input_row TEXT, -- 入力行 (入力行をそのまま格納)
	cond TEXT, -- 実際の抽出条件 (serialized)
	CONSTRAINT bat_s01_valuation_pkey PRIMARY KEY (request_id, seq_id)
);
GRANT SELECT, UPDATE, INSERT, DELETE ON bat_s01_valuation TO batch_app;
CREATE INDEX bat_s01_valuation_idx_order_id ON bat_s01_valuation (request_id, order_id);
CREATE INDEX bat_s01_valuation_idx_status ON bat_s01_valuation (request_id, status); -- 処理済み件数を取得するSQL用

-- API査定履歴
CREATE TABLE bat_s01_api_valuation (LIKE bat_s01_valuation EXCLUDING INDEXES); -- バッチ版と同じ構造で作成
ALTER TABLE bat_s01_api_valuation ADD CONSTRAINT bat_s01_api_valuation_pkey PRIMARY KEY (request_id, seq_id);
GRANT SELECT, UPDATE, INSERT, DELETE ON bat_s01_api_valuation TO batch_app;

CREATE SEQUENCE bat_s01_api_request_id_seq INCREMENT 1 MINVALUE 1;
GRANT SELECT, UPDATE ON bat_s01_api_request_id_seq TO batch_app;

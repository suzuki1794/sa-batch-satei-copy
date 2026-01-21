<?php
/**
 * 査定要求
 */
use App\AppException;
use App\Model\S01;
use const Wm\CLI_ROOT, Wm\TEMP_PATH;
use function Wm\gen_token;

class PageController extends App\PageControllerBaseS01Api {

	public function main() {
		try {
			$request_id = $this->saveInputCsvFile();
			if ($request_id === false) {
				throw new AppException('入力データの保存に失敗しました');
			}
		} catch (AppException $e) {
			$this->responseError('failed', $e->getMessage());
		}

		// 査定キュー登録 (CSVファイルの各行を検査してbat_s01_valuationにレコード作成)
		exec('/usr/bin/php '.CLI_ROOT.'run.php init '.$request_id.' >/dev/null 2>&1 &'); // initコマンド呼び出し(バックグラウンド)
		// (↑のinitコマンドの処理完了後に内部でvaluateコマンドが呼び出される)

		$this->json($this->buildData(['request_id' => $request_id]));
	}

	// 入力ファイルの保存と査定要求IDの発行
	protected function saveInputCsvFile(): int {
		$uploaded_file = $this->request->file('upload_file');
		if (!empty($uploaded_file['error']) || empty($uploaded_file['tmp_name']) || !\is_file($uploaded_file['tmp_name'])) {
			throw new AppException('ファイルのアップロードに失敗しました');
		}
		// ファイル種別チェック
		$mime_type = self::getMimeContentType($uploaded_file['tmp_name']);
		if (!isset(S01::ALLOW_UPLOAD_MIME_TYPES[$mime_type])) {
			throw new AppException('許可されていないファイル種別です');
		}
		$input_file_type = null;
		$input_file_name = $uploaded_file['name'] ?? '';
		$ext = pathinfo($input_file_name, PATHINFO_EXTENSION);
		// zipの場合は解凍
		if ($mime_type === 'application/zip' || $ext === 'zip') { // (mime_content_typeの判定がイマイチなので、判定がNGでも拡張子が一致していたら解凍を試みる)
			$zip = new ZipArchive();
			if ($zip->open($uploaded_file['tmp_name']) !== true) {
				throw new AppException('zipファイルを開けませんでした');
			}
			$input_file_name_in_zip = $zip->getNameIndex(0); // 内部のファイル名
			$ext_in_zip = pathinfo($input_file_name_in_zip, PATHINFO_EXTENSION);
			if ($ext_in_zip !== 'csv' && $ext_in_zip !== 'txt') {
				throw new AppException('許可されていないファイル拡張子です');
			}
			$input_file_type = $ext_in_zip === 'csv' ? 1 : ($ext_in_zip === 'txt' ? 2 : null); // (データ種別は拡張子で判定)
			$input_file_name .= ' ('.$input_file_name_in_zip.')'; // 内部のファイル名を付与(表示用)
			$temp_file_name = uniqid(gen_token(8)).'.'.$ext_in_zip;
			if ($zip->renameIndex(0, $temp_file_name) === false) { // 解凍する前に内部のファイル名を変更
				throw new AppException('zipファイルの編集に失敗しました');
			}
			if ($zip->extractTo(TEMP_PATH, $temp_file_name) === false) {
				throw new AppException('zipファイルの解凍に失敗しました');
			}
			$zip->unchangeAll(); // ファイル名の変更を取り消し
			$zip->close();
			$csv_file_path = TEMP_PATH.$temp_file_name;
		} else {
			$input_file_type = $ext === 'csv' ? 1 : ($ext === 'txt' ? 2 : null); // (データ種別は拡張子で判定)
			$csv_file_path = $uploaded_file['tmp_name'];
		}
		// ファイル種別チェック
		$mime_type = self::getMimeContentType($csv_file_path);
		if (!isset(S01::ALLOW_INPUT_MIME_TYPES[$mime_type]) || $input_file_type === null) {
			isset($temp_file_name) && @unlink(TEMP_PATH.$temp_file_name);
			throw new AppException('許可されていないファイル種別です');
		}
		// 査定要求IDの発行と査定要求レコードの作成
		$request_id = $this->model->initValuation($input_file_type, $input_file_name);
		// ファイルを保存(移動)
		$save_file_path = TEMP_PATH.S01::getInputFileName($request_id);
		if (\rename($csv_file_path, $save_file_path) === false) {
			isset($temp_file_name) && @unlink(TEMP_PATH.$temp_file_name);
			throw new AppException('ファイルの移動に失敗しました');
		}
		\chmod($save_file_path, 0660);
		return $request_id;
	}

	// mime_content_typeの代替
	// 0x8cで始まる場合にmime_content_typeがapplication/x-dosexecを返す場合があるので、0x8cで始まる場合はSJISのテキストファイルかチェック
	public static function getMimeContentType(string $file_path): string|false {
		$fp = fopen($file_path, 'r');
		$str = fread($fp, 1024); // (mb_detect_encodingが正常に判定できる程度のサイズ)
		fclose($fp);
		if ($str[0] === chr(0x8c)) { // 0x8cで始まる場合
			$enc = mb_detect_encoding($str);
			if ($enc === 'SJIS-win' || $enc === 'SJIS') { // SJIS判定されたら
				return 'text/txt';
			}
		}
		return mime_content_type($file_path);
	}

}

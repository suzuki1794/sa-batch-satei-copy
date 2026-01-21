<?php
namespace Wm;

use Wm\Exception;

// autoload用ダミークラス＆定数
class Functions {
	public const string OPENSSL_METHOD = 'AES-256-CBC'; // 暗号化方式
	public const string HASH_ALGO_DEFAULT = 'sha256'; // デフォルトで使用するハッシュアルゴリズム
	public const array JP_WEEKDAY_LIST = ['日', '月', '火', '水', '木', '金', '土'];
	public const string NUM_CHARS = '0123456789';
	public const string ALNUM_CHARS = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';
	public const string PW_CHARS = '23456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz'; // パスワード生成用の文字リスト(01IOl外し)
	public static function load() {} // autoloadしたい場合はこのメソッドを呼び出す
}

enum Enums {
	case NONE; // nullと使い分けるための値
}

/*
// PHP8.2バグ対策 (一時的な対応)
function convert_kana(mixed $str, string $mode): string {
	if (\strpos($mode, 'k') !== false && \strpos($mode, 'h') !== false) { // hとkの組み合わせがある場合は2回に分けて呼び出す
		return \mb_convert_kana(\mb_convert_kana((string)$str, \str_replace($mode, 'k', '')), 'k');
	}
	return \mb_convert_kana((string)$str, $mode);
}
*/

// 表示用エスケープ
function h(mixed $str): string {
	return \htmlspecialchars((string)$str, \ENT_QUOTES|\ENT_SUBSTITUTE|\ENT_HTML401);
}

// 値が空か
// null、空文字、空配列の場合にtrue、それ以外はfalseを返す
function is_empty(mixed $var): bool {
	return $var === null || $var === '' || (\is_array($var) && !$var);
}

// 値が入っているか
// null、空文字、空配列の場合にfalse、それ以外はtrueを返す
function is_set(mixed $var): bool {
	return !is_empty($var);
}

/**
 * int型に変換
 * castやintval()との違い
 *  ・検証NGの場合に0ではなく$defaultを返す
 *  ・intとstring型以外はNG (floatもNG)
 *  ・数字以外が含まれていたらNG (前後のホワイトスペースと先頭の-を除く)
 *  ・intの範囲外はNG (FILTER_VALIDATE_INTの仕様を利用)
 */
function int(mixed $var, ?int $default = 0, bool $allow_negative = false): ?int {
	if (\is_int($var)) { // int型ならそのまま返す
		return $var;
	} elseif (!\is_string($var)) { // intとstring型以外はNG
		return $default;
	}
	if (\preg_match('/\A(-?)0*([0-9]+)\z/', \trim($var), $m) !== 1 || (!$allow_negative && $m[1] === '-')) { // (FILTER_VALIDATE_INTで8進数とみなされないようゼロ埋めは削除)
		return $default;
	}
	return \filter_var($m[1].$m[2], \FILTER_VALIDATE_INT, ['options' => ['default' => $default]]); // (検証に成功すると整数に変換され失敗すると'default'に設定された値を返す)
}

// 整数に変換できるか
function intable(mixed $var, bool $allow_negative = false): bool {
	return int($var, null, $allow_negative) !== null;
}

// 数字(int型もしくは半角数字のみの文字列)か
// ctype_digit()は-128から255までの整数を渡すと違う動きをするのでその代替
function is_digit(mixed $var): bool {
	return \is_int($var) || (\is_string($var) && \ctype_digit($var));
}

// 配列の要素をINTでCAST
function array_cast_int(array $arr): array {
	foreach (\array_keys($arr) as $key) {
		$arr[$key] = (int)$arr[$key];
	}
	return $arr;
}

// 実数を桁指定して切り捨て
function f_floor(int|float $num, int $precision = 0): float {
	$n = $precision === 0 ? 1 : 10 ** $precision;
	return \floor($num * $n) / $n;
}

// 実数を桁指定して切り上げ
function f_ceil(int|float $num, int $precision = 0): float {
	$n = $precision === 0 ? 1 : 10 ** $precision;
	return \ceil($num * $n) / $n;
}

/**
 * パス解析
 * pathinfo()のほうが速いのでpathinfo()で支障がない場合はpathinfo()を利用したほうがいい
 * pathinfo()との違い
 * ・末尾がディレクトリ(スラッシュ)の場合もそのままディレクトリとして扱う (pathinfoは1階層上)
 * ・ディレクトリ部分が無い(スラッシュが無い)場合はディレクトリを空文字とする (pathinfoは".")
 * ・dirは末尾にスラッシュが付与される (ディレクトリ情報無しの場合は空文字)
 * ・拡張子が無い場合は空文字を返す (pathinfoはkey自体が存在しない)
 * つまり、dirとbasenameをつなげると元の文字列になるような構造
 */
function path_info(string $path): array {
	$pos = \strrpos($path, '/'); // 一番右のスラッシュの位置
	if ($pos === false) { // スラッシュ無しの場合
		$dir = '';
		$basename = $path; // 全体をbasenameとする
	} else {
		$dir = \substr($path, 0, $pos + 1); // (スラッシュまで含める)
		$basename = \substr($path, $pos + 1);
	}
	$pos = \strrpos($basename, '.'); // 一番右のドットの位置
	if ($pos === false) { // ドット無しの場合
		$filename = $basename; // 全体をfilenameとする
		$extension = '';
	} else {
		$filename = \substr($basename, 0, $pos);
		$extension = $pos === \strlen($basename) - 1 ? '' : \substr($basename, $pos + 1);
	}
	return [
		'dirname' => $dir, 
		'basename' => $basename, 
		'extension' => $extension, 
		'filename' => $filename, 
	];
}

// 日付文字列→タイムスタンプ変換
function d2n(string $str, ?string $format = null): int {
	if ($format === null) {
		$datetime = new \DateTime($str);
	} else {
		$datetime = \DateTime::createFromFormat('!'.$format, $str);
		if ($datetime === false) {
			throw new Exception('書式誤り format="'.$format.'", datetime="'.$str.'"');
		}
	}
	return $datetime->getTimestamp();
}

// YYYY/MM(/DD)→YYYYMM(DD)変換 (日付チェックなし)
function d2i(string $str): int {
	if (!\preg_match('/\A(\d{4})([\/\-])(\d{1,2})(\2(\d{1,2}))?\z/', $str, $m)) {
		throw new Exception('書式誤り str="'.$str.'"');
	}
	return isset($m[5]) && \strlen($m[5]) ? (int)\sprintf('%04d%02d%02d', $m[1], $m[3], $m[5]) : (int)\sprintf('%04d%02d', $m[1], $m[3]);
}

// YYYYMM(DD)→YYYY/MM(/DD)変換 (日付チェックなし)
function i2d(string|int $i, ?string $dlmt = '/'): string|array {
	if (!\preg_match('/\A(\d{4})(\d{2})(\d{2})?\z/', (string)$i, $m)) {
		throw new Exception('数値が範囲外 (string)i="'.(string)$i.'"');
	}
	return $dlmt === null ? \array_slice($m, 1) : $m[1].$dlmt.$m[2].(isset($m[3]) ? $dlmt.$m[3] : '');
}

// 有効な日付か ('Y/m/d', 'Y-m-d', 'Ymd')
// $return_array: false:結果をboolで返す, true:チェックOKの場合に各要素を配列で返す
function is_date(?string $str, bool $return_array = false): bool|array {
	$is_date = \preg_match('/\A(\d{1,4})([\/\-])(\d{1,2})\2(\d{1,2})\z/', (string)$str, $m) || \preg_match('/\A(\d{4})()(\d{2})(\d{2})\z/', (string)$str, $m) ? \checkdate((int)$m[3], (int)$m[4], (int)$m[1]) : false;
	return !$return_array ? $is_date : ($is_date ? [(int)$m[1], (int)$m[3], (int)$m[4]] : false);
}

// 有効な時刻か ('H:i:s', 'H:i', 'His', 'Hi')
// $return_array: false:結果をboolで返す, true:チェックOKの場合に各要素を配列で返す
function is_time(?string $str, bool $return_array = false): bool|array {
	$is_time = \preg_match('/\A(\d+):(\d+)(:(\d+))?\z/', (string)$str, $m) || \preg_match('/\A(\d{2})(\d{2})()(\d{2})?\z/', (string)$str, $m) ? (int)$m[1] < 24 && (int)$m[2] < 60 && (!isset($m[4]) || !\strlen($m[4]) || (int)$m[4] < 60) : false;
	return !$return_array ? $is_time : ($is_time ? [(int)$m[1], (int)$m[2], (\strlen($m[4]) ? (int)$m[4] : 0)] : false);
}

// 有効な日時か ('Y/m/d H:i:s', 'Y/m/d H:i', 'Y-m-d H:i:s', 'Y-m-d H:i')
// $return_array: false:結果をboolで返す, true:チェックOKの場合に各要素を配列で返す
function is_datetime(?string $str, bool $return_array = false): bool|array {
	$is_datetime = \preg_match('/\A(\d{1,4})(\/|-)(\d{1,2})\2(\d{1,2})\s(\d{1,2}):(\d{1,2})(:(\d{1,2}))?\z/', (string)$str, $m) && \checkdate((int)$m[3], (int)$m[4], (int)$m[1]) && (int)$m[5] < 24 && (int)$m[6] < 60 && (!isset($m[8]) || !\strlen($m[8]) || (int)$m[8] < 60);
	return !$return_array ? $is_datetime : ($is_datetime ? [(int)$m[1], (int)$m[3], (int)$m[4], (int)$m[5], (int)$m[6], (\strlen($m[8]) ? (int)$m[8] : 0)] : false);
}

// 日本語の曜日を返す
function get_jp_wday(int|string $var): string {
	if (\is_int($var)) {
		if ($var >= 0 && $var <= 6) { // 0～6の場合はそのまま変換
			return Functions::JP_WEEKDAY_LIST[$var] ?? null;
		}
		$wday = \date('w', $var); // それ以外の数値の場合はタイムスタンプとして扱う
	} else {
		$wday = \date('w', d2n($var)); // 文字列の場合はタイムスタンプに変換
	}
	return $wday !== false ? (Functions::JP_WEEKDAY_LIST[$wday] ?? '') : '';
}

// 日本語の曜日を埋め込む ($formatの@の部分を置換)
function insert_jp_wday(int|string $date, string $format = 'Y/m/d(@)'): string {
	$time = \is_int($date) ? $date : d2n($date); // 整数の場合はタイムスタンプとして扱う
	return \str_replace('@', get_jp_wday($time), \date($format, $time));
}

// 日付文字列を日本形式に変換
function get_jp_date(string $str, bool $with_wday = true): string {
	if (\strlen($str) === 6 && \ctype_digit($str)) { // Ym形式の場合
		return \substr($str, 0, 4).'年'.\substr($str, 4, 2).'月'; // (日付チェックなし)
	}
	$time = d2n($str);
	return \date('Y年m月d日', $time).($with_wday ? '('.get_jp_wday($time).')' : '');
}

// Ym形式の月単位の加減算
function ym_add(string|int $ym, int $month): int {
	[$y, $m] = i2d($ym, null);
	$m = (int)$m + $month % 12;
	if ($month < 0) {
		$y = (int)$y + (int)\ceil($month / 12);
		if ($m < 1) {
			$m += 12;
			$y--;
		}
	} else {
		$y = (int)$y + (int)\floor($month / 12);
		if ($m > 12) {
			$m -= 12;
			$y++;
		}
	}
	return (int)\sprintf('%04d%02d', $y, $m);
}

// 2つのYm形式の差を求める (月部分は0も13も許容される)
function ym_diff(string|int $start, string|int $end, bool $abs = true): int {
	[$start_y, $start_m] = i2d($start, null);
	[$end_y, $end_m] = i2d($end, null);
	$month = ($end_y - $start_y) * 12 + $end_m - $start_m;
	return $abs ? (int)\abs($month) : $month;
}

// Ym形式のリストを取得
function ym_range(string|int|null $base, int $month, bool $jp = true): array {
	$yms = [];
	$base ??= \date('Ym');
	if ($month < 0) {
		$base = ym_add($base, $month + 1);
	}
	for ($i = 0, $j = \abs($month); $i < $j; $i++) {
		$ym = ym_add($base, $i);
		$yms[$ym] = $jp ? get_jp_date($ym) : i2d($ym);
	}
	return $yms;
}

// Yq形式を年と四半期に分割
function yq_split(string|int $yq, bool $hash = false): array {
	$yq = (string)$yq;
	if (\strlen($yq) === 5 && \ctype_digit($yq)) {
		$q = (int)\substr($yq, 4, 1);
		if ($q >= 1 && $q <= 4) {
			$y = (int)\substr($yq, 0, 4);
			return !$hash ? [$y, $q] : ['y' => $y, 'q' => $q];
		}
	}
	throw new Exception('書式誤り: "'.$yq.'"');
}

// Yq形式の四半期単位の加減算
function yq_add(string|int $yq, int $qtr): int {
	[$y, $q] = yq_split($yq);
	$q += $qtr % 4;
	if ($qtr < 0) {
		$y += (int)\ceil($qtr / 4);
		if ($q < 1) {
			$q += 4;
			$y--;
		}
	} else {
		$y += (int)\floor($qtr / 4);
		if ($q > 4) {
			$q -= 4;
			$y++;
		}
	}
	return $y * 10 + $q;
}

// 2つのYq形式の差を求める
function yq_diff(string|int $start, string|int $end, bool $abs = true): int {
	[$start_y, $start_q] = yq_split($start);
	[$end_y, $end_q] = yq_split($end);
	$qtr = ($end_y - $start_y) * 4 + $end_q - $start_q;
	return $abs ? (int)\abs($qtr) : $qtr;
}

// Yq形式のリストを取得
function yq_range(string|int $base, int $qtr): array {
	if ($qtr >= 10000) { // 5桁以上は終了四半期とみなす
		$qtr = yq_diff($base, $qtr, false);
		$qtr += $qtr < 0 ? -1 : 1;
	}
	$yqs = [];
	if ($qtr < 0) {
		$base = yq_add($base, $qtr + 1);
	}
	for ($i = 0, $j = \abs($qtr); $i < $j; $i++) {
		$yq = yq_add($base, $i);
		$yqs[$yq] = $yq;
	}
	return $yqs;
}

// (書式的に)有効なIPアドレスか (IPv4のみ)
function is_inet(?string $str, bool $allow_cidr = false): bool {
	if ($allow_cidr) {
		return parse_cidr($str) !== false;
	}
	return \filter_var((string)$str, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV4) !== false; // (preg_matchよりfilter_varのほうが速い)
}

// CIDRをIPとマスクに分割 (IPv4のみ)
function parse_cidr(?string $str): array|false {
	$arr = \explode('/', $str, 2);
	if (!is_inet($arr[0], false)) { // IP部が有効なIPアドレスではない
		return false;
	} elseif (!isset($arr[1])) { // マスク部無し(＝CIDRではなくIPアドレス)
		return [$arr[0], null];
	} elseif (!\ctype_digit($arr[1]) || (int)$arr[1] < 0 || (int)$arr[1] > 32) { // マスクの指定があるのに無効な文字列
		return false;
	}
	return [$arr[0], (int)$arr[1]];
}

// IPがCIDRの範囲内かチェック (IPv4のみ)
function in_cidr(string $ip, string $cidr): bool {
	if (($arr = parse_cidr($cidr)) === false) {
		return false;
	} elseif ($arr[1] === null) { // マスク部無し(＝CIDRではなくIPアドレス)
		return $ip === $arr[0]; // そのまま比較
	}
	$len = 32 - $arr[1];
	return \ip2long($ip) >> $len === \ip2long($arr[0]) >> $len;
}

// メールアドレス書式検証
function is_email(string $email, bool $strict = false): bool {
	if ($strict) { // RFC822に沿った検証
		return \filter_var($email, \FILTER_VALIDATE_EMAIL) !== false;
	}
	// 一般的に利用されるアドレスであることを検証 (入力間違いや不正と思われるものは弾く)
	if (\strpos($email, '.@') !== false || \strpos($email, '@.') !== false || \strpos($email, '..') !== false) { // @の前後のドットとドットの連続は禁止
		return false;
	}
	// 英数字と一部の記号(_.-+#)を許可、ただし先頭は英数字と_のみ
	return (bool)\preg_match('/\A[0-9a-z_]+[0-9a-z_\-+.#]*@[0-9a-z_\-.]+\.[0-9a-z]+\z/i', $email);
}

// パスワードに利用するランダムな文字列の生成
function gen_password(int $len = 24, string $charset = Functions::PW_CHARS): string {
	return (new \Random\Randomizer())->getBytesFromString($charset, \abs($len));
}

// トークン等に利用するランダムな文字列の生成
function gen_token(int $len): string {
	return (new \Random\Randomizer())->getBytesFromString(Functions::ALNUM_CHARS, \abs($len));
}

// トークンのハッシュ (password_hashほどコストをかけずにハッシュ化したい時に利用)
function hash_token(string $token, string $salt = '', ?string $iv = null, string $algo = Functions::HASH_ALGO_DEFAULT): string {
	$iv ??= gen_token(16);
	return $iv.'@'.\base64_encode(\hash($algo, $iv.$token.$salt, true));
}

// トークンの検証
function verify_token(string $token, string $hashed, string $salt = '', string $algo = Functions::HASH_ALGO_DEFAULT): bool {
	$iv = ($pos = \strpos($hashed, '@')) !== false ? \substr($hashed, 0, $pos) : '';
	return hash_token($token, $salt, $iv, $algo) === $hashed;
}

// byteを表示用の文字列に変換
// (log関数やdecbin関数を使う方法より単純に比較する方が速かったのでこのロジック)
function format_byte(int|float $byte, $suffix = 'B'): string {
	return match (true) {
		$byte < 1024 => (string)\round($byte, 1), 
		$byte < 1048576 => (string)\round($byte / 1024, 1).'K', 
		$byte < 1073741824 => (string)\round($byte / 1048576, 1).'M', 
		default => (string)\round($byte / 1073741824, 1).'G', 
	}.$suffix;
}

// 文字列の暗号化＋圧縮(オプション)
function encrypt(string $str, string $crypt_key, array $opts = []): string {
	$compress_size = (int)($opts['compress_size'] ?? 192); // このサイズ以上なら圧縮する (単位:byte) (0の場合圧縮しない)
	$compress_level = $compress_size && \strlen($str) >= $compress_size ? (int)($opts['compress_level'] ?? 1) : 0; // 特定サイズを超えていたら指定レベルで圧縮 (デフォルト圧縮レベル:1)
	$iv = \random_bytes(\openssl_cipher_iv_length(Functions::OPENSSL_METHOD)); // iv生成
	$data = $compress_level ? \gzdeflate($str, $compress_level) : $str; // 圧縮
	// 暗号化 (圧縮した場合は!を付与) (openssl_encryptでoptionsに0を指定しているのでbase64化された文字列が返る)
	return ($compress_level ? '!' : '').\base64_encode($iv).'@'.\openssl_encrypt($data, Functions::OPENSSL_METHOD, \hex2bin($crypt_key), 0, $iv);
}

// 文字列の復号化＋解凍(オプション)
function decrypt(string $str, string $crypt_key): string|false {
	if (\preg_match('/\A(!?)([0-9a-zA-Z+=\/]+)@([0-9a-zA-Z+=\/]+)\z/', $str, $m)) {
		$data = \openssl_decrypt($m[3], Functions::OPENSSL_METHOD, \hex2bin($crypt_key), 0, \base64_decode($m[2]));
		if ($data !== false) {
			return $m[1] === '!' ? @\gzinflate($data) : $data;
		}
	}
	return false;
}

// 任意の階層の配列を作成
function make_nested_array(array $keys, mixed $value): array {
	for ($i = \count($keys) - 1; $i >= 0; $i--) {
		$value = [$keys[$i] => $value];
	}
	return $value;
}

// trim付きのexplode
// $valueの指定がある場合は各値をキーとした配列を返す (同じ値は最後の値で上書きされる)
function split(string $separator, string $string, mixed $value = Enums::NONE, ?string $trim_chars = " \n\r\t\v\0"): ?array {
	$values = [];
	$arr = \explode($separator, $string);
	if ($value !== Enums::NONE) {
		foreach ($arr as $val) {
			$values[\trim($val, $trim_chars)] = $value;
		}
	} else {
		foreach ($arr as $val) {
			$values[] = \trim($val, $trim_chars);
		}
	}
	return $values;
}

// ページャ生成
// << 1 … 3 4 5 6 7 [8] 9 10 11 12 13 … 100 >>
function buildPager(int $page, int $count, int $total , int $size = 20, int $links = 5): ?array {
	if ($size >= $total) {
		return null;
	}
	$both_links = $links * 2;
	$last = (int)ceil($total / $size) - 1; // 最後のページ番号
	if ($both_links + 3 > $last) { // 省略なしで全て収まる場合
		if ($last < 2) { // 2ページしか無い場合
			$mid_start = null;
			$mid_end = null;
		} else {
			$mid_start = 1;
			$mid_end = $last - 1;
		}
		$dot_left = false;
		$dot_right = false;
	} else {
		$mid_start = $page + $links >= $last ? $last - $both_links - 1 : $page - $links;
		$mid_start < 1 && $mid_start = 1;
		$mid_end = $mid_start + $both_links;
		if ($mid_end >= $last) {
			$mid_end = $last - 1;
		}
		$dot_left = $page > $links + 1;
		$dot_right = $mid_end < $last - 1;
	}
	return [
		'page' => $page, // 現在のページ番号 (0～)
		'size' => $size, // ページ内に最大何レコードまで表示するか
		'count' => $count, // 抽出されたレコード数
		'total' => $total, // 総レコード数
		'first' => 0, // 最初のページ番号
		'last' => $last, // 最後のページ番号
		'links' => $links, // 現在ページの前後に何ページ分のリンクを表示するか (0と$lastを除く)
		'start' => $mid_start, // リンクを生成すべき最初のページ番号 (0を除く)
		'end' => $mid_end, // リンクを生成すべき最後のページ番号 ($lastを除く)
		'arrow_left' => $page !== 0, // 左の矢印の表示が必要か (bool)
		'arrow_right' => $page !== $last, // 右(〃)
		'dot_left' => $dot_left, // 左の省略表記が必要か (bool)
		'dot_right' => $dot_right, // 右(〃)
	];
};

<?php
/*
メール送信
*/
namespace Wm;

use Wm\Exception;
use function Wm\is_email, Wm\gen_token;

/*
Exception
*/
class MailException extends Exception {
	final const int E_SEND_FAILED = 100; // 送信失敗
}

/*
Mailer
*/
class Mail {

	final public const string CRLF = "\r\n"; // (変更不可)
	public const string MIME_VERSION = '1.0';
	public const string CHARSET_JIS = 'ISO-2022-JP';

	protected array $settings = [ // 各種設定 (master配下のインスタンスで共有)
		'smtp_host' => 'localhost', 
		'smtp_port' => 25, 
		'app_enc' => 'UTF-8', 
		'charset' => self::CHARSET_JIS, 
		'encoding' => '7bit', 
		'header_charset' => self::CHARSET_JIS, 
		'header_encoding' => 'B', // (そのままmb_encode_mimeheaderに渡される)
		'header_from' => null, 
		'header_from_add_mode' => false, // from()メソッドの挙動 (true:追加, false:上書)
		'header_use_message_id' => false, // Message-IDを生成するか (falseの場合はsmtpサーバに任せる)
		'header_message_id_host' => null, // Message-IDのFQDN部分
		'header_use_date' => false, // Dateを生成するか (〃)
		'use_exception' => true, 
	];
	protected array $headers;
	protected ?string $body = null;
	protected string $mailfrom;
	protected array $rcpt_list = []; // [address => name, ...] (nameは利用しないのでnullでも何でもOK)
	protected self $master; // マスターインスタンス
	protected bool $in_session = false; // SMTPセッション内か
	protected MailSmtp $smtp; // MailSmtpインスタンス

	// コンストラクタ
	public function __construct(?array $settings = null, ?self $master = null) {
		$this->clearHeaders();
		$this->master = $master ?? $this;
		$this->settings($settings ?? []);
		$this->smtp = $master === null ? new MailSmtp($this->settings['smtp'] ?? null) : $this->master->smtp;
	}

	// 設定変更
	public function settings(array $settings): self {
		$_settings = \array_replace($this->master->settings, $settings);
		if (isset($settings['charset'])) {
			$_settings['charset'] = \strtoupper($settings['charset']); // 大文字に統一
			$_settings['encoding'] = $settings['charset'] === 'ASCII' || $settings['charset'] === static::CHARSET_JIS ? '7bit' : 'Base64';
		}
		if (isset($settings['header_charset'])) {
			$_settings['header_charset'] = \strtoupper($settings['header_charset']); // 大文字に統一
		}
		if (isset($settings['header_from']) && !isset($this->headers['From'])) {
			$this->from($settings['header_from']);
		}
		$this->master->settings = $_settings;
		return $this;
	}

	// 新規メッセージ(メール)作成
	public function createMessage(): self {
		return new static(null, $this->master);
	}

	// SMTPインスタンス取得
	public function smtp(): MailSmtp {
		return $this->smtp;
	}

	// セッション開始
	public function begin(): self|false {
		try {
			$this->smtp->connect();
		} catch (MailException $e) {
			if ($this->settings['use_exception']) {
				throw $e;
			}
			return false;
		}
		$this->master->in_session = true;
		return $this;
	}

	// セッション終了
	public function end(): self|false {
		try {
			$this->smtp->disconnect();
		} catch (MailException $e) {
			if ($this->settings['use_exception']) {
				throw $e;
			}
			return false;
		}
		$this->master->in_session = false;
		return $this;
	}

	// メール送信
	public function send(?self $mail = null): bool {
		$mail = $mail ?? $this;
//dd($mail->data(), $this);exit();
		$mailfrom = $mail->mailfrom();
		if (empty($mailfrom)) {
			throw new MailException('mail from not defined');
		}
		try {
			if (!$mail->master->in_session) {
				$mail->smtp->connect();
			}
//			$mail->smtp->command('NOOP', 250); // (接続確認)
			$mail->smtp->command('RSET', 250);
			$mail->smtp->command('MAIL FROM:<'.$mailfrom.'>', 250);
			$rcpt = $mail->rcpt();
			foreach ($rcpt as $address => $name) {
				$mail->smtp->command('RCPT TO:<'.$address.'>', [250, 251]);
			}
			$mail->smtp->data($mail->data());
			if (!$mail->master->in_session) {
				$mail->smtp->disconnect();
			}
//d($mail->smtp->getStream());
		} catch (MailException $e) {
			if ($mail->settings['use_exception']) {
				throw $e->setCode(MailException::E_SEND_FAILED);
			}
			return false;
		}
		return true;
	}

	// From追加
	public function from(string $addresses): self {
		$address_list = $this->settings['header_from_add_mode'] ? $this->addAddress('From', $addresses, false) : $this->setAddress('From', $addresses, false);
		// mailfromが未登録ならFromの最初のアドレスをセット
		if (empty($this->mailfrom) && ($address = key($address_list)) !== null) {
			$this->mailfrom($address);
		}
		return $this;
	}

	// エンベロープFROM取得＆セット
	public function mailfrom(?string $address = null): string|null|self {
		if ($address === null) {
			return $this->mailfrom ?? null;
		}
		$address = $this->clean($address);
		if (!is_email($address, true)) {
			throw new MailException('mailfrom address invalid');
		}
		$this->mailfrom = $address;
		return $this;
	}

	// Reply-To追加
	public function replyto(string $addresses): self {
		$this->addAddress('Reply-To', $addresses, false);
		return $this;
	}

	// To追加
	public function to(string $addresses): self {
		$this->addAddress('To', $addresses);
		return $this;
	}

	// Cc追加
	public function cc(string $addresses): self {
		$this->addAddress('Cc', $addresses);
		return $this;
	}

	// Bcc追加
	public function bcc(string $addresses): self {
		$this->addAddress('Bcc', $addresses);
		return $this;
	}

	// アドレス系ヘッダセット
	protected function setAddress(string $header_name, string $addresses, bool $add_rcpt = true, bool $add = false): ?array {
		$address_list = $this->parseAddresses($this->clean($addresses));
		if (!$address_list) {
			throw new MailException('no address ('.$header_name.')');
		}
		if ($add_rcpt) {
			$this->rcpt_list = \array_replace($this->rcpt_list, $address_list); // RCPTに追加
		}
		if ($add && isset($this->headers[$header_name]) && \is_array($this->headers[$header_name])) {
			$this->headers[$header_name] = \array_replace($this->headers[$header_name], $address_list);
		} else {
			$this->headers[$header_name] = $address_list;
		}
		return $address_list;
	}

	// アドレス系ヘッダ追加
	protected function addAddress(string $header_name, string $addresses, bool $add_rcpt = true): ?array {
		return $this->setAddress($header_name, $addresses, $add_rcpt, true);
	}

	// 文字列のアドレスを解析
	// 重複したアドレスは1つにまとめる (表示名がある場合は最後の表示名を使用)
	protected function parseAddresses(string $addresses): ?array {
		$parsed_addresses = []; // [address => name, ...]
		$arr = \str_getcsv($addresses, ',', '"', "\\");
		foreach ($arr as $val) {
			$val = \trim($val);
			$pos = \strpos($val, '<');
			if ($pos !== false) { // "<"がある場合
				$name = \trim(\substr($val, 0, $pos)); // 直前までを表示名とする
				if (\strpos($name, ',') !== false) { // 表示名にカンマが含まれる場合はダブルコートで括る
					$name = '"'.\str_replace('"', '\"', $name).'"';
				}
				$addr_part = \substr($val, $pos + 1); // "abc@japan.com>"
				$pos = \strpos($addr_part, '>'); // 最初に現れる">"までをアドレス部とする(それ以降は切捨)
				$addr = \trim($pos === false ? \substr($addr_part, 0) : \substr($addr_part, 0, $pos));
				if (is_email($addr, true)) {
					if (\strlen($name)) {
						$parsed_addresses[$addr] = $name;
					} else {
						$parsed_addresses[$addr] = null;
					}
				}
			} elseif (is_email($val, true)) {
				$parsed_addresses[$val] = null; // 全体をアドレスとする
			}
		}
		return !empty($parsed_addresses) ? $parsed_addresses : null;
	}

	// Subjectセット
	public function subject(string $subject): self {
		$this->headers['Subject'] = $this->clean($subject);
		return $this;
	}

	// Bodyセット
	public function body(string $body): self {
		$body = \str_replace("\0", '', $body); // NULL文字削除
		$body = \preg_replace(['/(?<!\r)\n|\r(?!\n)/', '/'.\preg_quote(static::CRLF, '/').'$/'], [static::CRLF, ''], $body); // 改行の統一＆末尾の改行削除(1つだけ)
		$this->body = $body;
		return $this;
	}

	// 送信先リスト取得
	public function rcpt() {
		return $this->rcpt_list;
	}

	// 構築済みデータ取得
	public function data(): string {
		$data = $this->buildHeader();
		$data .= static::CRLF.$this->encodeBody($this->body);
		return $data;
	}

	// toString
	public function __toString() {
		return $this->data();
	}

	// ヘッダ構築
	protected function buildHeader(): string {
		$internal_encoding = ($_enc = \strtoupper(\mb_internal_encoding())) !== $this->settings['app_enc'] ? $_enc : null;
		$header = '';
		foreach ($this->headers as $header_name => $val) {
			if ($val === null) {
				continue;
			}
			$header .= match ($header_name) {
				'Bcc' => '', // 無視
				'From', 'Reply-To', 'To', 'Cc' => $this->buildHeaderAddress($header_name, $val, $internal_encoding).static::CRLF, // 配列で保持しているアドレス
				default => $this->mimeHeaderEncode($header_name.': '.$val, $internal_encoding, \strlen($header_name) + 2).static::CRLF // (78byte制限があるのでASCIIなheaderでもmimeHeaderEncodeは通す)
			};
		}
		$header .= ($this->settings['header_use_message_id'] ? 'Message-ID: <'.$this->genMessageId().'>'.static::CRLF : '')
			.($this->settings['header_use_date'] ? 'Date: '.\date('D, j M Y H:i:s O').static::CRLF : '')
			.'MIME-Version: '.static::MIME_VERSION.static::CRLF
			.'Content-Type: text/plain; charset='.$this->settings['charset'].static::CRLF
			.'Content-Transfer-Encoding: '.$this->settings['encoding'].static::CRLF;
		return $header;
	}

	// アドレス系ヘッダ作成
	// (アドレス間は必ずカンマ＋改行で区切る)
	// (アドレス部は76byteを超えても改行しない)
	protected function buildHeaderAddress(string $header_name, array $addresses, ?string $internal_encoding): string {
		$header = $header_name.': ';
		$pos = \strlen($header_name) + 2;
		foreach ($addresses as $address => $name) {
			if (\strlen((string)$name) > 0) { // 表示名ありの場合
				// 表示名部
				$_name = $this->mimeHeaderEncode($name, $internal_encoding, $pos);
				$_pos = \strrpos($_name, static::CRLF);
				if ($_pos !== false) { // 改行が入った場合
					$pos = \strlen(\substr($_name, $_pos + 2)); // 最後の行の末尾にオフセットポインタを移動
				} else { // 改行なしの場合
					$pos += \strlen($_name); // 単純に足す
				}
				// アドレス部
				$_addr = ' <'.$address.'>';
				if ($pos + \strlen($_addr) > 75) { // アドレス部を足すと75byte(78-3(カンマ+CRLF))を超えてしまう場合は
					$_addr = static::CRLF.$_addr; // 改行してから足す(先頭のスペースあり)
				}
				$str = $_name.$_addr;
			} else { // 表示名なしの場合
				$str = $address;
			}
			$header .= $str.','.static::CRLF.' ';
			$pos = 1;
		}
		return \rtrim($header, ', '.static::CRLF);
	}

	// MIME Header Encode
	// $offset: エンコード後の文字列が行のどの位置で使用されるか (どこで改行すべきかをmb_encode_mimeheaderが把握するために必要)
	protected function mimeHeaderEncode(string $str, ?string $internal_encoding = null, int $offset = 0): string {
		if ($internal_encoding !== null) { // mb_encode_mimeheader向けに変換が必要(mb_internal_encodingとapp_encが異なる)な場合
			$str = \mb_convert_encoding($str, $internal_encoding, $this->settings['app_enc']); // 変換
		}
		return \mb_encode_mimeheader($str, $this->settings['header_charset'], $this->settings['header_encoding'], static::CRLF, $offset);

	}

	// Body Encode
	protected function encodeBody(string $str): string {
		if (\strcasecmp($this->settings['charset'], $this->settings['app_enc']) !== 0) {
			$str = \mb_convert_encoding($str, $this->settings['charset'], $this->settings['app_enc']);
		}
		if ($this->settings['encoding'] === 'Base64') {
			$str = \chunk_split(\base64_encode($str), 76, static::CRLF);
		}
		return $str;
	}

	// Message-ID生成
	public function genMessageId(): string {
		if (\strlen($this->settings['header_message_id_host'])) {
			$hostname = $this->settings['header_message_id_host'];
		} elseif (isset($_SERVER['SERVER_NAME'])) {
			$hostname = $_SERVER['SERVER_NAME'];
		} elseif (($_hostname = \gethostname()) !== false) {
			$hostname = $_hostname;
		} else {
			$hostname = 'localhost.localdomain';
		}
		return \date('Ymdhis').'.'.gen_token(12).'@'.$hostname;
	}

	// ヘッダ取得 or セット (単独)
	public function header(string $key, ?string ...$args): string|null|self {
		$key = \trim($key);
		if (!\array_key_exists(0, $args)) {
			return $this->headers[$key];
		} elseif ($args[0] === null || $args[0] === '') {
			$this->headers[$key] = null; // (unsetせずnullをセット)
		} else {
			$value = \trim($args[0]);
			$lower_key = \strtolower($key);
			$method = match ($lower_key) {
				'from', 'to', 'cc', 'bcc', 'subject' => $lower_key, 
				'reply-to' => 'replyto', 
				default => null
			};
			if ($method !== null) {
				$this->$method($value);
			} else {
				$this->headers[$key] = $this->clean($value);
			}
			if ($lower_key === 'sender' && is_email($value, true) && empty($this->mailfrom)) {
				$this->mailfrom = $value;
			}
		}
		return $this;
	}

	// ヘッダ取得 or セット (複数)
	public function headers(?array $headers = null): array|self {
		if ($headers === null) {
			return $this->headers;
		}
		foreach ($headers as $key => $val) {
			$this->header($key, $val);
		}
		return $this;
	}

	// ヘッダ削除
	public function unsetHeader(string $key): self {
		$this->headers[$key] = null; // (unsetせずnullをセット)
		return $this;
	}

	// ヘッダ初期化
	public function clearHeaders(): self {
		// ヘッダの順番が一定になるように予め要素を作成 (後でソートするより効率的)
		// (先頭行にFromがあると"Authentication-Results:{hostname}; dkim=permerror (bad message/signature format)"になってしまうようなので他のヘッダから始めること)
		$this->headers = [
			'To' => null, 
			'Subject' => null, 
			'Cc' => null, 
			'From' => null, 
			'Reply-To' => null, 
		];
		return $this;
	}

	// サニタイズ (ヘッダ用)
	public function clean(string $str): string {
		return \str_replace(["\0", "\r", "\n"], '', $str);
	}

}

/*
SMTP
*/
class MailSmtp {

//	protected const CMD_MAXLEN = 1024; // (改行含む)
	protected const RCV_MAXLEN = 512; // 応答1行の最大byte数(改行含む) (RFC5321により512byte)

	protected array $settings = [
		'socket_timeout' => 5, // ソケット接続時のタイムアウト (単位:秒)
		'data_timeout' => 3, // 送受信時のタイムアウト (単位:秒)
		'host' => 'localhost', 
		'port' => 25, 
		'helo_cmd' => 'EHLO', // HELOコマンド ('HELO' | 'EHLO')
		'helo_host' => 'localhost', 
	];
	protected $sock;
	protected array $stream = [];
	protected bool $in_session = false; // セッション中(接続してからQUITを送信していない状態)かどうか

	// コンストラクタ
	public function __construct(?array $settings = null) {
		$settings !== null && $this->settings($settings);
	}

	// 設定
	public function settings(array $settings, bool $clear = false): self {
		$this->settings = $clear ? $settings : \array_replace($this->settings, $settings);
		return $this;
	}

	// 通信内容取得
	public function getStream(): array {
		return $this->stream;
	}

	// 接続
	public function connect(): bool {
		if (\is_resource($this->sock)) { // 接続済み
			return $this->in_session;
		}
		// 接続
		$sock = \stream_socket_client('tcp://'.$this->settings['host'].':'.$this->settings['port'], $errno, $errstr, $this->settings['socket_timeout']);
		if (!$sock) {
			$this->throwException('socket open failed', ['errno' => $errno, 'errstr' => $errstr]);
		}
		$this->sock = $sock;
		\stream_set_timeout($this->sock, $this->settings['data_timeout']);
		$res = $this->read(); // 接続時にサーバが返すwelcomeメッセージ(220)
		if ($res['code'] !== 220) {
			$this->throwException('no welcome message');
		}
		// HELO
		$cmd = $this->settings['helo_cmd'].' '.$this->settings['helo_host'];
		$this->command($cmd, 250);
		// 通信準備完了
		$this->in_session = true;
		return true;
	}

	// 切断
	public function disconnect(): bool {
		if (\is_resource($this->sock)) { // 接続中なら
			$this->in_session && $this->command('QUIT'); // セッション中ならQUITコマンド送信 (221が返らなくても例外は投げず処理を続行させる)
			\fclose($this->sock); // 切断
			$this->sock = null;
			$this->in_session = false;
			return true;
		}
		return false;
	}

	// 応答受信
	public function read(): array {
		!\is_resource($this->sock) && $this->throwException('no socket');
		$time_limit = $this->settings['data_timeout'] > 0 ? \time() + $this->settings['data_timeout'] : null;
		$error = null;
		$code = null;
		$message = '';
		$response = '';
		while(!\feof($this->sock)) { // (接続中はfeofが常にfalseを返すようなので実際には意味が無い、なのでタイムアウトはなるべく短くしておいたほうが良さそう)
			$str = \fgets($this->sock, self::RCV_MAXLEN);
			$response .= $str;
			$parsed = $this->parseResponseLine($str);
			if ($parsed === false) {
				$error = 'parse failed ['.$str.']';
				break;
			} elseif ($code !== null && $code !== $parsed['code']) { // 同レスポンス内に違う応答コード
				$error = 'status code inconsistent ['.$code.']->['.$parsed['code'].']';
				break;
			}
			$code = $parsed['code'];
			$message .= $parsed['message'].Mail::CRLF;
			if ($parsed['dlmt'] !== '-') { // 区切り文字が'-'以外の場合は完了
				break;
			} elseif (\stream_get_meta_data($this->sock)['timed_out']) {
				$error = 'read timeout (fgets)';
				break;
			} elseif ($time_limit !== null && \time() > $time_limit) { // 完了していなくても指定時間を過ぎたら中断
				$error = 'read timeout (lines)';
				break;
			}
		}
		$this->stream[] = $response;
		if ($error !== null) {
			$this->throwException($error);
		}
		return ['code' => $code, 'message' => $message];
	}

	// コマンド発行
	public function command(string $str, int|array|null $success_codes = null): array {
		!\is_resource($this->sock) && $this->throwException('no socket');
		// コマンド送信
		$cmd = \str_replace(["\0", "\r", "\n"], '', $str);
		\fwrite($this->sock, $cmd.Mail::CRLF) === false && $this->throwException('fwrite failed ['.$cmd.']');
		$this->stream[] = $cmd;
		$res = $this->read(); // レスポンス受信
		if ((\is_int($success_codes) && $success_codes !== $res['code']) || (\is_array($success_codes) && !\in_array($res['code'], $success_codes))) {
			$this->throwException('status code error', ['command' => $cmd, 'expected' => $success_codes, 'response' => $res]);
		}
		return $res;
	}

	// データ出力
	public function data(string $data): array {
		!\is_resource($this->sock) && $this->throwException('no socket');
		// DATAコマンド送信
		$this->command('DATA', 354);
		// データ送信
		$data = \preg_replace('/^\./m', '..', $data); // 行頭の.を..に変換
		$data .= Mail::CRLF.'.'.Mail::CRLF;
		\fwrite($this->sock, $data) === false && $this->throwException('fwrite failed (DATA)');
		$this->stream[] = $data;
		return $this->read(); // レスポンスを受信して返す
	}

	// 応答１行のパース
	public function parseResponseLine(?string $line): array|false {
		$line = \trim((string)$line);
		$len = \strlen($line);
		if ($len < 3) {
			return false;
		}
		$code = \substr($line, 0, 3);
		if (\strlen($code) !== 3 || !\ctype_digit($code)) {
			return false;
		}
		return [
			'code' => (int)$code, 
			'dlmt' => $len >= 4 && ($line[3] === ' ' || $line[3] === '-') ? $line[3] : null, 
			'message' => $len >= 5 ? \substr($line, 4) : null, 
		];
	}

	// 例外を投げる
	public function throwException(string $message, mixed $detail = null): void {
		$e = new MailException($message);
		$detail !== null && $e->addDetail('info', $detail);
		$e->addDetail('stream', $this->getStream());
		throw $e;
	}

	// デストラクタ
	public function __destruct() {
		$this->disconnect(); // 接続中なら切断
	}

}

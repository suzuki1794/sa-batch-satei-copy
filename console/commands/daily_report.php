<?php
/*
日次報告メール送信
*/
use const Wm\ENV_ID;

class CommandController extends \App\CommandController {

	const MAIL_BODY_BOUNDARY = '__BOUNDARY__';
	const MAIL_BODY_CHARSET = 'ISO-2022-JP';

	public function __invoke() {

		$body_text = '';
		$files = [];
		$additional_headers = [];

		// 前日のエラーログ
		$logpath = $this->container['AppLog']->path(new DateTime('yesterday'));
		$body_text .= "昨日のエラーログ: ";
		if (is_file($logpath)) {
			$files[] = $logpath;
			$body_text .= basename($logpath)." (添付)\n";
		} else {
			$body_text .= "なし\n";
		}

		// 本日のバッチログ
		$logpath = $this->report_log->path(new DateTime('today'));
		if (is_file($logpath)) {
			$body_text .= "\n".file_get_contents($logpath);
		} else {
			$body_text .= "バッチログなし\n";
		}

		// メール送信
		$body = '';
		if (empty($files)) {
			$body .= $body_text;
		} else {
			$body .= "--".self::MAIL_BODY_BOUNDARY."\n";
			$body .= "Content-Type: text/plain; charset=\"".self::MAIL_BODY_CHARSET."\"\n\n";
			$body .= $body_text;
			foreach ($files as $logpath) {
				$body .= "--".self::MAIL_BODY_BOUNDARY."\n";
				$body .= "Content-Type: application/octet-stream; name=\"".basename($logpath)."\"\n";
				$body .= "Content-Disposition: attachment; filename=\"".basename($logpath)."\"\n";
				$body .= "Content-Transfer-Encoding: base64\n\n";
				$body .= chunk_split(base64_encode(file_get_contents($logpath)));
				$body .= "--".self::MAIL_BODY_BOUNDARY."\n";
			}
			$additional_headers = ['Content-Type' => 'multipart/mixed;boundary="'.self::MAIL_BODY_BOUNDARY.'"'];
		}
		$to = $this->container['Setting']['job']['system_mail_to'];
		$subject = 'sa-batch-'.ENV_ID.':日次レポート ('.date('Y/m/d').')';
		\mb_send_mail($to, $subject, $body, $additional_headers);
	}

}

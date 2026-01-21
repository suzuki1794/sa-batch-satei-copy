<?php
/*
テンプレートを利用したメール送信
*/
namespace Wm;

use Wm\Container;
use Wm\ViewController;
use Wm\Mail;

class TemplateMail {

	public const string SUBJECT_MARKER = '::';

	protected Container $container;
	protected array $setting = [
		'template_dir' => 'mail', 
	];
	protected ViewController $template;

	// コンストラクタ
	public function __construct(Container $container, ?array $setting = null) {
		$this->container = $container;
		$setting !== null && $this->setting = \array_replace_recursive($this->setting, $setting);
		$this->template = $container->factory('Template', $this->setting['template_dir']);
	}

	// 送信
	public function send(string $to, ?string $template_file = null, ?string $subject = null, ?array $vars = null, ?Mail $mail = null): bool {
		$mail ??= $this->container['Mail'];
		$template = $this->splitTemplateBody($this->template->render($template_file ?? $this->setting['template'], $vars));
		$subject !== null && $template['subject'] = $subject;
		return $mail->to($to)->subject($template['subject'])->body($template['body'])->send();
	}

	// 描画済みテンプレートをタイトルと本文に分離
	public function splitTemplateBody(string $body): array {
		$subject = '';
		$marker_len = \strlen(self::SUBJECT_MARKER);
		if (\substr($body, 0, $marker_len) === self::SUBJECT_MARKER) {
			$subject_end = \strpos($body, "\n"); // 最初の改行をタイトルの終端とする
			if ($subject_end === false) {
				$subject = \trim(\substr($body, $marker_len)); // 全部がタイトル
				$body = ''; // 本文はなし
			} else {
				$subject = \trim(\substr($body, $marker_len, $subject_end - $marker_len)); // 先頭行がタイトル
				$body = \ltrim(\substr($body, $subject_end + 1), "\r\n"); // 2行目以降(ただし空行は削除)が本文
			}
		}
		return [
			'subject' => $subject, 
			'body' => $body, 
		];
	}

}

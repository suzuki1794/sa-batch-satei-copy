<?php
/*
値の検証
*/
namespace Wm\Form;

use Wm\Form\Form;
use Wm\Form\Element;
use function Wm\is_empty, Wm\is_set;
use function Wm\is_date, Wm\is_time, Wm\is_datetime;
use function Wm\is_email, Wm\is_inet, Wm\parse_cidr;

class Validator {

	protected Form $form;
	protected array $elements;

	// コンストラクタ
	public function __construct(Form $form) {
		$this->form = $form;
		$this->elements = $form->getElements();
	}

	/*
	各検証用メソッド
	validの場合はtrue、invalidの場合はエラーメッセージを返す
	*/

	// 必須
	// エレメントIDが指定されている場合はそのエレメントが入力されている場合のみ自身も必須
	public function not_null(Element $element, ?string $depended_id = null): bool|string {
		$str = $element->type_g === Form::G_SELECT || $element->type_g === Form::G_SELECTS ? '選択' : '入力';
		if ($depended_id !== null) {
			if (!\array_key_exists($depended_id, $this->elements)) { // 指定された依存先のエレメントが無い場合は無視(OKとする)
				return true;
			}
			return is_set($element->value) || is_empty($this->elements[$depended_id]->value) ? true : $element->title.'が'.$str.'されていません';
		}
		return is_set($element->value) ? true : $element->title.'が'.$str.'されていません';
	}

	// 他のエレメントが特定の値の場合に自身を必須とする検証
	public function not_null_if(Element $element, string $depended_id, mixed $value): bool|string {
		if (!\array_key_exists($depended_id, $this->elements) // 指定された依存先のエレメントが無い場合は無視(OKとする)
			|| is_set($element->value) // 自身が入力されている場合はOK
			|| ($this->elements[$depended_id]->type !== Form::FLAG && is_empty($this->elements[$depended_id]->value)) // 依存先が空の場合はOK (FLAGの場合を除く)
		) {
			return true;
		}
		if ($this->elements[$depended_id]->type_g === Form::G_SELECT) { // 依存先のエレメントが単一選択の場合
			// 依存先が特定の値でなければOK
			if (\is_array($value)) {
				$bool = !\in_array($this->elements[$depended_id]->value, $value);
			} else {
				$bool = $this->elements[$depended_id]->value != $value;
			}
		} elseif ($this->elements[$depended_id]->type_g === Form::G_SELECTS) { // 依存先のエレメントが複数選択の場合
			// 依存先で特定の値が選択されていなければOK
			if (\is_array($value)) {
				$bool = empty(\array_intersect($this->elements[$depended_id]->value, $value));
			} else {
				$bool = \in_array($value, $this->elements[$depended_id]->value);
			}
		} else { // 他のタイプが指定された場合は無視(OKとする)
			return true;
		}
		$str = $element->type_g === Form::G_SELECT || $element->type_g === Form::G_SELECTS ? '選択' : '入力';
		return $bool ? true : $element->title.'が'.$str.'されていません';
	}

	// 数字
	// 引数2以降: 各オプション
	public function number(Element $element, string ...$args): bool|string {
		if (is_empty($element->value)) { // 空の場合はOK
			return true;
		}
		$option = $args ? \array_fill_keys($args, true) : [];
		$pattern = null;
		$message = 'に半角数字以外の文字が使用されています';
		if (isset($option['SIGN']) && isset($option['DOT'])) { // 小数点と先頭の符号を許す
			$pattern = '/\A[\-+]?[0-9.]+\z/';
			$message = 'に半角数字および+-.以外の文字が使用されています';
		} elseif (isset($option['SIGN'])) { // 先頭の符号を許す
			$pattern = '/\A[\-+]?[0-9]+\z/';
			$message = 'に半角数字、小数点および+-以外の文字が使用されています';
		} elseif (isset($option['DOT'])) { // 小数点を許す
			$pattern = '/\A[0-9.]+\z/';
			$message = 'に半角数字および小数点以外の文字が使用されています';
		}
		return ($pattern === null ? \ctype_digit((string)$element->value) : \preg_match($pattern, (string)$element->value)) ? true : $element->title.$message;
	}

	// アルファベット
	public function alpha(Element $element): bool|string {
		return is_empty($element->value) || \preg_match('/\A[A-Za-z]+\z/', (string)$element->value) ? true : $element->title.'に半角英字以外の文字が使用されています';
	}

	// アルファベット+数字
	public function alnum(Element $element): bool|string {
		return is_empty($element->value) || \preg_match('/\A[A-Za-z0-9]+\z/', (string)$element->value) ? true : $element->title.'に半角英数字以外の文字が使用されています';
	}

	// 任意の文字 (正規表現の[]内でそのまま使うのでエスケープして渡すこと)
	public function char(Element $element, string $charlist = 'A-Za-z0-9_'): bool|string {
		return !\preg_match('/[^'.$charlist.']/', (string)$element->value) ? true : $element->title.'に使用できない文字が使用されています';
	}

	// 文字数
	public function size(Element $element, string|int $min, string|int|null $max = null): bool|string {
		if (is_empty($element->value)) { // 空の場合はOK
			return true;
		}
		$len = \mb_strlen((string)$element->value, $this->form->getEncoding());
		if ((int)$min > 0 && (int)$min === (int)$max) {
			return $len === (int)$min ? true : $element->title.'は'.(int)$min.'文字で入力してください';
		}
		return (is_empty($max) || $len <= (int)$max) && (is_empty($min) || $len >= (int)$min) ? true : $element->title.'は'.(is_set($min) ? (int)$min.'文字以上' : '').(is_set($max) ? (int)$max.'文字以下' : '').'で入力してください';
	}

	// 数値の範囲
	public function range(Element $element, string|int $min, string|int|null $max = null): bool|string {
		return is_empty($element->value) || ((is_empty($min) || $element->value >= $min) && (is_empty($max) || $element->value <= $max)) ? true : $element->title.'は'.(is_set($min) ? $min.'以上' : '').(is_set($max) ? $max.'以下' : '').'で入力してください';
	}

	// 選択数
	public function count(Element $element, string|int $min, string|int|null $max = null): bool|string {
		if ($element->type_g !== Form::G_SELECTS) { // 複数選択タイプ以外の場合
			return true;
		}
		$count = \count($element->value);
		if ((int)$min > 0 && (int)$min === (int)$max) {
			return $count === (int)$min ? true : $element->title.'は'.(int)$min.'つ選択してください';
		}
		return (is_empty($max) || $count <= (int)$max) && (is_empty($min) || $count >= (int)$min) ? true : $element->title.'は'.(is_set($min) ? (int)$min.'つ以上' : '').(is_set($max) ? (int)$max.'つ以下' : '').'を選択してください';
	}

	// メールアドレス
	public function email(Element $element): bool|string {
		return is_empty($element->value) || is_email($element->value) ? true : $element->title.'の書式に誤りがあります';
	}

	// 電話番号
	public function tel(Element $element): bool|string {
		return is_empty($element->value) || \preg_match('/\A[+0-9][0-9\-]*[0-9]+\z/', (string)$element->value) ? true : $element->title.'の書式に誤りがあります';
	}

	// 日付
	public function date(Element $element): bool|string {
		return is_empty($element->value) || is_date((string)$element->value) ? true : $element->title.'の書式に誤りがあります';
	}

	// 時間
	public function time(Element $element): bool|string {
		return is_empty($element->value) || is_time((string)$element->value) ? true : $element->title.'の書式に誤りがあります';
	}

	// 日時
	public function datetime(Element $element): bool|string {
		return is_empty($element->value) || is_datetime((string)$element->value) ? true : $element->title.'の書式に誤りがあります';
	}

	// IPアドレス(もしくはCIDR)
	public function inet(Element $element, mixed $allow_cidr = false): bool|string {
		return is_empty($element->value) || is_inet((string)$element->value, (bool)$allow_cidr) ? true : $element->title.'の書式に誤りがあります';
	}

	// 複数のIPアドレス(もしくはCIDR)
	public function inets(Element $element, mixed $allow_cidr = false): bool|string {
		if (is_empty($element->value())) {
			return true;
		}
		foreach (\explode(',', (string)$element->value()) as $ip) {
			if ($allow_cidr) {
				if (parse_cidr(\trim($ip)) === false) {
					return $element->title.'の書式に誤りがあります';
				}
			} else {
				if (is_inet(\trim($ip), false) === false) {
					return $element->title.'の書式に誤りがあります';
				}
			}
		}
		return true;
	}

	// 有効範囲内か検証 (select, checkbox, radioで使用)
	public function exists(Element $element): bool|string {
		if (is_empty($element->value)) { // 空の場合はOK
			return true;
		}
		if ($element->type_g === Form::G_SELECT) { // 単一選択タイプの場合
			return \array_key_exists($element->value, $element->list) ? true : $element->title.'が選択範囲外です';
		} elseif ($element->type_g === Form::G_SELECTS) { // 複数選択タイプの場合
			foreach ($element->value as $val) {
				if (!\array_key_exists($val, $element->list)) {
					return $element->title.'で範囲外の値が選択されました'; // 最初のエラーのみ返す
				}
			}
		}
		return true;
	}

	// 他のエレメントと一致するか検証
	public function match(Element $element, string $id): bool|string {
		return $element->value === $this->elements[$id]->value ? true : $element->title.'が'.$this->elements[$id]->title.'と一致していません';
	}

	// PREGの任意のパターン
	// ※そのままpreg_matchに渡すので、必要に応じてpreg_quoteを通した値を埋め込むこと
	public function pattern(Element $element, string $pattern): bool|string {
		return is_empty($element->value) || \preg_match($pattern, (string)$element->value) ? true : $element->title.'の書式に誤りがあります';
	}

}

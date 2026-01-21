<?php
/*
フォーム
*/
namespace Wm\Form;

use const Wm\APP_ENC;
use Wm\Exception;
use Wm\Form\Element;
use Wm\Form\Validator;
use function Wm\is_set, Wm\h;

class Form implements \ArrayAccess {

	protected const int CLEAN_DEFAULT_FLAGS = 0;
	protected const string ID_DEFAULT_PREFIX = 'fe-'; // id属性に付与するprefixのデフォルト値
	protected const int TEXTAREA_DEFAULT_COL = 40;
	protected const int TEXTAREA_DEFAULT_ROW = 4;
	protected const array|string DETECT_ENCODING_ORDER = ['ASCII', 'JIS', 'UTF-8', 'eucJP-win', 'EUC-JP', 'SJIS-win', 'SJIS']; // mb_convert_variablesの第2引数に使用する値
	protected const array INIT_OPTION_DEFAULT = [
		'clean' => true, // 各値をサニタイズするか
		'convert_enc' => false, // 各値の文字コードを変換するか
	];

	// 入力タイプ
	final public const int TEXT = 1; // 単一行テキスト
	final public const int TEXTAREA = 2; // 複数行テキスト
	final public const int PASSWORD = 3; // パスワード
	final public const int SELECT = 4; // リスト
	final public const int RADIO = 5; // ラジオボックス
	final public const int CHECKBOX = 6; // チェックボックス(複数選択)
	final public const int FLAG = 7; // フラグ (単一のチェックボックス)
//	final public const int FILE = 8; // ファイル
//	final public const int IMAGE = 9; // ファイル(画像)
	final public const int FIXED = 10; // 固定値 (POST/GETに入れるわけではなくアプリ側で値を制御するためのもの)
	// 入力タイプグループ
	final public const int G_INPUT = 1; // 単一行入力
	final public const int G_INPUT_LINES = 2; // 複数行入力
	final public const int G_SELECT = 3; // 単一選択
	final public const int G_SELECTS = 4; // 複数選択
//	final public const int G_FILE = 5; // ファイル
	final public const int G_FIXED = 6; // 固定値
	// cleanメソッドのオプション (bitフラグ)
	final public const int MULTI_LINE = 1; // 複数行を許可
//	final public const int CONVERT_ENC = 2; // 文字コードを判定して変換

	protected string $enc = APP_ENC; // エンコーディング
	protected array $elements = []; // フォームの要素
	protected Validator $validator; // バリデータのインスタンス
	protected string $id_prefix = self::ID_DEFAULT_PREFIX; // id属性に付与するprefix

	// コンストラクタ
	public function __construct(array $setting = []) {
		isset($setting['enc']) && $this->setEncoding($setting['enc']);
		isset($setting['id_prefix']) && $this->id_prefix = $setting['id_prefix'];
	}

	// エンコーディングを取得
	public function getEncoding(): string {
		return $this->enc;
	}

	// エンコーディングをセット
	public function setEncoding(string $enc): self {
		$this->enc = $enc;
		return $this;
	}

	// フォームにエレメントを追加
	public function addElement(string $id, int $type, string $title, mixed $default = null, ?array $rule = null, ?array $filter = null, ?array $option = null, ?array $list = null): Element {
		return ($this->elements[$id] = new Element($id, $type, $title, $default, $rule, $filter, $option, $list));
	}

	// 全てのエレメントの値をデフォルト値で初期化
	public function initByDefaults(): self {
		foreach ($this->elements as $element) {
			if ($element->type_g !== static::G_FIXED) { // 固定値は初期化しない
				$element->initByDefault();
			}
		}
		return $this;
	}

	// サニタイズ
	public function clean(mixed $var, int $flags = self::CLEAN_DEFAULT_FLAGS): string|array {
		if (\is_array($var)) { // 配列の場合は個々に再帰
			$arr = [];
			foreach ($var as $key => $val) {
				$arr[$key] = $this->clean($val, $flags);
			}
			return $arr;
		}
		$string = \str_replace("\0", '', (string)$var); // NULLバイト削除
		// 改行
		if ($flags & self::MULTI_LINE) { // 改行が許可されている場合
			$string = \preg_replace('/(\r\n|\r)/', "\n", $string); // 改行文字を統一
		} else {
			$string = \preg_replace('/[\r\n\t]+/', ' ', $string); // 改行とTABをスペースに変換
		}
		return \trim($string);
	}

	// 特殊文字エンコード
	public static function h(?string $str): string {
		return h($str);
	}

	// 全てのエレメントの値をPOSTデータで初期化
	public function initByPost(?array $option = null): self {
		$option = $option === null ? static::INIT_OPTION_DEFAULT : \array_replace(static::INIT_OPTION_DEFAULT, $option);
		return $this->initElements($_POST ?? [], $option);
	}

	// 全てのエレメントを指定された値で初期化 (指定の無いエレメントはnullで初期化)
	public function initElements(array $vars, ?array $option = null): self {
		$option = $option === null ? static::INIT_OPTION_DEFAULT : \array_replace(static::INIT_OPTION_DEFAULT, $option);
		$option['convert_enc'] && \mb_convert_variables($this->enc, self::DETECT_ENCODING_ORDER, $vars); // 文字コード変換
		foreach ($this->elements as $id => $element) {
			if ($element->type_g !== static::G_FIXED || \array_key_exists($id, $vars)) { // (固定値は指定が無い場合はnullで初期化しない)
				$var = isset($vars[$id]) ? ($option['clean'] ? $this->clean($vars[$id], $element->type_g === static::G_INPUT_LINES ? self::CLEAN_DEFAULT_FLAGS | self::MULTI_LINE : self::CLEAN_DEFAULT_FLAGS) : $vars[$id]) : null;
				$this->set($id, $var);
			}
		}
		return $this;
	}

	// 全てのエレメントの値を取得、もしくは複数のエレメントに値をセット (指定されたエレメントだけを上書き)
	public function values(?array $vars = null): array|self {
		// 取得
		if ($vars === null) {
			$arr = [];
			foreach ($this->elements as $id => $element) {
				$arr[$id] = $element->value();
			}
			return $arr;
		}
		// セット
		foreach ($vars as $id => $val) {
			$this->set($id, $val);
		}
		return $this;
	}

	// エレメントの値を取得
	public function value(string $id): mixed {
		return $this->element($id)->value();
	}

	// 全てのエレメントを返す
	public function getElements(): array {
		return $this->elements;
	}

	// エレメントを返す
	public function element(string $id): Element {
		if (!\array_key_exists($id, $this->elements)) {
			throw new Exception('存在しないエレメント('.$id.')が指定されました');
		}
		return $this->elements[$id];
	}

	// for ArrayAccess
	public function offsetExists(mixed $offset): bool {
		return isset($this->elements[(string)$offset]);
	}
	public function offsetGet(mixed $offset): mixed {
		return $this->element((string)$offset);
	}
	public function offsetSet(mixed $offset, mixed $value): void {
		$this->set((string)$offset, $value);
	}
	public function offsetUnset(mixed $offset): void {
		unset($this->elements[(string)$offset]);
	}

	// for object access
	public function __isset(string $name): bool {
		return isset($this->elements[$name]);
	}
	public function __get(string $name): mixed {
		return $this->element($name);
	}
	public function __set(string $name, mixed $value): void {
		$this->set($name, $value);
	}
	public function __unset(string $name): void {
		unset($this->elements[$name]);
	}

	// エレメントに値を設定
	public function set(string $id, mixed $value): Element|false {
		if (!\array_key_exists($id, $this->elements)) {
			return false;
		}
		$this->elements[$id]->value($value); // 値をセット
		return $this->elements[$id]; // エレメントを返す
	}

	// エレメントのデフォルト値をまとめて設定
	public function setDefaults(array $defaults): self {
		foreach ($this->elements as $id => $element) {
			if (isset($defaults[$id])) {
				$element->setDefault($defaults[$id]);
			}
		}
		return $this;
	}

	// 入力された値の検証 (全エレメント)
	public function validate(?string $id = null): bool|string|array {
		if ($id !== null) { // エレメントの指定がある場合はそのエレメントのみ検証
			return $this->validateElement($id);
		}
		$errors = []; // [エレメントID => エラー内容] (同じエレメントに複数のエラーがある場合は最初のエラーのみ格納)
		foreach ($this->elements as $key => $element) { // 全てのエレメントに対して
			if ($element->type_g === static::G_FIXED) { // (固定値は検証しない)
				continue;
			}
			$result = $this->validateElement($key); // 値を検証
			if ($result !== true) { // エラーがある場合
				$errors[$key] = $result; // エラーを格納
			}
		}
		return $errors;
	}

	// 入力された値の検証
	protected function validateElement(string $id): bool|string {
		$element = $this->element($id);
		if (!\is_array($element->rule) || empty($element->rule)) {
			return true; // 設定されているルールが配列以外の場合もしくは空の配列の場合は無条件でOKとする
		}
		$validator = $this->getValidator();
		foreach ($element->rule as $val) { // 配列の順に評価していく
			$message = null;
			$args = []; // 検証メソッドに渡す引数
			if (\is_array($val) && isset($val[0])) { // 配列で且つ最初の要素がある場合
				$method = $val[0]; // 最初の要素を検証ロジック名とする
				if (isset($val[1])) { // 2番目の要素が指定されている場合は検証メソッドに渡す引数とする
					$args = \is_array($val[1]) ? $val[1] : [$val[1]]; // 非配列の場合も配列に変換して渡す
				}
				if (isset($val[2])) { // 3番目の要素が指定されている場合はエラーメッセージとする
					$message = $val[2];
				}
			} elseif (\is_string($val) && \strlen($val)) { // 有効な文字列の場合
				if (\strpos($val, ':') !== false) { // コロンが含まれている場合はコロン以降を引数とする
					$args = \explode(':', $val);
					$method = \array_shift($args); // 最初の要素は使用する検証ロジック名として抜き出す
				} else {
					$method = $val;
				}
			} else { // それ以外
				throw new Exception('ルールの指定方法に誤りがあります');
			}
			if ($method instanceof \Closure) { // クロージャならそのまま使う
				$result = $method($this, $element, ...$args); // バリデータコール
			} else {
				$method = \strtolower($method); // (PHPのメソッド名は大文字小文字を区別しないが念のため)
				if (!\method_exists($validator, $method)) { // メソッドが存在しない場合
					throw new Exception('検証ロジック"'.$method.'"は存在しません');
				}
				$result = $validator->$method($element, ...$args); // バリデータコール
			}
			if ($result !== true) { // エラーの場合
				// 最初のエラーのみ返す (以降のルールは検証しない)
				return $message ?? $result; // エラーメッセージが指定されている場合は指定されたメッセージを、指定がない場合は検証ロジックが返したメッセージを返す
			}
		}
		return true;
	}

	// バリデータ取得
	public function getValidator(): Validator {
		if (!isset($this->validator)) {
			$this->validator = new Validator($this);
		}
		return $this->validator;
	}

	// バリデータセット
	public function setValidator(Validator $validator): self {
		$this->validator = $validator;
		return $this;
	}

	// 入力用タグの生成
	public function getInputTag(string $id, ?array $option = null): string {
		$element = $this->element($id);
		$_option = \is_array($element->option) ? $element->option : []; // エレメントに設定されているオプションをベースとする
		if ($option === null) {
			$option = $_option;
		} elseif (\is_string($option) && \strlen($option)) { // 文字列の場合
			$option = \array_replace($_option, ['attr' => $option]); // そのまま追加属性として扱う
		} elseif (\is_array($option) && \count($option)) { // 配列の場合
			$option = \array_replace($_option, $option); // そのまま上書き
		}
		$option['id_prefix'] = $this->id_prefix;
		$str = '';
		// タイプ別に生成
		switch ($element->type) {
			case static::SELECT:
				$str = $this->getInputTagSelect($element, $option);
				break;
			case static::RADIO:
				$str = $this->getInputTags($element, $option);
				break;
			case static::FLAG:
				$str = $this->getInputTagFlag($element, $option);
				break;
			case static::CHECKBOX:
				$str = $this->getInputTags($element, $option);
				break;
			case static::TEXTAREA:
				$cols = isset($option['col']) ? (int)$option['col'] : static::TEXTAREA_DEFAULT_COL;
				$rows = isset($option['row']) ? (int)$option['row'] : static::TEXTAREA_DEFAULT_ROW;
				$str = '<textarea name="'.$element->id.'" cols="'.$cols.'" rows="'.$rows.'"'
					.$this->buildOptionAttr($element, $option).'>'.static::h($element->value).'</textarea>';
				break;
/*
			case static::FILE:
			case static::IMAGE:
				$str = $this->getInputTagFile($element, $option);
				break;
*/
			case static::FIXED:
				break;
			default:
				$str = '<input type="'.($element->type === static::PASSWORD ? 'password' : (isset($option['type']) ? $option['type'] : 'text')).'" name="'.$element->id.'" value="'.static::h($element->value).'"'
					.$this->buildOptionAttr($element, $option).'>';
				break;
		}
		return $str;
	}

	// 指定エレメントのselectタグを生成
	protected function getInputTagSelect(Element $element, ?array $option = null): string {
		$str = '<select name="'.$element->id.'"'
			.$this->buildOptionAttr($element, $option).'>'.\PHP_EOL;
		if (!isset($option['no_null'])) {
			$str .= "<option value=\"\">".(isset($option['null_text']) ? static::h($option['null_text']) : '-').'</option>'.\PHP_EOL;
		}
		foreach ($element->list as $key => $val) {
			$str .= '<option value="'.static::h($key).'"'.(is_set($element->value) && $key == $element->value ? ' selected' : '').'>'.static::h($val).'</option>'.\PHP_EOL;
		}
		$str .= "</select>";
		return $str;
	}

	// 指定エレメントのradio|checkタグを生成
	protected function getInputTags(Element $element, ?array $option = null): string {
		if ($element->type === static::RADIO) {
			$method = 'getInputTagRadio';
		} elseif ($element->type === static::CHECKBOX) {
			$method = 'getInputTagCheck';
		} else {
			throw new Exception('このメソッドはRADIOとCHECKBOX以外の型では使用できません');
		}
		$col_dlmt = $option['col_dlmt'] ?? ' '; // 列の区切り文字
		$row_dlmt = $option['row_dlmt'] ?? '<br>'.\PHP_EOL; // 行の区切り文字
		$col_size = isset($option['cols']) ? (int)$option['cols'] : 0; // 1行の最大アイテム数 (0の場合は行制御なし)
		$lines = []; // 行
		$cols = []; // 列
		$i = 0; // 列
		foreach ($element->list as $key => $val) {
			$cols[] = ($option['wrap'][0] ?? '') // 選択肢全体を囲むタグ(開始)
				.$this->$method($element->id, $key, $option)
				.($option['wrap'][1] ?? ''); // 選択肢全体を囲むタグ(終了)
			if ($col_size && ++$i >= $col_size) { // 1行の最大アイテム数に達したら
				$lines[] = \implode($col_dlmt, $cols); // 列のデリミタで区切って行を作成
				$cols = []; // 列の初期化
				$i = 0; // 〃
			}
		}
		if (!$col_size) { // 行制御なしの場合は列のデリミタで区切ってそのまま返す
			return \implode($col_dlmt, $cols);
		}
		if ($i !== 0) { // 残りの行を作成
			$lines[] = \implode($col_dlmt, $cols);
		}
		return \implode($row_dlmt, $lines).\PHP_EOL; // 行のデリミタで区切って返す
	}

	// 指定エレメントのradioタグを生成 (1アイテムのみ)
	public function getInputTagRadio(string $id, string|int $key, ?array $option = null): string {
		$element = $this->element($id);
		return '<label><input type="radio" name="'.$element->id.'" value="'.static::h((string)$key).'"'
			.(is_set($element->value) && $key == $element->value ? ' checked' : '')
			.$this->buildOptionAttr($element, $option, $key).'>'
			.($option['before_text'] ?? '')
			.'<span>'.static::h($element->list[$key]).'</span>'
			.($option['after_text'] ?? '')
			.'</label>';
	}

	// 指定エレメントのflagタグを生成
	protected function getInputTagFlag(Element $element, ?array $option = null): string {
		return ($option['wrap'][0] ?? '') // 全体を囲むタグ(開始)
			.(empty($option['nolabel']) ? '<label>' : '')
			.'<input type="checkbox" name="'.$element->id.'" value="1"'
			.((int)$element->value ? ' checked' : '')
			.$this->buildOptionAttr($element, $option).'>'
			.($option['before_text'] ?? '')
			.(empty($option['notitle']) ? '<span>'.static::h($option['title'] ?? $element->title).'</span>' : '')
			.($option['after_text'] ?? '')
			.(empty($option['nolabel']) ? '</label>' : '')
			.($option['wrap'][1] ?? ''); // 全体を囲むタグ(終了)
	}

	// 指定エレメントのcheckboxタグを生成 (1アイテムのみ)
	public function getInputTagCheck(string $id, string|int $key, ?array $option = null, ?bool $checked = null): string {
		$element = $this->element($id);
		$_checked = $checked !== null ? $checked : (\is_array($element->value) && \in_array($key, $element->value));
		return '<label><input type="checkbox" name="'.$element->id.'[]" value="'.static::h((string)$key).'"' // []は内部的に付与 (アプリ側では付与せずに指定すること)
			.($_checked ? ' checked' : '')
			.$this->buildOptionAttr($element, $option, $key).'>'
			.($option['before_text'] ?? '')
			.'<span>'.static::h($element->list[$key]).'</span>'
			.($option['after_text'] ?? '')
			.'</label>';
	}

	// 共通オプション属性の追記 (id, class, attr)
	protected function buildOptionAttr(Element $element, array $option, string|int|null $key = null): string {
		return (isset($option['noid']) ? '' : ' id="'.($option['id'] ?? $option['id_prefix'].$element->id.(isset($key) ? '-'.$key : '')).'"')
			.(isset($option['class']) ? ' class="'.$option['class'].'"' : '')
			.(isset($option['attr']) ? ' '.$option['attr'] : ''); // 自由追加
	}

}

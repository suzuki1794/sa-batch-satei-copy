<?php
/*
フォーム要素
*/
namespace Wm\Form;

use Wm\Form\Form;
use Wm\Form\Filter;

class Element {

	protected string $id; // エレメント名
	protected int $type; // 入力タイプ (TEXT, TEXTAREA, PASSWORD, SELECT, RADIO, CHECKBOX, FLAG(単一のCHECKBOX), FIXED)
	protected int $type_g; // タイプグループ
	protected string $title; // タイトル (表示上のタイトル)
	protected mixed $default = null; // デフォルト値
	protected array $option = []; // オプション (表示サイズ、縦書き/横書きなどタイプによって)
	protected array $rule = []; // ルール
	protected array $filter = []; // フィルタ
	protected array $list = []; // 選択系のリスト
	protected mixed $value = null; // エレメントに設定される値

	// コンストラクタ
	public function __construct(string $id, int $type, string $title, mixed $default = null, ?array $rule = null, ?array $filter = null, ?array $option = null, ?array $list = null) {
		$this->id = $id;
		$this->setType($type);
		$this->title = $title;
		$default !== null && $this->setDefault($default);
		if ($this->type === Form::SELECT || $this->type === Form::RADIO || $this->type === Form::CHECKBOX) { // 選択系の場合は存在検証を追加
			if ($rule === null) {
				$rule = ['EXISTS'];
			} else {
				$rule[] = 'EXISTS'; // (in_array使いたくないので無条件に追加) (アプリ側でEXISTSを指定すると二重に検証することになって無駄なので入れないこと)
			}
		}
		$rule !== null && $this->setRule($rule);
		$filter !== null && $this->setFilter($filter);
		$option !== null && $this->setOption($option);
		$list !== null && $this->setList($list);
	}

	// 値の取得＆セット
	public function value(mixed ...$args): mixed {
		if (!\array_key_exists(0, $args)) { // 引数が無い場合
			return $this->value; // 現在の値を返す
		}
		// 値のセット
		$value = $args[0];
		// フィルタ適用
		foreach ($this->filter as $val) {
			if ($val instanceof \Closure) { // クロージャならそのままコール
				$value = $val($value);
			} else {
				$_args = []; // フィルタメソッドに渡す引数
				if (\strpos($val, ':') !== false) { // コロンが含まれている場合はコロン以降を引数とする
					$_args = \explode(':', $val);
					$method = \array_shift($_args); // 最初の要素は使用するフィルタメソッド名として抜き出す
				} else {
					$method = $val;
				}
//				$method = \strtolower($method); // (PHP8.1現在でも大文字小文字が区別されないので不要)
				if (\method_exists('\Wm\Form\Filter', $method)) { // メソッドが存在する場合のみ実施
					$value = Filter::$method($value, ...$_args); // フィルタメソッドコール
				}
			}
		}
		$this->value = $value;
		return $this;
	}

	// 表示用の値の取得 (選択系の場合は選択されているitemのvalueを返す)
	public function text(?array $option = null): string {
		if ($this->type === Form::SELECT || $this->type === Form::RADIO) {
			return (string)$this->list[$this->value] ?? '';
		} elseif ($this->type === Form::CHECKBOX) {
			if (!\is_array($this->value)) {
				return '';
			}
			$_arr = [];
			foreach ($this->value as $val) {
				if (isset($this->list[$val])) {
					$_arr[] = (string)$this->list[$val];
				}
			}
			return \implode($option['dlmt'] ?? ', ', $_arr);
		}
		return (string)$this->value;
	}

	public function __toString() {
		return $this->text();
	}

	// 入力タイプセット
	public function setType(int $type): self {
		$this->type = $type;
		// 入力タイプグループを判定してセット
		$this->type_g = match ($type) {
			Form::SELECT, Form::RADIO, Form::FLAG => Form::G_SELECT, // 単一選択
			Form::CHECKBOX => Form::G_SELECTS, // 複数選択
			Form::TEXTAREA => Form::G_INPUT_LINES, // 複数行入力
//			Form::FILE, Form::IMAGE => Form::G_FILE, // ファイル
			Form::FIXED => Form::G_FIXED, // 固定値
			default => Form::G_INPUT, // 単一行入力
		};
		return $this;
	}

	// デフォルト値をセット
	public function setDefault(mixed $default): self {
		$this->default = $default;
		return $this;
	}

	// デフォルトの値で初期化
	public function initByDefault(): self {
		$this->value($this->default);
		return $this;
	}

	// オプションをセット (上書き)
	public function setOption(array|string $arg1, mixed $arg2 = null): self {
		if (\is_array($arg1)) { // まとめてセット
			foreach ($arg1 as $key => $val) {
				$this->setOption($key, $val);
			}
		} else {
			$this->option[$arg1] = $arg2; // 個別にセット
		}
		return $this;
	}

	// 値リストをセット (上書き)
	public function setList(array|string|int $arg1, mixed $arg2 = null): self {
		if (\is_array($arg1)) { // まとめてセット
			foreach ($arg1 as $key => $val) {
				$this->setList($key, $val);
			}
		} else {
			$this->list[$arg1] = $arg2; // 個別にセット
		}
		return $this;
	}

	// ルールをセット (総入れ替え)
	public function setRule(array $rule): self {
		$this->clearRule();
		foreach ($rule as $val) {
			$this->addRule($val);
		}
		return $this;
	}

	// ルールを追加
	public function addRule(string|array $rule): self {
		$this->rule[] = $rule;
		return $this;
	}

	// ルールを初期化
	public function clearRule(): self {
		$this->rule = [];
		return $this;
	}

	// フィルタをセット (総入れ替え)
	public function setFilter(array $filter): self {
		$this->clearFilter();
		foreach ($filter as $val) {
			$this->addFilter($val);
		}
		return $this;
	}

	// フィルタを追加
	public function addFilter(string|\Closure $filter): self {
		$this->filter[] = $filter;
		return $this;
	}

	// フィルタを初期化
	public function clearFilter(): self {
		$this->filter = [];
		return $this;
	}

	// 各プロパティの存在確認 (Twigがプロパティの存在確認にissetを使っているので必要)
	public function __isset(string $name): bool {
		return \property_exists(static::class, $name);
	}

	// 各プロパティへのアクセス (各プロパティを参照専用にしたいので)
	public function __get(string $name): mixed {
		return $this->$name ?? null;
	}

}

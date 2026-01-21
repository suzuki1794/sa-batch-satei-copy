<?php
/*
フィルタ
*/
namespace Wm\Form;

use function Wm\is_date, Wm\is_datetime;

class Filter {

	// 整数
	public static function int(mixed $var): string {
		return \sprintf('%d', $var);
	}

	// 実数
	public static function float(mixed $var, ?int $dec = null): string {
		return \sprintf('%'.($dec !== null ? '.'.$dec : '').'f', $var);
	}

	// 整数型にキャスト
	public static function cast_int(mixed $var): int {
		return (int)$var;
	}

	// 実数型にキャスト
	public static function cast_float(mixed $var, ?int $dec = null): float {
		return (float)static::float($dec, $var);
	}

	// number_format
	public static function number_format(string|int|float $var, ...$args): string {
		return \number_format((float)$var, ...$args);
	}

	// 日付
	public static function date(mixed $var, ?string $format = 'Y/m/d'): string {
		return !empty($var) && is_date($var) ? (new \DateTime((string)$var))->format($format) : $var;
	}

	// 日時
	public static function datetime(mixed $var, ?string $format = 'Y/m/d H:i:s'): string {
		return !empty($var) && is_datetime($var) ? (new \DateTime((string)$var))->format($format) : $var;
	}

	// strtolower
	public static function lower(?string $var): string {
		return \strtolower((string)$var);
	}

	// strtoupper
	public static function upper(?string $var): string {
		return \strtoupper((string)$var);
	}

	// 改行削除
	public static function line(?string $var): string {
		return \str_replace(["\r", "\n"], '', (string)$var);
	}

	// mb_convert_kana
	public static function kana(?string $var, string $option): string {
		return \mb_convert_kana((string)$var, $option);
	}

	// 半角電話番号 (mb_convert_kana後に半角長音符も半角マイナスに変換)
	public static function han_tel(?string $var): string {
		return \str_replace('ｰ', '-', \mb_convert_kana((string)$var, 'as'));
	}

}

<?php
namespace Wm\Extensions;

use Wm\ViewController;
use Twig\Extension\AbstractExtension;
use Twig\Extension\GlobalsInterface;
use Twig\TwigFunction;
use Twig\TwigFilter;

class TwigExtension extends AbstractExtension implements GlobalsInterface {

	private ViewController $view_controller; // ViewController
	private array $globals;

	public function __construct(ViewController $view_controller, array $globals = []) {
		$this->view_controller = $view_controller;
		$this->globals = $globals;
	}

	// twig内で使用する独自関数
	public function getFunctions(): array {
		return [
			new TwigFunction('path', [$this, 'getTemplateLongPath']), 
			new TwigFunction('build_query', [$this, 'buildQuery']), 
			new TwigFunction('withts', [$this, 'withTrailingSlash']), 
		];
	}

	// twig内で使用する独自フィルタ
	public function getFilters(): array {
		return [
			new TwigFilter('i2d', [$this, 'i2d']), 
			new TwigFilter('is_set', '\\Wm\\is_set'), 
			new TwigFilter('is_empty', '\\Wm\\is_empty'), 
			new TwigFilter('conv_kana', [$this, 'conv_kana']), 
			new TwigFilter('strwidth', [$this, 'strwidth']), 
		];
	}

	// twig内で使用するグローバル変数
	public function getGlobals(): array {
		return $this->globals;
	}

	// テンプレートのshort_pathからlong_pathを取得
	public function getTemplateLongPath(string $short_path): string {
		$rendering_info = $this->view_controller->getRenderingInfo(); // ルートテンプレートの情報
		if ($short_path[0] !== '/') { // /で始まっていない場合はルートテンプレートのディレクトリからの相対パスとして扱う
			$path = $rendering_info['short_dir'].$short_path; // ルートテンプレートのディレクトリを付加
		} else {
			$path = $short_path;
		}
		return $this->view_controller->getTemplatePath($path, $rendering_info['pkg_id']);
	}

	// トレイリングスラッシュを付与したパスを取得
	public function withTrailingSlash(string $path): string {
		return \rtrim($path, '/').'/';
	}

	// URLクエリ文字列構築 (['q1' => 1, 'q2' => 2] → 'q1=1&q2=2')
	public function buildQuery(?array $params, ?array $excludes = null, bool $clean = true): ?string {
		if (empty($params)) {
			return '';
		}
		if (!empty($excludes)) {
			$params = \array_diff_key($params, \array_fill_keys($excludes, true));
		}
		if ($clean) { // 0や空文字を省略するモード
			$_params = [];
			foreach ($params as $key => $val) {
				if (!empty($val)) {
					$_params[$key] = $val;
				}
			}
			$params = $_params;
		}
		return \http_build_query($params);
	}

	// YYYYMMDD → YYYY/MM/DD
	public function i2d(mixed $str, mixed $jp = false, bool $with_wday = false): string {
		return $jp ? \Wm\get_jp_date($str, $with_wday) : (!empty($str) && \ctype_digit((string)$str) ? \Wm\i2d((int)$str) : '');
	}

	// mb_convert_kana
	public function conv_kana(mixed $str, string $mode = 'KV'): string {
		return \mb_convert_kana((string)$str, $mode);
	}

	// mb_strimwidth
	public function strwidth(mixed $str, int $width, string $marker = '..'): string {
		return \mb_strimwidth((string)$str, 0, $width, $marker);
	}

}

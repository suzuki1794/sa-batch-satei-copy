<?php
/*
標準で登録されるデバッガ
(現状はダンプ機能のみ)
*/
namespace Wm;

use Wm\Interfaces\DebuggerInterface;
use Wm\Interfaces\HttpMiddlewareInterface;
use Wm\Container;
use Wm\Http\Middleware;

class Debugger implements DebuggerInterface, HttpMiddlewareInterface {

	protected const DEFAULT_MAX_DEPTH = 10;
	protected const DEFAULT_WRAP_OPTIONS = [
		'margin' => '10px 0', 
		'padding' => '10px', 
		'background-color' => '#333', 
		'color' => '#ccc', 
		'font-family' => 'Consolas,\'BIZ UDGothic\',\'Meiryo\',Verdana', 
		'font-size' => '14px', 
		'line-height' => '1.2', 
	];

	protected Container $container;
	protected array $vars = []; // dumpする値

	public function __construct(Container $container) {
		$this->container = $container;
	}

	// 出力する値を登録
	public function dump(mixed ...$vars): self {
		$this->vars = \array_merge($this->vars, $vars);
		return $this;
	}

	// (dumpのエイリアス)
	public function __invoke(mixed ...$vars): self {
		return $this->dump(...$vars);
	}

/*
	// レスポンスに出力
	// 今回は自身をミドルウェアとして登録するのでとりあえずは不要 (将来的にはこのメソッド含め汎用にしてミドルウェアとしての登録は無名クラスでラッパーを作ってそれを介すようにする)
	public function write() {
		return $this;
	}
*/

	// ミドルウェアとしての動作
	// 本番環境ではミドルウェアに登録しないことによりデバッグコードが出力には影響しない
	public function middleware(Middleware $middleware) {
		$response = $middleware->getContainer()['Response'];
		$middleware->next(); // 次のミドルウェア呼び出し
		// デバッグ値をレスポンスに書き込み
		foreach ($this->vars as $val) {
			$response->write(self::wrapDumpVars(self::dumpVars($val)).PHP_EOL);
		}
	}

	// 即時出力
	public static function d(mixed ...$vars): void {
		foreach ($vars as $var) {
			echo self::wrapDumpVars(self::dumpVars($var)).PHP_EOL;
		}
	}

	// Xdebug風のダンプを文字列で返す
	public static function dumpVars(mixed $var, string $ret = "\n", string $spc = '  ', int $nest = 0, string $string = ''): string {
		if (\is_array($var)) {
			if ($nest > self::DEFAULT_MAX_DEPTH * 2) {
				return $string.'...(omitted)'.$ret;
			}
			if ($nest > 0) {
				$string .= $ret;
				$nest++;
				$string .= \str_repeat($spc, $nest);
			}
			$string .= 'array <span style="color:#999">['.\count($var).']</span>';
			$nest++;
			if (\count($var) <= 0) {
				$string .= ' <span style="color:#c99">empty</span>'.$ret;
			} else {
				$string .= $ret;
				foreach ($var as $key => $value) {
					$string .= \str_repeat($spc, $nest);
					if (\is_numeric($key)) {
						$string .= '<span style="color:#9b5">'.$key.'</span> =&gt; ';
					} elseif (\is_string($key)) {
						$string .= '<span style="color:#acc">'.'\''.\htmlspecialchars($key, \ENT_QUOTES).'\'</span> =&gt; ';
					}
					$string = self::dumpVars($value, $ret, $spc, $nest, $string);
				}
			}
		} else {
			if (\is_int($var)) {
				$string .= 'int <span style="color:#8b3">'.$var.'</span>'.($var >= 946652400 && $var <= 4102412400 ? ' <span style="color:#ab2">('.\date('Y/m/d H:i:s', $var).')</span>' : '').$ret;
			} elseif (\is_float($var)) {
				$string .= 'float <span style="color:#6c6">'.$var.'</span>'.$ret;
			} elseif (\is_bool($var)) {
				$string .= 'boolean <span style="color:#dc6">'.($var === true ? 'true' : ($var === false ? 'false' : '')).'</span>'.$ret;
			} elseif (\is_string($var)) {
				$string .= 'string <span style="color:#7bd">\''.\htmlspecialchars($var, ENT_QUOTES).'\'</span> <span style="color:#999">('.\strlen($var).')</span>'.$ret;
			} elseif ($var === null) {
				$string .= '<span style="color:#dc6">NULL</span>'.$ret;
			} elseif (\is_object($var)) {
				$string .= '<span style="color:#dc6">Object ('.\get_class($var).')</span>'.$ret;
			}
		}
		return $string;
	}

	// preタグでラップしたダンプを返す
	public static function wrapDumpVars(string $string, array $options = self::DEFAULT_WRAP_OPTIONS): string {
		return '<pre class="wm-debug-dump" style="'
			.(isset($options['margin'][0]) ? 'margin:'.$options['margin'].';' : '')
			.(isset($options['padding'][0]) ? 'padding:'.$options['padding'].';' : '')
			.(isset($options['background-color'][0]) ? 'background-color:'.$options['background-color'].';' : '')
			.(isset($options['color'][0]) ? 'color:'.$options['color'].';' : '')
			.(isset($options['font-family'][0]) ? 'font-family:'.$options['font-family'].';' : '')
			.(isset($options['font-size'][0]) ? 'font-size:'.$options['font-size'].';' : '')
			.(isset($options['line-height'][0]) ? 'line-height:'.$options['line-height'].';' : '')
			.'white-space:pre-wrap;word-wrap:break-word;position:relative;z-index:65535">'.$string.'</pre>';
	}

}

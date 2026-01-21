<?php
/*
ビューコントローラ
標準サービスとしてTwigを利用
*/
namespace Wm;

use const Wm\VIEW_PATH;
use const Wm\VIEW_USE_MULTI_PKG;
use const IS_DEVELOPER_MODE;
use Wm\Container;
use Wm\ViewPackage;
use Wm\Extensions\TwigExtension;
use Twig\Loader\FilesystemLoader as TwigFilesystemLoader;
use Twig\Environment as TwigEnvironment;
use Twig\Extension\AbstractExtension as TwigAbstractExtension;
use Twig\Extension\DebugExtension as TwigDebugExtension;

class ViewController {

	protected Container $container;
	protected ?ViewPackage $package = null; // パッケージマネージャ (nullの場合は利用しない)
	protected ?string $fixed_pkg_name = null; // 固定パッケージ名
	protected array $params = []; // テンプレートに渡す変数
	protected TwigEnvironment $twig;
	protected array $rendering_info = []; // 描画中のテンプレートの情報

	public function __construct(Container $container, ?array $setting = null) {
		$this->container = $container;
		$default_setting = $container->get('Setting')['view']['controller'] ?? [];
		$setting = $setting === null ? $default_setting : \array_replace_recursive($default_setting, $setting);
		if (isset($setting['package_name'])) { // パッケージ固定の場合
			$this->fixed_pkg_name = (string)$setting['package_name'];
		} else {
			if (VIEW_USE_MULTI_PKG) { // マルチビューパッケージが有効に設定されている場合
				$this->package = $container->factory('ViewPackage'); // パッケージマネージャを有効にする (ViewControllerと1対1にするのでfactory)
			} else { // シングルビューの場合
				$this->fixed_pkg_name = ''; // パッケージ名なしでパッケージ固定として扱う
			}
		}
		$loader = new TwigFilesystemLoader(VIEW_PATH);
		$this->twig = new TwigEnvironment($loader, $setting['twig'] ?? []);
		if (IS_DEVELOPER_MODE) {
			$this->twig->addExtension(new TwigDebugExtension());
		}
		$this->twig->addExtension(new TwigExtension($this));
	}

	// 拡張機能追加
	public function addExtension(TwigAbstractExtension $extension): void {
		$this->twig->addExtension($extension);
	}

	// このインスタンスで生成したパッケージマネージャのインスタンスを取得
	public function getViewPackage(): ?ViewPackage {
		return $this->package;
	}

	// 描画
	public function render(string $short_path, ?array $params = null): string {
		$this->rendering_info = $this->getTemplateInfo($short_path); // 描画中のテンプレートの情報を更新
		$template = $this->twig->load($this->rendering_info['long_path']);
		return $template->render($params ?? $this->params); // 描画
	}

	// テンプレートファイルの情報を取得
	public function getTemplateInfo(string $short_path, ?int $pkg_id = null): array {
		if ($this->package !== null) { // パッケージマネージャが有効な場合
			$pkg_info = $this->package->getPkgInfo($short_path, $pkg_id); // 利用すべきパッケージの情報を取得
			$pkg_id = $pkg_info['pkg_id'];
			$pkg_dir = $pkg_info['pkg_dir'];
		} else {
			$pkg_id = null;
			$pkg_dir = (\strlen($this->fixed_pkg_name) ? $this->fixed_pkg_name.'/' : ''); // パッケージのパス
		}
		$short_path = \ltrim($short_path, '/'); // 先頭のスラッシュはトル
		$long_path = $pkg_dir.$short_path;
		$short_dir = \trim(\dirname($short_path), '/.'); // short_pathのディレクトリ部分 (両端ともスラッシュなし)
		return [
			'pkg_id' => $pkg_id, // パッケージID
			'pkg_dir' => $pkg_dir, // パッケージのパス (VIEW_PATHからの相対) "{パッケージ名}/"
			'short_dir' => \strlen($short_dir) ? $short_dir.'/' : '', // パッケージからの相対位置 (階層がある場合は末尾のスラッシュあり)
			'long_path' => $long_path, // パッケージを含めたパス (VIEW_PATHからの相対) "{パッケージ名}/{$short_path}"
			'full_path' => VIEW_PATH.$long_path, // 絶対パス
		];
	}

	// 描画中のテンプレートの情報を取得 (TwigExtension内で利用)
	public function getRenderingInfo(): array {
		return $this->rendering_info;
	}

	// テンプレートファイルのパスを取得
	public function getTemplatePath(string $short_path, ?int $pkg_id = null, int $mode = ViewPackage::RELATIVE): string {
		$info = $this->getTemplateInfo($short_path, $pkg_id);
		return $mode === ViewPackage::ABSOLUTE ? $info['full_path'] : $info['long_path'];
	}

	// テンプレートファイルの存在確認
	public function existsTemplate(string $short_path, ?int $pkg_id = null): bool {
		return \is_file($this->getTemplatePath($short_path, $pkg_id, ViewPackage::ABSOLUTE));
	}

	// テンプレートパラメータを取得
	public function get(string $name): mixed {
		return $this->params[$name];
	}

	// パラメータをセット
	public function set(array|string $arg1, mixed $arg2 = null): self {
		if (\is_array($arg1)) {
			$this->params = \array_replace_recursive($this->params, $arg1);
		} elseif (\is_string($arg1)) {
			$this->params[$arg1] = $arg2;
		}
		return $this;
	}

	// パラメータが存在するか
	public function has(string $name): bool {
		return \array_key_exists($name, $this->params);
	}

	// パラメータを削除
	public function unset(string $name): self {
		unset($this->params[$name]);
		return $this;
	}

	// パラメータへのオブジェクトアクセス
	public function __isset(string $name): bool {
		return $this->has($name);
	}
	public function __get(string $name): mixed {
		return $this->get($name);
	}
	public function __set(string $name, mixed $value): void {
		$this->set($name, $value);
	}
	public function __unset(string $name): void {
		$this->unset($name);
	}

}

<?php
/*
デバイス判定
*/
namespace Wm\Http;

class DeviceDetector {

	// 識別子
	final public const int DEVICE_PC = 0; // デフォルトという意味も含めてゼロ
	final public const int DEVICE_ANDROID_PHONE = 1;
	final public const int DEVICE_ANDROID_TABLET = 2;
	final public const int DEVICE_IPHONE = 3;
	final public const int DEVICE_IPAD = 4;
	final public const int DEVICE_IPOD = 5;
	final public const int DEVICE_SMART_PHONE = 6; // その他のスマートフォン
	final public const int DEVICE_TABLET = 7; // その他のタブレット
	final public const int DEVICE_MOBILE_PHONE = 8;

/*
	final public const int DEVICE_TYPE_PC = 0; // デフォルトという意味も含めてゼロ
	final public const int DEVICE_TYPE_SP = 1;
	final public const int DEVICE_TYPE_TB = 2;
*/

	private function __construct(){} // インスタンス化禁止

	// デバイス判定
	public static function detectDevice(?string $ua = null): int {
		$ua ??= $_SERVER['HTTP_USER_AGENT'] ?? '';
		if (\strpos($ua, 'Android') !== false) {
			if (\strpos($ua, 'Mobile') !== false) {
				return self::DEVICE_ANDROID_PHONE;
			} else {
				return self::DEVICE_ANDROID_TABLET;
			}
		} elseif (\strpos($ua, 'iPhone') !== false) {
			return self::DEVICE_IPHONE;
		} elseif (\strpos($ua, 'iPad') !== false) {
			return self::DEVICE_IPAD;
		} elseif (\strpos($ua, 'iPod') !== false) {
			return self::DEVICE_IPOD;
		}
		return self::DEVICE_PC;
	}

}

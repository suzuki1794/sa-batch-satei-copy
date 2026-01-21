<?php
/*
キャッシュ (アプリ独自実装)
(Redis版)
*/
namespace App;

use Wm\Cache as AbstractCache;
use Redis;

class CacheRedis extends AbstractCache {

	protected const string KEY_DLMT = ':'; // キー名に使用するデリミタ

	protected array $redis_info = [];
	protected static Redis $redis; // Redisインスタンス(singleton)

	public function __construct(?array $settings = null) {
		parent::__construct($settings);
		if (isset($settings['redis'])) {
			$this->redis_info = $settings['redis'];
		}
	}

	// キャッシュ内容を取得 (期限切れやキャッシュが無い場合はfalse)
	public function get(string $key): mixed {
		empty(static::$redis) && $this->_connect();
		return $this->_decode(static::$redis->get($this->_key($key)));
	}

	// キャッシュ内容を複数取得 (期限切れやキャッシュが無い場合はfalse)
	public function gets(array $keys, bool $with_key = false): mixed {
		$_keys = [];
		foreach ($keys as $key => $val) {
			$_keys[$key] = $this->_key($val);
		}
		empty(static::$redis) && $this->_connect();
		$_vars = static::$redis->mGet($_keys);
		$vars = [];
		foreach ($_vars as $key => $val) {
			$vars[$key] = $this->_decode($val);
		}
		if ($with_key) {
			$vars = \array_combine($keys, $vars);
		}
		return $vars;
	}

	// キャッシュ内容を取得 (期限切れの場合でもキャッシュの内容をそのまま返す)
	// 注意: Redisの特性上実装していないので利用しないこと
	public function read(string $key): mixed {
		return $this->get($key);
	}

	// キャッシュに値をセット
	public function set(string $key, mixed $value, ?int $expire = null): self {
		$expire ??= $this->expire;
		empty(static::$redis) && $this->_connect();
		static::$redis->set($this->_key($key), $this->_encode($value), $expire * 60);
		return $this;
	}

	// キャッシュ内容を複数保存
	public function sets(array $vars, ?int $expire = null): self {
		$expire ??= $this->expire;
		empty(static::$redis) && $this->_connect();
		static::$redis->multi(Redis::PIPELINE); // (デフォルトのMULTIだと都度通信が発生してしまう(tcpdumpで確認)のでPIPELINE)
		foreach ($vars as $key => $val) {
			static::$redis->set($this->_key($key), $this->_encode($val), $expire * 60);
		}
		static::$redis->exec();
		return $this;
	}

	// キャッシュが存在し且つ有効期限内か
	public function isValid(string $key): bool {
		return $this->get($key) !== false;
	}

	// キャッシュの削除
	public function purge(string $key): self {
		empty(static::$redis) && $this->_connect();
		static::$redis->del($this->_key($key));
		return $this;
	}

	// 接続
	protected function _connect(): self {
		if (empty(static::$redis)) {
			static::$redis = new Redis();
			static::$redis->connect($this->redis_info['host'] ?? '127.0.0.1', $this->redis_info['port'] ?? 6379);
			!empty($this->redis_info['password']) && static::$redis->auth($this->redis_info['password']);
			if (!empty($this->redis_info['options']) && \is_array($this->redis_info['options'])) {
				foreach ($this->redis_info['options'] as $key => $val) {
					static::$redis->setOption($key, $val);
				}
			}
		}
		return $this;
	}

	// 値をデコード
	protected function _decode(string $string): mixed {
		$len = \strlen($string);
		if ($len >= 3) {
			$serialized = $string[0] === '1'; // シリアライズ化されているか(1文字目で判定)
			$var = \substr($string, 2); // データ(3文字目以降)取り出し (2文字目はデリミタ)
			if ($serialized) { // シリアライズ化されている(1文字目で判定)場合はデータ(配列かオブジェクト)に戻す
				$var = @\unserialize($var);
			}
			return $var;
		}
		return $len === 2 ? null : false;
	}

	// 値をエンコード
	protected function _encode(mixed $var): string {
		$serialized_flag = '0';
		if (\is_array($var) || \is_object($var)) {
			$var = \serialize($var);
			$serialized_flag = '1';
		}
		return $serialized_flag.':'.(string)$var;
	}

	// 名前空間を付与したキー名
	protected function _key(string $key): string {
		return $this->namespace.static::KEY_DLMT.$key;
	}

}

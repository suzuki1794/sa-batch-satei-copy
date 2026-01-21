<?php
/*
メンテナンス
(クラウド側のメンテナンス情報)
*/
namespace App\Model;

use Wm\Container;
use App\Model\Base;
use App\Model\S01;
use App\Cache;

class Maintenance extends Base {

	const string CLOUD_CACHE_NAME_SPACE = 'global'; // クラウド側のキャッシュの名前空間
	const string CLOUD_CACHE_KEY = 'site_maintenance_schedule'; // クラウド側のキャッシュのキー名

	const string CACHE_KEY = 'site_maintenance_schedule';
	const int CACHE_EXPIRE = 60;

	private Cache $cache; // キャッシュクラスのインスタンス
	private Cache $cloud_cache; // キャッシュクラスのインスタンス(クラウド側用)
	private ?array $schedule; // 取得済みメンテナンス情報

	public function __construct(Container $container) {
		parent::__construct($container);
		$this->cache = new Cache(['namespace' => S01::CACHE_NAMESPACE, 'expire' => self::CACHE_EXPIRE, 'redis' => $this->setting['db']['redis']]);
		$this->cloud_cache = new Cache(['namespace' => self::CLOUD_CACHE_NAME_SPACE, 'redis' => $this->setting['db']['redis']]);
	}

	// メンテナンス情報取得
	public function get(): array|false {
		if (isset($this->schedule)) { // 取得済みならそれを返す
			return $this->schedule;
		}
		// まずクラウド側のキャッシュを取得 (存在すれば、AdminToolからの変更も反映された常に新しい情報なので)
		$row = $this->cloud_cache->get(self::CLOUD_CACHE_KEY);
		if ($row === false) { // なければ
			// バッチ査定独自のキャッシュを取得
			$row = $this->cache->get(self::CACHE_KEY);
			if ($row === false) { // なければDBから直接取得
				$sql = "SELECT M.start_at, M.end_at FROM asp_maintenance M WHERE M.maintenance_id = 0";
				$row = $this->db->query($sql)->fetchOne();
				if ($row !== false) { // 取得できたらキャッシュに保存
					$this->cache->set(self::CACHE_KEY, $row);
				}
			}
		}
		$row !== false && $this->schedule = $row;
		return $row;
	}

	// メンテナンス期間中か
	public function inMaintenance(): bool {
		$schedule = $this->get();
		$now = \time();
		return !empty($schedule['start_at']) && !empty($schedule['end_at']) && $now >= $schedule['start_at'] && $now < $schedule['end_at'];
	}

}

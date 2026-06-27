<?php
/**
 * TmStore —— 腾讯会议同步的数据访问层(每用户配置 + 同步状态).
 * 仿 aiSearch Store: Model('全表名') 查询; initTables 经 getTables 差集 + sqlSplit + db()->execute.
 */
class TmStore {
	const T_CONFIG = 'plugin_caldav_tm_config';
	const T_STATE  = 'plugin_caldav_tm_state';
	const T_LOG    = 'plugin_caldav_tm_log';

	/** @var calDavPlugin */
	protected $plugin;
	protected static $tablesReady = false;

	public function __construct($plugin) {
		$this->plugin = $plugin;
	}

	// ---------------- 建表 ----------------

	public function initTables() {
		if (self::$tablesReady) { return true; }
		$tables = Model()->db()->getTables();
		$need = array(self::T_CONFIG, self::T_STATE, self::T_LOG);
		$missing = array_diff($need, is_array($tables) ? $tables : array());
		if (empty($missing)) { self::$tablesReady = true; return true; }

		$isSqlite = isset($GLOBALS['config']['database']['DB_TYPE'])
			&& stristr($GLOBALS['config']['database']['DB_TYPE'], 'sqlite');
		$file = __DIR__ . '/data/plugin_caldav_tm' . ($isSqlite ? '.sqlite' : '') . '.sql';
		if (!is_file($file)) { return false; }

		$sqlArr = sqlSplit(file_get_contents($file));
		foreach ($sqlArr as $sql) {
			$sql = trim($sql);
			if ($sql === '') { continue; }
			Model()->db()->execute($sql);
		}
		self::$tablesReady = true;
		return true;
	}

	// ---------------- 每用户配置 ----------------

	/** 取某用户配置(原始行, calPassEnc 为密文); 不存在返回 null */
	public function getConfig($userID) {
		$rows = Model(self::T_CONFIG)->where(array('userID' => $userID))->limit(1)->select();
		return (is_array($rows) && count($rows)) ? $rows[0] : null;
	}

	/** upsert 某用户配置 */
	public function saveConfig($userID, $data) {
		$data['userID'] = $userID;
		$data['updateTime'] = time();
		$exist = $this->getConfig($userID);
		if ($exist) {
			return Model(self::T_CONFIG)->where(array('id' => $exist['id']))->save($data);
		}
		$m = Model(self::T_CONFIG);
		if (method_exists($m, 'setDataAuto')) { $m->setDataAuto(false); }
		return $m->add($data);
	}

	/** 更新上次同步时间/结果 */
	public function touchSync($userID, $result) {
		$exist = $this->getConfig($userID);
		if (!$exist) { return false; }
		return Model(self::T_CONFIG)->where(array('id' => $exist['id']))
			->save(array('lastSync' => time(), 'lastResult' => mb_substr((string)$result, 0, 250)));
	}

	/** 所有已启用同步的用户配置(供 CLI) */
	public function enabledConfigs() {
		$rows = Model(self::T_CONFIG)->where(array('enabled' => 1))->select();
		return is_array($rows) ? $rows : array();
	}

	// ---------------- 同步状态 ----------------

	/** 某用户的活动状态记录(meetingKey => row) */
	public function activeState($userID) {
		$rows = Model(self::T_STATE)->where(array('userID' => $userID, 'status' => 'active'))->select();
		$map = array();
		if (is_array($rows)) {
			foreach ($rows as $r) { $map[$r['meetingKey']] = $r; }
		}
		return $map;
	}

	/** upsert 一条同步状态(按 userID + meetingKey) */
	public function saveState($userID, $meetingKey, $data) {
		$data['userID'] = $userID;
		$data['meetingKey'] = $meetingKey;
		$data['status'] = _get($data, 'status', 'active');
		$data['lastSync'] = time();
		$rows = Model(self::T_STATE)->where(array('userID' => $userID, 'meetingKey' => $meetingKey))->limit(1)->select();
		if (is_array($rows) && count($rows)) {
			return Model(self::T_STATE)->where(array('id' => $rows[0]['id']))->save($data);
		}
		$m = Model(self::T_STATE);
		if (method_exists($m, 'setDataAuto')) { $m->setDataAuto(false); }
		return $m->add($data);
	}

	/** 标记某会议为已删除 */
	public function markDeleted($userID, $meetingKey) {
		return Model(self::T_STATE)->where(array('userID' => $userID, 'meetingKey' => $meetingKey))
			->save(array('status' => 'deleted', 'lastSync' => time()));
	}

	/** 活动同步记录数 */
	public function activeCount($userID) {
		return intval(Model(self::T_STATE)->where(array('userID' => $userID, 'status' => 'active'))->count());
	}

	/** 清空某用户的全部同步状态(不动 KodBox 任务) */
	public function clearState($userID) {
		return Model(self::T_STATE)->where(array('userID' => $userID))->delete();
	}

	// ---------------- 同步历史 ----------------

	/** 追加一条同步历史(手动/定时均记); 并裁剪到每用户最近 ~30 条 */
	public function addLog($userID, $row) {
		$row['userID'] = $userID;
		$row['syncTime'] = time();
		$m = Model(self::T_LOG);
		if (method_exists($m, 'setDataAuto')) { $m->setDataAuto(false); }
		$m->add($row);
		// 裁剪: 仅保留最近 30 条
		$ids = Model(self::T_LOG)->field('id')->where(array('userID' => $userID))->order('id desc')->select();
		if (is_array($ids) && count($ids) > 30) {
			$old = array_slice($ids, 30);
			$del = array();
			foreach ($old as $r) { $del[] = $r['id']; }
			if ($del) { Model(self::T_LOG)->where(array('id' => array('in', $del)))->delete(); }
		}
	}

	/** 最近 N 条同步历史(新->旧) */
	public function recentLogs($userID, $limit = 10) {
		$rows = Model(self::T_LOG)->where(array('userID' => $userID))->order('id desc')->limit($limit)->select();
		return is_array($rows) ? $rows : array();
	}
}

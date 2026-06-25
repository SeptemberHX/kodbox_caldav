<?php
/**
 * KodProjectClient —— 取「项目/任务」数据并归一化.
 *
 * 设计来源(均经核实):
 *   - 原 Python 实现(legacy-python/infrastructure/repositories.py + domain/entities.py)
 *     通过 POST index.php (API_ROUTE=plugin/project/taskListSelf) 获取 {data:{task,project}}.
 *   - 本类以「当前已认证用户」身份, 用 kodbox 自带 url_request() 自调同一接口(见 webdav 的
 *     checkSupport 自调先例); accessToken 走 URL 参数自动绕过 CSRF(user/index initSession).
 *   - 完全不依赖 project 插件内部实现, 仅复用其 HTTP 数据契约.
 *
 * 归一化后的任务字段(供 IcsBuilder 使用):
 *   id,name,projectID,description,status,priority,
 *   timeFrom,timeTo,createTime,modifyTime(秒级时间戳, 可能为 null),
 *   hasSpecificTime(bool, metaInfo.timeMinute==='show'),
 *   taskCheck(bool, 是否已完成).
 */
class KodProjectClient {

	/** @var calDavPlugin */
	private $plugin;
	/** 单请求内缓存, 避免重复自调 */
	private $cache = null;

	public function __construct($plugin) {
		$this->plugin = $plugin;
	}

	/**
	 * 取归一化后的项目列表(含各自任务). 失败/为空返回空数组(不抛异常).
	 * @return array  [ ['id','name','description','createTime','modifyTime','tasks'=>[...]], ... ]
	 */
	public function getProjects() {
		if ($this->cache !== null) { return $this->cache; }
		$this->cache = array();

		$raw = $this->fetchRaw();
		if (!is_array($raw)) { return $this->cache; }

		$tasksData    = _get($raw, 'task', array());
		$projectsData = _get($raw, 'project', array());
		if (!is_array($tasksData))    { $tasksData = array(); }
		if (!is_array($projectsData)) { $projectsData = array(); }

		$projects = array();
		// 先建项目
		foreach ($projectsData as $pid => $pd) {
			$pid = (string)$pid;
			$projects[$pid] = array(
				'id'          => $pid,
				'name'        => (string)_get($pd, 'name', 'Project ' . $pid),
				'description' => (string)_get($pd, 'desc', ''),
				'createTime'  => $this->toInt(_get($pd, 'createTime')),
				'modifyTime'  => $this->toInt(_get($pd, 'modifyTime')),
				'tasks'       => array(),
			);
		}
		// 再挂任务
		foreach ($tasksData as $tid => $td) {
			$tid = (string)$tid;
			$pid = (string)_get($td, 'projectID', '');
			if ($pid === '') { continue; }
			// 看板分组(列), 非真实任务, 跳过
			if ((string)_get($td, 'isList', '') === '1') { continue; }
			if (!$this->shouldInclude($td)) { continue; }

			if (!isset($projects[$pid])) {
				// 数据不一致时建临时项目
				$projects[$pid] = array(
					'id' => $pid, 'name' => 'Project ' . $pid, 'description' => '',
					'createTime' => null, 'modifyTime' => null, 'tasks' => array(),
				);
			}
			$projects[$pid]['tasks'][] = $this->normalizeTask($tid, $td, $pid);
		}

		$this->cache = array_values($projects);
		return $this->cache;
	}

	/** 取单个项目(含任务); 不存在返回 null */
	public function getProject($projectID) {
		foreach ($this->getProjects() as $p) {
			if ((string)$p['id'] === (string)$projectID) { return $p; }
		}
		return null;
	}

	/** 取项目内单个任务; 不存在返回 null */
	public function getTask($projectID, $taskID) {
		$p = $this->getProject($projectID);
		if (!$p) { return null; }
		foreach ($p['tasks'] as $t) {
			if ((string)$t['id'] === (string)$taskID) { return $t; }
		}
		return null;
	}

	// ============================ 内部 ============================

	/** project 插件的任务接口路由(固定, 非用户可配) */
	const TASK_ROUTE = 'plugin/project/taskListSelf';

	/** 自调 project 接口(以当前用户 accessToken); 返回完整解码 {code,data,...} | null */
	private function postApiRaw($route, $post = array()) {
		if (!function_exists('url_request')) { return null; }
		$token = $this->plugin->accessToken();
		if (!$token) { return null; }
		$base = defined('APP_HOST') ? APP_HOST : '';
		$url  = $base . 'index.php?' . $route . '&accessToken=' . rawurlencode($token);
		$post['accessToken'] = $token;
		$res = url_request($url, 'POST', $post, false, false, true, 30);
		if (!is_array($res) || empty($res['status'])) {
			write_log('[calDav] api ' . $route . ' failed: HTTP ' . json_encode_force(_get($res, 'code', '')), 'calDav');
			return null;
		}
		$data = $res['data'];
		if (!is_array($data)) { $data = @json_decode((string)$data, true); }
		return is_array($data) ? $data : null;
	}

	/** taskListSelf -> data 部分(task/project); 失败返回 null */
	private function fetchRaw() {
		$data = $this->postApiRaw(self::TASK_ROUTE, array());
		if (!is_array($data) || !_get($data, 'code') || !isset($data['data'])) {
			write_log('[calDav] taskListSelf unexpected response', 'calDav');
			return null;
		}
		return $data['data'];
	}

	// ============================ 任务写入(供腾讯会议同步) ============================

	/**
	 * 新建任务. $fields: projectID,name,desc,pid,ownerUser,meta(array timeFrom/timeTo/timeMinute).
	 * 返回 taskID | null.
	 */
	public function createTask($fields) {
		$post = array(
			'projectID'  => (string)_get($fields, 'projectID', ''),
			'isList'     => '0',
			'name'       => (string)_get($fields, 'name', ''),
			'desc'       => (string)_get($fields, 'desc', ''),
			'pid'        => (string)_get($fields, 'pid', '0'),
			'ownerUser'  => (string)_get($fields, 'ownerUser', ''),
			'beforeTask' => '',
		);
		$meta = _get($fields, 'meta', array());
		if (is_array($meta) && !empty($meta)) { $post['meta'] = json_encode($meta); }

		$data = $this->postApiRaw('plugin/project/taskAdd', $post);
		if (!is_array($data) || !_get($data, 'code')) { return null; }
		$d = _get($data, 'data', null);
		if (is_array($d)) {
			$tid = _get($d, 'taskID', _get($d, 'id', ''));
			return $tid !== '' ? (string)$tid : null;
		}
		return null;
	}

	/** 更新任务(name/desc/meta). 返回 bool */
	public function updateTask($taskID, $fields) {
		$post = array(
			'taskID' => (string)$taskID,
			'name'   => (string)_get($fields, 'name', ''),
			'desc'   => (string)_get($fields, 'desc', ''),
		);
		$meta = _get($fields, 'meta', array());
		if (is_array($meta) && !empty($meta)) { $post['meta'] = json_encode($meta); }
		$data = $this->postApiRaw('plugin/project/taskEdit', $post);
		return is_array($data) && _get($data, 'code') ? true : false;
	}

	/** 删除任务. 返回 bool */
	public function removeTask($taskID) {
		$data = $this->postApiRaw('plugin/project/taskRemove', array('taskID' => (string)$taskID));
		return is_array($data) && _get($data, 'code') ? true : false;
	}

	/** 归一化单任务 */
	private function normalizeTask($taskID, $td, $projectID) {
		$meta = _get($td, 'metaInfo', array());
		if (!is_array($meta)) { $meta = array(); }

		$priority = (string)_get($meta, 'taskLevel', '');
		$validLevels = array('very-hight', 'hight', 'normal', 'low', 'very-low');
		if (!in_array($priority, $validLevels, true)) { $priority = ''; }

		return array(
			'id'              => (string)$taskID,
			'name'            => (string)_get($td, 'name', 'Untitled Task'),
			'projectID'       => (string)$projectID,
			'description'     => (string)_get($td, 'desc', ''),
			'status'          => (string)_get($td, 'status', ''),
			'priority'        => $priority,
			'timeFrom'        => $this->toInt(_get($meta, 'timeFrom')),
			'timeTo'          => $this->toInt(_get($meta, 'timeTo')),
			'createTime'      => $this->toInt(_get($td, 'createTime')),
			'modifyTime'      => $this->toInt(_get($td, 'modifyTime')),
			'hasSpecificTime' => ((string)_get($meta, 'timeMinute', '') === 'show'),
			'taskCheck'       => ((string)_get($meta, 'taskCheck', '') === '1'),
		);
	}

	/**
	 * 时间范围过滤(移植 repositories._should_include_task).
	 * 配置项为 0 时表示该维度不过滤.
	 */
	private function shouldInclude($td) {
		$now    = time();
		$past   = max(0, (int)$this->plugin->cfg('pastMonths', 6));
		$future = max(0, (int)$this->plugin->cfg('futureMonths', 6));
		$comp   = max(0, (int)$this->plugin->cfg('completedAgeMonths', 2));

		$pastBound   = $past   > 0 ? strtotime("-{$past} months", $now)   : 0;
		$futureBound = $future > 0 ? strtotime("+{$future} months", $now) : PHP_INT_MAX;

		$meta = _get($td, 'metaInfo', array());
		if (!is_array($meta)) { $meta = array(); }

		// 已完成且太旧 -> 排除
		if ($comp > 0 && (string)_get($meta, 'taskCheck', '') === '1') {
			$finish = $this->toInt(_get($meta, 'taskFinishTime'));
			if ($finish !== null) {
				$compBound = strtotime("-{$comp} months", $now);
				if ($finish < $compBound) { return false; }
			}
		}

		// 收集时间点
		$times = array();
		$tf = $this->toInt(_get($meta, 'timeFrom'));
		$tt = $this->toInt(_get($meta, 'timeTo'));
		if ($tf !== null) { $times[] = $tf; }
		if ($tt !== null) { $times[] = $tt; }
		if (empty($times)) {
			$ct = $this->toInt(_get($td, 'createTime'));
			$mt = $this->toInt(_get($td, 'modifyTime'));
			if ($ct !== null) { $times[] = $ct; }
			if ($mt !== null) { $times[] = $mt; }
		}

		if (!empty($times)) {
			foreach ($times as $t) {
				if ($t >= $pastBound && $t <= $futureBound) { return true; }
			}
			return false;
		}
		// 无任何时间信息 -> 保留
		return true;
	}

	/** 转 int 时间戳; 空/非数字返回 null */
	private function toInt($v) {
		if ($v === null || $v === '' || !is_numeric($v)) { return null; }
		$i = intval($v);
		return $i > 0 ? $i : null;
	}
}

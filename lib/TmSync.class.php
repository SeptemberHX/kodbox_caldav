<?php
/**
 * TmSync —— 腾讯会议 -> KodBox 任务 同步编排.
 * 移植 TencentMeeting_KodBox/src/sync_manager/manager.py(同步为任务的核心: 拉取→去重→建/改/删).
 *
 * 说明: 原工具的“重建被删任务”依赖列出 KodBox 全部任务来判断任务是否还在; 但 taskListSelf
 *       受状态/时间过滤, 不可靠, 易误判产生重复任务, 故此处暂不实现该步(更安全)。
 */
class TmSync {

	/** @var calDavPlugin */
	private $plugin;
	const DELETE_CHECK_SECONDS = 21600; // 6h

	public function __construct($plugin) {
		$this->plugin = $plugin;
	}

	/** 同步当前登录用户; $trigger=manual|cron; 返回统计数组 */
	public function syncCurrent($trigger = 'manual') {
		$userID = KodUser::id();
		$config = $this->plugin->store()->getConfig($userID);
		if (!$config) { return array('error' => '尚未配置腾讯会议同步'); }
		return $this->syncUser($userID, $config, $trigger);
	}

	/** 同步某用户; 每次运行(成功或失败)都写一条历史 */
	public function syncUser($userID, $config, $trigger = 'manual') {
		$stats = array('created' => 0, 'updated' => 0, 'skipped' => 0, 'deleted' => 0, 'total' => 0, 'error' => '');

		$server  = trim((string)_get($config, 'server', ''));
		$calUser = trim((string)_get($config, 'calUser', ''));
		$pass    = $this->plugin->decryptSecret(_get($config, 'calPassEnc', ''));
		if ($server === '' || $calUser === '' || $pass === '') { $stats['error'] = '腾讯 CalDAV 账号未配置完整'; return $this->finish($userID, $trigger, $stats); }

		$projectID = trim((string)_get($config, 'projectID', ''));
		if ($projectID === '' || $projectID === '0') { $stats['error'] = '未设置目标项目'; return $this->finish($userID, $trigger, $stats); }

		$daysAhead = max(0, (int)_get($config, 'daysAhead', 30));
		$daysBack  = max(0, (int)_get($config, 'daysBack', 0));
		$now = time();
		$start = $now - $daysBack * 86400;
		$end   = $now + $daysAhead * 86400;

		$fetcher = $this->plugin->loadLibNew('CalDavFetcher', array($this->plugin, $server, $calUser, $pass, _get($config, 'calPath', '')));
		$events = $fetcher->getEvents($start, $end);
		if (empty($events)) {
			$err = $fetcher->lastError();
			if ($err) { $stats['error'] = $err; return $this->finish($userID, $trigger, $stats); }
			// 无事件且无错误: 不做删除处理(避免一次抓空导致误删), 直接结束
			$this->plugin->store()->touchSync($userID, '0 事件');
			return $this->finish($userID, $trigger, $stats);
		}
		$stats['total'] = count($events);

		$store  = $this->plugin->store();
		$client = $this->plugin->client();
		$synced = $store->activeState($userID); // meetingKey => row

		$currentKeys = array();
		foreach ($events as $ev) {
			$key = $this->eventKey($ev);
			if ($key === '') { continue; }
			$currentKeys[$key] = true;
			$hash = $this->hash($ev);

			if (isset($synced[$key])) {
				if ((string)$synced[$key]['eventHash'] === $hash) { $stats['skipped']++; continue; }
				$fields = $this->convert($ev, $config, $userID);
				if ($client->updateTask($synced[$key]['taskID'], $fields)) {
					$this->recordState($userID, $key, $ev, $synced[$key]['taskID'], $hash);
					$stats['updated']++;
				}
			} else {
				$fields = $this->convert($ev, $config, $userID);
				$tid = $client->createTask($fields);
				if ($tid) {
					$this->recordState($userID, $key, $ev, $tid, $hash);
					$stats['created']++;
				}
			}
		}

		// 删除处理: 会议从日历消失
		if (intval(_get($config, 'autoDelete', 1)) === 1) {
			foreach ($synced as $key => $row) {
				if (isset($currentKeys[$key])) { continue; }
				if ($this->shouldDelete($row, $now)) {
					if ($client->removeTask($row['taskID'])) {
						$store->markDeleted($userID, $key);
						$stats['deleted']++;
					}
				}
			}
		}

		$result = sprintf('新建%d 更新%d 跳过%d 删除%d / 共%d',
			$stats['created'], $stats['updated'], $stats['skipped'], $stats['deleted'], $stats['total']);
		$store->touchSync($userID, $result);
		return $this->finish($userID, $trigger, $stats);
	}

	// ============================ 内部 ============================

	/** 写一条同步历史并返回 stats(所有退出路径统一经此) */
	private function finish($userID, $trigger, $stats) {
		try {
			$this->plugin->store()->addLog($userID, array(
				'triggerBy' => ($trigger === 'cron' ? 'cron' : 'manual'),
				'ok'        => empty($stats['error']) ? 1 : 0,
				'created'   => (int)_get($stats, 'created', 0),
				'updated'   => (int)_get($stats, 'updated', 0),
				'deleted'   => (int)_get($stats, 'deleted', 0),
				'total'     => (int)_get($stats, 'total', 0),
				'message'   => !empty($stats['error']) ? mb_substr((string)$stats['error'], 0, 250) : '',
			));
		} catch (Exception $e) {}
		return $stats;
	}

	private function eventKey($ev) {
		$mid = trim((string)_get($ev, 'meetingId', ''));
		return $mid !== '' ? $mid : trim((string)_get($ev, 'uid', ''));
	}

	private function hash($ev) {
		$s = (string)_get($ev, 'summary', '') . (string)_get($ev, 'description', '')
			. (string)_get($ev, 'start', '') . (string)_get($ev, 'end', '')
			. (string)_get($ev, 'location', '') . (string)_get($ev, 'status', '');
		return md5($s);
	}

	/** 事件 -> 任务字段(projectID/pid/name/desc/ownerUser/meta) */
	private function convert($ev, $config, $userID) {
		$tag = trim((string)_get($config, 'taskTag', ''));
		$title = ($tag !== '' ? '[' . $tag . '] ' : '') . _get($ev, 'summary', '无标题');

		$parts = array();
		$desc = trim((string)_get($ev, 'description', ''));
		if ($desc !== '') { $parts[] = $desc; }
		$loc = trim((string)_get($ev, 'location', ''));
		if ($loc !== '') { $parts[] = '地点: ' . $loc; }
		$mid = trim((string)_get($ev, 'meetingId', ''));
		if ($mid !== '') { $parts[] = '腾讯会议ID: ' . $mid; }
		if (intval(_get($config, 'includeLink', 1)) === 1) {
			$link = trim((string)_get($ev, 'link', ''));
			if ($link !== '') { $parts[] = '会议链接: ' . $link; }
		}
		$parts[] = '同步标识: ' . $this->eventKey($ev);
		$content = $this->formatContent(implode("\n", $parts));

		$meta = array();
		$st = intval(_get($ev, 'start', 0));
		$et = intval(_get($ev, 'end', 0));
		if ($st > 0) { $meta['timeFrom'] = (string)$st; }
		if ($et > 0) { $meta['timeTo'] = (string)$et; }
		if ($st > 0 || $et > 0) { $meta['timeMinute'] = 'show'; }

		return array(
			'projectID' => (string)_get($config, 'projectID', ''),
			'pid'       => (string)_get($config, 'parentTaskID', '0'),
			'name'      => $title,
			'desc'      => $content,
			'ownerUser' => (string)$userID,
			'meta'      => $meta,
		);
	}

	/** 文本 -> KodBox 任务 HTML 描述(换行 -> <br/>, URL -> 链接) */
	private function formatContent($text) {
		if ($text === '' || $text === null) { return ''; }
		$text = str_replace(array("\r\n", "\r"), "\n", $text);
		// 先做 HTML 转义(避免注入), 再把 URL 包成链接, 最后换行转 <br/>
		$text = htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
		$text = preg_replace_callback('#https?://[^\s<>"\']+#i', function ($m) {
			$u = rtrim($m[0], '.,;');
			return '<a href="' . $u . '" target="_blank">' . $u . '</a>';
		}, $text);
		$text = str_replace("\n", '<br/>', $text);
		return $text;
	}

	private function recordState($userID, $key, $ev, $taskID, $hash) {
		$this->plugin->store()->saveState($userID, $key, array(
			'eventUid'  => (string)_get($ev, 'uid', ''),
			'taskID'    => (string)$taskID,
			'eventHash' => $hash,
			'startTime' => intval(_get($ev, 'start', 0)),
			'endTime'   => intval(_get($ev, 'end', 0)),
			'status'    => 'active',
		));
	}

	/** 判断会议从日历消失时是否删任务(移植 _should_delete_task) */
	private function shouldDelete($row, $now) {
		$end   = intval(_get($row, 'endTime', 0));
		$start = intval(_get($row, 'startTime', 0));
		$last  = intval(_get($row, 'lastSync', 0));
		if ($end > 0 && $now > $end) { return false; }                 // 已自然结束 -> 保留
		if ($start > 0 && $now < $start) { return true; }              // 未开始却消失 -> 取消, 删
		if ($last > 0 && ($now - $last) < self::DELETE_CHECK_SECONDS) { return true; } // 近期同步过却消失 -> 删
		return false;
	}
}

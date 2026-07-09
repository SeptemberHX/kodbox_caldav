<?php
/**
 * IcsBuilder —— 由归一化任务生成 iCalendar(RFC5545) 文本.
 *
 * 移植自 legacy-python/infrastructure/repositories.py::CalendarRepository, 行为对齐:
 *   - 全天事件用 VALUE=DATE 且 DTEND = 结束日次日(RFC5545);
 *   - 定时事件以 UTC(Z) 输出绝对时间(等价且免 VTIMEZONE);
 *   - 全天事件的「哪一天」与提醒的「9:00」按插件配置时区计算;
 *   - 优先级 -> PRIORITY 及多档 VALARM(高优先级 AUDIO+多次);
 *   - 描述 HTML -> 纯文本;
 *   - UID = kodbox-task-<id>@kodbox.local.
 */
class IcsBuilder {

	/** @var calDavPlugin */
	private $plugin;
	private $tz;       // DateTimeZone
	private $nowStamp; // 'Ymd\THis\Z'

	public function __construct($plugin) {
		$this->plugin = $plugin;
		$tzName = trim((string)$plugin->cfg('timezone', 'Asia/Shanghai'));
		try { $this->tz = new DateTimeZone($tzName ?: 'Asia/Shanghai'); }
		catch (Exception $e) { $this->tz = new DateTimeZone('Asia/Shanghai'); }
		$this->nowStamp = gmdate('Ymd\THis\Z');
	}

	// ============================ 对外 ============================

	/** 整个项目日历 */
	public function buildProjectCalendar($project) {
		$name = $this->calName($project);
		$lines = $this->header($name, _get($project, 'description', ''), _get($project, 'id', ''));
		foreach (_get($project, 'tasks', array()) as $task) {
			$lines = array_merge($lines, $this->eventLines($task));
		}
		$lines[] = 'END:VCALENDAR';
		return $this->assemble($lines);
	}

	/** 单个任务日历(GET *.ics) */
	public function buildTaskCalendar($task, $project) {
		$name = $this->calName($project) . ' - ' . _get($task, 'name', '');
		$lines = $this->header($name, '', _get($project, 'id', ''));
		$lines = array_merge($lines, $this->eventLines($task));
		$lines[] = 'END:VCALENDAR';
		return $this->assemble($lines);
	}

	/** 合并全部项目 */
	public function buildCombined($projects) {
		$lines = $this->header('All KodBox Projects', 'Combined calendar from all KodBox projects', '');
		foreach ($projects as $project) {
			foreach (_get($project, 'tasks', array()) as $task) {
				$lines = array_merge($lines, $this->eventLines($task));
			}
		}
		$lines[] = 'END:VCALENDAR';
		return $this->assemble($lines);
	}

	// ============================ 组装 ============================

	private function calName($project) {
		return $this->plugin->calName($project);
	}

	private function header($name, $desc, $projectID) {
		$lines = array(
			'BEGIN:VCALENDAR',
			'VERSION:2.0',
			'PRODID:-//KodBox CalDAV Plugin//calDav//EN',
			'CALSCALE:GREGORIAN',
			'METHOD:PUBLISH',
			'X-WR-CALNAME:' . $this->esc($name),
		);
		if ($desc !== '' && $desc !== null) {
			$lines[] = 'X-WR-CALDESC:' . $this->esc($desc);
		}
		if ($projectID !== '' && $projectID !== null) {
			$color = $this->plugin->colorFor($projectID);
			if ($color) {
				$lines[] = 'X-APPLE-CALENDAR-COLOR:' . $color;
				$lines[] = 'X-WR-CALNAME-COLOR:' . $color;
			}
		}
		return $lines;
	}

	/**
	 * 产出某任务的 VEVENT 行(含 VALARM). 也可单独取出做 calendar-data.
	 */
	public function eventLines($task) {
		$start = _get($task, 'timeFrom', null);
		$end   = _get($task, 'timeTo', null);
		if ($start === null && $end === null && _get($task, 'createTime', null) !== null) {
			$start = $task['createTime'];
		}
		$hasSpecific = (bool)_get($task, 'hasSpecificTime', false);
		$priority = (string)_get($task, 'priority', '');

		$out = array();
		$out[] = 'BEGIN:VEVENT';
		$out[] = 'UID:kodbox-task-' . _get($task, 'id', '') . '@kodbox.local';
		$out[] = 'SUMMARY:' . $this->esc(_get($task, 'name', 'Untitled Task'));

		// PRIORITY
		$out[] = 'PRIORITY:' . $this->priorityNum($priority);

		// DESCRIPTION
		$desc = $this->htmlToText((string)_get($task, 'description', ''));
		if ($desc !== '') { $out[] = 'DESCRIPTION:' . $this->esc($desc); }

		// 时间
		$isAllDay = (($start !== null && $end === null) ||
		             ($end !== null && $start === null) ||
		             ($start !== null && $end !== null && !$hasSpecific));

		if ($isAllDay) {
			if ($start !== null && $end !== null && !$hasSpecific) {
				// 多日全天: DTEND = 结束日次日
				$out[] = 'DTSTART;VALUE=DATE:' . $this->dateInTz($start);
				$out[] = 'DTEND;VALUE=DATE:'   . $this->dateInTz($end, '+1 day');
			} else {
				$d = ($start !== null) ? $start : $end;
				$out[] = 'DTSTART;VALUE=DATE:' . $this->dateInTz($d);
				$out[] = 'DTEND;VALUE=DATE:'   . $this->dateInTz($d, '+1 day');
			}
			$out[] = 'TRANSP:TRANSPARENT';
			$out[] = 'CLASS:PUBLIC';
			$out[] = 'STATUS:CONFIRMED';
			$out[] = 'SEQUENCE:0';
		} elseif ($start !== null && $end !== null) {
			// 定时事件(UTC)
			$out[] = 'DTSTART:' . gmdate('Ymd\THis\Z', $start);
			$out[] = 'DTEND:'   . gmdate('Ymd\THis\Z', $end);
			$out[] = 'TRANSP:OPAQUE';
			$out[] = 'CLASS:PUBLIC';
			$out[] = 'STATUS:CONFIRMED';
			$out[] = 'SEQUENCE:0';
		}

		// 时间戳
		if (_get($task, 'createTime', null) !== null) {
			$out[] = 'CREATED:' . gmdate('Ymd\THis\Z', $task['createTime']);
		}
		if (_get($task, 'modifyTime', null) !== null) {
			$out[] = 'LAST-MODIFIED:' . gmdate('Ymd\THis\Z', $task['modifyTime']);
		}
		$out[] = 'DTSTAMP:' . $this->nowStamp;

		// 提醒
		$out = array_merge($out, $this->alarmLines($task, $start, $end, $isAllDay, $priority));

		$out[] = 'END:VEVENT';
		return $out;
	}

	// ============================ 提醒(VALARM) ============================

	private function alarmLines($task, $start, $end, $isAllDay, $priority) {
		$minutes = $this->reminderMinutes($priority);
		$isAudio = in_array($priority, array('very-hight', 'hight'), true);
		$action  = $isAudio ? 'AUDIO' : 'DISPLAY';
		$lines = array();

		$timed = (!$isAllDay && $start !== null && $end !== null);
		if ($timed) {
			foreach ($minutes as $m) {
				$lines[] = 'BEGIN:VALARM';
				$lines[] = 'ACTION:' . $action;
				$lines[] = 'TRIGGER:' . ($m == 0 ? '-PT0M' : '-PT' . intval($m) . 'M');
				if ($action === 'DISPLAY') { $lines[] = 'DESCRIPTION:' . $this->esc(_get($task, 'name', 'Reminder')); }
				$lines[] = 'END:VALARM';
			}
			return $lines;
		}

		// 全天/仅日期: 在事件日(或之前)的 9:00(配置时区)绝对触发
		$base = ($start !== null) ? $start : $end;
		if ($base === null) { return $lines; }
		$eventDate = $this->dateObjInTz($base); // DateTime at 00:00 local of event day

		foreach ($minutes as $m) {
			$trigger = clone $eventDate;
			$trigger->setTime(9, 0, 0);
			if ($m > 0) {
				$daysBefore = intval($m / 1440);
				$remain     = $m % 1440;
				if ($daysBefore > 0) {
					$trigger->modify('-' . $daysBefore . ' day');
				} else {
					$trigger->modify('-' . $remain . ' minute');
				}
			}
			$lines[] = 'BEGIN:VALARM';
			$lines[] = 'ACTION:' . $action;
			$lines[] = 'TRIGGER;VALUE=DATE-TIME:' . $trigger->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z');
			if ($action === 'DISPLAY') { $lines[] = 'DESCRIPTION:' . $this->esc(_get($task, 'name', 'Reminder')); }
			$lines[] = 'END:VALARM';
		}
		return $lines;
	}

	private function reminderMinutes($priority) {
		if ($priority === 'very-hight' || $priority === 'hight') { return array(0, 15, 60, 1440); }
		if ($priority === 'normal') { return array(15, 60); }
		if ($priority === 'low' || $priority === 'very-low') { return array(60); }
		return array(15); // 未设置优先级
	}

	private function priorityNum($priority) {
		if ($priority === 'very-hight' || $priority === 'hight') { return 1; }
		if ($priority === 'low' || $priority === 'very-low') { return 9; }
		return 5; // normal / 未设置
	}

	// ============================ 时间/时区辅助 ============================

	/** ts -> 配置时区当天 00:00 的 DateTime */
	private function dateObjInTz($ts) {
		$dt = new DateTime('@' . intval($ts));   // UTC
		$dt->setTimezone($this->tz);
		$dt->setTime(0, 0, 0);
		return $dt;
	}

	/** ts -> 配置时区下的 YYYYMMDD(可加偏移如 '+1 day') */
	private function dateInTz($ts, $modify = '') {
		$dt = $this->dateObjInTz($ts);
		if ($modify !== '') { $dt->modify($modify); }
		return $dt->format('Ymd');
	}

	// ============================ 文本辅助 ============================

	/** RFC5545 TEXT 转义: \ ; , 与换行 */
	private function esc($s) {
		$s = (string)$s;
		$s = str_replace('\\', '\\\\', $s);
		$s = str_replace(array("\r\n", "\r", "\n"), '\\n', $s);
		$s = str_replace(';', '\\;', $s);
		$s = str_replace(',', '\\,', $s);
		return $s;
	}

	/** HTML 片段 -> 纯文本(移植 _html_to_text) */
	private function htmlToText($html) {
		if ($html === '' || $html === null) { return ''; }
		$text = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$text = preg_replace('/<br\s*\/?>/i', "\n", $text);
		$text = preg_replace('/<p[^>]*>/i', "\n\n", $text);
		$text = preg_replace('/<\/p>/i', '', $text);
		$text = preg_replace('/<div[^>]*>/i', "\n", $text);
		$text = preg_replace('/<\/div>/i', '', $text);
		$text = preg_replace('/<a[^>]*href=["\']([^"\']*)["\'][^>]*>(.*?)<\/a>/i', '$2 ($1)', $text);
		$text = preg_replace('/<[^>]+>/', '', $text);
		$text = preg_replace('/\n{3,}/', "\n\n", $text);
		$lines = explode("\n", $text);
		foreach ($lines as &$l) { $l = trim($l); }
		unset($l);
		return trim(implode("\n", $lines));
	}

	/** 折行(RFC5545: ≤75 字节; 续行以空格起始) + CRLF, 末尾 CRLF */
	private function assemble($lines) {
		$out = array();
		foreach ($lines as $line) { $out[] = $this->fold($line); }
		return implode("\r\n", $out) . "\r\n";
	}

	private function fold($line) {
		$line = (string)$line;
		$n = strlen($line);
		if ($n <= 75) { return $line; }
		$res = '';
		$cur = 0;
		$i = 0;
		while ($i < $n) {
			$o = ord($line[$i]);
			$clen = 1;
			if ($o >= 240) { $clen = 4; } elseif ($o >= 224) { $clen = 3; } elseif ($o >= 192) { $clen = 2; }
			$ch = substr($line, $i, $clen);
			$i += $clen;
			$cb = strlen($ch);
			if ($cur > 0 && $cur + $cb > 75) {
				$res .= "\r\n ";   // 续行前导空格(计 1 字节)
				$cur = 1;
			}
			$res .= $ch;
			$cur += $cb;
		}
		return $res;
	}
}

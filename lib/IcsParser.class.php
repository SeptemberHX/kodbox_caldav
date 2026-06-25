<?php
/**
 * IcsParser —— 解析 iCalendar 文本(VCALENDAR/VEVENT) -> 事件数组.
 * 是 IcsBuilder 的逆过程; 用于从腾讯会议 CalDAV 抓回的 calendar-data 中提取会议事件.
 *
 * 处理: 续行展开、属性/参数解析、DTSTART/DTEND(DATE / DATE-TIME / TZID / Z / 浮动)、
 *       TEXT 反转义、从描述提取腾讯会议ID与会议链接。
 *
 * 每个事件返回:
 *   summary, description, location, uid, status,
 *   start(int ts|null), end(int ts|null), allDay(bool), meetingId, link
 */
class IcsParser {

	/** @var calDavPlugin */
	private $plugin;
	private $tz;

	public function __construct($plugin = null) {
		$this->plugin = $plugin;
		$tzName = 'Asia/Shanghai';
		if ($plugin && method_exists($plugin, 'cfg')) {
			$tzName = trim((string)$plugin->cfg('timezone', 'Asia/Shanghai')) ?: 'Asia/Shanghai';
		}
		try { $this->tz = new DateTimeZone($tzName); }
		catch (Exception $e) { $this->tz = new DateTimeZone('Asia/Shanghai'); }
	}

	/** 解析一段(可能含多个 VEVENT 的) iCalendar 文本, 返回事件数组 */
	public function parse($icsText) {
		$events = array();
		if (!is_string($icsText) || trim($icsText) === '') { return $events; }
		$lines = $this->unfold($icsText);

		$inEvent = false;
		$cur = array();
		foreach ($lines as $line) {
			$upper = strtoupper(trim($line));
			if ($upper === 'BEGIN:VEVENT') { $inEvent = true; $cur = array(); continue; }
			if ($upper === 'END:VEVENT') {
				if ($inEvent) { $ev = $this->buildEvent($cur); if ($ev) { $events[] = $ev; } }
				$inEvent = false; $cur = array();
				continue;
			}
			if (!$inEvent) { continue; }
			$p = $this->parseLine($line);
			if ($p === null) { continue; }
			// 同名属性保留首个(VEVENT 内一般唯一)
			if (!isset($cur[$p['name']])) { $cur[$p['name']] = $p; }
		}
		return $events;
	}

	// ============================ 内部 ============================

	/** RFC5545 续行展开: 以空格/制表符开头的行接到上一行 */
	private function unfold($text) {
		$text = str_replace("\r\n", "\n", $text);
		$text = str_replace("\r", "\n", $text);
		$raw = explode("\n", $text);
		$out = array();
		foreach ($raw as $line) {
			if ($line === '') { continue; }
			$c = substr($line, 0, 1);
			if (($c === ' ' || $c === "\t") && !empty($out)) {
				$out[count($out) - 1] .= substr($line, 1);
			} else {
				$out[] = $line;
			}
		}
		return $out;
	}

	/** 解析一行属性: NAME;PARAM=val;..:VALUE -> {name, params, value} */
	private function parseLine($line) {
		// 找到第一个不在引号内的冒号
		$colon = -1; $inQuote = false; $n = strlen($line);
		for ($i = 0; $i < $n; $i++) {
			$ch = $line[$i];
			if ($ch === '"') { $inQuote = !$inQuote; }
			elseif ($ch === ':' && !$inQuote) { $colon = $i; break; }
		}
		if ($colon < 0) { return null; }
		$head = substr($line, 0, $colon);
		$value = substr($line, $colon + 1);

		$parts = explode(';', $head);
		$name = strtoupper(trim(array_shift($parts)));
		$params = array();
		foreach ($parts as $pp) {
			$eq = strpos($pp, '=');
			if ($eq === false) { continue; }
			$k = strtoupper(trim(substr($pp, 0, $eq)));
			$v = trim(substr($pp, $eq + 1));
			$v = trim($v, '"');
			$params[$k] = $v;
		}
		return array('name' => $name, 'params' => $params, 'value' => $value);
	}

	private function buildEvent($props) {
		if (empty($props['SUMMARY']) && empty($props['DTSTART'])) { return null; }

		$summary     = $this->unescapeText($this->val($props, 'SUMMARY'));
		$description = $this->unescapeText($this->val($props, 'DESCRIPTION'));
		$location    = $this->unescapeText($this->val($props, 'LOCATION'));
		$uid         = $this->val($props, 'UID');
		$status      = strtoupper($this->val($props, 'STATUS'));

		$startInfo = isset($props['DTSTART']) ? $this->parseDateTime($props['DTSTART']) : array('ts' => null, 'allDay' => false);
		$endInfo   = isset($props['DTEND'])   ? $this->parseDateTime($props['DTEND'])   : array('ts' => null, 'allDay' => false);

		$start = $startInfo['ts'];
		$end   = $endInfo['ts'];
		$allDay = $startInfo['allDay'] || $endInfo['allDay'];

		// 无 DTEND 但有 DURATION
		if ($end === null && $start !== null && isset($props['DURATION'])) {
			$dur = $this->parseDuration($props['DURATION']['value']);
			if ($dur !== null) { $end = $start + $dur; }
		}

		$meetingId = $this->extractMeetingId($description . "\n" . $summary . "\n" . $location);
		$link      = $this->extractLink($description . "\n" . $location);

		return array(
			'summary'     => $summary !== '' ? $summary : '无标题',
			'description' => $description,
			'location'    => $location,
			'uid'         => $uid,
			'status'      => $status,
			'start'       => $start,
			'end'         => $end,
			'allDay'      => $allDay,
			'meetingId'   => $meetingId,
			'link'        => $link,
		);
	}

	private function val($props, $name) {
		return isset($props[$name]) ? (string)$props[$name]['value'] : '';
	}

	/**
	 * 解析 DTSTART/DTEND -> array(ts, allDay).
	 * 支持: VALUE=DATE(YYYYMMDD), DATE-TIME 带 Z(UTC), 带 TZID, 浮动(按插件时区).
	 */
	private function parseDateTime($prop) {
		$value = trim($prop['value']);
		$params = $prop['params'];
		if ($value === '') { return array('ts' => null, 'allDay' => false); }

		// 纯日期(全天)
		$isDate = (isset($params['VALUE']) && strtoupper($params['VALUE']) === 'DATE')
			|| (strlen($value) === 8 && ctype_digit($value));
		if ($isDate && preg_match('/^(\d{4})(\d{2})(\d{2})$/', $value, $m)) {
			try {
				$dt = new DateTime($m[1] . '-' . $m[2] . '-' . $m[3] . ' 00:00:00', $this->tz);
				return array('ts' => $dt->getTimestamp(), 'allDay' => true);
			} catch (Exception $e) { return array('ts' => null, 'allDay' => true); }
		}

		// DATE-TIME: 20260625T100000 (可带 Z)
		if (preg_match('/^(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})(\d{2})(Z?)$/', $value, $m)) {
			$y=$m[1];$mo=$m[2];$d=$m[3];$h=$m[4];$mi=$m[5];$s=$m[6];$z=$m[7];
			try {
				if ($z === 'Z') {
					$tz = new DateTimeZone('UTC');
				} elseif (isset($params['TZID']) && $params['TZID'] !== '') {
					try { $tz = new DateTimeZone($params['TZID']); }
					catch (Exception $e) { $tz = $this->tz; } // 未知 TZID 退回插件时区
				} else {
					$tz = $this->tz; // 浮动时间按插件时区
				}
				$dt = new DateTime("$y-$mo-$d $h:$mi:$s", $tz);
				return array('ts' => $dt->getTimestamp(), 'allDay' => false);
			} catch (Exception $e) { return array('ts' => null, 'allDay' => false); }
		}

		// 兜底: 交给 strtotime
		$ts = strtotime($value);
		return array('ts' => $ts ? $ts : null, 'allDay' => false);
	}

	/** ISO8601 duration(PT1H30M / P1D 等) -> 秒 */
	private function parseDuration($dur) {
		$dur = trim((string)$dur);
		if (!preg_match('/^([+-]?)P(?:(\d+)W)?(?:(\d+)D)?(?:T(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?)?$/', $dur, $m)) {
			return null;
		}
		$sign = ($m[1] === '-') ? -1 : 1;
		$weeks = (int)_get($m, 2, 0); $days = (int)_get($m, 3, 0);
		$h = (int)_get($m, 4, 0); $min = (int)_get($m, 5, 0); $s = (int)_get($m, 6, 0);
		$total = $weeks * 604800 + $days * 86400 + $h * 3600 + $min * 60 + $s;
		return $sign * $total;
	}

	/** TEXT 反转义: \\n -> 换行, \\, \; \, */
	private function unescapeText($s) {
		$s = (string)$s;
		$s = str_replace(array('\\n', '\\N'), "\n", $s);
		$s = str_replace(array('\\,', '\\;'), array(',', ';'), $s);
		$s = str_replace('\\\\', '\\', $s);
		return $s;
	}

	/** 从文本提取腾讯会议ID */
	private function extractMeetingId($text) {
		$patterns = array(
			'/#腾讯会议[：:]\s*(\d+)/u',
			'/腾讯会议[：:]\s*(\d+)/u',
			'/会议号[：:]\s*(\d+)/u',
			'/会议ID[：:]\s*(\d+)/u',
		);
		foreach ($patterns as $p) {
			if (preg_match($p, $text, $m)) { return $m[1]; }
		}
		return '';
	}

	/** 从文本提取会议链接 */
	private function extractLink($text) {
		if (preg_match('#https?://meeting\.tencent\.com/[^\s<>"\']+#i', $text, $m)) { return rtrim($m[0], '.,;'); }
		if (preg_match('#https?://[^\s<>"\']*meeting[^\s<>"\']*#i', $text, $m)) { return rtrim($m[0], '.,;'); }
		return '';
	}
}

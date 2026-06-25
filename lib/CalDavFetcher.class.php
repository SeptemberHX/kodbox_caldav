<?php
/**
 * CalDavFetcher —— 极简 CalDAV 客户端(作为客户端去拉别人的日历, 如腾讯会议).
 *
 * 移植自 TencentMeeting_KodBox/src/caldav_client/client.py:
 *   - 路径探测 + principal -> calendar-home-set -> 日历集合 发现;
 *   - REPORT calendar-query(VEVENT + time-range) 取 calendar-data;
 *   - 用 IcsParser 解析事件.
 *
 * 注: kodbox 的 url_request 不支持 PROPFIND/REPORT(自定义方法落到 default 分支), 故用原生 curl + Basic.
 * 响应 XML 用 local-name() 解析, 不依赖命名空间前缀.
 */
class CalDavFetcher {

	/** @var calDavPlugin */
	private $plugin;
	private $server;
	private $username;
	private $password;
	private $path;
	private $lastError = '';

	public function __construct($plugin, $server, $username, $password, $path = '') {
		$this->plugin = $plugin;
		$this->server = $this->normalizeServer($server);
		$this->username = $username;
		$this->password = $password;
		$this->path = trim((string)$path);
	}

	public function lastError() { return $this->lastError; }

	/** 测试连通: 发现日历集合, 返回 array(ok, calendars, error) */
	public function test() {
		$cal = $this->discoverCalendar();
		if (!$cal) { return array('ok' => false, 'error' => $this->lastError ?: 'no calendar found'); }
		return array('ok' => true, 'calendar' => $cal);
	}

	/**
	 * 取时间范围内的事件(经 IcsParser 解析).
	 * @return array events | 失败返回空数组(lastError 有错误信息)
	 */
	public function getEvents($startTs, $endTs) {
		$calUrl = $this->discoverCalendar();
		if (!$calUrl) { return array(); }

		$start = gmdate('Ymd\THis\Z', $startTs);
		$end   = gmdate('Ymd\THis\Z', $endTs);
		$body = '<?xml version="1.0" encoding="utf-8" ?>'
			. '<c:calendar-query xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav">'
			. '<d:prop><d:getetag/><c:calendar-data/></d:prop>'
			. '<c:filter><c:comp-filter name="VCALENDAR"><c:comp-filter name="VEVENT">'
			. '<c:time-range start="' . $start . '" end="' . $end . '"/>'
			. '</c:comp-filter></c:comp-filter></c:filter>'
			. '</c:calendar-query>';

		$res = $this->request('REPORT', $calUrl, $body, 1);
		if (!$res || $res['code'] < 200 || $res['code'] >= 300) {
			$this->lastError = 'REPORT failed: HTTP ' . ($res ? $res['code'] : 0);
			return array();
		}

		$datas = $this->extractCalendarData($res['body']);
		$parser = $this->plugin->loadLib('IcsParser');
		$events = array();
		foreach ($datas as $ics) {
			foreach ($parser->parse($ics) as $ev) { $events[] = $ev; }
		}
		return $events;
	}

	// ============================ 发现 ============================

	/** 发现一个日历集合 URL(缓存于本实例) */
	private function discoverCalendar() {
		static $cache = null;
		if ($cache !== null) { return $cache ?: null; }

		$bases = $this->candidateBases();
		foreach ($bases as $base) {
			$cal = $this->discoverFrom($base);
			if ($cal) { $cache = $cal; return $cal; }
		}
		$cache = false;
		if (!$this->lastError) { $this->lastError = 'calendar discovery failed'; }
		return null;
	}

	private function candidateBases() {
		if ($this->path !== '') {
			$p = $this->path;
			if (stripos($p, 'http') !== 0) { $p = 'https://' . $this->server . '/' . ltrim($p, '/'); }
			return array($p);
		}
		$s = $this->server;
		return array(
			"https://$s/caldav/",
			"https://$s/dav/",
			"https://$s/calendar/dav/",
			"https://$s/remote.php/dav/",
			"https://$s/",
			"https://$s/caldav/" . rawurlencode($this->username) . "/",
		);
	}

	/** 从一个 base URL 发现日历集合 */
	private function discoverFrom($base) {
		// 1) PROPFIND Depth:0 取 principal / calendar-home-set
		$body = '<?xml version="1.0" encoding="utf-8" ?>'
			. '<d:propfind xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav"><d:prop>'
			. '<d:current-user-principal/><c:calendar-home-set/><d:resourcetype/>'
			. '</d:prop></d:propfind>';
		$res = $this->request('PROPFIND', $base, $body, 0);
		if (!$res || $res['code'] < 200 || $res['code'] >= 400) {
			$this->lastError = 'PROPFIND ' . $base . ' -> HTTP ' . ($res ? $res['code'] : 0);
			return null;
		}

		// 若 base 本身就是日历集合
		if ($this->bodyHasCalendarResourcetype($res['body'])) { return $base; }

		// calendar-home-set
		$home = $this->firstHref($res['body'], 'calendar-home-set');
		if (!$home) {
			$principal = $this->firstHref($res['body'], 'current-user-principal');
			if ($principal) {
				$purl = $this->resolve($base, $principal);
				$pres = $this->request('PROPFIND', $purl, $body, 0);
				if ($pres && $pres['code'] >= 200 && $pres['code'] < 400) {
					$home = $this->firstHref($pres['body'], 'calendar-home-set');
					if ($home) { $home = $this->resolve($purl, $home); }
				}
			}
		} else {
			$home = $this->resolve($base, $home);
		}
		if (!$home) { return null; }

		// 2) PROPFIND Depth:1 在 home 下找日历集合
		$listBody = '<?xml version="1.0" encoding="utf-8" ?>'
			. '<d:propfind xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav"><d:prop>'
			. '<d:resourcetype/><d:displayname/></d:prop></d:propfind>';
		$hres = $this->request('PROPFIND', $home, $listBody, 1);
		if (!$hres || $hres['code'] < 200 || $hres['code'] >= 400) { return null; }

		$cal = $this->firstCalendarHref($hres['body']);
		if ($cal) { return $this->resolve($home, $cal); }
		return null;
	}

	// ============================ XML 解析(prefix 无关) ============================

	private function dom($xml) {
		if (!is_string($xml) || trim($xml) === '') { return null; }
		$prev = libxml_use_internal_errors(true);
		$doc = new DOMDocument();
		$ok = $doc->loadXML($xml);
		libxml_use_internal_errors($prev);
		return $ok ? $doc : null;
	}

	/** body 根/响应中是否含 caldav:calendar 资源类型 */
	private function bodyHasCalendarResourcetype($xml) {
		$doc = $this->dom($xml);
		if (!$doc) { return false; }
		$xp = new DOMXPath($doc);
		$nodes = $xp->query("//*[local-name()='resourcetype']/*[local-name()='calendar']");
		return $nodes && $nodes->length > 0;
	}

	/** 取某属性(local-name)下的第一个 href 文本 */
	private function firstHref($xml, $propLocalName) {
		$doc = $this->dom($xml);
		if (!$doc) { return ''; }
		$xp = new DOMXPath($doc);
		$nodes = $xp->query("//*[local-name()='$propLocalName']/*[local-name()='href']");
		if ($nodes && $nodes->length > 0) { return trim($nodes->item(0)->textContent); }
		return '';
	}

	/** 在 multistatus 中找第一个 resourcetype 含 calendar 的 response 的 href */
	private function firstCalendarHref($xml) {
		$doc = $this->dom($xml);
		if (!$doc) { return ''; }
		$xp = new DOMXPath($doc);
		$responses = $xp->query("//*[local-name()='response']");
		if (!$responses) { return ''; }
		foreach ($responses as $resp) {
			$cal = $xp->query(".//*[local-name()='resourcetype']/*[local-name()='calendar']", $resp);
			if ($cal && $cal->length > 0) {
				$href = $xp->query(".//*[local-name()='href']", $resp);
				if ($href && $href->length > 0) { return trim($href->item(0)->textContent); }
			}
		}
		return '';
	}

	/** 取所有 calendar-data 文本(REPORT 返回) */
	private function extractCalendarData($xml) {
		$doc = $this->dom($xml);
		if (!$doc) { return array(); }
		$xp = new DOMXPath($doc);
		$nodes = $xp->query("//*[local-name()='calendar-data']");
		$out = array();
		if ($nodes) {
			foreach ($nodes as $n) {
				$t = $n->textContent;
				if (trim($t) !== '') { $out[] = $t; }
			}
		}
		return $out;
	}

	// ============================ HTTP(原生 curl) ============================

	/** 发起一次 CalDAV 请求; 返回 array(code, body) | null */
	private function request($method, $url, $body, $depth) {
		if (!function_exists('curl_init')) { $this->lastError = 'curl not available'; return null; }
		$ch = curl_init();
		$headers = array(
			'Content-Type: application/xml; charset=utf-8',
			'Depth: ' . intval($depth),
		);
		curl_setopt_array($ch, array(
			CURLOPT_URL            => $url,
			CURLOPT_CUSTOMREQUEST  => $method,
			CURLOPT_POSTFIELDS     => $body,
			CURLOPT_HTTPHEADER     => $headers,
			CURLOPT_HTTPAUTH       => CURLAUTH_BASIC,
			CURLOPT_USERPWD        => $this->username . ':' . $this->password,
			CURLOPT_RETURNTRANSFER => 1,
			CURLOPT_FOLLOWLOCATION => 1,
			CURLOPT_MAXREDIRS      => 5,
			CURLOPT_SSL_VERIFYPEER => 0,
			CURLOPT_SSL_VERIFYHOST => 0,
			CURLOPT_CONNECTTIMEOUT => 15,
			CURLOPT_TIMEOUT        => 60,
			CURLOPT_USERAGENT      => 'KodBox-calDav/1.0',
		));
		$resp = curl_exec($ch);
		$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
		if ($resp === false) {
			$this->lastError = 'curl error: ' . curl_error($ch);
			curl_close($ch);
			return null;
		}
		curl_close($ch);
		return array('code' => intval($code), 'body' => $resp);
	}

	// ============================ 工具 ============================

	private function normalizeServer($server) {
		$server = trim((string)$server);
		$server = preg_replace('#^https?://#i', '', $server);
		$server = rtrim($server, '/');
		return $server;
	}

	/** 将 href(可能是绝对路径或完整 URL) 解析为完整 URL */
	private function resolve($baseUrl, $href) {
		$href = trim($href);
		if ($href === '') { return ''; }
		if (preg_match('#^https?://#i', $href)) { return $href; }
		$parts = parse_url($baseUrl);
		if (!$parts || empty($parts['scheme']) || empty($parts['host'])) { return $href; }
		$origin = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
		if (substr($href, 0, 1) === '/') { return $origin . $href; }
		// 相对路径: 拼到 base 的目录
		$path = isset($parts['path']) ? $parts['path'] : '/';
		$dir = rtrim(substr($path, 0, strrpos($path, '/') + 1), '/');
		return $origin . $dir . '/' . $href;
	}
}

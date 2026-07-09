<?php
/**
 * CalDavServer —— CalDAV / ICS 协议处理(运行于 kodbox 内, 经 globalRequest 接管 index.php/caldav/...).
 *
 * 移植自 legacy-python/presentation/{app.py,routes.py}, 行为对齐:
 *   - PROPFIND: root / principals / calendars / calendar(含事件列表);
 *   - REPORT  : calendar-query / calendar-multiget;
 *   - GET     : 单事件 .ics / 整项目 .ics / 合并 all.ics; 已删除任务 -> 410;
 *   - 207 Multi-Status, ETag=任务 modifyTime, CTag=最新修改+任务数+本次时间.
 *
 * 认证(三选一, 见 app.php 路由说明):
 *   1) 请求已带 ?accessToken= (核心 initSession 已登录) -> 直接使用;
 *   2) 路径 /t/<token>/... -> 自行解码会话签名登录(免密码);
 *   3) HTTP Basic(kodbox 用户名+密码) -> userInfo + loginSuccess(标准 CalDAV).
 */
class CalDavServer {

	const NS_DAV  = 'DAV:';
	const NS_CAL  = 'urn:ietf:params:xml:ns:caldav';
	const NS_CS   = 'http://calendarserver.org/ns/';
	const NS_ICAL = 'http://apple.com/ns/ical/';

	/** @var calDavPlugin */
	private $plugin;
	private $hrefBase = '';   // href 前缀, 如 /index.php/caldav 或 /index.php/caldav/t/<token>
	private $path     = '/';  // caldav 之后(去 token 前缀)的资源路径

	public function __construct($plugin) {
		$this->plugin = $plugin;
	}

	// ============================ 入口 ============================

	public function run() {
		if (!$this->plugin->isOpen()) {
			$this->status(503);
			header('Content-Type: text/plain; charset=utf-8');
			echo 'CalDAV service is disabled.';
			return;
		}
		$this->cors();
		$method = strtoupper($_SERVER['REQUEST_METHOD']);
		if ($method === 'OPTIONS') { $this->optionsResponse(); return; }

		$this->parsePath();

		// well-known 发现
		if (stripos($this->path, '/.well-known/caldav') === 0) {
			$this->status(301);
			header('Location: ' . $this->hrefBase . '/');
			return;
		}

		if (!$this->authenticate()) {
			// 未认证: GET / 给引导页, 其余发起认证质询
			if ($method === 'GET' && $this->isRootPath()) { $this->infoPage(); return; }
			$this->challenge();
			return;
		}

		switch ($method) {
			case 'PROPFIND': $this->handlePropfind(); break;
			case 'REPORT':   $this->handleReport();   break;
			case 'GET':
			case 'HEAD':     $this->handleGet();      break;
			default:
				$this->status(405);
				header('Allow: OPTIONS, GET, HEAD, PROPFIND, REPORT');
		}
	}

	// ============================ 路径解析 ============================

	private function parsePath() {
		$uri = strtok($_SERVER['REQUEST_URI'], '?');
		$uri = rawurldecode($uri);
		$pos = stripos($uri, '/caldav');
		$base = ($pos !== false) ? substr($uri, 0, $pos) . '/caldav' : '/caldav';
		$rest = ($pos !== false) ? substr($uri, $pos + strlen('/caldav')) : '';
		$rest = '/' . ltrim($rest, '/');

		// 反代到根: 若反向代理把 CalDAV 挂在某域名根(如 caldav.example.com/ -> /index.php/caldav/),
		// 由代理传 X-Caldav-Base 指明对外前缀, 使返回的 href 用对外路径(否则带上 /index.php/caldav 会重复).
		$ext = _get($_SERVER, 'HTTP_X_CALDAV_BASE', null);
		if ($ext !== null) { $base = ($ext === '' || $ext === '/') ? '' : rtrim($ext, '/'); }
		$prefix = $base;

		// 路径内 token: /t/<token>/...
		if (preg_match('#^/t/([^/]+)(/.*)?$#', $rest, $m)) {
			$this->pathToken = $m[1];
			$prefix .= '/t/' . $m[1];
			$rest = isset($m[2]) && $m[2] !== '' ? $m[2] : '/';
		}
		$this->hrefBase = $prefix;
		$this->path = $rest === '' ? '/' : $rest;
	}
	private $pathToken = '';

	private function isRootPath() {
		return $this->path === '/' || $this->path === '';
	}

	/** 资源路径分段(去首尾斜杠) */
	private function segments() {
		$p = trim($this->path, '/');
		if ($p === '') { return array(); }
		return explode('/', $p);
	}

	// ============================ 认证 ============================

	private function authenticate() {
		// 1) 已登录(核心已处理 ?accessToken= 或浏览器会话)
		if (KodUser::isLogin()) { return true; }

		// 2) 路径内 token
		if ($this->pathToken && $this->loginByToken($this->pathToken)) { return true; }

		// 3) HTTP Basic
		$auth = $this->basicAuth();
		if ($auth && $this->loginByBasic($auth['user'], $auth['pass'])) { return true; }

		return false;
	}

	/** 用 token(会话签名)登录; 与核心 initSession 同款密钥 */
	private function loginByToken($token) {
		if (!$token || strlen($token) > 1000) { return false; }
		if (!class_exists('Mcrypt') || !class_exists('Session')) { return false; }
		$systemPass = Model('SystemOption')->get('systemPassword');
		$key = substr(md5('kodbox_' . $systemPass), 0, 15);
		$sign = Mcrypt::decode($token, $key);
		if (!$sign) { return false; }

		// 这里运行时机晚于 kodbox 的 initSession/loginCheck。若请求没有带
		// ?accessToken=，核心已经为当前请求初始化了一个匿名/空 session；
		// 此时单纯 Session::sign($sign) 不一定会把目标 session 内容重新灌入
		// 当前内存态，导致 /caldav/t/<token>/ 在 PROPFIND 下仍 401。
		// 因此先按 sign 显式读取目标 session 中的 kodUser，再切换/补齐当前
		// session 与 KodUser 上下文；这也兼容 Basic 密码处直接填 token。
		$sessionUser = null;
		if (method_exists('Session', 'getBySign')) {
			$sessionData = Session::getBySign($sign);
			if (is_array($sessionData) && isset($sessionData['kodUser']) && is_array($sessionData['kodUser'])) {
				$sessionUser = $sessionData['kodUser'];
			}
		}

		Session::sign($sign);
		if (!$sessionUser) {
			$currentUser = Session::get('kodUser');
			if (is_array($currentUser)) { $sessionUser = $currentUser; }
		}
		if (!is_array($sessionUser) || empty($sessionUser['userID'])) { return false; }

		// 取最新用户信息并建立当前请求的登录态；避免原 session 中用户信息过旧。
		$user = Model('User')->getInfoFull($sessionUser['userID']);
		if (!is_array($user) || empty($user['userID']) || (string)_get($user, 'status', '1') === '0' || (string)_get($user, 'roleID', '') === '') {
			return false;
		}
		Session::set('kodUser', $user);
		Session::set('pathSafe-userIsLogin', '1');
		if (method_exists('KodUser', 'set')) { KodUser::set((int)$user['userID']); }

		// 补齐管理员标记；userDataInit 内也会做，但这里不依赖其内部 define 流程。
		$role = Model('SystemRole')->listData($user['roleID']);
		$GLOBALS['isRoot'] = (is_array($role) && (string)_get($role, 'administrator', '0') === '1') ? 1 : 0;
		if (function_exists('Action')) {
			try { Action('user.index')->loginCheck(); } catch (Exception $e) {}
		}
		return KodUser::isLogin() ? true : false;
	}

	/** HTTP Basic: kodbox 用户名+密码 -> userInfo + loginSuccess(移植 webdavServerKod::checkUser) */
	private function loginByBasic($user, $pass) {
		if ($user === '' && $pass === '') { return false; }
		// 兼容 windows "domain\\user" 与 "$$" 编码(同 webdav)
		if (substr($user, 0, 2) == '$$') { $user = rawurldecode(substr($user, 2)); }
		$bs = strrpos($user, "\\");
		if ($bs !== false) { $user = substr($user, $bs + 1); }

		// 密码也可能直接是订阅 token(免密码 CalDAV)
		if ($this->loginByToken($pass)) { return true; }

		$find = Action('user.index')->userInfo($user, $pass);
		if (!is_array($find) || !isset($find['userID'])) { return false; }
		Action('user.index')->loginSuccess($find);
		return KodUser::isLogin() ? true : false;
	}

	private function basicAuth() {
		if (class_exists('HttpAuth')) {
			$a = HttpAuth::get();
			if (is_array($a) && isset($a['user'])) { return $a; }
		}
		$u = _get($_SERVER, 'PHP_AUTH_USER', '');
		$p = _get($_SERVER, 'PHP_AUTH_PW', '');
		if ($u === '' && $p === '') {
			$h = _get($_SERVER, 'HTTP_AUTHORIZATION', _get($_SERVER, 'REDIRECT_HTTP_AUTHORIZATION', ''));
			if ($h && stripos($h, 'Basic ') === 0) {
				$dec = base64_decode(substr($h, 6));
				if ($dec !== false && strpos($dec, ':') !== false) {
					list($u, $p) = explode(':', $dec, 2);
				}
			}
		}
		if ($u === '' && $p === '') { return null; }
		return array('user' => $u, 'pass' => $p);
	}

	private function challenge() {
		if (class_exists('HttpAuth')) { HttpAuth::error(); return; }
		$this->status(401);
		header('WWW-Authenticate: Basic realm="KodBox CalDAV"');
		header('Content-Type: text/plain; charset=utf-8');
		echo 'Authentication required';
	}

	// ============================ PROPFIND ============================

	private function handlePropfind() {
		$seg = $this->segments();
		$depth = $this->depth();

		if (count($seg) === 0) { $this->propfindRoot($depth); return; }

		if ($seg[0] === 'principals') {
			$this->propfindPrincipals($seg, $depth); return;
		}
		if ($seg[0] === 'calendars') {
			if (count($seg) === 1) { $this->propfindCalendars($depth); return; }
			$this->propfindCalendar($seg[1], $depth); return;
		}
		$this->status(404);
	}

	private function propfindRoot($depth) {
		$doc = $this->newDoc($ms);
		$props = array();
		$props[] = $this->resourcetype($doc, array('collection'));
		$props[] = $this->el($doc, self::NS_DAV, 'D:displayname', 'KodBox CalDAV');
		$props[] = $this->hrefProp($doc, self::NS_CAL, 'C:calendar-home-set', $this->hrefBase . '/calendars/');
		$props[] = $this->hrefProp($doc, self::NS_DAV, 'D:current-user-principal', $this->hrefBase . '/principals/' . $this->userName() . '/');
		$props[] = $this->hrefProp($doc, self::NS_DAV, 'D:principal-collection-set', $this->hrefBase . '/principals/');
		$ms->appendChild($this->responseEl($doc, $this->hrefBase . '/', $props));

		if ($depth > 0) {
			$cal = array(
				$this->resourcetype($doc, array('collection')),
				$this->el($doc, self::NS_DAV, 'D:displayname', 'Calendars'),
			);
			$ms->appendChild($this->responseEl($doc, $this->hrefBase . '/calendars/', $cal));
		}
		$this->outXml($doc);
	}

	private function propfindPrincipals($seg, $depth) {
		$doc = $this->newDoc($ms);

		// 访问具体 principal 时(尤其 Depth:0), 只返回目标 principal。
		// 部分客户端(鸿蒙日历/libcurl-agent)只读取 multistatus 的第一个 response；
		// 若先返回 /principals/ 集合，会忽略后面的 calendar-home-set 并判定连接失败。
		if (count($seg) >= 2 && $seg[1] !== '') {
			$wantUser = $seg[1];
			$ms->appendChild($this->principalResponse($doc, $wantUser));
			$this->outXml($doc);
			return;
		}

		// principals 集合
		$collProps = array(
			$this->resourcetype($doc, array('collection')),
			$this->el($doc, self::NS_DAV, 'D:displayname', 'Principals'),
		);
		$ms->appendChild($this->responseEl($doc, $this->hrefBase . '/principals/', $collProps));

		if ($depth > 0) {
			$ms->appendChild($this->principalResponse($doc, $this->userName()));
		}
		$this->outXml($doc);
	}

	/** 当前用户 principal response */
	private function principalResponse($doc, $userName) {
		$userProps = array(
			$this->resourcetype($doc, array('principal')),
			$this->el($doc, self::NS_DAV, 'D:displayname', $userName),
			$this->hrefProp($doc, self::NS_DAV, 'D:principal-URL', $this->hrefBase . '/principals/' . $userName . '/'),
			$this->hrefProp($doc, self::NS_DAV, 'D:current-user-principal', $this->hrefBase . '/principals/' . $userName . '/'),
			$this->hrefProp($doc, self::NS_CAL, 'C:calendar-home-set', $this->hrefBase . '/calendars/'),
		);
		return $this->responseEl($doc, $this->hrefBase . '/principals/' . $userName . '/', $userProps);
	}

	private function propfindCalendars($depth) {
		$doc = $this->newDoc($ms);
		if ($depth > 0) {
			foreach ($this->plugin->client()->getProjects() as $project) {
				$ms->appendChild($this->calendarResponse($doc, $project, false));
			}
		}
		$ms->appendChild($this->responseEl($doc, $this->hrefBase . '/calendars/', array(
			$this->resourcetype($doc, array('collection')),
			$this->el($doc, self::NS_DAV, 'D:displayname', 'Calendars'),
		)));
		$this->outXml($doc);
	}

	private function propfindCalendar($projectID, $depth) {
		$project = $this->plugin->client()->getProject($projectID);
		if (!$project) { $this->status(404); return; }

		$doc = $this->newDoc($ms);
		$ms->appendChild($this->calendarResponse($doc, $project, false));

		if ($depth > 0) {
			foreach (_get($project, 'tasks', array()) as $task) {
				$href = $this->hrefBase . '/calendars/' . $projectID . '/' . $task['id'] . '.ics';
				$ms->appendChild($this->responseEl($doc, $href, array(
					$this->el($doc, self::NS_DAV, 'D:displayname', _get($task, 'name', '')),
					$this->el($doc, self::NS_DAV, 'D:getetag', $this->taskEtag($task)),
					$this->el($doc, self::NS_DAV, 'D:getcontenttype', 'text/calendar; component=vevent'),
				)));
			}
		}
		$this->outXml($doc);
	}

	/** 一个项目日历的 D:response(属性) */
	private function calendarResponse($doc, $project, $withData) {
		$pid = $project['id'];
		$rt = $doc->createElementNS(self::NS_DAV, 'D:resourcetype');
		$rt->appendChild($doc->createElementNS(self::NS_DAV, 'D:collection'));
		$rt->appendChild($doc->createElementNS(self::NS_CAL, 'C:calendar'));

		$compSet = $doc->createElementNS(self::NS_CAL, 'C:supported-calendar-component-set');
		$c1 = $doc->createElementNS(self::NS_CAL, 'C:comp'); $c1->setAttribute('name', 'VEVENT'); $compSet->appendChild($c1);

		$props = array(
			$rt,
			$this->el($doc, self::NS_DAV, 'D:displayname', $this->plugin->calName($project)),
			$this->el($doc, self::NS_CAL, 'C:calendar-description', _get($project, 'description', '')),
			$compSet,
			$this->el($doc, self::NS_CS, 'CS:getctag', $this->projectCtag($project)),
			$this->el($doc, self::NS_DAV, 'D:getetag', $this->projectCtag($project)),
			$this->el($doc, self::NS_ICAL, 'I:calendar-color', $this->plugin->colorFor($pid)),
		);
		return $this->responseEl($doc, $this->hrefBase . '/calendars/' . $pid . '/', $props);
	}

	// ============================ REPORT ============================

	private function handleReport() {
		$seg = $this->segments();
		if (count($seg) < 2 || $seg[0] !== 'calendars') { $this->status(400); return; }
		$projectID = $seg[1];
		$project = $this->plugin->client()->getProject($projectID);
		if (!$project) { $this->status(404); return; }

		$body = file_get_contents('php://input');
		$reportType = '';
		$hrefs = array();
		if ($body) {
			$prev = libxml_use_internal_errors(true);
			$xml = simplexml_load_string($body);
			libxml_use_internal_errors($prev);
			if ($xml !== false) {
				$reportType = $xml->getName(); // calendar-query / calendar-multiget
				$xml->registerXPathNamespace('D', self::NS_DAV);
				foreach ($xml->xpath('//D:href') as $h) { $hrefs[] = (string)$h; }
			}
		}

		$doc = $this->newDoc($ms);

		if (stripos($reportType, 'multiget') !== false && !empty($hrefs)) {
			foreach ($hrefs as $href) {
				if (substr($href, -4) !== '.ics') { continue; }
				$taskID = basename($href, '.ics');
				$task = $this->plugin->client()->getTask($projectID, $taskID);
				if (!$task) { continue; }
				$ics = $this->plugin->ics()->buildTaskCalendar($task, $project);
				$ms->appendChild($this->responseEl($doc, $href, array(
					$this->el($doc, self::NS_DAV, 'D:getetag', $this->taskEtag($task)),
					$this->el($doc, self::NS_CAL, 'C:calendar-data', $ics),
				)));
			}
		} else {
			// calendar-query(忽略过滤条件, 返回全部事件)
			foreach (_get($project, 'tasks', array()) as $task) {
				$href = $this->hrefBase . '/calendars/' . $projectID . '/' . $task['id'] . '.ics';
				$ics = $this->plugin->ics()->buildTaskCalendar($task, $project);
				$ms->appendChild($this->responseEl($doc, $href, array(
					$this->el($doc, self::NS_DAV, 'D:getetag', $this->taskEtag($task)),
					$this->el($doc, self::NS_CAL, 'C:calendar-data', $ics),
				)));
			}
		}
		$this->outXml($doc);
	}

	// ============================ GET ============================

	private function handleGet() {
		$seg = $this->segments();

		// /all.ics
		if (count($seg) === 1 && $seg[0] === 'all.ics') {
			$ics = $this->plugin->ics()->buildCombined($this->plugin->client()->getProjects());
			$this->outIcs($ics, 'kodbox-all.ics');
			return;
		}
		if (count($seg) === 0) {
			$ics = $this->plugin->ics()->buildCombined($this->plugin->client()->getProjects());
			$this->outIcs($ics, 'kodbox-all.ics');
			return;
		}

		if ($seg[0] === 'calendars') {
			// /calendars/<id>.ics
			if (count($seg) === 2 && substr($seg[1], -4) === '.ics') {
				$pid = basename($seg[1], '.ics');
				$project = $this->plugin->client()->getProject($pid);
				if (!$project) { $this->status(404); return; }
				$this->outIcs($this->plugin->ics()->buildProjectCalendar($project), $pid . '.ics', $this->projectCtag($project));
				return;
			}
			// /calendars/<id>/calendar.ics
			if (count($seg) === 3 && $seg[2] === 'calendar.ics') {
				$project = $this->plugin->client()->getProject($seg[1]);
				if (!$project) { $this->status(404); return; }
				$this->outIcs($this->plugin->ics()->buildProjectCalendar($project), $seg[1] . '.ics', $this->projectCtag($project));
				return;
			}
			// /calendars/<id>/<task>.ics
			if (count($seg) === 3 && substr($seg[2], -4) === '.ics') {
				$pid = $seg[1]; $tid = basename($seg[2], '.ics');
				$project = $this->plugin->client()->getProject($pid);
				$task = $this->plugin->client()->getTask($pid, $tid);
				if (!$project || !$task) {
					// 已删除 -> 410 Gone(告知客户端资源已不存在)
					$this->status(410);
					header('Content-Type: text/plain; charset=utf-8');
					echo 'Calendar event has been deleted';
					return;
				}
				$ics = $this->plugin->ics()->buildTaskCalendar($task, $project);
				$this->outIcs($ics, $tid . '.ics', $this->taskEtag($task));
				return;
			}
		}
		$this->status(404);
	}

	// ============================ 输出辅助 ============================

	private function outIcs($ics, $filename, $etag = '') {
		$this->status(200);
		header('Content-Type: text/calendar; charset=utf-8');
		header('Content-Disposition: inline; filename="' . $filename . '"');
		if ($etag) { header('ETag: ' . $etag); }
		header('Cache-Control: max-age=300');
		header('Access-Control-Allow-Origin: *');
		echo $ics;
	}

	private function outXml($doc) {
		$this->status(207);
		header('Content-Type: application/xml; charset=utf-8');
		header('DAV: 1, 2, 3, calendar-access');
		echo $doc->saveXML();
	}

	private function optionsResponse() {
		$this->status(200);
		header('Allow: OPTIONS, GET, HEAD, PROPFIND, REPORT');
		header('DAV: 1, 2, 3, calendar-access');
		header('Content-Length: 0');
	}

	private function cors() {
		header('Access-Control-Allow-Origin: *');
		header('Access-Control-Allow-Methods: OPTIONS, GET, HEAD, PROPFIND, REPORT');
		header('Access-Control-Allow-Headers: Authorization, Depth, Content-Type, If-Match, If-None-Match');
		header('Access-Control-Allow-Credentials: true');
	}

	private function infoPage() {
		$this->status(200);
		header('Content-Type: text/html; charset=utf-8');
		$base = htmlspecialchars($this->hrefBase, ENT_QUOTES);
		echo '<!DOCTYPE html><html><head><meta charset="utf-8"><title>KodBox CalDAV</title></head>'
		   . '<body style="font-family:sans-serif;max-width:680px;margin:40px auto;line-height:1.6">'
		   . '<h2>KodBox CalDAV</h2>'
		   . '<p>This is the CalDAV / ICS endpoint of the KodBox CalDAV plugin.</p>'
		   . '<p>Open the <b>CalDAV Calendar</b> entry inside KodBox to get your subscription links, '
		   . 'or point your CalDAV client (DAVx5 / Apple Calendar / Thunderbird) at:</p>'
		   . '<pre>' . $base . '/</pre>'
		   . '<p>using your KodBox username and password.</p></body></html>';
	}

	private function status($code) {
		if (function_exists('http_response_code')) { http_response_code($code); }
	}

	// ============================ ETag / CTag ============================

	private function taskEtag($task) {
		$m = _get($task, 'modifyTime', null);
		if ($m) { return '"' . intval($m) . '"'; }
		return '"' . md5(json_encode_force($task)) . '"';
	}

	private function projectCtag($project) {
		$latest = 0;
		if (_get($project, 'modifyTime', null)) { $latest = max($latest, intval($project['modifyTime'])); }
		$tasks = _get($project, 'tasks', array());
		foreach ($tasks as $t) {
			if (_get($t, 'modifyTime', null)) { $latest = max($latest, intval($t['modifyTime'])); }
		}
		$count = count($tasks);
		if ($latest > 0) { return '"' . $latest . '-' . $count . '"'; }
		return '"' . time() . '-' . $count . '"';
	}

	// ============================ XML 构造辅助 ============================

	/** 新建 multistatus 文档; 通过引用返回 multistatus 元素 */
	private function newDoc(&$ms) {
		$doc = new DOMDocument('1.0', 'utf-8');
		$doc->formatOutput = true;
		$ms = $doc->createElementNS(self::NS_DAV, 'D:multistatus');
		$xmlns = 'http://www.w3.org/2000/xmlns/';
		$ms->setAttributeNS($xmlns, 'xmlns:C', self::NS_CAL);
		$ms->setAttributeNS($xmlns, 'xmlns:CS', self::NS_CS);
		$ms->setAttributeNS($xmlns, 'xmlns:I', self::NS_ICAL);
		$doc->appendChild($ms);
		return $doc;
	}

	/** 文本元素(自动转义) */
	private function el($doc, $ns, $qname, $text) {
		$e = $doc->createElementNS($ns, $qname);
		if ($text !== null && $text !== '') { $e->appendChild($doc->createTextNode((string)$text)); }
		return $e;
	}

	/** 带单个 href 子节点的属性元素 */
	private function hrefProp($doc, $ns, $qname, $href) {
		$e = $doc->createElementNS($ns, $qname);
		$e->appendChild($this->el($doc, self::NS_DAV, 'D:href', $href));
		return $e;
	}

	/** resourcetype, 子类型如 collection/calendar/principal */
	private function resourcetype($doc, $types) {
		$rt = $doc->createElementNS(self::NS_DAV, 'D:resourcetype');
		foreach ($types as $t) {
			if ($t === 'calendar') { $rt->appendChild($doc->createElementNS(self::NS_CAL, 'C:calendar')); }
			else { $rt->appendChild($doc->createElementNS(self::NS_DAV, 'D:' . $t)); }
		}
		return $rt;
	}

	/** 组装一个 D:response(200) */
	private function responseEl($doc, $href, $propEls) {
		$resp = $doc->createElementNS(self::NS_DAV, 'D:response');
		$resp->appendChild($this->el($doc, self::NS_DAV, 'D:href', $href));
		$propstat = $doc->createElementNS(self::NS_DAV, 'D:propstat');
		$prop = $doc->createElementNS(self::NS_DAV, 'D:prop');
		foreach ($propEls as $p) { $prop->appendChild($p); }
		$propstat->appendChild($prop);
		$propstat->appendChild($this->el($doc, self::NS_DAV, 'D:status', 'HTTP/1.1 200 OK'));
		$resp->appendChild($propstat);
		return $resp;
	}

	private function depth() {
		$d = _get($_SERVER, 'HTTP_DEPTH', '0');
		if ($d === 'infinity') { return 99; }
		return intval($d);
	}

	private function userName() {
		$n = Session::get('kodUser.name');
		return $n ? $n : 'kodbox';
	}
}

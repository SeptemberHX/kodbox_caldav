<?php
/**
 * calDav —— 把当前用户的「项目/任务」以 CalDAV / ICS 订阅形式提供给日历客户端.
 *
 * 约定(均经 kodbox 源码核实, 见 readme.md 与 plan):
 *   - 入口类 = 插件名 + Plugin, 继承 PluginBase;
 *   - globalRequest 钩子接管干净 URL index.php/caldav/...(同内置 webdav 插件做法);
 *   - 前端方法经 index.php?plugin/calDav/<method> 调用(page/token/echoJs);
 *   - 取数据: 以已认证用户身份, url_request 自调 plugin/project/taskListSelf(accessToken 绕过 CSRF);
 *   - 认证: ?accessToken=(核心处理) / 路径内 token / HTTP Basic, 详见 CalDavServer.
 */
class calDavPlugin extends PluginBase {

	private $configCache = null;
	private $configDefault = array(
		'isOpen'             => 1,
		'pastMonths'         => 6,
		'futureMonths'       => 6,
		'completedAgeMonths' => 2,
		'calendarNamePrefix' => '',
		'timezone'           => 'Asia/Shanghai',
		'defaultColors'      => '#FF6B6B,#4ECDC4,#45B7D1,#96CEB4,#FFEAA7,#DDA0DD,#98D8C8,#F7DC6F,#BB8FCE,#85C1E9',
		'tokenTtlDays'       => 365,
	);

	function __construct() {
		parent::__construct();
	}

	public function regist() {
		$this->hookRegist(array(
			'globalRequest' => 'calDavPlugin.route',
		));
	}

	// ============================ 路由接管 ============================

	/**
	 * 接管 index.php/caldav/...(MOD==='caldav'). 其余请求一律放行.
	 * 前端方法(?plugin/calDav/<method>)由框架直接派发到本类方法, 不在此处理.
	 */
	public function route() {
		if (!defined('MOD') || strtolower(MOD) !== 'caldav') { return; }
		$this->server()->run();
		exit;
	}

	// ============================ 生命周期 ============================

	public function onSetConfig($config) {
		$this->configCache = null;
		// subscribe / tmpanel 仅用于展示(onGetConfig 每次按当前用户重建), 不持久化其 HTML
		if (is_array($config)) { unset($config['subscribe']); unset($config['tmpanel']); }
		return $config;
	}

	/** 启用插件: 建腾讯会议同步所需的表 */
	public function onChangeStatus($status) {
		if ($status) { try { $this->store()->initTables(); } catch (Exception $e) {} }
	}

	// ============================ 配置面板内展示订阅链接 ============================

	/**
	 * 打开插件配置时, 把当前用户的订阅 / CalDAV 账户链接注入到「订阅」分组(subscribe 项).
	 * 由 admin/plugin getConfig 经 ActionCall('calDavPlugin.onGetConfig', $formData) 调用,
	 * 运行于当前登录用户上下文, 故每个用户看到的是各自的 token / 链接.
	 */
	public function onGetConfig($formData) {
		// subscribe 用「字符串型」配置项渲染: kodbox 表单对字符串值走 form-html 整行渲染,
		// 不生成左侧 setting-title 标签列, 故内容占满整行(无左侧空白).
		if (is_array($formData) && array_key_exists('subscribe', $formData)) {
			$formData['subscribe'] = $this->buildSubscribeHtml();
		}
		if (is_array($formData) && array_key_exists('tmpanel', $formData)) {
			$formData['tmpanel'] = $this->buildTmHtml();
		}
		return $formData;
	}

	/** 生成订阅区 HTML(当前用户专属) */
	private function buildSubscribeHtml() {
		if (!KodUser::isLogin()) {
			return $this->panelStyle() . "<div class='cd-pane'><div class='cd-box'>" . LNG('calDav.ui.loginFirst') . "</div></div>";
		}
		if (!$this->isOpen()) {
			return $this->panelStyle() . "<div class='cd-pane'><div class='cd-box'>" . LNG('calDav.ui.notOpen') . "</div></div>";
		}
		$base = defined('APP_HOST') ? rtrim(APP_HOST, '/') : '';
		$root = $base . '/index.php/caldav';
		$enc  = rawurlencode($this->accessToken());

		$allHttps    = $root . '/all.ics?accessToken=' . $enc;
		$allWebcal   = preg_replace('#^https?://#i', 'webcal://', $allHttps);
		$caldavToken = $root . '/t/' . $enc . '/';
		$caldavBasic = $root . '/';

		$h  = $this->panelStyle() . "<div class='cd-pane'>";
		$h .= "<div class='cd-box'>";
		$h .= "<div class='cd-title'>" . LNG('calDav.ui.webcalTitle') . "</div>";
		$h .= "<div class='cd-hint'>" . LNG('calDav.ui.webcalHelp') . "</div>";
		$h .= $this->linkRow(LNG('calDav.ui.allCalendars') . ' · webcal', $allWebcal);
		$h .= $this->linkRow(LNG('calDav.ui.allCalendars') . ' · https', $allHttps);
		$h .= "<div class='cd-hint'>" . LNG('calDav.ui.perProjectHint')
			. " <code class='cd-code'>" . htmlspecialchars($root, ENT_QUOTES) . "/calendars/&lt;projectId&gt;.ics?accessToken=…</code></div>";
		$h .= "</div>";

		$h .= "<div class='cd-box'>";
		$h .= "<div class='cd-title'>" . LNG('calDav.ui.caldavTitle') . "</div>";
		$h .= "<div class='cd-hint'>" . LNG('calDav.ui.caldavHelp') . "</div>";
		$h .= $this->linkRow(LNG('calDav.ui.serverUrl') . ' · ' . LNG('calDav.ui.usePwd'), $caldavBasic);
		$h .= $this->linkRow(LNG('calDav.ui.serverUrl') . ' · token', $caldavToken);
		$h .= "<div class='cd-hint'>" . LNG('calDav.ui.username')
			. ": <b>" . htmlspecialchars($this->userName(), ENT_QUOTES) . "</b></div>";
		$h .= "</div>";

		$h .= "</div>";
		return $h;
	}

	/** 单行: 标签 + 只读输入框 + 内联复制按钮 */
	private function linkRow($label, $url) {
		$u    = htmlspecialchars($url, ENT_QUOTES);
		$lbl  = htmlspecialchars($label, ENT_QUOTES);
		$copy = htmlspecialchars(LNG('calDav.ui.copy'), ENT_QUOTES);
		return "<div class='cd-row'>"
			. "<div class='cd-lab'>" . $lbl . "</div>"
			. "<input type='text' readonly class='cd-url' value=\"" . $u . "\" onclick='this.select()'/> "
			. "<span class='cd-btn' onclick=\"var i=this.previousElementSibling;while(i&&i.tagName!=='INPUT')i=i.previousElementSibling;"
			. "if(i){i.select();try{document.execCommand('copy')}catch(e){}}\">" . $copy . "</span>"
			. "</div>";
	}

	/** 注入式样式: 浅色默认 + .dark-mode 暗色覆盖(kodbox 暗色类在 <html> 上; 经 form-html 注入) */
	private function panelStyle() {
		return "<style>"
			. ".cd-pane{color:#333;font-size:13px;line-height:1.5}"
			. ".cd-pane .cd-box{background:#f6f7f9;border:1px solid #ebedf0;border-radius:8px;padding:12px 14px;margin-bottom:12px}"
			. ".cd-pane .cd-title{font-weight:600;margin-bottom:8px}"
			. ".cd-pane .cd-lab{font-size:12px;color:#888;margin:8px 0 3px}"
			. ".cd-pane .cd-hint{font-size:12px;color:#999;margin:6px 0}"
			. ".cd-pane .cd-row{margin:6px 0}"
			. ".cd-pane .cd-in{width:62%;max-width:420px;padding:6px 8px;border:1px solid #dcdfe6;border-radius:4px;background:#fff;color:#333;font-size:13px;box-sizing:border-box}"
			. ".cd-pane .cd-in.cd-sm{width:90px;max-width:none}"
			. ".cd-pane .cd-url{width:72%;max-width:560px;font-family:monospace;font-size:12px;padding:5px 7px;border:1px solid #dcdfe6;border-radius:4px;background:#fff;color:#333;vertical-align:middle}"
			. ".cd-pane .cd-code{font-family:monospace;font-size:11px;background:#eef0f3;color:#333;padding:1px 5px;border-radius:3px}"
			. ".cd-pane .cd-btn{display:inline-block;cursor:pointer;padding:6px 14px;margin-right:8px;border:1px solid #dcdfe6;border-radius:5px;background:#fff;color:#2b6cb0;font-size:13px;vertical-align:middle}"
			. ".cd-pane .cd-btn.cd-primary{background:#2b6cb0;color:#fff;border-color:#2b6cb0}"
			. ".cd-pane .cd-btn.cd-green{background:#2f9e44;color:#fff;border-color:#2f9e44}"
			. ".dark-mode .cd-pane{color:#ddd}"
			. ".dark-mode .cd-pane .cd-box{background:#2b2b2b;border-color:#3a3a3a}"
			. ".dark-mode .cd-pane .cd-lab,.dark-mode .cd-pane .cd-hint{color:#9aa0a6}"
			. ".dark-mode .cd-pane .cd-in,.dark-mode .cd-pane .cd-url{background:#1f1f1f;color:#ddd;border-color:#444}"
			. ".dark-mode .cd-pane .cd-code{background:#1f1f1f;color:#ddd}"
			. ".dark-mode .cd-pane .cd-btn{background:#333;color:#7db1e8;border-color:#444}"
			. ".dark-mode .cd-pane .cd-btn.cd-primary{background:#2b6cb0;color:#fff;border-color:#2b6cb0}"
			. ".dark-mode .cd-pane .cd-btn.cd-green{background:#2f9e44;color:#fff;border-color:#2f9e44}"
			. "</style>";
	}

	// ============================ 腾讯会议同步 ============================

	const PASS_PLACEHOLDER = '********';

	/** 设置面板内的「腾讯会议同步」表单(每用户) */
	private function buildTmHtml() {
		if (!KodUser::isLogin()) {
			return $this->panelStyle() . "<div class='cd-pane'><div class='cd-box'>" . LNG('calDav.ui.loginFirst') . "</div></div>";
		}
		$this->store()->initTables();
		$c = $this->store()->getConfig(KodUser::id());

		$gv = function ($k, $d = '') use ($c) { return $c && isset($c[$k]) && $c[$k] !== null ? $c[$k] : $d; };
		$server = htmlspecialchars((string)$gv('server', 'cal.meeting.tencent.com'), ENT_QUOTES);
		$calUser = htmlspecialchars((string)$gv('calUser', ''), ENT_QUOTES);
		$calPath = htmlspecialchars((string)$gv('calPath', ''), ENT_QUOTES);
		$hasPass = $c && (string)_get($c, 'calPassEnc', '') !== '';
		$passVal = $hasPass ? self::PASS_PLACEHOLDER : '';
		$ahead = (int)$gv('daysAhead', 30);
		$back = (int)$gv('daysBack', 0);
		$tag = htmlspecialchars((string)$gv('taskTag', '会议'), ENT_QUOTES);
		$parent = htmlspecialchars((string)$gv('parentTaskID', '0'), ENT_QUOTES);
		$projSel = (string)$gv('projectID', '');
		$ckLink = intval($gv('includeLink', 1)) === 1 ? ' checked' : '';
		$ckAuto = intval($gv('autoDelete', 1)) === 1 ? ' checked' : '';
		$ckEn = intval($gv('enabled', 0)) === 1 ? ' checked' : '';
		$lastSync = (int)$gv('lastSync', 0);
		$lastResult = htmlspecialchars((string)$gv('lastResult', ''), ENT_QUOTES);
		$statusText = $lastSync ? (date('Y-m-d H:i', $lastSync) . ' · ' . $lastResult) : LNG('tm.neverSynced');

		// 项目下拉
		$opts = "<option value=''>" . LNG('tm.chooseProject') . "</option>";
		foreach ($this->client()->getProjects() as $p) {
			$pid = htmlspecialchars((string)$p['id'], ENT_QUOTES);
			$pname = htmlspecialchars((string)$this->calName($p), ENT_QUOTES);
			$sel = ((string)$p['id'] === $projSel) ? ' selected' : '';
			$opts .= "<option value='$pid'$sel>$pname (#$pid)</option>";
		}

		$h  = $this->panelStyle() . "<div class='cd-pane'><div class='cd-box'>";
		$h .= "<div class='cd-title'>" . LNG('tm.title') . "</div>";
		$h .= "<div class='cd-hint'>" . LNG('tm.help') . "</div>";

		$h .= "<div class='cd-row'><div class='cd-lab'>" . LNG('tm.server') . "</div><input id='cdtm_server' type='text' class='cd-in' value=\"$server\"/></div>";
		$h .= "<div class='cd-row'><div class='cd-lab'>" . LNG('tm.calUser') . "</div><input id='cdtm_user' type='text' class='cd-in' value=\"$calUser\"/></div>";
		$h .= "<div class='cd-row'><div class='cd-lab'>" . LNG('tm.calPass') . "</div><input id='cdtm_pass' type='password' class='cd-in' value=\"$passVal\" autocomplete='new-password'/></div>";
		$h .= "<div class='cd-row'><div class='cd-lab'>" . LNG('tm.calPath') . "</div><input id='cdtm_path' type='text' class='cd-in' value=\"$calPath\" placeholder='(auto)'/></div>";
		$h .= "<div class='cd-row'><div class='cd-lab'>" . LNG('tm.project') . "</div><select id='cdtm_project' class='cd-in'>$opts</select></div>";
		$h .= "<div class='cd-row'><div class='cd-lab'>" . LNG('tm.parent') . "</div><input id='cdtm_parent' type='text' class='cd-in cd-sm' value=\"$parent\"/></div>";
		$h .= "<div class='cd-row'><div class='cd-lab'>" . LNG('tm.range') . "</div>"
			. "<input id='cdtm_back' type='number' class='cd-in cd-sm' value='$back' min='0'/> "
			. "<span class='cd-hint' style='display:inline'>~</span> <input id='cdtm_ahead' type='number' class='cd-in cd-sm' value='$ahead' min='0'/> "
			. "<span class='cd-hint' style='display:inline'>" . LNG('tm.days') . "</span></div>";
		$h .= "<div class='cd-row'><div class='cd-lab'>" . LNG('tm.tag') . "</div><input id='cdtm_tag' type='text' class='cd-in cd-sm' value=\"$tag\"/></div>";
		$h .= "<div class='cd-row' style='margin-top:10px'>"
			. "<label style='margin-right:16px'><input id='cdtm_link' type='checkbox'$ckLink/> " . LNG('tm.includeLink') . "</label>"
			. "<label style='margin-right:16px'><input id='cdtm_autodel' type='checkbox'$ckAuto/> " . LNG('tm.autoDelete') . "</label>"
			. "<label><input id='cdtm_enabled' type='checkbox'$ckEn/> " . LNG('tm.enabled') . "</label>"
			. "</div>";

		$h .= "<div style='margin-top:12px'>";
		$h .= "<span class='cd-btn cd-primary' onclick=\"" . $this->tmJs('tmSave') . "\">" . LNG('tm.save') . "</span>";
		$h .= "<span class='cd-btn' onclick=\"" . $this->tmJs('tmTest') . "\">" . LNG('tm.test') . "</span>";
		$h .= "<span class='cd-btn cd-green' onclick=\"" . $this->tmJs('tmSync') . "\">" . LNG('tm.syncNow') . "</span>";
		$h .= "</div>";
		$h .= "<div id='cdtm_status' class='cd-hint' style='margin-top:10px'>" . $statusText . "</div>";

		$cron = htmlspecialchars((defined('APP_HOST') ? rtrim(APP_HOST, '/') : '') . '/index.php "plugin/calDav/tmSyncCli&accessToken=<管理员 accessToken>"', ENT_QUOTES);
		$h .= "<div class='cd-hint' style='margin-top:12px'>" . LNG('tm.cronHint') . "<br/><code class='cd-code'>php $cron</code></div>";
		$h .= "</div>";                  // 关闭表单 box
		$h .= $this->tmHistoryHtml();    // 同步历史 box
		$h .= "</div>";                  // 关闭 cd-pane
		return $h;
	}

	/** 同步历史(最近10条; 手动/定时均记) */
	private function tmHistoryHtml() {
		$logs = $this->store()->recentLogs(KodUser::id(), 10);
		$h = "<div class='cd-box'><div class='cd-title'>" . LNG('tm.historyTitle') . "</div>";
		if (empty($logs)) {
			return $h . "<div class='cd-hint'>" . LNG('tm.noHistory') . "</div></div>";
		}
		foreach ($logs as $r) {
			$t = date('Y-m-d H:i', intval(_get($r, 'syncTime', 0)));
			$trig = ((string)_get($r, 'triggerBy', '') === 'cron') ? LNG('tm.tCron') : LNG('tm.tManual');
			if (intval(_get($r, 'ok', 1)) === 1) {
				$res = '✓ ' . sprintf(LNG('tm.histResult'), (int)_get($r, 'created', 0), (int)_get($r, 'updated', 0), (int)_get($r, 'deleted', 0), (int)_get($r, 'total', 0));
				$style = '';
			} else {
				$res = '✗ ' . htmlspecialchars((string)_get($r, 'message', ''), ENT_QUOTES);
				$style = 'color:#e06c5a;';
			}
			$h .= "<div class='cd-row' style='font-size:12px;$style'><span style='color:#999'>" . $t . "</span> · " . $trig . " · " . $res . "</div>";
		}
		return $h . "</div>";
	}

	/** 生成按钮内联 JS(收集表单 -> POST 端点 -> 写状态); 全用单引号, 不含双引号 */
	private function tmJs($method) {
		$url = "(window.API_URL?API_URL('plugin/calDav/$method'):'index.php?plugin/calDav/$method')";
		return
			"var q=function(i){var e=document.getElementById(i);return e?(e.type==='checkbox'?(e.checked?1:0):e.value):'';};"
			. "var b=new URLSearchParams({server:q('cdtm_server'),calUser:q('cdtm_user'),calPass:q('cdtm_pass'),calPath:q('cdtm_path'),projectID:q('cdtm_project'),parentTaskID:q('cdtm_parent'),daysAhead:q('cdtm_ahead'),daysBack:q('cdtm_back'),taskTag:q('cdtm_tag'),includeLink:q('cdtm_link'),autoDelete:q('cdtm_autodel'),enabled:q('cdtm_enabled')});"
			. "var s=document.getElementById('cdtm_status');if(s){s.textContent='...';}"
			. "fetch($url,{method:'POST',credentials:'include',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:b}).then(function(r){return r.json();}).then(function(j){var m=(j&&typeof j.data!=='undefined')?(typeof j.data==='string'?j.data:JSON.stringify(j.data)):'';if(s){s.textContent=((j&&j.code)?'\\u2713 ':'\\u2717 ')+m;}}).catch(function(e){if(s){s.textContent='\\u2717 '+e;}});";
	}

	/** 取本人腾讯同步设置(密码以占位符表示) */
	public function tmGet() {
		KodUser::checkLogin();
		$this->store()->initTables();
		$c = $this->store()->getConfig(KodUser::id());
		if (!$c) { show_json(array('exists' => false), true); }
		show_json(array(
			'exists' => true,
			'server' => $c['server'], 'calUser' => $c['calUser'], 'calPath' => $c['calPath'],
			'hasPass' => ((string)_get($c, 'calPassEnc', '') !== ''),
			'daysAhead' => (int)$c['daysAhead'], 'daysBack' => (int)$c['daysBack'],
			'projectID' => $c['projectID'], 'parentTaskID' => $c['parentTaskID'],
			'taskTag' => $c['taskTag'], 'includeLink' => (int)$c['includeLink'],
			'autoDelete' => (int)$c['autoDelete'], 'enabled' => (int)$c['enabled'],
			'lastSync' => (int)$c['lastSync'], 'lastResult' => $c['lastResult'],
		), true);
	}

	/** 保存本人腾讯同步设置 */
	public function tmSave() {
		KodUser::checkLogin();
		$this->store()->initTables();
		$userID = KodUser::id();
		$in = $this->in;
		$existing = $this->store()->getConfig($userID);

		$data = array(
			'server'       => trim((string)_get($in, 'server', 'cal.meeting.tencent.com')),
			'calUser'      => trim((string)_get($in, 'calUser', '')),
			'calPath'      => trim((string)_get($in, 'calPath', '')),
			'daysAhead'    => max(0, (int)_get($in, 'daysAhead', 30)),
			'daysBack'     => max(0, (int)_get($in, 'daysBack', 0)),
			'projectID'    => trim((string)_get($in, 'projectID', '')),
			'parentTaskID' => trim((string)_get($in, 'parentTaskID', '0')),
			'taskTag'      => trim((string)_get($in, 'taskTag', '会议')),
			'includeLink'  => intval(_get($in, 'includeLink', 1)) ? 1 : 0,
			'autoDelete'   => intval(_get($in, 'autoDelete', 1)) ? 1 : 0,
			'enabled'      => intval(_get($in, 'enabled', 0)) ? 1 : 0,
		);
		// 密码: 空或占位符 = 保留原值
		$pass = (string)_get($in, 'calPass', '');
		if ($pass !== '' && $pass !== self::PASS_PLACEHOLDER) {
			$data['calPassEnc'] = $this->encryptSecret($pass);
		} elseif ($existing) {
			$data['calPassEnc'] = _get($existing, 'calPassEnc', '');
		} else {
			$data['calPassEnc'] = '';
		}
		// 启用时存本人 accessToken(加密), 供 cron 以本人身份触发
		$data['syncToken'] = $data['enabled'] ? $this->encryptSecret($this->accessToken()) : '';

		$this->store()->saveConfig($userID, $data);
		show_json(LNG('tm.saved'), true);
	}

	/** 测试腾讯 CalDAV 连接 */
	public function tmTest() {
		KodUser::checkLogin();
		$this->store()->initTables();
		$in = $this->in;
		$server = trim((string)_get($in, 'server', 'cal.meeting.tencent.com'));
		$calUser = trim((string)_get($in, 'calUser', ''));
		$pass = (string)_get($in, 'calPass', '');
		$existing = $this->store()->getConfig(KodUser::id());
		if (($pass === '' || $pass === self::PASS_PLACEHOLDER) && $existing) {
			$pass = $this->decryptSecret(_get($existing, 'calPassEnc', ''));
		}
		$path = trim((string)_get($in, 'calPath', $existing ? _get($existing, 'calPath', '') : ''));
		if ($server === '' || $calUser === '' || $pass === '') { show_json(LNG('tm.needCreds'), false); }

		$fetcher = $this->loadLibNew('CalDavFetcher', array($this, $server, $calUser, $pass, $path));
		$r = $fetcher->test();
		if (!empty($r['ok'])) { show_json(LNG('tm.testOk'), true); }
		show_json(LNG('tm.testFail') . ': ' . _get($r, 'error', '?'), false);
	}

	/** 立即同步(本人; 同步执行). trigger=manual(按钮) / cron(定时自调) */
	public function tmSync() {
		KodUser::checkLogin();
		$this->store()->initTables();
		if (function_exists('ignore_timeout')) { ignore_timeout(); }
		@set_time_limit(0);
		$trigger = (trim((string)_get($this->in, 'trigger', '')) === 'cron') ? 'cron' : 'manual';
		$stats = $this->tmEngine()->syncCurrent($trigger);
		if (!empty($stats['error'])) { show_json(LNG('tm.syncFail') . ': ' . $stats['error'], false); }
		$msg = sprintf(LNG('tm.syncDone'), (int)_get($stats, 'created', 0), (int)_get($stats, 'updated', 0),
			(int)_get($stats, 'deleted', 0), (int)_get($stats, 'total', 0));
		show_json($msg, true);
	}

	/** 本人同步状态 */
	public function tmStatus() {
		KodUser::checkLogin();
		$this->store()->initTables();
		$userID = KodUser::id();
		$c = $this->store()->getConfig($userID);
		show_json(array(
			'enabled'    => $c ? (int)$c['enabled'] : 0,
			'lastSync'   => $c ? (int)$c['lastSync'] : 0,
			'lastResult' => $c ? $c['lastResult'] : '',
			'active'     => $this->store()->activeCount($userID),
		), true);
	}

	/**
	 * CLI/cron: 遍历所有已启用用户, 以各自 syncToken 经 HTTP 自调 tmSync(在本人身份下同步).
	 * 仅 CLI 或 root 可调.
	 */
	/** 同步全部启用用户(各自身份, 经 HTTP 自调 tmSync); 返回 array(done,skip). 供守护进程与 cron 复用 */
	private function runAllEnabled() {
		$base = defined('APP_HOST') ? rtrim(APP_HOST, '/') : '';
		$done = 0; $skip = 0;
		foreach ($this->store()->enabledConfigs() as $c) {
			$tok = $this->decryptSecret(_get($c, 'syncToken', ''));
			if (!$tok || !function_exists('url_request')) { $skip++; continue; }
			$url = $base . '/index.php?plugin/calDav/tmSync&accessToken=' . rawurlencode($tok) . '&trigger=cron';
			url_request($url, 'POST', array('accessToken' => $tok, 'trigger' => 'cron'), false, false, true, 180);
			$done++;
		}
		return array('done' => $done, 'skip' => $skip);
	}

	/** cron/sidecar: 同步一次全部启用用户(CLI 放行; web 需 root) */
	public function tmSyncCli() {
		if (PHP_SAPI !== 'cli' && !KodUser::isRoot()) { show_json('forbidden', false); }
		$this->store()->initTables();
		if (function_exists('ignore_timeout')) { ignore_timeout(); }
		@set_time_limit(0);
		$r = $this->runAllEnabled();
		write_log("[calDav] tmSyncCli done={$r['done']} skip={$r['skip']}", 'calDav');
		show_json("triggered={$r['done']} skipped={$r['skip']}", true);
	}

	// ---- 密钥(腾讯密码 / syncToken 加密存储) ----

	public function encryptSecret($plain) {
		if ($plain === '' || $plain === null) { return ''; }
		if (class_exists('Mcrypt')) { return Mcrypt::encode($plain, $this->secretKey(), 0); }
		return base64_encode($plain);
	}
	public function decryptSecret($enc) {
		if ($enc === '' || $enc === null) { return ''; }
		if (class_exists('Mcrypt')) {
			$v = Mcrypt::decode($enc, $this->secretKey());
			if ($v !== false && $v !== null && $v !== '') { return $v; }
		}
		$d = base64_decode($enc, true);
		return $d !== false ? $d : '';
	}
	private function secretKey() {
		$systemPass = (class_exists('Model')) ? Model('SystemOption')->get('systemPassword') : '';
		return substr(md5('kodbox_caldav_tm_' . $systemPass), 0, 16);
	}

	// ============================ 工具 ============================

	/** 读取配置(含默认值兜底) */
	public function cfg($key = null, $default = null) {
		if ($this->configCache === null) {
			$saved = $this->getConfig();
			if (!is_array($saved)) { $saved = array(); }
			$this->configCache = array_merge($this->configDefault, $saved);
		}
		if ($key === null) { return $this->configCache; }
		$val = _get($this->configCache, $key, null);
		if ($val === null || $val === '') {
			if ($default !== null) { return $default; }
			return _get($this->configDefault, $key, $default);
		}
		return $val;
	}

	public function isOpen() {
		return intval($this->cfg('isOpen', 1)) === 1;
	}

	/** 当前用户名(用于 principal displayname) */
	public function userName() {
		$n = Session::get('kodUser.name');
		return $n ? $n : 'kodbox';
	}

	/** 项目日历显示名(前缀 + 名称) */
	public function calName($project) {
		$prefix = (string)$this->cfg('calendarNamePrefix', '');
		return $prefix . (string)_get($project, 'name', 'Calendar');
	}

	/** 按项目轮转分配颜色 */
	public function colorFor($projectID) {
		$colors = $this->defaultColors();
		if (empty($colors)) { return ''; }
		$idx = abs(crc32((string)$projectID)) % count($colors);
		return $colors[$idx];
	}
	private function defaultColors() {
		$raw = (string)$this->cfg('defaultColors', '');
		$arr = array();
		foreach (explode(',', $raw) as $c) {
			$c = trim($c);
			if ($c !== '') { $arr[] = $c; }
		}
		return $arr;
	}

	/**
	 * 生成订阅 token: 与 kodbox accessToken 同款密钥, TTL 取配置(天)以便长期订阅.
	 * 兜底用核心 accessToken()(30 天).
	 */
	public function accessToken() {
		if (!KodUser::isLogin()) { return ''; }
		$days = max(1, (int)$this->cfg('tokenTtlDays', 365));
		if (class_exists('Mcrypt') && class_exists('Session') && class_exists('Model')) {
			try {
				$systemPass = Model('SystemOption')->get('systemPassword');
				$key = substr(md5('kodbox_' . $systemPass), 0, 15);
				$sign = Session::sign();
				if ($sign) { return Mcrypt::encode($sign, $key, 86400 * $days); }
			} catch (Exception $e) {}
		}
		return Action('user.index')->accessToken();
	}

	// ---- lib 单例 ----

	public function client() { return $this->loadLib('KodProjectClient'); }
	public function ics()    { return $this->loadLib('IcsBuilder'); }
	public function server() { return $this->loadLib('CalDavServer'); }
	public function store()    { return $this->loadLib('TmStore'); }
	public function tmEngine() { return $this->loadLib('TmSync'); }

	/** 载入 lib 类并以给定参数实例化(非单例); 用于需要构造参数的类(如 CalDavFetcher) */
	public function loadLibNew($file, $args = array()) {
		$path = $this->pluginPath . 'lib/' . $file . '.class.php';
		if (is_file($path)) { include_once($path); }
		$parts = explode('/', $file);
		$class = end($parts);
		if (!class_exists($class)) { return null; }
		$rc = new ReflectionClass($class);
		return $rc->newInstanceArgs($args);
	}

	/** 载入 lib 下的类并实例化(单例), 构造函数收到 $plugin */
	public function loadLib($file, $class = '') {
		static $cache = array();
		if (!$class) {
			$parts = explode('/', $file);
			$class = end($parts);
		}
		if (isset($cache[$class])) { return $cache[$class]; }
		$path = $this->pluginPath . 'lib/' . $file . '.class.php';
		if (is_file($path)) { include_once($path); }
		if (!class_exists($class)) { return null; }
		$cache[$class] = new $class($this);
		return $cache[$class];
	}
}

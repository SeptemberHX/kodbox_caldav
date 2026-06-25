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
		// subscribe 仅用于展示(onGetConfig 每次按当前用户重建), 不持久化其 HTML/token
		if (is_array($config)) { unset($config['subscribe']); }
		return $config;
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
		return $formData;
	}

	/** 生成订阅区 HTML(当前用户专属) */
	private function buildSubscribeHtml() {
		if (!KodUser::isLogin()) {
			return "<div class='info-alert info-alert-orange p-10'>" . LNG('calDav.ui.loginFirst') . "</div>";
		}
		if (!$this->isOpen()) {
			return "<div class='info-alert info-alert-red p-10'>" . LNG('calDav.ui.notOpen') . "</div>";
		}
		$base = defined('APP_HOST') ? rtrim(APP_HOST, '/') : '';
		$root = $base . '/index.php/caldav';
		$enc  = rawurlencode($this->accessToken());

		$allHttps    = $root . '/all.ics?accessToken=' . $enc;
		$allWebcal   = preg_replace('#^https?://#i', 'webcal://', $allHttps);
		$caldavToken = $root . '/t/' . $enc . '/';
		$caldavBasic = $root . '/';

		$h  = "<div class='info-alert info-alert-blue p-10 align-left can-select can-right-menu mb-10'>";
		$h .= "<div class='mb-10'><b>" . LNG('calDav.ui.webcalTitle') . "</b></div>";
		$h .= "<div style='font-size:12px;color:#999;margin-bottom:6px'>" . LNG('calDav.ui.webcalHelp') . "</div>";
		$h .= $this->linkRow(LNG('calDav.ui.allCalendars') . ' · webcal', $allWebcal);
		$h .= $this->linkRow(LNG('calDav.ui.allCalendars') . ' · https', $allHttps);
		$h .= "<div style='font-size:12px;color:#999;margin-top:6px'>" . LNG('calDav.ui.perProjectHint')
			. " <code style='font-size:11px'>" . htmlspecialchars($root, ENT_QUOTES) . "/calendars/&lt;projectId&gt;.ics?accessToken=…</code></div>";
		$h .= "</div>";

		$h .= "<div class='info-alert info-alert-green p-10 align-left can-select can-right-menu'>";
		$h .= "<div class='mb-10'><b>" . LNG('calDav.ui.caldavTitle') . "</b></div>";
		$h .= "<div style='font-size:12px;color:#999;margin-bottom:6px'>" . LNG('calDav.ui.caldavHelp') . "</div>";
		$h .= $this->linkRow(LNG('calDav.ui.serverUrl') . ' · ' . LNG('calDav.ui.usePwd'), $caldavBasic);
		$h .= $this->linkRow(LNG('calDav.ui.serverUrl') . ' · token', $caldavToken);
		$h .= "<div style='font-size:12px;color:#999;margin-top:6px'>" . LNG('calDav.ui.username')
			. ": <b>" . htmlspecialchars($this->userName(), ENT_QUOTES) . "</b></div>";
		$h .= "</div>";

		return $h;
	}

	/** 单行: 标签 + 只读输入框 + 内联复制按钮 */
	private function linkRow($label, $url) {
		$u    = htmlspecialchars($url, ENT_QUOTES);
		$lbl  = htmlspecialchars($label, ENT_QUOTES);
		$copy = htmlspecialchars(LNG('calDav.ui.copy'), ENT_QUOTES);
		return "<div style='margin:6px 0'>"
			. "<div style='font-size:12px;color:#999'>" . $lbl . "</div>"
			. "<input type='text' readonly value=\"" . $u . "\" onclick='this.select()' "
			. "style='width:72%;max-width:560px;font-family:monospace;font-size:12px;padding:5px 7px;border:1px solid #ddd;border-radius:4px;vertical-align:middle'/> "
			. "<span class='kui-btn kui-btn-blue' style='cursor:pointer;padding:5px 12px;vertical-align:middle' "
			. "onclick=\"var i=this.previousElementSibling;while(i&&i.tagName!=='INPUT')i=i.previousElementSibling;"
			. "if(i){i.select();try{document.execCommand('copy')}catch(e){}}\">" . $copy . "</span>"
			. "</div>";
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

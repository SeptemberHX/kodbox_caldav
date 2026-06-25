<?php
return array(
	// 元信息
	'calDav.meta.name'  => 'CalDAV 日历',
	'calDav.meta.title' => 'CalDAV / ICS 任务日历',
	'calDav.meta.desc'  => '把当前用户在「项目/任务」中的任务，以标准 CalDAV 账户或 webcal/ICS 订阅的形式提供给 Apple 日历、Thunderbird、DAVx5、Outlook、Google 日历等客户端。运行在 kodbox 内、以登录用户身份取数，无需在外部保存 kodbox 用户名/密码。',

	// 配置-分组
	'calDav.cfg.tabSubscribe' => '订阅链接',
	'calDav.cfg.tabFilter'   => '范围与过滤',
	'calDav.cfg.tabDisplay'  => '显示',
	'calDav.cfg.tabAdvanced' => '高级',
	'calDav.cfg.tabAuth'     => '使用权限',

	// 配置项
	'calDav.cfg.isOpen'     => '开启服务',
	'calDav.cfg.isOpenDesc' => '关闭后所有 CalDAV / 订阅链接将停止响应。',

	'calDav.cfg.pastMonths'     => '过去月数',
	'calDav.cfg.pastMonthsDesc' => '仅包含最近 N 个月内（含未来范围）的任务，用于控制日历体积。0 表示不限制过去。',
	'calDav.cfg.futureMonths'     => '未来月数',
	'calDav.cfg.futureMonthsDesc' => '包含未来 N 个月内的任务。0 表示不限制未来。',
	'calDav.cfg.completedAgeMonths'     => '已完成任务保留月数',
	'calDav.cfg.completedAgeMonthsDesc' => '已完成且完成时间早于 N 个月前的任务将被过滤掉。',

	'calDav.cfg.calendarNamePrefix'     => '日历名前缀',
	'calDav.cfg.calendarNamePrefixDesc' => '可选；会拼接在每个项目日历名称之前。',
	'calDav.cfg.timezone'     => '时区',
	'calDav.cfg.timezoneDesc' => '生成事件时使用的时区，默认 Asia/Shanghai（东八区）。',
	'calDav.cfg.defaultColors'     => '默认配色',
	'calDav.cfg.defaultColorsDesc' => '逗号分隔的十六进制颜色，按项目轮转分配日历颜色。',

	'calDav.cfg.tokenTtlDays'     => '订阅令牌有效期(天)',
	'calDav.cfg.tokenTtlDaysDesc' => '订阅链接内 token 的有效天数，默认 365；过期后到本页面重新获取链接即可。',

	'calDav.tips.line1' => '在左侧主菜单打开「CalDAV 日历」即可获取你的订阅 / 账户链接。',
	'calDav.tips.line2' => 'webcal/ICS 链接为只读单向订阅，免密码；完整 CalDAV 账户可用 kodbox 用户名+密码登录。',
	'calDav.tips.line3' => '若服务器为 Apache 且认证头丢失，请参考 readme 配置 .htaccess。',

	// 前端 UI
	'calDav.ui.title'         => 'CalDAV 日历',
	'calDav.ui.subTitle'      => '把你的任务订阅到日历客户端',
	'calDav.ui.loading'       => '加载中…',
	'calDav.ui.loginFirst'    => '请先登录后再查看你的订阅链接。',
	'calDav.ui.perProjectHint'=> '单个项目订阅按此格式（projectId 见各项目）：',
	'calDav.ui.notOpen'       => '插件服务未开启，请在「范围与过滤」中打开「开启服务」。',
	'calDav.ui.empty'         => '未获取到项目数据，请确认已安装并启用「项目/任务」插件，且你有项目任务。',
	'calDav.ui.allCalendars'  => '全部项目（合并）',
	'calDav.ui.perProject'    => '各项目订阅',
	'calDav.ui.webcalTitle'   => 'webcal / ICS 订阅（只读，免密码）',
	'calDav.ui.caldavTitle'   => '完整 CalDAV 账户（只读）',
	'calDav.ui.serverUrl'     => '服务器地址',
	'calDav.ui.username'      => '用户名',
	'calDav.ui.password'      => '密码',
	'calDav.ui.usePwd'        => '你的 kodbox 登录密码',
	'calDav.ui.copy'          => '复制',
	'calDav.ui.copied'        => '已复制',
	'calDav.ui.regen'         => '刷新链接',
	'calDav.ui.openInClient'  => '在日历中打开',
	'calDav.ui.webcalHelp'    => '复制链接到 Outlook / Google 日历 / Apple 日历（订阅）/ Thunderbird 即可订阅。',
	'calDav.ui.caldavHelp'    => '在 DAVx5 / Apple 日历 / Thunderbird 中新建 CalDAV 账户，填入以下服务器地址与 kodbox 用户名密码。当前为只读：日历端的新建/修改/删除不会写回 kodbox（任务请在 kodbox 内编辑）。',
);

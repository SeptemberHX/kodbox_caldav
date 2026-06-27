CREATE TABLE IF NOT EXISTS `plugin_caldav_tm_config` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `userID` bigint(20) unsigned NOT NULL DEFAULT '0' COMMENT '所属用户',
  `server` varchar(255) NOT NULL DEFAULT '' COMMENT '腾讯会议 CalDAV 服务器',
  `calUser` varchar(255) NOT NULL DEFAULT '' COMMENT 'CalDAV 用户名',
  `calPassEnc` text COMMENT 'CalDAV 密码(Mcrypt 加密)',
  `calPath` varchar(255) NOT NULL DEFAULT '' COMMENT '可选 CalDAV 路径',
  `daysAhead` int(11) NOT NULL DEFAULT '30' COMMENT '向后同步天数',
  `daysBack` int(11) NOT NULL DEFAULT '0' COMMENT '向前同步天数',
  `projectID` varchar(64) NOT NULL DEFAULT '' COMMENT '目标项目ID',
  `parentTaskID` varchar(64) NOT NULL DEFAULT '0' COMMENT '父任务ID(0=项目下)',
  `taskTag` varchar(64) NOT NULL DEFAULT '' COMMENT '任务标题标签',
  `includeLink` tinyint(1) NOT NULL DEFAULT '1' COMMENT '描述含会议链接',
  `autoDelete` tinyint(1) NOT NULL DEFAULT '1' COMMENT '会议删除时删任务',
  `enabled` tinyint(1) NOT NULL DEFAULT '0' COMMENT '启用同步',
  `syncToken` text COMMENT '用户 accessToken(加密, 供 cron 以本人身份触发)',
  `lastSync` int(11) unsigned NOT NULL DEFAULT '0' COMMENT '上次同步时间',
  `lastResult` varchar(255) NOT NULL DEFAULT '' COMMENT '上次同步结果',
  `updateTime` int(11) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `userID` (`userID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='calDav 腾讯会议同步-每用户配置';

CREATE TABLE IF NOT EXISTS `plugin_caldav_tm_state` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `userID` bigint(20) unsigned NOT NULL DEFAULT '0' COMMENT '所属用户',
  `meetingKey` varchar(191) NOT NULL DEFAULT '' COMMENT '会议ID或UID',
  `eventUid` varchar(255) NOT NULL DEFAULT '' COMMENT '事件UID',
  `taskID` varchar(64) NOT NULL DEFAULT '' COMMENT '对应 KodBox 任务ID',
  `eventHash` varchar(64) NOT NULL DEFAULT '' COMMENT '事件内容哈希',
  `startTime` int(11) unsigned NOT NULL DEFAULT '0',
  `endTime` int(11) unsigned NOT NULL DEFAULT '0',
  `status` varchar(16) NOT NULL DEFAULT 'active' COMMENT 'active/deleted',
  `lastSync` int(11) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_user_key` (`userID`,`meetingKey`),
  KEY `userID` (`userID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='calDav 腾讯会议同步-状态';

CREATE TABLE IF NOT EXISTS `plugin_caldav_tm_log` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `userID` bigint(20) unsigned NOT NULL DEFAULT '0' COMMENT '所属用户',
  `syncTime` int(11) unsigned NOT NULL DEFAULT '0' COMMENT '同步时间',
  `triggerBy` varchar(16) NOT NULL DEFAULT '' COMMENT '触发方式 manual/cron',
  `ok` tinyint(1) NOT NULL DEFAULT '1' COMMENT '是否成功',
  `created` int(11) NOT NULL DEFAULT '0',
  `updated` int(11) NOT NULL DEFAULT '0',
  `deleted` int(11) NOT NULL DEFAULT '0',
  `total` int(11) NOT NULL DEFAULT '0',
  `message` varchar(255) NOT NULL DEFAULT '' COMMENT '错误/说明',
  PRIMARY KEY (`id`),
  KEY `userID` (`userID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='calDav 腾讯会议同步-历史';

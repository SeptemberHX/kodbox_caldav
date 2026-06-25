DROP TABLE IF EXISTS "plugin_caldav_tm_config";
CREATE TABLE "plugin_caldav_tm_config" (
  "id" integer NOT NULL PRIMARY KEY AUTOINCREMENT,
  "userID" integer NOT NULL DEFAULT 0,
  "server" varchar(255) NOT NULL DEFAULT '',
  "calUser" varchar(255) NOT NULL DEFAULT '',
  "calPassEnc" text,
  "calPath" varchar(255) NOT NULL DEFAULT '',
  "daysAhead" integer NOT NULL DEFAULT 30,
  "daysBack" integer NOT NULL DEFAULT 0,
  "projectID" varchar(64) NOT NULL DEFAULT '',
  "parentTaskID" varchar(64) NOT NULL DEFAULT '0',
  "taskTag" varchar(64) NOT NULL DEFAULT '',
  "includeLink" integer NOT NULL DEFAULT 1,
  "autoDelete" integer NOT NULL DEFAULT 1,
  "enabled" integer NOT NULL DEFAULT 0,
  "syncToken" text,
  "lastSync" integer NOT NULL DEFAULT 0,
  "lastResult" varchar(255) NOT NULL DEFAULT '',
  "updateTime" integer NOT NULL DEFAULT 0
);
CREATE UNIQUE INDEX "idx_plugin_caldav_tm_config_userID" ON "plugin_caldav_tm_config" ("userID");

DROP TABLE IF EXISTS "plugin_caldav_tm_state";
CREATE TABLE "plugin_caldav_tm_state" (
  "id" integer NOT NULL PRIMARY KEY AUTOINCREMENT,
  "userID" integer NOT NULL DEFAULT 0,
  "meetingKey" varchar(191) NOT NULL DEFAULT '',
  "eventUid" varchar(255) NOT NULL DEFAULT '',
  "taskID" varchar(64) NOT NULL DEFAULT '',
  "eventHash" varchar(64) NOT NULL DEFAULT '',
  "startTime" integer NOT NULL DEFAULT 0,
  "endTime" integer NOT NULL DEFAULT 0,
  "status" varchar(16) NOT NULL DEFAULT 'active',
  "lastSync" integer NOT NULL DEFAULT 0
);
CREATE UNIQUE INDEX "idx_plugin_caldav_tm_state_key" ON "plugin_caldav_tm_state" ("userID","meetingKey");
CREATE INDEX "idx_plugin_caldav_tm_state_user" ON "plugin_caldav_tm_state" ("userID");

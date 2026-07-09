# calDav —— KodBox 任务日历插件（CalDAV / ICS 订阅）

把当前登录用户在 **「项目 / 任务」** 里的任务，以标准 **CalDAV 账户** 或 **webcal / ICS 订阅** 的形式
提供给 Apple 日历、Thunderbird、DAVx5、Outlook、Google 日历等客户端。

插件运行在 KodBox 进程内，以**登录用户身份**直接取数，**不再需要在外部保存 KodBox 用户名 / 密码**
（这是相对 `legacy-python/` 独立服务器实现的最大改进）。

> **前置依赖**：需先在 KodBox 安装并启用官方 **「项目 / 任务（project）」** 插件——它是本插件的
> 任务数据来源（通过 `plugin/project/taskListSelf` 取数）。没有它日历会是空的。

## 安装

**方式一：下载发布包（推荐）**

1. 从 [Releases](https://git.hxgpark.com/SeptemberHX/KodBox_CalDAV/releases) 下载 `calDav.zip`。
2. 解压到 KodBox 的 `plugins/` 目录下（解压后应得到 `plugins/calDav/`）。
3. 进入「应用中心 / 插件」启用 **CalDAV 日历**，刷新页面即可。

> 文件夹名必须是 `calDav`（与插件 id 一致），不要改名。

**方式二：从源码安装**

把仓库内的插件文件软链或复制为 `plugins/calDav`（注意目录名必须是 `calDav`）：

```bash
ln -s /path/to/KodBox_CalDAV /path/to/kodbox/plugins/calDav
```

> 直接 `git clone` 会得到 `KodBox_CalDAV/` 目录，名字与 id(`calDav`) 不符、无法加载，请按上面改名/软链。

## 打包发布（维护者）

```bash
./build.sh        # 生成 dist/calDav.zip(顶层即 calDav/，仅含运行文件)
```

打 tag 后到 GitHub/Gitea 新建 Release，上传 `dist/calDav.zip` 即可。

## 使用

登录 KodBox 后，打开本插件的**设置**（应用中心 → CalDAV 日历 → 设置），第一个分组
**「订阅链接」** 会列出当前登录用户专属的链接（含 token，可一键复制）：

- **webcal / ICS 订阅链接**（只读、免密码）：整合日历 `all.ics`；
  复制到 Outlook / Google 日历 / Apple 日历（订阅）/ Thunderbird 即可。单个项目按
  `…/caldav/calendars/<projectId>.ics?accessToken=…` 格式订阅。
- **完整 CalDAV 账户地址**：
  - 根地址 + **KodBox 用户名和密码** 登录；
  - 或路径内带 token 的地址（免密码），可直接填入 DAVx5 / Apple 日历 / Thunderbird。

> 链接按登录用户即时生成：谁打开设置，看到的就是谁的日历。

## 端点（基址 `index.php/caldav/`）

| 方法 | 路径 | 说明 |
|------|------|------|
| GET | `/caldav/all.ics?accessToken=<token>` | 合并全部项目（webcal 订阅） |
| GET | `/caldav/calendars/<projectId>.ics?accessToken=<token>` | 单项目（webcal 订阅） |
| GET | `/caldav/calendars/<projectId>/<taskId>.ics` | 单个事件（已删除→410） |
| PROPFIND | `/caldav/` `/caldav/principals/` `/caldav/calendars/` `/caldav/calendars/<id>/` | CalDAV 发现 / 列表 |
| REPORT | `/caldav/calendars/<id>/` | `calendar-query` / `calendar-multiget` |

**认证**三选一：`?accessToken=`（核心自动登录）、路径内 token `/caldav/t/<token>/…`（免密码）、
HTTP Basic（KodBox 用户名 + 密码，密码处也可填 token）。token 由本页面生成，有效期见配置
`tokenTtlDays`（默认 365 天）；过期后回到本页面重新获取链接即可。

## 配置项

| 配置 | 默认 | 说明 |
|------|------|------|
| 开启服务 | 开 | 关闭后所有链接停止响应 |
| 过去 / 未来月数 | 6 / 6 | 仅包含时间落在该范围内的任务（0 = 不限） |
| 已完成保留月数 | 2 | 完成时间早于 N 个月前的已完成任务被过滤（0 = 不过滤） |
| 时区 | Asia/Shanghai | 生成全天事件日期与提醒时刻所用时区 |
| 默认配色 | 10 色 | 逗号分隔，按项目轮转分配 |
| 订阅令牌有效期(天) | 365 | 订阅链接 token 的有效天数 |

## 腾讯会议同步（可选）

把你的腾讯会议日程同步成 KodBox 任务（运行在插件内、以你本人身份创建任务；功能移植自独立工具
`TencentMeeting_KodBox`）。

1. 打开插件设置 →「腾讯会议」分组，填写你的腾讯会议 **CalDAV 账号**（服务器默认
   `cal.meeting.tencent.com`，用户名形如 `Cal_xxx@cal.meeting.tencent.com`），选择**目标项目**与
   同步范围，点「测试连接」确认可达。凭据每用户各自、加密存储、不回显。
2. 点「立即同步」：从腾讯拉取范围内会议 → 在所选项目下创建/更新任务（按会议ID去重，带开始/结束
   时间与提醒）；会议从日历消失时按策略删除对应任务。
3. **后台定时**：勾选「启用定时同步」并保存。定时触发在**部署侧**配置（插件本身不常驻进程）。
   **推荐**：在 `docker-compose.yml` 加一个每 15 分钟触发一次的 cron 边车容器（与主服务同镜像、
   `restart: always`，重启自动恢复）：
   ```yaml
   caldav-cron:
     image: kodcloud/kodbox
     restart: always
     depends_on: [app]
     env_file: [db.env]
     environment: [MYSQL_HOST=db, REDIS_HOST=redis]
     volumes: ["./site:/var/www/html"]
     networks: [my_custom_network]
     entrypoint: ["sh","-lc","sleep 30; while true; do php /var/www/html/index.php 'plugin/calDav/tmSyncCli' >/dev/null 2>&1; sleep 900; done"]
   ```
   或用宿主 / 容器的系统 crontab（等效）：
   ```bash
   */15 * * * * docker exec <app容器> php /var/www/html/index.php "plugin/calDav/tmSyncCli"
   ```
   > `tmSyncCli` 对 CLI 放行、无需 accessToken，内部再以各启用用户的令牌分别同步。

> 单向只读：仅「腾讯 → KodBox」拉取，不回写腾讯。

## 行为说明

- **只读**：webcal 订阅与完整 CalDAV 账户均为只读 / 单向。日历客户端可查看任务，但在日历端
  新建 / 修改 / 删除事件不会写回 kodbox（写操作返回 `405`）；任务请在 kodbox 内编辑。


- **定时事件**（任务设置了具体时间）以 UTC 输出绝对时间；**全天 / 仅日期任务**用 `VALUE=DATE`
  且结束日为次日（RFC5545），「哪一天」按配置时区计算。
- **提醒（VALARM）** 按任务优先级分档：紧急/非常紧急 → 多次提醒且 `AUDIO`；普通 → 15/60 分钟；
  较低 → 60 分钟；未设置 → 15 分钟。全天事件的提醒固定在事件当天（或之前）**09:00**（配置时区）。
- 任务描述的 HTML 会转换为纯文本；看板分组（列）不会作为事件输出。

## 自动发现（只填域名）与反向代理

KodBox 把 CalDAV 挂在子路径 `…/index.php/caldav/`，而很多客户端（尤其**华为日历**）做自动发现时
会直接对**域名根**发 PROPFIND、或不跟随跨路径的 `.well-known` 301 —— 于是「只填域名」连不上
（kodbox 对域名根的 PROPFIND 直接 405、对 `/.well-known/caldav` 直接 404）。

**方式 A：客户端直接填完整地址（最省事）**
- 账号密码：`https://<域名>/index.php/caldav/` + KodBox 用户名/密码
- 免密 token：`https://<域名>/index.php/caldav/t/<token>/`（token 见设置页）

即使使用完整地址，反代也必须透传 `Authorization` 头，否则 HTTP Basic 会一直 401：

```nginx
location / {
    proxy_pass http://kodbox-upstream;                    # 改成你的 kodbox 上游
    proxy_set_header Host $host;
    proxy_set_header X-Forwarded-Proto $scheme;
    proxy_set_header X-Real-IP $remote_addr;
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    proxy_set_header Authorization $http_authorization;   # 关键: 透传 Basic 认证
    proxy_set_header Accept-Encoding "";                  # 可选: 避免上游压缩影响调试/改写
    client_max_body_size 2000M;
}
```

> 注意：`proxy_set_header Accept-Encoding "";` 必须使用英文半角双引号，不要写成中文弯引号 `“”`。

**方式 B：仍使用 KodBox 域名，让「只填域名」也尽量可发现（华为友好）**
如果客户端只允许/倾向填写 `https://<域名>`，建议在 KodBox 反代中额外处理 `.well-known`
和域名根的 `PROPFIND/OPTIONS`。尽量使用**内部 rewrite/proxy**，不要只做 `301`；不少移动端会在
`PROPFIND` 跳转后丢失认证或直接不跟随跳转。

```nginx
# CalDAV/CardDAV 自动发现：内部转到插件根，避免 301 后认证丢失
location = /.well-known/caldav {
    rewrite ^ /index.php/caldav/ break;
    proxy_pass http://kodbox-upstream;
    proxy_set_header Host $host;
    proxy_set_header X-Forwarded-Proto $scheme;
    proxy_set_header X-Real-IP $remote_addr;
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    proxy_set_header Authorization $http_authorization;
}

location = /.well-known/carddav {
    rewrite ^ /index.php/caldav/ break;
    proxy_pass http://kodbox-upstream;
    proxy_set_header Host $host;
    proxy_set_header X-Forwarded-Proto $scheme;
    proxy_set_header X-Real-IP $remote_addr;
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    proxy_set_header Authorization $http_authorization;
}

# 华为/鸿蒙等客户端可能直接对域名根 PROPFIND；根路径 GET 仍交给 KodBox 首页
location = / {
    if ($request_method = PROPFIND) { rewrite ^ /index.php/caldav/ break; }
    if ($request_method = OPTIONS)  { rewrite ^ /index.php/caldav/ break; }

    proxy_pass http://kodbox-upstream;
    proxy_set_header Host $host;
    proxy_set_header X-Forwarded-Proto $scheme;
    proxy_set_header X-Real-IP $remote_addr;
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    proxy_set_header Authorization $http_authorization;
}

location / {
    proxy_pass http://kodbox-upstream;
    proxy_set_header Host $host;
    proxy_set_header X-Forwarded-Proto $scheme;
    proxy_set_header X-Real-IP $remote_addr;
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    proxy_set_header Authorization $http_authorization;
    proxy_set_header Accept-Encoding "";
    proxy_buffering off;
    client_max_body_size 2000M;
}
```

上例里的 `kodbox-upstream` 可以是容器/内网地址，如 `http://192.168.1.135:8002`。
在这些带 `rewrite` 的 CalDAV 特殊 location 中，建议 `proxy_pass` 写成 `http://kodbox-upstream`
（不要带尾部 `/`），这样改写后的 URI 会按预期传给上游。

**方式 C：独立子域名把 CalDAV 放到「域名根」（复刻旧体验，可只填域名，最稳）**
在外部反向代理为 `caldav.<域名>` 建 vhost，根反代到插件基址，并用 `X-Caldav-Base` 让插件输出
根相对 href：
```nginx
server {
    listen 443 ssl;
    server_name caldav.hxgpark.com;
    # ssl_certificate ...;

    location = /.well-known/caldav {
        rewrite ^ /index.php/caldav/ break;
        proxy_pass http://kodbox-upstream;
        proxy_set_header Host kodbox.hxgpark.com;
        proxy_set_header X-Forwarded-Proto https;
        proxy_set_header Authorization $http_authorization;
        proxy_set_header X-Caldav-Base /;
    }
    location = /.well-known/carddav {
        rewrite ^ /index.php/caldav/ break;
        proxy_pass http://kodbox-upstream;
        proxy_set_header Host kodbox.hxgpark.com;
        proxy_set_header X-Forwarded-Proto https;
        proxy_set_header Authorization $http_authorization;
        proxy_set_header X-Caldav-Base /;
    }

    location / {
        proxy_pass http://kodbox-upstream;                   # 改成你的 kodbox 上游; 不带尾部 /
        proxy_set_header Host kodbox.hxgpark.com;            # 命中 kodbox vhost
        proxy_set_header X-Forwarded-Proto https;
        proxy_set_header Authorization $http_authorization;  # 关键: 透传认证
        proxy_set_header X-Caldav-Base /;                    # 让 href 为 /principals、/calendars …
        rewrite ^/(.*)$ /index.php/caldav/$1 break;          # 本域根 -> 插件基址
    }
}
```
客户端只填 `caldav.hxgpark.com` + 账号密码即可发现连接。

### 反代验证

配置完成后，可用 curl 验证（把用户名、地址替换成自己的）：

```bash
curl -k -u '用户名:密码' -X PROPFIND \
  -H 'Depth: 0' \
  -H 'Content-Type: application/xml; charset=utf-8' \
  --data '<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav"><d:prop><d:current-user-principal/><c:calendar-home-set/><d:resourcetype/></d:prop></d:propfind>' \
  https://<域名>/index.php/caldav/
```

正常应返回 `HTTP 207`，响应头包含 `DAV: 1, 2, 3, calendar-access`，XML 里包含
`calendar-home-set`。若完整地址正常、只填域名失败，继续验证：

```bash
curl -k -u '用户名:密码' -X PROPFIND -H 'Depth: 0' https://<域名>/
curl -k -u '用户名:密码' -X PROPFIND -H 'Depth: 0' https://<域名>/.well-known/caldav
```

这两条也应最终返回 `207` 或至少内部到达 `/index.php/caldav/`，不应返回 nginx 的 `405`。

## Apache 注意事项

部分 Apache 配置会丢失 `Authorization` 头，导致 HTTP Basic 认证失败。可在站点根目录的 `.htaccess`
加入（与内置 webdav 插件相同）：

```apache
RewriteEngine On
RewriteCond %{HTTP:Authorization} ^(.*)
RewriteRule .* - [e=HTTP_AUTHORIZATION:%1]
```

> 使用 webcal / ICS 订阅链接（`?accessToken=`）时不依赖该头，可免去此配置。

## 与 legacy-python/ 的关系

`legacy-python/` 是改造前的独立 Python（Flask）CalDAV 服务器，需要单独部署并在外部配置里保存
KodBox 账号密码。本插件以原生方式实现等价功能，归一化解析、iCalendar 生成与 CalDAV 协议逻辑
均移植自该实现，输出保持一致。该目录仅作参考 / 回归对比，运行时不再需要。

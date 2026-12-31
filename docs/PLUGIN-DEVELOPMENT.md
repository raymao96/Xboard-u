# Xboard-u 插件开发与管理页声明

管理员在「系统管理 → 插件管理」上传 ZIP，沿用现有卡片安装、启用、配置、升级和卸载。只安装自己审阅过、信任的 PHP 插件。插件在面板进程中运行，可按其实现访问面板数据。

配置与事件可参考[工单事件标记](plugin-examples/TicketMarker)，业务表格参考[公告分类](plugin-examples/NoticeCategory)，只读图表参考[流量趋势](plugin-examples/TrafficTrend)。[三个示例共四个可上传的包](plugin-examples/README.md)。支持范围及版本差异见[验收记录](plugin-examples/VERIFICATION.md)。

## 1. 包和生命周期

```text
TicketMarker/
├── config.json
└── Plugin.php
```

压缩包内使用一个插件目录。清单声明 `name`、`code`、`version`、`description`、`author`。`code` 使用小写字母、数字和下划线，`version` 使用三段数字。样例为 `type: "feature"`。目录名和命名空间采用插件代码的 StudlyCase，例如 `ticket_marker` 对应 `TicketMarker` 和 `Plugin\TicketMarker`。可附带 README.md。

入口类 `Plugin` 继承 `App\Services\Plugin\AbstractPlugin`。安装时写入清单默认配置。启用后的 `boot()` 可以注册监听器。下面的监听器仅用于演示如何取到已创建的工单和配置。

```php
namespace Plugin\TicketMarker;

use App\Models\Ticket;
use App\Services\Plugin\AbstractPlugin;

class Plugin extends AbstractPlugin
{
    public function boot(): void
    {
        $this->listen('ticket.create.after', function (Ticket $ticket): void {
            if ($this->getConfig('active')) {
                logger()->info('Ticket created', ['ticket_id' => $ticket->getKey()]);
            }
        });
    }
}
```

按需添加 `routes/api.php`、`routes/web.php`、控制器、`database/migrations/` 或命令。入口类已有 `install()`、`cleanup()`、`update($oldVersion, $newVersion)`、`filter()`、`registerCommands()` 和 `schedule()` 等扩展点。只使用钩子、命令或普通配置不会生成后台菜单。这些接口的实测范围见验收记录。

## 2. 普通配置

在 [config.json](plugin-examples/TicketMarker/config.json) 的 `config` 对象中按键声明字段。安装默认值用 `default`。编辑时，面板从 `GET /plugin/config?code=ticket_marker` 的每个字段读取 `value`，用 `POST /plugin/config` 提交 `code` 和完整的 `config` 值对象。两条路径均相对当前后台 API 前缀。插件无需实现配置保存路由。普通配置保存成功沿用只含 `message` 的响应。

| 字段 | 传值约定 |
| --- | --- |
| `string`、`text` | 单行和多行文本。可设置 `label`、`description`、`placeholder`、`required` |
| `number`、`percentage` | 数值。百分比 80% 传 `80`。手动清空数字框读作 `0`，百分比编辑限制到 0～100。已有的 `null` 未编辑时保留 |
| `boolean` | `true`、`1`、`"1"`、`"true"` 开启，`false`、`0`、`"0"`、`"false"` 关闭。未操作保留原值，主动切换后提交布尔值 |
| `select` | 推荐 `[{"value":"0","label":"零"}]`。按值和类型匹配，可用空字符串选项。亦支持键名到标签的对象映射 |
| `json` | 对象或数组初值转为可编辑文本。已是文本时保留原文，非空文本提交前检查 JSON 语法 |
| `yaml` | 通用代码编辑，可填写映射、序列和注释。面板不做订阅模板格式化，业务校验由插件负责 |

Xboard-u 还保留 `switch`、`textarea`、`integer` 别名。跨面板时优先用表中名称。普通配置和 CRUD 共用字段控件，支付网关的配置流程不变。

配置保存会整体写回。弹窗把管理列表中同一插件的配置键和本次读取对照。键不同会刷新声明并重读，仍不完整时不能保存。重新打开正在保存的插件会等待上次请求结束。只有当新读取完成后才可以编辑。

注意 PHP 和请求中间件的现有行为。未编辑的代码文本在浏览器提交前保持原样。两端保存时会裁剪首尾空白，空字符串可转为 `null`，再打开时可能显示 `default`。插件实例读取的合法 JSON 文本可以被解码为 PHP 数组，控制器经 `HasPluginConfig` 读取时可能仍是字符串。为同一业务选择明确的读取路径，不要把空字符串和末尾换行当作跨层恒定值。

## 3. 可选菜单和页面

```json
{
  "admin_menus": [
    {"id": "categories", "path": "categories", "title": "公告分类", "icon": "file-text"}
  ]
}
```

只有已安装且已启用的插件会提供入口。菜单项需要 `id`、`title`、`path`，可加 `icon`、`label`、`description`。Xboard-u 将有效项按声明顺序放在「系统管理 → 插件管理」之后。未知图标回退到插件图标，不增加父分组或全局搜索项。

管理端地址采用 `#/plugins/<code>/<path>`。路径区分大小写，可包含多级子路径。匹配时去掉首尾空白和斜杠。不要使用空段、`.`、`..`、外部地址、查询串或片段作为声明路径。重复菜单采用首个有效项，规范化后冲突的 CRUD 路径会提示错误。

- 只声明菜单时，点击后显示标题、描述和所属插件。
- 同路径有 `admin_crud` 时显示业务页，顶栏优先采用页面标题。
- 只声明 `admin_crud` 时可以直达该页。例如 `#/plugins/notice_category/summary` 没有侧栏入口。页面隐藏和只读按钮只控制展示，服务端仍须检查权限。
- 禁用或卸载后，管理端撤下入口并清除相关页面缓存。禁用保留业务数据。卸载的数据处理见第 6 节。普通用户前台没有插件管理或业务页面。

## 4. 业务表格和表单

[完整声明](plugin-examples/NoticeCategory/config.json)中 `admin_crud` 的每个键对应一个页面路径。支持以下字段。

| 声明 | 作用 |
| --- | --- |
| `title`、`description` | 页面标题和说明 |
| `columns` | 非空数组。每列声明 `key`、`title`，可选 `width`、`searchable`、`sortable`。支持 `string`、`number`、`boolean`、`datetime`、`tag` |
| `options` | `tag` 列使用带 `value`、`label` 的数组，`variant` 可选，未匹配时显示原值 |
| `actions` | 显式使用布尔值 `create`、`edit`、`delete`，按需开启 |
| `api.list` | 所有页面都需要的 GET 地址 |
| `api.save`、`form` | 开启新增或编辑才需要。新增默认值取 `form[key].value`，编辑取列表行中的全部表单字段 |
| `id_field` | 编辑或删除需要。与 `form` 字段分开。示例使用 `category_id` |
| `api.delete` | 删除需要的 POST 地址 |

只读或仅删除页面允许 `form` 缺省、`{}` 或 `[]`。不完整的表单只停用依赖它的操作。编辑需要列表行包含所有表单键，包括值为 `null` 的可空键。主键应唯一，使用安全整数或非空字符串。`0` 是有效主键，`"007"` 与 `"7"` 不同。超过 JavaScript 安全整数范围的标识请以字符串传输。相同类型且相同值的重复主键会使冲突行失去编辑和删除能力。

时间列支持数字、纯数字字符串及 ISO 8601 日期时间。数值小于 `1000000000000` 按秒，达到该值按毫秒，零表示 Unix 纪元起点。推荐传入含时区的 ISO 时间。显示按管理端本地时区，转换不会覆盖原始数据。

## 5. 业务接口与权限

清单的 `api` 地址使用相对后台前缀的路径。例如 `/plugin/notice_category/categories/fetch`。面板在当前站点部署路径下补一次 `/api/v2/{secure_path}`，附带管理员认证和语言信息。插件的 [routes/api.php](plugin-examples/NoticeCategory/routes/api.php) 需要注册完整的服务端路径，挂载 `admin` 和 `log` 中间件。插件加载器已提供 `api` 中间件及控制器命名空间。

[控制器示例](plugin-examples/NoticeCategory/Controllers/CategoryController.php)继承 `App\Http\Controllers\PluginController`。每次操作都要处理 `beforePluginAction()` 的错误返回，并检查用户权限、参数和数据范围。样例对写操作额外遵守站点已定义的 `notice-category.write` Gate。没有定义该 Gate 时使用管理员权限。不要把凭据、完整配置或工单正文写入日志。

Xboard-u 在 `GET /plugin/getPlugins` 的对应条目里补充 `admin_crud_availability`，按原页面键给出 `list`、`save`、`delete` 三个布尔值。此信息由面板生成，插件清单无需声明。面板按当前注册的 HTTP 方法、路由匹配顺序、有效中间件及处理器来源核验。推荐将控制器和方法放在插件包内。无法确认来源的闭包、共享实现、其他插件或面板内置处理器均不能用作本页接口。列表不可用会暂停该页请求，保存和删除各自独立。面板不会尝试改写路径或执行候选处理器。

### 数据格式

- 列表默认 `current=1&pageSize=20`。按声明可附加 `search`、`sort_field`、`sort_order=asc` 或 `desc`。未使用的参数省略。按筛选条件返回顶层 `{"data":[...],"total":21}`，`total` 为非负整数。排序需要稳定。
- 新增 POST 仅提交有值的表单字段。编辑 POST 提交原主键和表单字段。删除 POST 只提交原主键。仅供显示的列不混入请求。
- 在同一个管理端会话中，编辑或删除尚未完成时，关闭弹窗仍会保留该记录的写入状态。不同分页和筛选共享同一主键的状态，数字和字符串主键分开判断。重新编辑需要等写入结束并成功读到最新记录。读失败时先刷新列表。多人、跨标签同时写入的冲突由插件业务接口处理。
- 保存或删除成功后，面板按插件代码和列表地址刷新当前查询，并使其它页码、页长、搜索和排序下的同组结果过期。普通配置保存还会刷新本插件的其他业务页。

### 写入结果

| 响应 | Xboard-u 的处理 |
| --- | --- |
| HTTP 2xx 且 `status` 为 `success`，没有拒绝信号 | 成功。`data` 可为 `null`、布尔值或记录。允许 `message`、`error: null` 与额外字段 |
| HTTP 2xx、无 `status` 且 `data` 为 `true` | 成功。见示例 B 的新增 |
| HTTP 2xx 且 `status` 为 `fail`，业务 403 或校验 422 | 提示拒绝并保留输入。拒绝优先于 `data: true`。认证失效沿用面板登录流程 |
| 仅有消息、含义不明、响应解析失败、发出后连接中断、超时或 5xx | 保留草稿，先重查数据再决定是否提交，不自动重发 |

普通配置保存沿用原管理接口的成功约定。面板已确认业务写入成功但列表刷新失败时，重试只发列表 GET。离线时不排队提交，恢复联网后由管理员确认写入。

## 6. 插件只读图表

Xboard-u 从 v2.5.3 起支持插件只读图表。在 `config.json` 的 `admin_crud` 中为只读页面增加 `chart` 即可。沿用 `admin_menus` 的可选菜单、`api.list` 的 GET 路由、管理员权限和操作日志。安装包可参考[流量趋势](plugin-examples/TrafficTrend/README.md)和[完整声明](plugin-examples/TrafficTrend/config.json)。面板不自动添加统计菜单。

下面的对象就是 `admin_crud.traffic`。如需同一份数据的编辑页，请另声明一个普通表格页面。图表页的 `actions.create`、`actions.edit`、`actions.delete` 均不能为 `true`，即使没有声明表单或写入路由也一样。图表声明无效时只提示该页错误，列表地址不可用时暂停查询。未声明 `chart` 的表格沿用原行为。

```json
{
  "title": "流量趋势",
  "api": { "list": "/plugin/traffic_trend/daily" },
  "columns": [
    { "key": "date", "title": "日期", "type": "string" },
    { "key": "upload", "title": "上传流量", "type": "number" },
    { "key": "download", "title": "下载流量", "type": "number" },
    { "key": "total", "title": "总流量", "type": "number" }
  ],
  "chart": {
    "type": "line",
    "x_axis": "date",
    "series": ["upload", "download", "total"],
    "unit": "bytes",
    "date_range": true
  }
}
```

| 字段 | 约定 |
| --- | --- |
| `type` | 必填。`line` 折线、`bar` 柱状、`area` 面积。系列独立绘制，不堆叠 |
| `x_axis` | 必填。引用已有列键。日期图使用 `string` 列，按 `YYYY-MM-DD` 返回自然日 |
| `series` | 必填。引用一个或多个互不重复的 `number` 列，不含横轴。图例、颜色、提示按数组顺序，名称取列标题 |
| `unit` | 可选，整张图共用一个单位。`number` 为默认值。`bytes` 为非负整数字节，`currency` 为整数分，`percent` 直接传百分数。例如 `1073741824` 显示为 `1.00 GB`，`12530` 显示货币符号和 `125.30`，`85.6` 显示 `85.6%` |
| `date_range` | 可选布尔值，默认 `false`。分类图按返回顺序显示，日期图开启日期选择 |

### 取数与校验

每张图最多 90 个横轴点，三个系列的 30 日趋势也只算 30 个点。直接返回顶层 `data` 数组及整数 `total`，一次给全。数量不符、值无效或超过上限时会提示原因。面板不会自动拼接下一页或截取前 90 行。

- 分类图只传 `current=1&pageSize=90`。横轴接受非空白字符串和有限数字，允许数字 `0`。重名分类各自占一个点。超过 90 类时请在接口中先聚合或筛选。
- 日期图默认取面板统计时区最近 30 天，含今天。支持近 7 天、近 30 天、本月和自定义。传 `start_date`、`end_date`、`current=1` 和等于首尾在内天数的 `pageSize`。插件需校验日期、顺序、90 天限制及业务留存范围。建议按 `config('app.timezone')` 从首日零点查到结束日的次日零点之前，按自然日推进。
- 日期图有记录时按天升序，每天恰好一行。某天无记录时保留日期并把该天所有系列显式设为 `null`。全部日期都没有记录时返回 `{"data":[],"total":0}`。有真实上报但值为零时返回数字 `0`。缺字段、部分空值、全是空行、漏日、重复或乱序都会使本次图表无效。
- 系列传 JSON 数字，不传带引号的数字、布尔值或带单位的文字。分类图没有日期空档，所有系列都需有值。

三个面板统计日的示例请求为 `GET /plugin/traffic_trend/daily?current=1&pageSize=3&start_date=2026-12-25&end_date=2026-12-27`。以下响应依次表示真实零流量、当天没有上报、合计 40 字节。

```json
{
  "data": [
    { "date": "2026-12-25", "upload": 0, "download": 0, "total": 0 },
    { "date": "2026-12-26", "upload": null, "download": null, "total": null },
    { "date": "2026-12-27", "upload": 13, "download": 27, "total": 40 }
  ],
  "total": 3
}
```

### 统计范围与旧版表格

[示例控制器](plugin-examples/TrafficTrend/Controllers/TrafficController.php) 按 `v2_stat_server` 的 `record_type=d` 汇总所有节点原始上传、下载字节，不包含月统计，不乘计费倍率。今天的数值截至当前。示例按面板清理规则取保守的可查区间，可能短于 90 天。按 PHP 的月份进位规则分别从今天和上月最后一天减两个月，取两者中较晚日期的次日作为最早日期。超出范围返回实际可查起止日。

Xboard-u v2.5.2 忽略 `chart`，可用同一份 ZIP 打开四列只读表格。要维持旧版兼容，两个日期参数同时省略时使用默认区间，再按 `current`、`pageSize` 分页，`total` 仍是分页前行数。默认每页 20 行，示例兼容 10、20、50、100、500。旧版列表按原始字节数显示，空档显示横线。

图表缓存按插件、接口、页面和日期区分，沿用管理端 30 秒有效期。手动刷新主动读取，失败后不会用旧图代替新结果。配置修改、升级、禁用和卸载沿用已有插件缓存处理。

## 7. 更新与部署

管理端资源随面板一起部署一次。以后安装使用这些接口的插件，无需为每个插件重新构建管理端。用更高版本 ZIP 覆盖已安装插件时，管理接口保留原成功消息，并追加 `data.code` 便于刷新缓存。旧响应只有消息时，管理端会对照列表，无法唯一确认目标就清除插件业务查询。内置页面缓存保持不变。

### 部署面板

备份数据库和插件目录，按面板正常更新流程执行数据库迁移。`php artisan xboard:update` 已包含该步骤。手工部署至少执行一次 `php artisan migrate --force`，同步更新管理端资源并重载常驻进程。v2.5.2 在 `v2_plugins` 中新增两个可空字段，`migration_names` 记录迁移名，`pending_upgrade` 保存未完成的升级信息。面板迁移时应挂载现有插件目录，以便核对历史迁移。另有一张 `v2_plugin_installs` 表用于记录未完成的安装。安装完成后会删除对应的临时记录。v2.5.3 的图表支持沿用现有数据结构。

### 安装与重试

- 上传用户插件后点击“安装”，成功后默认禁用，按需启用。首次安装和卸载后换包重装都使用独立 PHP CLI 执行迁移与 `install()`，限时 45 秒，需要 `proc_open`。请勿在安装方法中依赖浏览器请求或登录会话。使用 Octane 时面板会请求重载本机工作进程。
- 如果初始化或后续迁移失败，修复原因后再次点击“安装”。面板会核对插件代码、已执行迁移的文件名、内容摘要及迁移记录 ID，只补跑尚未完成的迁移。也可以上传版本号更高的修正版，已执行的迁移文件须原样保留，后续修改另加迁移。
- 初始化已提交但重载失败时，插件保持停用。先检查服务再点“安装”，此时只重试重载。存在已执行的安装迁移时，需先完成安装并卸载，才能删除文件。
- 同一数据库连接上的事务性初始化写入和插件登记一起提交。把表结构变更放进迁移文件，让安装方法支持重试。数据库 DDL、跨连接写入和外部调用可能无法回滚。如果旧安装只留下迁移名且没有归属记录，需先根据备份、原始插件和日志核对，面板不会按名称自动认领或删除这些数据。

### 升级插件

- 先备份业务数据和插件。已安装插件支持更高版本 ZIP 覆盖，也可以手工换包后点击原有的“升级”。两种入口共用升级流程，首次上传仍需安装和启用。升级成功后沿用自动启用行为。
- 面板进程需要可用的 PHP CLI 和 `proc_open`。面板会校验包和历史迁移，停用已启用的旧版，在新文件就位后启动独立进程运行迁移、`update($oldVersion, $newVersion)` 和新版 `boot()`。升级命令限时 45 秒。面板收到成功结果后请求本机 Octane 重载，再恢复启用状态。其他面板实例及独立队列进程需要按部署方式同步代码并重载。
- 表结构变更放在 `database/migrations` 中。更新回调中的同连接事务性数据回填和插件版本一起提交。MySQL 的表结构变更、其他连接和外部服务调用不能靠该事务撤销。回调应支持安全重试。将长时间的业务任务与同步升级拆开。
- 包校验未通过时，已安装包及页面缓存保持不变。停用旧版或切换文件时发生错误，接口返回 HTTP 409 并刷新插件列表，请检查日志和实际状态。已登记的升级中断同样返回 HTTP 409，卡片显示“升级未完成”，列表条目附加 `upgrade_pending: true` 并保持 `need_upgrade: true`。请核对日志与数据后点击原来的“升级”，也可以重新上传相同文件。已提交的回填不会因启动或重载失败再次执行。相同版本但内容不同的包会被拒绝。需修订代码时请上传更高版本，保留已执行的迁移。
- ZIP 升级保留旧文件至本次升级成功，存放在 `plugins/.xboard-upgrades/`。手工换包需自行保留旧文件。卡片的版本号来自磁盘清单，验收时同时检查数据库、回调结果和实际业务请求。旧面板已登记为新版本但漏做的回填，需要插件作者通过更高版本补偿。

### 卸载插件

禁用可保留数据并撤下菜单。完整卸载会按逆序回滚本插件所有已执行迁移，可能永久删除业务数据。需要保留数据时请使用禁用。确认备份后再卸载，卸载后可单独删除文件。

迁移文件名全站唯一，建议包含插件代码。升级包应保留全部历史文件和可执行的 `public function down()`。旧安装只根据现存文件和迁移记录核对归属，已丢失的历史文件需要先从旧包恢复。迁移名冲突、记录不明、文件缺失或回滚失败时保留插件登记。先核对数据库和原始迁移，再重试卸载。已经成功回滚的迁移会被跳过。

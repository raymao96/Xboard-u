# 两个可以直接上传的插件示例

这三个 ZIP 在原版 XBoard 和 Xboard-u 使用同一份文件。管理员从「系统管理 → 插件管理 → 上传插件 (.zip)」上传，随后在原卡片安装和启用。面板不会扫描此文档目录。下载或解压 Xboard-u 不会安装示例。

| 文件 | 可读源码 | 使用场景 |
| --- | --- | --- |
| [ticket_marker-1.0.0.zip](packages/ticket_marker-1.0.0.zip) | [TicketMarker](TicketMarker) | 普通配置与一次工单事件。没有菜单、CRUD 或单独的配置保存路由 |
| [notice_category-1.0.0.zip](packages/notice_category-1.0.0.zip) | [NoticeCategory](NoticeCategory) | 普通配置、工单事件、一项「公告分类」菜单、编辑页和隐藏的只读页 |
| [notice_category-1.0.1.zip](packages/notice_category-1.0.1.zip) | [基础源码](NoticeCategory) 与 [升级差异](build.py) | 复用同一插件和数据表。编辑成功返回记录，删除改用连字符别名 |

## 试用

请在独立测试面板上操作。两个示例都监听 `ticket.create.after`。分别启用可单独观察各插件的回调。日志会记录工单编号、对象类型、测试标记和比例。标记请只填无敏感性的测试值。比例用于检查读回结果，不参与抽样。

1. 上传 A，安装并启用。打开「配置」，把标记改为 `A2`，比例改为 `0`，保持「记录事件」开启。用没有未关闭工单的普通账号提交工单，检查应用日志中的 `ticket.create.after`。关闭工单后依次禁用、启用插件，每次新建一张工单。按工单编号核对回调次数应为 1、0、1。侧栏始终没有新增项目。
2. 停用 A，上传 B 的 1.0.0 版并安装。迁移会新建独立表 `example_notice_categories` 并插入 21 条示例数据。请确认测试库没有同名表。样例不会改动站点公告。启用后从「系统管理 → 公告分类」操作，或在当前后台地址后访问 `#/plugins/notice_category/summary` 查看只读列表。
3. 在 B 卡片中将标记从 `B1` 改为 `B2`。再进入列表，检查应用日志 `notice_category.fetch` 的 `mark`。同一个列表可在只读页和编辑页用不同页长读取。样例接口验证每页最多 200 条。选择 500 会收到 422，换回 20 即可恢复。
4. 上传 B 的 1.0.1 版进行覆盖升级，或把同一包内的 `NoticeCategory/` 解到面板的 `plugins/` 下，再在插件卡片点击「升级」。两种方法任选其一。需要逐项复测时，每次先还原 1.0.0 的数据库、缓存和插件目录。已完成的版本不能重复覆盖。Xboard-u 安装或升级用户插件需要 PHP CLI 和 `proc_open`，中断恢复和卸载前备份见[更新与部署](../PLUGIN-DEVELOPMENT.md#6-更新与部署)。两端现有升级流程会启用插件，即使升级前已禁用。
5. Xboard-u 在安装和升级时会请求本机 Octane 重载。原版及其他常驻实例按部署方式重载，Octane 可使用 `php artisan octane:reload`。已有的浏览器页面重新读一次插件列表，确认编辑返回记录、删除实际请求 `/plugin/notice-category/categories/delete`。上传提示和卡片版本只能说明上传或磁盘状态。
6. 完成后可按原卡片操作停用、卸载并删除示例。B 的回滚迁移会删除示例表，先保留需要的数据。核对测试库和插件目录后再结束测试。

## 校验与复现

[SHA256SUMS](packages/SHA256SUMS) 与三个 ZIP 位于同一目录。Linux 下在 `packages` 中运行 `sha256sum -c SHA256SUMS`。Windows 下使用 `Get-FileHash -Algorithm SHA256 -LiteralPath <ZIP路径>` 逐项比对。

使用 Python 3.9 或更高版本，在项目根目录指定一个源码目录外的空输出目录。例如在 Linux 下执行以下命令。

```sh
output=$(mktemp -d)
python3 docs/plugin-examples/build.py "$output"
diff -u docs/plugin-examples/packages/SHA256SUMS "$output/SHA256SUMS"
```

[打包脚本](build.py) 使用标准库、固定文件顺序和时间戳。基础版直接使用各自目录中的文件。升级版在内存中修改版本号、声明删除地址、添加同一处理器的别名并替换编辑成功响应，保留原始删除路由。不需要按面板分别生成 ZIP。

参阅[插件作者说明](../PLUGIN-DEVELOPMENT.md)和[双端验收记录](VERIFICATION.md)。

# xboard-u

基于 [cedar2025/Xboard](https://github.com/cedar2025/Xboard) 的面板二次开发项目，搭配 [xboard-node-u](https://github.com/Toto0912/xboard-node-u) 使用。管理端和用户端界面均已开源。

## 最新版本

<!-- 此处只保留最新版本的更新摘要。各版本的详细功能和升级步骤写入《v2.4 起的功能与升级说明》。 -->

[v2.5.3](docs/v2.4%20-%20lastest%20二次开发功能说明.md#v253) 新增三项功能。

- 编辑 VLESS 或 Trojan 节点时，点击 Dest 旁的「探测」，即可查看 **REALITY 目标的 TLS 握手和证书信息**。
- 在「系统管理 → 系统配置 → 安全设置」中，可按 IP 或 Token **限制订阅拉取频率**。两项默认关闭。
- 插件的只读页面支持**折线图、柱状图和面积图**。安装并启用[流量趋势示例](docs/plugin-examples/README.md#试用流量趋势)后，可按日查看全站节点的上传量、下载量和总流量。

[v2.4 起的功能与升级说明](docs/v2.4%20-%20lastest%20二次开发功能说明.md) · [v1.0 至 v2.3 的功能说明](docs/v1.0%20-%20v2.3%20二次开发功能说明.md)

## 🚀 Quick Start

适合使用 SQLite 快速部署全新面板。请先安装 Git、Docker 和 Docker Compose v2，在终端执行：

```bash
git clone -b main --depth 1 https://github.com/Toto0912/Xboard-u.git && \
cd Xboard-u && \
cp compose.sample.yaml compose.yaml && \
touch .env && \
docker compose run -it --rm \
    -e ENABLE_SQLITE=true \
    -e ENABLE_REDIS=true \
    -e ADMIN_ACCOUNT=admin@example.com \
    xboard php artisan xboard:install && \
docker compose up -d
```

> 安装后访问：`http://服务器IP:7001`。请保存安装时显示的管理员邮箱、密码和管理后台地址。
>
> `admin@example.com` 可替换成自己的管理员邮箱。已有面板请使用迁移指南，不要重新初始化。

### 更新

使用这三项新功能无需升级节点端。请先查阅 [v2.5.3 升级说明](docs/v2.4%20-%20lastest%20二次开发功能说明.md#升级到-v253)，按当前面板版本确认是否需要执行数据库迁移。

备份数据库、`.env`、主题和插件目录，保留现有目录挂载。若 Compose 固定了面板镜像版本，请先将标签改为 `v2.5.3`，再在原安装目录执行以下命令。

```bash
docker compose pull && docker compose up -d
```

如需执行插件相关的数据库迁移，请在容器日志中确认迁移已完成。

旧面板镜像由 Docker 管理，Linux 默认存放在 `/var/lib/docker`（经典存储驱动）或 `/var/lib/containerd`（containerd 镜像存储）。如需清理，可在更新前用 `docker compose images -q xboard` 记下镜像 ID，确认新版运行正常后用 `docker image rm <旧镜像ID>` 删除旧镜像。

## 📖 安装与迁移

- [使用 aaPanel + Docker 部署（推荐，MySQL）](docs/AAPANEL-MYSQL-UPGRADE.md)
- [从原版 Xboard 迁移到 xboard-u](docs/UPGRADE-XBOARD-U.md)

## 插件开发

插件开发者可沿用原版 Xboard 的 `admin_menus` 和 `admin_crud` 声明生成列表和表单。Xboard-u 还支持在只读页声明 `chart`，复用列表接口绘制折线、柱状或面积图。按需安装[流量趋势示例](docs/plugin-examples/TrafficTrend/README.md)即可查看每日上传、下载和总流量，无需重新编译管理端。参阅[插件开发指南](docs/PLUGIN-DEVELOPMENT.md)、[示例源码与 ZIP](docs/plugin-examples/README.md)和[验收记录](docs/plugin-examples/VERIFICATION.md)。

请只安装可信的 PHP 插件。禁用插件会隐藏菜单并保留数据，卸载可能删除插件业务数据。

## 许可

沿用 [MIT License](LICENSE)，保留上游版权信息。版本变化见 [CHANGELOG](CHANGELOG.md)。

## 节点手动证书

进入节点的「高级设置 → 证书配置」，按证书所在位置选择模式。

| 模式 | 填写内容 | 下发给节点的字段 |
| --- | --- | --- |
| 粘贴 PEM 证书 | 完整证书链和私钥，保留 PEM 首尾标记和换行 | `content` · `cert_content`、`key_content` |
| 节点文件路径 | 节点进程可读取的证书和私钥文件路径。使用 Docker 时填写节点容器内的路径 | `file` · `cert_file`、`key_file` |

旧版 `Manual / File` 中成对填写的 PEM 或文件路径会在下次下发时自动识别，无需重新保存。切换模式并保存后，面板会清除另一种手动模式的证书和私钥字段。

## 自定义出站与路由

以下内容在面板的节点高级设置中填写，不在本地服务器配置文件中填写。

- [自定义出站](docs/CUSTOM-OUTBOUNDS.md)
- [自定义路由](docs/CUSTOM-ROUTES.md)

HY2 配置：[带宽与伪装](docs/HYSTERIA2.md) · [端口跳跃](docs/HY2-PORT-HOPPING.md)。

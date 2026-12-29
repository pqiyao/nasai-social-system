<div align="center">
  <img src="./docs/images/logo.png" width="96" alt="UCOOO Logo">
  <h1>UCOOO</h1>
  <p>面向海外场景的多语言社交系统 · 完整全栈开源</p>

  [![Online Demo](https://img.shields.io/badge/online%20demo-ucooo.tech-4f7df3)](https://ucooo.tech/)
  [![uni-app](https://img.shields.io/badge/client-uni--app-2b9939)](https://uniapp.dcloud.net.cn/)
  [![Hyperf](https://img.shields.io/badge/backend-Hyperf%203-8892bf)](https://hyperf.wiki/)
  [![License](https://img.shields.io/badge/license-Apache--2.0-f56c6c)](./LICENSE)
</div>

UCOOO（纳赛祥海外社交）是一套面向海外场景的**多语言社交 / 交友应用完整全栈源码**，包含 uni-app 用户端（H5 / Android / iOS）、Hyperf 3 主后端、FastAdmin 运营后台、官网、MySQL 数据库脚本与 Docker 部署配置。

> 原用户端独立仓库 `pqiyao/ucooo-client` 已归档，其全部提交历史与 README 配图已合并进本仓库，后续统一在本仓库更新。

## 在线体验

- H5 演示地址：[https://ucooo.tech/](https://ucooo.tech/)
- 官网：[https://www.ucooo.tech/](https://www.ucooo.tech/)
- 当前客户端版本：`1.3.3`

## 功能模块

| 模块 | 功能 |
| --- | --- |
| 账号体系 | 登录、注册、找回密码、资料完善、邮箱绑定、账号注销 |
| 发现与匹配 | 用户推荐、滑动匹配、条件搜索、用户详情、关注与黑名单 |
| 社区动态 | 动态发布、图片内容、详情浏览、点赞、评论、举报 |
| 即时通讯 | 单聊、消息列表、未读角标、已读状态、消息撤回、媒体消息 |
| 个人中心 | 资料编辑、标签、相册、关注列表、获赞记录、安全设置 |
| 会员与互动 | VIP、钱包、礼物商城、赠送礼物、充值与退款入口 |
| 支付 | PayPal、Cropay、虚拟币人工支付，服务端验签 + 订单幂等 + outbox 对账 |
| 运营后台 | 会员 / 动态 / 相册审核 / 资金 / 礼物 / 权限 / 配置 / 官网推广统计 / App 版本发布 |
| 客户端能力 | App 更新、uniPush 消息推送、WebSocket 实时连接、H5 与 App 适配 |
| 国际化 | 简体中文、繁体中文、英语、日语、韩语、法语、德语 |

## 后台管理端展示

### 官网推广统计

![后台官网推广统计](./docs/images/admin-promotion-stats.png)

### 会员管理

![后台会员管理](./docs/images/admin-member-management.png)

### App 版本发布配置

![后台 App 版本发布配置](./docs/images/admin-app-version-dialog.png)

### 相册内容审核

![后台相册内容审核](./docs/images/admin-album-list.png)

### 多语言与会员配置

![后台多语言与会员配置](./docs/images/admin-language-config.png)

## 技术架构

| 系统 | 目录 | 技术栈 | 作用 |
| --- | --- | --- | --- |
| 用户端 H5 / APP | `前端h5/h5` | uni-app、Vue 2、uView、ColorUI、GoEasy SDK | 登录注册、推荐、搜索、动态、聊天、会员、钱包、礼物、资料、推送 |
| 主业务后端 | `后端+数据库 (1)/haiwaishejiao/tony.windwardasia.com` | PHP 8.0+、Hyperf 3、Swoole、MySQL、Redis、NSQ | 用户端 API、自建 IM、WebSocket、支付回调、推送绑定、推荐列表 |
| 运营管理后台 | `后端+数据库 (1)/haiwaishejiao/tonyweb.windwardasia.com` | ThinkPHP / FastAdmin、PHP 7.2+ | 后台管理、运营配置、会员 / 内容 / 资金 / 礼物 / 权限管理、公共上传 |
| 官网 | `官网` | 静态站点 + Nginx | 产品介绍、协议、Android 下载、推广统计 |
| 数据库 | `后端+数据库 (1)/*.sql` | MySQL，表前缀 `py_` | 63 张主业务表及 IM、推送、上传、APP 版本等增量补丁 |
| Docker 部署 | `deploy` | Docker Compose、Nginx、MySQL 8、Redis 7、NSQ | 一键编排官网、用户端、API、后台、MySQL、Redis、NSQ |
| 项目文档 | `项目相关文档` | Markdown | 架构、目录、启动、部署、数据库、接口、排障、验收文档 |

```text
用户浏览器 / APP
        |
        | H5: /api、/ws、/uploads、/assets
        | APP: https://正式API域名、wss://正式API域名/ws
        v
Nginx / HBuilderX devServer 代理
        |
        +--> Hyperf API/WebSocket: 9510（HTTP 与 WebSocket 同端口）
        +--> FastAdmin 后台/API/上传
        +--> H5 静态资源
        |
Hyperf / FastAdmin
        |
        +--> MySQL（py_ 表） / Redis / NSQ
        +--> GoEasy（IM 实时主通道） / 自建 WebSocket（备用）
        +--> uniPush（APP 离线通知）
        +--> PayPal / Cropay
        +--> 阿里云 OSS / 本地存储
```

## 目录结构

```text
.
|-- 前端h5/h5/                          # uni-app 用户端（H5 / Android / iOS）
|-- 后端+数据库 (1)/
|   |-- haiwaishejiao.sql              # 主数据库（63 张 py_ 表）
|   |-- self_hosted_im.sql             # IM 聊天表与配置
|   |-- commercial_readiness_upgrade.sql
|   |-- app_update_release.sql / uni_push_android.sql / upload_storage_switch.sql / official_site_promotion.sql
|   `-- haiwaishejiao/
|       |-- tony.windwardasia.com/     # Hyperf 3 主后端（API / WebSocket / 支付 / 推送）
|       `-- tonyweb.windwardasia.com/  # FastAdmin 后台与上传服务
|-- 官网/                               # 官网静态站点
|-- deploy/                            # Docker Compose 部署配置（脱敏）
|-- docs/images/                       # README 展示图片
|-- 项目相关文档/                       # 架构、部署、数据库、接口、手册文档
|-- 商用支付_IM_存储部署与验收文档.md
|-- LICENSE
`-- README.md
```

## 快速开始

### 环境要求

- PHP 8.0+（Hyperf 后端，需安装 Swoole 扩展）
- PHP 7.2+（FastAdmin 后台）
- MySQL 5.7 / 8.0（字符集 `utf8mb4`）
- Redis 5+、NSQ
- Node.js 18+、npm 9+、HBuilderX（运行 uni-app 用户端）

### 1. 克隆仓库并安装依赖

```bash
git clone https://github.com/pqiyao/nasai-social-system.git
cd nasai-social-system

# Hyperf 主后端
cd "后端+数据库 (1)/haiwaishejiao/tony.windwardasia.com"
composer install

# FastAdmin 后台
cd "../tonyweb.windwardasia.com"
composer install
```

### 2. 初始化数据库

```bash
# 新建 utf8mb4 数据库后，按顺序导入
mysql -uroot -p 你的数据库名 < "后端+数据库 (1)/haiwaishejiao.sql"
mysql -uroot -p 你的数据库名 < "后端+数据库 (1)/self_hosted_im.sql"
mysql -uroot -p 你的数据库名 < "后端+数据库 (1)/uni_push_android.sql"
mysql -uroot -p 你的数据库名 < "后端+数据库 (1)/upload_storage_switch.sql"
mysql -uroot -p 你的数据库名 < "后端+数据库 (1)/app_update_release.sql"
mysql -uroot -p 你的数据库名 < "后端+数据库 (1)/commercial_readiness_upgrade.sql"
```

### 3. 配置环境变量

复制示例文件并填写真实配置（`.env` 已被 Git 忽略，请勿提交）：

```bash
cd "后端+数据库 (1)/haiwaishejiao/tony.windwardasia.com"
cp .env.example .env
# 按需参考 .env.production.example 配置生产环境

cd "../tonyweb.windwardasia.com"
cp .env.production.example .env
```

需要按实际环境填写的主要配置：

| 类别 | 变量示例 |
| --- | --- |
| 数据库 / Redis / NSQ | `DB_HOST`、`DB_DATABASE`、`DB_USERNAME`、`DB_PASSWORD`、`REDIS_HOST`、`NSQ_HOST` |
| 支付 | `paypal_mode`、`paypal_clientId`、`paypal_secret`、`paypal_webhook_id`、`CROPAY_MERCHANT_ID`、`CROPAY_MERCHANT_KEY` |
| 即时通讯 | `IM_REALTIME_PROVIDER`、`GOEASY_APPKEY`、`GOEASY_REST_APPKEY`、`GOEASY_USER_SECRET` |
| APP 推送 | `UNIPUSH_WEBHOOK_URL`、`UNIPUSH_WEBHOOK_SECRET`（uniCloud 云函数 `chat-push`、`unipush-gateway`） |
| 对象存储 | 阿里云 OSS（后台插件配置），`MEDIA_ALLOWED_HOSTS` |
| 官网统计 | `PROMO_TRACKING_SECRET`、`PROMO_ANDROID_DOWNLOAD_URL` |
| 地图 | `AMAP_SERVER_KEY` |

### 4. 启动服务

```bash
# Hyperf 主后端（API + WebSocket，监听 9510）
cd "后端+数据库 (1)/haiwaishejiao/tony.windwardasia.com"
php bin/hyperf.php start

# FastAdmin 后台（本地示例，监听 8000）
cd "../tonyweb.windwardasia.com"
php -S 127.0.0.1:8000 -t public
```

用户端使用 HBuilderX 打开 `前端h5/h5`，编辑 `common/api.js` 中的 `APP_SERVER_HOST`（App 打包必填，H5 默认走同域 `/api` 与 `/ws`），然后运行到浏览器或对应平台。

## Docker 部署

`deploy/` 提供脱敏后的 Docker Compose 编排（官网、用户端、API、后台、MySQL 8、Redis 7、NSQ），不包含任何真实密钥与构建产物：

```bash
cd deploy
cp .env.example .env                          # 填写 MYSQL_ROOT_PASSWORD / MYSQL_PASSWORD 等
cp docker/env/backend.env.example docker/env/backend.env
cp docker/env/admin.env.example docker/env/admin.env
# 按 .env 示例与部署文档补齐数据库、Redis、支付、GoEasy、uniPush、OSS 等配置
```

> 部署脚本通过 `packages/*.tar.gz` 构建产物启动服务，首次部署请参考 `deploy/README.md` 先准备应用包；正式环境请使用独立强密码，并在上线前修改后台默认账号密码。

## 项目文档

| 文档 | 说明 |
| --- | --- |
| [项目相关文档/00-项目总览.md](./项目相关文档/00-项目总览.md) | 系统组成、真实链路、重点风险 |
| [项目相关文档/01-项目目录结构.md](./项目相关文档/01-项目目录结构.md) | 前后端、后台、SQL、配置入口 |
| [项目相关文档/02-系统架构与运行环境.md](./项目相关文档/02-系统架构与运行环境.md) | 运行架构、端口、环境变量 |
| [项目相关文档/03-本地启动步骤.md](./项目相关文档/03-本地启动步骤.md) | 本地启动 MySQL、Redis、NSQ、后台、Hyperf、H5 |
| [项目相关文档/04-服务器部署与打包构建.md](./项目相关文档/04-服务器部署与打包构建.md) | 服务器部署、Nginx、打包上线 |
| [项目相关文档/06-数据库表说明.md](./项目相关文档/06-数据库表说明.md) | 数据库表与字段说明 |
| [项目相关文档/08-Hyperf接口概览.md](./项目相关文档/08-Hyperf接口概览.md) | API 控制器与接口概览 |
| [项目相关文档/10-商用IM聊天链路与上线检查.md](./项目相关文档/10-商用IM聊天链路与上线检查.md) | 聊天链路与上线检查 |
| [项目相关文档/20-支付链路与虚拟币人工支付设计.md](./项目相关文档/20-支付链路与虚拟币人工支付设计.md) | 支付链路设计 |
| [商用支付_IM_存储部署与验收文档.md](./商用支付_IM_存储部署与验收文档.md) | 商用部署与验收清单 |
| [项目相关文档/README.md](./项目相关文档/README.md) | 文档完整索引 |

## 安全说明

- 仓库不包含任何真实 `.env`、支付密钥、数据库密码、App 签名证书（keystore）或生产数据，部署时请自行生成并妥善保管。
- 请勿把真实密钥、后台入口或账号密码提交到公开仓库、Issue 或截图中。
- 部署到生产环境前，务必修改默认管理员账号密码、限制后台入口访问，并按验收文档完成支付、IM、推送与存储的真实环境验证。

## 开源许可

本项目代码依据 [Apache License 2.0](./LICENSE) 开源。第三方组件、字体、图片、音频及其他资源仍受其各自许可证或权利声明约束；用于商业产品前，请自行完成权利核验并替换不具备商业授权的素材。

## 免责声明

本项目仅供技术交流与合法用途。使用者应自行遵守所在地关于隐私、数据保护、内容治理、支付与社交产品运营的法律法规，并对部署、运营及二次开发行为承担责任。

## 交流

- GitHub：[@pqiyao](https://github.com/pqiyao)
- 项目演示：[ucooo.tech](https://ucooo.tech/)
# 项目相关文档索引

更新时间：2026-07-21

本文档目录是 `C:\Users\yao\Desktop\纳赛祥海外社交源码\项目系统\项目相关文档` 的入口。后续改功能、部署、排障、交接，优先从这里进入，不再新增零散的临时说明文件。

## 1. 文档阅读顺序

| 顺序 | 文档 | 适合什么时候看 |
| --- | --- | --- |
| 1 | `00-项目总览.md` | 先快速理解系统组成、真实链路、当前重点风险 |
| 2 | `01-项目目录结构.md` | 找前端、API、后台、SQL、配置、入口文件 |
| 3 | `02-系统架构与运行环境.md` | 看运行架构、端口、环境变量、代理关系 |
| 4 | `03-本地启动步骤.md` | 本机启动 MySQL、Redis、NSQ、后台、Hyperf、H5 |
| 5 | `04-服务器部署与打包构建.md` | 服务器部署、Nginx、HBuilderX 打包、上线检查 |
| 6 | `05-常用命令与排障.md` | 出问题时查命令和排查顺序 |
| 7 | `06-数据库表说明.md` | 查主 SQL、补丁 SQL、表用途、核心字段 |
| 8 | `07-业务模块与代码位置.md` | 改登录、推荐、聊天、支付、资料、动态、后台时查入口 |
| 9 | `08-Hyperf接口概览.md` | 查 API 控制器、自动路由、手写路由、关键接口 |
| 10 | `09-第三方服务与本地配置.md` | 查 GoEasy、uniPush、PayPal、Cropay、OSS/COS、短信邮箱 |
| 11 | `10-商用IM聊天链路与上线检查.md` | 聊天商用上线前必读 |
| 12 | `11-商用代码清理记录与当前状态.md` | 看当前已清理项、仍需上线侧确认项 |
| 13 | `12-后台管理端操作手册.md` | 后台运营、菜单、权限、会员、资金、内容管理 |
| 14 | `13-支付IM存储代码审查与整改清单.md` | 查支付、IM、GoEasy、上传/存储的已确认问题、证据、优先级和回归矩阵 |
| 15 | `15-安卓APP消息通知链路与真机验收.md` | 安卓打包、uniPush 2.0、通知弹窗、点击跳转和真机验收 |
| 16 | `16-APP版本更新与后台发布.md` | APP普通/强制更新、稍后提醒、忽略版本、后台发布和部署验收 |
| 16 | `20-支付链路与虚拟币人工支付设计.md` | 改支付、PayPal、Cropay、USDT/人工审核前必读 |
| 17 | `..\商用支付_IM_存储部署与验收文档.md` | 执行数据库升级、正式配置和真实环境验收时使用 |

## 2. 当前系统一句话

这是一个海外社交/交友系统：用户端是 uni-app/Vue2 H5/APP，主 API 是 Hyperf 3 + Swoole/WebSocket，后台管理端是 FastAdmin/ThinkPHP，三者共用 MySQL 的 `py_` 表系，并依赖 Redis、NSQ、GoEasy、uniPush、PayPal/Cropay 等服务。

## 3. 当前重点路径

| 类型 | 路径 |
| --- | --- |
| 项目根目录 | `C:\Users\yao\Desktop\纳赛祥海外社交源码\项目系统` |
| 用户端前端 | `前端h5\h5` |
| Hyperf API/WebSocket | `后端+数据库 (1)\haiwaishejiao\tony.windwardasia.com` |
| FastAdmin 后台 | `后端+数据库 (1)\haiwaishejiao\tonyweb.windwardasia.com` |
| 主数据库 SQL | `后端+数据库 (1)\haiwaishejiao.sql` |
| 自建 IM 补丁 SQL | `后端+数据库 (1)\self_hosted_im.sql` |
| uniPush 补丁 SQL | `后端+数据库 (1)\uni_push_android.sql` |
| 上传存储开关 SQL | `后端+数据库 (1)\upload_storage_switch.sql` |
| 商用增量升级 SQL | `后端+数据库 (1)\commercial_readiness_upgrade.sql` |
| APP 版本更新 SQL | `后端+数据库 (1)\app_update_release.sql` |
| 商用部署与验收 | `商用支付_IM_存储部署与验收文档.md` |
| 前端接口配置 | `前端h5\h5\common\api.js` |
| 前端请求封装 | `前端h5\h5\common\util.js` |
| 前端 IM 适配层 | `前端h5\h5\common\chatService.js` |
| 自建 WebSocket 客户端 | `前端h5\h5\utils\websocket.js` |
| Hyperf server 配置 | `tony.windwardasia.com\config\autoload\server.php` |
| Hyperf API 路由 | `tony.windwardasia.com\config\routes.php` |
| Hyperf 控制器 | `tony.windwardasia.com\app\Controller` |
| FastAdmin 控制器 | `tonyweb.windwardasia.com\application\admin\controller` |

## 4. 当前真实口径

- H5 端默认请求相对路径 `/api/`，依赖 HBuilderX devServer 代理或线上 Nginx 代理。
- APP 端没有浏览器同源代理，打包前必须在 `前端h5\h5\common\api.js` 设置正式 HTTPS API 域名。
- Hyperf 当前 Swoole/WebSocket server 配置端口是 `9510`，不要只按旧文档里的 `9501` 判断。
- 前端 `manifest.json` 的 H5 devServer 仍存在 `/api -> http://127.0.0.1:9501` 的历史代理配置，本地启动时要和实际 Hyperf 端口保持一致。
- 当前聊天商用口径是 GoEasy 做实时主通道，自建 Hyperf API 负责消息存储、历史记录、会话、已读、撤回；自建 WebSocket 是备用/灰度链路。
- 当前支付主链路集中在 `MoneyController.php`，PayPal 和 Cropay 需要从创建订单、回调验签、金额校验、到账幂等一起检查。
- 2026-07-13 整改后，支付验签/归属/金额币种/并发锁/outbox、IM 身份隔离/重试/去重/历史游标/并发未读/撤回、普通上传鉴权/MIME/配额/OSS 失败关闭等代码项已加固并通过静态检查。
- GoEasy 当前使用服务端 HMAC 派生的不透明用户 ID，不是短期 OTP；异步任务已支持失败重试，但“成功入队”和“最终送达”的状态区分、最终失败后的统一补偿/告警仍需真实压测确认。
- `commercial_readiness_upgrade.sql` 已准备，但不能写成已在目标数据库执行；已有环境必须备份后按部署文档执行并核对重复数据。
- PayPal Live、Cropay、GoEasy、OSS、uniPush/APNs、HTTPS/WSS 和 PHP 8 + Swoole 仍属于生产配置与第三方真实验收范围。
- Android 通知代码、uniCloud 网关单测和 HBuilderX 资源编译已通过；当前包名为 `uni.app.UNI200F612`，但旧 uniCloud HTTP 地址已经失效，当前账号也没有可用服务空间，正式云部署和多品牌真机通知矩阵尚未完成。
- 准确口径是“代码链路已加固并通过静态检查，生产配置和真实第三方联调尚未完成”，不能只凭静态检查宣称已稳定商用。

## 5. 文档维护规则

- 改大功能：同步更新 `07-业务模块与代码位置.md`。
- 改 API 行为：同步更新 `08-Hyperf接口概览.md`。
- 改第三方服务、域名、环境变量：同步更新 `09-第三方服务与本地配置.md`。
- 改聊天链路：同步更新 `10-商用IM聊天链路与上线检查.md`。
- 改支付链路：同步更新 `20-支付链路与虚拟币人工支付设计.md`。
- 改 APP 版本检查、更新弹窗或后台发布：同步更新 `16-APP版本更新与后台发布.md`。
- 完成支付、IM、上传/存储整改：同步更新 `13-支付IM存储代码审查与整改清单.md`，补充修复位置、部署日期、回归证据和回滚方式。
- 新增表或字段：同步更新 `06-数据库表说明.md`，标明来自主 SQL 还是补丁 SQL。
- 不再新增“临时核查报告”类文档；结论直接合并到对应权威文档。

## 6. 已合并清理的旧文档口径

以下主题已经合并到当前编号文档中，不建议再单独新增同类文档：

| 旧主题 | 当前去处 |
| --- | --- |
| APP 打包说明 | `04-服务器部署与打包构建.md`、`09-第三方服务与本地配置.md` |
| Android uniPush 接入 | `09-第三方服务与本地配置.md`、`10-商用IM聊天链路与上线检查.md` |
| 自建 IM 与 GoEasy 切换 | `07-业务模块与代码位置.md`、`09-第三方服务与本地配置.md`、`10-商用IM聊天链路与上线检查.md` |
| 当前链路核查 | `00-项目总览.md`、`11-商用代码清理记录与当前状态.md`、`13-支付IM存储代码审查与整改清单.md` |
| 后台控制台配置 | `09-第三方服务与本地配置.md`、`12-后台管理端操作手册.md` |

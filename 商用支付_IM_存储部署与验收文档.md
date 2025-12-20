# 商用支付、IM、存储部署与验收文档

## 1. 结论和边界

当前代码已经按以下商用方向加固：

- MySQL 是聊天消息、会话、未读状态的唯一业务真源。
- GoEasy 是生产实时投递主通道，自建 WebSocket 是备用通道，`hybrid` 仅用于短期灰度。
- UniPush 是唯一离线通知通道，GoEasy 原生通知已关闭，避免重复通知。
- PayPal、Cropay 的支付结果必须经过服务端验签、金额、币种、订单号和订单归属校验。
- 支付完成、余额/钻石变更、VIP 权益使用数据库事务和行锁处理。
- PayPal Webhook 持久化并幂等；退款、拒付、争议进入人工复核，不自动扣用户资产。
- 支付、礼物、付费解锁和音视频扣费佣金使用数据库 outbox 与消费端事件 ID 去重，支持失败重试。
- 上传必须验证 APP 登录 Token，支持本地或阿里 OSS，服务端校验真实 MIME、大小、频率和每日配额。

代码审计通过不等于第三方服务能够“百分之百成功”。DNS、HTTPS 证书、PayPal/GoEasy/OSS/DCloud 账号状态、网络、配额和第三方故障都在代码控制范围之外。正式结论必须以本文的沙箱测试和真实小额测试全部通过为准。

## 2. 项目目录

| 模块 | 目录 | 作用 |
|---|---|---|
| 用户端 | `前端h5/h5` | uni-app 用户端，包含 APP/H5 源码 |
| 主业务后端 | `后端+数据库 (1)/haiwaishejiao/tony.windwardasia.com` | Hyperf API、WebSocket、支付、聊天、UniPush |
| 后台和上传服务 | `后端+数据库 (1)/haiwaishejiao/tonyweb.windwardasia.com` | FastAdmin 后台、公共上传、阿里 OSS 插件 |
| 主数据库安装包 | `后端+数据库 (1)/haiwaishejiao.sql` | 全新环境导入 |
| IM 数据库脚本 | `后端+数据库 (1)/self_hosted_im.sql` | 聊天表和 IM 配置 |
| 商用升级脚本 | `后端+数据库 (1)/commercial_readiness_upgrade.sql` | 已有数据库增量升级 |

主业务后端要求 PHP 8.0+、Swoole、MySQL、Redis、NSQ。`server.php` 当前监听 `9510`，同时承载 HTTP 和 WebSocket。后台服务是传统 PHP-FPM/Nginx 项目。

## 3. 数据库升级顺序

### 已有环境

1. 停止写入流量并完整备份 MySQL。
2. 确认数据库表前缀是 `py_`。不是 `py_` 时，先替换脚本中的表前缀。
3. 若没有 `py_chat_message` 等聊天表，先执行 `self_hosted_im.sql`。
4. 执行 `commercial_readiness_upgrade.sql`。
5. 脚本若在 `uniq_recharge_order_sn`、`uniq_unlock_chat_pair` 或 `uniq_unlock_weixin_pair` 失败，说明存在历史重复业务记录。必须人工核对，不能自动删除已支付或已扣费记录。
6. 重新执行升级脚本，确认末尾重复订单查询返回空。

### 全新环境

1. 导入 `haiwaishejiao.sql`。
2. 执行 `self_hosted_im.sql`，脚本使用 `IF NOT EXISTS`，重复执行不会覆盖已有配置。
3. 执行 `commercial_readiness_upgrade.sql`，补齐增量索引并进行验证。

新增核心表：

- `py_payment_event_log`：PayPal Webhook 和内部佣金消费幂等日志。
- `py_payment_outbox`：支付完成后的佣金待发送、失败和重试记录。
- `py_chat_message`：聊天消息真源。
- `py_chat_conversation`：每个用户视角的会话、最后消息和未读数。
- `py_chat_delivery_log`：self、GoEasy、UniPush 投递记录。
- `py_user_push_device`：APP 推送 Client ID 与用户绑定。

## 4. 配置来源

后台配置保存在 `py_config`。后台保存配置时会同步刷新 Redis 的 `global_config`，主后端读取顺序是 Redis、MySQL、`.env`。第三方密钥可以在后台配置，但服务器连接信息、生产域名和进程参数仍应放在 `.env`。

生产模板：

- 主后端：`tony.windwardasia.com/.env.production.example`
- 后台上传服务：`tonyweb.windwardasia.com/.env.production.example`

禁止把真实 `.env`、PayPal Secret、GoEasy REST AppKey、OSS Secret、数据库密码提交到公开仓库或发给客户端。

## 5. 支付链路

```text
用户创建 VIP/充值订单
  -> 后端生成随机唯一 order_sn
  -> 用户调用 money/pay（强制登录并校验订单归属）
  -> PayPal/Cropay 创建第三方订单
  -> 用户完成付款
  -> 浏览器回跳或第三方 Webhook
  -> 服务端验签、订单号、金额、币种、商户号
  -> MySQL 事务锁定本地订单
  -> 订单改为已支付 + VIP/钻石到账
  -> payment_outbox 记录佣金事件
  -> NSQ 投递 money 主题
  -> MoneyConsumer 按 event_id 幂等结算佣金
```

### PayPal 后台配置

| 配置项 | 要求 |
|---|---|
| `paypal_mode` | 测试用 `sandbox`，正式验收后切 `live` |
| `paypal_client_id` | 当前模式对应的应用 Client ID |
| `paypal_secret` | 当前模式对应的应用 Secret |
| `paypal_webhook_id` | 当前应用创建的 Webhook ID，不是 URL |
| `paypal_callback_url` | `https://api.example.com/api/` 形式，以 `/` 结尾 |
| `frontend_url` | 支付成功/失败页面所在 HTTPS 根地址 |
| `paypal_brand_name` | PayPal 付款页展示品牌，可选 |

PayPal 控制台 Webhook URL 指向：

```text
https://api.example.com/api/money/webhook_paypal
```

至少订阅：

- `CHECKOUT.ORDER.APPROVED`
- `PAYMENT.CAPTURE.COMPLETED`
- `CHECKOUT.PAYMENT-APPROVAL.REVERSED`
- `PAYMENT.CAPTURE.REFUNDED`
- `PAYMENT.CAPTURE.REVERSED`
- `PAYMENT.CAPTURE.DENIED`
- `CUSTOMER.DISPUTE.CREATED`
- `CUSTOMER.DISPUTE.UPDATED`
- `CUSTOMER.DISPUTE.RESOLVED`

退款、拒付、争议只会写入 `py_payment_event_log.status=review`，由运营人员核对订单和用户资产后处理。自动扣资产容易造成误扣，因此代码没有启用自动回退。

### Cropay 配置

`CROPAY_MERCHANT_ID` 和 `CROPAY_MERCHANT_KEY` 放在主后端 `.env`。回调必须是 HTTPS，服务端会校验签名、USD 币种、商户号、订单金额和订单号。不要在代理层缓存或改写回调请求体。

### 支付验收

1. 沙箱创建充值订单，确认未登录用户不能发起支付，其他用户不能支付该订单。
2. 完成一次 PayPal 支付，确认订单只变为已支付一次，钻石/VIP 只到账一次。
3. 重放相同 PayPal Webhook，接口应返回成功且不重复到账。
4. 修改回调金额、币种、订单号或签名，接口应拒绝且订单不变。
5. 同时触发浏览器回跳和 Webhook，确认事务锁和订单状态防止重复入账。
6. 停止 NSQ 后完成一笔支付，确认 `py_payment_outbox` 为 `failed`；恢复 NSQ 后运行 `php bin/hyperf.php payment:outbox`，确认变为 `sent`。
7. 重放相同佣金消息，确认 `py_payment_event_log` 中 `internal_outbox` 事件只有一条，佣金不重复。
8. 沙箱全部通过后，切换 `live`，用最低真实金额完成支付、退款和争议通知验收。

建议每分钟执行一次：

```bash
cd /path/to/tony.windwardasia.com
php bin/hyperf.php payment:outbox
```

## 6. IM 链路

```text
聊天页
  -> chatService
  -> POST /api/chat/send
  -> ChatController
  -> ChatService 校验、限流、黑名单、额度、MySQL事务入库
  -> 更新双方 chat_conversation
  -> ChatDeliveryService
      -> goeasy：异步队列调用 GoEasy REST
      -> self：当前 Hyperf WebSocket 连接
      -> hybrid：短期同时投递，前端按消息ID去重
  -> 对方不在前台时 UniPush 离线通知
```

无论 GoEasy 或 WebSocket 是否成功，消息都以 `py_chat_message` 为准。客户端断线重连后通过历史接口补消息。历史翻页使用 `before_id`，不会因同一秒多条消息而漏页。

### GoEasy 后台配置

| 配置项 | 要求 |
|---|---|
| `im_realtime_provider` | 生产设为 `goeasy` |
| `goeasy_client_host` | 与 GoEasy 应用区域一致，例如新加坡 |
| `goeasy_client_appkey` | Common Key，可下发 APP |
| `goeasy_rest_host` | 与区域一致的 REST Host |
| `goeasy_rest_appkey` | REST AppKey，只允许后端持有 |
| `goeasy_user_secret` | 至少 32 位随机字符，生成不可猜用户标识 |
| `chat_send_rate_limit` | 默认每用户每秒 10 条 |
| `chat_recall_seconds` | 默认 120 秒 |
| `chat_forbidden_words` | 英文逗号分隔，可留空 |
| `media_allowed_hosts` | OSS/CDN/本地域名，英文逗号分隔，不带协议 |

缺少 GoEasy Key、OTP Secret 或用户派生密钥时，GoEasy 预检和连接必须安全失败并告警，系统不会静默或自动回退 `self`。消息仍以 MySQL 为唯一事实源并进入 Chat Outbox；需要启用 `self` 时必须由管理员在后台明确切换。生产监控应同时检查 Chat Outbox 的 `pending/retrying/dead`、最老未完成事件和 GoEasy 运行健康状态。

自建 WebSocket 当前连接集合在单个 Hyperf 实例内管理，适合作为单节点备用。多节点长期使用 self 时需要增加跨节点连接路由；正式生产以 GoEasy 为主不受此限制。

### IM 验收

1. 两个测试用户互发文本、图片、视频，确认消息表、双方会话和未读数正确。
2. 同一个 `client_msg_id` 连续提交两次，只产生一条消息。
3. 同一秒发送多条消息，翻页加载全部历史，不重复、不遗漏。
4. 测试黑名单、禁言、普通用户免费次数、VIP、客服、礼物接口。
5. 120 秒内撤回普通消息成功；超时或礼物交易消息撤回失败；撤回后媒体 payload 被清空。
6. GoEasy 模式下停止自建 WS，仍能实时收到；断开 GoEasy 后消息仍能入库并可由历史补回。
7. 查看 `py_chat_delivery_log`，成功和失败记录与测试一致。
8. `hybrid` 只用于灰度，确认前端按 `message_id/client_msg_id` 去重后切回 `goeasy`。

## 7. UniPush 和 iOS

代码已实现真实平台识别、Client ID 绑定、前后台状态、通知点击跳转聊天页。GoEasy 原生 notification 已关闭，避免与 UniPush 双通知。

仍需在外部平台完成：

- Apple Developer 中创建 APNs Key 或证书，Bundle ID 与 APP 一致。
- DCloud uniPush 配置 Android 厂商通道和 iOS APNs。
- APP manifest 启用 Push，iOS 描述和签名配置正确。
- `UNIPUSH_WEBHOOK_URL` 指向实际推送网关，`UNIPUSH_WEBHOOK_SECRET` 两端一致。
- 真机确认首次通知权限、前台抑制、后台通知、杀进程通知、点击跳聊天页和角标策略。

iOS 模拟器不能替代真机 APNs 验收。

## 8. 存储链路

```text
APP 选择图片/视频
  -> POST 上传服务 /api/common/upload + 主业务 Token
  -> UploadAuth 在共享 Redis 验证 APP Token
  -> 每分钟次数和每日字节配额
  -> 服务器 finfo 检查真实 MIME、扩展名和大小
  -> upload_storage_provider
      -> local：public/uploads + py_attachment
      -> oss：服务器中转到阿里 OSS + py_attachment
  -> 返回 HTTPS URL
  -> ChatService 再校验协议和 media_allowed_hosts
  -> URL 写入聊天消息 payload
```

主后端与上传服务必须连接同一个 Redis Token 库。上传默认最大 100MB，代码硬上限 200MB；允许图片、MP4/WebM 和常见音频，不再允许 zip、rar、xls、xlsx 或脚本文件。

### OSS 配置与验收

1. 后台将 `upload_storage_provider` 设为 `oss`。
2. 阿里 OSS 插件配置 `accessKeyId`、`accessKeySecret`、`bucket`、`endpoint`、`cdnurl`，启用 API 模块和服务端中转。
3. OSS 配置不完整时上传会失败关闭，不会静默落到本地。
4. `cdnurl` 必须使用已备案/可访问的 HTTPS 域名，并加入 `media_allowed_hosts`。
5. OSS Bucket 建议私有写、公共读或使用受控 CDN；禁止客户端持有 AccessKey Secret。
6. 配置 CORS 只允许正式 H5 域名和必要方法；当前 APP 服务端中转不需要开放任意来源写权限。
7. 分别上传真实图片、MP4 和伪装成图片的脚本，前两者成功，伪装文件被拒绝。
8. 超过 100MB、超过每分钟次数或每日配额的上传应被拒绝。
9. 切换 `local` 后只影响新文件，历史 OSS URL 继续有效。

## 9. 进程和反向代理

Hyperf 主进程已配置内置异步队列消费者，必须由 Supervisor/systemd 守护，不能仅在 SSH 会话中启动。示例关键命令：

```bash
cd /path/to/tony.windwardasia.com
php bin/hyperf.php start
php bin/hyperf.php queue:info default
php bin/hyperf.php commercial:check
```

Nginx 对 `/ws` 必须转发 `Upgrade` 和 `Connection` Header；对 API 和支付回调透传 `Host`、`X-Forwarded-Host`、`X-Forwarded-Proto=https`。公网只开放 443，由 Nginx 转发到本机 `9510`，不要直接暴露 Swoole、MySQL、Redis、NSQ。

后台上传服务使用 PHP-FPM，Nginx/PHP 的 `client_max_body_size`、`upload_max_filesize`、`post_max_size` 应至少 100MB，`post_max_size` 略大于上传上限。

## 10. 上线监控

每天检查：

```sql
SELECT status, COUNT(*) FROM py_payment_event_log GROUP BY status;
SELECT status, COUNT(*) FROM py_payment_outbox GROUP BY status;
SELECT channel, status, COUNT(*) FROM py_chat_delivery_log
WHERE createtime >= UNIX_TIMESTAMP(CURDATE()) GROUP BY channel, status;
```

需要告警：

- `payment_event_log.status=failed` 出现新记录。
- `payment_event_log.status=review` 未在业务时限内处理。
- `payment_outbox.status IN ('pending','failed','processing')` 长时间不归零。
- GoEasy 或 UniPush 连续失败。
- 队列 waiting/failed 数持续增长。
- 上传 401/403/429 或 OSS 失败突然升高。
- PayPal Webhook 连续返回 5xx。

日志和支付事件 payload 可能包含订单信息，只允许管理员访问，设置轮转和保留周期，禁止公开下载。

## 11. 上线顺序和回滚

上线顺序：数据库备份 -> SQL 升级 -> 部署后台上传服务 -> 部署主后端 -> 配置后台/`.env` -> 启动 Redis/NSQ/Hyperf/PHP-FPM -> 运行 `commercial:check` -> 沙箱验收 -> GoEasy/UniPush 真机验收 -> PayPal live 小额验收 -> 灰度放量。

回滚时先停止新流量，再回滚应用代码。新增表和索引不要立即删除，旧代码不会使用它们，保留数据便于追查。支付已经成功但业务未到账的订单必须根据 PayPal/Cropay 后台和 `payment_event_log` 人工对账，不能通过删除订单或重复改状态处理。

## 12. 最终放行条件

只有以下条件全部满足才可判定为可商用放行：

- `php bin/hyperf.php commercial:check` 全部 PASS。
- 数据库升级无重复订单错误。
- PayPal 沙箱、live 小额、重复 Webhook、退款/争议事件均验收。
- Cropay 若启用，完成真实商户回调验收。
- GoEasy 实时、断线补历史、自建备用、消息去重全部验收。
- Android 和 iOS 真机离线推送全部验收。
- OSS HTTPS 上传、伪装文件拦截、配额和域名校验全部验收。
- Supervisor/systemd、Nginx、证书、日志轮转、告警和数据库备份已生效。

在这些条件未全部完成前，准确表述是“代码链路已加固并通过静态检查，真实生产环境尚待联调验收”，不能表述为“百分之百不会失败”。

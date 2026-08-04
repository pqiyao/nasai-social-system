# 安卓 APP 消息通知链路与真机验收

更新时间：2026-08-01

本文描述当前安卓聊天消息通知链路、DCloud/uniPush 2.0 配置、服务器部署和真机验收方法。

## 1. 最终链路

```text
发送方 APP
-> POST chat/send
-> Hyperf 校验权限、扣费、消息幂等
-> MySQL py_chat_message / py_chat_conversation
-> GoEasy 或自建 WebSocket 实时消息
-> Hyperf UniPushService
-> HTTPS + HMAC 调用 uniCloud chat-push
-> uniCloud getPushManager().sendMessage()
-> uniPush 在线通道或安卓厂商离线通道
-> 手机通知栏、横幅、声音、震动
-> 用户点击通知
-> APP 打开 pages/chatNew/chatpage?id=发送方ID
```

GoEasy 负责实时聊天体验，uniPush 负责手机系统通知。两条链路并行，不能再把“GoEasy 已进入队列”当作“不需要手机通知”。聊天消息统一使用 `force_notification=true`，由 uniPush 创建系统通知；前端只负责实时更新、震动、Toast 和点击跳转，不再额外创建本地通知，避免双通知。

## 2. 前台、后台和离线行为

| APP 状态 | uniPush 参数/行为 | 用户看到的结果 |
| --- | --- | --- |
| 正在当前聊天页 | `force_notification=true` | 消息直接显示并震动，同时由系统通知渠道提示 |
| APP 前台但在其他页面 | `force_notification=true` | 安卓系统通知栏、横幅、声音/震动，并显示页面 Toast |
| APP 后台 | `force_notification=true` | 安卓系统通知栏、横幅、声音/震动 |
| 锁屏 | `force_notification=true` + 厂商通道 | 锁屏通知，是否显示内容受系统隐私设置控制 |
| APP 进程被系统回收 | `force_notification=true` + 厂商通道 | 系统通知；点击后冷启动并进入聊天页 |
| 用户手动“强行停止”APP | 受安卓厂商限制 | 多数系统会禁止任何推送，用户重新打开 APP 后恢复 |
| 用户关闭通知权限 | 系统拒绝显示 | 必须由用户在系统设置重新开启，代码无法绕过 |

DCloud 官方服务端 API 对 `force_notification=true` 的定义是“无论离线推送还是在线推送，都自动创建通知栏消息”。本项目采用这一直接模式，官方依据：[uniPush 服务端 API](https://doc.dcloud.net.cn/uniCloud/uni-cloud-push/api.html)。厂商渠道 ID 和消息分类仍需通过 `category`、`options` 配置，并与客户端通知渠道保持一致。

## 3. 当前代码位置

| 能力 | 文件 |
| --- | --- |
| Push 模块和安卓权限 | `前端h5\h5\manifest.json` |
| Push 初始化、CID 绑定、前后台状态、点击跳转 | `前端h5\h5\common\push.js` |
| APP 生命周期 | `前端h5\h5\App.vue` |
| 通知设置与诊断提示 | `前端h5\h5\pages\user\set.vue` |
| 设备绑定和状态接口 | `UserController.php` |
| uniPush 请求和 HMAC 签名 | `UniPushService.php` |
| 聊天实时/通知编排 | `ChatDeliveryService.php` |
| 失败重试任务 | `ChatUniPushDeliveryJob.php` |
| uniCloud 网关 | `uniCloud-aliyun\cloudfunctions\chat-push` |
| 设备表 | `py_user_push_device` |
| 投递日志 | `py_chat_delivery_log` |

## 4. DCloud 和安卓打包配置

1. 使用项目 `manifest.json` 中的 AppID：`__UNI__200F612`。
2. 在 DCloud 开发者中心开通 uniPush 2.0。
3. HBuilderX 的“App 模块配置”必须勾选 Push/uniPush 2.0 和离线推送。
4. 必须执行原生 APP 云打包或制作包含 Push 模块的自定义基座。标准运行基座不能验收离线推送。
5. Android 13 及以上必须允许 `POST_NOTIFICATIONS`。
6. 国内设备按目标机型配置华为、小米、OPPO、vivo、荣耀等厂商通道。
7. 海外安卓重点配置 Google FCM；无 Google 服务的设备仍需对应厂商通道或个推在线能力。
8. 厂商控制台的包名、应用签名 SHA、AppID、AppKey 必须和最终 APK/AAB 完全一致。
9. 厂商消息类别应配置为社交通讯/即时消息。未配置或误配为营销消息可能被限量、静音或折叠。
10. 真机系统设置中允许通知、横幅/悬浮、锁屏、声音、震动、后台运行和后台弹出界面。

## 5. 部署 uniCloud 网关

云函数目录：

```text
前端h5\h5\uniCloud-aliyun\cloudfunctions\chat-push
```

部署步骤：

1. 在 HBuilderX 为项目关联 uniCloud 服务空间。
2. 在云函数环境变量中设置 `APP_ID=__UNI__200F612`。uniCloud 禁止自定义变量使用 `UNI_` 前缀。
3. 设置 `UNIPUSH_WEBHOOK_SECRET`，生产建议使用 32 位以上随机字符串。
4. 上传并部署云函数，确认启用了 `uni-cloud-push` 扩展库。
5. 为云函数配置 HTTPS HTTP 触发地址。
6. 用该地址配置 Hyperf `UNIPUSH_WEBHOOK_URL`。
7. 用相同 secret 配置 Hyperf `UNIPUSH_WEBHOOK_SECRET`。

网关会验证时间戳和 HMAC，拒绝超过 5 分钟的请求，并通过稳定 `request_id` 防止网络重试造成重复通知。`user/push_status` 会发送签名健康检查；只有当前手机 CID 已持久化且健康检查通过，客户端才显示“消息通知已就绪”。

## 6. Hyperf 配置

```dotenv
UNIPUSH_WEBHOOK_URL=https://云函数HTTP触发地址
UNIPUSH_WEBHOOK_SECRET=与云函数环境变量一致的随机密钥
UNIPUSH_CONNECT_TIMEOUT_MS=1200
UNIPUSH_TIMEOUT_MS=3000
HTTP_VERIFY_SSL=true
```

必须使用 PHP 8+、Swoole、Redis 和 Async Queue。`config/autoload/processes.php` 中的 `ConsumerProcess` 必须由进程守护器持续运行，否则失败重试任务不会执行。

数据库必须存在：

```text
py_user_push_device
py_chat_message
py_chat_conversation
py_chat_delivery_log
```

## 7. 设备绑定检查

登录 APP 后：

1. `uni.getPushClientId()` 获取 CID。
2. APP 调用 `user/bind_push_client`。
3. `py_user_push_device` 保存当前用户、CID、平台和版本，并作为通知目标的唯一权威来源。
4. Redis 只保存辅助缓存，Redis 残留不会覆盖数据库中的禁用状态。
5. APP 每次回到前台都会重新确认绑定，失败时指数退避重试。
6. 用户退出登录时先解绑当前 CID；数据库解绑失败会阻止退出并提示重试。
7. 账号注销由后端禁用该账号全部 CID；uniPush 返回失效 CID 时会标记为 `invalid` 并清理缓存。

用户端可在“我的 -> 设置 -> 消息通知”查看状态。正常状态应为“消息通知已就绪”。

## 8. 投递日志判断

查询最近通知：

```sql
SELECT id, message_id, to_id, channel, event_type, status,
       error_code, error_message, response_payload, createtime
FROM py_chat_delivery_log
WHERE channel = 'unipush'
ORDER BY id DESC
LIMIT 50;
```

状态含义：

| 状态 | 含义 |
| --- | --- |
| `success` | uniCloud/uniPush 已接受推送任务，不等于用户已经点击 |
| `retry_queued` | 首次调用失败，已经进入异步重试 |
| `failed` | 未绑定 CID、配置缺失或重试失败 |

常见 `reason`：

| reason | 处理 |
| --- | --- |
| `no_client` | APP 未获取或未绑定 CID，检查是否为云打包包体 |
| `unipush_not_configured` | Hyperf 缺少 URL 或 secret |
| `gateway_network_error` | 服务器无法访问 uniCloud HTTPS 地址 |
| `gateway_http_error` | 云函数 HTTP 触发器或网关异常 |
| `gateway_failed` | DCloud/厂商拒绝任务，查看网关返回错误码 |
| `gateway_permanent_error` | 签名、密钥或请求参数错误，不进入无意义重试 |

## 9. 必测真机场景

每个场景都用账号 A 给账号 B 发唯一文本，并记录消息 ID、时间、手机型号和系统版本。

| 场景 | 验收结果 |
| --- | --- |
| B 正在和 A 聊天 | 页面立即出现消息，不重复弹两条通知 |
| B 在推荐/动态/我的页面 | 页面 Toast、本地系统通知、震动正常 |
| B 切到后台 | 5 秒内出现系统通知栏/横幅 |
| B 锁屏 | 锁屏通知可见，声音/震动符合系统设置 |
| B 清理最近任务 | 厂商离线通知仍可达 |
| B 断网后恢复 | 不重复通知，聊天历史可从 MySQL 补取 |
| 点击通知冷启动 | 自动进入 A 的聊天页 |
| Android 13 首次安装 | 出现通知授权弹窗；拒绝后设置页能引导重新开启 |
| 同一账号两台设备 | 两台已绑定设备都收到通知 |
| GoEasy 暂停 | uniPush 通知仍到达，打开聊天后历史存在 |
| uniCloud 暂时失败 | 日志为 `retry_queued`，恢复后最多重试 3 次且不重复弹窗 |

至少测试一台华为/荣耀、一台小米或 Redmi、一台 OPPO/vivo，以及一台带 Google Play 服务的海外安卓设备。

## 10. 不能由代码绕过的限制

- 用户拒绝通知权限或关闭某个通知渠道后，APP 不能强制重新打开。
- 用户在系统设置中“强行停止”APP 后，大部分安卓系统会阻断推送。
- 厂商通道未配置、包名或签名不一致时，杀进程后的离线通知不会到达。
- 省电、后台弹出界面和锁屏隐私策略由手机系统控制。
- “uniPush 返回成功”表示平台接受任务，不等于厂商最终展示；正式上线仍必须保留多品牌真机结果。

## 11. 2026-08-01 实际环境检测结果

已确认：

- uni-app AppID 为 `__UNI__200F612`。
- HBuilderX 项目设置和 Android 编译缓存中的当前包名为 `uni.app.UNI200F612`。后续申请厂商推送、生成签名和云打包时必须统一使用该包名；若准备改为正式反向域名包名，应先统一修改，再重新配置全部厂商通道。
- 2026-08-01 使用 HBuilderX 5.07 重新执行 Android `appResource` 编译成功，资源目录为 `前端h5\h5\unpackage\resources\__UNI__200F612`，资源内版本已核对为 `1.3.1 / 104`。
- 编译产物已包含 Push 模块、Android 13 `POST_NOTIFICATIONS` 权限、CID 绑定/解绑和高优先级聊天通知渠道相关代码。
- 当前发布目录和官网 `downloads/ucooo-android.apk` 中的 APK 均仍为旧版 `1.3.0 / 103`，二者 SHA-256 一致；新版 `1.3.1 / 104` APK 尚未生成，不能把旧包当作本次通知链路的新正式包。
- uniCloud 网关和通知契约共 11 项测试通过；PHP 8.2 语法检查、HBuilderX Android LSP 检查和通知链路静态断言均已通过。
- CID 投递已改为数据库权威，退出/注销安全解绑、失效 CID 清理、签名健康检查和永久错误不重试均已完成代码实现。
- 2026-08-01 已关联阿里云 uniCloud 服务空间 `ucooo`，`chat-push` 已上传成功，并通过云端函数列表确认存在。云端 Node 16 提示不影响当前函数使用的 API。
- `chat-push` 已完成 URL 化并关联 uniPush 2.0；公网 HTTPS 地址可解析、可执行，并能正确拒绝过期时间戳和错误签名。

当前阻塞：

- 生产服务器尚未把 `UNIPUSH_WEBHOOK_URL` 切换到新的 `/chat-push` HTTPS 地址，也尚未同步云函数当前使用的新 `UNIPUSH_WEBHOOK_SECRET` 并重启 Hyperf 与队列进程。
- 当前 `next.bspapp.com` 默认域名适合联调测试；正式发布前应按 DCloud 要求绑定可长期使用的已备案域名。
- 新版正式 APK 尚未生成，也尚未取得真实设备 CID 和厂商离线通道结果，所以后台、锁屏、清理最近任务和点击通知冷启动仍属于待真机验收项。

准确结论是：通知代码、`1.3.1 / 104` Android 打包资源和云端网关已完成验证，但生产服务器切换、新版正式 APK、厂商通道和真机最终送达尚未完成，当前不能宣称消息通知已经正式可用。

## 12. 下一步执行顺序

1. 已完成：关联阿里云 uniCloud 服务空间 `ucooo`。
2. 已完成：为云函数配置 `APP_ID=__UNI__200F612` 和 `UNIPUSH_WEBHOOK_SECRET`。
3. 已完成：上传 `chat-push`、关联 uniPush 2.0 并创建可公网访问的 HTTPS HTTP 触发地址。
4. 更新服务器 `UNIPUSH_WEBHOOK_URL`，先用签名请求确认网关可达和验签正常。
5. 在 DCloud 和各安卓厂商平台按 `uni.app.UNI200F612` 与正式签名配置离线推送；海外设备同时配置 FCM。
6. 使用 `1.3.1 / 104` 进行正式云打包，校验 APK 内部版本无误后再安装到真机，获取 CID 并确认 `py_user_push_device` 已绑定。
7. 按第 9 节逐项执行真机矩阵，并同时核对 `py_chat_delivery_log`、云函数日志和手机实际展示结果。

## 13. 需要人工完成的按钮级步骤

### 13.1 创建并关联 uniCloud 服务空间

当前状态（2026-08-01）：已完成，服务空间名称为 `ucooo`。

1. 在 HBuilderX 左侧项目树找到 `h5\uniCloud-aliyun`，右键选择“关联云服务空间或项目”。
2. 选择“阿里云”，点击“新建”。浏览器会打开 DCloud 登录页；登录、短信验证码、实名信息必须由账号持有人本人完成。
3. 在 DCloud 页面创建阿里云 uniCloud 服务空间。页面若出现套餐或付费选项，先确认价格和续费规则，再由账号持有人决定是否提交。
4. 创建完成后返回 HBuilderX，刷新服务空间列表，选中新空间并确认关联。

完成标志：再次打开“关联云服务空间或项目”时，列表中能看到已关联的阿里云服务空间，而不是空列表。

### 13.2 部署 `chat-push` 网关

当前状态（2026-08-01）：云函数代码、环境变量、uniPush 2.0 关联和 HTTP URL 化均已完成；生产服务器切换尚未完成。

1. 在 uniCloud Web 控制台为 `chat-push` 配置环境变量：`APP_ID=__UNI__200F612`。不要使用被平台保留的 `UNI_` 前缀。
2. 生成一段至少 32 字节的随机密钥，同时写入云函数的 `UNIPUSH_WEBHOOK_SECRET` 和生产服务器的同名配置。密钥不得写入源码、文档或聊天记录。
3. 在 HBuilderX 中右键 `uniCloud-aliyun\cloudfunctions\chat-push`，执行“上传部署”。
4. 在 uniCloud Web 控制台为该云函数开启 HTTP URL 化，要求使用公网 HTTPS 地址。
5. 把生成的 HTTPS 地址写入生产服务器 `UNIPUSH_WEBHOOK_URL`，保存后重启 Hyperf 服务和消费 `ChatUniPushDeliveryJob` 的队列进程。
6. 打开 APP“设置 -> 消息通知”，只有页面显示已就绪，才表示 CID、数据库绑定和签名网关健康检查同时通过。

完成标志：生产服务器能够解析并访问新域名；`push_status` 返回 `ready=true`；健康检查不会产生真实通知。

### 13.3 生成新版 Android APK

1. 在 HBuilderX 选择“发行 -> 原生 App-云打包”。
2. 平台选择 Android，包名保持 `uni.app.UNI200F612`，证书选择现有云端证书。
3. 关闭“安心打包”，使用传统云打包；不要修改 AppID、包名或签名证书。
4. 确认版本名称为 `1.3.1`、版本号为 `104`，然后点击“打包”。
5. 等待 HBuilderX 明确显示打包成功，并确认 `unpackage\release\apk` 出现新的 APK 文件。
6. 不要立即覆盖官网旧包。先核对新 APK 内部版本必须为 `1.3.1 / 104`，签名证书指纹必须与旧正式包一致，再进行覆盖安装测试。

完成标志：新 APK 能覆盖安装旧版，APP 数据不丢失，系统显示版本 `1.3.1`，并能取得真实 uniPush CID。

### 13.4 厂商通道和真机验收

1. 在 DCloud 开发者中心进入 `__UNI__200F612` 的 uniPush 配置，包名统一填写 `uni.app.UNI200F612`。
2. 华为/荣耀、小米、OPPO、vivo 和 FCM 的推送凭据必须由对应平台账号持有人申请并填写；包名和正式证书指纹必须完全一致。
3. 安装新版 APK 后登录，检查 `py_user_push_device` 是否出现当前 CID 且 `enabled=1`。
4. 使用另一账号发消息，依次测试前台、后台、锁屏、清理最近任务、点击通知冷启动和退出登录后不再通知。
5. 全部通过后，才把新 APK 替换到官网并发布 `1.3.1 / 104` 更新记录。

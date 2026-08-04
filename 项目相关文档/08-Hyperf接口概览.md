# Hyperf 接口概览

更新时间：2026-07-13

## 1. 入口和路由

Hyperf 目录：

```text
后端+数据库 (1)\haiwaishejiao\tony.windwardasia.com
```

启动入口：

```text
bin\hyperf.php
```

当前 server 配置：

```text
config\autoload\server.php
端口：9510
类型：Server::SERVER_WEBSOCKET
```

显式路由：

```text
config\routes.php
```

当前显式声明：

```text
POST /api/chat/send
POST /api/chat/history
POST /api/chat/conversations
POST /api/chat/mark_read
POST /api/chat/recall
```

其他大部分接口使用 `#[AutoController]`，通常按控制器和方法访问。例如：

```text
friend/user_list
user/user_info
dynamic/dynamic_list
vip/add_vip_order
money/pay
```

H5 一般从外部请求 `/api/...`，再由代理转发给 Hyperf。代理是否去掉 `/api` 会影响实际命中的路由。

## 2. 前端请求封装

主要文件：

```text
前端h5\h5\common\util.js
前端h5\h5\common\chatService.js
前端h5\h5\common\api.js
```

普通业务请求大多走 `util.js`。聊天新链路大量走 `chatService.js` 内部的 `request()`：

```text
chat/send
chat/history
chat/conversations
chat/mark_read
chat/recall
```

排查接口时先看浏览器 Network 或 APP 日志里的完整 URL，再判断：

- 外部是否带 `/api`。
- 代理是否 strip `/api`。
- Hyperf 是否有自动路由或手写路由。
- 请求方法是否 POST。
- token 是否在 header 或 formData。

## 3. 控制器方法速查

### `IndexController.php`

| 方法 | 作用 |
| --- | --- |
| `getPayConfig` | 获取支付配置 |
| `filtered_words` | 敏感词 |
| `getCaptchaUrl` | 验证码 |
| `getCountryForIp` / `countryList` | IP/国家列表 |
| `unlock_score` | 解锁积分/配置 |
| `send_msg` | 系统/业务消息发送 |
| `getAvatar` / `avatar_list` | 头像资源 |
| `forgetPwd` / `resetpwd` | 找回/重置密码 |
| `register` / `emsregister` | 注册 |
| `login` / `emslogin` / `mobilelogin` / `other_login` | 登录 |
| `logout` / `forever_exit` | 退出/注销 |
| `profile` | 保存用户资料 |
| `check_old_mobile` / `changemobile` | 手机变更 |
| `get_global_config` | 全局配置 |
| `female_face_auth_config` | 女性真人认证配置 |
| `get_down_url` | 下载地址 |
| `get_select` | 标签/下拉资源 |
| `photo_money_list` / `video_money_config` | 相册/视频收费配置 |
| `report_type_list` | 举报类型 |
| `get_customer_service` | 客服信息 |
| `get_invite_word` / `get_invite_image` / `get_invite_url` | 邀请相关 |
| `banner_list` / `banner_article` | 轮播 |
| `article_info` / `article_info_ios` | 协议/文章 |
| `import_user` | 导入用户 |
| `upload_imgs` | 上传 |
| `pay_page` | 支付页渲染 |
| `read_sys_notice` | 读系统通知 |

### `UserController.php`

| 方法 | 作用 |
| --- | --- |
| `addUserText` / `delUserText` / `userTextList` | 用户违规词/文本 |
| `getSetOnline` / `setOnline` | 在线状态设置 |
| `updLang` | 用户语言 |
| `createRefundLog` | 退款申请 |
| `add_chat_log` / `check_chat_log` | 历史聊天记录/检查 |
| `bind_push_client` | 绑定 APP 推送 client_id |
| `send_chat_push` | 发送聊天离线推送 |
| `update_push_state` / `push_status` | 推送状态 |
| `translate` | 翻译 |
| `addChat` / `readChat` | 旧聊天读写 |
| `user_info` / `user_base` | 我的资料 |
| `reset_pwd` / `bind_email` | 密码/邮箱 |
| `auth_status` | 认证状态 |
| `photo_self` / `photo_list` / `photo_group` | 相册列表 |
| `up_photo` / `del_photo` / `pay_photo` | 相册上传、删除、付费查看 |
| `random_user` / `write_random` / `top_user` | 随机/置顶用户 |
| `report_user` | 举报用户 |
| `sys_notice_num` / `sys_list` | 系统消息 |
| `invite_list` / `invite_award_rule` | 邀请 |
| `cash_log` | 现金/佣金记录 |

### `FriendController.php`

| 方法 | 作用 |
| --- | --- |
| `user_list` | 推荐/发现用户列表 |
| `simple_user_list` | 简化用户列表 |
| `user_info` | 用户详情 |
| `haved_unluck` / `haved_unluck_weixin` | 是否已解锁 |
| `unlock_chat_touser` | 解锁聊天 |
| `unlock_user_wexin` | 解锁微信 |
| `perent_getinvt_money` | 上级/邀请收益 |
| `unlock_me_list` / `my_unlock_list` | 解锁记录 |
| `lahei_list` | 黑名单 |
| `alias_user` | 用户备注 |
| `can_audio_video` | 是否可音视频 |
| `audio_video_dec` | 音视频次数扣减 |
| `audio_video_times` | 音视频次数 |
| `query_times_debutante` / `increment_times_debutante` | 真人/首聊次数 |
| `deductChatTimes` | 聊天次数扣减 |

### `DynamicController.php`

| 方法 | 作用 |
| --- | --- |
| `add_dynamic` | 发布动态 |
| `dynamic_list` | 动态列表 |
| `dynamic_info` | 动态详情 |
| `cmt_dynamic` / `comment_cmt` | 评论动态/回复评论 |
| `great_dynamic` | 点赞 |
| `follow_user` | 关注 |
| `dynamic_comments_list` / `dynamic_cmt_list` | 评论列表 |
| `dynamic_great_list` / `dynamic_user_great_list` | 点赞列表 |
| `focuson_list` / `fans_list` | 关注/粉丝 |
| `visit_list` / `visit_me_list` | 访问记录 |
| `dynamic_img_list` | 动态图片 |
| `report_dynamic` | 举报动态 |
| `delete_cmt` / `delete_comments` / `delete_dynamic` | 删除评论/动态 |
| `cmt_me` | 评论我的 |

### `ChatController.php`

| 方法 | 路由 | 作用 |
| --- | --- | --- |
| `send` | `/api/chat/send` / `chat/send` | 发送消息、入库、更新会话、触达 |
| `history` | `/api/chat/history` / `chat/history` | 拉取历史消息 |
| `conversations` | `/api/chat/conversations` / `chat/conversations` | 会话列表 |
| `mark_read` | `/api/chat/mark_read` / `chat/mark_read` | 标记已读 |
| `recall` | `/api/chat/recall` / `chat/recall` | 撤回消息 |

### `ChatWebSocketController.php`

| 方法 | 作用 |
| --- | --- |
| `onOpen` | WebSocket 连接建立 |
| `onMessage` | 接收鉴权/心跳/业务消息 |
| `onClose` | 连接关闭 |

前端自建 WebSocket 客户端在 `utils\websocket.js`，消息类型包括 `auth`、`getOnline`、`private_message_received`、`message_recalled`、`messages_read`。

### `GiftController.php`

| 方法 | 作用 |
| --- | --- |
| `all_gift_list` | 礼物列表 |
| `send_gift` | 送礼 |
| `gift_count` | 礼物统计 |
| `gift_log_list` / `gifts_log_list` | 礼物记录 |
| `my_son_num` / `son_desc` | 下级/收益相关 |

### `VipController.php`

| 方法 | 作用 |
| --- | --- |
| `good_list` | VIP 商品 |
| `add_vip_order` | 创建 VIP 订单 |
| `recharge_info` | VIP/充值订单支付状态；已按当前登录用户过滤订单并统一查询结果访问 |
| `recharge_good_list` | 充值商品 |
| `add_recharge` | 创建充值订单 |
| `recharge_logs` | 充值记录 |
| `money_logs` | 余额记录 |
| `withdraw_cash` | 余额提现 |
| `withdraw_score_cash` | 天使币/积分提现 |

### `MoneyController.php`

| 方法 | 作用 |
| --- | --- |
| `pay` | 创建 PayPal/Cropay 支付；已强制登录并校验 VIP 付款人 `other_id` 或充值用户 `user_id` |
| `notify_paypal` | PayPal 同步回跳/捕获 |
| `webhook_paypal` | PayPal webhook |
| `notify_cropay` | Cropay 通知 |

当前 `MoneyController.php` 还包含 PayPal access token、订单创建、capture、webhook 验签、金额/币种校验、重复通知处理、VIP/充值到账等私有方法。

安全口径：`pay()` 已补当前用户和订单归属校验；webhook/capture 仍必须独立执行验签、订单号、金额、币种、状态和商户信息校验。到账、资产更新和佣金 outbox 使用事务/行锁/幂等保护，真实支付仍需正式环境回归。

### 其他控制器

| 控制器 | 作用 |
| --- | --- |
| `OrderController.php` | 历史/备用支付入口，含支付宝、微信 |
| `PairingController.php` | 匹配、语音/视频匹配 |
| `PubController.php` | 公共用户、版本、邀请码 |
| `AppUpdateController.php` | APP 原生版本检查，按 AppID、包名、平台、渠道和 versionCode 返回更新策略 |
| `MiController.php` | 拉黑、自动打招呼相关 |
| `CrontabController.php` | 定时/批处理 |
| `SmsController.php` / `EmsController.php` | 短信/邮箱验证码 |
| `WelopayController.php` | WeloPay 历史入口 |
| `SiteController.php` / `DemoController.php` | 示例/测试类接口，不作为主业务入口 |

### APP 版本检查

```text
POST /api/pub/app_update/check
```

请求必须包含 `app_id`、`package_name`、`platform`、`channel`、`version_name`、整数 `version_code` 和 `locale`。接口无需登录，只返回已发布且已到生效时间的更高版本。`update_mode=force` 或当前版本低于 `min_supported_version_code` 时，客户端必须强制更新。错误或非 HTTPS 发布地址不会下发给客户端。

## 4. 推荐页接口重点

推荐页核心：

```text
friend/user_list
```

排查顺序：

1. 前端 `swipe.vue` 请求参数。
2. `FriendController::user_list` 筛选条件。
3. `Model\User` 字段、头像、距离、认证、VIP、在线状态。
4. `py_user` 是否有可展示用户。
5. `py_follow`、`py_forbid_user`、`exclude_ids` 是否把用户排除完。

## 5. 聊天接口重点

聊天核心：

```text
chat/send
chat/history
chat/conversations
chat/mark_read
chat/recall
```

排查顺序：

1. `chatService.js` 是否调用接口。
2. `ChatController` 是否返回 `code=1`。
3. `py_chat_message` 是否写入。
4. `py_chat_conversation` 是否更新。
5. GoEasy 是否触达。
6. GoEasy 是已入队、已送达、失败重试还是死信。
7. GoEasy 客户端身份认证是否拒绝伪造用户 ID。
8. 自建 WebSocket 是否连接；多实例是否有节点路由。
9. 离线时 `py_user_push_device` 和 uniPush 是否工作。

## 6. 支付接口重点

订单创建：

```text
vip/add_vip_order
vip/add_recharge
```

支付创建：

```text
money/pay
```

回调/通知：

```text
money/notify_paypal
money/webhook_paypal
money/notify_cropay
```

排查顺序：

1. `py_vip_order` / `py_recharge_order` 是否创建。
2. 当前用户是否是付款人；VIP 的 `user_id` 是受益人、`other_id` 是付款人。
3. `money/pay` 是否返回支付 URL 或第三方数据。
4. 第三方是否成功支付。
5. 回调是否打到服务器。
6. 金额、币种、订单号是否匹配。
7. 是否触发 `finalizeVipOrder` 或 `finalizeRechargeOrder`。
8. 用户 VIP/积分/日志是否更新；同用户双充值并发时是否丢增量。
9. 返佣/权益失败是否进入补偿任务，而不只是写日志。

接口审查和回归矩阵见 `13-支付IM存储代码审查与整改清单.md`。

## 7. 接口排查顺序

1. 查前端实际请求 URL。
2. 查 H5/APP 的 API host。
3. 查 Nginx/HBuilderX 代理是否 strip `/api`。
4. 查 Hyperf 是否监听 `9510`。
5. 查控制器是否有对应方法。
6. 查 token/header/formData。
7. 查数据库和 Redis。
8. 查第三方服务日志。

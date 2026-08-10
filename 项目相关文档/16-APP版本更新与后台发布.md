# APP 版本更新与后台发布

更新时间：2026-07-26

## 1. 当前能力

APP 已实现服务端驱动的原生版本检查：

```text
APP 启动或设置页手动检查
-> POST /api/pub/app_update/check
-> Hyperf 按 AppID、包名、平台、渠道和 versionCode 选择发布版本
-> 普通更新：现在更新 / 稍后再说 / 忽略此版本
-> 强制更新：只允许现在更新
-> 打开应用商店或 HTTPS APK 下载地址
```

更新页面只在 `APP-PLUS` 自动执行，H5 不自动展示原生版本更新。

自动检查失败后会按两分钟退避重试；APP 从后台回到前台时也会判断是否需要补查。强制更新页面依次使用 `navigateTo`、`redirectTo` 和 `reLaunch` 打开，避免页面栈已满时跳过强更。

## 2. 部署前置

先备份目标数据库，再执行：

```text
后端+数据库 (1)\app_update_release.sql
```

脚本新增：

- `py_app_release`：版本、平台、渠道、更新策略和下载地址。
- `py_app_release_locale`：七种语言的更新标题和逐行公告。
- FastAdmin `version` 菜单名称更新为“APP版本发布”，并增加查看、新增、编辑权限节点。

脚本只准备结构和权限节点，不会自动创建已发布版本。
非超级管理员需要在后台角色权限中重新勾选“APP版本发布”的查看、新增和编辑节点。

## 3. 关键代码

```text
前端h5\h5\common\appUpdate.js
前端h5\h5\common\appUpdatePolicy.js
前端h5\h5\common\appUpdateText.js
前端h5\h5\pages\system\app-update.vue
前端h5\h5\pages\user\set.vue

tony.windwardasia.com\app\Controller\AppUpdateController.php
tony.windwardasia.com\app\Service\AppUpdateService.php
tony.windwardasia.com\config\routes.php

tonyweb.windwardasia.com\application\admin\controller\Version.php
tonyweb.windwardasia.com\application\admin\model\Version.php
tonyweb.windwardasia.com\application\admin\view\version
```

## 4. APP 身份配置

当前前端默认：

```text
AppID: __UNI__200F612
Android 包名: uni.app.UNI200F612
渠道: official
versionName: 1.0.2
versionCode: 102
```

配置位置：`前端h5\h5\common\api.js` 和 `manifest.json`。

正式发版必须同时确认 AppID、包名、签名证书和渠道。升级包必须与已安装包使用相同包名和签名，并且 `versionCode` 严格递增。

## 5. 后台发布步骤

1. 进入 `系统管理 -> APP版本发布`。
2. 新建记录并先保存为“草稿”。
3. 选择 Android/iOS 和实际分发渠道。
4. 填写目标 `versionName` 和整数 `versionCode`。
5. 选择普通更新或强制更新。
6. 普通更新填写稍后提醒小时数，并决定是否允许忽略。
7. 应用商店渠道选择“打开应用商店”；官网 APK 选择“浏览器下载 APK”。
8. 填写 HTTPS 地址、包大小；官网 APK 还必须填写 SHA-256。
9. 至少填写一种语言的公告标题和逐行更新内容。
10. APK 已上传或应用商店已审核可见后，才把状态改为“已发布”。

强制更新不能早于商店审核生效，否则用户会被拦在没有可下载版本的页面。

## 6. 策略说明

| 字段 | 作用 |
| --- | --- |
| `version_code` | 目标构建版本，客户端只接受更高版本 |
| `update_mode=optional` | 普通更新，支持稍后和按版本忽略 |
| `update_mode=force` | 所有更低版本强制更新 |
| `min_supported_version_code` | 普通更新中，低于该值的旧客户端仍强制更新 |
| `policy_revision` | 后台修改关键策略时自动递增，使旧忽略记录失效 |
| `publish_at` | 到达生效时间后接口才返回该版本 |
| `status=disabled` | 紧急下线错误发布 |

例：目标版本代码 `130`，最低允许 `120`。当前 `100` 强制更新，当前 `125` 普通更新，当前 `130` 不更新。

## 7. 更新跳转

| 渠道 | 点击更新后的行为 |
| --- | --- |
| Google Play/厂商商店 | 打开后台配置的商店 HTTPS 页面 |
| App Store | 打开 App Store 页面 |
| 官网 APK | 打开系统浏览器下载 APK，下载后由用户确认安装 |

普通 APP 不能静默安装 APK。官网 APK 首次安装可能要求用户允许浏览器安装未知来源应用。

## 8. 验收

- 无更新时不弹窗。
- 普通更新的三个操作分别生效。
- 稍后提醒到期前不重复弹出。
- 忽略当前版本后不弹，但更高版本仍弹。
- 同版本策略修订或强制更新能覆盖忽略记录。
- 强制更新无法通过返回键关闭。
- 自动检查失败不阻塞 APP，并在两分钟后或再次回到前台时重试；手动检查失败有提示。
- 页面栈已满时，强制更新仍能通过重定向或重新启动页面展示。
- 竖屏、横屏和短屏中更新按钮始终可见，较长更新内容可独立滚动。
- Google Play、官网 APK 等渠道返回各自地址。
- 后台下线错误版本后，客户端不再获取该记录。
- 关于页和设置页展示手机实际安装版本。

前端策略自动测试：

```powershell
$ErrorActionPreference = 'Stop'
Set-StrictMode -Version Latest

& npm run test:app-update
if ($LASTEXITCODE -ne 0) {
    throw "APP 更新策略测试失败，退出码：$LASTEXITCODE"
}
```

当前自动测试包括：

- 更新策略与失败重试判断：`14/14`。
- 强更导航运行时兜底：`2/2`。
- 更新链路契约：`7/7`。
- 语言选择：`7/7`。

### 8.1 上线后接口与 APK 检查

发布前必须在正式域名执行一次接口检查。以下两个地址都应返回 HTTP `200`：

```powershell
$ErrorActionPreference = 'Stop'
Set-StrictMode -Version Latest

$body = @{
    platform = 'android'
    app_id = '__UNI__200F612'
    package_name = 'uni.app.UNI200F612'
    channel = 'official'
    version_name = '1.0.2'
    version_code = 102
    locale = 'zh-cn'
}

foreach ($path in @('/pub/app_update/check', '/api/pub/app_update/check')) {
    $response = Invoke-WebRequest `
        -Uri ('https://ucooo.tech' + $path) `
        -Method Post `
        -Body $body `
        -ContentType 'application/x-www-form-urlencoded' `
        -TimeoutSec 10
    if ($response.StatusCode -ne 200) {
        throw "更新接口异常：$path，HTTP $($response.StatusCode)"
    }
}
```

缺少必填参数的请求应返回真实 HTTP `422`，数据库或版本服务异常应返回真实 HTTP `503`，不再只在 JSON `code` 中表示错误。

APK 发布前还要确认：

- 下载地址是公网可访问的 HTTPS 地址，没有登录、Cookie 或防盗链限制。
- `Content-Type` 使用 `application/vnd.android.package-archive` 或 `application/octet-stream`。
- 后台 SHA-256 与正式 APK 的 `Get-FileHash -Algorithm SHA256` 结果一致。
- 新旧 APK 的包名和签名证书一致，新 APK 的 `versionCode` 更高。
- 后台 SHA-256 用于发布和运维核对；系统浏览器下载后的覆盖安装安全性最终由 Android 包名和签名校验保证。

### 8.2 APP 表单与按钮发版检查

2026-07-24 注册“关于我”步骤曾出现 APP 按钮无响应：页面使用 APP 原生 `textarea`，提交按钮依赖 FirstUI 组件事件，且安装包仍是源码修改前的旧构建。处理 APP 表单时必须遵守：

- `fui-button` 对外派发的是 `click`，业务页面统一使用 `@click`，不得使用 `@tap` 监听该自定义组件。
- 普通 `view` 等原生视图的触摸命令使用 `@tap`。
- `textarea` 必须设置明确的宽度和高度，避免 APP 原生输入层覆盖后续按钮。
- 重要文本同时在 `input` 和 `blur` 时同步，提交前收起键盘；需要时支持键盘 `confirm`。
- APP 页面源码修改后必须重新构建安装包。只更新 H5 或只修改 `.vue` 文件不会改变手机中已安装的 APP。
- 发版前比较 `.vue` 源码与 `unpackage/dist/build/app-plus/app-service.js` 的修改时间，并搜索本次新增的类名或方法名，确认构建产物确实包含修复。

当前项目静态要求：业务页面中不得再出现 `<fui-button ... @tap="...">`。

### 8.3 相机与视频原生模块检查

2026-07-24 真人认证录像曾在 Android APP 弹出“打包时未添加 camera 模块”。原因是 `manifest.json` 只有 Android `CAMERA` 权限，没有在 `app-plus.modules` 中声明 HTML5+ `Camera` 原生模块。权限声明与原生模块是两个独立配置，缺少任意一项都不能完成录像。

涉及 `uni.chooseVideo()`、`plus.camera` 或拍摄入口的 APP 发版必须确认：

- `manifest.json -> app-plus -> modules` 包含 `"Camera": {}` 和 `"VideoPlayer": {}`；前者同时覆盖相机与相册，后者覆盖业务页面的视频播放和预览。
- Android 权限同时包含 `android.permission.CAMERA` 和 `android.permission.RECORD_AUDIO`。
- iOS 必须填写相机、麦克风、读取相册和保存相册四项用途说明，不能留空。
- 重新生成 APP 原生安装包；服务器部署、H5 更新和旧 WGT 包都不能给现有 APK 增加原生模块。
- 构建后检查 `unpackage/dist/build/app-plus/manifest.json` 的 `permissions` 包含 `Camera` 和 `VideoPlayer`，再安装到真机测试录像、确认、上传、提交和视频播放完整链路。
- Android 首次录像应出现相机/麦克风运行时授权；拒绝权限时页面应提示用户授权，不能误判为上传失败。

本轮源码对照结果：业务使用相机/相册和视频播放，因此启用 `Camera`、`VideoPlayer`；业务未使用扫码、定位、地图、录音、分享、第三方登录、通讯录或蓝牙，不增加对应模块。旧 `appPay/wxPay` 原生支付封装无调用且没有 SDK 配置，已删除；正式 PayPal/Cropay 继续走受限支付 WebView，不需要 `Payment` 模块。

本次原生模块修复对应前端版本：`versionName=1.0.2`、`versionCode=102`。发布后台也必须使用相同版本信息，不能继续发布 `101` 的旧 APK。

## 9. 当前边界

- 本功能是 APK/AAB/应用商店版本更新，不是 WGT 热更新。
- 已经安装且完全没有更新检查器的历史 APK，无法仅靠后台出现新弹窗；必须先发布一次包含本功能的桥接版本。
- 数据库补丁、正式 APK、HTTPS 下载地址和应用商店审核仍属于部署操作，代码提交不会自动完成这些外部步骤。

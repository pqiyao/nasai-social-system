# UCOOO 官网首页

这是 UCOOO 的单页推广官网。视觉上融合了 Character.AI Labs 的深色实验舞台、叠层卡片和轻快动效，以及中国色页面的全屏滚动换色。`湖水蓝 / HUSHUILAN / #B0D5DF` 是心情色谱的核心段落。

## 目录

- `index.html`：页面结构与推广文案。
- `styles.css`：桌面端、移动端和减少动态效果模式。
- `app.js`：导航、滚动换色、二维码、下载/H5 埋点。
- `config.js`：产品名称、版本、APK、H5 和接口地址。
- `downloads/ucooo-android.apk`：当前 Android 安装包。
- `assets/images/`：Logo 和临时人物素材，后续可直接替换为正式 APP 截图。
- `robots.txt`、`sitemap.xml`：搜索引擎抓取配置，默认正式官网为 `www.ucooo.tech`。

## 修改配置

所有经常变化的地址都在 `config.js`：

```js
window.UCOOO_SITE_CONFIG = {
  productName: "UCOOO",
  nativeName: "彼女レンタル",
  androidVersion: "1.3.0",
  androidSize: "21.8 MB",
  androidUrl: "./downloads/ucooo-android.apk",
  androidDownloadEndpoint: "/api/promo/download",
  h5Url: "https://ucooo.tech/",
  analyticsEndpoint: "/api/promo/track",
  privacyUrl: "https://ucooo.tech/#/pages/user/yinshi/yinshi",
  termsUrl: "https://ucooo.tech/#/pages/user/tiaokuan/tiaokuan"
};
```

替换 APK 后要同时更新 `androidVersion` 和 `androidSize`。替换图片时建议保持原文件名，或同步修改 `index.html` 中的路径。

## 本地预览

在 PowerShell 7 中执行，命令会在后台启动并检查预览地址：

```powershell
$ErrorActionPreference = 'Stop'
Set-StrictMode -Version Latest
Set-Location -LiteralPath 'C:\Users\yao\Desktop\纳赛祥海外社交源码\项目系统\官网'
$server = Start-Process -FilePath 'python' -ArgumentList @('-m', 'http.server', '4177', '--bind', '127.0.0.1') -PassThru -WindowStyle Hidden
$deadline = (Get-Date).AddSeconds(10)
do {
  try {
    Invoke-WebRequest -Uri 'http://127.0.0.1:4177/' -TimeoutSec 2 | Out-Null
    break
  } catch {
    if ($server.HasExited -or (Get-Date) -ge $deadline) {
      if (-not $server.HasExited) { Stop-Process -Id $server.Id -Force }
      throw '官网预览服务器未在 10 秒内启动'
    }
    Start-Sleep -Milliseconds 250
  }
} while ($true)
"官网预览已启动，PID: $($server.Id)"
```

浏览器访问 `http://127.0.0.1:4177/`。本地预览会直接下载目录中的 APK，不会经过正式统计接口。

## 域名与部署

推荐域名分工：

- `https://www.ucooo.tech/`：推广官网。
- `https://ucooo.tech/`：现有 H5 应用。
- `https://admin.ucooo.tech/`：现有后台管理端。

官网是纯静态文件，可直接部署到 Nginx。官网域名必须把 `/api/` 反向代理到 Hyperf API，并保留 `/downloads/` 为官网静态目录，否则下载统计接口无法工作。示例：

```nginx
server {
    listen 443 ssl http2;
    server_name www.ucooo.tech;
    root /www/wwwroot/ucooo-official-site;
    index index.html;

    location /api/ {
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_pass http://127.0.0.1:18080/api/;
    }

    location / {
        try_files $uri $uri/ /index.html;
    }
}
```

不要把推广首页覆盖到 `ucooo.tech` 的现有 H5 根目录；使用 `www.ucooo.tech` 可以让官网和应用同时保留。

如果最终不用 `www.ucooo.tech`，需要同步替换 `index.html`、`robots.txt` 和 `sitemap.xml` 中的 canonical、分享图及站点地址。

## 统计接入

1. 执行 `项目系统/后端+数据库 (1)/official_site_promotion.sql`。正式 Docker 部署也包含 `sql_patches/20260725_official_site_promotion.sql`。
2. 发布 Hyperf 的 `PromotionController.php` 和 `config/routes.php`。
3. 发布 FastAdmin 的 `Promotion.php`、`promotion/index.html` 和 `promotion.js`。
4. 在 Hyperf 生产环境配置：

```env
PROMO_TRACKING_SECRET=至少32位随机字符串
PROMO_ANDROID_DOWNLOAD_URL=/downloads/ucooo-android.apk
```

5. 后台重新登录或刷新权限缓存后，从“官网推广”查看访问、下载请求、H5 打开、渠道、按钮位置和趋势。

URL 可带渠道参数，例如：

```text
https://www.ucooo.tech/?utm_source=douyin&utm_medium=video&utm_campaign=launch
```

## 数据口径

- `page_view`：官网页面完成加载。
- `android_download_click`：用户点击 Android 下载按钮，仅代表点击意愿。
- `android_download_request`：下载请求到达后端并收到 302 跳转，是后台“下载量”的统计口径。
- `android_download_request` 只能由后端下载接口写入，公开埋点接口不会接受客户端伪造的下载请求。
- `h5_open_click`：用户在移动端打开网址，或在电脑端复制网址（通过 `open_mode` 区分 `direct` / `copy`）。
- “下载完成”无法仅靠普通网页准确确认；需要 CDN/对象存储日志才能进一步估算。
- “安装/激活”必须由 Android APP 首次启动时上报独立激活事件，当前官网统计不把下载请求冒充安装量。

## 上线检查

- Android 按钮能够下载正确版本 APK。
- 两个二维码可扫描，分别打开 Android 下载与 H5。
- `https://www.ucooo.tech/api/promo/download` 返回 `302`。
- 后台“官网推广”能看到新的下载请求。
- 手机端没有横向滚动，底部固定按钮不遮挡页脚。

第三方组件许可见 `THIRD_PARTY_NOTICES.md`。

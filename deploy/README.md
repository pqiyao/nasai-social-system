# Docker 部署（脱敏版）

本目录是从正式 Docker 部署包中整理出的**可公开配置**，用于通过 Docker Compose 编排 UCOOO 完整系统。仓库内不包含真实密钥、数据库密码、支付证书、签名证书与构建产物。

## 包含内容

```text
deploy/
|-- docker-compose.yml            # MySQL 8、Redis 7、NSQD、后台、API、用户端、官网编排
|-- .env.example                  # Compose 层环境变量示例
|-- .dockerignore
|-- docker/
|   |-- admin/                    # FastAdmin 运行镜像与 Nginx 配置
|   |-- backend/                  # Hyperf 运行镜像
|   |-- nginx/                    # 用户端 + API 反代配置
|   |-- official-site/            # 官网 Nginx 配置
|   |-- scripts/                  # prepare.sh / deploy.sh / check.sh / backup-production.sh 等
|   `-- env/                      # backend.env.example、admin.env.example（不含真实 env）
|-- sql_patches/                  # 增量 SQL 补丁
|-- self_hosted_im.sql
`-- packages/
    `-- haiwaishejiao.sql         # 主库初始化 SQL（供 MySQL 首次启动导入）
```

## 使用步骤

1. **准备源码与构建包**

   `docker/scripts/prepare.sh` 会从 `packages/` 读取以下构建产物：

   - `backend-api-*.tar.gz`（Hyperf 主后端）
   - `frontend-h5-*.tar.gz`（用户端 H5）
   - `admin-web-*.tar.gz`（FastAdmin 后台）
   - `official-site-*.tar.gz`（官网）

   请先根据源码自行构建并放入 `packages/`（可参考仓库根目录的部署文档与 `docker/scripts/package-for-github.ps1` 的打包流程）。

2. **准备配置**

   ```bash
   cp .env.example .env
   cp docker/env/backend.env.example docker/env/backend.env
   cp docker/env/admin.env.example docker/env/admin.env
   ```

   按实际环境填写数据库密码、Redis、PayPal / Cropay、GoEasy、uniPush、OSS 等配置。`docker/env/*.env`、`.env`、`runtime/` 已被 `.gitignore` 忽略，请勿提交。

3. **启动**

   ```bash
   bash docker/scripts/deploy.sh
   ```

   默认端口（仅监听本机，由宿主机 Nginx 负责域名与 HTTPS）：

   | 服务 | 端口 |
   | --- | --- |
   | 用户端 + API 反代 | `127.0.0.1:18080` |
   | 后台管理端 | `127.0.0.1:18081` |
   | 官网 | `127.0.0.1:18082` |

4. **上线前检查**

   - 使用 `docker/scripts/check.sh` 检查容器健康状态。
   - 修改后台默认管理员账号与密码，限制后台入口访问。
   - 在真实环境完成支付、IM、uniPush、OSS 上传的验收（见 `商用支付_IM_存储部署与验收文档.md`）。

## 说明

- 正式部署包中的生产文档、客户服务器信息、历史密码等未包含在本目录。
- 如只需本地开发，可直接按根目录 `README.md` 的「快速开始」启动，无需 Docker。
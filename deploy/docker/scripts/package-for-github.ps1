$ErrorActionPreference = "Stop"
Set-StrictMode -Version Latest

$source = Split-Path -Parent (Split-Path -Parent $PSScriptRoot)
$outputRoot = Split-Path -Parent $source
$stageRoot = Join-Path $env:TEMP ("ucooo-prod-package-stage-" + [guid]::NewGuid().ToString("N"))
$stage = Join-Path $stageRoot "ucooo-prod-docker-package"
$stamp = Get-Date -Format "yyyyMMdd-HHmmss"
$packageName = "docker-prod-deploy-ucooo-$stamp.tar.gz"
$packagePath = Join-Path $outputRoot $packageName

New-Item -ItemType Directory -Path $stage | Out-Null

try {
  $adminEnvPath = Join-Path $source "docker\env\admin.env"
  if (-not (Test-Path -LiteralPath $adminEnvPath)) {
    throw "缺少正式后台配置：$adminEnvPath"
  }
  $adminEnvLines = Get-Content -LiteralPath $adminEnvPath -Encoding UTF8
  $redisSection = @{}
  $inRedisSection = $false
  foreach ($line in $adminEnvLines) {
    $trimmed = $line.Trim()
    if ($trimmed -eq '[redis]') {
      $inRedisSection = $true
      continue
    }
    if ($trimmed.StartsWith('[')) {
      $inRedisSection = $false
    }
    if ($inRedisSection -and $trimmed -match '^([^=]+)=(.*)$') {
      $redisSection[$Matches[1].Trim()] = $Matches[2].Trim()
    }
  }
  if ($redisSection['host'] -ne 'redis' -or $redisSection['port'] -ne '6379' -or -not $redisSection.ContainsKey('db') -or -not $redisSection.ContainsKey('auth')) {
    throw "docker/env/admin.env 的 [redis] 必须包含 host=redis、port=6379、db 和 auth"
  }

  $composePath = Join-Path $source 'docker-compose.yml'
  $composeText = Get-Content -LiteralPath $composePath -Raw -Encoding UTF8
  foreach ($requiredSetting in @('REDIS_HOST: redis', 'REDIS_PORT: "6379"', 'REDIS_DB:', 'REDIS_AUTH:')) {
    if (-not $composeText.Contains($requiredSetting)) {
      throw "docker-compose.yml 缺少后台 Redis 兜底配置：$requiredSetting"
    }
  }

  $packagesDir = Join-Path $source "packages"
  $backendPackage = Get-ChildItem -LiteralPath $packagesDir -File -Filter "backend-api-*.tar.gz" |
    Sort-Object Name | Select-Object -Last 1
  $adminPackage = Get-ChildItem -LiteralPath $packagesDir -File -Filter "admin-web-*.tar.gz" |
    Sort-Object Name | Select-Object -Last 1
  $frontendPackage = Get-ChildItem -LiteralPath $packagesDir -File -Filter "frontend-h5-*.tar.gz" |
    Sort-Object Name | Select-Object -Last 1
  $officialSitePackage = Get-ChildItem -LiteralPath $packagesDir -File -Filter "official-site-*.tar.gz" |
    Sort-Object Name | Select-Object -Last 1

  if ($null -eq $backendPackage -or $null -eq $adminPackage -or $null -eq $frontendPackage -or $null -eq $officialSitePackage) {
    throw "缺少 backend-api、admin-web、frontend-h5 或 official-site 正式组件包"
  }

  $backendEntries = @(& tar -tzf $backendPackage.FullName)
  if ($LASTEXITCODE -ne 0) {
    throw "读取后端包清单失败：$($backendPackage.FullName)，退出码：$LASTEXITCODE"
  }
  $blockedBackendEntries = @($backendEntries | Where-Object {
    $_ -match '(^|/)\.env$' -or
    $_ -match '(?i)(^|/)certs/.*(key\.pem|\.p12)$'
  })
  if ($blockedBackendEntries.Count -gt 0) {
    throw "后端包包含环境文件或私钥，拒绝生成正式整包：$($backendPackage.Name)"
  }

  $adminEntries = @(& tar -tzf $adminPackage.FullName)
  if ($LASTEXITCODE -ne 0) {
    throw "读取后台包清单失败：$($adminPackage.FullName)，退出码：$LASTEXITCODE"
  }
  if (@($adminEntries | Where-Object { $_ -match '(^|/)\.env$' -or $_ -match '(?i)(^|/).*(key\.pem|\.p12|\.pfx|\.key)$' }).Count -gt 0) {
    throw "后台包包含环境文件或私钥，拒绝生成正式整包：$($adminPackage.Name)"
  }

  & tar -tzf $frontendPackage.FullName | Out-Null
  if ($LASTEXITCODE -ne 0) {
    throw "读取前端包清单失败：$($frontendPackage.FullName)，退出码：$LASTEXITCODE"
  }

  $officialSiteEntries = @(& tar -tzf $officialSitePackage.FullName)
  if ($LASTEXITCODE -ne 0) {
    throw "读取官网包清单失败：$($officialSitePackage.FullName)，退出码：$LASTEXITCODE"
  }
  foreach ($requiredEntry in @('./index.html', './app.js', './config.js', './downloads/ucooo-android.apk')) {
    if ($officialSiteEntries -notcontains $requiredEntry) {
      throw "官网包缺少必要文件：$requiredEntry"
    }
  }
  if (@($officialSiteEntries | Where-Object { $_ -match '(^|/)\.env$' }).Count -gt 0) {
    throw "官网包包含环境文件，拒绝生成正式整包：$($officialSitePackage.Name)"
  }

  $excludedFiles = @(
    (Join-Path $source "docker\env\backend.env"),
    (Join-Path $source "docker\env\admin.env"),
    (Join-Path $source ".env")
  )
  $componentPatterns = @("backend-api-*.tar.gz", "admin-web-*.tar.gz", "frontend-h5-*.tar.gz", "official-site-*.tar.gz", "*.partial", "*.tmp")
  $robocopyArgs = @($source, $stage, "/E", "/NFL", "/NDL", "/NJH", "/NJS", "/NP", "/XF") + $excludedFiles + $componentPatterns
  & robocopy @robocopyArgs | Out-Null
  if ($LASTEXITCODE -gt 7) {
    throw "robocopy failed with exit code $LASTEXITCODE"
  }
  $global:LASTEXITCODE = 0

  $stagePackages = Join-Path $stage "packages"
  Copy-Item -LiteralPath $backendPackage.FullName, $adminPackage.FullName, $frontendPackage.FullName, $officialSitePackage.FullName -Destination $stagePackages

  Push-Location $stageRoot
  try {
    & tar -czf $packagePath "ucooo-prod-docker-package"
    if ($LASTEXITCODE -ne 0) {
      throw "tar 打包失败，退出码：$LASTEXITCODE"
    }
  } finally {
    Pop-Location
  }

  $hash = Get-FileHash $packagePath -Algorithm SHA256
  Write-Host "Package: $packagePath"
  Write-Host "SHA256:  $($hash.Hash)"
  Write-Host ""
  Write-Host "Server deploy commands:"
  Write-Host "cd /root"
  Write-Host "tar -xzf $packageName"
  Write-Host "cd /root/ucooo-prod-docker-package"
  Write-Host "UPLOADS_DIR=/data/ucooo/uploads APP_DOMAIN=ucooo.tech ADMIN_DOMAIN=admin.ucooo.tech OFFICIAL_DOMAIN=www.ucooo.tech bash docker/scripts/deploy.sh"
} finally {
  if (Test-Path -LiteralPath $stageRoot) {
    Remove-Item -LiteralPath $stageRoot -Recurse -Force -ErrorAction Stop
  }
}

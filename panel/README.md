# VasmaX2 面板

托管面板使用 PHP 8.4、Swoole 6.3、Laravel 12、Octane 2.11 和 MySQL 8.4。管理员端使用 React 和 TypeScript，用户中心使用 Laravel Blade 和 Alpine.js。仅管理员可创建账号。 [锁定依赖](composer.lock) · [面板镜像](Dockerfile) · [VPS 部署](../deploy/VPS.md)

The managed panel runs PHP 8.4, Swoole 6.3, Laravel 12, Octane 2.11 and MySQL 8.4. The admin console uses React and TypeScript. The user portal uses Laravel Blade and Alpine.js. Only administrators can create accounts. [Dependencies](composer.lock) · [Panel image](Dockerfile) · [VPS deployment](../deploy/VPS.md)

本地字符和算术验证码使用 PHP GD 的 PNG 输出。托管镜像安装此扩展，独立安装请在开启本地验证码前确认 GD 支持 PNG。

下文保留 Xboard-Plus 的历史版本和安装资料，当前安装请使用上方的 VPS 部署指南。 The archived Xboard-Plus documentation follows. Use the VPS deployment guide above for current installations.

# Xboard-Plus

<div align="center">

🗃️ 上游 Xboard-Plus 历史资料（不适用于 VasmaX2 当前运行环境）

[![GitHub](https://img.shields.io/badge/GitHub-Xboard--Plus-181717?logo=github)](https://github.com/jungann2/Xboard-Plus)
![上游 PHP](https://img.shields.io/badge/PHP-8.2%2B%20upstream-lightgrey.svg)
![上游 MySQL](https://img.shields.io/badge/MySQL-8.0%2B%20upstream-lightgrey.svg)
[![License](https://img.shields.io/badge/License-MIT-yellow.svg)](LICENSE)

</div>

---

## 🔗 配套项目

| 项目 | 说明 |
|------|------|
| [🛡️ VasmaX](https://github.com/jungann2/vasmax) | 十五合一协议管理脚本（Go 重构版），支持 Xray-core + sing-box 双核心，一键安装 15 种协议组合 |

> 💡 **Xboard-Plus + VasmaX 搭配使用，效果极佳。** 面板负责用户管理、订阅分发、流量统计，VasmaX 负责节点部署、协议配置、证书管理。两者对接后可实现：用户自动同步、流量实时统计、到期自动停用、多节点集中管理。从单机自用到多用户运营，一套方案全搞定。

---

## 📖 简介

以下简介保留 Xboard-Plus 上游历史资料，仅用于来源和兼容性考据。VasmaX2 当前环境见本文开头的技术说明。

## ✨ 功能特性

- 🚀 上游历史版本使用 Laravel 11 + Octane
- 🎨 全新管理后台（React + Shadcn UI）
- 📱 上游历史用户前端为 Vue3 + TypeScript + NaiveUI，VasmaX2 已改用 Blade + Alpine.js
- 🐳 Docker 一键部署，开箱即用
- 🔐 本地验证码系统（字符 + 算术 + 密保卡多层防护）
- 🔌 插件架构，功能扩展不改主代码
- 📊 流量统计、用户管理、订阅分发一站式解决

## 🚀 上游历史安装步骤（不可用于当前版本）

### 第一步：更新系统并安装必要依赖

root 用户执行：
```bash
apt update -y && apt install -y curl socat wget git
```

非 root 用户执行：
```bash
sudo apt update -y && sudo apt install -y curl socat wget git
```

### 第二步：安装 Docker

```bash
# Install Docker Engine and Compose from the verified package source for your system.
```

> 安装完成后确认 Docker 运行：`docker --version`

### 第三步：克隆项目

```bash
git clone https://github.com/koajsj/vasmax2.git
cd vasmax2/panel
```

> 旧管理界面资源及当前恢复状态见 [上游记录](../docs/UPSTREAMS.md)。以下是上游安装步骤，用于参考。

### 第四步：初始化安装

```bash
docker compose run -it --rm \
    -e ENABLE_SQLITE=false \
    -e ENABLE_REDIS=true \
    -e ADMIN_ACCOUNT=admin \
    web php artisan xboard:install
```

> ⚠️ 安装过程中会显示管理员密码和后台路径，请务必保存

### 第五步：启动服务

```bash
docker compose up -d
```

安装完成后访问：`http://服务器IP:7001`

## 🔄 上游历史升级步骤（不可用于当前版本）

```bash
cd vasmax2/panel
# Follow the VasmaX2 deployment guide for backup, update and rollback.
```

---

## 🔐 Xboard-Plus 特色功能

Xboard-Plus 在原版 Xboard 基础上增加了多项安全增强与运维便捷功能：

### 🛡️ 多层验证码系统

支持本地字符验证码（可配置字符集、长度）和算术验证码，可独立控制前台/后台启用，无需依赖第三方服务，有效防御暴力破解和自动化攻击。

以下为上游历史界面。当前入口和账号流程见 [VasmaX2 交付说明](./docs/vasmax/delivery.md)。

| 前台登录 | 后台登录 |
|:---:|:---:|
| ![前台登录](./docs/images/front-desk-login.png) | ![后台登录](./docs/images/back-end-login.png) |

### 📊 密保卡系统

后台管理员登录支持密保卡二次验证（12×12 矩阵），每次登录随机抽取坐标验证，支持打印和导出图片，为管理后台提供额外的物理安全层。

密保卡的格值属于登录凭证，应仅由获授权的管理员保管。

### 📋 一键导入节点

在节点管理对话框中粘贴 VasmaX 分享链接（支持 vless / vmess / trojan / hysteria2 / tuic / anytls），自动解析并填入所有配置字段，大幅提升节点录入效率。

![一键导入节点](./docs/images/one-click-node-addition.png)

### 🔒 安全加固

- 验证码暴力破解防护：每个验证码首次验证后立即失效
- 路由级限速：验证码生成 30次/分钟，密保卡挑战 20次/分钟，密保卡验证 10次/分钟
- 场景自动检测：后端根据请求路径判断前台/后台，不信任前端传入的 scene 参数
- 统一错误信息：登录失败不区分"密码错误"和"密保卡错误"，防止信息泄露
- 输入格式验证：captchaId、challengeId 严格正则校验，answers 数量限制

### 🌐 多语言界面

前台和后台均支持中英文界面切换。

| 中文前台 | 中文后台 | English Frontend | English Admin |
|:---:|:---:|:---:|:---:|
| ![cn_user](./docs/images/cn_user.png) | ![cn_admin](./docs/images/cn_admin.png) | ![user](./docs/images/user.png) | ![admin](./docs/images/admin.png) |

## 📖 文档

### 部署指南
- [Docker Compose 部署](./docs/en/installation/docker-compose.md)
- [1Panel 部署](./docs/en/installation/1panel.md)
- [宝塔面板部署](./docs/en/installation/aapanel.md)
- [宝塔 + Docker 部署](./docs/en/installation/aapanel-docker.md)（推荐）

### 迁移指南
- [从 v2board dev 迁移](./docs/en/migration/v2board-dev.md)
- [从 v2board 1.7.4 迁移](./docs/en/migration/v2board-1.7.4.md)
- [从 v2board 1.7.3 迁移](./docs/en/migration/v2board-1.7.3.md)

## 🛠️ 技术栈

- 上游历史后端：Laravel 11 + Octane（当前 VasmaX2 为 Laravel 12）
- 管理后台：React + Shadcn UI + TailwindCSS
- 上游历史用户前端：Vue3 + TypeScript + NaiveUI（当前 VasmaX2 为 Blade + Alpine.js）
- 部署：Docker + Docker Compose
- 缓存：Redis + Octane Cache

## ⚠️ 免责声明

本项目仅供学习交流使用，使用者需自行承担使用后果。

## 🔔 注意事项

修改管理路径后需重启服务：
```bash
docker compose restart
```

## 🤝 贡献

欢迎提交 Issue 和 Pull Request。

---

# English

<div align="center">

🗃️ Archived Xboard-Plus upstream material (not the current VasmaX2 runtime)

</div>

---

## 🔗 Companion Project

| Project | Description |
|---------|-------------|
| [🛡️ VasmaX](https://github.com/jungann2/vasmax) | 15-in-1 protocol management script (Go rewrite), supports Xray-core + sing-box dual-core, one-click install for 15 protocol combinations |

> 💡 **Xboard-Plus + VasmaX work best together.** The panel handles user management, subscription distribution, and traffic statistics. VasmaX handles node deployment, protocol configuration, and certificate management. Together they enable: automatic user sync, real-time traffic stats, auto-disable on expiry, and centralized multi-node management. One solution from personal use to multi-user operations.

---

## 📖 Introduction

The following introduction preserves Xboard-Plus upstream history for provenance and compatibility reference. See the current VasmaX2 stack at the top of this file.

## ✨ Features

- 🚀 Historical upstream version powered by Laravel 11 + Octane
- 🎨 Redesigned admin interface (React + Shadcn UI)
- 📱 Historical upstream frontend used Vue3 + TypeScript + NaiveUI. VasmaX2 uses Blade + Alpine.js.
- 🐳 One-click Docker deployment, ready out of the box
- 🔐 Local captcha system (character + arithmetic + security card multi-layer protection)
- 🔌 Plugin architecture, extend features without modifying core code
- 📊 Traffic stats, user management, subscription distribution all-in-one

## 🚀 Historical upstream setup (not for the current version)

### Step 1: Update system and install dependencies

As root:
```bash
apt update -y && apt install -y curl socat wget git
```

Non-root:
```bash
sudo apt update -y && sudo apt install -y curl socat wget git
```

### Step 2: Install Docker

```bash
# Install Docker Engine and Compose from the verified package source for your system.
```

### Step 3: Clone the project

```bash
git clone https://github.com/koajsj/vasmax2.git
cd vasmax2/panel
```

> See the [upstream record](../docs/UPSTREAMS.md) for the legacy admin asset. The following steps are retained as an upstream reference.

### Step 4: Initialize

```bash
docker compose run -it --rm \
    -e ENABLE_SQLITE=false \
    -e ENABLE_REDIS=true \
    -e ADMIN_ACCOUNT=admin \
    web php artisan xboard:install
```

> ⚠️ Save the admin credentials shown during installation

### Step 5: Start services

```bash
docker compose up -d
```

Visit: `http://YOUR_SERVER_IP:7001`

## 🔄 Historical upstream upgrade (not for the current version)

```bash
cd Xboard-Plus
git pull
git submodule update --init
docker compose restart
```

---

## 🔐 Exclusive Features

Xboard-Plus builds on the original Xboard with enhanced security features and operational tools designed for production environments.

### 🛡️ Multi-layer CAPTCHA

Built-in character CAPTCHA (configurable charset: digits, uppercase, lowercase, mixed; adjustable length 4-6 or random) and arithmetic CAPTCHA (addition, subtraction, multiplication, division within 1000). Each type can be independently enabled for frontend, admin, or both — no third-party service required. Includes brute-force protection with per-captcha attempt limits and route-level rate limiting.

These screenshots document the original upstream interface. See the [VasmaX2 delivery guide](./docs/vasmax/delivery.md) for current entry points and account setup.

| Frontend Login | Admin Login |
|:---:|:---:|
| ![Frontend Login](./docs/images/front-desk-login.png) | ![Admin Login](./docs/images/back-end-login.png) |

### 📊 Security Card

Physical two-factor authentication for admin login via a 12×12 security card matrix (columns A-L, rows 1-12, each cell containing a 2-3 character alphanumeric code). On every admin login, 3-4 random coordinates are challenged. Cards can be generated, viewed, printed, and exported as PNG from the admin panel. A security card adds a second factor but can still be exposed through phishing or a compromised session.

Treat the values on each card as login credentials and keep them private.

### 📋 One-click Node Import

Paste a VasmaX share link directly into the node management dialog to auto-fill all configuration fields. Supports vless, vmess, trojan, hysteria2, tuic, and anytls protocols. Automatically parses transport type, TLS/Reality settings, SNI, path, service name, public key, short ID, fingerprint, obfuscation, and ALPN — eliminating manual entry errors and saving significant time when adding nodes.

![One-click Node Import](./docs/images/one-click-node-addition.png)

### 🔒 Security Hardening

- Each CAPTCHA is consumed on the first verification attempt
- Route-level rate limiting (captcha generation: 30/min, card challenge: 20/min, card verify: 10/min)
- Server-side scene detection based on request path — never trusts frontend-supplied scene parameter
- Unified error messages on login failure to prevent password/card oracle attacks
- Strict input validation with regex on all IDs and length limits on all user inputs

### 🌐 Multilingual UI

Full Chinese and English interface support for both the user frontend and admin panel.

| CN Frontend | CN Admin | EN Frontend | EN Admin |
|:---:|:---:|:---:|:---:|
| ![cn_user](./docs/images/cn_user.png) | ![cn_admin](./docs/images/cn_admin.png) | ![user](./docs/images/user.png) | ![admin](./docs/images/admin.png) |

## 🛠️ Tech Stack

- Historical upstream backend: Laravel 11 + Octane (current VasmaX2 uses Laravel 12)
- Admin Panel: React + Shadcn UI + TailwindCSS
- Historical upstream user frontend: Vue3 + TypeScript + NaiveUI (current VasmaX2 uses Blade + Alpine.js)
- Deployment: Docker + Docker Compose
- Cache: Redis + Octane Cache

## ⚠️ Disclaimer

This project is for learning and communication purposes only. Users are responsible for any consequences of using this project.

## 🔔 Notes

Restart required after modifying admin path:
```bash
docker compose restart
```

## 🤝 Contributing

Issues and Pull Requests are welcome to help improve the project.

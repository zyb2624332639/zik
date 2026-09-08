# 线上部署适配版（deploy/online）

本目录存放当前线上实际运行的文件快照，与 GitHub 源码 `haozhuma_source/` 的差异仅为 12 行路径重写（部署必需，因服务器 web 根目录只读）。

## 文件

| 文件 | 对应源码 | 差异 |
|------|---------|------|
| `index.php` | `haozhuma_source/index.php` | 6 处：`require __DIR__.'/alipay.php'` → `require __DIR__.'/assets/hz/alipay.php'`；6 处取卡链接 `get.php?token=` → `assets/hz/get.php?token=` |
| `get.php` | `haozhuma_source/get.php` | 1 处：`require __DIR__.'/index.php'` → `require dirname(__DIR__, 2).'/index.php'` |

## 线上文件布局

- 根目录（只读，属主 root）：仅 `index.php` 可覆盖
- `assets/hz/`（可写）：`get.php`、`alipay.php`、`404.html`、`index.html`、`robots.txt` 及 `data/`（原始解压备份）
- `/www/wwwroot/.trae_secure_data/`：运行时数据目录（代码自动降级到上级目录方案，71 个文件）

## 完整部署流程

见 `.monkeycode/MEMORY.md` 的 Operations & Deployment 条目（FTP 凭证、权限模型、`__lzprobe__.php` 探针技巧等）。

## 重新部署要点

1. 修改源码请改 `haozhuma_source/`，然后用同规则生成适配版（替换 alipay require + 6 处链接前缀 + get.php 的 2 级目录 require）
2. 客户取卡链接格式固定为 `assets/hz/get.php?token=xxx`，改路径必须同步 index.php 内 6 处 `site_url("get.php?token=`

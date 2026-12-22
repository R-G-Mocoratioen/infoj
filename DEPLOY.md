# 导出当前服务与云端恢复

日常改代码不需要重新导出数据。本地执行 `python manage.py update --local`；云端 `git pull --ff-only` 后执行 `python3 manage.py update` 即可。

## 本地完整导出（长任务，由你执行）

先提交本仓库里的代码改动，再在上一级工作目录运行：

```powershell
python .\infoj\manage.py export --local --output .\cloud-export
```

输出目录必须为空。它会先通过统一更新命令将已提交代码应用到本地服务，确保代码快照与运行版本一致，再打包代码 Git bundle、运行镜像和 MySQL 镜像，导出当前 SQL、网站 storage/题面图片/附件、题库及已编译的题目程序、judger 私有配置和 API 辅助文件。压缩采用流式 gzip，显示进度条、已处理 MiB、速度和预计剩余时间，写出大小与 SHA-256 清单。

SQL 和三个数据包导出期间，本地 Web/Judger 暂停写入；当前任务先完成并回传结果。数据导出结束或发生异常后会恢复原有服务，再继续导出镜像。题库约 15 GiB，整个过程会花较长时间。不要在导出过程中另开程序修改这些卷。输出目录含用户数据和密钥，应作为私有备份保存。

这里保存的是**当前本地状态**，也保留当前库里已有的本地验证账号/提交；不擅自删除或重写业务数据。不带迁移脚本、演练日志/代码历史、judger work/result 和题库迁移清单。根目录原有备份不变。

成功后，输出包含 `manifest.json`（`complete: true`）、`SHA256SUMS`、`RESTORE.txt`、`code.bundle`、`images.tar.gz`、`database.sql.gz`、`site-data.tar.gz`、`judge-private.tar.gz`、`problems.tar.gz`、`cloud.env` 和 `secrets/`。仅有 `.partial` 文件不算导出完成。

## 把导出目录传到新服务器（长任务）

例如将整个目录传到新服务器 `/opt/infoj-bundle`，使用本机密钥登录；以下地址替换为实际新服务器：

```powershell
scp -r .\cloud-export root@119.27.163.117:/opt/infoj-bundle
```

OpenSSH `scp` 在终端显示每个文件的百分比、速度和剩余时间。

## 云端恢复（长任务）

新宿主机需为 Linux x86_64，已安装 Docker Engine、Docker Compose、Git、Python 3.9+。镜像里的工具链与当前本地相同；无需在新服务器重新下载/构建 GCC 和 Python。

```bash
git clone /opt/infoj-bundle/code.bundle /opt/infoj
cd /opt/infoj
git remote set-url origin https://github.com/R-G-Mocoratioen/infoj.git
cp /opt/infoj-bundle/cloud.env .env
nano .env
python3 manage.py restore /opt/infoj-bundle
```

`.env` 默认公开 `0.0.0.0:80`，域名为 `infoj.ac.cn`，HTTP 协议。暂时使用新服务器 IP 时，将 `INFOJ_PUBLIC_HOST` 改为该 IP。使用已有 HTTPS 反向代理时，按实际情况设置 `INFOJ_PUBLIC_PROTOCOL=https`、`INFOJ_PUBLIC_PORT=443`，并将绑定地址/发布端口改为代理的上游地址；TLS 证书和 DNS 由云端环境配置。

恢复程序边读取边校验 gzip 包 SHA-256，导入镜像及数据，启动 MySQL 并导入 SQL，保留 OJ 账号密码与盐值。新 MySQL 实例会自动生成独立口令，并写入网站和 judger 私有配置；应用地址从 `.env` 设置，随后通过统一更新程序部署 Git 中的代码。它只接受空目标卷；若使用默认 `infoj-*` 名称时卷已包含数据，改 `.env` 中的 `INFOJ_VOLUME_PREFIX` 使用新名称。恢复过程中失败时不要对已有业务卷执行清空命令。

恢复完成后运行：

```bash
python3 manage.py status
python3 manage.py logs
```

以后修改源码：

```bash
git pull --ff-only
python3 manage.py update
```

修改 `.env` 里的端口后使用 `python3 manage.py up` 让 Compose 应用配置。域名/协议在首次恢复时写入应用私有配置；后续变更域名时同时调整 `/opt/uoj/web/app/.config.php` 和 judger `.conf.json` 中的 HTTP Host。

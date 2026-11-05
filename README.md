# infoj

infoj.ac.cn 的网页、PHP 后端和评测器代码。基于 UniversalOJ，保留原项目 LICENSE。

仓库约 51 MiB，包含运行需要的 JavaScript、CSS、字体和页面资源；不包含数据库、用户文件、提交记录、题面附件、具体题目数据、题目专用评测器、密钥或 Docker 镜像。

`web/` 为网站，`judger/` 为通用评测器。维护命令只需要宿主机 Python 3.9+、Git 和 Docker Compose；PHP、编译器和 Python 运行环境均使用现有 Docker 镜像。

本地修改后，在本仓库目录执行：

```powershell
python manage.py update --local
```

它自动使用已有的 `../local-runtime/compose.yaml` 和已有四个数据卷。完成后访问 `http://127.0.0.1:18080`。PHP/JS/CSS 修改会直接同步；C++ 评测器变化才会使用已安装的 GCC 重编译通用评测器。不会重新编译 GCC/Python，不需要重新导入数据库或题库。

更新会先校验改动的 PHP/Python、准备需要的评测程序，成功后等待当前评测完成，再短暂停止 Web、原子替换代码并恢复服务。数据库、用户提交、题库和私有配置继续使用原卷。删除已由该命令部署的源文件时，运行卷里的对应代码也会删除。新增文件会遵守 `.gitignore`。

提交代码并上传远程：

```powershell
git add .
git commit -m "Describe your change"
git push -u origin main
```

云端第一次恢复完成后，日常更新只需：

```bash
cd /opt/infoj
git pull --ff-only
python3 manage.py update
```

本地和云端用的是同一套更新程序。云端默认使用本仓库 `compose.yaml`；`.env` 保存域名、端口、镜像及卷前缀，`secrets/` 保存密钥，都不进入 Git。当前工作目录中，未创建 `.env` 时也会自动识别旁边已有的本地 Compose。

查看状态和日志：

```powershell
python manage.py status --local
python manage.py logs --local
# 只准备更新、检查和查看变更，不切换服务：
python manage.py update --local --plan
```

完整导出和新服务器恢复见 [DEPLOY.md](DEPLOY.md)。

已移除演练队列下界、题号白名单、`INFOJ_LOCAL_REHEARSAL` 分支、`INFOJ_TEST_DATA_ROOT` 测试入口及迁移构建观察器。题目数据就绪状态、读写锁、选手程序沙箱以及 judger 自身 600 秒 / 1024 MiB 保护保留。

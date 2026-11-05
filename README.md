# infoj

infoj.ac.cn 的网页、PHP 后端和评测器代码。基于 UniversalOJ，保留原项目 LICENSE。

仓库约 51 MiB，包含运行需要的 JavaScript、CSS、字体和页面资源；不包含数据库、用户文件、提交记录、题面附件、具体题目数据、题目专用评测器、密钥或 Docker 镜像。

`web/` 为网站，`judger/` 为通用评测器。云端部署与导出工具见后续提交。

已移除演练队列下界、题号白名单、`INFOJ_LOCAL_REHEARSAL` 分支、`INFOJ_TEST_DATA_ROOT` 测试入口及迁移构建观察器。题目数据就绪状态、读写锁、选手程序沙箱以及 judger 自身 600 秒 / 1024 MiB 保护保留。

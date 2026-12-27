# VmShell CloudNAT 0.9.36 本地源码验收

范围为本地源码、安装包、模拟控制端与隔离 Linux 网络。未连接生产账单系统或修改宿主机。示例地址均为文档地址。

| 需求 | 验收依据与结果 |
|---|---|
| 双 IPv4 分工 | Linux netlab 中入口 203.0.113.10，外侧测试端收到 TCP、UDP 的新出站来源均为 203.0.113.20 |
| 每户专用 SSH | 3001 转发至 10.100.1.2 的 22，3002 转发至 10.100.1.3 的 22。本轮验证 TCP 路径，未使用真实客户密码 |
| 另配 1000 个连续端口 | 10000–10999、11000–11999 每个号码均检查 TCP 和 UDP 请求及返回内容，核对实际客户机与端口，包含 TCP 10080 → 80 特例 |
| 参数与容量 | tests/pool.php、inlets.php、plans.php、reservations.php 覆盖锁、并发、保留号、101 租约多入口、独立出口及超售控制 |
| WHMCS 与 SolusVM | hooks.php、paid_lifecycle.php、solus.php、solus_tls.py 使用模拟回调、账单和本地 HTTPS 验证服务身份、开通、暂停、退款拒绝、恢复、终止和清单匹配 |
| 运营与客户自助 | admin.php、previews.py、browser_flow.py 等验证角色、表单、批量预览、映射、保存、重载、导出、390 和 1440 宽度布局 |
| 变更与追溯 | inventory.php、resize.php、trace.php、flows.php、jobs.php 覆盖重装换址、迁移、升级、历史归属、重试和回执 |
| 防护与可用性 | security.php、risk.php、fence.php、fail2ban.py、bridge_native.py、guest_inventory.py、transport.py 验证策略、来源限制、签名、mTLS、错误回执与恢复 |
| 运营计量 | metrics.php、traffic.php、quota.php、topups.php、notices.php 验证流量、超额、增购退款、对账复核、通知重试及 36 个本地化渲染 |
| 安装和恢复 | distribution.py 验证 WHMCS 包模拟激活、两种 ELF 架构、配置及摘要。backup.py 验证热备、恢复、损坏与错误密钥。AMD64 仅编译和结构检查 |

从源码 ZIP 解压后运行 tests/run.sh 得到 72 条 PASS，另外执行浏览器、传输、备份和来宾清单测试，Go vet 与 Linux AMD64 编译成功。源码 ZIP 从解压目录重新构建后逐字节一致。README 末节提供全端口实验复现方法。

## 正式使用前的独立验收

需在隔离 WHMCS 测试站与 SolusVM v1.29 上验证真实订单、Cron、回调顺序、主题与数据库字段。按实际供应商核实双 IP 路由、IPv6 路由、管理端口保留、网桥隔离、同步中断和应急回滚。首次安装先使用测试产品与测试虚拟机。商业网络吞吐、真实邮件投递和上游可用性未测。以下摘要对应首次本地验收时的安装包。GitHub 公开版补充 MIT 许可证及文档，重新打包时摘要会变化。

## 发布包 SHA-256

```
49e6a2a76475e17244d21ff12e7af567fd5fb057d3d0986371b4f206599e0dea  VmShell-CloudNAT-0.9.36-linux-amd64.zip
ce1753c684bcbc109499b88eea49d353dbb690f5be9b73af591391dee6ab8e56  VmShell-CloudNAT-0.9.36-linux-arm64.zip
d3ea00cd80bed3986975e426ed218ace4f509b178301e69947e919f391572ad8  VmShell-CloudNAT-0.9.36-src.zip
04456f8ce8535cd4ab26f07d4f69fc8c576f531590ead1dfc2ae7d5c3ee29ebb  VmShell-CloudNAT-0.9.36-whmcs.zip
```

## Linux 实验机结果

```
Linux (none) 6.12.123-0-virt #1-Alpine SMP PREEMPT_DYNAMIC 2026-12-19 22:42:30 aarch64 Linux
nftables v1.1.3 (Commodore Bullmoose #4)
PASS 10.100.1.2 10000 10999 1000 TCP + 1000 UDP
PASS 10.100.1.3 11000 11999 1000 TCP + 1000 UDP
PASS 203.0.113.10 tcp 3001 10.100.1.2:22/203.0.113.50
PASS 203.0.113.10 tcp 3002 10.100.1.3:22/203.0.113.50
PASS 203.0.113.10 tcp 10080 10.100.1.2:80/203.0.113.50
PASS 203.0.113.10 tcp 10000 10.100.1.2:10000/203.0.113.50
PASS 203.0.113.10 tcp 10999 10.100.1.2:10999/203.0.113.50
PASS 203.0.113.10 tcp 11000 10.100.1.3:11000/203.0.113.50
PASS 203.0.113.10 tcp 11999 10.100.1.3:11999/203.0.113.50
PASS 203.0.113.50 tcp 8080 203.0.113.50:8080/203.0.113.20
PASS 203.0.113.10 udp 10000 10.100.1.2:10000/203.0.113.50
PASS 203.0.113.10 udp 10999 10.100.1.2:10999/203.0.113.50
PASS 203.0.113.10 udp 11000 10.100.1.3:11000/203.0.113.50
PASS 203.0.113.10 udp 11999 10.100.1.3:11999/203.0.113.50
PASS 203.0.113.50 udp 8080 203.0.113.50:8080/203.0.113.20
PASS 10.100.1.3 tcp 22 blocked
PASS 203.0.113.20 tcp 3001 blocked
PASS 203.0.113.10 tcp 3001 blocked
PASS 203.0.113.10 tcp 3002 10.100.1.3:22/203.0.113.50
PASS 203.0.113.50 tcp 8080 blocked
PASS older signed state rejected
PASS 203.0.113.10 tcp 3001 10.100.1.2:22/203.0.113.50
PASS 203.0.113.10 tcp 3001 blocked
PASS 203.0.113.10 tcp 10022 blocked
PASS 203.0.113.10 tcp 3002 10.100.1.3:22/203.0.113.50
PASS 203.0.113.10 tcp 10080 10.100.1.2:80/203.0.113.50
PASS 203.0.113.50 tcp 25 blocked
PASS 203.0.113.10 tcp 3001 blocked
PASS 203.0.113.10 udp 11000 blocked
PASS 203.0.113.50 tcp 8080 blocked
PASS 203.0.113.50 udp 8080 blocked
PASS 203.0.113.10 tcp 3001 10.100.1.2:22/203.0.113.50
PASS 203.0.113.10 tcp 10022 10.100.1.2:22/203.0.113.50
PASS 203.0.113.50 tcp 25 203.0.113.50:25/203.0.113.20
PASS 203.0.113.10 tcp 10000 blocked
PASS 203.0.113.10 udp 10999 blocked
PASS 203.0.113.10 udp 10000 10.100.1.2:10000/203.0.113.50
PASS 203.0.113.10 tcp 10999 10.100.1.2:10999/203.0.113.50
PASS 203.0.113.10 tcp 3001 10.100.1.2:22/203.0.113.50
PASS 203.0.113.10 tcp 11000 10.100.1.3:11000/203.0.113.50
PASS 203.0.113.10 tcp 10000 10.100.1.2:10000/203.0.113.50
PASS 203.0.113.10 udp 10999 10.100.1.2:10999/203.0.113.50
RANGE_RESULT=0
```

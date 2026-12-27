# VmShell-NAT · CloudNAT 0.9.37

[MIT License](LICENSE) · [验收报告](ACCEPTANCE-0.9.36.md) · [模块源码](modules/addons/vmshell_nat) · [Linux 代理](agent)

**VmShell INC** 开源的 WHMCS 与 SolusVM 1 NAT 管理工具。默认示例使用独立入口和出口 IPv4，每户分配一个 SSH 端口及额外 1000 个 TCP/UDP 业务端口。支持客户自助映射、IPv6、流量配额、操作审计和签名规则同步。

当前为开发版，已完成隔离 Linux 实验。生产使用前请在独立测试站验证订单、虚拟机和网络配置。请勿在公开 Issue 中上传密码、私钥或真实客户资料。

独立编写的 WHMCS 附加模块和 Go 节点规则生成器。没有内置授权回调、生产凭据或旧模块代码。尚未上线。

## 一键安装 Linux NAT 节点 · v0.9.37

在独立 Linux 测试网关以 root 运行，需要 Bash、curl、有效 CA 和 systemd。支持 x86_64 与 ARM64。安装器通过 GitHub HTTPS 下载固定版本，验证内置 SHA-256 后安装代理、许可证和 systemd 服务及定时器。可先[阅读安装脚本](install.sh)。

```bash
( f=$(mktemp) && trap 'rm -f "$f"' EXIT && curl -q -fsSL --proto '=https' --proto-redir '=https' https://raw.githubusercontent.com/FoxBary/VmShell-NAT/v0.9.37/install.sh -o "$f" && bash "$f" --with-deps )
```

- 默认只安装，保留已有配置，不启动转发。可省略 `--with-deps` 跳过 apt 或 dnf 安装依赖。系统软件包可能触发服务操作，请先在专用网关测试。内容不同的既有安装会中止，不覆盖。
- **一条命令完成安装并启动**：先按下文通过控制端 `php bin/bundle.php cn01 新目录` 生成节点专用 node.json 和 link.json，连同该节点的 CA、客户端证书及私钥部署至 /etc/cloudnat/，文件归 root 所有，私钥权限 0600。确认专用 LAN 的网关为子网首个主机地址、入口及出口 IPv4 在 WAN 上、已启用 IPv4 转发。将上方命令末尾的 `--with-deps` 改为 `--with-deps --enable`。不要把任何私钥或真实配置提交至 GitHub。
- 启动前验证 mTLS、签名策略及 nft 语法。首次同步成功才启用每 60 秒同步的定时器。首次应用可能改变转发，回执若失败需核对现场规则。使用 `systemctl status cloudnat-agent.timer` 和 `journalctl -u cloudnat-agent.service -n 30` 查看结果。停用定时器不会清空已应用的规则。
- 使用默认服务时序，连接超时不超过 15 秒。自定义时序、网桥隔离、IPv6、Fail2ban 和离线恢复按下文单独配置。脚本不安装 WHMCS、SolusVM，不创建虚拟机或替换现有网络。仅下载校验可运行 `bash install.sh --verify amd64` 或 `bash install.sh --verify arm64`。

## 本地验证

使用 PHP 8.1+ CLI、pdo_sqlite、sodium、pcntl 和 Go 1.22+。仓库根目录执行 ./tests/run.sh。打开 docs/preview.html 浏览四台模拟客户的管理页。tests/hooks.php 模拟 WHMCS 回调，没有连接真实账单系统。Linux 测试机安装 nftables 和 unshare 后可在隔离环境以 root 运行 tests/linux-check.sh，使用单独的网络命名空间检查并重复加载规则。

## 测试站接入

仅复制 modules/addons/vmshell_nat，保留下划线使 PHP 函数和模块目录同名。不要上传仓库根目录。为测试站设置环境变量 CLOUDNAT_HOME，默认 /var/lib/cloudnat。使用 web 根目录外的专用目录，目录权限 0700，数据库和配置 0600。将 examples/config.json 复制到其中，填写测试数据。

server 对应 WHMCS tblhosting.server，products 是产品 ID 白名单。多个节点共用同一产品时必须提供下述可信清单。

现有 SolusVM 模块负责创建 VM。AfterModuleCreate 读取 tblhosting.dedicatedip，仅接收指定私网 /24 的 .2 到 .254。缺地址或冲突会记录 WHMCS 活动日志。AfterModuleSuspend、AfterModuleUnsuspend 和 AfterModuleTerminate 更新租约状态，DailyCronJob 回收隔离期满的记录。IPAM 也应遵守隔离期。修改地址池前须迁移已有租约。

示例入口 TCP 3001–3050 分别转发到客户 22，业务范围 10000–59999 按连续 1000 个端口分组，支持 TCP 和 UDP。reserved 中的端口导致整组跳过。客户产品详情支持每户最多 64 条自定义规则，目标端口留空恢复同端口映射。回程由连接跟踪处理，客户新出站连接使用出口 IP。

## 签名快照

在独立测试环境内设置 CLOUDNAT_HOME 并复制配置。给签名进程单独设置 CLOUDNAT_SECRETS（默认 /etc/cloudnat-control，预先创建，独立于数据目录）。执行 php bin/cloudnat.php init 一次，在节点单独复制 examples/node.json 并把 publicKey 改为输出的公钥。签名私钥不可分发。示例命令如下。

    php bin/cloudnat.php export cn01 > snapshot.json
    cd agent
    go build -o cloudnat .
    ./cloudnat -config /path/to/node.json < ../snapshot.json

快照含内网地址，经受保护通道传递，180 秒内有效。默认仅输出规则。Linux 的 -apply 参数会先用 nft -c 校验，再更新专用 ip cloudnat 表。仅用于独占的测试网桥和测试表。非匹配的 LAN 转发会被丢弃，禁止使用现有生产网桥。

## 自动同步与回执

控制端 control/sync.php 只允许独立的 mTLS 虚拟主机调用。deploy/sync.nginx.conf 为样例，需要替换域名、证书、FastCGI socket 和应用路径。只部署这个精确路由，不将整个仓库放入网站目录。证书验证信息必须由 Nginx 设置，禁止信任客户端提供的 HTTP 请求头。PHP 需要 openssl。专用 PHP-FPM 进程与 WHMCS 使用相同配置和数据库，签名密钥及证书映射文件仅供同步进程读取。密钥和 clients.json 置于独立、由管理员控制的目录，避免共享数据库目录的写权限影响密钥。

每台节点使用独立证书。CLOUDNAT_SECRETS/clients.json 为证书 DER 的小写 SHA-256（无冒号）到节点名的 JSON 字典。例如 {"证书指纹":"cn01"}。examples/link.json 提供节点连接参数示例，公钥与节点参数在 node.json。控制端私钥永远不向节点分发。

在独立 Linux 实验机上将 Go 二进制放入 /usr/local/sbin/cloudnat，参数放入 /etc/cloudnat。deploy 下的 systemd 服务和定时器用于约每分钟拉取并重试。网络请求由节点发起。每次先核验签名、节点、地址池、端口布局与时间，再检查持久版本，运行 nft 校验及事务更新。相同版本仅允许相同摘要重复执行。失败后保留新版本下限，拒绝更旧的配置。不得重置 /var/lib/cloudnat-agent/checkpoint.json 来回滚，必须发布更高版本。控制端按节点记录版本、最近回执和应用失败。只有隔离期满且存在最近 300 秒内的当前版本成功回执，才允许回收端口。

执行 python3 tests/transport.py 可独立测试同步流程。要求 Python 3 和 OpenSSL 3+。测试使用本机环回地址、一次性 CA 与客户端证书、模拟 FastCGI 参数及模拟 nft 执行器，真实执行 Go HTTPS 请求、PHP 签名与 SQLite 回执写入，不调用实际防火墙。

## 上线前

此为开发版。暂停与删除需等下一次同步，现有连接跟踪不会自动清理。节点回执仅说明 nft 命令返回成功，不等于外网可达。网络断开时沿用已有规则，尚无离线过期机制。正式部署前需验证实际宿主机定位、真实 WHMCS 主题及用户权限、双 IP 路由、上游安全组、IP 转发、虚拟网卡反冒用、二层隔离、IPv6、宿主机输入防护和异常恢复。不得在生产桥上直接试用。本模块单独不能完成租户隔离。本项目使用 MIT 许可证。

## 0.3 参数中心

1. WHMCS 插件后台按节点维护 7 项策略。SSH 内部目标、业务协议在存在活动或暂停租约时锁定。映射额度不能低于现有使用量。销售上限含隔离中占用的组，设为零仅暂停新分配。每次保存校验管理员会话、令牌和版本，并记录前后值。
2. examples/config.json 控制服务器 ID、适用产品、双 IP、私网 /24、起始端口、连续端口数、组数、保留端口及初始隔离期。已有节点禁止直接更换地址布局。上线前要把管理端口等填入 reserved。保留端口会使所在整组不可分配。
3. 复制 examples/deployment.json 到 CLOUDNAT_HOME。每个节点填写网卡、同步 URL、证书路径、间隔、启动延迟、随机延迟、请求超时、快照时效和时钟偏差。初始化密钥后执行 php bin/bundle.php cn01 /tmp/cloudnat-cn01-new ，输出目录须不存在。包含 node.json、link.json、systemd 服务及定时器，不含私钥。先对照测试机网卡与监听端口核对后再安装。修改部署参数后需重新生成和分发。旧节点需先升级 Agent 以识别新签名字段。
4. 控制端和节点配置保留协议限制。单节点最多 253 个可用地址，单户最多 64 条自定义映射。签名、双向 TLS、租户归属、端口不重叠和回执确认均不可关闭。

## 0.4 节点参数与本地沙盒

在项目目录执行 python3 bin/sandbox.py 打开 http://127.0.0.1:8787/ 。仅本机测试，不得公开代理或放入 WHMCS 网站。Ctrl+C 退出后清理本次临时数据库。cn01 带 4 个模拟租约，cn02 为空。可尝试修改 cn02 业务起始端口、预览、保存、刷新、预览撤销。执行 python3 tests/browser_flow.py 验证真实本机 HTTP 请求。

节点页开放 10 项网络参数与 8 项部署参数。保留本地的同步 URL、证书路径和密钥信任配置。新版本保存到 SQLite 的 cn_profiles，config.json 和 deployment.json 是初始化底稿。启动时先核对原始布局，再按节点加载最近的数据库版本。备份恢复必须包含底稿及数据库。不要绕过网页手改已接管节点的底稿。新建节点仍通过初始化配置。

新增网络与部署表单的预览票据绑定管理员、节点、版本和会话，5 分钟失效。后续其他预览会替换上一次票据。撤销某次及后续配置会创建新的版本，重新检查冲突，不会修改租约历史。已有任何租约时禁止调整网络及网卡。同步计时参数可调整。保存不自动改写节点文件，变更前暂停新订单并在重新生成、安装配置包、验证实际网络后再恢复销售。回执仅说明规则执行情况，不验证 systemd 定时器版本。

## 0.5 Linux 双地址隔离网络验收

在专用 Linux 测试环境中先运行 bash tests/preflight.sh。预检检查 nft 与已加载模块、命名空间及适用的 RPM 文件摘要，不修复或强制加载模块。发现完整性异常时暂停生产部署。

    ./tests/lab-fixtures.sh /tmp/cn-sample
    sudo bash /tmp/cn-sample/netlab.sh
    sudo env BACKEND=iptables bash /tmp/cn-sample/netlab.sh

生成目录必须不存在，仅在受信任的临时路径运行。第一条需要 PHP、Go。也可在 Mac 生成，复制 netlab.sh、netprobe.py 和六个 .nft 或 .ipt 文件到 Linux 专用临时目录。禁止传输 secret/ 或 state/。完成后清除临时目录。第二条运行 nftables 测试，第三条使用独立的 iptables 测试渲染器，两者结果不可互相替代。绝不要在宿主机默认网络空间直接使用生成的 .ipt 文件，里面含 FORWARD 默认 DROP。正式 Agent 拒绝将 -lab-iptables 与 -apply、-pull 同用。

脚本通过 unshare 创建独立的路由器、上游及两台客户的网络命名空间，使用示例网段，不向 Internet 发包。桥接口打开端口隔离。测试 SSH 目标端口用的是回显服务，不执行 SSH 身份认证。31 项覆盖两组 SSH、端口边界、TCP 覆盖、TCP/UDP 出口、客户隔离、出口拒绝入站、暂停、恢复及其他客户可用性。通过仅能证明该后端在当前 Linux 实验环境中的新连接行为。

### 0.5.1 · 签名快照与 Agent 实测

兼容 nftables 0.8。Agent 以 0600 临时规则文件完成检查与应用，退出时清理。使用可信 Linux 测试环境，先编译，再生成有效期 180 秒的测试快照。

    lab=$(mktemp -d)
    (cd agent && go build -o "$lab/cloudnat" .)
    tests/lab-fixtures.sh "$lab/sample"
    mv "$lab/cloudnat" "$lab/sample/"
    (cd "$lab/sample" && sudo env BACKEND=agent bash netlab.sh)

测试使用隔离网络及挂载空间。检查 32 项 PASS，包括拒绝重放旧快照。跨机测试只传 Linux 可执行文件、样例目录顶层的七个 JSON 文件及 netlab.sh、netprobe.py。禁止上传 secret 和 state 目录。测试结束后清理本次专用临时目录。

### 开发中 · 计算节点归属与端口库存

设置 CLOUDNAT_INVENTORY 指向独立控制程序生成的本机 JSON 文件。文件和父目录只允许可信发布者写入，PHP 进程只读。发布者应从 SolusVM 管理端和 WHMCS 数据库交叉核对服务归属，原子替换文件，禁止使用客户自填字段。示例中的 generated 必须换成实际采集的 Unix 秒数。

    {"generated":0,"services":{"8":{"server":7,"product":101,"owner":42,"node":"cn01","vmid":"kvm81","ip":"10.100.1.8"}}}

清单启用后，开通遇到超过 180 秒、地址或客户不符、VMID 已占用等情形将拒绝分配。绑定保留到租约隔离期结束并成功回收。未启用时仅支持唯一匹配产品的单节点路径。尚未连接真实 SolusVM 数据源。

库存显示端口组维度的余量，暂停和隔离继续占用，保留端口涉及的组不计入可用容量。此数值不表示计算、IPv6 或实际在线容量。

### IPv6 库存与客户中心

在节点参数下展开 IPv6 地址池，按行录入供应商已分配且专供当前节点的地址。系统只做 2000::/3 格式校验及全局去重，不证明归属、可路由或已配置。配额为每户 0–16 个，已有租约时不可调整配额。新开通在同一个事务中绑定 VMID、IPv4、端口组和 IPv6。暂停与隔离继续占用，回收需满足隔离期和最新节点回执条件。若每户要求 IPv6，可售数量取端口库存和可供 IPv6 户数的较小值。此阶段不自动向客户系统写入 IPv6，不应将独立预留地址用于已在节点上绑定的网卡。

客户中心随 WHMCS 语言切换中英文，随系统切换深浅模式。空内部端口保存会删除自定义覆盖并恢复同端口转发。连接信息下载不包含密码。运行 python3 tests/previews.py 使用独立临时 Chrome 配置生成 docs/client.html 和 docs/preview.html，可用 CHROME 环境变量指定浏览器。静态页面不保存设置。

### 按产品设置套餐

节点下的「WHMCS 产品套餐」读取已关联的产品编号。可配置名称、业务端口数、每户 IPv6、映射条数和每产品销售上限。套餐值独立于节点默认值，恢复默认可解除覆盖。节点映射策略仍为硬上限。库存按最少 IPv6 消耗优先计算最大可售台数，实际结果随下单顺序变化。历史无产品标记租约保守计入每个产品上限。

单户始终占用一个完整槽位，实际开放范围从槽位首端口开始。例如 1000 端口槽位上配置 200 端口套餐，首户只转发 10000–10199 及独立 SSH。未开放部分不分配给其他租户。新购套餐快照随租约保留至回收。产品改价、切换套餐、带宽和流量计费未在此处执行。先更新 Go Agent，再启用缩小端口范围的套餐，旧版会拒绝含新字段的快照。

### WHMCS 任务中心

四种成功回调先登记任务再处理 NAT 租约。任务与资源变更在 SQLite 写事务中关联，失败回滚本次资源写入并保存失败历史。不会重新调用 SolusVM 创建、扣款或销毁接口。相同事件合并，新事件覆盖尚未完成的旧任务。同步状态由节点回执更新，公网连通性需另行检查。

WHMCS AfterCronJob 每次取最多 50 条到期任务。失败后最早 1、2、4、8 分钟重试，实际间隔受 WHMCS cron 频率影响。第 5 次失败或身份、状态冲突进入人工复核。手动重新排队需要管理员会话及表单令牌，下次 cron 重新读取服务归属与状态。任务列表优先展示未完成的 100 项，单项展开最近 20 次变动。未取得 WHMCS 服务记录或本地数据库不可用时应检查 WHMCS 活动日志，不应将没有任务理解为网络已生效。

### 客户 IPv4 转发安全策略

先升级 Go Agent，再升级控制端。新快照新增 guard 字段，旧版节点会拒收。默认限制客户主动连接 TCP 25，已有邮件业务须先核对节点策略。管理员可按节点设置最多 512 个 IPv4 地址或规范 CIDR，双向阻止转发。客户可给自己的租约设置最多 16 个 SSH 来源，留空表示不额外限制。规则在 DNAT 后按目标客户的 SSH 内部端口匹配，覆盖所有映射到同一 TCP 端口的入口。节点黑名单优先。修改按原始连接方向生效，可能中断现有不合规连接。禁止 /0，复合网段须填网络地址。

范围仅限指定 WAN 与客户 LAN 之间的 IPv4 转发，不包括宿主机管理端口、客户自行运行的其他 SSH 端口、同桥二层通信或 IPv6。实验室增加拒绝备用 SSH 映射、其他客户不受影响、SMTP、双向黑名单、解除限制后恢复等测试。

### 节点监控和健康事件

新版 Linux Agent 在每次同步回执中带上 WAN 接口累计收发字节与丢包、启动标识、CPU 计数器、内存、负载及 conntrack 占用。控制端根据证书绑定节点并校验版本和摘要后入库。同步失败且无法提交回执时没有新样本。首次采样、节点重启、计数器倒退、网卡变更、采样间隔超过节点回执有效期时，不为受影响的速率补零。CPU 空闲时间含 iowait，内存使用量按 MemTotal 减 MemAvailable 计算。每台节点按秒合并采样，下一次上报时清理超过七天的历史。页面按加载时刻展示最近 61 个采样点，过期时仅展示历史。

AfterCronJob 检查监控心跳、节点回执和应用错误。CPU、内存或连接跟踪占用达到 90% 开启事件，低于 85% 恢复。缺少对应指标不会清除已有高占用事件。当前事件记录在模块数据库，页面展示最近 12 条。仅代表节点状态，不代表客户用量或外网质量。

### 通知中心

使用 WHMCS 的 localAPI。CLOUDNAT_MAIL 默认 off，admin 仅发系统通知，all 允许客户产品通知。请在测试 WHMCS cron 环境配置。CLOUDNAT_LANGUAGE=en 选择管理员英文，否则为中文。客户按 WHMCS 语言选择，未设置时英文。系统通知使用 SendAdminEmail 的 system 类型，产品通知使用 SendEmail 的 product 类型，发送前核对当前客户、服务、节点和状态。模块不存储 SMTP 密码。开通邮件代表节点回执，端口和来源变更邮件代表配置保存。

每次 AfterCronJob 最多提交 20 封。未开启渠道的待发记录在处理时标记 disabled，超过一天标记 expired。明确接口失败最多尝试五次，响应不确定或提交中超过 15 分钟标记 uncertain，须对照 WHMCS 发信历史复核。accepted 仅表示接口成功。DailyCronJob 生成上一 UTC 日运营汇总，UTC 每月一日另生成上月汇总。php tests/mail-preview.php > docs/mail.html 生成演示页面，不调用发信接口。

### 控制端加密备份与异地恢复

要求 PHP 8.1+、sodium、pdo_sqlite 和 SQLite 3.27+。在控制端全量安装项目文件到 /opt/cloudnat，WHMCS Web 根外独立运行。默认使用独立账户 cloudnat-backup；确保该账号能访问私有数据库目录、SQLite 及 WAL 文件和配置底稿，例如通过文件 ACL 提供所需权限。备份账户不能读取节点签名私钥。先在测试环境验证服务账户权限，切勿将数据库设为全局可读。将 deploy/backup.env.example 复制到 /etc/cloudnat-backup/backup.env。备份目录与密钥目录均须为该账号独占的 0700 目录。不要将备份目录设在 Web 路径下。只把此工具生成的归档放在此目录。

以备份账户执行以下命令。init 只运行一次，另行离线保管密钥。

    php bin/backup.php init
    php bin/backup.php create
    php bin/backup.php verify /var/backups/cloudnat/实际归档名.cnb
    php bin/backup.php restore /var/backups/cloudnat/实际归档名.cnb /私有演练目录/新实例

复制 deploy/cloudnat-backup.service 和 deploy/cloudnat-backup.timer 到 /etc/systemd/system，按实际路径同步修改服务文件中的目录和 PHP 路径。执行 systemctl daemon-reload，先用 systemctl start cloudnat-backup.service 核对 journalctl -u cloudnat-backup.service 的返回，再执行 systemctl enable --now cloudnat-backup.timer。每日 UTC 02:15 起随机延迟最多 15 分钟。默认保留最近 14 个归档，只有新归档通过恢复验证后才轮替。准备数倍数据库体积的空闲空间。临时快照在专用私有目录内为明文，异常断电后需检查 .cn- 临时目录。备份使用 VACUUM INTO，读高峰可能增加磁盘负载。归档加密使用 libsodium secretstream，逐块验证并核对最终标记、SHA-256、SQLite 结构和节点布局。

归档仅含 config.json、leases.sqlite 及可选 deployment.json。独立密钥、证书映射、实时 VM 清单、WHMCS 和 SolusVM 数据库需分别保管。离线复制归档和密钥到不同安全位置。恢复父目录须已存在且权限 0700，目标必须为全新绝对路径。恢复时不会自动启动任务、发送邮件或下发规则。切换前停止旧控制端写入，核对恢复后的服务归属、未完成队列、邮件状态、地址池和节点实际版本。若 Agent 的 checkpoint.json 版本比恢复点新，须先对照最新账单和分配记录重建缺失变更，禁止清除节点防重放检查或直接提高版本绕过校验。检查通过后再将测试控制端切换到恢复目录。运行 python3 tests/backup.py 进行本地演练。

### 客户网卡采样与额度通知

首先将独立同步入口请求体上限升级到 64k，再更新控制端和节点。节点需要 Python 3、virsh 以及来自可信管理端的本节点服务清单。仅同步目标节点的 VMID、node、ip 及采集 Unix 秒数 generated，格式同前述 services。不要分发完整跨节点清单、密钥或客户凭据。通过独立、可信的自动化程序在同步前执行以下命令，清单最长有效 180 秒。

    python3 bin/guest_inventory.py /受保护的目录/本节点清单.json

该命令只读 libvirt XML，核对域名及唯一匹配的桥接接口，将 VMID、IP、网卡名和接口索引原子写入 /etc/cloudnat/guests.json。目录和清单仅允许可信管理员写入。Agent 只统计已启用且匹配指定网桥的接口；控制端按当前节点、服务器 ID、VMID、租约 IP 和服务归属匹配。独立 NAT 网关没有本机客户 TAP 时不生成用量。真实 libvirt 和清单分发尚需联调。

套餐参数 trafficGiB 为月度双向合计，0 表示不设额度。以 UTC 自然月为单位，主机 TAP RX 计入客户上传，TX 计入下载，包含内网及链路开销。首次采样只建起点，缺口、重启、跨月和网卡变化不推算差额。到达 80% 和 100% 时按月去重提醒，跳过 80% 直接达到上限只发送上限通知。仅供运维参考，不计费、不断网。受控端时钟需同步，缺少可信样本时不回填节点总流量。

### 带宽策略和独立 IPv4 网桥

产品字段 mbps（0–10000，默认 0 不限）对上下行分别按十进制 Mbps 限制。使用 nftables 独立令牌桶，突发 64 KiB，超额丢弃，不提供保底带宽。每次规则替换重置令牌桶。先升级 Agent，再启用套餐，iptables 实验后端遇到限速时拒绝渲染。

可选 python3 bin/guest_inventory.py /可信清单路径 --bridge-guard 仅适用于单台节点的一座专用、静态 IPv4、所有端口均已启用 isolated 的客户网桥。要求 legacy ebtables 支持原子文件。工具核对 libvirt 域、桥、接口索引及 MAC 后，为桥的 INPUT 与 FORWARD 安装 CN_TENANTS 链。仅允许匹配的源 IPv4 和 ARP 地址，其余帧一律丢弃，包括 IPv6 和 DHCP。禁止用于普通宿主机管理桥、混合网络或双栈业务。不得与其他 ebtables 写入者并发运行。空清单拒绝覆盖，失败保留旧规则。启用前确认所有租户均已收录，网卡热插拔、重启须重新生成并核对。此工具不提供宿主机本机服务访问控制。

隔离实验使用 RATE_TEST=1 tests/lab-fixtures.sh 新目录，复制目录顶层 JSON、netlab.sh、netprobe.py、bridge-guard.sh 以及对应 Linux cloudnat 二进制，执行 sudo env BRIDGE_TEST=1 RATE_TEST=1 BACKEND=agent bash netlab.sh。通过 38 项含双向限速计数器与 MAC、IPv4 防冒用。

### 可选静态双栈隔离实验

仅在专用实验网桥、静态路由和双向永久邻居表环境使用。节点 deployment.json 可选 routed6 为已路由到该节点的规范 IPv6 前缀，例如文档地址 2001:db8:1::/64。节点本地前缀与签名快照中的活动地址同时约束转发。控制端地址池须排除网关和基础设施地址。本地可信服务清单必须额外提供每台客户 ipv6 字符串数组，供 guest_inventory.py --bridge-guard 核实。缺少 routed6 时保持默认仅预留模式。停止使用双栈前须单独核验并清理旧 ip6 cloudnat 表，移除配置字段不会删除既有策略。

此模式使用静态邻居绑定，禁止来自客户桥的本机 IPv6 输入，动态邻居发现、自动配置和 DHCPv6 不适用。外部到客户只放行套餐内原端口 TCP/UDP，禁止直接访问客户 SSH 内部端口。IPv4 端口映射和 IPv4 黑名单不自动转换成 IPv6 规则。带宽上限按地址族分别计算。不会自动修改客户系统、上游网络、真实网关或公网路由。

用 DUAL_TEST=1 tests/lab-fixtures.sh 新目录 生成测试数据。仅将顶层 JSON、dualstack.sh、bridge-guard.sh、netprobe.py 和新 Linux Agent 二进制 cloudnat 放在可信 Linux 实验目录。运行 sudo bash dualstack.sh，验证 11 项。Linux 实验用 veth 和文档地址，不代表运营商网络已开通。

### SolusVM 1 主控清单同步（可选，开发版）

采集器使用 PHP CLI、curl、pdo_mysql，通过 HTTPS 调用 node-virtualservers 并只读查询 WHMCS。按 examples/source.json 配置 masters（WHMCS 服务器 ID）、nodes（节点名称到 SolusVM nodeid）和 fields（产品 ID 到存放 vserverid 的管理员专用字段 ID）。WHMCS dedicatedip 必须等于该 KVM 的主 IPv4，且位于节点指定的私网 /24。订单不可编辑此字段。非此模型的产品需要先适配。主控 API 凭据应限制来源，数据库账户仅授予 tblhosting、tblcustomfields 和 tblcustomfieldsvalues 所需列的 SELECT。

1. 以独立用户 cloudnat-inventory 运行。将仅采集用户可读的 source.json（0600）放到 /etc/cloudnat-inventory。确保上级目录不可被非授权用户写入。
2. 创建 /var/lib/cloudnat-inventory，属主 cloudnat-inventory，组 cloudnat-readers，权限 0750。仅将需要读取的模块运行账户加入该组。同步程序不需要访问控制端签名密钥和租约库。
3. 创建 /var/lib/cloudnat-placement，属主为控制库运行账号（示例 cloudnat-control），组 cloudnat-readers，权限 0750。控制账号须能只读打开 SQLite3 数据库及其 WAL/SHM。按实际路径和账号核对 deploy/cloudnat-placement.service、cloudnat-inventory.service 和 timer，安装到 systemd。先单次运行服务检查 matched 和 issues，再启动每分钟同步。为 WHMCS 网页、队列和定时任务统一设置 CLOUDNAT_INVENTORY=/var/lib/cloudnat-inventory/inventory.json。
4. 退出码 0 表示成功，2 表示已发布有效项但部分服务存在冲突，1 表示采集失败且不替换原清单。超过 180 秒的清单禁止用于新分配。健康检查按全局清单在首个节点记录一次告警并跟踪恢复。该机制不会自动撤销已下发的规则。上线前须用测试订单核对主控返回字段、产品字段权限和实际 IP 模型。

### 暂停及恢复时的会话隔离（可选）

只在独立的 nftables NAT 网关启用。要求内核支持 ct mark，CloudNAT 独占租户转发流量的全部 32 位连接标记。与使用相同标记的策略路由、QoS 或其他防火墙不兼容。默认关闭。首次启用会中断现有未标记的连接，请安排维护窗口。

1. 先升级 Agent 和控制端。在 deployment.json 的对应节点设置布尔值 `"sessionFence": true`，用 bin/bundle.php 重新生成节点配置，并核对 node.json 同样启用。
2. 在控制端执行 `php bin/session-fence.php cn01 --apply`，替换为实际节点 ID。核对新修订的成功回执。两端配置不一致时，活动租约的规则会被拒绝，保留上次生效的规则。关闭时两端都显式改为 false 并重复操作。
3. 每次恢复分配新标记，不影响未暂停的其他租约。只在节点成功应用新快照后生效。旧连接跟踪条目自然过期，不执行全机 conntrack 清空。该功能不保证删除终端上的套接字。保留 cn_events 的分配、恢复及 fence-reset 记录。若恢复较旧的控制端备份，要先核对节点版本与连接标记，避免复用。
4. 隔离测试使用 `FENCE_TEST=1 tests/lab-fixtures.sh var/lab-new` 生成快照。将测试二进制、node.json、各阶段的签名 JSON 和网络测试脚本放入独立 Linux 测试机同一目录。不要复制 secret 和 state。运行 `FENCE_TEST=1 BACKEND=agent bash netlab.sh` 测试两户 TCP 长连接及恢复后的新连接。双栈另用 DUAL_TEST=1 FENCE_TEST=1 生成后运行 dualstack.sh。

### WHMCS 同节点套餐变更

AfterModuleChangePackage 成功回调将已有活动租约的变更入队。AfterCronJob 再读 tblhosting，核对目标产品、状态、服务、客户、节点、内网 IP 和已绑定的 VMID。仅变更产品 ID 时切换对应套餐，重复回调不重置已冻结权益。启用主控清单时目标产品也必须配置受保护的 vserverid 字段。

同节点变更保留 SSH、业务起始端口、已有映射、来源限制、IPv6 和流量计数。扩容只能在原端口组内进行，IPv6 仅补差额。库存不足时回滚 NAT 侧写入并重试。跨节点、映射超出新范围、需收回 IPv6 或未开启会话隔离时缩减端口等情形转人工复核。开启会话隔离后，变更套餐将轮换该租户的连接标记，现有连接需重连。其他租户标记不变。

任务等待节点成功回执后才生成套餐通知。WHMCS 计费与 SolusVM 上游操作不属于本地事务，待复核任务不会自动撤回上游变更。生产启用前须在测试站核对实际模块的 pid 参数与产品保存时序、定时任务、账单和回执。

### 月流量超额管理

在产品套餐中设置 trafficGiB 和 overageMbps。后者默认 0，仅提醒。非零时要求有月配额，且限速低于套餐原带宽（原带宽不限时允许设置）。按 UTC 自然月累计已核实的 TAP 双向字节。采样缺口不估算。无可核实的 TAP 数据时无法自动限速。套餐修改不追溯存量租约。

每次生成签名快照时复算活动租约，达到额度时降低上下行速率，下月或升级后额度充足时恢复。规则随下一次成功同步生效，节点离线期间维持上次状态。沿用 nftables 按地址族分别限速，不保证 IPv4 与 IPv6 合计限速。每次变更写入审计，节点回执成功后才生成生效通知，重复回执不会重复发送。实际客户发信需启用 CLOUDNAT_MAIL=all。

### 节点离线恢复（可选）

Agent 在 nftables 事务成功后，将原始签名快照及本地配置摘要以 0600 原子保存到 /var/lib/cloudnat-agent/applied.json，和 checkpoint.json 共用独占锁。请持久保存整个状态目录，禁止多节点共用。恢复时重新验签、检查配置与最高修订号和摘要、重新生成规则并执行 nft 校验。超出原签名时间窗口（默认 180 秒）、新版本应用失败后仅有旧副本、权限过宽或文件损坏都会拒绝恢复。离线恢复不会伪造主控回执。

在独立测试网关先完成一次在线同步，核实后再选择启用部署包中的 cloudnat-restore.service。命令为 `cloudnat -config /etc/cloudnat/node.json -restore -apply`。它是启动时的一次性恢复，在线同步仍由 cloudnat-agent.timer 执行。首次启动没有有效缓存时依赖正常同步。启动阶段应由外层防火墙默认隔离客户网桥。恢复失败不会清空运行中的规则，签名有效期只限制规则加载，不会自动终止已应用的规则。不要在生产宿主机手动删除规则表来做测试。

### 网关本机隔离及每户出站连接保护

新 deployment.json 示例启用 isolateGateway，旧配置没有此键时仍关闭。仅用于客户专用静态地址网桥，管理网络必须走其他接口。开启后丢弃从客户桥进入网关本机的 IPv4 包，包括访问网关自身的公网地址。不会放开公网端口。未设置 routed6 时还会阻断该桥的 IPv6 本机和转发流量，要求内核支持 ip6 nftables。需要 DHCP、动态邻居发现或其他宿主机服务时不得直接套用。网桥层应同时绑定租户身份并隔离桥端口，避免伪造来源。

gatewayDNS 和 gatewayNTP 默认关闭，仅允许活动租约 IPv4 访问网关私网 .1 对应的 TCP/UDP 53 或 UDP 123。不会自行安装或启动服务器。maxNewTCP 为每户每地址族每秒出站新 SYN 包上限，0 不限，最大 10000，突发量等于每秒上限。重传可计入，属于包速率限制，不能当作并发数。重新下发会重置令牌桶。

以上均为节点本地参数，修改后重新生成并安装 node.json。控制端显式配置 isolateGateway 时，巡检对照成功回执中的五个防护参数，缺项或不符时告警。回执反映 Agent 应用时的配置，不能代替持续核对内核中的规则。实验使用 ISOLATION_TEST=1 生成 fixtures 并以 ISOLATION_TEST=1 BACKEND=agent 运行 tests/netlab.sh 的隔离副本。

### 升级前配置管理员权限

本版在 WHMCS 自身的插件访问权限之上增加后台操作授权。**未配置时，能打开模块的管理员只有查看权限。** 在 Web 根目录外创建 /etc/cloudnat-admin/access.json，或由 PHP-FPM 使用 CLOUDNAT_ADMIN_ACCESS 指定绝对路径。参照 examples/admin-access.json 按实际 WHMCS 管理员数字 ID 建立映射，禁止直接套用示例账号。建议 root 管理文件与目录，PHP 运行账户仅有读取权限（目录 0750，文件 0640）。每次提交重新读取。缺失、格式不合法、文件为符号链接、文件或直接父目录可被组或其他用户写入时回退为只读。

| 角色 | 可写操作 |
|---|---|
| owner | 全部后台操作，包括节点通用策略 |
| operations | 对允许重试的任务重新排队 |
| security | 网络黑名单与 SMTP 转发策略 |
| catalog | 保存、重置套餐 |
| network | IPv6 地址池、网络及部署参数预览、回滚预览与提交 |
| viewer | 无 |

角色控制后台写入，不限制已获 WHMCS 模块访问权的管理员查看全局数据。客户自助、定时任务、生命周期钩子和系统 CLI 仍使用各自的身份验证。后台审计记录账号、角色、时间、动作、目标和结果，不保存提交令牌。界面可搜索最近 100 条管理员请求，原始业务审计单独保留。“请求已处理”不代表节点已经执行，请检查同步回执。“待核实”表示请求已登记但最终状态尚未写入。

### 历史端口归属查询

进入「操作审计 → 历史端口归属」，填写公网入口 IPv4、端口、协议和 UTC 时间（YYYY-MM-DD HH:MM:SS）。展示候选客户、服务、虚拟机标识、内网目标端口及依据的规则回执。内外端口不同时使用当时的映射，SSH 仅识别 TCP。查询本身登记操作者和结果，不记录提交令牌。

从升级后的第一份成功回执开始留档。同一版本在回执有效期内连续确认只续期，超时后的新回执不会填补历史空窗。暂停与终止后的成功回执不再包含该租约。端口回收后仍保留旧归属。在版本切换的同一秒会提示歧义。回执时间取自控制端，不能证明实际连接、访问者身份或精确切换时刻。共享 SNAT 出口溯源需要独立流记录。历史表包含客户标识及网络信息，随 SQLite 备份保存，目前不自动删除。

### 共享 IPv4 出口连接采样（可选）

默认关闭。仅在具备合法授权、已告知用户并确认留存要求的节点启用。先启用 sessionFence，并在对应 deployment.json 节点设置 flowSamples 为 true，重新生成及安装本地配置。需要可读的 /proc/net/nf_conntrack，仅采集与当前激活标记匹配、有应答的 IPv4 TCP 已建立连接和 UDP 映射。按节点同步间隔采样，每轮最多 96 条、16 MiB 或约 750 毫秒。超过限制、文件不可用或回执容量不足时标记采样不完整或不可用。采样会遗漏短连接，在高负载节点也可能持续遗漏表尾记录。不能作为完整流日志。未采集通信内容。

「操作审计」下仅 owner 和 security 可按出口地址、转换后的源端口、协议和 UTC 时间查询前后五分钟的候选记录。需结合对端地址、端口和其他独立证据核实。多个客户可同时使用相同的公网源端口连接不同对端。样本表示内核映射存在，不证明具体用户身份或传输内容。默认查询最近七天，成功回执时清理七天前样本。离线时物理清理可能延后，历史备份按独立保留策略管理。关闭采集时先关闭节点回传，再关闭控制端写入。

### 节点维护与新分配暂停

主管理员在「策略与安全」的「新租约分配」填写原因后暂停。控制端库存归零，现有客户转发、续费恢复、暂停、终止和安全策略仍可执行。该操作不会修改 WHMCS 商店库存、停机或阻止上游创建虚拟机。需要停止收单时另行在 WHMCS 下架对应产品。

新租约任务标为维护等待，暂停期间不消耗失败重试次数。单一候选节点可在清单离线时先排队，共享产品仍要求可确认归属。恢复须收到当前版本的有效成功回执，管理员填写恢复原因并提交后，下一轮定时任务按队列处理，重新核对客户、产品、机器归属、服务状态及可用容量。取消或终止会覆盖先前等待任务。操作保留审计并按管理员通知设置入队。

### 0.6.0 · 开发版验收

本版覆盖套餐调整、按租户计量、双栈防护、会话隔离、签名恢复、审计和加密备份。示例配置仅供测试。每次采集前自动导出当前节点的 server、products、subnet。采集账号不读取控制库。新增节点或产品仍需在 source.json 配置可信远端映射。升级先安装新采集服务并生成带 placementDigest 的清单，再切换模块。缺失或不匹配的摘要会阻止依赖清单的新分配，不影响已有规则。

本地验收需要 PHP 8.1+ CLI、PDO SQLite、sodium、curl、openssl、pcntl、Go 1.22+、Python 3、OpenSSL 命令行及 Chrome。生产采集另需 PDO MySQL。解压后先验证清单，再运行测试。预览测试会重新生成演示页面。

```sh
shasum -a 256 -c SHA256SUMS
bash tests/run.sh
python3 tests/previews.py
python3 tests/browser_flow.py
python3 tests/transport.py
python3 tests/backup.py
python3 tests/guest_inventory.py
(cd agent && go vet ./... && CGO_ENABLED=0 GOOS=linux GOARCH=amd64 go build -o /dev/null .)
```

使用 `python3 bin/release.py` 重新打包。文件变更需人工核对 release-files.txt。校验清单用于检测损坏，发布来源需另行验证。上线前需在隔离的 WHMCS 和 SolusVM 测试环境验收开通、暂停、续费恢复和删除。

### 0.6.2 · 重装与身份复核

启用可信清单后，例行健康检查逐节点核对正常和暂停中的租约。核对项目包括服务所属账号、产品、节点、WHMCS 服务器、VMID 和内网 IPv4。相同身份重复开通沿用原 SSH、业务端口和转发配置。发现差异时触发 lease_identity 告警，暂停恢复和自定义转发修改，仍允许停机隔离与退租。清单过期不会解除告警。采集时发现同节点同一私网地址对应多台 KVM 会拒绝发布，包括未关联客户的 KVM。

此校验不会主动撤销已下发的转发。若地址已被其他虚拟机占用，应先暂停对应租约并核对节点回执，再复核 SolusVM、WHMCS 和网桥绑定。重装后若 VMID 改变，不自动转移租约。

### 0.6.3 · 身份冲突自动隔离

默认仅告警。使用可信清单时，可在 deployment.json 的节点对象内启用 `"isolateIdentityConflict": true`。先启用并验证 sessionFence，避免已有连接继续沿用旧会话。巡检仅对完整记录中的节点、服务器、VMID、客户归属、私网地址冲突暂停该租户的 NAT 规则。缺失、过期、采集报错或仅产品变化时只告警。操作不会关闭虚拟机、扣费或改 WHMCS 状态。撤销需等待 Agent 拉取生效，离线节点无法保证即时生效。

在任务页查看撤销版本和回执。修正上游身份后，等有效节点回执到达，由有重试权限的管理员批准恢复。执行时再次核对清单和 WHMCS Active 状态。恢复后还须核对新版本回执及外部连通性。退租仍按原来的冷却期回收。

### 0.6.4 · 动态概览

管理员打开概览后默认每 30 秒更新，可选手动、15 秒、30 秒、60 秒。切换分区或隐藏标签页后暂停定时请求，失败保留上次数据并延长重试间隔。仅更新概览，其他分区和未提交表单保留原状态。概览时间为控制端读取时间，采样时间为收到节点指标的 UTC 时间。CPU 条形图按最近 24 个样本排列，缺失的速率显示为 —。静态预览不发起请求。反向代理应保留 X-CloudNAT-Overview 请求头，禁用管理页缓存，避免记录该令牌。

### 0.6.5 · 节点安全下线和恢复

先在 WHMCS 停售相关产品或调整订单落点，再进入节点设置暂停分配。归档仅对主管理员开放。必须清空活动、暂停及冷却期租约，处理相关未完成任务，确认最新规则回执。暂停后需收到新版采集器的有效清单，节点来宾数为零，无未决身份问题，关联产品无等待绑定的订单。共享产品归属不明时会阻止归档。未开启可信清单时不可归档。

输入节点名和原因后，提交时会在事务中复核。归档保留节点配置、IP 占用、审计历史和采集映射，暂停节点健康检查。不会删除主机、停止 Agent 或取消 WHMCS 订单。请保持 SolusVM API 采集可用。恢复先回到维护状态，必须取得新版本回执才能重新分配。外部系统与本地数据库之间没有分布式事务，下线前仍需冻结外部创建操作。

### 0.7.0 · 新节点登记

1. 在 deployment.json 为新节点准备独立部署参数（沿用 examples/deployment.json 的字段，使用实际接口、控制端地址及各自的 mTLS 证书），在新节点对象中追加下列 enroll 字段。不要在 config.json 重复添加相同节点。以下地址仅供文档演示。

```json
{"enroll":{"server":8,"products":[102],"subnet":"10.101.1.0/24","ingress":"203.0.113.11","egress":"203.0.113.21"}}
```

2. 使用可信清单时，先在独立采集账号的 source.json 配置 masters、nodes 和 fields 映射，并新增顶层字段 `"candidates":{"cn02":{"server":8,"products":[102],"subnet":"10.101.1.0/24"}}`。确保现有节点已完成常规采集。使用 cloudnat-inventory.service 的用户、组和环境运行 `php /opt/cloudnat/bin/refresh-inventory.php --preflight cn02`。预检输出到独立的 preflight-cn02.json，不替换现用清单。预检要求节点没有来宾，清单没有未决归属，180 秒内完成登记。
3. 主管理员进入网络部署，核对节点编号、入口、出口、产品和私网，设置 SSH 起始端口、业务端口区间、保留端口和冷却期，预览后确认。新节点记录存入 SQLite，初始维护中。配置包生成、客户端证书核对和实际安装须单独完成。
4. 立即重新运行常规采集。登记前须有当前有效清单，登记后按下述规则过渡。确认节点回执及采集正常后，在设置中开放分配。不得将候选节点的证书、密钥或访问凭据放入公开源码。

### 0.7.1 · 登记期间的清单衔接

登记时记录当前有效清单的 SHA-256 与新拓扑摘要。只有内容完全相同、原采集时间未超过 180 秒、拓扑仅增加一个仍在维护中的节点时，原节点才可继续用旧清单匹配。常规健康检查确认新拓扑、开放新节点或提交配置变更后，过渡记录失效。新增节点开放分配必须使用匹配完整拓扑的新清单。过期、文件被改写或采集延迟仍可能导致新申请重试。

控制库首次使用可信清单或发现已有 VM 绑定时永久记录该要求。网页、CLI、队列和定时任务须统一设置 CLOUDNAT_INVENTORY。漏配时健康检查告警，禁止新分配、修改映射、恢复及登记，仍允许暂停和退租。误配置时先修复环境变量和采集服务，勿手工删除数据库标记。

### 0.8.0 · 创建前预留

默认关闭。对可唯一匹配服务器及节点的产品，在 WHMCS 网页和定时任务环境定义 CLOUDNAT_RESERVE_PRODUCTS=101,102。CLOUDNAT_RESERVE_TTL 默认 900 秒，可设 60 到 3600 秒。PreModuleCreate 使用 WHMCS 服务记录核对所属客户、产品和服务器，成功后预留一个端口组及套餐对应的 IPv6 数量。匹配不唯一、维护中或库存不足会请求 WHMCS 中止创建。未配置的产品不触发预留。此步骤在模块创建前触发，不锁定购物车，也不验证到账。参考 [WHMCS 模块钩子](https://developers.whmcs.com/hooks-reference/module/)。

预留不下发转发。开通成功后转换为租约，创建失败回调或退租时释放，过期由定时任务回收。未收到失败回调的取消订单最迟在 TTL 到期后释放。超过 TTL 才完成的开通需重新竞争库存，可能转入复核。请按实际部署耗时预留余量。存在预留时禁止修改节点套餐、地址池、相关网络布局和分配策略。任务页可查看预留记录，资源概览中的可售容量已扣除在途预留。上线前在测试 WHMCS 核实 pid、serviceid 和 serverid 参数以及失败回调行为。

### 0.8.1 · 可选首单付款核验

在网页、定时任务和 CLI 环境统一配置 CLOUDNAT_PAID_PRODUCTS=101,102。列出的产品同时启用创建前预留。仅适用于 WHMCS 正价首单且节点可唯一匹配的产品。核对服务、客户、订单、账单、Hosting 明细、正金额及 Paid 状态。免费试用、零元账单、非标准明细与迁入服务请勿直接启用。不会请求扣款或修改账单。此检查信任 WHMCS 数据库，不代替支付渠道到账核对。

预留时记录订单号和账单号，首次分配及其重试会重新查询，若原账单被替换或退款则转人工复核。已开通服务的续费、退款及暂停由 WHMCS 生命周期处理。失败回调仅释放本次请求记住的预留，无法匹配时等待超时。测试使用模拟 WHMCS 钩子和独立 SQLite 账单数据，正式启用前须在同版本 WHMCS 测试站核对数据库结构、状态值及实际开通回调。

### 0.8.2 · 本月流量加购

默认不读取加购订单。请在隔离测试站建立专用的一次性 WHMCS 产品附加项，在定时任务环境设置 CLOUDNAT_TRAFFIC_ADDONS='{"5":10,"6":50}'，键为附加产品 ID，值为每个已付实例的 GiB。CLOUDNAT_BILLING_TZ 设为 WHMCS 存储 datepaid 使用的时区，如 Asia/Shanghai。仅支持每条实例购买一份，不能用作循环续订包。启用前确认本月历史订单也应计入。额度按 UTC 自然月有效，不结转。

AfterCronJob 只读核对订单、账单、Addon 明细及服务归属。仅对已有有限流量套餐、活动服务和付费附加实例登记。实例 ID 与明细 ID 各自唯一，重复运行不累加。下个节点同步周期重新计算限速。已登记项退款或明确取消时撤回，无法核对时保留并计入 WHMCS 活动日志 review。主管理员在审计页筛选最近 100 条加购记录。停用采集不会清除已登记额度，停用后也不会自动追踪退款。部分退款、跨月补发和重新支付已撤回实例需人工复核。真实 WHMCS 数据表和开通流程尚待验收。

### 0.8.3 · 动态风险端点（可选）

复制 examples/domains.json 至 /etc/cloudnat-risk/domains.json，文件和父目录仅允许管理员写入，授予控制账号读取权限。示例禁用且地址不可用于真实封禁。domains 逐域名指定已核对的专用公网 IPv4 范围（/24 至 /32）。protect 填入必须保护的管理、监控、DNS 和业务地址或网段。不要批准共享 CDN 网段。确认后将 enabled 改为 true。用控制账号运行 php bin/risk-refresh.php，核对结果及节点回执，再按实际路径和系统账号安装 cloudnat-risk.service 与 timer。关闭时显式设置 enabled=false 并成功运行一次。

定时器每 60 秒刷新。仅合并获批准的 IPv4 A 记录，保留已有记录至 TTL 加 60 秒（最短 120 秒、最长 3600 秒）。解析异常不续期，控制端生成下一份快照时剔除过期端点。手工规则独立保留，合并超过 512 条拒绝更新。节点设置页显示动态端点和异常。规则作用于客户经 WAN/LAN 转发的双向 IPv4 流量，覆盖所有端口，不处理宿主机本机流量、IPv6 或应用层域名。实际生效取决于 DNS 结果、刷新周期和 Agent 同步，不保证覆盖所有矿池或短 TTL 地址。

### 0.8.4 · 双栈风险端点

双栈节点可在同一域名的范围列表中以空格追加审核过的 IPv6 专用前缀（/64 至 /128）。protect 同样支持混合地址。先升级 Agent，再启用 IPv6 范围。旧版严格解析器不能接受新增的 deny6 字段，无 IPv6 封禁时快照省略此字段。

仅配置 routed6 的节点可使用此功能。核准的 AAAA 地址逐个以 /128 双向拦截，排除受保护范围和本地路由前缀。IPv4 与 IPv6 合计最多 512 条。启用后检查节点已应用的版本及回执，确认正常业务仍可访问。域名解析和规则同步存在延迟，未批准的地址不会自动封禁。

### 0.9.0 · 按槽位固定 IPv4 出口

新节点可在 config.json 的节点对象或 deployment.json 的 enroll 对象中预置 `"slotEgress":["203.0.113.21","203.0.113.22","203.0.113.21"]`。示例为文档地址。依次对应槽位 0、1、2，其余槽位继续使用 egress。跳过的保留端口组仍占索引。地址绑定到槽位，回收后可分配给下一位租户。保留一个入口和一个出口的节点无需配置。

请先由供应商确认每个地址已路由到同一 WAN 并允许出站。重新生成节点包，确保控制端和 Agent 同步升级。签名快照和节点本地配置必须一致，已有数据库禁止直接改写出口布局。客户中心、开通邮件、连接采样与风险地址保护按实际出口处理。此功能不自动配置网卡或切换故障线路，已建立会话仍由 conntrack 管理。

### 0.9.1 · 人工出口故障切换

新节点在 slotEgress 同级显式设置 `"allowFallback":true` 并生成节点包后，可将指定的槽位出口临时切回本节点默认 egress。同一故障地址的所有槽位一起切换。启用前确认租户允许共享默认出口，且该出口具备足够容量。默认出口自身故障、整机故障或独享地址不可共享的场景不适用。

在控制机先执行 `php bin/egress.php cn01` 获取当前 revision。以下为示例，每次写入均替换为最新版本号。

```sh
php bin/egress.php cn01 failover 203.0.113.21 12
php bin/egress.php cn01
php bin/egress.php cn01 restore 203.0.113.21 13
php bin/egress.php cn01
```

切换写入事件记录及签名快照，节点异步拉取。检查 acknowledged 等于 revision、error 为空、ack_at 新鲜，再从客户机新建连接验证源地址。已有连接不会被清除，旧链路断开时可能需要应用重连。启用采样的节点按实际 SNAT 地址记录新旧连接。切换状态跨控制进程重启保留，恢复主出口需显式执行 restore。

### 0.9.2 · 双点自动出口探测（可选）

仅在新节点配置中同时启用 allowFallback 和 echoPeers 才会自动切换。echoPeers 填两个独立、受控的公网 IPv4 字符串，必须在不同故障域。每个探测点需在 HTTPS 443 的 /cloudnat-ip 路径直接返回远端 IPv4 纯文本，禁用缓存，证书须含对应 IP SAN 且受节点操作系统信任。禁止将未经验证的转发头作为地址。部署前先确认默认和各槽位出口都已绑定节点且向两个探测点均可达。节点包需重新生成。

每轮成功应用后从每个出口绑定源地址，并发访问两处探测点，限时 3 秒，不使用代理、不跟随跳转。默认出口加额外出口共 2 至 9 个地址。通过 mTLS 回执传回每个出口的 0–2 分及采样时间。只在连续 3 个有效样本中指定出口双点失败且默认出口双点成功时切换，连续 5 个双点成功样本后恢复。自动切换间隔至少 300 秒，过期或重复样本不计数，长时间断报重置连续次数。变更将在下一次成功拉取并应用后生效。

手动 failover 或 restore 会锁定该出口。用 php bin/egress.php cn01 auto 203.0.113.21 版本号 解除锁定，重新累计样本。控制端或管理链路离线时不能自动切换。探测验证的是节点本机指定源地址的 HTTPS 连通性，无法证明客户机实际穿过 NAT，仍需从租户侧复验。

### 0.9.3 · 独立探测点与上线前检查

在两个不同故障域的专用 Linux 主机各安装一份。使用支持 LoadCredential 与 %d 的 systemd。预先把带有该公网 IPv4 SAN 的可信证书链和私钥分别放入 /etc/cloudnat-echo/fullchain.pem 和 /etc/cloudnat-echo/key.pem，私钥仅 root 可读。使用 deploy/peer.env.example 创建 /etc/cloudnat-echo/peer.env，将 LISTEN 设置为本机专用地址和 443 端口，SOURCES 写入全部授权出口 IPv4（逗号分隔，无网段）。入口防火墙只允许这些地址。不要通过代理或 CDN 转发。证书续期或名单变更后逐台重启探测服务并复验。

```sh
(cd agent && CGO_ENABLED=0 go build -o ../cloudnat-echo ./cmd/cloudnat-echo)
install -m 755 cloudnat-echo /usr/local/sbin/
install -m 644 deploy/cloudnat-echo.service /etc/systemd/system/
systemctl daemon-reload
systemctl enable --now cloudnat-echo.service
```

在 NAT 节点使用新生成的配置包先执行只读检查，可指定暂存的 node.json。命令不会应用规则、提交回执或触发切换。

```sh
/usr/local/sbin/cloudnat -config /etc/cloudnat/node.json -probe-egress
```

输出 JSON 按源 IPv4 和目标 HTTPS 地址排列。仅当所有组合均通过时返回 0。若有 false，先检查出口绑定、路由、源地址白名单、证书信任和 IP SAN，再开启节点同步。生产探测点不持有控制端证书、签名密钥或客户资料。

### 0.9.4 · 出口健康事件及管理员通知

开启双点探测的节点分别记录默认出口与每个主出口的连通性异常。任一端点失败即提示，恢复双点可达才关闭对应事件。巡检按 receiptTTL 检查探测数据缺失与过期，缺失样本不会清除连通性告警。切换和回切按 Agent 成功回执通知，未应用或失败的版本不作为切换成功。后台保留全部开放事件及最近 12 项已关闭事件。使用现有 WHMCS 管理员通知队列，需启用 admin 或 all 并运行定时任务。通知不会发送给客户。

### 0.9.5 · 后台出口管理

网络部署与主管理员可在网络部署页操作已启用 allowFallback 的节点。选择主出口、切换或恢复动作，填写原因后预览当前策略、目标地址和受影响的在用服务编号。五分钟内由同一管理员确认一次。提交时检查节点版本及归档状态，原始事件保留管理员编号和操作原因。自动探测节点可解除人工锁定，重新累计结果。保存成功后仍须查看节点回执及业务连通性。可用 python3 bin/sandbox.py 在本地 cn01 模拟操作。

### 0.9.6 · 转发规则运行状态复核

Linux Agent 的定时拉取在应用锁内读取 nft 的 ip cloudnat 以及由本配置生成的 ip6 cloudnat 表。首次成功应用后保存规则文本与内核列示结果的 SHA-256 到 /var/lib/cloudnat-agent/tables.json。校验忽略动态 packets 和 bytes 计数。每次重放前对照上轮状态，读取失败或发现差异仍尝试应用签名规则并上报。对同一规则输入，应用后输出不符、无法读取或本地记录损坏时返回失败，不替换旧校验记录。管理员告警在后续成功回执为 matched 时关闭。

仅检查所管理的表，不能证明宿主机或其他防火墙表安全。首次应用及规则版本更新以本机应用后的实际输出为参考。单次离线应用及启动恢复不直接上报。nft 升级可能改变输出格式，遇到差异时先保留旧记录、核对规则与软件来源，确认后再由管理员在停止同步期间归档旧记录并重新建立参考。不得自动忽略未知差异。

### 0.9.7 · Linux 隔离验收

运行 bash tests/kernel.sh --render 仅生成临时密钥和签名快照，用 Agent 对照两个租户的出口、回切及 IPv6 双向拦截和解除。此模式不调用系统防火墙。

在有完整权限的独立 Linux 测试虚拟机内可用 root 运行 bash tests/kernel.sh --linux。需 Go 1.22+、PHP CLI 和 SQLite、sodium、Python 3、nft、iproute2、util-linux 及支持网桥端口隔离的内核。程序在全新网络命名空间内修改及移除测试表，检查 Agent 能否识别并恢复，再用隔离网桥和两台模拟客户机核对 TCP、UDP、入口映射及长连接。长连接测试保留原地址，仅验证切换新连接时不会主动清理旧会话，不模拟真实上游中断。脚本不连接公司服务器或生产 WHMCS。

### 0.9.8 · 客户中心批量端口映射

打开自定义转发下的批量编辑，每行输入协议、公网端口和内部端口。例如 tcp 10080 80 或 udp 10053 -。横线恢复同端口转发，删除文本行不删除原规则。只接受分配范围内的端口。单批最多 128 项、4096 字节，最终映射数受套餐约束。协议与公网端口组合不得重复。提交前可查看逐条差异，五分钟内使用同一客户会话确认。任一条不合法、版本过期或租约状态发生变化时整批不写入。成功时只产生一次修订和一次配置事件，实际生效仍需节点回执。

### 0.9.9 · 关闭和重开公网业务端口

先升级 Agent 再向客户开放功能。旧版 Agent 会拒绝包含关闭标记的规则。客户可勾选关闭公网端口或批量输入 tcp 10000 off，恢复时取消勾选并留空内部端口或输入 tcp 10000 -。关闭会替换原自定义目标，需保留自定义端口时重新指定。每个协议与端口组合占用一项自定义配额。

内核在连接跟踪之后、DNAT 之前按公网 IPv4 入口、协议和原始方向丢弃匹配流量。关闭只作用于该公网入口，不改变客户机内监听、直连 IPv6、SSH 独立入口或其他映射。关闭不删除已有连接跟踪状态，短时间内重新开放时旧连接可能仍使用原目标。以节点成功回执为准。

### 0.9.10 · Agent 能力核对

新版本 Agent 在 mTLS 回执中声明版本及业务端口关闭能力。监控页显示最近上报的版本及是否可用。仅在收到有效期内的成功回执、版本格式正确且节点明确声明支持时允许新增 off。旧节点、失败回执或过期数据都会禁用新增关闭操作，原有关闭规则保留，可显式重开。已有关闭规则而节点能力无法确认时触发管理员告警。回执是节点自报，不能替代外部连通性验证。部署后等待一次成功同步再开放此功能。

### 0.9.11 · 重装后保留端口换址

适用于同节点、同 VMID、同客户及产品的私网 IPv4 变更。须启用可信清单和会话隔离。节点确认旧映射撤销后，重新采集完整清单。主管理员在任务页核对旧址、新址和变更原因后提交。清单须在当前版本首次确认后生成，后续心跳不改变该时间要求。清单冲突、地址占用或回执过期时拒绝变更。

提交后仍保持隔离，等待新版本回执，再复核恢复任务并重试。队列会再次检查 WHMCS 服务资料。保留原 SSH 端口、业务端口段和自定义映射。此操作不会修改来宾系统的网络配置，也不适用于跨节点迁移。

### 0.9.12 · 按产品分配独立 IPv4 出口

新节点可在 config.json 的节点对象中设置以下字段（示例地址须替换为实际路由到节点的地址）。

```json
{
  "products": [101, 102, 103],
  "egress": "203.0.113.20",
  "slotEgress": ["203.0.113.21", "203.0.113.22"],
  "dedicatedProducts": [102, 103],
  "allowFallback": false
}
```

前两个端口组各自绑定一个独立出口，仅产品 102 和 103 可预留或开通。101 使用其余共享组。独立地址不可重复，禁止降级到共享出口。暂停与回收隔离期间继续占位，释放后仅可再次分配给独立出口产品。跨类型改套餐保留当前租约并转人工迁移。该策略属于固定节点布局，不能直接套用到已有租约的节点。不填 dedicatedProducts 沿用原策略。入口仍为共享 IPv4 和独立端口组，不提供整 IP 入站映射。

### 0.9.13 · 客户连接资料与延迟通知

开通、恢复和套餐变更邮件发送前再次核对产品及节点回执。回执过期、异常或版本未同步时延后 60 秒，不扣发信重试次数。队列仍按原有 24 小时有效期过期。发送时按当前租约刷新入口、出口、SSH 及业务端口并记录版本。客户中心和下载资料将暂停或未确认的地址标为配置出口，启用独立出口策略时标明共享或独立。回执代表节点规则已应用，公网实际可达性仍需独立探测。

### 0.9.14 · 开通后 SSH 公网入口核验（逐服务选用）

在具有独立外网出口的控制端运行。先核实实际出口，PROBE_PUBLIC_IPV4 仅用于来源规则预判，不会修改路由或伪造来源。禁止将节点自身回环测试视为公网验证。无需客户密钥或密码。只读 SSH 协议声明，不登录、不验证来宾身份，不触发开通、停机或计费。

例如服务 123、客户 42，手工单次执行（地址为示例）：

```sh
php bin/check-ingress.php 123 42 cn01 203.0.113.10 192.0.2.5
```

安装 deploy/cloudnat-ingress@.service 和对应 .timer 到 /etc/systemd/system/，按实际安装目录修改路径。在 root 管理的 /etc/cloudnat-ingress/123.env 写入：

```ini
OWNER=42
NODE=cn01
INGRESS=203.0.113.10
PROBE_PUBLIC_IPV4=192.0.2.5
```

执行 systemctl daemon-reload 和 systemctl enable --now cloudnat-ingress@123.timer。约每 5 分钟执行，退订或转移时用 systemctl disable --now cloudnat-ingress@123.timer 停止。连接端口只从租约读取。inactive、pending、restricted 和 stale 分别表示非活动、等回执、来源受限和探测期间配置已变，均不作为成功或失败。检查结果在节点监控展示，连续两次失败进入现有管理员通知队列，收到有效 SSH 响应后恢复。未启用通知投递时不会发邮件。过期结果须重新验证。探测可能产生 SSH 预认证断开日志，请先核对节点防爆破策略。

### 0.9.15 · 按产品自动纳入 SSH 核验

控制端可改用 deploy/cloudnat-ingress.service 和 cloudnat-ingress.timer，代替逐服务定时器。不要同时为同一服务开两种定时器。在 root 管理的 /etc/cloudnat-ingress/products.json 中填写已授权的产品、固定入口、实测探测出口及每轮上限。例如：

```json
{"cn01":{"products":[101],"ingress":"203.0.113.10","source":"192.0.2.5","limit":10}}
```

先执行 php bin/ingress-schedule.php 核对日志，再将两个单元安装到 /etc/systemd/system/ 并执行 systemctl daemon-reload 和 systemctl enable --now cloudnat-ingress.timer。每分钟唤起，优先新服务和最久未查的租约。每个节点每轮最多 1–50 台（默认 10），约 45 秒后不再开始新连接。同服务间隔至少 300 秒，繁忙时可能延迟。按需拆分定时器以避免大量节点串行超时。暂停、终止、身份隔离、变更套餐或 SSH 来源后，清除旧结果，结束旧告警并撤销未发出的对应告警邮件，不发送虚假恢复通知。重新激活且回执有效后自动重新纳入。移除调度文件中的产品仅停止新检查，历史告警仍须复核。

### 0.9.16 · 网关本地 Fail2ban 联动（默认关闭）

仅在明确希望将指定本机 jail 的 IPv4 黑名单同步到整个节点映射 SSH 入口时启用。它读取 fail2ban-client get JAIL banip，不会自动采集来宾认证日志，不会修改原 jail。受保护地址仅在联动表内免封，无法覆盖其他防火墙或客户 ACL。仅匹配 WAN、目标入口 IPv4 和可分配 SSH 端口组上的新 TCP 连接。为此组件独占保留 ip cloudnat_f2b_ssh 表名，启用前核实不存在同名第三方表。

1. 在隔离 Linux 环境以 root 执行 sh tests/fail2ban-linux.sh，要求支持 unshare 网络命名空间、nftables 超时集合和原子批处理。部署路径为 /opt/cloudnat/bin/fail2ban_sync.py，要求 Python 3.8+、/usr/bin/fail2ban-client、/usr/sbin/nft。
2. 复制 examples/fail2ban.json 到 /etc/cloudnat/fail2ban.json，核对 node 和 jail，protect 填写真实运维、监测及跳板机 IPv4 网段。配置文件和 node.json 仅允许 root 写。先执行 python3 -I /opt/cloudnat/bin/fail2ban_sync.py ，默认只读取列表并运行 nft -c 校验。
3. 安装 deploy/cloudnat-fail2ban.service 与 .timer 到 /etc/systemd/system，执行 systemctl daemon-reload 与 systemctl enable --now cloudnat-fail2ban.timer。约每 30 秒全量同步，源端解封在下一次成功同步时反映。同步失败时保持已有表，条目在最后成功同步后按 ttl 自动过期（90–600 秒，默认 180）。超过 4096 条有效 IPv4 或异常回复拒绝写入，请监控服务退出状态。
4. 停用时执行 systemctl disable --now cloudnat-fail2ban.timer，等待正在执行的服务结束，再执行 python3 -I /opt/cloudnat/bin/fail2ban_sync.py --clear。此命令只清除联动表。

### 0.9.17 · 已建立连接保护及真实流量复验

Fail2ban 联动只拦截带 SYN 且不带 ACK 的新建 TCP 请求。单独依赖连接跟踪的 new 状态可能在首次启用跟踪时误伤已建立连接。使用 Linux 6.12.123 arm64、nftables 1.1.3 在无外网虚拟机中复验。tests/fail2ban-linux.sh 需要 Python 3.8+、iproute2、veth 及独立网络命名空间，测试地址只存在于临时命名空间。测试使用模拟封禁清单及真实 TCP 连接，临时将内核超时缩短为 2 秒，生产配置仍限制为 90–600 秒。未验证实际客户机登录或生产 Fail2ban 日志采集。

### 0.9.18 · 原生 nftables 客户网桥防护

针对没有 legacy ebtables 的 Linux 节点，可在独立、静态配置且全部端口已隔离的客户网桥上选择 python3 deploy/bridge-nft.py vmbr1 < peers。沿用 bridge-guard.sh 的输入格式，每行 TAP、IFINDEX、MAC、私有 IPv4、可选逗号分隔 IPv6。必须覆盖全部网桥端口。禁止在管理、上联、共享或依赖动态地址发现的网桥上使用。客户侧只放行绑定的 IPv4、ARP 和 IPv6 源，其余帧丢弃。IPv6 需按 tests/dualstack.sh 配置静态邻居。每次启动或 TAP 重建后重新核对并加载，不自动替换原有 ebtables 规则。部署前确认 bridge 家族中 cloudnat_l2_ 加桥名十六进制编码的表名仅归本工具使用。更新只原子替换该表。

隔离 Linux 实验可运行 BRIDGE_BACKEND=nft bash tests/kernel.sh --linux。已于 Linux 6.12.123 arm64、nftables 1.1.3 使用签名样例和真实网络命名空间分别运行 netlab.sh 出口切换组和 dualstack.sh 原生网桥组。SSH 端口验证使用 TCP 回显服务，不涉及密码登录。

### 0.9.19 · 双租户 SSH 密码验收

仅在临时离线 Linux 虚拟机中显式运行 bash tests/kernel.sh --ssh。除原有工具外，需要 /usr/sbin/sshd、支持 SSH_ASKPASS_REQUIRE 的 OpenSSH 客户端、ssh-keygen 和 /bin/echo。预先准备两个临时非 root 账号 cnlab1、cnlab2，分别使用不同随机密码，仅在该离线虚拟机内以 root:0600 写入 /run/cloudnat-test/cnlab1 和 /run/cloudnat-test/cnlab2。不要使用真实客户账号。脚本不写系统账号、不读取生产凭据，不修改系统 SSH 配置。测试结束销毁临时虚拟机。

脚本在隔离网络内为两个 sshd 分别生成临时主机密钥，按公网入口及端口固定指纹，只允许指定用户密码认证，并强制输出租户编号。核验 3001、3002 转发到各自的 22；暂停和恢复第一台时第二台正常；来源限制覆盖 3001 及映射至 22 的 10022；节点封禁及解除按顺序生效。Linux 6.12.123 arm64 实验记录为 8 次成功密码认证及 4 次预期网络拦截。两端使用独立网络命名空间，共用临时系统文件，不代表真实 SolusVM 订单验收。

### 0.9.20 · 自动刷新原生网桥和来宾流量清单

仅适用于专用隔离网桥。先确保 libvirt 域名对应 kvm 编号，可信采集器持续安全更新 /var/lib/cloudnat-inventory/node.json（字段同上文来宾清单），并在 /etc/cloudnat/node.json 配置本机布局。两个目录均只允许受信管理员写入。节点执行：

    python3 -I /opt/cloudnat/bin/guest_inventory.py /var/lib/cloudnat-inventory/node.json --bridge-guard --bridge-backend nft

命令会应用防护。原有 --bridge-guard 默认保留 legacy。禁止同一网桥同时启用两个后端。核实成功后可安装 deploy/cloudnat-guests.service 和 .timer，再执行 systemctl daemon-reload 及 systemctl enable --now cloudnat-guests.timer。每次完成后约 30 秒复核一次。首次接通客户网卡前仍需先加载隔离规则，定时器不能代替开机前置防护。清单异常时旧规则保留，新增 TAP 在已有默认丢弃规则下等待成功更新。清单发布使用同目录锁与原子替换。若规则提交后输入刚好改变，脚本会报错并保留旧流量清单，规则与流量清单会在下一轮重新核对，二者不属于同一个事务。

在 Linux 6.12.123 实验中使用模拟 virsh XML、真实接口索引及 nftables 网桥验证，包含伪造 MAC、伪造 IPv4、合法流量恢复。未在生产 libvirt 实例启用。

### 0.9.21 · 节点主动拉取签名来宾清单

控制端同步进程须配置 CLOUDNAT_INVENTORY，指向已有可信采集器定时生成的完整清单。新接口沿用原同步 URL 和节点证书绑定，以 guests 动作返回签名数据。只导出本节点已绑定的活动及暂停租约，来宾条目仅含 node、vmid、ip、ipv6。列表键为从零起的顺序编号，不是服务 ID。根据当前租约核对服务器、产品、归属、IP 和 VMID。身份冲突、清单交接中或过期时拒绝签发。

节点升级 Agent 后执行以下命令可单独验证拉取，不修改转发规则。

    /usr/local/sbin/cloudnat -config /etc/cloudnat/node.json -pull /etc/cloudnat/link.json -inventory

结果保存到 /var/lib/cloudnat-inventory/node.json，目录须由 root 独占。每次请求使用新的 32 字节随机值，节点校验响应签名、随机值、节点、清单年龄和地址唯一性后原子写入。与本地手工同步二选一。确认节点网桥符合 0.9.20 的全部要求后，可将 deploy/guest-pull.conf 安装到 /etc/systemd/system/cloudnat-guests.service.d/guest-pull.conf 并执行 systemctl daemon-reload。定时任务先拉取再采集网卡，拉取失败不会继续应用旧文件。远端签名在拉取时验证，落盘后依赖 root 目录权限。仅登记了部分虚拟机的共享桥不可启用。

### 0.9.22 · 原生网桥运行状态核验

升级节点的 Agent、guest_inventory.py 和 bridge-nft.py 后，先验证 guests.json 已生成 bridgeDigest，再在控制端 deployment.json 对应节点显式配置 "monitorNativeBridge": true。仅适用于 nft 后端。每次实际同步时 Agent 对照内核网桥表摘要、端口数、网卡编号和 isolated 标记，排除正常变化的计数值。控制端区分表变化、表缺失、清单过期、网卡变化及隔离失效。缺少上报也触发告警，相同事件只开启一次，成功回执且状态为 matched 后恢复。整台失联由原心跳机制告警。

此摘要建立在应用后的内核读回值上，依赖可信节点文件和本机权限，不能证明宿主机未被入侵。短于采样间隔且在下一次采样前已修复的变化可能未记录。BRIDGE_BACKEND=nft bash tests/kernel.sh --linux 在独立网络命名空间内模拟规则新增和表删除，并重新执行清单发布验证恢复。

### 0.9.23 · 跨节点迁移预检与库存预留

仅限受信控制端 CLI。预览服务 8 到 cn02 的产品 101，复核 JSON 中的 errors、原地址、新出口、SSH、端口范围、映射变化、来源限制和流量用量，再用返回的 digest 确认。预留成功得到独立的 holdId，可提前取消。

    php bin/migration.php preview 8 cn02 101
    php bin/migration.php hold 8 cn02 101 "$digest"
    php bin/migration.php cancel 8 "$holdId"

优先保留原业务端口段及 SSH 端口。冲突时按相对位置计算新外部端口，保留内网目的端口。预留 900 秒，独占目标端口组及套餐、IPv6 数量库存，不锁定具体 IPv6 或目标私网地址。任务页区分迁移和开通预留。任一端缺少有效回执、会话隔离未开启、身份冲突或配额不满足时阻止预留。预检和预留均不会复制虚拟磁盘、修改 WHMCS、切换流量或释放源租约。切换见下一节。

### 0.9.24 · 跨节点 NAT 租约切换

仅操作控制端 NAT 数据，不执行虚拟磁盘迁移、客户机网络配置、WHMCS 改单或扣款。切换有停机窗口。请先确认迁移计划及备份。以下命令使用预留返回的 holdId，示例服务 8。

1. 在 15 分钟内执行 php bin/migration.php drain 8 "$holdId"。源映射暂停，目标预留转为持续占用，禁止自动激活。若两端版本已变，取消普通预留后重新预览。等待源节点确认撤销版本后再迁移虚拟机。
2. 在外部完成虚拟机和 WHMCS 资料切换并重新采集可信清单。确认旧虚拟机已停止、目的地址正确。执行 php bin/migration.php transfer 8 "$holdId" kvm88 10.100.2.8。系统核对新地址、VMID、客户、产品和节点回执，事务转移并保留 SSH 来源及月流量账本，按预览重算映射。旧端口、私网 IP 与 IPv6 隔离到期并获得新鲜回执后由 reclaim 回收。目标 IPv6 从目标池重新分配，须另行配置客户机。
3. 租约保持暂停直到队列再次核对 WHMCS 活动状态、身份及清单。核对返回的 activationJob 和目标回执，再从外网验证服务。存在未结束的业务任务时拒绝转移。
4. transfer 提交前可先恢复外部源资料并重新采集，在源回执有效时执行 php bin/migration.php abort 8 "$holdId"。若已有暂停等业务任务则不自动恢复，按 reviewPendingJobs 复核。提交后的逆向迁移需另行规划。不要直接修改数据库或复用旧凭据。

### 0.9.25 · 后台跨节点迁移
主管理员在任务页输入服务编号、目标节点和目标产品，检查入口、出口、SSH、业务端口和自定义映射后预留 15 分钟。暂停前需再次输入服务编号。撤销转发后预留持续锁定，刷新任务页核对回执，再采集库存。虚拟机磁盘迁移及 WHMCS 绑定变更由运维单独完成。核对目标 VMID、私网 IPv4 并切换，或恢复原绑定并退回原节点。最终以计费任务和节点应用回执为准。后台操作记录管理员编号。

### 0.9.26 · 多入口库存对照
后台「产品套餐」按节点和产品筛选，预览下一笔新开通的 SSH、业务端口段和出口。单个产品可跨节点汇总理论余量，同节点多个套餐共享库存，不可直接相加。结果包含预留及隔离占用，不代表已锁定或已成功交付。节点回执单独提示。当前仍是每节点一个入口，本次不改变 WHMCS 节点选择。

### 0.9.27 · 单节点多入口
新节点在 config.json 的节点对象或 deployment.json 的 enroll 内设置以下字段。示例表示两个入口各可容纳 50 户，登记时总 slots 填 100。主入口为 ingress，其余按 extraIngress 数组顺序使用，最后一组可以不足 50 户。所有公网 IP 需要先由供应商路由至本节点并配置在 WAN 上。
```json
{"ingress":"203.0.113.10","extraIngress":["203.0.113.11"],"slotsPerIngress":50,"slots":100,"sshStart":3001,"start":10000,"size":1000,"egress":"203.0.113.20"}
```
入口分别复用 SSH 3001–3050 和业务 10000–59999。端口归属按公网 IP、协议、端口、时间查询。reserved 对所有入口生效，slotEgress 仍按全局槽位编号。总槽位上限 253。单入口保留原配置，省略两个新增字段。先更新代理与 Fail2ban 同步脚本，再生成节点包。现有已登记节点禁止直接改底层布局，先迁移或使用新节点。定时 SSH 探测以主入口校验节点配置，按实际租约选择目标入口。
隔离测试使用 INLET_TEST=1 sh tests/lab-fixtures.sh 新目录，随后在专用 Linux 测试机用 INLET_TEST=1 BACKEND=agent bash 新目录/netlab.sh，目录内需有对应架构的 cloudnat 可执行文件。

### 0.9.28 · 一次性端口与带宽增购
可选，默认关闭。在 WHMCS 单独创建 One Time 附加产品，配置适用产品、价格和付款激活。以下为 Cron 环境变量示例，键为附加产品 ID，product 为主产品 ID，since 为允许自动处理的最小 tblhostingaddons.id（含）。请用新建附加产品并核实起始实例编号，避免重放历史购买。
```
CLOUDNAT_CAPACITY_ADDONS='{"6":{"product":101,"ports":200,"mbps":25,"since":72}}'
```
两类增购目录不得共用 ID。AfterCronJob 只读核对 WHMCS 订单、客户、服务、服务器、专用 IP、原账单及正价明细。单次最多读取 10000 条关联行，超限拒绝处理。实例与账单项分别去重，已登记数量不随后续改价而变。额外权益只在当前服务租约有效。关闭环境变量也会停止退款对账，已售产品应保留目录。
端口按原组尾部连续扩展，不能跨组。例：size 1000、基础 500 可追加 500。若基础已用满 1000，需在新节点规划更大的 size 后再销售。单向带宽按 Mbps 叠加至 10000，不适用于不限速基础套餐。超额限速优先。变更交付以节点回执为准。
取消、整单退款及附加项终止触发核对。收回端口须开启 sessionFence，若现有映射越界、身份变化、服务非活动或存在未结任务则保留并记入 WHMCS 活动日志 review。部分退款需人工核实。存在增购时迁移和换套餐需人工处理。主管理员在审计页查看账本，客户在服务页查看总量与增量。上线前需在目标 WHMCS 版本核实实际字段与状态。

### 0.9.29 · IPv6 增购与退款隔离
一次性容量包现可包含 ipv6，省略时为 0。示例为纯地址增购，沿用前节的付款和实例起始编号限制。
```
CLOUDNAT_CAPACITY_ADDONS='{"7":{"product":101,"since":73,"ports":0,"mbps":0,"ipv6":2}}'
```
仅用于已启用 routed6 和 sessionFence 的节点。地址必须位于规范路由前缀内，排除网络地址；同一租约合计最多 16 个。扣除开通和迁移预留后再分配，组合包任一资源不足则整笔不发放。登记与签名策略不能替代客户机内网络配置、静态邻居和网桥源地址绑定，需单独完成这些操作并验证连通性后才可宣布交付。
退款后仅隔离该附加实例的地址，保留基础地址及其他购买。主管理员在审计页或通过 php bin/upgrade6.php list 查看隔离记录。核实客户机、网桥及静态邻居已移除旧绑定，在隔离期届满并拿到最新撤销回执后逐个执行以下命令。最后一项为实际清理工单号，系统记录该编号，不自动查询外部工单。
```
php bin/upgrade6.php release 73 cn01 2001:db8:5::1 12 OPS-100
```

### 0.9.30 · 可选静态 IPv6 邻居和 Linux 客户机初始化
仅适用于专用、端口已隔离、静态配置的网桥，要求有稳定的网桥 MAC、独立可路由前缀、已配置的网关及完整客户机清单。网关地址和其他宿主机地址不得进入出售池。不要在共享、动态或管理网桥启用。默认关闭。
* 节点使用现有 cloudnat-guests.service 和 nft 网桥保护。将 deploy/guest-static6.conf 作为该服务的 drop-in，保留原有签名清单获取配置。--static6 仅操作当前桥上的静态 IPv6 邻居。遇到现有非本工具管理的同地址记录时拒绝接管，先核实来源。/run 下的状态按桥名称和 ifindex 分隔，丢失状态时不会自动接管遗留项。清单移除地址后，下次成功同步会撤回本工具的邻居项。空桥和清单不完整需人工核查。
* 客户机需要 Python 3.8+ 和 iproute2。在客户机内按 examples/tenant6.json 填写网卡名、本机 MAC、分配地址、网关、前缀和固定网关 MAC，使用 root 拥有的 /etc/cloudnat/tenant6.json，权限 0600。仅向受信客户机交付本机数据，不分发节点凭据或全量清单。
* 将 deploy/guest6.py 放至 /opt/cloudnat/deploy/guest6.py。执行 python3 -I /opt/cloudnat/deploy/guest6.py /etc/cloudnat/tenant6.json 预览，核对后追加 --apply。可选安装 deploy/cloudnat-tenant6.service 并启用开机配置。不得与已有 IPv6 管理器并行使用。静态地址使用 nodad，依赖控制端唯一分配及源地址隔离。程序不替换已有默认路由，不清空地址，失败尝试撤销本次新增项。退款需另行删除旧客户机配置和运行中的对应地址，再按上节核实工单。
* 隔离实验使用 DUAL_TEST=1 sh tests/lab-fixtures.sh 新目录，放入对应架构 cloudnat 后运行 GUEST6_TEST=1 STATIC6_TEST=1 BRIDGE_BACKEND=nft bash 新目录/dualstack.sh。仅在专用 Linux 实验机内执行。

### 0.9.31 · 按虚拟机生成 IPv6 cloud-init 交付文件

适用于已登记、已分配 IPv6、尚未首次启动的 Linux 客户机，镜像需预装 cloud-init、systemd、Python 3.8+ 与 iproute2。该工具仅在宿主机生成独立 user-data，既不登录客户机，也不会改写原云平台的初始化数据。若 SolusVM 流程在首次启动后才登记租约，使用前节客户机配置工具。已有 user-data（例如 SSH 密钥、密码初始化）须在受信交付流程合并 write_files 和 runcmd，不能直接覆盖。

1. 将 bin/tenant6_seed.py 和 deploy 下的 guest6.py、cloudnat-tenant6.service 按原目录放在 /opt/cloudnat。使用 root 拥有且非组或其他用户可写的路径。先按前文配置带签名的清单拉取，确认 /var/lib/cloudnat-inventory/node.json 为当前 Agent 验签产物。脚本依赖此本地文件的权限及来源，不会重新验签。清单同时包含暂停客户，生成文件不代表付款、恢复或授权开机。
2. 核对节点网桥固定 MAC、网关、虚拟机 UUID 与私网 IPv4。下列示例需替换为实际信息。输出目录应仅 root 可访问，输出文件必须不存在。
```sh
python3 -I /opt/cloudnat/bin/tenant6_seed.py kvm12 f7dbbb75-bbbe-4868-b91a-f8cd7444bd1b 10.100.1.2 2001:db8:1::1 /root/kvm12-user-data
```
3. 输出仅包含单户 IPv6 参数、初始化程序及启动单元。核对后通过对应实例的可信初始化渠道传递，地址或网卡变化须重新生成。客户机按 MAC 识别接口，无需预知 ens3 或 eth0。启动后核对 cloud-init status、systemctl status cloudnat-tenant6、ip -6 addr、ip -6 route 以及宿主机邻居和节点回执，最后实测双向通信。运行中的客户机不可直接复用首次启动文件。

### 0.9.32 · 付款开通和恢复复核
开通或恢复回调先于 WHMCS 写入 Active 时，暂不开放转发，等待队列再次核对。启用首单付款保护的服务恢复时，复核原订单及账单身份；退款或替换账单将进入人工复核。没有预留记录且启用付款保护时也在开通事务中固定首单身份。此项检查不代替 WHMCS 的续费账单和到期状态判断，不会单独因退款自动暂停运行中的服务。
本地 tests/paid_lifecycle.php 使用隔离模拟账单数据库调用模块的真实钩子，生成开通、暂停、退款拒绝、恢复、终止五组签名快照。tests/run.sh 校验规则；专用 Linux 实验机使用 PAID_TEST=1 sh tests/lab-fixtures.sh 新目录，放入同版本 cloudnat 后运行 PAID_TEST=1 BACKEND=agent bash 新目录/netlab.sh 检测 TCP 3001 与 UDP 10999。实验使用模拟服务端和回执，不代表 WHMCS 或 SolusVM 实例验收。

## 独立发布与安装前检查（0.9.33）

在源码根目录运行 `python3 -B bin/distribute.py`，使用本地 Go 工具链离线生成 WHMCS、Linux amd64 和 arm64 三个 ZIP。用同一工具链重新构建并比较摘要。每个压缩包附带 .sha256，并内置 SHA256SUMS。先从可信渠道核对外部摘要，在空目录解压，再执行 `shasum -a 256 -c SHA256SUMS`。校验和不代替来源认证。

- WHMCS 包仅将 modules/addons/vmshell_nat 复制到测试站对应位置。不要将 SHA256SUMS 或源码工具放入网站。控制端同步、备份和证书配置仍按本文分开部署。
- 使用与 PHP-FPM 相同的用户、环境变量和 PHP 版本，在站外源码目录运行 `php bin/preflight.php 1`，把 1 换成实际 owner 管理员 ID。检查目录、文件权限、PHP 扩展、角色映射与静态节点布局，在内存创建临时 SQLite 结构。返回 0 只说明这些检查通过，不证明线上账单、已存租约兼容性、网络或证书可用。已有数据库先备份并在副本验证。新建租约库默认 0600。
- Linux 节点包按架构选择，仅包含代理、桥接与封禁工具及对应服务模板。先解压到暂存目录，再按需复制到对应绝对路径。不要直接覆盖根目录。部署前准备 node.json、link.json、节点凭据及回滚通道。可选的 guests 和 fail2ban 服务需另配 libvirt 和 Fail2ban，不自动启用。独立探测端与租户内部配置不随宿主机安装。
- `python3 -B tests/distribution.py` 在本地构建三包，验证摘要与路径，解压模拟 WHMCS 激活，并测试缺少 owner、权限过宽、重复地址及激活后权限。

## 终止服务的当月流量包（0.9.34）

暂停保留当月流量包。终止时，在同一个租约事务内关闭本月本客户的未撤回额度，写入 topup-retired 审计并在后台标记「服务已终止」。旧版已终止且仍在隔离期的租约会在回收时补做。此操作不修改 WHMCS 账单，不触发退款。重复终止不会重复记账，回收后重用服务编号也不能继承该笔额度。

## 增购对账复核（0.9.35）

流量包和容量扩展只接受 billingcycle 为 One Time 的新增付费实例。旧流量包若计费周期发生变化，保留原额度并提示复核。主管理员在审计页按附加实例核对最新一次成功对账的待处理项、首次与最近观察时间和相同原因的连续次数。流量和容量分开刷新，查询失败或停用对账不会清空上一轮结果。复核项从当前列表消失表示本轮不再命中，也可能是月度到期或移出配置范围，实际发放与回收请核对权益流水。本功能不更改 WHMCS 订单和付款状态。

## 双 IP 全端口本地验收（0.9.36）

在控制端执行 `sh tests/lab-fixtures.sh <新目录>`。仅复制 active 至 reopened 各阶段的签名 JSON、node.json、netlab.sh、netprobe.py 和 fullrange.py 到隔离的 Linux 测试机。不要复制 secret 和 state。将对应架构发布包中的 usr/local/sbin/cloudnat 放在脚本旁。使用 root 在无外网的专用测试机上执行 `FULL_RANGE_TEST=1 BACKEND=agent bash netlab.sh`。需要 Python 3、nft、ip、unshare、nsenter、可用的网络命名空间和网桥支持。该模式仅用于默认示例拓扑，不叠加额外入口、付费生命周期或限速场景。

- 每户单独验证 1000 个业务端口，分别是 10000–10999、11000–11999。逐个检查 TCP 和 UDP 的客户机地址、端口、回包、来源地址，含首户 TCP 10080 到 80 的覆盖和 UDP 同号直通。
- 继续执行常规 netlab 检查，覆盖 3001、3002 到两户 22 的转发、独立出口、暂停、恢复、来源限制和端口关闭恢复。该模式不采集 SSH 密码。双户真实 SSH 认证另见 0.9.19。
- 这是 Linux 内核转发功能测试，未测供应商公网线路或并发吞吐量。上线前需在隔离的 WHMCS 测试站和实际 SolusVM 节点验收。

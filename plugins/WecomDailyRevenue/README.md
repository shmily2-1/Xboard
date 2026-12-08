# 每日营业额 · 企业微信推送

在 Xboard 后台「插件管理」安装并配置本插件，保存企业微信机器人 Webhook 后启用。默认每天北京时间 09:00 发上一日完整日报，支持修改推送时间（24 小时制）或更换群机器人。修改时间时可以将 Webhook 输入框留空，原地址会保留。

Webhook 使用 Xboard 的应用密钥加密，只写不回显。安装本插件需要面板的插件配置服务支持 `write_only` 和 `rules`。不要把真实 Webhook 写进插件文件、命令行参数、日志或 Git。

日报按 `paid_at` 计算入账日期；在线实收不含站内余额、手工确认和向用户收取的支付手续费。消息只显示「DORO业务」「昨日营业额」「支付订单数」三行；数据为北京时间上一日完整营业额，不是支付渠道的净结算入账额。零收入也会发送。不会在消息中展示用户或订单明细。

```text
php artisan wecom-revenue:send --test
php artisan wecom-revenue:send --preview
php artisan wecom-revenue:send --date=YYYY-MM-DD
php artisan schedule:list
```

插件配置页的「测试推送」与 `--test` 都会用已保存的 Webhook 发送昨天的实际营业额，标题标有「测试」，不占用定时日报的防重记录。更换 Webhook 后请先保存，再测试。预览不发送；指定日期可补发失败的正式日报。同日期发送成功后会在 Redis 记录 90 天，避免重复发送。连接超时等无法确认是否送达的情况，先在群中核对，再用 `--confirm-uncertain` 补发。清空 Redis 会移除防重状态。发送结果可在应用日志按 `WeCom revenue delivery` 查看；日志不记录机器人密钥、营业额或订单详情。

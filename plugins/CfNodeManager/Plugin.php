<?php

namespace Plugin\CfNodeManager;

use App\Services\Plugin\AbstractPlugin;

class Plugin extends AbstractPlugin
{
    public function beforeUninstall(): void
    {
        foreach (['cf_domains', 'cf_accounts'] as $table) {
            if (\Illuminate\Support\Facades\Schema::hasTable($table) && \Illuminate\Support\Facades\DB::table($table)->exists()) {
                throw new \RuntimeException('仍有 CF 账号或节点，请先在「CF 账号与节点」清理关联，或仅停用插件。');
            }
        }
    }

    public function boot(): void
    {
        // 管理端通过 config.json 的 admin_menus/admin_crud 暴露页面；
        // Cloudflare 部署与 Xboard 节点操作由插件自有 API 和队列任务完成。
    }
}

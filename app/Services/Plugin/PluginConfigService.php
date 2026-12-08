<?php

namespace App\Services\Plugin;

use App\Models\Plugin;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Validator;

class PluginConfigService
{
    protected $pluginManager;

    public function __construct()
    {
        $this->pluginManager = app(PluginManager::class);
    }

    /**
     * 获取插件配置
     *
     * @param string $pluginCode
     * @return array
     */
    public function getConfig(string $pluginCode): array
    {
        $defaultConfig = $this->getDefaultConfig($pluginCode);
        if (empty($defaultConfig)) {
            return [];
        }
        $dbConfig = $this->getDbConfig($pluginCode);

        $result = [];
        foreach ($defaultConfig as $key => $item) {
            $writeOnly = !empty($item['write_only']);
            $configured = $writeOnly && !empty($dbConfig[$key]);
            $result[$key] = [
                'type' => $item['type'],
                'label' => $item['label'] ?? '',
                'placeholder' => $configured ? '已配置，留空保留原值' : ($item['placeholder'] ?? ''),
                'description' => $item['description'] ?? '',
                'value' => $writeOnly ? '' : ($dbConfig[$key] ?? $item['default']),
                'options' => $item['options'] ?? []
            ];
        }

        return $result;
    }

    /**
     * 更新插件配置
     *
     * @param string $pluginCode
     * @param array $config
     * @return bool
     */
    public function updateConfig(string $pluginCode, array $config): bool
    {
        $defaultConfig = $this->getDefaultConfig($pluginCode);
        if (empty($defaultConfig)) {
            throw new \Exception('插件配置结构不存在');
        }
        $values = [];
        foreach ($defaultConfig as $key => $item) {
            $writeOnly = !empty($item['write_only']);
            if ($writeOnly && (!isset($config[$key]) || $config[$key] === '')) {
                $current ??= $this->getDbConfig($pluginCode);
                $values[$key] = $current[$key] ?? '';
                continue;
            }
            if (!array_key_exists($key, $config)) {
                continue;
            }
            $value = $config[$key];
            $rules = $item['rules'] ?? [];
            if ($writeOnly) {
                $rules = array_merge(['required', 'string'], $rules);
            }
            if ($rules && Validator::make(['value' => $value], ['value' => $rules])->fails()) {
                throw new \InvalidArgumentException(($item['label'] ?? $key) . '格式不正确');
            }
            $values[$key] = $writeOnly ? Crypt::encryptString($value) : $value;
        }
        Plugin::query()
            ->where('code', $pluginCode)
            ->update([
                'config' => json_encode($values),
                'updated_at' => now()
            ]);

        return true;
    }

    /**
     * 获取插件默认配置
     *
     * @param string $pluginCode
     * @return array
     */
    protected function getDefaultConfig(string $pluginCode): array
    {
        $configFile = $this->pluginManager->getPluginPath($pluginCode) . '/config.json';
        if (!File::exists($configFile)) {
            return [];
        }

        $config = json_decode(File::get($configFile), true);
        return $config['config'] ?? [];
    }

    /**
     * 获取数据库中的配置
     *
     * @param string $pluginCode
     * @return array
     */
    public function getDbConfig(string $pluginCode): array
    {
        $plugin = Plugin::query()
            ->where('code', $pluginCode)
            ->first();

        if (!$plugin || empty($plugin->config)) {
            return [];
        }

        return json_decode($plugin->config, true);
    }
}
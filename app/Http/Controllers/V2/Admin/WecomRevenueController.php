<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Models\Plugin;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Plugin\WecomDailyRevenue\DailyRevenue;

class WecomRevenueController extends Controller
{
    public function sendTest(): JsonResponse
    {
        if (!class_exists(DailyRevenue::class) || !Plugin::query()->where('code', DailyRevenue::CODE)->exists()) {
            return response()->json(['message' => '请先安装每日营业额插件。'], 404);
        }

        try {
            $result = (new DailyRevenue())->sendTest();
        } catch (\Throwable $e) {
            Log::warning('WeCom revenue test could not run', ['error_type' => $e::class]);
            return response()->json(['message' => '无法生成或发送测试日报，请检查应用日志。'], 500);
        }

        $status = $result['status'];
        if ($status === 'sent') {
            return response()->json(['data' => ['date' => $result['date']]]);
        }

        [$message, $httpStatus] = match (true) {
            $status === 'rate_limited' => ['测试推送过于频繁，请等待 20 秒再试。', 429],
            $status === 'not_configured' => ['请先保存有效的企业微信 Webhook。', 422],
            str_starts_with($status, 'rejected:') => ['企业微信拒绝了推送，错误码：' . substr($status, strlen('rejected:')), 502],
            default => ['无法确认推送是否送达，请先到企业微信群检查。', 502],
        };

        return response()->json(['message' => $message], $httpStatus);
    }
}

<?php

// Run with PHP CLI. Uses in-memory SQLite, in-memory cache and faked HTTP/queue.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

use App\Models\Order;
use App\Services\Plugin\HookManager;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Support\Facades\{Bus, Crypt, DB, Http, Schema};
use Plugin\WecomDailyRevenue\DailyRevenue;
use Plugin\WecomDailyRevenue\Jobs\SendOrderPayment;
use Plugin\WecomDailyRevenue\Plugin;

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$app->afterBootstrapping(LoadConfiguration::class, static function ($app) {
    $app['config']->set([
        'app.env' => 'testing',
        'app.key' => 'base64:' . base64_encode(str_repeat('x', 32)),
        'database.default' => 'wecom_test',
        'database.connections.wecom_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        'cache.default' => 'array',
        'cache.stores.redis' => ['driver' => 'array'],
        'session.driver' => 'array',
        'logging.default' => 'null',
    ]);
});
$app->make(Kernel::class)->bootstrap();

function same($actual, $expected, string $label): void
{
    if ($actual !== $expected) {
        throw new RuntimeException($label);
    }
}

same(DB::connection()->getDriverName(), 'sqlite', 'Refusing a non-SQLite connection');
same(DB::connection()->getDatabaseName(), ':memory:', 'Refusing a persistent database');
Http::preventStrayRequests();
Http::fake(static function () use (&$delivery) {
    return Http::response($delivery === 'rejected' ? ['errcode' => 40001] : ['errcode' => 0]);
});
Bus::fake();

Schema::create('v2_plugins', static function ($table) {
    $table->string('code');
    $table->boolean('is_enabled');
    $table->text('config');
});
Schema::create('v2_order', static function ($table) {
    $table->increments('id');
    $table->string('trade_no');
    $table->integer('paid_at');
    $table->integer('status');
    $table->integer('payment_id');
    $table->integer('total_amount');
    $table->integer('balance_amount');
    $table->integer('handling_amount');
    $table->string('callback_no')->nullable();
});

$day = DailyRevenue::yesterday();
$paid = $day->setTime(15, 30, 0);
$settings = ['webhook_secret' => Crypt::encryptString('https://qyapi.weixin.qq.com/cgi-bin/webhook/send?key=' . str_repeat('0', 8) . '-0000-0000-0000-000000000000')];
DB::table('v2_plugins')->insert(['code' => DailyRevenue::CODE, 'is_enabled' => true, 'config' => json_encode($settings)]);
foreach ([
    [1, $paid->timestamp, 1, 'online', 2990, Order::STATUS_COMPLETED],
    [2, $day->timestamp, 1, 'online', 80035, Order::STATUS_DISCOUNTED],
    [3, $day->addDay()->timestamp, 1, 'online', 500, Order::STATUS_COMPLETED],
    [4, $paid->timestamp, 1, 'manual_operation', 100, Order::STATUS_COMPLETED],
    [5, $paid->timestamp, 0, 'wallet', 100, Order::STATUS_COMPLETED],
    [6, $paid->timestamp, 1, 'zero', 0, Order::STATUS_COMPLETED],
    [7, $paid->timestamp, 1, 'cancelled', 200, Order::STATUS_CANCELLED],
    [8, $paid->timestamp, 1, null, 100, Order::STATUS_COMPLETED],
] as [$id, $ts, $payment, $callback, $amount, $status]) {
    DB::table('v2_order')->insert([
        'id' => $id, 'trade_no' => "fixture-{$id}", 'paid_at' => $ts, 'status' => $status,
        'payment_id' => $payment, 'callback_no' => $callback, 'total_amount' => $amount,
        'balance_amount' => 19, 'handling_amount' => 23,
    ]);
}

(new Plugin(DailyRevenue::CODE))->boot();
foreach ([1, 4, 5, 6, 8] as $id) {
    HookManager::call('order.open.after', Order::findOrFail($id));
}
$jobs = Bus::dispatched(SendOrderPayment::class);
same($jobs->count(), 1, 'Only the paid online order should enqueue');
$job = $jobs->first();
same($job->connection, 'redis', 'Must not fall back to a synchronous queue');
same($job->queue, 'send_telegram', 'Must use the notification worker');
same($job->afterCommit, true, 'Must queue after commit');
same(Http::recorded()->count(), 0, 'Must not call WeCom in the hook');

$revenue = new DailyRevenue();
$job->handle($revenue);
$job->handle($revenue);
foreach ([4, 5, 6, 7, 8] as $id) {
    $revenue->sendOrder($id);
}
same(Http::recorded()->count(), 1, 'Do not duplicate, push manual/wallet/zero/cancelled, or push missing callbacks');
[$request] = Http::recorded()->first();
same($request->data()['text']['content'], implode("\n", [
    'DORO业务', '时间：' . $paid->toDateTimeString(), '订单收入：29.90元', '当前营业额：830.25元',
]), 'Real-time message must use Beijing payment day, exclude fees, and include the new order');

DB::table('v2_plugins')->update(['config' => json_encode($settings + ['enable_payment_notify' => false])]);
$revenue->sendOrder(2);
same(Http::recorded()->count(), 1, 'Disabled real-time switch should suppress an already queued order');
DB::table('v2_plugins')->update(['config' => json_encode($settings)]);
$delivery = 'rejected';
$revenue->sendOrder(2);
$revenue->sendOrder(2);
same(Http::recorded()->count(), 2, 'Rejected delivery is logged without repeated requests');
$delivery = 'ok';
same($revenue->sendTest()['status'], 'sent', 'Test report remains available');
same($revenue->sendDay($day), 'sent', 'Order notices do not consume the scheduled report');
same($revenue->sendDay($day), 'already_sent', 'Scheduled report deduplicates independently');
[$request] = Http::recorded()->last();
same($request->data()['text']['content'], "DORO业务\n昨日营业额：830.25元\n支付订单数：2 单", 'Scheduled report format and scope remain unchanged');

echo "WeCom payment notification regression passed.\n";

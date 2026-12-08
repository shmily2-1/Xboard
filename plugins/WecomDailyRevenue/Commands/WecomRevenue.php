<?php

namespace Plugin\WecomDailyRevenue\Commands;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Plugin\WecomDailyRevenue\DailyRevenue;

class WecomRevenue extends Command
{
    protected $signature = 'wecom-revenue:send
        {--test : Send actual revenue for yesterday, marked as a test}
        {--preview : Print the report without sending it}
        {--date= : Report date in YYYY-MM-DD (defaults to yesterday in Beijing)}
        {--confirm-uncertain : Retry a delivery whose outcome is unknown, after checking the WeCom group}';

    protected $description = 'Preview, test or deliver the WeCom daily revenue report';

    public function handle(): int
    {
        $service = new DailyRevenue();
        if ($this->option('test')) {
            if ($this->option('preview') || $this->option('date') !== null || $this->option('confirm-uncertain')) {
                $this->error('--test must be used alone.');
                return self::INVALID;
            }
            $result = $service->sendTest();
            $this->line('Report date: ' . $result['date']);
            $status = $result['status'];
        } else {
            $date = $this->option('date');
            if ($date !== null && !preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $date, $parts)) {
                $this->error('Use a date in YYYY-MM-DD format.');
                return self::INVALID;
            }
            if ($date !== null && !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
                $this->error('The report date is invalid.');
                return self::INVALID;
            }
            $day = $date === null ? DailyRevenue::yesterday() : CarbonImmutable::parse($date, DailyRevenue::TIMEZONE);
            if ($day->gt(DailyRevenue::yesterday())) {
                $this->error('The report date must be yesterday or earlier.');
                return self::INVALID;
            }
            if ($this->option('preview')) {
                $this->line($service->format($service->summarize($day)));
                return self::SUCCESS;
            }
            $status = $service->sendDay($day, (bool) $this->option('confirm-uncertain'));
        }
        $this->line($status);

        return in_array($status, ['sent', 'already_sent'], true) ? self::SUCCESS : self::FAILURE;
    }
}

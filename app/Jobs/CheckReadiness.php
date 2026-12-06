<?php

namespace App\Jobs;

use App\Erp\ErpAdapter;
use App\Services\Setup\ImportStatus;
use App\Services\Setup\ReadinessCheck;
use App\Services\WooCommerce\WooCommerceClient;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Setup guide: look for problems in the shop and Fortnox before importing anything. */
class CheckReadiness implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public const STATUS = 'setup.readiness';

    public int $tries = 1;

    public int $timeout = 900;

    public int $uniqueFor = 900;

    public function __construct()
    {
        $this->onQueue('default');
    }

    public function handle(ReadinessCheck $check, WooCommerceClient $woo, ErpAdapter $erp): void
    {
        ImportStatus::running(self::STATUS, 'Starting');

        try {
            $result = $check->run($woo, $erp, fn (string $step) => ImportStatus::running(self::STATUS, $step));
        } catch (Throwable $e) {
            Log::error('Readiness check failed', ['error' => $e->getMessage()]);
            ImportStatus::failed(self::STATUS, $e->getMessage());

            return;
        }

        ImportStatus::done(self::STATUS, $result);
    }
}

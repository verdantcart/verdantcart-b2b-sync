<?php

namespace App\Jobs;

use App\Erp\ErpAdapter;
use App\Erp\ErpException;
use App\Services\Catalogue\ArticleLinker;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/** A Fortnox article was created or changed: link it to the unlinked product it fits, if any. */
class LinkFortnoxArticle implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public string $articleNumber)
    {
        $this->onQueue('default');
    }

    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(ArticleLinker $linker, ErpAdapter $erp): void
    {
        try {
            $linker->linkArticle($this->articleNumber, $erp);
        } catch (ErpException $e) {
            if ($e->retryable) {
                throw $e;
            }
            Log::info('Could not read a new Fortnox article', ['article' => $this->articleNumber, 'reason' => $e->getMessage()]);
        }
    }
}

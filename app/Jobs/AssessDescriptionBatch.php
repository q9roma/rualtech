<?php
namespace App\Jobs;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
/** Compatibility tombstone: consume previously queued jobs without changing stored history. */
class AssessDescriptionBatch implements ShouldQueue
{
    use Queueable;
    public function __construct(public string $batchId) {}
    public function handle(): void {}
}

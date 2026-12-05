<?php
namespace App\Jobs;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use App\Support\CatalogPhotoQueue;
final class FindCatalogImportPhoto implements ShouldQueue {
    use Queueable;
    public int $tries=1;
    public int $timeout=150;
    public function __construct(public int $taskId){}
    public function handle(CatalogPhotoQueue $queue):void {
        if($task=$queue->claim($this->taskId)){
            $queue->run($task);
            $next=\Illuminate\Support\Facades\DB::table('catalog_photo_tasks')->find($this->taskId);
            if($next&&in_array($next->status,['retry','not_found','restricted'],true)&&$next->available_at)
                self::dispatch($this->taskId)->onConnection('database')->onQueue('catalog-photos')->delay(\Carbon\Carbon::parse($next->available_at));
        }
    }
}

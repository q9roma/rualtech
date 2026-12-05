<?php
require dirname(__DIR__).'/vendor/autoload.php';
$app=require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
$out=['utc'=>gmdate('c'),'env'=>$app->environmentFile(),'app_env'=>app()->environment(),'db'=>config('database.default'),'host'=>config('database.connections.'.config('database.default').'.host'),'database'=>DB::connection()->getDatabaseName(),'queue'=>config('queue.default'),'retry_after'=>config('queue.connections.database.retry_after'),'cache'=>config('cache.default'),'pcntl'=>extension_loaded('pcntl')];
$out['jobs']=DB::table('jobs')->select('queue',DB::raw('count(*) as count'),DB::raw('sum(reserved_at IS NOT NULL) as reserved'),DB::raw('sum(available_at <= UNIX_TIMESTAMP() AND reserved_at IS NULL) as pending'))->groupBy('queue')->get()->all();
$out['failed']=DB::table('failed_jobs')->select('queue',DB::raw('count(*) as count'),DB::raw('max(failed_at) as latest'))->groupBy('queue')->get()->all();
foreach(['catalog_price_uploads','catalog_photo_tasks'] as $table){if(Schema::hasTable($table))$out[$table]=DB::table($table)->select('status',DB::raw('count(*) as count'),DB::raw('max(updated_at) as latest'))->groupBy('status')->get()->all();}
if(Schema::hasTable('cache_locks'))$out['locks']=DB::table('cache_locks')->where('key','like','%catalog%')->get(['key','expiration'])->all();
echo json_encode($out,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES).PHP_EOL;


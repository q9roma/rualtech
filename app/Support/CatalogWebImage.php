<?php
namespace App\Support;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;
class CatalogWebImage {
    public function fetch(string $url):array {
        $process=new Process([config('catalog-import.python'),base_path('scripts/catalog_web_image.py'),$url,Storage::disk('local')->path('catalog-media-queue/media')],base_path(),['PYTHONUTF8'=>'1']);
        $process->setTimeout(65);$process->mustRun();
        $image=json_decode($process->getOutput(),true,flags:JSON_THROW_ON_ERROR);
        if(isset($image['error'])||!isset($image['file']))throw new \RuntimeException('Изображение не прошло проверку.');
        return $image;
    }
}

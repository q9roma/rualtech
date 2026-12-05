<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
class CatalogConversation extends Model {
    use HasUuids;
    protected $guarded=[];
    protected $casts=['state'=>'encrypted:array','history'=>'encrypted:array','drafts'=>'encrypted:array'];

    public function nameIfUntitled(string $title): void
    {
        $title=\Illuminate\Support\Str::limit(preg_replace('/\s+/u',' ',trim($title)),80);
        if($title==='')return;
        static::whereKey($this->id)->where(function($query){
            $query->whereNull('title')->orWhereRaw('TRIM(title) = ?', [''])->orWhere('title','Новый диалог');
        })->update(['title'=>$title]);
    }

    public function nameFromImport(string $filename): void
    {
        $name=basename(str_replace('\\','/',$filename));
        $name=preg_replace('/[\x00-\x1F\x7F]+/u',' ',$name);
        $this->nameIfUntitled($name);
    }
}

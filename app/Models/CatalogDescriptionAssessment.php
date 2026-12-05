<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class CatalogDescriptionAssessment extends Model
{
    protected $guarded=[];
    protected $casts=['report'=>'array','decision'=>'array','reviewed_at'=>'datetime'];
}

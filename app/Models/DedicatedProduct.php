<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class DedicatedProduct extends Model
{
    protected $table = 'v2_dedicated_products';
    protected $guarded = ['id'];
    protected $casts = ['enabled' => 'boolean', 'price' => 'integer'];
}

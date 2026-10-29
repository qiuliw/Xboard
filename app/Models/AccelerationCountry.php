<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class AccelerationCountry extends Model
{
    protected $table = 'v2_acceleration_countries';
    protected $primaryKey = 'code';
    public $incrementing = false;
    protected $keyType = 'string';
    protected $guarded = [];
    protected $casts = ['proxy_names' => 'array', 'enabled' => 'boolean'];
}

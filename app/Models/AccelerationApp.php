<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class AccelerationApp extends Model
{
    protected $table = 'v2_acceleration_apps';
    protected $guarded = ['id'];
    protected $casts = ['rules' => 'array', 'countries' => 'array', 'enabled' => 'boolean'];
}

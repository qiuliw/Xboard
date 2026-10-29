<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class DedicatedLease extends Model
{
    protected $table = 'v2_dedicated_leases';
    protected $guarded = ['id'];
    protected $hidden = ['proxy', 'receipt'];
    protected $casts = ['product_snapshot' => 'array', 'proxy' => 'encrypted:array', 'receipt' => 'encrypted:array', 'expires_at' => 'integer'];
}

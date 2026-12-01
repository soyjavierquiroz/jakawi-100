<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GatewayEvent extends Model
{
    protected $guarded = ['id'];
    protected $hidden = ['payload'];
    protected function casts(): array { return ['payload'=>'encrypted']; }
}

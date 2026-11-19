<?php

namespace App\Modules\CareNetwork\Models;

use Illuminate\Database\Eloquent\Model;

final class CareRelationshipPermission extends Model
{
    public $timestamps = false;

    protected $fillable = ['care_relationship_id', 'permission_group'];
}

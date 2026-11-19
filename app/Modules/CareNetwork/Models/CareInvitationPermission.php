<?php

namespace App\Modules\CareNetwork\Models;

use Illuminate\Database\Eloquent\Model;

final class CareInvitationPermission extends Model
{
    public $timestamps = false;

    protected $fillable = ['care_invitation_id', 'permission_group'];
}

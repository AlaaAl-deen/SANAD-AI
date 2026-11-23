<?php

namespace App\Application\PatientWorkspace;

use App\Modules\UserManagement\Data\PatientDirectoryEntry;

/** Minimal patient identity available after workspace entry is authorized. */
final readonly class PatientWorkspaceIdentity
{
    public function __construct(public PatientDirectoryEntry $patient) {}
}

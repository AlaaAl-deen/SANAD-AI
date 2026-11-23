<?php

namespace App\Modules\CareNetwork\Data;

/**
 * Minimal cross-module reference. Profile data and relationship permissions
 * remain owned by their respective modules.
 */
final readonly class ActiveLinkedPatientReference
{
    public function __construct(public int $patientProfileId) {}
}

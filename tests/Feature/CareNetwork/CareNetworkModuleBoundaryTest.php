<?php

namespace Tests\Feature\CareNetwork;

use App\Modules\CareNetwork\Contracts\AuthorizedRepresentativeCheckContract;
use App\Modules\CareNetwork\Contracts\CareRelationshipAccessContract;
use App\Modules\CareNetwork\Contracts\PatientDataAccessContract;
use App\Modules\Identity\Contracts\ActiveAccountContract;
use App\Modules\UserManagement\Contracts\CareNetworkProfileContract;
use App\Modules\UserManagement\Contracts\PatientAuthorizationProfileContract;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

class CareNetworkModuleBoundaryTest extends TestCase
{
    public function test_care_network_uses_published_cross_module_contracts_and_not_private_models_or_tables(): void
    {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
            app_path('Modules/CareNetwork'),
            FilesystemIterator::SKIP_DOTS,
        ));

        foreach ($files as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $source = (string) file_get_contents($file->getPathname());
            foreach ([
                'App\\Modules\\UserManagement\\Models',
                'App\\Modules\\Identity\\Models',
                'App\\Modules\\AccessControl\\Models',
                'App\\Modules\\Audit\\Models',
                "DB::table('users'",
                "DB::table('patient_profiles'",
                "DB::table('personal_profiles'",
                "DB::table('caregiver_profiles'",
                'authorized_representative_assignments',
            ] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $source, $file->getPathname());
            }
        }

        $this->assertTrue(interface_exists(AuthorizedRepresentativeCheckContract::class));
        $this->assertTrue(interface_exists(ActiveAccountContract::class));
        $this->assertTrue(interface_exists(CareNetworkProfileContract::class));
        $this->assertTrue(is_subclass_of(PatientAuthorizationProfileContract::class, CareNetworkProfileContract::class));
        $this->assertInstanceOf(CareNetworkProfileContract::class, app(PatientAuthorizationProfileContract::class));
        $this->assertTrue(is_subclass_of(PatientDataAccessContract::class, CareRelationshipAccessContract::class));
        $this->assertInstanceOf(CareRelationshipAccessContract::class, app(PatientDataAccessContract::class));
    }
}

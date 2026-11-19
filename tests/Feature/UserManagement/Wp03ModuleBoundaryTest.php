<?php

namespace Tests\Feature\UserManagement;

use Tests\TestCase;

class Wp03ModuleBoundaryTest extends TestCase
{
    public function test_identity_publishes_the_scalar_contract_without_user_management_dependency(): void
    {
        $identityFiles = $this->phpFiles(app_path('Modules/Identity'));

        foreach ($identityFiles as $path => $contents) {
            $this->assertStringNotContainsString('App\\Modules\\UserManagement', $contents, "Identity dependency found in {$path}");
        }

        $eventPath = app_path('Modules/Identity/Events/UserRegistrationCompleted.php');
        $event = (string) file_get_contents($eventPath);
        $this->assertStringNotContainsString('App\\Models\\User', $event);
        $this->assertStringNotContainsString('email', strtolower($event));
        $this->assertStringNotContainsString('password', strtolower($event));
        $this->assertStringNotContainsString('token', strtolower($event));
    }

    public function test_user_management_uses_only_identity_public_event_and_never_queries_identity_storage(): void
    {
        $userManagementFiles = $this->phpFiles(app_path('Modules/UserManagement'));

        foreach ($userManagementFiles as $path => $contents) {
            $this->assertStringNotContainsString('App\\Models\\User', $contents, "Identity model import found in {$path}");
            $this->assertStringNotContainsString('App\\Modules\\Identity\\Models', $contents, "Identity private model import found in {$path}");
            $this->assertStringNotContainsString('App\\Modules\\Identity\\Services', $contents, "Identity service import found in {$path}");
            $this->assertDoesNotMatchRegularExpression('/DB::table\s*\(\s*[\'\"]users[\'\"]/', $contents, "Direct Identity table query found in {$path}");
        }

        $consumer = (string) file_get_contents(app_path('Modules/UserManagement/Listeners/CreatePersonalProfileFromRegistration.php'));
        $command = (string) file_get_contents(app_path('Modules/UserManagement/Console/Commands/EnsurePersonalProfileCommand.php'));
        $this->assertStringContainsString('App\\Modules\\Identity\\Events\\UserRegistrationCompleted', $consumer);
        $this->assertStringNotContainsString('App\\Modules\\Identity', $command);
    }

    public function test_user_management_owns_authorized_representative_persistence_and_publishes_only_scalar_lookup_data(): void
    {
        $contract = (string) file_get_contents(app_path('Modules/UserManagement/Contracts/PatientAuthorizationProfileContract.php'));
        $baseContract = (string) file_get_contents(app_path('Modules/UserManagement/Contracts/CareNetworkProfileContract.php'));
        $gateway = (string) file_get_contents(app_path('Modules/UserManagement/Application/CareNetworkProfileGateway.php'));
        $assignmentModel = (string) file_get_contents(app_path('Modules/UserManagement/Models/AuthorizedRepresentativeAssignment.php'));
        $listener = (string) file_get_contents(app_path('Modules/UserManagement/Listeners/AssignAuthorizedRepresentative.php'));

        $this->assertStringContainsString('currentAuthorizedRepresentativeAccountId(int $patientProfileId): ?int', $contract);
        $this->assertStringContainsString('patientProfileIdsForRepresentative(int $representativeUserId): array', $contract);
        $this->assertStringContainsString('extends CareNetworkProfileContract', $contract);
        $this->assertStringNotContainsString('currentAuthorizedRepresentativeAccountId', $baseContract);
        $this->assertStringContainsString('AuthorizedRepresentativeAssignment::query()', $gateway);
        $this->assertStringContainsString('AuthorizedRepresentativeAssignment::query()->create', $listener);
        $this->assertStringNotContainsString('App\\Modules\\CareNetwork', $gateway);
        $this->assertStringNotContainsString('App\\Modules\\CareNetwork', $listener);
    }

    /** @return array<string, string> */
    private function phpFiles(string $directory): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[$file->getPathname()] = (string) file_get_contents($file->getPathname());
            }
        }

        return $files;
    }
}

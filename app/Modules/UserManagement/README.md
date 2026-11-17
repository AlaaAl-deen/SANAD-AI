# UserManagement Module

UserManagement owns Personal Profile, Patient Profile, and Caregiver Profile
data and behavior. Identity owns accounts and account lifecycle; AccessControl
owns permissions. This module does not manage `users.status`, access Care
Network tables, or own clinical and monitoring data.

## Namespace and registration

- Module root: `app/Modules/UserManagement/`
- PHP namespace: `App\Modules\UserManagement\` (covered by the existing
  `App\` PSR-4 mapping in `composer.json`)
- Laravel provider: `App\Modules\UserManagement\Providers\UserManagementServiceProvider`
- Provider registration: `bootstrap/providers.php`
- Module tests: `tests/Feature/UserManagement/` and
  `tests/Unit/Modules/UserManagement/`

## Internal boundaries

Place module code under `Domain`, `Application`, `Infrastructure`, and
`Presentation` as concrete work packages need it. Domain rules must not depend
on HTTP requests. Application use cases coordinate domain behavior through
module-owned contracts. Infrastructure contains persistence and adapters to
published contracts. Presentation contains transport-specific controllers and
requests that delegate to application use cases.

Cross-module interaction must use a published contract or event. Do not depend
on another module's private models, services, or tables. The provider is the
module's registration point for routes, bindings, listeners, and policies; add
only registrations required by an authorized work package. WP01 introduces no
routes, bindings, listeners, or policies.

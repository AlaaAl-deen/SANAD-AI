<?php

namespace Tests\Feature\Application\DashboardNavigation;

use Tests\TestCase;

class DashboardTopbarTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_it_renders_existing_notification_and_profile_links_with_accessible_labels(): void
    {
        $rendered = $this->blade('<x-dashboard.topbar title="لوحة التحكم" />');

        $rendered
            ->assertSee('href="'.route('notifications.index').'"', false)
            ->assertSee('aria-label="الانتقال إلى الإشعارات"', false)
            ->assertSee('href="'.route('usermanagement.profile.show').'"', false)
            ->assertSee('aria-label="الانتقال إلى الملف الشخصي"', false)
            ->assertDontSee('الإشعارات ستتوفر في مرحلة لاحقة');
    }

    public function test_it_preserves_the_theme_and_mobile_navigation_controls(): void
    {
        $rendered = $this->blade('<x-dashboard.topbar title="لوحة التحكم" />');

        $rendered
            ->assertSee('data-dashboard-menu-button', false)
            ->assertSee('aria-controls="dashboard-drawer"', false)
            ->assertSee('data-theme-toggle', false)
            ->assertSee('aria-label="تفعيل الوضع الداكن"', false);
    }
}

<?php

namespace Tests\Feature\MedicationManagement;

use Illuminate\Http\Response;
use Illuminate\Routing\Route;
use Illuminate\Support\ViewErrorBag;
use Tests\TestCase;

final class MedicationFormLocalizationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        app()->setLocale('en');

        $route = new Route(['GET'], '/patients/7/medications/create', static fn (): Response => new Response());
        $route->name('medication-management.create');
        $route->bind(request());
        $route->setParameter('patientProfile', 7);
        request()->setRouteResolver(static fn (): Route => $route);
    }

    public function test_create_form_uses_arabic_labels_with_existing_backend_option_values(): void
    {
        $content = view('medication-management::form', [
            'patientProfile' => 7,
            'medication' => null,
            'schedule' => null,
            'errors' => new ViewErrorBag,
        ])->render();

        foreach ([
            'once_daily' => 'مرة واحدة يوميًا',
            'twice_daily' => 'مرتان يوميًا',
            'three_times_daily' => 'ثلاث مرات يوميًا',
            'four_times_daily' => 'أربع مرات يوميًا',
            'every_n_hours' => 'كل عدد محدد من الساعات',
            'selected_days' => 'أيام محددة من الأسبوع',
            'custom_times' => 'أوقات مخصصة',
            'oral' => 'عن طريق الفم',
            'topical' => 'موضعي',
            'injection' => 'عن طريق الحقن',
            'inhalation' => 'عن طريق الاستنشاق',
            'other' => 'أخرى',
            'physician' => 'طبيب',
            'hospital' => 'مستشفى',
            'clinic' => 'عيادة',
        ] as $value => $label) {
            $this->assertMatchesRegularExpression(
                '/<option\s+value="'.preg_quote($value, '/').'"[^>]*>\s*'.preg_quote($label, '/').'\s*<\/option>/u',
                $content,
            );
        }

        $this->assertMatchesRegularExpression('/<option\s+value="other"[^>]*>\s*جهة طبية أخرى\s*<\/option>/u', $content);
        $this->assertStringContainsString('>اختر التكرار</option>', $content);
    }

    public function test_create_schedule_uses_array_time_inputs_and_a_hidden_timezone(): void
    {
        $content = view('medication-management::form', [
            'patientProfile' => 7,
            'medication' => null,
            'schedule' => null,
            'errors' => new ViewErrorBag,
        ])->render();

        $this->assertStringContainsString('data-medication-schedule', $content);
        $this->assertStringContainsString('data-times-name="schedule[scheduled_times][]"', $content);
        $this->assertStringContainsString('name="schedule[timezone]"', $content);
        $this->assertStringContainsString('type="hidden" name="schedule[timezone]"', $content);
        $this->assertStringContainsString('data-schedule-interval', $content);
        $this->assertStringContainsString('data-schedule-days', $content);
        $this->assertStringNotContainsString('id="schedule-timezone"', $content);
        $this->assertStringNotContainsString('placeholder="08:00,20:00"', $content);
    }

    public function test_schedule_javascript_uses_native_time_inputs_and_device_timezone_detection(): void
    {
        $javascript = file_get_contents(base_path('resources/js/app.js'));

        $this->assertIsString($javascript);
        $this->assertStringContainsString('Intl.DateTimeFormat().resolvedOptions().timeZone', $javascript);
        $this->assertStringContainsString("input.type = 'time';", $javascript);
        $this->assertStringContainsString("selected === 'every_n_hours'", $javascript);
        $this->assertStringContainsString("selected === 'selected_days'", $javascript);
        $this->assertStringContainsString("selected === 'custom_times'", $javascript);
    }

    public function test_schedule_update_preserves_the_saved_timezone_and_array_payload_names(): void
    {
        $medication = (object) [
            'id' => 9,
            'medication_name' => 'Example',
            'strength' => null,
            'route' => 'oral',
            'dosage_value' => '1',
            'dosage_unit' => 'tablet',
            'start_date' => now(),
            'end_date' => null,
            'prescription_source' => 'hospital',
            'prescription_source_details' => null,
            'instructions' => null,
        ];
        $schedule = (object) [
            'frequency_type' => 'twice_daily',
            'frequency_interval' => null,
            'scheduled_times' => ['08:00', '20:00'],
            'scheduled_days' => [],
            'timezone' => 'Asia/Riyadh',
            'effective_start_date' => now(),
            'effective_end_date' => null,
        ];

        $content = view('medication-management::form', compact('medication', 'schedule') + [
            'patientProfile' => 7,
            'errors' => new ViewErrorBag,
        ])->render();

        $this->assertStringContainsString('data-saved-timezone="Asia/Riyadh"', $content);
        $this->assertStringContainsString('data-times-name="scheduled_times[]"', $content);
        $this->assertStringContainsString('type="hidden" name="timezone" value="Asia/Riyadh"', $content);
        $this->assertStringNotContainsString('id="update-schedule-timezone"', $content);
    }
}

<?php

namespace Tests\Unit\Modules\Intelligence;

use App\Modules\Intelligence\Exceptions\AnalyticsConfigurationException;
use App\Modules\Intelligence\Services\AssistantServiceClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class AssistantServiceClientTest extends TestCase
{
    private const BASE_URL = 'http://python.test:8001';

    private const API_KEY = 'synthetic-test-service-key';

    private const REQUEST_ID = 'b645fbe5-093d-4aab-ae4b-d680035f12ac';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.intelligence.base_url' => self::BASE_URL,
            'services.intelligence.connect_timeout' => 2.0,
            'services.intelligence.request_timeout' => 12.0,
            'services.intelligence.api_key' => self::API_KEY,
        ]);
        Http::preventStrayRequests();
    }

    public function test_it_posts_the_exact_contract_payload_with_service_authentication(): void
    {
        $payload = $this->requestPayload();
        Http::fake(['*' => Http::response($this->completedResponse(), 200)]);

        $result = app(AssistantServiceClient::class)->respond($payload);

        $this->assertSame($this->completedResponse(), $result);
        Http::assertSent(static fn (Request $request): bool =>
            $request->method() === 'POST'
            && $request->url() === self::BASE_URL.'/api/v1/assistant'
            && $request->hasHeader('Accept', 'application/json')
            && $request->hasHeader('X-Service-API-Key', self::API_KEY)
            && $request->data() === $payload
        );
    }

    public function test_planner_posts_only_question_and_calendar_context_to_the_dedicated_endpoint(): void
    {
        $payload = ['request_id'=>self::REQUEST_ID,'question'=>'ما آخر قراءة ضغط؟','context'=>['timezone'=>'Asia/Aden','as_of'=>'2026-11-27']];
        $plan = ['status'=>'planned','query_type'=>'latest_reading','metric'=>'blood_pressure','start_date'=>null,'end_date'=>null];
        Http::fake(['*' => Http::response($plan,200)]);
        $this->assertSame($plan,app(AssistantServiceClient::class)->plan($payload));
        Http::assertSent(static fn (Request $request): bool =>
            $request->url()===self::BASE_URL.'/api/v1/assistant/plan'
            && $request->hasHeader('X-Service-API-Key',self::API_KEY)
            && $request->data()===$payload
            && ! array_key_exists('patient_id',$request->data())
        );
    }

    public function test_planner_client_rejects_unexpected_response_fields(): void
    {
        Http::fake(['*' => Http::response(['status'=>'planned','query_type'=>'latest_reading','metric'=>'blood_glucose','start_date'=>null,'end_date'=>null,'debug'=>'unexpected'],200)]);
        try { app(AssistantServiceClient::class)->plan(['request_id'=>self::REQUEST_ID,'question'=>'سؤال','context'=>[]]); $this->fail('Invalid plan was accepted.'); }
        catch (RuntimeException $exception) { $this->assertSame('Assistant service returned an invalid response.',$exception->getMessage()); }
    }

    public function test_planner_client_accepts_medication_plan_with_null_metric(): void
    {
        $plan = ['status'=>'planned','query_type'=>'dose_occurrence_history','metric'=>null,'start_date'=>'2026-11-01','end_date'=>'2026-11-07'];
        Http::fake(['*' => Http::response($plan,200)]);
        $this->assertSame($plan, app(AssistantServiceClient::class)->plan(['request_id'=>self::REQUEST_ID,'question'=>'ماذا سجلت للدواء؟','context'=>[]]));
    }

    public function test_medication_fact_variants_are_strictly_validated(): void
    {
        $facts = [
            ['fact_id'=>'f_1234abcd','fact_type'=>'medication_schedule','value'=>['kind'=>'medication_schedule','medication_name'=>'دواء','status'=>'ACTIVE','frequency_type'=>'daily','frequency_interval'=>null,'scheduled_times'=>['08:00'],'scheduled_days'=>[],'timezone'=>'Asia/Aden','medication_start_date'=>'2026-01-01','medication_end_date'=>null,'effective_start_date'=>'2026-01-01','effective_end_date'=>null],'unit'=>null],
            ['fact_id'=>'f_2345abcd','fact_type'=>'dose_occurrence','value'=>['kind'=>'dose_occurrence','medication_name'=>null,'scheduled_at'=>'2026-01-01T05:00:00Z','timezone'=>'Asia/Aden','status'=>'TAKEN','actual_intake_at'=>null,'taken_recorded_at'=>null,'skipped_at'=>null,'missed_at'=>null],'unit'=>null],
            ['fact_id'=>'f_3456abcd','fact_type'=>'medication_reminder','value'=>['kind'=>'medication_reminder','reminder_type'=>'DOSE_DUE','reminder_status'=>'SENT','scheduled_for'=>'2026-01-01T05:00:00Z','sent_at'=>null,'related_occurrence_status'=>'DUE'],'unit'=>null],
        ];
        $currentBody = '';
        Http::fake(static function () use (&$currentBody) {
            return Http::response($currentBody, 200, ['Content-Type' => 'application/json']);
        });

        foreach ($facts as $index=>$fact) {
            $response=$this->completedResponse(); $response['facts']=[$fact]; $response['referenced_fact_ids']=[$fact['fact_id']];
            $currentBody = json_encode($response, JSON_THROW_ON_ERROR);
            $this->assertSame($fact,app(AssistantServiceClient::class)->respond($this->requestPayload())['facts'][0]);
            foreach (['missing','extra','enum','kind','reference'] as $case) {
                $bad=$response;
                if($case==='missing') unset($bad['facts'][0]['value'][match($index){0=>'status',1=>'timezone',default=>'scheduled_for'}]);
                if($case==='extra') $bad['facts'][0]['value']['unexpected']='x';
                if($case==='enum') $bad['facts'][0]['value'][$index===0?'status':($index===1?'status':'reminder_type')]='UNKNOWN';
                if($case==='kind') $bad['facts'][0]['value']['kind']='finding';
                if($case==='reference') $bad['referenced_fact_ids']=['f_deadbeef'];
                $currentBody = json_encode($bad, JSON_THROW_ON_ERROR);
                $this->assertInvalidResponse("$index/$case");
            }
        }
    }

    public function test_medication_schedule_rejects_each_missing_required_field_and_accepts_null_optionals(): void
    {
        $fact=['fact_id'=>'f_1234abcd','fact_type'=>'medication_schedule','value'=>['kind'=>'medication_schedule','medication_name'=>'دواء','status'=>'ACTIVE','frequency_type'=>'daily','frequency_interval'=>null,'scheduled_times'=>['08:00'],'scheduled_days'=>[],'timezone'=>'Asia/Aden','medication_start_date'=>'2026-01-01','medication_end_date'=>null,'effective_start_date'=>'2026-01-01','effective_end_date'=>null],'unit'=>null];
        $required=['kind','medication_name','status','frequency_type','frequency_interval','scheduled_times','scheduled_days','timezone','medication_start_date','medication_end_date','effective_start_date','effective_end_date'];
        $currentBody = '';
        Http::fake(static function () use (&$currentBody) {
            return Http::response($currentBody, 200, ['Content-Type' => 'application/json']);
        });
        foreach($required as $field){
            $response=$this->completedResponse(); $response['facts']=[$fact]; $response['referenced_fact_ids']=[$fact['fact_id']]; unset($response['facts'][0]['value'][$field]);
            $currentBody = json_encode($response, JSON_THROW_ON_ERROR); $this->assertInvalidResponse("missing schedule field: $field");
        }
        $response=$this->completedResponse(); $response['facts']=[$fact]; $response['referenced_fact_ids']=[$fact['fact_id']];
        $currentBody = json_encode($response, JSON_THROW_ON_ERROR);
        $this->assertSame($fact,app(AssistantServiceClient::class)->respond($this->requestPayload())['facts'][0]);
    }

    public function test_assistant_level_error_in_http_200_is_preserved_as_an_error_response(): void
    {
        $expected = $this->errorResponse('unavailable');
        Http::fake(['*' => Http::response($expected, 200)]);

        $result = app(AssistantServiceClient::class)->respond($this->requestPayload());

        $this->assertSame('error', $result['status']);
        $this->assertSame('unavailable', $result['error_category']);
        $this->assertNull($result['explanation']);
        $this->assertSame([], $result['facts']);
    }

    public function test_nonempty_whitespace_explanation_matches_python_response_contract(): void
    {
        $response = $this->completedResponse();
        $response['explanation'] = ' ';
        $this->fakeResponse($response);

        $result = app(AssistantServiceClient::class)->respond($this->requestPayload());

        $this->assertSame(' ', $result['explanation']);

        $response['explanation'] = '';
        $this->fakeResponse($response);
        $this->assertInvalidResponse();
    }

    public function test_connection_failure_and_timeout_are_safe(): void
    {
        Log::spy();
        foreach ([
            'connection refused: private host detail',
            'cURL request timed out: private timeout detail',
        ] as $detail) {
            Http::fake(static function () use ($detail): never {
                throw new ConnectionException($detail);
            });

            $exception = $this->assertRequestFailure();
            $this->assertSame('Assistant service request failed.', $exception->getMessage());
            $this->assertStringNotContainsString('private', $exception->getMessage());
        }

        $loggedContexts = [];
        Log::shouldHaveReceived('warning')->twice()->with(
            'intelligence.assistant.upstream_failure',
            Mockery::on(static function (array $context) use (&$loggedContexts): bool {
                $loggedContexts[] = $context;

                return $context === ['category' => 'connection'];
            }),
        );
        $this->assertStringNotContainsString('private', json_encode($loggedContexts, JSON_THROW_ON_ERROR));
    }

    public function test_non_success_http_response_is_safe_and_does_not_expose_upstream_body(): void
    {
        Log::spy();
        Http::fake(['*' => Http::response(['message' => 'private upstream detail'], 503)]);

        $exception = $this->assertRequestFailure();

        $this->assertSame('Assistant service request failed.', $exception->getMessage());
        $this->assertStringNotContainsString('private upstream detail', $exception->getMessage());
        Log::shouldHaveReceived('warning')->once()->with(
            'intelligence.assistant.upstream_failure',
            Mockery::on(static fn (array $context): bool => $context === [
                'category' => 'http_status',
                'http_status' => 503,
            ]),
        );
    }

    public function test_planner_rejects_malformed_service_key_before_sending(): void
    {
        Http::fake();
        foreach ([null, '', ' synthetic-key ', "synthetic\nkey", 'synthetïc-key'] as $apiKey) {
            config(['services.intelligence.api_key' => $apiKey]);
            try {
                app(AssistantServiceClient::class)->plan(['request_id' => self::REQUEST_ID, 'question' => 'question', 'context' => []]);
                $this->fail('Expected invalid planner service API key to be rejected.');
            } catch (AnalyticsConfigurationException $exception) {
                $this->assertSame('Assistant service request failed.', $exception->getMessage());
                if (is_string($apiKey) && trim($apiKey) !== '') {
                    $this->assertStringNotContainsString(trim($apiKey), $exception->getMessage());
                }
            }
        }
        Http::assertNothingSent();
    }

    public function test_unknown_validation_error_type_keeps_only_its_safe_location(): void
    {
        $unknownType = 'private_pydantic_error_type';
        $this->assertValidationDiagnosticsLogged([
            ['location' => ['body', 'facts', 0, 'value', 'metric'], 'type' => $unknownType],
        ], 'unknown_error_type', [
            ['location' => ['body', 'facts', 0, 'value', 'metric'], 'type' => 'unknown'],
        ], [$unknownType]);
    }

    public function test_python_comparison_fields_and_union_discriminator_paths_are_allowed(): void
    {
        $locations = [
            ['body', 'facts', 0, 'value', 'comparison', 'current_value'],
            ['body', 'facts', 0, 'value', 'comparison', 'comparison_value'],
            ['body', 'summary', 'facts', 0, 'fact_id'],
            ['body', 'detailed_explanation', 'scope'],
            ['body', 'conversation', 'intent'],
        ];
        foreach ([
            'count', 'statistic', 'trend', 'comparison', 'quality', 'latest_reading', 'finding',
        ] as $tag) {
            $locations[] = ['body', 'facts', 0, 'value', $tag, 'kind'];
        }

        $details = array_map(
            static fn (array $location): array => ['location' => $location, 'type' => 'missing'],
            $locations,
        );
        $expectedErrors = array_map(
            static fn (array $location): array => ['location' => $location, 'type' => 'missing'],
            $locations,
        );

        $this->assertValidationDiagnosticsLogged($details, null, $expectedErrors);
    }

    public function test_unknown_location_segment_is_not_logged_and_other_entries_are_preserved(): void
    {
        $unknownLocation = 'private_unrecognized_field';
        $this->assertValidationDiagnosticsLogged([
            ['location' => ['body', $unknownLocation], 'type' => 'missing'],
            ['location' => ['body', 'facts', 1, 'value'], 'type' => 'literal_error'],
        ], 'unknown_location_segment', [
            ['location' => ['body', 'facts', 1, 'value'], 'type' => 'literal_error'],
        ], [$unknownLocation]);
    }

    public function test_mixed_known_and_unknown_types_preserve_only_safe_diagnostics(): void
    {
        $unknownType = 'private_pydantic_error_type';
        $rejectedValue = 'synthetic_sensitive_fact_value';
        $this->assertValidationDiagnosticsLogged([
            ['location' => ['body', 'facts', 0, 'metric'], 'type' => 'literal_error'],
            ['location' => ['body', 'facts', 1, 'value'], 'type' => $unknownType, 'input' => $rejectedValue],
        ], 'unknown_error_type', [
            ['location' => ['body', 'facts', 0, 'metric'], 'type' => 'literal_error'],
            ['location' => ['body', 'facts', 1, 'value'], 'type' => 'unknown'],
        ], [$unknownType, $rejectedValue]);
    }

    public function test_validation_diagnostic_entry_limit_is_enforced(): void
    {
        $validEntry = ['location' => ['body', 'facts', 0], 'type' => 'missing'];
        $entries = array_fill(0, 21, $validEntry);
        $this->assertValidationDiagnosticsLogged(
            $entries,
            'diagnostic_limit_exceeded',
            array_fill(0, 20, ['location' => ['body', 'facts', 0], 'type' => 'missing']),
        );

    }

    public function test_validation_diagnostic_location_limit_is_enforced(): void
    {
        $validEntry = ['location' => ['body', 'facts', 0], 'type' => 'missing'];
        $tooLongLocation = ['body', 'facts', 0, 'value', 'kind', 'metric', 'unit', 'status', 'reading_count', 'mean', 'minimum', 'maximum', 'direction'];
        $this->assertValidationDiagnosticsLogged([
            ['location' => $tooLongLocation, 'type' => 'missing'],
            $validEntry,
        ], 'diagnostic_limit_exceeded', [
            ['location' => ['body', 'facts', 0], 'type' => 'missing'],
        ]);
    }

    public function test_invalid_json_and_malformed_response_are_rejected_safely(): void
    {
        $this->fakeResponse('private malformed body');
        $this->assertInvalidResponse();

        $this->fakeResponse(['request_id' => self::REQUEST_ID]);
        $this->assertInvalidResponse();

        $unknownField = $this->completedResponse();
        $unknownField['provider_debug'] = 'private response detail';
        $this->fakeResponse($unknownField);
        $this->assertInvalidResponse();
    }

    public function test_malformed_nested_fact_and_cross_request_reference_are_rejected(): void
    {
        $response = $this->completedResponse();
        $response['facts'][0]['provider_field'] = 'unknown';
        $this->fakeResponse($response);
        $this->assertInvalidResponse();

        $response = $this->completedResponse();
        $response['referenced_fact_ids'] = ['f_deadbeef'];
        $this->fakeResponse($response);
        $this->assertInvalidResponse();
    }

    public function test_both_count_metrics_are_accepted_and_strictly_allowlisted(): void
    {
        foreach (['bp_reading_count', 'glucose_reading_count'] as $metric) {
            $this->assertFactAccepted([
                'fact_id' => 'f_1234abcd',
                'fact_type' => 'reading_count',
                'value' => ['kind' => 'count', 'metric' => $metric, 'value' => 4],
                'unit' => null,
            ]);
        }

        $this->assertFactRejected([
            'fact_id' => 'f_1234abcd',
            'fact_type' => 'reading_count',
            'value' => ['kind' => 'count', 'metric' => 'unknown_count', 'value' => 4],
            'unit' => null,
        ]);
    }

    public function test_all_measurement_metrics_are_accepted_for_statistics_trends_and_comparisons(): void
    {
        $units = [
            'systolic' => 'mmHg',
            'diastolic' => 'mmHg',
            'pulse' => 'bpm',
            'blood_glucose' => 'mmol/L',
        ];

        foreach ($units as $metric => $unit) {
            $this->assertFactAccepted([
                'fact_id' => 'f_1234abcd',
                'fact_type' => 'statistic',
                'value' => [
                    'kind' => 'statistic', 'metric' => $metric, 'status' => 'complete',
                    'reading_count' => 2, 'mean' => '1.00', 'minimum' => null, 'maximum' => null,
                ],
                'unit' => $unit,
            ]);
            $this->assertFactAccepted([
                'fact_id' => 'f_1234abcd',
                'fact_type' => 'trend',
                'value' => [
                    'kind' => 'trend', 'metric' => $metric, 'status' => 'complete',
                    'direction' => 'increasing', 'delta' => '1.00', 'percent_delta' => null,
                    'current_count' => 2, 'comparison_count' => 2,
                ],
                'unit' => $unit,
            ]);
            $this->assertFactAccepted([
                'fact_id' => 'f_1234abcd',
                'fact_type' => 'comparison',
                'value' => [
                    'kind' => 'comparison', 'metric' => $metric, 'status' => 'complete',
                    'current_value' => '2.00', 'comparison_value' => '1.00', 'delta' => '1.00',
                    'direction' => 'increasing', 'current_count' => 2, 'comparison_count' => 2,
                ],
                'unit' => $unit,
            ]);
        }
    }

    public function test_invalid_and_cross_variant_metrics_are_rejected(): void
    {
        $invalidFacts = [
            [
                'fact_id' => 'f_1234abcd', 'fact_type' => 'statistic',
                'value' => [
                    'kind' => 'statistic', 'metric' => 'oxygen_saturation', 'status' => 'complete',
                    'reading_count' => 2, 'mean' => '1.00',
                ],
                'unit' => 'mmHg',
            ],
            [
                'fact_id' => 'f_1234abcd', 'fact_type' => 'statistic',
                'value' => [
                    'kind' => 'statistic', 'metric' => 'bp_reading_count', 'status' => 'complete',
                    'reading_count' => 2, 'mean' => '1.00',
                ],
                'unit' => 'mmHg',
            ],
            [
                'fact_id' => 'f_1234abcd', 'fact_type' => 'trend',
                'value' => [
                    'kind' => 'trend', 'metric' => 'glucose_reading_count', 'status' => 'complete',
                    'direction' => 'stable', 'delta' => '0.00', 'current_count' => 2, 'comparison_count' => 2,
                ],
                'unit' => 'mmHg',
            ],
            [
                'fact_id' => 'f_1234abcd', 'fact_type' => 'comparison',
                'value' => [
                    'kind' => 'comparison', 'metric' => 'glucose_reading_count', 'status' => 'complete',
                    'current_value' => '1.00', 'current_count' => 2,
                ],
                'unit' => 'mmol/L',
            ],
            [
                'fact_id' => 'f_1234abcd', 'fact_type' => 'reading_count',
                'value' => ['kind' => 'count', 'metric' => 'systolic', 'value' => 4],
                'unit' => null,
            ],
        ];

        foreach ($invalidFacts as $fact) {
            $this->assertFactRejected($fact);
        }
    }

    public function test_missing_metric_is_rejected_for_each_quantitative_fact_variant(): void
    {
        $facts = [
            [
                'fact_id' => 'f_1234abcd', 'fact_type' => 'reading_count',
                'value' => ['kind' => 'count', 'value' => 4], 'unit' => null,
            ],
            [
                'fact_id' => 'f_1234abcd', 'fact_type' => 'statistic',
                'value' => ['kind' => 'statistic', 'status' => 'complete', 'reading_count' => 2, 'mean' => '1.00'],
                'unit' => 'mmHg',
            ],
            [
                'fact_id' => 'f_1234abcd', 'fact_type' => 'trend',
                'value' => [
                    'kind' => 'trend', 'status' => 'complete', 'direction' => 'stable', 'delta' => '0.00',
                    'current_count' => 2, 'comparison_count' => 2,
                ],
                'unit' => 'mmHg',
            ],
            [
                'fact_id' => 'f_1234abcd', 'fact_type' => 'comparison',
                'value' => ['kind' => 'comparison', 'status' => 'complete', 'current_value' => '1.00', 'current_count' => 2],
                'unit' => 'mmHg',
            ],
        ];

        foreach ($facts as $fact) {
            $this->assertFactRejected($fact);
        }
    }

    public function test_python_unit_allowlist_accepts_bpm_and_rejects_unknown_units(): void
    {
        $pulseFact = [
            'fact_id' => 'f_1234abcd',
            'fact_type' => 'statistic',
            'value' => [
                'kind' => 'statistic', 'metric' => 'pulse', 'status' => 'complete',
                'reading_count' => 2, 'mean' => '72.00',
            ],
            'unit' => 'bpm',
        ];
        $this->assertFactAccepted($pulseFact);

        $pulseFact['unit'] = 'beats_per_minute';
        $this->assertFactRejected($pulseFact);
    }

    public function test_quality_and_finding_keep_existing_shape_and_reject_metric_fields(): void
    {
        $quality = [
            'fact_id' => 'f_1234abcd', 'fact_type' => 'quality',
            'value' => ['kind' => 'quality', 'warnings' => ['insufficient_data']], 'unit' => null,
        ];
        $finding = [
            'fact_id' => 'f_1234abcd', 'fact_type' => 'finding',
            'value' => ['kind' => 'finding', 'code' => 'no_readings'], 'unit' => null,
        ];
        $this->assertFactAccepted($quality);
        $this->assertFactAccepted($finding);

        $quality['value']['metric'] = 'blood_glucose';
        $finding['value']['metric'] = 'blood_glucose';
        $this->assertFactRejected($quality);
        $this->assertFactRejected($finding);
    }

    public function test_mismatched_or_malformed_response_request_id_is_rejected(): void
    {
        $response = $this->completedResponse();
        $response['request_id'] = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
        $this->fakeResponse($response);
        $this->assertInvalidResponse();

        $response['request_id'] = 'not-a-uuid';
        $this->fakeResponse($response);
        $this->assertInvalidResponse();
    }

    public function test_production_requires_https_and_a_valid_host_before_sending(): void
    {
        $this->app['env'] = 'production';
        Http::fake(['*' => Http::response($this->completedResponse(), 200)]);

        foreach ([
            'http://python.test:8001', 'https:/path', 'https:///path', 'https://',
            'python.test:8001', null, '',
        ] as $baseUrl) {
            config(['services.intelligence.base_url' => $baseUrl]);
            try {
                app(AssistantServiceClient::class)->respond($this->requestPayload());
                $this->fail('Expected invalid production service URL to be rejected.');
            } catch (AnalyticsConfigurationException $exception) {
                $this->assertSame('Assistant service request failed.', $exception->getMessage());
            }
        }

        Http::assertNothingSent();
    }

    public function test_production_https_with_a_valid_host_is_accepted(): void
    {
        $this->app['env'] = 'production';
        config(['services.intelligence.base_url' => 'https://python.test:8001']);
        Http::fake(['*' => Http::response($this->completedResponse(), 200)]);

        app(AssistantServiceClient::class)->respond($this->requestPayload());

        Http::assertSent(static fn (Request $request): bool =>
            $request->url() === 'https://python.test:8001/api/v1/assistant'
        );
    }

    public function test_local_and_testing_environments_keep_http_support(): void
    {
        $this->app['env'] = 'local';
        config(['services.intelligence.base_url' => 'http://127.0.0.1:8001']);
        Http::fake(['*' => Http::response($this->completedResponse(), 200)]);
        app(AssistantServiceClient::class)->respond($this->requestPayload());
        Http::assertSent(static fn (Request $request): bool =>
            $request->url() === 'http://127.0.0.1:8001/api/v1/assistant'
        );

        $this->app['env'] = 'testing';
        config(['services.intelligence.base_url' => self::BASE_URL]);
        Http::fake(['*' => Http::response($this->completedResponse(), 200)]);
        app(AssistantServiceClient::class)->respond($this->requestPayload());
        Http::assertSent(static fn (Request $request): bool =>
            $request->url() === self::BASE_URL.'/api/v1/assistant'
        );
    }

    public function test_missing_or_malformed_api_key_is_rejected_before_sending(): void
    {
        Http::fake();
        foreach ([null, '', ' synthetic-key ', "synthetic\nkey", 'synthetïc-key'] as $apiKey) {
            config(['services.intelligence.api_key' => $apiKey]);
            try {
                app(AssistantServiceClient::class)->respond($this->requestPayload());
                $this->fail('Expected invalid service API key to be rejected.');
            } catch (AnalyticsConfigurationException $exception) {
                $this->assertSame('Assistant service request failed.', $exception->getMessage());
                if (is_string($apiKey) && trim($apiKey) !== '') {
                    $this->assertStringNotContainsString(trim($apiKey), $exception->getMessage());
                }
            }
        }
        Http::assertNothingSent();
    }

    public function test_malformed_service_url_is_rejected_before_sending_in_local_environment(): void
    {
        config(['services.intelligence.base_url' => 'http:/missing-host']);
        Http::fake();

        try {
            app(AssistantServiceClient::class)->respond($this->requestPayload());
            $this->fail('Expected malformed service URL to be rejected.');
        } catch (AnalyticsConfigurationException $exception) {
            $this->assertSame('Assistant service request failed.', $exception->getMessage());
        }

        Http::assertNothingSent();
    }

    private function assertRequestFailure(): RuntimeException
    {
        try {
            app(AssistantServiceClient::class)->respond($this->requestPayload());
        } catch (RuntimeException $exception) {
            return $exception;
        }

        $this->fail('Expected the assistant service request to fail.');
    }

    private function assertInvalidResponse(string $case = 'invalid response'): void
    {
        try {
            app(AssistantServiceClient::class)->respond($this->requestPayload());
        } catch (RuntimeException $exception) {
            $this->assertSame('Assistant service returned an invalid response.', $exception->getMessage(), $case);

            return;
        }

        $this->fail('Expected an invalid assistant response to be rejected.');
    }

    /** @param array<string, mixed> $fact */
    private function assertFactAccepted(array $fact): void
    {
        $response = $this->completedResponse();
        $response['facts'] = [$fact];
        $this->fakeResponse($response);

        $result = app(AssistantServiceClient::class)->respond($this->requestPayload());

        $this->assertSame($fact['fact_id'], $result['facts'][0]['fact_id']);
    }

    /** @param array<string, mixed> $fact */
    private function assertFactRejected(array $fact): void
    {
        $response = $this->completedResponse();
        $response['facts'] = [$fact];
        $this->fakeResponse($response);
        $this->assertInvalidResponse();
    }

    private function fakeResponse(mixed $response): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response($response, 200)]);
    }

    /** @param list<array<string, mixed>> $details
     *  @param list<array{location: list<string|int>, type: string}> $expectedErrors
     *  @param list<string> $mustNotAppear
     */
    private function assertValidationDiagnosticsLogged(
        array $details,
        ?string $expectedCategory,
        array $expectedErrors,
        array $mustNotAppear = [],
    ): void {
        Log::spy();
        Http::fake(['*' => Http::response([
            'error' => ['code' => 'validation_error', 'details' => $details],
        ], 422)]);

        $exception = $this->assertRequestFailure();
        $this->assertSame('Assistant service request failed.', $exception->getMessage());

        $loggedContext = null;
        Log::shouldHaveReceived('warning')->once()->with(
            'intelligence.assistant.upstream_validation_failure',
            Mockery::on(static function (array $context) use (&$loggedContext): bool {
                $loggedContext = $context;

                return true;
            }),
        );

        $this->assertIsArray($loggedContext);
        $this->assertSame($expectedCategory, $loggedContext['category'] ?? null);
        $this->assertSame($expectedErrors, $loggedContext['validation_errors'] ?? null);
        $this->assertArrayNotHasKey('request_id', $loggedContext);
        $serializedContext = json_encode($loggedContext, JSON_THROW_ON_ERROR);
        foreach ($mustNotAppear as $untrustedValue) {
            $this->assertStringNotContainsString($untrustedValue, $serializedContext);
        }
    }

    /** @return array<string, mixed> */
    private function requestPayload(): array
    {
        return [
            'request_id' => self::REQUEST_ID,
            'request_type' => 'summary',
            'language' => 'ar',
            'context' => ['period' => '7d', 'timezone' => 'Asia/Riyadh', 'as_of' => '2026-11-25'],
            'facts' => [[
                'fact_id' => 'f_1234abcd',
                'fact_type' => 'reading_count',
                'value' => ['kind' => 'count', 'metric' => 'bp_reading_count', 'value' => 4],
            ]],
        ];
    }

    /** @return array<string, mixed> */
    private function completedResponse(): array
    {
        return [
            'request_id' => self::REQUEST_ID,
            'status' => 'completed',
            'language' => 'ar',
            'facts' => [[
                'fact_id' => 'f_1234abcd',
                'fact_type' => 'reading_count',
                'value' => ['kind' => 'count', 'metric' => 'bp_reading_count', 'value' => 4],
                'unit' => null,
            ]],
            'explanation' => 'يتضمن الملخص أربعة قياسات.',
            'referenced_fact_ids' => ['f_1234abcd'],
            'error_category' => null,
        ];
    }

    /** @return array<string, mixed> */
    private function errorResponse(string $category): array
    {
        return [
            'request_id' => self::REQUEST_ID,
            'status' => 'error',
            'language' => 'ar',
            'facts' => [],
            'explanation' => null,
            'referenced_fact_ids' => [],
            'error_category' => $category,
        ];
    }
}

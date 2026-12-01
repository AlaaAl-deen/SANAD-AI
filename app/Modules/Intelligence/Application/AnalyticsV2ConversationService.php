<?php

namespace App\Modules\Intelligence\Application;

use App\Modules\HealthData\Application\HealthReadingManager;
use App\Modules\Intelligence\Services\AnalyticsV2ServiceClient;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Str;
use DateTimeImmutable;
use DateTimeZone;
use App\Modules\Intelligence\Exceptions\AnalyticsResourceLimitException;

/** Executes one validated assistant operation plan as one authorized V2 batch. */
final class AnalyticsV2ConversationService
{
    public function __construct(
        private readonly HealthReadingManager $access,
        private readonly AnalyticsReadingRepository $readings,
        private readonly AnalyticsV2RequestBuilder $builder,
        private readonly AnalyticsV2ServiceClient $client,
    ) {}

    public function execute(Authenticatable $principal, int $patientId, array $plan, array $request, string $timezone, DateTimeImmutable $asOf, AssistantTurnDeadline $deadline): array
    {
        $zone=new DateTimeZone($timezone); $asOf=$asOf->setTimezone(new DateTimeZone('UTC'));
        $weeklyPolicy=$plan['window_policy'] ?? null; $pairedEnds=[];
        if (($weeklyPolicy['type'] ?? null)==='weekly_glucose_as_of_aligned') {
            $pairedEnds[$weeklyPolicy['current_period_id']]=$asOf;
            $pairedEnds[$weeklyPolicy['baseline_period_id']]=$asOf->setTimezone($zone)->modify('-7 days')->setTimezone(new DateTimeZone('UTC'));
        }
        $periods=[]; $windows=[]; $selected=[]; $needed=[]; $fetchWindows=[];
        foreach($plan['operations'] as $op) {
            if ($op['operation']==='comparison') {
                $needed[$op['baseline_period_id']][$op['metric']]=true; $needed[$op['comparison_period_id']][$op['metric']]=true;
            } else $needed[$op['period_id']][$op['metric']]=true;
        }
        $this->access->authorize($principal,$patientId);
        foreach($plan['periods'] as $period) {
            $deadline->remainingSeconds();
            $start=(new DateTimeImmutable($period['start_date'].' 00:00:00',$zone))->setTimezone(new DateTimeZone('UTC'));
            $end=(new DateTimeImmutable($period['end_date'].' 00:00:00',$zone))->modify('+1 day')->setTimezone(new DateTimeZone('UTC'));
            if (isset($pairedEnds[$period['period_id']])) $end=$pairedEnds[$period['period_id']];
            $fetchEnd=min($end,$asOf);
            $periods[]=$period; $windows[$period['period_id']]=['start_utc'=>$start,'end_utc'=>$end];
            $fetchWindows[$period['period_id']]=['start_utc'=>$start,'end_utc'=>$fetchEnd];
            $selected[$period['period_id']]=['blood_pressure'=>[],'blood_glucose'=>[]];
        }
        if ($pairedEnds !== []) {
            $baselineWindow=$windows[$weeklyPolicy['baseline_period_id']]; $currentWindow=$windows[$weeklyPolicy['current_period_id']];
            if ($baselineWindow['end_utc']->getTimestamp()-$baselineWindow['start_utc']->getTimestamp()
                !== $currentWindow['end_utc']->getTimestamp()-$currentWindow['start_utc']->getTimestamp()) {
                throw new RuntimeException('Comparison windows are not aligned.');
            }
        }
        $total=0;
        foreach($plan['periods'] as $period) {
            foreach(array_keys($needed[$period['period_id']] ?? []) as $metric) {
                $deadline->remainingSeconds();
                $window=$fetchWindows[$period['period_id']];
                $count=$this->readings->assistantAnalyticsPeriodCount($metric,$patientId,$window['start_utc'],$window['end_utc']);
                if($count>AnalyticsReadingRepository::MAX_READINGS_PER_SET) throw new AnalyticsResourceLimitException('Selected readings exceed analytics service limits.');
                $total+=$count;
                if($total>AnalyticsV2RequestBuilder::MAX_TOTAL_READINGS) throw new AnalyticsResourceLimitException('Selected readings exceed analytics service limits.');
            }
        }
        foreach($plan['periods'] as $period) {
            foreach(array_keys($needed[$period['period_id']] ?? []) as $metric) {
                $deadline->remainingSeconds();
                $window=$fetchWindows[$period['period_id']];
                $selected[$period['period_id']][$metric]=$this->readings->assistantAnalyticsPeriod($metric,$patientId,$window['start_utc'],$window['end_utc']);
            }
        }
        $deadline->remainingSeconds();
        $built=$this->builder->build((string)Str::uuid(),$asOf,$timezone,['periods'=>$periods,'operations'=>$plan['operations']],$windows,$selected);
        $result=$this->client->analyze($built['payload'],$built['source_reference_map'],$deadline);
        $facts=[]; $metadata=[];
        foreach($result['results'] as $i=>$op) {
            $periodRows=[]; foreach($op['periods'] as $identity) {
                $p=$plan['periods'][array_search($identity['period_id'],array_column($plan['periods'],'period_id'),true)];
                $periodRows[]=['period_id'=>$p['period_id'],'start_date'=>$p['start_date'],'end_date'=>$p['end_date'],
                    'start_utc'=>$identity['start_utc'],'end_utc'=>$identity['end_utc'],'effective_end_utc'=>$identity['effective_end_utc']];
            }
            $data=$op['data'];
            if($data!==null) $data=$this->mapRefs($data,$built['source_reference_map']);
            $value=['kind'=>'analytics_operation','operation_id'=>$op['operation_id'],'operation'=>$op['operation'],'metric'=>$op['metric'],
                'status'=>$op['status'],'periods'=>$periodRows,'data'=>$data,'error_code'=>$op['error']['code'] ?? null];
            $facts[]=['fact_id'=>'f_'.substr(hash('sha256',$request['request_id'].':analytics:'.$i),0,8),'fact_type'=>'analytics_operation','value'=>$value];
            $metadata[]=['operation_id'=>$op['operation_id'],'status'=>$op['status']];
        }
        return ['facts'=>$facts,'operations'=>$metadata,'analytics_status'=>$result['status']];
    }

    private function mapRefs(mixed $value,array $sourceMap): mixed
    {
        if(!is_array($value)) return $value;
        $mapped=[];
        foreach($value as $key=>$item) {
            if($key==='source_ref') {
                if(!is_string($item)||!isset($sourceMap[$item])) throw new RuntimeException('Analytics source reference could not be resolved.');
                $mapped['source_reading']=$sourceMap[$item]; continue;
            }
            $mapped[$key]=$this->mapRefs($item,$sourceMap);
        }
        return $mapped;
    }
}

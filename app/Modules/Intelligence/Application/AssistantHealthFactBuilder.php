<?php

namespace App\Modules\Intelligence\Application;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;

final class AssistantHealthFactBuilder
{
    public function latest(string $metric, ?Model $row, string $requestId): array
    {
        if ($row === null) return [$this->fact($requestId,0,'finding',['kind'=>'finding','code'=>'latest_reading_unavailable'])];
        $value = $this->record($metric,$row);
        return [$this->fact($requestId,0,'reading',['kind'=>'reading',...$value])];
    }

    public function period(string $metric, array $result, string $requestId): array
    {
        if ($result['total_count'] === 0) return [$this->fact($requestId,0,'finding',['kind'=>'finding','code'=>'no_readings'])];
        $rows = array_slice($result['readings'],0,10);
        $records = array_map(fn (Model $row) => $this->record($metric,$row), $rows);
        $value = ['kind'=>'reading_set','measurement'=>$metric,'readings'=>$records,'total_count'=>$result['total_count'],'truncated'=>$result['total_count']>count($records)];
        return [$this->fact($requestId,0,'reading_set',$value)];
    }

    private function record(string $metric, Model $row): array
    {
        $time = $row->getRawOriginal('measured_at');
        $timestamp = (new \DateTimeImmutable((string)$time,new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        if ($metric === 'blood_pressure') return ['measurement'=>$metric,'systolic'=>(int)$row->systolic,'diastolic'=>(int)$row->diastolic,'pulse'=>$row->pulse === null ? null : (int)$row->pulse,'unit'=>'mmHg','measured_at'=>$timestamp];
        return ['measurement'=>$metric,'glucose_value'=>(string)$row->getRawOriginal('value'),'unit'=>$row->unit,'measured_at'=>$timestamp];
    }

    private function fact(string $requestId, int $index, string $type, array $value): array
    {
        return ['fact_id'=>'f_'.substr(hash('sha256',$requestId.':'.$index),0,8),'fact_type'=>$type,'value'=>$value];
    }
}

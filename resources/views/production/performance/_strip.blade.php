{{-- One day from $open to $close o'clock: production, to-do, break and free time. Needs $day and $date. --}}
@php $zero = strtotime($date) + $open * 3600; $length = ($close - $open) * 3600; $kinds = ['job' => 'Production', 'todo' => 'To-do', 'free' => 'Free', 'break' => 'Break', 'system' => 'In the system']; @endphp
<div class="pp-strip" role="img" aria-label="Production {{ \App\ProductionJobStage::duration((int) ($day['job'] / 60)) }}, to-do {{ \App\ProductionJobStage::duration((int) ($day['todo'] / 60)) }}, break {{ \App\ProductionJobStage::duration((int) ($day['break'] / 60)) }}, free {{ \App\ProductionJobStage::duration((int) ($day['free'] / 60)) }}">
    @foreach($day['segments'] as [$s, $e, $kind])
    <i class="pp-{{ $kind }}" style="left:{{ max(0, round(($s - $zero) / $length * 100, 2)) }}%;width:{{ round(($e - max($s, $zero)) / $length * 100, 2) }}%;" title="{{ $kinds[$kind] }} {{ date('h:i A', $s) }} to {{ date('h:i A', $e) }}"></i>
    @endforeach
</div>

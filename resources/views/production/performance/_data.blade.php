{{-- People and waiting jobs for the Assign window, always as new as the board next to it. --}}
@php
    $ppStates = \App\Services\ProductionPerformance::STATES;
    $ppJobs = [];
    foreach ($team['sections'] as $ppStage => $ppSection) {
        foreach ($ppSection['queue'] as $ppJob) {
            $ppJobs[] = ['id' => $ppJob['id'], 'label' => $ppJob['label'], 'stage' => $ppStage];
        }
    }
    $ppPeople = array_values(array_map(fn ($r) => [
        'id' => $r['id'], 'name' => $r['name'], 'stages' => $r['stages'], 'state' => $r['state'],
        'note' => $ppStates[$r['state']].($r['state'] === 'working' ? ': '.$r['doing'][0]['label'] : (in_array($r['state'], ['free', 'break']) ? ' for '.\App\ProductionJobStage::duration($r['minutes']) : '')),
    ], $team['rows']));
@endphp
<script type="application/json" class="pp-data">{!! json_encode(['people' => $ppPeople, 'jobs' => $ppJobs], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) !!}</script>

<?php

namespace App\Application\Queries;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class Incidents
{
    public function __construct(private Builder $scope, private int $actor) {}

    private function query(): Builder
    {
        return (clone $this->scope)->join('bindings as b', 'b.olt_id', '=', 'o.id')
            ->join('onus as n', 'n.id', '=', 'b.onu_id')
            ->join('los_alarms as a', 'a.binding_id', '=', 'b.id')
            ->leftJoin('users as u', 'u.id', '=', 'a.owner_id')
            ->leftJoin('pon_ports as p', fn ($j) => $j->on('p.olt_id', '=', 'o.id')->on('p.slot', '=', 'b.slot')->on('p.port', '=', 'b.port'));
    }

    public function count(): int
    {
        return $this->query()->whereNull('a.resolved_at')->count();
    }

    public function list(?string $id = null, ?string $state = null)
    {
        $rows = $this->query()->when($id, fn ($q) => $q->where('a.id', $id))
            ->when($state, fn ($q) => $q->where('a.state', $state))
            ->select('a.id', 'a.state', 'a.first_seen', 'a.opened_at', 'a.resolved_at', 'a.silenced_until', 'a.version', 'a.owner_id', 'u.name as owner',
                'b.slot', 'b.port', 'b.onu_index', 'b.oper', 'b.ended_at', 'b.observed_at', 'b.onu_id', 'n.serial', 'n.name as onu_name', 'n.description as onu_description', 'o.name as olt', 'o.id as olt_id', 's.id as site_id', 's.name as site', 'p.id as port_id')
            ->orderByRaw('case when a.resolved_at is null then 0 else 1 end')->orderByDesc('a.opened_at')->orderBy('a.id')->limit(100)->get();
        if ($id && $rows->isEmpty()) {
            abort(404);
        }
        $grants = DB::table('site_grants')->where('user_id', $this->actor)->whereIn('site_id', $rows->pluck('site_id'))->whereIn('ability', ['alarm.ack', 'alarm.assign', 'alarm.silence'])->get()->groupBy('site_id');
        $events = DB::table('alarm_events as e')->leftJoin('users as u', 'u.id', '=', 'e.actor_id')->whereIn('e.alarm_id', $rows->pluck('id'))
            ->select('e.alarm_id', 'e.version', 'e.action', 'e.note', 'e.occurred_at', 'u.name as actor')->orderByDesc('e.version')->get()->groupBy('alarm_id');
        foreach ($rows as $row) {
            $row->severity = 'major';
            $row->type = 'onu.los';
            $row->affected_count = 1;
            $row->assigned_to_me = $row->owner_id === $this->actor;
            $row->active_binding = $row->ended_at === null;
            $row->observed_at = $row->observed_at ? Carbon::parse($row->observed_at)->utc()->toIso8601String() : null;
            $row->permissions = $grants->get($row->site_id, collect())->pluck('ability');
            $row->timeline = $events->get($row->id, collect())->map(function ($event) {
                $event->occurred_at = gmdate('c', $event->occurred_at);

                return $event;
            });
            foreach (['opened_at', 'resolved_at', 'silenced_until', 'first_seen'] as $field) {
                if ($row->$field !== null) {
                    $row->$field = gmdate('c', $row->$field);
                }
            }
            unset($row->ended_at);
        }

        return $id ? $rows->first() : $rows;
    }
}
